<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ai\ThemeAiJob;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\themedesign\ThemeDesignSanitizer;
use app\common\service\themedesign\ThemeDesignService;
use app\common\util\GbookText;
use think\facade\Db;
use think\facade\Filesystem;
use Throwable;

/**
 * 主题 AI：路径 A 的三个动作（generate-design /
 * detect / generate-apply）与任务后处理。业务口径逐字照 v10
 * `application/admin/controller/ThemeDesign.php`（本地检出行号）：
 *
 * - `generate:5275`：限流先于入参校验；spec 截 12000；`parseGenerated:4219`
 *   （剥围栏、取最外层 `{}`、修尾逗号）；`sanitizeGeneratedIntoDraft:4242`
 *   逐字段容错（不合规字段忽略、`applied` 计数、全部无效报错）；
 *   `createOrUpdateNewTheme:5206` 直接创建**或更新**新主题（已存在时原地
 *   发布，底座不受影响）；目录名解析优先级 UI 输入 > 模型 `theme_dir` >
 *   名称派生 `slugTheme:4963`，仍非法回退 `ai<时间戳>`。
 * - `detect:5357`：mode=text|image|url（非法回 text）；图片 base64 四类型
 *   白名单、严格解码、8MB 上限；`fetchUrlEvidence:5691` 页面截 400000、
 *   外链 CSS 至多 3 个各截 200000（出站经 `SafeHttpClient`，偏离表登记）；
 *   `sanitizeDetected:5543` 归一 8 色 + 字体 + 字号 12..22 + is_dark +
 *   theme_name(≤60) + notes(≤5)，**不创建主题**。
 * - `generate_apply:5435`：应用人工审阅的检测结果，同一套消毒，**不调
 *   AI**（同步返回）。
 *
 * **与 v10 的结构差异**（偏离表登记，见计划文档）：
 * - 同步阻塞改队列：generate-design/detect 入队（`ai_task` + 队列
 *   `ai.task` 上的 {@see ThemeAiJob}），前端轮询
 *   `GET /admin/theme-ai/tasks/{id}`；模型调用与预算/指标复用
 *   `AiJobService` 状态机，后处理在任务内完成、结构化结果写
 *   `ai_task.result`；
 * - 首页区块：`design.homepage.sections` 按 #786 的区块目录白名单消毒后写进草稿
 *   `homepage.sections`，`applied.sections` 计数（v10 `sanitizeGeneratedIntoDraft:1295`）；v10 的
 *   Page Builder 区块（`blocks`）属 B 段，不适用；
 * - 结果的 `preview` 带预览令牌，`design_url` 指向后台 SPA 设计器（hash 路由）；
 * - detect 的 URL 证据抓取在任务内异步执行（v10 同步抓），抓取失败 =
 *   任务失败（`theme_detect_fetch_failed`），前端轮询可见。
 */
final class ThemeAiService
{
    private const PROMPT_VERSION = 'v1';

    /** v10 `generate:5292`：spec 截 12000。 */
    private const SPEC_MAX_LENGTH = 12000;

    /** v10 `detect:5374`：spec 截 6000。 */
    private const DETECT_SPEC_MAX_LENGTH = 6000;

    /** v10 `detect:5385`：截图类型白名单与 8MB 上限（解码前 base64 长度）。 */
    private const DETECT_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    private const DETECT_IMAGE_MAX_BYTES = 8 * 1024 * 1024;

    /** v10 `fetchUrlEvidence:5705`：页面证据截 400000。 */
    private const EVIDENCE_HTML_MAX_BYTES = 400000;

    /** v10 `fetchUrlEvidence:5725`：外链 CSS 至多 3 个、各截 200000。 */
    private const EVIDENCE_CSS_MAX_LINKS = 3;

    private const EVIDENCE_CSS_MAX_BYTES = 200000;

    /** v10 `sanitizeDetected:5603`：notes 至多 5 条、theme_name ≤60。 */
    private const DETECT_NOTES_MAX = 5;

    /** v10 `detect:1636` / `sanitizeDetected`：主题名（含网址 title 补名）截 60 字。 */
    private const THEME_NAME_MAX = 60;

    /** 后台设计器（admin-ui hash 路由，菜单 7「模板」下 `theme_design/design`）；v10 `url('theme_design/design')`。 */
    private const DESIGNER_URL = '/admin/#/mac/7/theme_design/design?theme=';

    /** v10 `sanitizeGeneratedSections:1338`：区块分类引用依次认这几个字段名，值可以是 id 或分类名。 */
    private const SECTION_CATEGORY_FIELDS = ['type_id', 'category_id', 'category', 'cat', 'category_name'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly ThemeAiRateLimiter $rateLimiter,
        private readonly ThemeDesignService $themeDesignService,
        private readonly SafeHttpClient $safeHttpClient,
    ) {
    }

    // ───────────────────── 入队端（控制器调用） ─────────────────────

    /**
     * v10 `generate:5275`：限流 → spec 截 12000 → 入队（后处理在任务内）。
     *
     * @throws ApiException validation_failed、too_many_requests（429）
     */
    public function enqueueGenerateDesign(int $adminId, string $spec, ?string $newName, ?string $newDir): int
    {
        // v10 顺序：每管理员限流先于入参校验（外部 AI 调用防刷）。
        $this->rateLimiter->consume($adminId);

        $spec = trim(GbookText::filterXss($spec));
        if ($spec === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($spec) > self::SPEC_MAX_LENGTH) {
            // v10 是静默截断（`generate:5293`），照抄。
            $spec = mb_substr($spec, 0, self::SPEC_MAX_LENGTH);
        }

        // v10 `themeAiChat:1006`：调用前检查 enabled 与凭据（审核 P1-1）；顺序同 v10——
        // 限流 → spec 校验 → 闸门 → 出站（v11 即入队）。
        $this->assertThemeAiUsable();

        $params = [
            'action'   => 'generate_design',
            'spec'     => $spec,
            'new_name' => $this->trimName($newName),
            'new_dir'  => $this->normalizeRequestedDir($newDir),
        ];

        $taskId = $this->aiJobService->enqueueWithoutTaskJob(
            "User requirements:\n\n" . $spec,
            self::PROMPT_VERSION,
            null,
            null,
            'theme_ai',
            $this->buildGenerateSystemPrompt(),
            'theme_a',
            $params,
        );
        \think\facade\Queue::push(ThemeAiJob::class, ['task_id' => $taskId], 'ai.task');

        return $taskId;
    }

