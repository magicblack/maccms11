<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\seo\LegacyRewriteLinkResolver;
use app\common\service\seo\LegacyRewriteTemplateService;
use app\common\util\LegacyRewriteRoute;
use app\common\util\LegacyStaticPath;
use app\common\util\UrlRuleTemplate;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `maccms.php` 的 `view`、`path`、`rewrite` → v11 `url_rule` 现行模板与 `legacy` 的静态路径、伪静态规则（，
 *  补全）。作者 2026-10-08：开了自定义伪静态、静态生成或自定义路径的站点，升级后 URL 保持不变。
 *
 * - **静态生成**（`view.<页型>=2`，播放类 `>=2`，v10 `mac_url()` `application/common.php:2633-3418`）：每个开了静态的页型写进
 *   `legacy.static_paths`（`页型键[@view] => 路径`），连同 `path.page_sp`、`path.suffix` → `static_page_sp`、`static_suffix`。
 *   兜底链按它同址识别全部旧静态地址（目录形态、`index.html`、分页、`{md5}`/`{type_*}`/日期、`?id-sid-nid`，
 *   `LegacyStaticPathResolver`）。能换算成 `url_rule` 模板的详情/分类/播放页型同时写成**v10 主形态**的模板（以 `/index` 结尾的
 *   写目录形态 `/vodhtml/{id}/`），站内链接与 v10 一致；换算不了的报 warn：链接按 v11 现值生成，旧地址照常同址可达。
 * - **自定义伪静态**：`rewrite.route` 全部规则写进 `legacy.rewrite_routes`（规则不合法、或目标在 v11 没有同一页面的报 error），
 *   `route_status`、`suffix_hide` → `rewrite_route_status`、`rewrite_suffix_hide`（照 v10，开关关着时规则也保留）。开关打开时，
 *   未开静态的页型按规则派生 `url_rule` 模板（{@see LegacyRewriteTemplateService::templates()}，与后台切换开关同一换算）。
 * - 出厂 `view.*=0`、`route_status=0` 的站点 `url_rule` 不变。
 *
 * 写入经 `ConfigService::update('url_rule', …, true)`：被替换的模板自动记进 `url_rule_history`，v11 原先的形态 301 到新形态；
 * 整批有冲突时逐个页型写、冲突的报 error。幂等：同一份 v10 配置重复执行写同样的值，不重复记历史。
 */
