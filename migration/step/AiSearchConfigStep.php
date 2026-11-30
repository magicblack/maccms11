<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\SafeHttpClient;
use app\common\util\FormatCharGuard;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `ai_search` 组 → v11 `ai_search` scope。
 *
 * v10 保存时（`System.php:1304-1495`）字符串 `trim(strip_tags())`、开关只认 `'1'`、数值 `max/min` 钳制；本步骤对读到的值
 * 做同样的清洗，再按 v11 键名写入 `ConfigService::update('ai_search', …)`（含校验与缓存失效）：
 *
 * | v10 | v11 | 处理 |
 * |---|---|---|
 * | 顶层标量（`enabled`、`provider`、`model`…`internal_result_limit`） | 同名 | 开关 `(string) === '1'`；数值钳到 v11 范围；字符串截断到上限 |
 * | `module.vod/art/manga/topic/actor/role/website` | `module`（列表，固定顺序） | 开关为 `'1'` 的收进列表；`module.plot = '1'` 写 warn（v11 没有剧情模块，不迁移） |
 * | `external_domains`（逗号串） | `external_domains`（列表） | 按逗号拆、trim、去空、去重 |
 * | `external_sources.*`（`enabled/use_live/use_cache/cache_ttl/merge_limit/sync_interval`） | `ext_enabled`…`ext_sync_interval` | 同上规则 |
 * | `external_sources.sources.<tmdb|douban|imdb>.*` | `ext_<来源>_*` | 同上规则 |
 * | `semantic_weight`（0–1 浮点） | `semantic_weight_percent` | `round(v × 100)`，钳 0–100 |
 *
 * 缺失的键用出厂值。越界数值钳制并写 warn；URL 类字段不合法（不是 `http(s)://`）或命中 SSRF 静态校验时回落到出厂值并写 warn
 * （`ConfigService` 对这两种情形 422，会让整步失败）；字符串里含不允许的格式控制字符、`api_base`/`embedding_model` 为空时同样回落出厂值。
 * v10 顶层的 `trusted_proxies`（反代信任列表，同页保存，`mac_get_client_ip()` 消费）迁到 `security.trusted_proxies`：
 * 字符串按逗号拆、数组逐项（同 v10 读取），不是合法 IP/CIDR 的条目报 warn 不迁，其余按逗号拼回；缺键不写。它与 `ai_search` 段无关，
 * 文件没有 `ai_search` 段时照样迁。文件没有 `ai_search` 段时 `ai_search` scope 什么都不写。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。幂等：重复执行写入同一组值（会覆盖站长在 v11 已改过的
 * 这些键，迁移语义「以 v10 为准」）。
 */