    /**
     * v10 `detect:5357`：mode 非法回 text；图片四类型白名单 + 严格 base64 +
     * 8MB；text 模式 spec 为空报错（v10 `ai_detect_empty`）；url 模式的证据
     * 抓取在任务内执行（队列化偏离，抓取失败 = 任务失败）。
     *
     * @throws ApiException validation_failed、too_many_requests（429）
     */
    public function enqueueDetect(int $adminId, string $mode, string $spec, ?string $imageType, ?string $imageData, ?string $url): int
    {
        $this->rateLimiter->consume($adminId);

        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['text', 'image', 'url'], true)) {
            $mode = 'text';
        }

        $spec = trim(GbookText::filterXss($spec));
        if (mb_strlen($spec) > self::DETECT_SPEC_MAX_LENGTH) {
            $spec = mb_substr($spec, 0, self::DETECT_SPEC_MAX_LENGTH);
        }

        $params = ['action' => 'detect', 'mode' => $mode, 'spec' => $spec];

        if ($mode === 'image') {
            $type = strtolower(trim((string) $imageType));
            $data = trim((string) preg_replace('#^data:[^,]+,#', '', (string) $imageData));
            if (!in_array($type, self::DETECT_IMAGE_TYPES, true) || $data                      === ''
                                                                 || base64_decode($data, true) === false || strlen($data) > self::DETECT_IMAGE_MAX_BYTES) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $params['image_type'] = $type;
            $params['image_data'] = $data;
        } elseif ($mode === 'url') {
            $url = trim((string) $url);
            if ($url === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!preg_match('#^https?://#i', $url)) {
                $url = 'https://' . $url; // v10 `fetchUrlEvidence:5705`：裸域名默认 https
            }
            $params['url'] = $url;
        }

        if ($mode === 'text' && $spec === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertThemeAiUsable();

        // `ai_task.prompt` 记录入队侧可见摘要；detect 的完整 user 提示
        // （URL 证据/截图说明）在任务内组装（见 ThemeAiJob → postProcess 前
        // 的出站组装），这是队列化后"证据在任务内抓取"的自然结果。
        $promptHint = match ($mode) {
            'image' => 'A screenshot of the target design is attached.',
            'url'   => 'Detect the design from the page at ' . (string) $params['url'],
            default => $spec,
        };

        $taskId = $this->aiJobService->enqueueWithoutTaskJob(
            $promptHint,
            self::PROMPT_VERSION,
            null,
            null,
            'theme_ai',
            $this->buildDetectSystemPrompt(),
            'theme_a',
            $params,
        );
        \think\facade\Queue::push(ThemeAiJob::class, ['task_id' => $taskId], 'ai.task');

        return $taskId;
    }

    /**
     * v10 `generate_apply:5435`：应用人工审阅的检测结果，同一套消毒，
     * **不调 AI**（同步）。v10 该动作无每管理员限流，照抄。
     *
     * @param array<string, mixed> $colors
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed（全部字段无效/目录非法）
     */
    public function applyDetected(array $colors, string $fontFamily, int $fontSize, ?string $newName, ?string $newDir): array
    {
        $gen = ['design' => ['attributes' => [
            'colors'      => $colors,
            'font_family' => $fontFamily,
            'font_size'   => $fontSize,
        ]]];

        [$cfg, $applied] = $this->sanitizeGeneratedDraft($gen, $this->baseDraft());
        if ($applied['colors'] === 0 && $applied['font'] === 0 && $applied['font_size'] === 0 && $applied['nav'] === 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        [$dir, $name] = $this->resolveThemeDir($newName, $newDir, null, null);
        $appliedTheme = $this->themeDesignService->applyDesignConfig(
            $this->baseThemeDir(),
            $dir,
            $cfg,
            ['name' => $name, 'intro' => 'Generated by Theme AI (detected from screenshot/URL)'],
        );
        return [
            'applied'     => $applied,
            'new_theme'   => $appliedTheme['dir'],
            'new_created' => $appliedTheme['created'],
            'version'     => $appliedTheme['version'],
            'preview'     => $this->themeDesignService->previewLink($appliedTheme['dir'], '/')['url'],
            'design_url'  => self::designUrl($appliedTheme['dir']),
        ];
    }

    /**
     * `config.theme_ai.enabled`（v10 `themeAiChat:1006` 的 `gen_disabled`）。队列任务执行时
     * 也要复核：任务入队后站长可能已关闭功能，关闭后不得再出站（审核 P1-1）。
     */
    public function isThemeAiEnabled(): bool
    {
        return (bool) ($this->configService->get('theme_ai')['enabled'] ?? false);
    }

    /**
     * v10 `themeAiChat:1006-1012`：未启用 → `gen_disabled`；`api_key` 或 `api_base` 为空 →
     * `gen_no_key`。**不回退 `ai` scope 的凭据**：站长没配主题 AI 就不能用通用 AI 的密钥与
     * 额度出站（v10 同，AiJobService::scopeConfig 里的回退属共享基础设施，端点层不走它）。
     *
     * @throws ApiException theme_ai_disabled（403）、theme_ai_key_missing（422）
     */
    private function assertThemeAiUsable(): void
    {
        $cfg = $this->configService->get('theme_ai');
        if (!(bool) ($cfg['enabled'] ?? false)) {
            throw new ApiException(ErrorCode::ThemeAiDisabled);
        }
        if (trim((string) ($cfg['api_key'] ?? '')) === '' || trim((string) ($cfg['api_base'] ?? '')) === '') {
            throw new ApiException(ErrorCode::ThemeAiKeyMissing);
        }
    }

    // ───────────────────── 任务后处理（ThemeAiJob 调用） ─────────────────────

    /**
     * 后处理：解析模型输出 → 消毒 → （generate_design）创建/更新主题。
     * 抛 {@see ThemeAiPostProcessException} 表示任务失败（逐条错误）。
     *
     * @param array<string, mixed> $task `ai_task` 行
     *
     * @return array<string, mixed> 写进 `ai_task.result` 的结构化结果
     */
    public function postProcess(array $task): array
    {
        $params = [];
        try {
            /** @var mixed $decoded */
            $decoded = json_decode((string) ($task['params'] ?? ''), true);
            if (is_array($decoded)) {
                $params = $decoded;
            }
        } catch (Throwable) {
            $params = [];
        }

        $gen = $this->parseGenerated((string) ($task['output'] ?? ''));
        if ($gen === null) {
            throw new ThemeAiPostProcessException(['gen_bad_response']);
        }

        $action = (string) ($params['action'] ?? '');

        if ($action === 'detect') {
            $detected = $this->sanitizeDetected($gen);
            // v10 `detect:1635`：网址模式 AI 没给主题名时用页面 `<title>` 补（截 60 字）。
            $suggest = trim((string) ($task['suggest_name'] ?? ''));
            if ($suggest !== '' && $detected['theme_name'] === '') {
                $detected['theme_name'] = mb_substr($suggest, 0, self::THEME_NAME_MAX);
            }

            return ['detected' => $detected, 'mode' => (string) ($params['mode'] ?? 'text')];
        }

        // generate_design（v10 `generate:5315` 之后段）。
        [$cfg, $applied] = $this->sanitizeGeneratedDraft($gen, $this->baseDraft());
        if ($applied['colors'] === 0 && $applied['sections'] === 0 && $applied['nav'] === 0 && $applied['font'] === 0 && $applied['font_size'] === 0) {
            throw new ThemeAiPostProcessException(['gen_bad_response: 生成的配置没有任何字段通过白名单校验']);
        }

        $aiName       = isset($gen['theme_name']) ? trim(strip_tags((string) $gen['theme_name'])) : '';
        $aiDir        = isset($gen['theme_dir']) ? strtolower(trim((string) $gen['theme_dir'])) : '';
        [$dir, $name] = $this->resolveThemeDir(
            isset($params['new_name']) ? (string) $params['new_name'] : null,
            isset($params['new_dir']) ? (string) $params['new_dir'] : null,
            $aiName !== '' ? $aiName : null,
            $aiDir  !== '' ? $aiDir : null,
        );

        // 逐条原因（审核 P2-5，issue 验收 4：不能只给「生成失败」）：目录名不合法/保留目录
        // 在写之前就判，原因里带上被拒的目录名；写口自身抛出的业务异常/存储异常也转成
        // 带原因的任务失败，而不是落到 ThemeAiJob 兜底的 `internal_error`。
        if (!ThemeDesignService::isAllowedNewDir($dir)) {
            throw new ThemeAiPostProcessException(['theme_dir_invalid: ' . $dir]);
        }

        try {
            $appliedTheme = $this->themeDesignService->applyDesignConfig(
                $this->baseThemeDir(),
                $dir,
                $cfg,
                ['name' => $name, 'intro' => 'Generated by Theme AI'],
            );
        } catch (ApiException $e) {
            throw new ThemeAiPostProcessException(['theme_apply_failed: ' . $e->code()->value . ' (dir=' . $dir . ')']);
        } catch (Throwable $e) {
            throw new ThemeAiPostProcessException(['theme_apply_failed: ' . (new \ReflectionClass($e))->getShortName() . ' (dir=' . $dir . ')']);
        }

        return [
            'applied'     => $applied,
            'coverage'    => $this->sanitizeCoverage($gen),
            'new_theme'   => $appliedTheme['dir'],
            'new_created' => $appliedTheme['created'],
            'version'     => $appliedTheme['version'],
            'preview'     => $this->themeDesignService->previewLink($appliedTheme['dir'], '/')['url'],
            'design_url'  => self::designUrl($appliedTheme['dir']),
        ];
    }

    /** v10 `generate:1552`：设计器打开该主题的地址。 */
    public static function designUrl(string $dir): string
    {
        return self::DESIGNER_URL . rawurlencode($dir);
    }

    /**
     * 任务轮询视图（`GET /admin/theme-ai/tasks/{id}`）。
     *
     * @return array{id: int, state: string, kind: string, result: mixed, error: string|null}
     *
     * @throws ApiException not_found
     */
    public function taskView(int $taskId): array
    {
        $task = $this->aiJobService->findRaw($taskId);
        if ($task === null || (string) ($task['scope'] ?? '') !== 'theme_ai') {
            throw new ApiException(ErrorCode::NotFound);
        }

        $result = null;
        if (($task['result'] ?? null) !== null && (string) $task['result'] !== '') {
            /** @var mixed $decoded */
            $decoded = json_decode((string) $task['result'], true);
            $result  = is_array($decoded) ? $decoded : null;
        }

        return [
            'id'    => (int) $task['id'],
            'state' => match ((int) $task['status']) {
                AiJobService::STATUS_QUEUED     => 'queued',
                AiJobService::STATUS_PROCESSING => 'processing',
                AiJobService::STATUS_DONE       => 'done',
                default                         => 'failed',
            },
            'kind'   => (string) ($task['task_kind'] ?? ''),
            'result' => $result,
            'error'  => $task['error'] !== null ? (string) $task['error'] : null,
        ];
    }

    // ───────────────────── 提示词组装（任务内） ─────────────────────

    /**
     * detect 的完整 user 提示（v10 `detect:5404-5416`：spec/证据/截图说明
     * 按模式拼接）。URL 模式在此处同步抓取证据（任务内，不在请求路径）。
     *
     * @param array<string, mixed> $params
     *
     * `title` 为网址模式抓到的页面标题（其它模式为空），后处理用它给 AI 没起名的结果补 `theme_name`。
     *
     * @return array{prompt: string, images: array<int, string>, title: string}
     *
     * @throws ThemeAiPostProcessException 证据抓取失败/证据为空
     */
    public function buildDetectUserPrompt(array $params): array
    {
        $mode = (string) ($params['mode'] ?? 'text');
        $spec = (string) ($params['spec'] ?? '');

        $evidence = '';
        $title    = '';
        if ($mode === 'url') {
            $ev       = $this->fetchUrlEvidence((string) $params['url']);
            $evidence = $ev['evidence'];
            $title    = $ev['title'];
        }

        $user = '';
        if ($spec !== '') {
            $user .= "Additional user description:\n" . $spec . "\n\n";
        }
        if ($evidence !== '') {
            $user .= "Website design evidence (extracted from the page HTML/CSS):\n" . $evidence . "\n\n";
        }
        if ($mode === 'image') {
            $user .= "A screenshot of the target design is attached. Detect its color palette and typography from the image.\n";
        }
        if (trim($user) === '') {
            throw new ThemeAiPostProcessException(['theme_detect_empty']);
        }

        $images = [];
        if ($mode === 'image' && isset($params['image_data']) && is_string($params['image_data'])) {
            $images[] = 'data:' . (string) ($params['image_type'] ?? 'image/png') . ';base64,' . $params['image_data'];
        }

        return ['prompt' => $user, 'images' => $images, 'title' => $title];
    }

    /**
     * v10 `fetchUrlEvidence:5691` 的 v11 落法：出站统一走 `SafeHttpClient`
     * （偏离表：v10 自研 `resolvePublicIp/pinResolve/不跟随重定向` 合并，
     * 重定向改「逐跳复检 ≤5 跳」；超长响应先按页面上限 5MB 取回再自行截断，
     * 保持 v10 的 400000/200000 截断结果）。外链 CSS 至多 3 个。
     *
     * @return array{evidence: string, title: string}
     *
     * @throws ThemeAiPostProcessException 抓取失败/无证据
     */
    public function fetchUrlEvidence(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            throw new ThemeAiPostProcessException(['theme_detect_empty']);
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        try {
            $response = $this->safeHttpClient->get($url);
        } catch (Throwable) {
            throw new ThemeAiPostProcessException(['theme_detect_fetch_failed']);
        }

        $html = substr($response->body, 0, self::EVIDENCE_HTML_MAX_BYTES);
        if (trim($html) === '') {
            throw new ThemeAiPostProcessException(['theme_detect_fetch_failed']);
        }

        $css = '';
        if (preg_match_all('#<style[^>]*>(.*?)</style>#is', $html, $sm)) {
            $css .= implode("\n", $sm[1]);
        }
        if (preg_match_all('#<link[^>]+rel=["\']?stylesheet["\']?[^>]*>#i', $html, $lm)) {
            $count = 0;
            foreach ($lm[0] as $tag) {
                if ($count >= self::EVIDENCE_CSS_MAX_LINKS) {
                    break;
                }
                if (!preg_match('#href=["\']([^"\']+)["\']#i', $tag, $hm)) {
                    continue;
                }
                $href = $this->absoluteUrl($hm[1], $url);
                if ($href === '') {
                    continue;
                }
                try {
                    $cssResp = $this->safeHttpClient->get($href, SafeHttpClient::MAX_PAGE_BYTES);
                } catch (Throwable) {
                    continue;
                }
                if (trim($cssResp->body) !== '') {
                    $css .= "\n" . substr($cssResp->body, 0, self::EVIDENCE_CSS_MAX_BYTES);
                    $count++;
                }
            }
        }

        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $tm)) {
            $title = trim(html_entity_decode(strip_tags($tm[1]), ENT_QUOTES, 'UTF-8'));
            $title = mb_substr($title, 0, self::THEME_NAME_MAX);
        }
        $themeColor = '';
        if (preg_match('#<meta[^>]+name=["\']theme-color["\'][^>]*content=["\']([^"\']+)["\']#i', $html, $cm)) {
            $themeColor = trim($cm[1]);
        }

        $evidence = $this->extractDesignEvidence($css . "\n" . $html, $themeColor);
        if (trim($evidence) === '') {
            throw new ThemeAiPostProcessException(['theme_detect_no_evidence']);
        }

        return ['evidence' => $evidence, 'title' => $title];
    }

    /** v10 `absoluteUrl:5657`：相对/根相对/协议相对链接解析为绝对 URL（以 `$baseUrl` 为基准）。 */
    private function absoluteUrl(string $href, string $baseUrl): string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, 'data:')) {
            return '';
        }
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host   = $parts['host'];
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        if (str_starts_with($href, '//')) {
            return $scheme . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $scheme . '://' . $host . $port . $href;
        }
        $path = $parts['path'] ?? '/';
        $dir  = (string) preg_replace('#/[^/]*$#', '/', $path);
        if ($dir === '') {
            $dir = '/';
        }

        return $scheme . '://' . $host . $port . $dir . $href;
    }

    /**
     * v10 `extractDesignEvidence:5752`：从 CSS/HTML 抽取高频颜色 / CSS 变量 /
     * font-family / theme-color，截 4000。
     */
    private function extractDesignEvidence(string $text, string $themeColor): string
    {
        $colors = [];
        if (preg_match_all('/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b/', $text, $hm)) {
            foreach ($hm[0] as $c) {
                $c          = strtolower($c);
                $colors[$c] = ($colors[$c] ?? 0) + 1;
            }
        }
        if (preg_match_all('/rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(?:,\s*[\d.]+\s*)?\)/i', $text, $rm)) {
            foreach ($rm[0] as $c) {
                $c          = strtolower((string) preg_replace('/\s+/', '', $c));
                $colors[$c] = ($colors[$c] ?? 0) + 1;
            }
        }
        arsort($colors);
        $topColors = array_slice($colors, 0, 24, true);

        $vars = [];
        if (preg_match_all('/(--[a-z0-9_-]+)\s*:\s*(#[0-9a-fA-F]{3,8}|rgba?\([^)]+\))/i', $text, $vm, PREG_SET_ORDER)) {
            foreach ($vm as $v) {
                $vars[$v[1]] = trim($v[2]);
                if (count($vars) >= 24) {
                    break;
                }
            }
        }

        $fonts = [];
        if (preg_match_all('/font-family\s*:\s*([^;{}]+)[;}]/i', $text, $fm)) {
            foreach ($fm[1] as $f) {
                $f = trim((string) preg_replace('/\s+/', ' ', $f));
                if ($f !== '' && !isset($fonts[$f])) {
                    $fonts[$f] = true;
                }
                if (count($fonts) >= 10) {
                    break;
                }
            }
        }

        $lines = [];
        if ($themeColor !== '') {
            $lines[] = 'meta theme-color: ' . $themeColor;
        }
        if ($topColors !== []) {
            $parts = [];
            foreach ($topColors as $c => $n) {
                $parts[] = $c . ' (x' . $n . ')';
            }
            $lines[] = 'Frequent colors: ' . implode(', ', $parts);
        }
        if ($vars !== []) {
            $parts = [];
            foreach ($vars as $k => $v) {
                $parts[] = $k . '=' . $v;
            }
            $lines[] = 'CSS color variables: ' . implode('; ', $parts);
        }
        if ($fonts !== []) {
            $lines[] = 'font-family declarations: ' . implode(' | ', array_keys($fonts));
        }

        return mb_substr(implode("\n", $lines), 0, 4000);
    }

    // ───────────────────── 提示词（照 v10，v11 词汇表） ─────────────────────

    /**
     * v10 `buildGeneratePromptSystem:1168` 的 v11 版：词汇表换成 v11 的
     * 字体栈、首页区块目录与分类；没有 Page Builder 组件目录（B 段）。
     */
    private function buildGenerateSystemPrompt(): string
    {
        $fonts      = array_keys(ThemeDesignSanitizer::FONT_STACKS);
        $categories = $this->categoriesForPrompt();

        $sys = "You are a theme configuration generator for a MacCMS video/article/manga CMS front-end.\n"
            . "Read the user's requirements (freeform text OR a filled request form) and output ONE JSON object ONLY — no prose, no markdown fences.\n\n"
            . "Output schema:\n"
            . "{\n"
            . "  \"design\": {\n"
            . "    \"attributes\": {\n"
            . "      \"colors\": {\"accent\":\"#hex\",\"accent_ink\":\"#hex\",\"bg\":\"#hex\",\"surface\":\"#hex\",\"surface_2\":\"#hex\",\"text\":\"#hex\",\"text_muted\":\"#hex\",\"border\":\"#hex\"},\n"
            . "      \"font_family\": \"<one exact string from FONTS>\",\n"
            . "      \"font_size\": <integer 12..22>\n"
            . "    },\n"
            . "    \"navbar\": {\"type_ids\": [<category ids from CATEGORIES>]},\n"
            . "    \"homepage\": {\"sections\": [ {\"key\":\"<SECTION_KEYS item or 'custom'>\",\"enabled\":true,\"num\":12,\"layout\":\"slider|grid|list|''\",\"by\":\"hits|time|score (hero only)\",\"period\":\"day|week|month|all (rank_week only)\",\"type_id\":<optional category id>,\"content_type\":\"vod|art|manga|rank (custom only)\",\"title\":\"<custom only>\"} ] }\n"
            . "  },\n"
            . "  \"theme_name\": \"<short human theme name>\",\n"
            . "  \"theme_dir\": \"<lowercase Latin folder name, 2-32 chars, starts with a letter>\",\n"
            . "  \"coverage\": [ {\"requirement\":\"<short label>\",\"status\":\"implemented|partial|skipped\",\"note\":\"<short reason>\"} ]\n"
            . "}\n\n"
            . "Rules:\n"
            . "- colors MUST be 3- or 6-digit hex. For a dark theme set bg/surface/surface_2 dark and text light.\n"
            . "- Keep readable contrast: text on bg, and accent_ink on accent.\n"
            . "- font_family MUST be copied verbatim from FONTS. font_size is an integer 12..22.\n"
            . "- Only use section keys from SECTION_KEYS (extra blocks use key \"custom\"). The sections array order = top-to-bottom on the page. Disable unwanted sections with enabled:false or omit them.\n"
            . "- navbar.type_ids MUST be ids from CATEGORIES only, in the desired order.\n"
            . "- A category may be referenced by its numeric id OR its exact name; ALWAYS output the numeric id from CATEGORIES (for navbar.type_ids entries and for a section's type_id). To limit a section to one category, set that section's type_id. Omit any category we cannot match.\n"
            . "- coverage: list EVERY distinct requirement the user asked for and whether you implemented it. Things this theme system cannot do via config must be marked \"skipped\" with a brief note.\n\n"
            . "FONTS = " . json_encode($fonts, JSON_UNESCAPED_UNICODE) . "\n"
            . "SECTION_KEYS = " . json_encode(ThemeDesignSanitizer::SECTION_KEYS, JSON_UNESCAPED_UNICODE) . "\n"
            . "CATEGORIES = " . json_encode($categories, JSON_UNESCAPED_UNICODE) . "\n";

        return $sys;
    }

    /** v10 `buildDetectPromptSystem:5465` 的 v11 版（词汇表同上）。 */
    private function buildDetectSystemPrompt(): string
    {
        $fonts = array_keys(ThemeDesignSanitizer::FONT_STACKS);

        $sys = "You are a visual theme extractor for a MacCMS video/article/manga CMS front-end.\n"
            . "From the provided input (a screenshot image, and/or colors/fonts extracted from a website, and/or a text description), detect the design's color palette and typography. Output ONE JSON object ONLY — no prose, no markdown fences.\n\n"
            . "Output schema:\n"
            . "{\n"
            . "  \"colors\": {\"accent\":\"#hex\",\"accent_ink\":\"#hex\",\"bg\":\"#hex\",\"surface\":\"#hex\",\"surface_2\":\"#hex\",\"text\":\"#hex\",\"text_muted\":\"#hex\",\"border\":\"#hex\"},\n"
            . "  \"font_family\": \"<one exact string from FONTS>\",\n"
            . "  \"font_size\": <integer 12..22>,\n"
            . "  \"is_dark\": <true|false>,\n"
            . "  \"theme_name\": \"<short human theme name fitting the look>\",\n"
            . "  \"notes\": [\"<short observation>\"]\n"
            . "}\n\n"
            . "Map the design's REAL colors onto these 8 semantic tokens:\n"
            . "- accent: primary brand / call-to-action color.\n"
            . "- accent_ink: text color placed ON accent (usually #ffffff or #111111 for contrast).\n"
            . "- bg: page background.\n"
            . "- surface: card / panel background.\n"
            . "- surface_2: secondary or subtle surface (slightly different from surface).\n"
            . "- text: primary body text color.\n"
            . "- text_muted: secondary / muted text color.\n"
            . "- border: hairline / divider color.\n\n"
            . "Rules:\n"
            . "- All colors MUST be 3- or 6-digit hex (#rgb or #rrggbb). Never output rgb() or color names.\n"
            . "- If the design is dark, set bg/surface/surface_2 to dark values and text/text_muted to light values, and is_dark=true. Keep readable contrast.\n"
            . "- font_family MUST be copied verbatim from FONTS — pick the closest match.\n"
            . "- font_size = detected body text size in px, integer 12..22 (use 16 if unsure).\n"
            . "- notes: 1 to 5 very short strings on what you detected.\n\n"
            . "FONTS = " . json_encode($fonts, JSON_UNESCAPED_UNICODE) . "\n";

        return $sys;
    }

    /** @return array<int, array{id: int, name: string}> */
    private function categoriesForPrompt(): array
    {
        // v10 `catsFlat` 取全部分类（无回收站/status 过滤），照抄。
        $rows = Db::name('type')
            ->order('id', 'asc')
            ->limit(100)
            ->field('id, name')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $out;
    }

    // ───────────────────── 消毒（照 v10，复用 ThemeDesignSanitizer 原语） ─────────────────────

    /**
     * v10 `parseGenerated:4219`：剥 ` 围栏，抽取最外层 `{...}`；JSON 解析
     * 失败时修尾逗号重试一次。
     *
     * @return array<string, mixed>|null
     */
    public function parseGenerated(string $text): ?array
    {
        $text  = (string) preg_replace('/`[a-zA-Z0-9_-]*/', '', $text);
        $start = strpos($text, '{');
        $end   = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $json = substr($text, $start, $end - $start + 1);

        /** @var mixed $arr */
        $arr = json_decode($json, true);
        if (!is_array($arr)) {
            // v10：模型偶发尾逗号，修掉后重试一次。
            $repaired = (string) preg_replace('/,(\s*[}\]])/', '$1', $json);
            /** @var mixed $arr */
            $arr = json_decode($repaired, true);
        }

        return is_array($arr) ? $arr : null;
    }

    /**
     * v10 `sanitizeGeneratedIntoDraft:4242` 的 v11 版：逐字段容错合并进
     * `$base`（底座主题当前草稿；不合规字段忽略、其余照常），`applied`
     * 记录各类生效数。导航分类与首页区块分类接受数字 id 或分类名（`resolveCategoryId`）；
     * 首页区块走 #786 的区块目录白名单（`ThemeDesignSanitizer::sanitizeHomepageSections`）。
     *
     * @param array<string, mixed> $gen
     * @param array<string, mixed> $base
     *
     * @return array{0: array<string, mixed>, 1: array{colors: int, font: int, font_size: int, sections: int, nav: int}}
     */
    public function sanitizeGeneratedDraft(array $gen, array $base): array
    {
        if (!isset($base['attributes']) || !is_array($base['attributes'])) {
            $base['attributes'] = [];
        }

        $design  = isset($gen['design']) && is_array($gen['design']) ? $gen['design'] : $gen;
        $applied = ['colors' => 0, 'font' => 0, 'font_size' => 0, 'sections' => 0, 'nav' => 0];

        $presets   = ThemeDesignSanitizer::schemePresets();
        $defColors = $presets[ThemeDesignSanitizer::DEFAULT_SCHEME];
        $attr      = isset($design['attributes']) && is_array($design['attributes']) ? $design['attributes'] : [];

        // colors：逐键 validHex，命中才覆盖；未覆盖的键保底座值/默认值。
        $genColors = isset($attr['colors'])               && is_array($attr['colors']) ? $attr['colors'] : [];
        $colors    = isset($base['attributes']['colors']) && is_array($base['attributes']['colors'])
            ? $base['attributes']['colors'] : $defColors;
        $hits = 0;
        foreach (ThemeDesignSanitizer::COLOR_KEYS as $k) {
            if (isset($genColors[$k]) && ThemeDesignSanitizer::validHex($genColors[$k])) {
                $colors[$k] = $genColors[$k];
                $hits++;
            } elseif (!isset($colors[$k]) || !ThemeDesignSanitizer::validHex($colors[$k])) {
                $colors[$k] = $defColors[$k];
            }
        }
        if ($hits > 0) {
            $base['attributes']['colors']       = $colors;
            $base['attributes']['color_scheme'] = 'custom';
        }
        $applied['colors'] = $hits;

        // font family：必须在白名单栈内。
        if (isset($attr['font_family'])) {
            $f = trim(is_scalar($attr['font_family']) ? (string) $attr['font_family'] : '');
            if ($f !== '' && array_key_exists($f, ThemeDesignSanitizer::FONT_STACKS)) {
                $base['attributes']['font_family'] = $f;
                $applied['font']                   = 1;
            }
        }

        // font size：12..22（v10 `sanitizeGeneratedIntoDraft:4287`）。
        if (isset($attr['font_size'])) {
            $fs = (int) (is_scalar($attr['font_size']) ? $attr['font_size'] : 0);
            if ($fs >= ThemeDesignSanitizer::FONT_SIZE_MIN && $fs <= ThemeDesignSanitizer::FONT_SIZE_MAX) {
                $base['attributes']['font_size'] = $fs;
                $applied['font_size']            = $fs;
            }
        }

        // navbar：分类可按数字 id 或名称解析（v10 `resolveCategoryId:4147`）。
        if (isset($design['navbar']['type_ids']) && is_array($design['navbar']['type_ids'])) {
            $ids = [];
            foreach ($design['navbar']['type_ids'] as $ref) {
                $rid = $this->resolveCategoryId($ref);
                if ($rid > 0 && !in_array($rid, $ids, true)) {
                    $ids[] = $rid;
                }
            }
            if ($ids !== []) {
                $base['navbar'] = ['type_ids' => $ids];
                $applied['nav'] = count($ids);
            }
        }

        // homepage sections（v10 `sanitizeGeneratedIntoDraft:1295`）。
        if (isset($design['homepage']['sections']) && is_array($design['homepage']['sections'])) {
            $sections = ThemeDesignSanitizer::sanitizeHomepageSections($this->resolveSectionCategories($design['homepage']['sections']));
            if ($sections !== []) {
                $base['homepage']    = ['sections' => $sections];
                $applied['sections'] = count($sections);
            }
        }

        return [$base, $applied];
    }

    /**
     * v10 `sanitizeGeneratedSections:1337-1350`：区块的分类引用依次取 {@see self::SECTION_CATEGORY_FIELDS}
     * 中第一个非空标量，按 id 或分类名解析；解析得到才写 `type_id`，否则去掉（不让名称落进数字字段）。
     *
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function resolveSectionCategories(array $list): array
    {
        foreach ($list as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $ref = null;
            foreach (self::SECTION_CATEGORY_FIELDS as $field) {
                if (isset($item[$field]) && $item[$field] !== '' && !is_array($item[$field])) {
                    $ref = $item[$field];

                    break;
                }
            }
            foreach (self::SECTION_CATEGORY_FIELDS as $field) {
                unset($item[$field]);
            }
            if ($ref !== null) {
                $typeId = $this->resolveCategoryId($ref);
                if ($typeId > 0) {
                    $item['type_id'] = $typeId;
                }
            }
            $list[$i] = $item;
        }

        return $list;
    }

    /**
     * v10 `resolveCategoryId:4147`：接受数字 id 或**精确分类名**（大小写
     * 不敏感）；查不到回 0（调用方跳过该引用）。
     */
    public function resolveCategoryId(mixed $ref): int
    {
        if (is_array($ref)) {
            return 0;
        }
        $s = trim((string) $ref);
        if ($s === '') {
            return 0;
        }
        if (ctype_digit($s)) {
            $id  = (int) $s;
            $hit = Db::name('type')->where('id', $id)->value('id');

            return $hit === null ? 0 : (int) $hit;
        }
        $nm = mb_strtolower($s);
        // v10 取分类扁平列表后按 name 精确匹配（strtolower）；v11 直接查库。
        $rows = Db::name('type')->column('name', 'id');
        foreach ($rows as $id => $name) {
            if (mb_strtolower(trim((string) $name)) === $nm) {
                return (int) $id;
            }
        }

        return 0;
    }

    /**
     * v10 `sanitizeDetected:5543`：8 色逐键 validHex 否则落默认（暗色/亮色
     * 两套）、字体不在栈内回第一个、字号钳 12..22、主题名截 60、notes
     * 至多 5 条各截 120。
     *
     * @param array<string, mixed> $gen
     *
     * @return array<string, mixed>
     */
    public function sanitizeDetected(array $gen): array
    {
        $design = isset($gen['design']) && is_array($gen['design']) ? $gen['design'] : $gen;
        $isDark = isset($design['is_dark'])
            && ($design['is_dark'] === true || $design['is_dark'] === 1 || $design['is_dark'] === '1' || $design['is_dark'] === 'true');

        $presets  = ThemeDesignSanitizer::schemePresets();
        $lightDef = $presets[ThemeDesignSanitizer::DEFAULT_SCHEME];
        $darkDef  = [
            'accent'    => '#6366f1', 'accent_ink' => '#ffffff', 'bg' => '#0f1115', 'surface' => '#171a21',
            'surface_2' => '#1f2330', 'text' => '#f3f4f6', 'text_muted' => '#9aa0ac', 'border' => '#2a2f3a',
        ];
        $def = $isDark ? $darkDef : $lightDef;

        $genColors = isset($design['colors']) && is_array($design['colors']) ? $design['colors'] : [];
        $colors    = [];
        foreach (ThemeDesignSanitizer::COLOR_KEYS as $k) {
            $v          = $genColors[$k] ?? '';
            $colors[$k] = ThemeDesignSanitizer::validHex($v) ? $this->normalizeHex($v) : $def[$k];
        }

        $fonts = array_keys(ThemeDesignSanitizer::FONT_STACKS);
        $font  = trim(is_scalar($design['font_family'] ?? '') ? (string) ($design['font_family'] ?? '') : '');
        if ($font === '' || !in_array($font, $fonts, true)) {
            $font = $fonts[0];
        }

        $rawSize = $design['font_size'] ?? 16;
        $size    = (int) (is_scalar($rawSize) ? $rawSize : 16);
        if ($size < ThemeDesignSanitizer::FONT_SIZE_MIN || $size > ThemeDesignSanitizer::FONT_SIZE_MAX) {
            $size = ThemeDesignSanitizer::FONT_SIZE_DEFAULT;
        }

        $name = trim(strip_tags(is_scalar($design['theme_name'] ?? '') ? (string) ($design['theme_name'] ?? '') : ''));
        $name = mb_substr($name, 0, 60);

        $notes = [];
        if (isset($design['notes']) && is_array($design['notes'])) {
            foreach ($design['notes'] as $n) {
                $s = trim(strip_tags(is_scalar($n) ? (string) $n : ''));
                if ($s !== '') {
                    $notes[] = mb_substr($s, 0, 120);
                }
                if (count($notes) >= self::DETECT_NOTES_MAX) {
                    break;
                }
            }
        }

        return [
            'colors'      => $colors,
            'font_family' => $font,
            'font_size'   => $size,
            'is_dark'     => $isDark ? 1 : 0,
            'theme_name'  => $name,
            'notes'       => $notes,
        ];
    }

    /**
     * v10 `normalizeHex:5495`：把 3/4/6/8 位十六进制规整为 6 位小写（供
     * 前端 `<input type=color>` 使用）；非 hex 原样返回（调用方已先过
     * validHex）。
     */
    public function normalizeHex(mixed $v): string
    {
        $v = strtolower(trim(is_scalar($v) ? (string) $v : ''));
        if (preg_match('/^#([0-9a-f]{3,8})$/', $v, $m) !== 1) {
            return $v;
        }
        $h   = $m[1];
        $len = strlen($h);
        if ($len === 3 || $len === 4) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        } elseif ($len >= 6) {
            $h = substr($h, 0, 6);
        }

        return '#' . $h;
    }

    /**
     * v10 `sanitizeCoverage:4932`：requirement 截 120、status 白名单（非法
     * 回 partial）、note 截 200，至多 40 条。
     *
     * @param array<string, mixed> $gen
     *
     * @return array<int, array{requirement: string, status: string, note: string}>
     */
    public function sanitizeCoverage(array $gen): array
    {
        $out     = [];
        $cov     = isset($gen['coverage']) && is_array($gen['coverage']) ? $gen['coverage'] : [];
        $allowed = ['implemented', 'partial', 'skipped'];
        foreach ($cov as $c) {
            if (!is_array($c)) {
                continue;
            }
            $req = trim(strip_tags(is_scalar($c['requirement'] ?? '') ? (string) ($c['requirement'] ?? '') : ''));
            if ($req === '') {
                continue;
            }
            // v10 `sanitizeCoverage`：缺省 status 视为 implemented；给了但不在白名单回 partial。
            $st = isset($c['status']) ? strtolower(trim(is_scalar($c['status']) ? (string) $c['status'] : '')) : 'implemented';
            if (!in_array($st, $allowed, true)) {
                $st = 'partial';
            }
            $note  = trim(strip_tags(is_scalar($c['note'] ?? '') ? (string) ($c['note'] ?? '') : ''));
            $out[] = [
                'requirement' => mb_substr($req, 0, 120),
                'status'      => $st,
                'note'        => mb_substr($note, 0, 200),
            ];
            if (count($out) >= 40) {
                break;
            }
        }

        return $out;
    }

    // ───────────────────── 目录名解析（v10 `generate:5320-5332`） ─────────────────────

    /**
     * @return array{0: string, 1: string} [dir, name]
     */
    private function resolveThemeDir(?string $uiName, ?string $uiDir, ?string $aiName, ?string $aiDir): array
    {
        $name = $this->trimName($uiName);
        if ($name === '' && $aiName !== null && $aiName !== '') {
            $name = mb_substr($aiName, 0, 60);
        }
        if ($name === '') {
            $name = 'AI Theme';
        }

        $dir = $this->normalizeRequestedDir($uiDir);
        if ($dir === '' && $aiDir !== null && $aiDir !== '') {
            $dir = preg_replace('/[^a-z0-9_-]/', '', $aiDir) ?? '';
        }
        if ($dir === '') {
            $dir = $this->slugTheme($name);
        }
        if ($dir === '' || preg_match('/^[a-z]/', $dir) !== 1) {
            $dir = 'ai' . time(); // v10 `generate:5330`
        }

        return [substr($dir, 0, 32), $name];
    }

    private function trimName(?string $name): string
    {
        return mb_substr(trim((string) $name), 0, 60);
    }

    private function normalizeRequestedDir(?string $dir): string
    {
        $dir = strtolower(trim((string) $dir));
        if ($dir === '') {
            return '';
        }

        return substr((string) preg_replace('/[^a-z0-9_-]/', '', $dir), 0, 32);
    }

    /**
     * v10 `slugTheme:4963`：由主题名派生合法目录名，失败回退 `ai<时间戳>`。
     */
    public function slugTheme(string $name): string
    {
        $s = strtolower($name);
        $s = (string) preg_replace('/[^a-z0-9]+/', '', $s);
        $s = substr($s, 0, 32);
        if ($s === '' || preg_match('/^[a-z]/', $s) !== 1) {
            $s = 'ai' . time();
        }

        return substr($s, 0, 32);
    }

    // ───────────────────── 底座 ─────────────────────

    /**
     * 当前设计草稿的主色。v10
     * `buildImagePrompt:5984` 读 `currentDraft()`：草稿 → 已发布 → 出厂默认
     * （`buildDefaults`，indigo 预设，主色恒在），其 `attributes.colors.accent`
     * 须是合法 hex，否则省略主色（返回 null）。底座主题与消毒合并同一个
     * （当前激活主题，未配置回 `default`）。
     */
    public function currentDraftAccent(): ?string
    {
        $draft = $this->baseDraft();
        if ($draft === []) {
            $draft = ['attributes' => ['colors' => ThemeDesignSanitizer::schemePresets()[ThemeDesignSanitizer::DEFAULT_SCHEME]]];
        }

        $attributes = is_array($draft['attributes'] ?? null) ? $draft['attributes'] : [];
        $colors     = is_array($attributes['colors'] ?? null) ? $attributes['colors'] : [];
        $accent     = $colors['accent'] ?? null;

        return is_string($accent) && ThemeDesignSanitizer::validHex($accent) ? $accent : null;
    }

    /**
     * v10 `createOrUpdateNewTheme:5219` 的克隆基底 = **当前激活主题**（v10
     * 是 `$this->theme`）；未配置时回 `default`。
     */
    private function baseThemeDir(): string
    {
        $active = '';
        try {
            $template = $this->configService->get('template');
            $active   = (string) ($template['active'] ?? '');
        } catch (Throwable) {
            $active = '';
        }

        return $active !== '' ? $active : 'default';
    }

    /**
     * 底座主题的当前草稿（消毒合并的目标基线；v10 是 `$this->currentDraft()`）。
     * 无草稿/已发布时返回空数组（sanitizeGeneratedDraft 会从默认色板起底）。
     *
     * @return array<string, mixed>
     */
    private function baseDraft(): array
    {
        $base = $this->baseThemeDir();
        foreach ([TemplatePackageKeys::draftKey($base), TemplatePackageKeys::publishedKey($base)] as $key) {
            try {
                $disk = Filesystem::disk('s3');
                if ($disk->fileExists($key)) {
                    /** @var mixed $decoded */
                    $decoded = json_decode((string) $disk->read($key), true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return [];
    }
}
