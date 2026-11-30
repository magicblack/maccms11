<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use app\common\util\FormatCharGuard;
use think\App;
use think\facade\Log;
use Throwable;

/**
 * 后台悬浮「`?`」助手。对应
 * `v10 application/admin/controller/Assistant.php` + `AdminAssistantService.php`
 * 全部业务逻辑，详细 v10 依据见
 * 。
 *
 * **流程**（每一步失败即不再继续）：读取 `admin_assistant` 配置（含
 * `use_ai_search_credentials` 继承 `ai_search` 的 `api_base`/`api_key`/
 * `model`）→ `access_scope=super` 时校验调用者是否持有 `*` 权限点 →
 * 未启用/无密钥直接拒绝 → 按管理员 ID 限速 → 清洗问题（去标签/截断/疑似
 * 密钥拦截）→ 清洗历史（取尾 10 条、角色白名单、长度上限）→ 从知识库检索
 * 片段 → 组装系统提示词（含环境快照）→ 调用 `AiDriverInterface`。
 *
 * **知识库只读**：`app/common/resource/admin_assistant/*.md` 随镜像发布，
 * 运行时不写入、不支持站长在服务器目录追加文件（无状态铁律，类别 1 偏离，
 * 契约已写明）。
 *
 * **密钥与隐私**：`api_key` 只出现在 `AiClient` 发往 AI 服务商的请求头里；
 * 本类的结构化日志（{@see logOutcome()}）只记 `admin_id`/`provider`/
 * `result`，不记问题、历史、提示词正文、密钥。
 */
final class AdminAssistantService
{
    public const CONFIG_SCOPE        = 'admin_assistant';
    public const INHERIT_SCOPE       = 'ai_search';
    public const RATE_DOMAIN         = 'admin_assistant_chat';
    public const RATE_WINDOW_SECONDS = 60;
    public const MAX_QUESTION_LENGTH = 4000;
    public const MAX_HISTORY_ITEMS   = 10;
    public const MAX_HISTORY_LENGTH  = 8000;
    public const MIN_RETRIEVE_CHUNKS = 1;
    public const MAX_RETRIEVE_CHUNKS = 12;
    public const MIN_MAX_TOKENS      = 256;
    public const MAX_MAX_TOKENS      = 4096;
    public const MIN_TIMEOUT_SECONDS = 8;
    public const OPENAI_TEMPERATURE  = 0.3;
    public const DEFAULT_API_BASE    = 'https://api.openai.com/v1';
    public const DEFAULT_MODEL       = 'gpt-4o-mini';

    /** ：`menu_labels` 的条数与单条长度上限（admin-ui 侧栏约 120 项，留余量）。 */
    private const MAX_MENU_LABELS       = 400;
    private const MAX_MENU_LABEL_LENGTH = 120;

    /** 疑似粘贴密钥/私钥（照抄 v10 三条正则）。 */
    private const SECRET_PATTERNS = [
        '/sk-[A-Za-z0-9]{10,}/',
        '/api[_-]key\s*[=:]\s*\S{12,}/i',
        '/BEGIN RSA PRIVATE KEY/',
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiDriverInterface $driver,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly App $app,
    ) {
    }

    /**
     * `GET /admin/ai/assistant/status`。`access_scope=super` 时同样校验，
     * 与 `chat()` 同口径（v10 `Base.php:63-71` 对 `ping`/`chat` 一视同仁）。
     *
     * @return array{enabled: bool}
     *
     * @throws ApiException forbidden
     */
    public function status(Admin $admin): array
    {
        $cfg = $this->mergedConfig();
        $this->assertAccessAllowed($admin, $cfg);

        return ['enabled' => $this->isEnabledFromConfig($cfg)];
    }