final class AiSearchConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v11 键 => [v10 路径（点分）, 出厂值, 最小, 最大]。 */
    private const INT_KEYS = [
        'timeout'                => ['timeout', 12, 3, 300],
        'max_terms'              => ['max_terms', 4, 1, 20],
        'min_query_len'          => ['min_query_len', 2, 1, 100],
        'external_max_links'     => ['external_max_links', 3, 1, 10],
        'semantic_candidates'    => ['semantic_candidates', 40, 8, 64],
        'rate_limit_window'      => ['rate_limit_window', 60, 10, 3600],
        'rate_limit_max'         => ['rate_limit_max', 20, 1, 500],
        'max_question_chars'     => ['max_question_chars', 800, 0, 8000],
        'anon_captcha_after'     => ['anon_captcha_after', 10, 0, 500],
        'daily_budget'           => ['daily_budget', 500, 0, 100000],
        'llm_call_cap'           => ['llm_call_cap', 3, 1, 10],
        'circuit_fail_threshold' => ['circuit_fail_threshold', 8, 1, 100],
        'circuit_hold_seconds'   => ['circuit_hold_seconds', 1800, 30, 86400],
        'catalog_per_source'     => ['catalog_per_source', 3, 1, 8],
        'internal_result_limit'  => ['internal_result_limit', 8, 1, 100],
        'ext_cache_ttl'          => ['external_sources.cache_ttl', 21600, 60, 31536000],
        'ext_merge_limit'        => ['external_sources.merge_limit', 4, 1, 12],
        'ext_sync_interval'      => ['external_sources.sync_interval', 21600, 300, 31536000],
    ];

    /** v11 键 => [v10 路径, 出厂值]；开关 v10 只认 `'1'`，缺失用出厂值。 */
    private const BOOL_KEYS = [
        'enabled'              => ['enabled', false],
        'debug_log'            => ['debug_log', false],
        'external_enabled'     => ['external_enabled', false],
        'semantic_enabled'     => ['semantic_enabled', false],
        'rate_limit_enabled'   => ['rate_limit_enabled', true],
        'require_login'        => ['require_login', true],
        'anilist_enabled'      => ['anilist_enabled', false],
        'google_books_enabled' => ['google_books_enabled', false],
        'ext_enabled'          => ['external_sources.enabled', false],
        'ext_use_live'         => ['external_sources.use_live', true],
        'ext_use_cache'        => ['external_sources.use_cache', true],
        'ext_tmdb_enabled'     => ['external_sources.sources.tmdb.enabled', false],
        'ext_douban_enabled'   => ['external_sources.sources.douban.enabled', false],
        'ext_imdb_enabled'     => ['external_sources.sources.imdb.enabled', false],
    ];

    /** v11 键 => [v10 路径, 出厂值, 最大长度, 是否必填（空则回落出厂值）]。 */
    private const STRING_KEYS = [
        'provider'                   => ['provider', 'openai', 40, false],
        'model'                      => ['model', 'gpt-4o-mini', 100, false],
        'embedding_model'            => ['embedding_model', 'text-embedding-3-small', 100, true],
        'api_key'                    => ['api_key', '', 255, false],
        'google_books_api_key'       => ['google_books_api_key', '', 255, false],
        'ext_tmdb_api_key'           => ['external_sources.sources.tmdb.api_key', '', 255, false],
        'ext_tmdb_language'          => ['external_sources.sources.tmdb.language', 'zh-CN', 20, false],
        'ext_tmdb_region'            => ['external_sources.sources.tmdb.region', 'CN', 10, false],
        'ext_douban_api_key'         => ['external_sources.sources.douban.api_key', '', 255, false],
        'ext_douban_user_agent'      => ['external_sources.sources.douban.user_agent', 'Mozilla/5.0', 255, false],
        'ext_imdb_api_key'           => ['external_sources.sources.imdb.api_key', '', 255, false],
        'ext_imdb_recent_seed_query' => ['external_sources.sources.imdb.recent_seed_query', 'popular', 100, false],
        'ext_imdb_user_agent'        => ['external_sources.sources.imdb.user_agent', 'Mozilla/5.0', 255, false],
    ];

    /** v11 键 => [v10 路径, 出厂值, 最大长度, 是否出站目标（过 SSRF 静态校验）]。 */
    private const URL_KEYS = [
        'api_base'                => ['api_base', 'https://api.openai.com/v1', 255, true],
        'ext_tmdb_base_url'       => ['external_sources.sources.tmdb.base_url', 'https://api.themoviedb.org/3', 255, true],
        'ext_tmdb_image_base_url' => ['external_sources.sources.tmdb.image_base_url', 'https://image.tmdb.org/t/p/w500', 255, true],
        'ext_douban_search_url'   => ['external_sources.sources.douban.search_url', 'https://movie.douban.com/j/subject_suggest?q=__query__', 500, true],
        'ext_douban_recent_url'   => ['external_sources.sources.douban.recent_url', 'https://movie.douban.com/j/search_subjects?type=movie&tag=%E7%83%AD%E9%97%A8&page_limit=__limit__&page_start=0', 500, true],
        'ext_douban_referer'      => ['external_sources.sources.douban.referer', 'https://movie.douban.com/', 255, false],
        'ext_imdb_search_url'     => ['external_sources.sources.imdb.search_url', 'https://v3.sg.media-imdb.com/suggestion/__prefix__/__query__.json', 500, true],
    ];

    private const LANGUAGES = ['auto', 'zh', 'en', 'ja', 'ko', 'fr', 'es', 'de', 'pt'];

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $safeHttpClient,
    ) {
    }

    public function name(): string
    {
        return 'ai_search_config';
    }

    /**
     * 本步骤读取的 v10 顶层键之外的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        return ['trusted_proxies'];
    }

    public function precheck(Report $report): void
    {
        $raw = $this->readConfigFile($report);
        if ($raw === null) {
            return;
        }

        $proxies = $this->planTrustedProxies($report, $raw);
        if ($proxies !== null) {
            $report->info($this->name(), ReportCode::TRUSTED_PROXIES_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 security.trusted_proxies = ' . $proxies . '（precheck 不写库）');
        }

        $values = $this->plan($report, $raw);
        if ($values !== null) {
            $report->info($this->name(), ReportCode::AI_SEARCH_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 ai_search scope 共 ' . count($values) . ' 个键（precheck 不写库；密钥类键不在报告里回显）');
        }
    }

    public function run(Report $report): void
    {
        $raw = $this->readConfigFile($report);
        if ($raw === null) {
            return;
        }

        $proxies = $this->planTrustedProxies($report, $raw);
        if ($proxies !== null) {
            $this->configService->update('security', ['trusted_proxies' => $proxies]);
            $report->info($this->name(), ReportCode::TRUSTED_PROXIES_MIGRATED, self::CONFIG_FILE, 0, '已写入 security.trusted_proxies = ' . $proxies);
        }

        $values = $this->plan($report, $raw);
        if ($values === null) {
            return;
        }

        $this->configService->update('ai_search', $values);
        $report->info($this->name(), ReportCode::AI_SEARCH_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 ai_search scope 共 ' . count($values) . ' 个键（密钥类键不在报告里回显）');
    }

    /**
     * v10 `mac_get_client_ip()`（`common.php:1520-1538`）：字符串按逗号拆、数组逐项，trim 后去空。
     *
     * @param array<mixed> $raw `maccms.php` 解析结果
     *
     * @return string|null 要写入的值；没有该键、或合法条目拼起来超过列宽时为 null
     */
    private function planTrustedProxies(Report $report, array $raw): ?string
    {
        if (!array_key_exists('trusted_proxies', $raw)) {
            return null;
        }

        $value   = $raw['trusted_proxies'];
        $entries = is_array($value) ? array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value) : explode(',', is_scalar($value) ? (string) $value : '');
        $kept    = [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $parts = explode('/', $entry, 2);
            $mask  = $parts[1] ?? null;
            $bin   = @inet_pton($parts[0]);
            if ($bin === false || ($mask !== null && (preg_match('/^\d{1,3}$/', $mask) !== 1 || (int) $mask > strlen($bin) * 8))) {
                $report->warn($this->name(), ReportCode::TRUSTED_PROXIES_ENTRY_DROPPED, self::CONFIG_FILE, 'trusted_proxies', '不是合法 IP/网段，不迁：' . mb_substr($entry, 0, 100));

                continue;
            }
            $kept[] = $entry;
        }

        $joined = implode(',', array_values(array_unique($kept)));
        if (mb_strlen($joined) > 1000) {
            $report->warn($this->name(), ReportCode::TRUSTED_PROXIES_ENTRY_DROPPED, self::CONFIG_FILE, 'trusted_proxies', '整个列表超过 1000 字符（security.trusted_proxies 列宽），不迁');

            return null;
        }

        return $joined;
    }

    /**
     * @return array<mixed>|null `maccms.php` 解析结果；无站点根/无文件/文件不安全时为 null（已写报告）
     */
    private function readConfigFile(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::AI_SEARCH_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无 AI 搜索配置可迁');

            return null;
        }

        try {
            return PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<mixed> $raw `maccms.php` 解析结果
     *
     * @return array<string, bool|int|string|array<int, string>>|null
     */
    private function plan(Report $report, array $raw): ?array
    {
        $src = $raw['ai_search'] ?? null;
        if (!is_array($src)) {
            $report->info($this->name(), ReportCode::AI_SEARCH_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 ai_search 段，保持出厂值');

            return null;
        }

        /** @var array<string, bool|int|string|array<int, string>> $values */
        $values = [];

        foreach (self::BOOL_KEYS as $key => [$v10Path, $default]) {
            $found        = $this->lookup($src, $v10Path);
            $values[$key] = $found === null ? $default : (string) $found === '1';
        }

        foreach (self::INT_KEYS as $key => [$v10Path, $default, $min, $max]) {
            $found = $this->lookup($src, $v10Path);
            if ($found === null || !is_scalar($found)) {
                $values[$key] = $default;

                continue;
            }
            $original = (int) $found;
            $clamped  = max($min, min($max, $original));
            if ($clamped !== $original) {
                $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, "v10 值 {$original} 超出 {$min}–{$max}，已钳制为 {$clamped}");
            }
            $values[$key] = $clamped;
        }

        foreach (self::STRING_KEYS as $key => [$v10Path, $default, $maxLen, $required]) {
            $values[$key] = $this->cleanString($report, $key, $this->lookup($src, $v10Path), $default, $maxLen, $required);
        }

        foreach (self::URL_KEYS as $key => [$v10Path, $default, $maxLen, $outbound]) {
            $values[$key] = $this->cleanUrl($report, $key, $this->lookup($src, $v10Path), $default, $maxLen, $outbound);
        }

        // response_language：只允许九个值，否则回 auto（v10 保存时同）。
        $language = $this->lookup($src, 'response_language');
        if ($language === null) {
            $values['response_language'] = 'auto';
        } elseif (is_string($language) && in_array($language, self::LANGUAGES, true)) {
            $values['response_language'] = $language;
        } else {
            $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, 'response_language', 'v10 值不在允许集合内，已回落为 auto');
            $values['response_language'] = 'auto';
        }

        // semantic_weight：浮点 0–1 -> 整数百分比。
        $weight = $this->lookup($src, 'semantic_weight');
        if ($weight === null || !is_numeric($weight)) {
            $values['semantic_weight_percent'] = 45;
        } else {
            $percent = (int) round((float) $weight * 100);
            $clamped = max(0, min(100, $percent));
            if ($clamped !== $percent) {
                $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, 'semantic_weight', "v10 值换算为 {$percent}% 超出 0–100，已钳制为 {$clamped}");
            }
            $values['semantic_weight_percent'] = $clamped;
        }

        $values['external_domains'] = $this->domainList($this->lookup($src, 'external_domains'));
        $values['module']           = $this->moduleList($report, $src);

        return $values;
    }

    /**
     * 点分路径取值；任何一层缺失返回 `null`。
     *
     * @param array<array-key, mixed> $src
     */
    private function lookup(array $src, string $path): mixed
    {
        $node = $src;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    private function cleanString(Report $report, string $key, mixed $found, string $default, int $maxLen, bool $required): string
    {
        if ($found === null || !is_scalar($found)) {
            return $default;
        }

        $value = trim(strip_tags((string) $found));
        if ($required && $value === '') {
            return $default;
        }
        if (FormatCharGuard::hasDisallowedChar($value)) {
            $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, '值含不允许的格式控制字符，已回落为出厂值');

            return $default;
        }
        if (mb_strlen($value) > $maxLen) {
            $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, "值超过 {$maxLen} 个字符，已截断");

            return mb_substr($value, 0, $maxLen);
        }

        return $value;
    }

    private function cleanUrl(Report $report, string $key, mixed $found, string $default, int $maxLen, bool $outbound): string
    {
        if ($found === null || !is_scalar($found)) {
            return $default;
        }

        $value = trim(strip_tags((string) $found));
        if ($value === '') {
            return $default;
        }

        if (preg_match('/^https?:\/\/\S+$/D', $value) !== 1 || mb_strlen($value) > $maxLen || FormatCharGuard::hasDisallowedChar($value)) {
            $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, '不是合法的 http(s) 地址（或超长），已回落为出厂值');

            return $default;
        }

        if ($outbound) {
            try {
                $this->safeHttpClient->assertNotObviouslyBlocked($value);
            } catch (BlockedUrlException) {
                $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, '命中 SSRF 静态校验（私网/回环/保留地址），已回落为出厂值');

                return $default;
            }
        }

        return $value;
    }

    /**
     * v10 `external_domains` 是逗号分隔字符串：按逗号拆、trim、去空、去重；缺失用出厂值。
     *
     * @return array<int, string>
     */
    private function domainList(mixed $found): array
    {
        if ($found === null || !is_scalar($found)) {
            return ['wikipedia.org', 'imdb.com', 'douban.com'];
        }

        $out = [];
        foreach (explode(',', (string) $found) as $item) {
            $item = mb_substr(trim(strip_tags($item)), 0, 255);
            if ($item !== '' && !FormatCharGuard::hasDisallowedChar($item) && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return array_slice($out, 0, 50);
    }

    /**
     * v10 `module.*` 开关（只认 `'1'`）合并成列表，固定顺序；`module` 段缺失用出厂值；`plot` 开着写 warn。
     *
     * @param array<array-key, mixed> $src
     *
     * @return array<int, string>
     */
    private function moduleList(Report $report, array $src): array
    {
        $module = $src['module'] ?? null;
        if (!is_array($module)) {
            return ['vod', 'art', 'manga'];
        }

        if ((string) ($module['plot'] ?? '0') === '1') {
            $report->warn($this->name(), ReportCode::AI_SEARCH_CONFIG_ADJUSTED, self::CONFIG_FILE, 'module.plot', 'v10 的 plot 模块开关为开，v11 没有剧情模块，未迁移');
        }

        $out = [];
        foreach (ConfigService::AI_SEARCH_MODULES as $name) {
            if ((string) ($module[$name] ?? '0') === '1') {
                $out[] = $name;
            }
        }

        return $out;
    }
}