final class UrlRuleConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v11 `url_rule` 页型 => v10 `view`/`path` 键（能换算成模板的页型）。 */
    private const PAGES = [
        'vod'           => 'vod_detail',
        'art'           => 'art_detail',
        'manga'         => 'manga_detail',
        'actor'         => 'actor_detail',
        'role'          => 'role_detail',
        'topic'         => 'topic_detail',
        'website'       => 'website_detail',
        'type'          => 'vod_type',
        'play'          => 'vod_play',
        'down'          => 'vod_down',
        'manga_chapter' => 'manga_play',
    ];

    /**
     * 读取 `view.<键>`/`path.<键>` 的全部 v10 页型（v10 `mac_url()` 有静态分支的页型；与 `LegacyStaticPath::KEYS` 一致，
     * 由 `tests/Unit/Migration/UrlRuleStaticKeysIssue829Test.php` 核对）。
     */
    public const STATIC_KEYS = [
        'index', 'map', 'label', 'vod_type', 'art_type', 'actor_type', 'website_type', 'topic_index', 'actor_index', 'role_index',
        'plot_index', 'website_index', 'vod_detail', 'art_detail', 'manga_detail', 'actor_detail', 'role_detail', 'topic_detail',
        'website_detail', 'plot_detail', 'vod_role', 'vod_plot', 'vod_play', 'vod_down', 'manga_play',
    ];

    /** v10 `rewrite.<x>_id` 键 => id_mode 页型。 */
    private const ID_MODE_KEYS = [
        'vod_id'     => 'vod', 'art_id' => 'art', 'manga_id' => 'manga', 'actor_id' => 'actor', 'role_id' => 'role', 'topic_id' => 'topic',
        'website_id' => 'website', 'type_id' => 'type',
    ];

    /**
     * 本步骤读取的 `maccms.php` 键：每个静态页型的 `view.<键>`、`path.<键>`（`index`、`map`
     * 没有 path 键），分页分隔符、后缀，以及 `rewrite` 的路由开关、
     * 路由表、隐藏后缀。`rewrite.<类型>_id` 由 `legacy_config` 写入（本步骤只读）。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        $keys = ['path.page_sp', 'path.suffix', 'rewrite.route_status', 'rewrite.route', 'rewrite.suffix_hide'];
        foreach (self::STATIC_KEYS as $key) {
            $keys[] = 'view.' . $key;
            if (!in_array($key, ['index', 'map'], true)) {
                $keys[] = 'path.' . $key;
            }
        }

        return $keys;
    }

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'url_rule_config';
    }

    public function precheck(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan !== null) {
            $report->info($this->name(), ReportCode::URL_RULE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 url_rule 页型 ' . implode(',', array_keys($plan['templates'])) . '，静态路径 ' . count($plan['legacy']['static_paths']) . ' 条，伪静态规则 ' . count($plan['legacy']['rewrite_routes']) . ' 条（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan === null) {
            return;
        }

        $written = $this->writeTemplates($plan['templates'], $report);
        $this->configService->update('legacy', $plan['legacy'], true);
        $report->info($this->name(), ReportCode::URL_RULE_CONFIG_MIGRATED, self::CONFIG_FILE, 'url_rule', '已写入 url_rule 页型：' . ($written === [] ? '无' : implode(',', $written)) . '；静态路径 ' . count($plan['legacy']['static_paths']) . ' 条；伪静态规则 ' . count($plan['legacy']['rewrite_routes']) . ' 条（开关' . ($plan['legacy']['rewrite_route_status'] ? '开' : '关') . '）');
    }

    /**
     * @param array<string, string> $templates
     *
     * @return list<string>
     */
    private function writeTemplates(array $templates, Report $report): array
    {
        if ($templates === []) {
            return [];
        }
        try {
            $this->configService->update('url_rule', $templates, true);

            return array_keys($templates);
        } catch (ApiException) {
        }

        $written = [];
        foreach ($templates as $type => $template) {
            try {
                $this->configService->update('url_rule', [$type => $template], true);
                $written[] = $type;
            } catch (ApiException) {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, "url_rule.{$type}", "换算出的模板 {$template} 与其它页型的模板冲突，未写入，该页型保持 v11 现值；v10 地址经静态路径或伪静态规则同址识别");
            }
        }

        return $written;
    }

    /**
     * @return array{templates: array<string, string>, legacy: array{static_paths: list<string>, static_page_sp: string, static_suffix: string, rewrite_routes: list<string>, rewrite_route_status: bool, rewrite_suffix_hide: bool}}|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::URL_RULE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，URL 规则保持 v11 出厂值');

            return null;
        }
        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $view    = is_array($raw['view'] ?? null) ? $raw['view'] : [];
        $paths   = is_array($raw['path'] ?? null) ? $raw['path'] : [];
        $rewrite = is_array($raw['rewrite'] ?? null) ? $raw['rewrite'] : [];

        $sp     = self::str($paths, 'page_sp');
        $suffix = self::str($paths, 'suffix');
        if (preg_match('/\A[A-Za-z0-9_\-]{1,5}\z/', $sp) !== 1) {
            if ($sp !== '') {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, 'path.page_sp', "分页分隔符 {$sp} v11 识别不了，按 _ 处理");
            }
            $sp = '_';
        }
        if (preg_match('/\A[A-Za-z0-9]{1,10}\z/', $suffix) !== 1) {
            if ($suffix !== '') {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, 'path.suffix', "静态后缀 {$suffix} v11 识别不了，按 html 处理");
            }
            $suffix = 'html';
        }

        $idModes = [];
        foreach (self::ID_MODE_KEYS as $v10Key => $modeType) {
            $idModes[$modeType] = (int) self::str($rewrite, $v10Key);
        }

        // 静态生成：全部开了静态的页型写进 static_paths。
        $static = [];
        $views  = [];
        foreach (self::STATIC_KEYS as $key) {
            $kind = LegacyStaticPath::KEYS[$key];
            $mode = (int) self::str($view, $key);
            if ($kind === 'episode' ? $mode < 2 : $mode !== 2) {
                continue;
            }
            $views[$key] = min($mode, 4);
            $staticPath  = match ($key) {
                'index' => 'index',
                'map'   => 'map',
                'label' => self::str($paths, 'label') === '' ? 'label/{file}/index' : self::str($paths, 'label'),
                default => self::str($paths, $key),
            };
            $line = $key . ($kind === 'episode' ? '@' . $views[$key] : '') . ' => ' . $staticPath;
            if (LegacyStaticPath::parseEntry($line) === null) {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, "path.{$key}", "v10 静态路径 {$staticPath} 写法 v11 识别不了（为空、含 v10 不替换的占位符或非法字符），该页型的旧静态地址升级后 404");

                continue;
            }
            $static[] = $line;
        }

        // url_rule 模板：开了静态的页型换算成 v10 主形态；其余页型在伪静态开关打开时按规则派生。
        $routeOn    = self::str($rewrite, 'route_status') === '1';
        $suffixHide = self::str($rewrite, 'suffix_hide')  === '1';
        $lines      = self::routeLines(self::str($rewrite, 'route'));
        $derived    = $routeOn ? LegacyRewriteTemplateService::templates($lines, $idModes, $suffixHide) : [];

        $templates = [];
        foreach (self::PAGES as $type => $key) {
            if (isset($views[$key])) {
                $template = $this->staticTemplate($type, self::str($paths, $key), $views[$key], $idModes[self::modeType($type)], $sp, $suffix, $report);
                if ($template !== null) {
                    $templates[$type] = $template;
                }

                continue;
            }
            if (isset($derived[$type])) {
                $templates[$type] = $derived[$type];
            }
        }

        $routes = [];
        foreach ($lines as $line) {
            $parsed = LegacyRewriteRoute::parse($line);
            if ($parsed === null) {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, 'rewrite.route', '伪静态规则写法 v11 识别不了，未迁入，这条规则的地址升级后 404：' . mb_substr($line, 0, 200));

                continue;
            }
            if ($routeOn && !LegacyRewriteLinkResolver::hasSamePage($parsed['target'])) {
                $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, 'rewrite.route', 'v11 没有这条规则指向的页面，访问时 301 到频道首页：' . mb_substr($line, 0, 200));
            }
            $routes[] = $line;
        }
        $routes = array_values(array_unique($routes));
        if (count($routes) > 200) {
            $report->error($this->name(), ReportCode::URL_RULE_CONFIG_UNCONVERTIBLE, self::CONFIG_FILE, 'rewrite.route', '伪静态规则超过 200 条，只迁入前 200 条');
            $routes = array_slice($routes, 0, 200);
        }

        return [
            'templates' => $templates,
            'legacy'    => [
                'static_paths'         => $static,
                'static_page_sp'       => $sp,
                'static_suffix'        => $suffix,
                'rewrite_routes'       => $routes,
                'rewrite_route_status' => $routeOn,
                'rewrite_suffix_hide'  => $suffixHide,
            ],
        ];
    }

    /**
     * v10 静态路径（`path.*`）→ v11 模板（v10 主形态：以 `/index` 结尾的写目录形态）；换算不了报 warn 并返回 null（旧地址仍由
     * `static_paths` 同址识别，只是站内链接按 v11 现值生成）。
     */
    private function staticTemplate(string $type, string $path, int $view, int $idMode, string $sp, string $suffix, Report $report): ?string
    {
        $keep = function (string $why) use ($type, $path, $report): null {
            $report->warn($this->name(), ReportCode::URL_RULE_CONFIG_LINK_KEPT, self::CONFIG_FILE, "path.{$type}", "v10 静态路径 {$path} 换算不成 v11 模板（{$why}），该页型的站内链接按 v11 现值生成；旧静态地址照常同址可达");

            return null;
        };

        if ($path === '') {
            return $keep('路径为空');
        }
        if (str_ends_with($path, '/')) {
            $path .= 'index';
        }

        $placeholders = preg_match_all('/\{([a-z0-9_]+)\}/', $path, $m) > 0 ? $m[1] : [];
        $episode      = in_array($type, ['play', 'down', 'manga_chapter'], true);
        foreach ($placeholders as $name) {
            $ok = $name === 'id'
                || ($name === 'en' && $idMode === 1)
                || ($episode && in_array($name, ['sid', 'nid'], true));
            if (!$ok) {
                return $keep("占位符 {{$name}} 主题生成链接时取不到");
            }
        }

        if ($type === 'type' && in_array('id', $placeholders, true)) {
            // v11 分类模板必须用 {en}；v10 静态分类路径的 {id} 是数字主键，只有 rewrite.type_id=0 时 v11 {en} 也呈现数字。
            if ($idMode !== 0) {
                return $keep('v10 分类静态路径用数字 id，而伪静态分类 id 不是数字模式，v11 只能取其一');
            }
            $path = str_replace('{id}', '{en}', $path);
        }

        if ($episode && !in_array('sid', $placeholders, true)) {
            if ($view !== 3) {
                return $keep('集数写在查询串里（view=' . $view . '），v11 模板无法表达');
            }
            $path .= $sp . '{sid}' . $sp . '{nid}';
        }
        if (str_ends_with($path, '/index')) {
            $path = substr($path, 0, -5);
        } elseif (!str_contains($path, '.')) {
            $path .= '.' . $suffix;
        }

        $template = '/' . ltrim($path, '/');

        return UrlRuleTemplate::isValidTemplate($template) ? $template : $keep('含 v11 模板不允许的字符或结构');
    }

    /** v11 页型 => id_mode 页型（播放/下载随影片、章节随漫画）。 */
    private static function modeType(string $type): string
    {
        return match ($type) {
            'play', 'down'  => 'vod',
            'manga_chapter' => 'manga',
            default         => $type,
        };
    }

    /** @return list<string> v10 `System.php:392`：按行拆，含 `=>` 的才是规则 */
    private static function routeLines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && str_contains($line, '=>')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** @param array<mixed> $section */
    private static function str(array $section, string $key): string
    {
        return is_scalar($section[$key] ?? null) ? trim((string) $section[$key]) : '';
    }
}