    /**
     * `POST /admin/ai/assistant/chat`。
     *
     * `$locale`/`$rawMenuLabels`：后台界面语言与该语言下的侧栏菜单名
     * （「一级 → 子菜单」）。v11 的界面语言和菜单词条只在 admin-ui，发布包不含其源码，后端读不到，所以由
     * 请求带上；菜单名进系统提示词，任一项不合规整体 422（见 {@see self::sanitizeMenuLabels()}）。
     *
     * @param array<int, array{role?: mixed, content?: mixed}> $rawHistory
     * @param array<mixed>                                      $rawMenuLabels
     *
     * @return array{reply: string, citations: array<int, array{file: string, title: string}>}
     *
     * @throws ApiException forbidden、assistant_disabled、assistant_no_key、
     *                       validation_failed、assistant_secret_paste、
     *                       too_many_requests、assistant_upstream_failed
     */
    public function chat(Admin $admin, string $rawQuestion, array $rawHistory, ?string $locale = null, array $rawMenuLabels = []): array
    {
        $cfg = $this->mergedConfig();
        $this->assertAccessAllowed($admin, $cfg);

        if (!(bool) $cfg['enabled']) {
            throw new ApiException(ErrorCode::AssistantDisabled);
        }
        if ((string) $cfg['api_key'] === '') {
            throw new ApiException(ErrorCode::AssistantNoKey);
        }

        $rateLimit = max(1, (int) $cfg['rate_per_minute']);
        $this->rateLimiter->assert(self::RATE_DOMAIN, (string) $admin->id, $rateLimit, self::RATE_WINDOW_SECONDS);

        $question = self::sanitizeQuestion($rawQuestion);
        if ($question === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (self::looksLikeSecretPaste($question)) {
            throw new ApiException(ErrorCode::AssistantSecretPaste);
        }

        $history    = self::sanitizeHistory($rawHistory);
        $menuLabels = self::sanitizeMenuLabels($rawMenuLabels);

        $k    = self::clampRetrieveChunks((int) $cfg['retrieve_chunks']);
        $docs = self::retrieveFrom($this->loadKnowledgeBase(), $question, $k);

        $envSnapshot = (bool) $cfg['include_env_snapshot'] ? $this->envSnapshot() : [];
        if ($locale !== null && $envSnapshot !== []) {
            $envSnapshot['admin_ui_locale'] = $locale;
        }
        $systemPrompt = self::buildSystemPrompt($docs, $envSnapshot, $locale, $menuLabels);

        $driverCode   = (string) $cfg['provider'] === 'claude' ? AiDriverRegistry::DRIVER_ANTHROPIC : AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE;
        $maxTokens    = max(self::MIN_MAX_TOKENS, min(self::MAX_MAX_TOKENS, (int) $cfg['max_tokens']));
        $timeout      = max((float) self::MIN_TIMEOUT_SECONDS, (float) $cfg['timeout']);
        $endpointTail = $driverCode === AiDriverRegistry::DRIVER_ANTHROPIC ? '/messages' : '/chat/completions';

        $request = new AiCompletionRequest(
            endpoint: rtrim((string) $cfg['api_base'], '/') . $endpointTail,
            secret: (string) $cfg['api_key'],
            model: (string) $cfg['model'],
            prompt: $question,
            maxOutputTokens: $maxTokens,
            timeoutSeconds: $timeout,
            driver: $driverCode,
            systemPrompt: $systemPrompt,
            history: $history,
            temperature: $driverCode === AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE ? self::OPENAI_TEMPERATURE : null,
        );

        try {
            $result = $this->driver->complete($request);
        } catch (AiTestEnvironmentBlockedException $e) {
            // 测试环境护栏：不是服务商失败，原样抛出让调用方看到真因。
            throw $e;
        } catch (NetworkException|AiResponseInvalidException|BlockedUrlException) {
            $this->logOutcome((int) $admin->id, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        } catch (Throwable) {
            $this->logOutcome((int) $admin->id, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        $reply = trim($result->text);
        if ($reply === '') {
            $this->logOutcome((int) $admin->id, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        $this->logOutcome((int) $admin->id, $driverCode, 'ok');

        return [
            'reply'     => $reply,
            'citations' => array_map(static fn (array $doc): array => ['file' => $doc['file'], 'title' => $doc['title']], $docs),
        ];
    }

    /**
     * 问题清洗（v10 `AdminAssistantService.php` 问题处理分支）：剥标签、
     * 首尾去空白、超长截断到 {@see MAX_QUESTION_LENGTH}。
     */
    public static function sanitizeQuestion(string $question): string
    {
        $clean = trim(strip_tags($question));
        if (mb_strlen($clean) > self::MAX_QUESTION_LENGTH) {
            $clean = mb_substr($clean, 0, self::MAX_QUESTION_LENGTH);
        }

        return $clean;
    }

    /**
     * 历史清洗（v10 同文件历史处理分支）：取最后
     * {@see MAX_HISTORY_ITEMS} 条（在过滤之前取尾，与 v10 顺序一致），
     * 逐条剥标签/去空白，角色不是 `user`/`assistant`、清洗后为空串、或超过
     * {@see MAX_HISTORY_LENGTH} 字符的项整条丢弃（不截断）。
     *
     * @param array<int, mixed> $history 未经信任的原始请求体数据，运行时
     *                                   不保证每一项都是数组
     *
     * @return array<int, array{role: string, content: string}>
     */
    public static function sanitizeHistory(array $history): array
    {
        $tail = count($history) > self::MAX_HISTORY_ITEMS
            ? array_slice($history, -self::MAX_HISTORY_ITEMS)
            : $history;

        $result = [];
        foreach ($tail as $item) {
            /** @var mixed $item */
            $role    = is_array($item) && is_string($item['role'] ?? null) ? $item['role'] : '';
            $content = is_array($item) && isset($item['content']) ? (string) $item['content'] : '';

            if (!in_array($role, ['user', 'assistant'], true)) {
                continue;
            }

            $clean = trim(strip_tags($content));
            if ($clean === '' || mb_strlen($clean) > self::MAX_HISTORY_LENGTH) {
                continue;
            }

            $result[] = ['role' => $role, 'content' => $clean];
        }

        return $result;
    }

    /**
     * 检索片段数钳制（v10 `retrieve_chunks` 钳 1–12，见类文档；独立成
     * 公开静态方法供单测直接验证钳制边界，不依赖 `ConfigService` 本身的
     * 落库校验）。
     */
    public static function clampRetrieveChunks(int $k): int
    {
        return max(self::MIN_RETRIEVE_CHUNKS, min(self::MAX_RETRIEVE_CHUNKS, $k));
    }

    /** 疑似粘贴 API 密钥/私钥（照抄 v10 三条正则，见类文档）。 */
    public static function looksLikeSecretPaste(string $text): bool
    {
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 知识库检索打分（v10 `AdminAssistantService.php:216-286` 逐条照抄）：
     * 整句命中 `+24`；每个检索词命中 `+3`（长度大于 2）或 `+2`；再加
     * `min(10, 命中词数)`；得分为 0 的文档丢弃；全部为 0 时退回原始顺序的
     * 前 `$k` 篇。`$k` 由调用方钳制，本方法不再钳制。
     *
     * @param array<int, array{file: string, title: string, content: string}> $docs
     *
     * @return array<int, array{file: string, title: string, content: string}>
     */
    public static function retrieveFrom(array $docs, string $question, int $k): array
    {
        $questionLower = mb_strtolower(trim($question));
        $terms         = self::extractTerms($question);

        $scored = [];
        foreach (array_values($docs) as $index => $doc) {
            $contentLower = mb_strtolower($doc['title'] . "\n" . $doc['content']);
            $score        = self::scoreDocument($questionLower, $terms, $contentLower);
            $scored[]     = ['index' => $index, 'score' => $score, 'doc' => $doc];
        }

        $nonZero = array_values(array_filter($scored, static fn (array $row): bool => $row['score'] > 0));
        if ($nonZero === []) {
            return array_slice(array_values($docs), 0, $k);
        }

        usort($nonZero, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['index'] <=> $b['index'];
        });

        return array_map(static fn (array $row): array => $row['doc'], array_slice($nonZero, 0, $k));
    }

    /**
     * @param array<int, string> $terms
     */
    private static function scoreDocument(string $questionLower, array $terms, string $contentLower): int
    {
        $score = 0;
        if ($questionLower !== '' && str_contains($contentLower, $questionLower)) {
            $score += 24;
        }

        $matched = 0;
        foreach ($terms as $term) {
            if ($term === '' || !str_contains($contentLower, $term)) {
                continue;
            }
            $matched++;
            $score += mb_strlen($term) > 2 ? 3 : 2;
        }

        return $score + min(10, $matched);
    }

    /**
     * 检索词提取（v10 同方法文档）：按空白/标点切出的词、英文复数去尾
     * `s`、含汉字时的双字滑窗，以及整句本身（整句命中另在
     * {@see scoreDocument()} 单独加分，不计入这里的词表）。
     *
     * @return array<int, string>
     */
    private static function extractTerms(string $question): array
    {
        $lower = mb_strtolower(trim($question));
        if ($lower === '') {
            return [];
        }

        $terms = [];

        $parts = preg_split('/[\s,.!?;:，。！？；：、"\'()\[\]{}「」《》]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            $terms[] = $part;
            if (preg_match('/^[a-z]{2,}s$/', $part) === 1) {
                $terms[] = mb_substr($part, 0, -1);
            }
        }

        if (preg_match_all('/\p{Han}+/u', $lower, $matches) > 0) {
            foreach ($matches[0] as $run) {
                $length = mb_strlen($run);
                for ($i = 0; $i < $length - 1; $i++) {
                    $terms[] = mb_substr($run, $i, 2);
                }
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * 加载随镜像发布的只读知识库（`app/common/resource/admin_assistant/*.md`），
     * 按文件名排序（前缀数字保证顺序），标题取首个 `# ` 行。
     *
     * @return array<int, array{file: string, title: string, content: string}>
     */
    private function loadKnowledgeBase(): array
    {
        $dir = rtrim($this->app->getRootPath(), '/') . '/app/common/resource/admin_assistant';
        /** @var array<int, string> $files */
        $files = glob($dir . '/*.md') ?: [];
        sort($files, SORT_STRING);

        $docs = [];
        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            $docs[]  = [
                'file'    => basename($file),
                'title'   => self::extractTitle($content),
                'content' => $content,
            ];
        }

        return $docs;
    }

    /**
     * ：菜单名原样进系统提示词，所以任一项不合规就整体 422，不截断、不丢弃——
     * 含换行/控制字符的项可以另起一行冒充指令，丢掉它继续请求会掩盖问题。
     *
     * @param array<mixed> $raw
     *
     * @return list<string>
     *
     * @throws ApiException validation_failed
     */
    private static function sanitizeMenuLabels(array $raw): array
    {
        if (count($raw) > self::MAX_MENU_LABELS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $labels = [];
        foreach ($raw as $item) {
            if (!is_string($item) || FormatCharGuard::hasDisallowedChar($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $label = trim($item);
            if ($label === '' || mb_strlen($label) > self::MAX_MENU_LABEL_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $labels[] = $label;
        }

        return $labels;
    }

    private static function extractTitle(string $content): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '# ')) {
                return trim(mb_substr($line, 2));
            }
        }

        return '';
    }

    /**
     * 环境快照白名单（v10 同方法文档，v11 等价值）：均不含密钥、连接串、
     * 绝对路径。
     *
     * @return array<string, bool|string>
     */
    private function envSnapshot(): array
    {
        $site     = $this->configService->get('site');
        $lang     = $this->configService->get('lang');
        $template = $this->configService->get('template');
        $search   = $this->configService->get('search');

        return [
            'php_version'     => PHP_VERSION,
            'lang'            => (string) $lang['default'],
            'site_name'       => (string) $site['name'],
            'template_dir'    => (string) $template['active'],
            'cache_type'      => (string) $this->app->config->get('cache.default', 'redis'),
            'search_frontend' => (bool) $search['enabled'],
        ];
    }

    /**
     * @param array<int, array{file: string, title: string, content: string}> $docs
     * @param array<string, bool|string>                                      $envSnapshot
     * @param list<string>                                                    $menuLabels
     */
    private static function buildSystemPrompt(array $docs, array $envSnapshot, ?string $locale = null, array $menuLabels = []): string
    {
        $lines   = [];
        $lines[] = 'You are the maccms v11 admin backend assistant embedded in the admin console.';
        $lines[] = 'Answer only based on the knowledge base excerpts and environment snapshot below; never fabricate menu names, page names, or configuration keys that do not literally appear in the excerpts.';
        $lines[] = 'Never ask for, request, or repeat back any API key, password, secret, or other credential, even if the administrator provides one.';
        $lines[] = 'You cannot perform any action in the admin backend yourself; only describe the steps the administrator should take.';
        $lines[] = $locale !== null
            ? sprintf('Always reply in the admin backend\'s current UI language (%s), unless the administrator explicitly asks for another language.', $locale)
            : 'Always reply in the admin backend\'s current language, indicated by the "lang" field in the environment snapshot below.';
        if ($menuLabels !== []) {
            // 照 v10 `AdminAssistantService::buildSystemPrompt()` 的菜单指令（`:369-372`）。
            $lines[] = 'ADMIN_MENU_LABELS lists the exact sidebar menu titles for this admin UI language, one "Group → Item" per line.';
            $lines[] = 'For every admin path you mention, use ADMIN_MENU_LABELS text only; if the knowledge base names a menu in another language or wording, map it to the matching ADMIN_MENU_LABELS entry.';
            $lines[] = 'Do not invent or guess menu wording; only use ADMIN_MENU_LABELS plus logical " → " joins between a parent sidebar group and its submenu.';
            $lines[] = '';
            $lines[] = sprintf('ADMIN_MENU_LABELS (locale=%s):', $locale ?? 'unknown');
            foreach ($menuLabels as $label) {
                $lines[] = '- ' . $label;
            }
        }
        $lines[] = '';
        $lines[] = 'Environment snapshot:';
        foreach ($envSnapshot as $key => $value) {
            $lines[] = sprintf('- %s: %s', $key, is_bool($value) ? ($value ? 'true' : 'false') : $value);
        }
        $lines[] = '';
        $lines[] = 'Knowledge base excerpts:';
        foreach ($docs as $doc) {
            $lines[] = sprintf('## %s (%s)', $doc['title'], $doc['file']);
            $lines[] = $doc['content'];
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * `use_ai_search_credentials=1` 且本 scope 的 `api_base`/`api_key`/
     * `model` 为空时继承 `ai_search` 同名字段；为 0 时不继承；全部来源仍为
     * 空时落 v10 兜底值（{@see DEFAULT_API_BASE}/{@see DEFAULT_MODEL}）。
     *
     * @return array<string, mixed>
     */
    private function mergedConfig(): array
    {
        $cfg = $this->configService->get(self::CONFIG_SCOPE);

        if ((bool) $cfg['use_ai_search_credentials']) {
            $inherited = $this->configService->get(self::INHERIT_SCOPE);
            if ((string) $cfg['api_base'] === '') {
                $cfg['api_base'] = (string) $inherited['api_base'];
            }
            if ((string) $cfg['api_key'] === '') {
                $cfg['api_key'] = (string) $inherited['api_key'];
            }
            if ((string) $cfg['model'] === '') {
                $cfg['model'] = (string) $inherited['model'];
            }
        }

        if ((string) $cfg['api_base'] === '') {
            $cfg['api_base'] = self::DEFAULT_API_BASE;
        }
        if ((string) $cfg['model'] === '') {
            $cfg['model'] = self::DEFAULT_MODEL;
        }

        return $cfg;
    }

    /**
     * @param array<string, mixed> $cfg 已合并的 {@see mergedConfig()} 结果
     */
    private function isEnabledFromConfig(array $cfg): bool
    {
        return (bool) $cfg['enabled'] && (string) $cfg['api_key'] !== '';
    }

    /**
     * @param array<string, mixed> $cfg 已合并的 {@see mergedConfig()} 结果
     *
     * @throws ApiException forbidden
     */
    private function assertAccessAllowed(Admin $admin, array $cfg): void
    {
        if ((string) $cfg['access_scope'] === 'super' && !$admin->hasPermission('*')) {
            throw new ApiException(ErrorCode::Forbidden);
        }
    }

    private function logOutcome(int $adminId, string $provider, string $result): void
    {
        Log::record(sprintf('admin_assistant chat admin_id=%d provider=%s result=%s', $adminId, $provider, $result), 'info');
    }
}
