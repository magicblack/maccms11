<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ai\ThemeAiImageJob;
use app\common\service\ConfigService;
use app\common\service\upload\UploadService;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Queue;

/**
 * AI 生成 Logo 与默认头像。业务口径逐项照 v10
 * `ThemeDesign::gen_image`（`self-operated-site` 分支 `:5852`）：
 *
 * - `kind` 只能是 `logo`/`avatar`，**限流先于凭据检查**（与 `generate-design`/`detect`
 *   共用 {@see ThemeAiRateLimiter} 同一计数桶），凭据解析见 {@see ImageAiConfigResolver}，
 *   提示词见 {@see ThemeImagePrompt}，出站与响应处理见 {@see AiThemeImageClient}；
 * - 出口：v10 返回站点相对路径给设计器填字段，v11 落对象存储 + 附件台账，任务结果
 *   `{kind, annex_id, url}`。
 *
 * **结构差异**（偏离表）：同步阻塞改队列（`ai_task` + `ThemeAiImageJob`，队列 `ai.task`）；
 * 图片落 `UploadService::storeRemoteImage(…, null, null)`（对象存储 + 台账，`mid/rid` 为 NULL =
 * 未被引用，由 `annex:prune` 按 `upload.retain_days` 回收，站长应用到 logo/头像后才被引用）；
 * `config.upload.image_exts` 不含 `png` 时按 `upload_mime_mismatch` 失败，不静默改格式。
 *
 * 提示词在**入队时**拼好存进任务（站点名与主色取入队瞬间的值），任务里不再读易变状态；
 * 密钥不进任务记录——任务内重新解析凭据。
 */
final class ThemeAiImageService
{
    public const TASK_KIND = 'theme_image';

    private const PROMPT_VERSION = 'v1';

    /**
     * 已在 `processing` 的任务被再次投递时，只有「租约过期」才视为上一个处理者已死、可以接管：
     * 最长的一次出图（超时上限 300 秒）加上下载与落地的余量。
     */
    public const LEASE_SECONDS = ImageAiConfigResolver::TIMEOUT_MAX + 60;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly ThemeAiRateLimiter $rateLimiter,
        private readonly ThemeAiService $themeAiService,
        private readonly ImageAiConfigResolver $resolver,
        private readonly AiThemeImageClient $client,
        private readonly UploadService $uploadService,
    ) {
    }

    // ───────────────────── 入队端（控制器调用） ─────────────────────

    /**
     * v10 `gen_image:5852` 的入队段：`kind` 白名单 → 每管理员限流 → 凭据检查 → 拼提示词
     * → 入队（日调用次数上限在 `AiJobService::enqueue()` 内）。
     *
     * @throws ApiException validation_failed、too_many_requests（429，含 adminId<=0）、
     *                      theme_ai_image_disabled（403）、theme_ai_image_key_missing（422）、
     *                      ai_daily_quota_exceeded（429）
     */
    public function enqueueGenerateImage(int $adminId, string $kind, string $message): int
    {
        if (!in_array($kind, ThemeImagePrompt::KINDS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // v10 截断到 600；v11 改拒绝（偏离表：安全收紧，正常使用不受影响）。
        if (mb_strlen($message) > ThemeImagePrompt::MESSAGE_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->rateLimiter->consume($adminId);

        // 凭据只在这里检查「能不能出图」，不存进任务：任务执行时重新解析。
        $this->resolver->resolve();

        $site   = $this->configService->get('site');
        $prompt = ThemeImagePrompt::build(
            $kind,
            (string) ($site['name'] ?? ''),
            $this->themeAiService->currentDraftAccent(),
            $message,
        );

        $taskId = $this->aiJobService->enqueueWithoutTaskJob(
            $prompt,
            self::PROMPT_VERSION,
            null,
            null,
            'theme_ai',
            null,
            self::TASK_KIND,
            ['action' => 'generate_image', 'kind' => $kind],
        );
        Queue::push(ThemeAiImageJob::class, ['task_id' => $taskId], 'ai.task');

        return $taskId;
    }

    // ───────────────────── 任务内（ThemeAiImageJob 调用） ─────────────────────

    /**
     * 已在 `processing` 的任务被再次投递时能不能接着做：
     * - 上一次是可重试的瞬时错误（`attempts>0`，已 `release()` 重新投递）→ 接着做；
     * - 租约过期（上一个处理者很可能已经死了）→ 接管；
     * - 否则是并发的重复投递，跳过（避免为同一个任务调两次图片接口、扣两次费）。
     *
     * @param array<string, mixed> $task `ai_task` 行
     */
    public function mayResume(array $task): bool
    {
        if ((int) ($task['attempts'] ?? 0) > 0) {
            return true;
        }

        $updatedAt = strtotime((string) ($task['updated_at'] ?? ''));

        return $updatedAt === false || $updatedAt < time() - self::LEASE_SECONDS;
    }

    /**
     * 任务的 `result`（已落地过的结果）；没有返回 null。
     *
     * @param array<string, mixed> $task
     *
     * @return array{kind: string, annex_id: int, url: string}|null
     */
    public function storedResult(array $task): ?array
    {
        $raw = (string) ($task['result'] ?? '');
        if ($raw === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['annex_id'], $decoded['url'], $decoded['kind'])) {
            return null;
        }

        return ['kind' => (string) $decoded['kind'], 'annex_id' => (int) $decoded['annex_id'], 'url' => (string) $decoded['url']];
    }

    /**
     * 执行出图并落地：重新解析凭据 → 调图片接口 → `UploadService::storeRemoteImage(…, null, null)`。
     *
     * @param array<string, mixed> $task `ai_task` 行（`processing`）
     *
     * @return array{kind: string, annex_id: int, url: string}
     *
     * @throws ThemeAiImageException                           确定性失败
     * @throws \app\common\service\http\NetworkException      超时/连接失败/5xx
     * @throws \app\common\service\http\BlockedUrlException   端点命中 SSRF 校验
     * @throws AiTestEnvironmentBlockedException              测试环境护栏
     */
    public function execute(array $task): array
    {
        $params = $this->decodeParams($task);
        $kind   = (string) ($params['kind'] ?? '');
        if (!in_array($kind, ThemeImagePrompt::KINDS, true)) {
            throw new ThemeAiImageException('bad_params');
        }

        try {
            $credential = $this->resolver->resolve();
        } catch (ApiException $e) {
            throw new ThemeAiImageException($e->code() === ErrorCode::ThemeAiImageDisabled ? 'image_ai_disabled' : 'image_ai_key_missing');
        }

        $this->aiJobService->setChannel((int) $task['id'], AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE, $credential['model']);

        $bytes = $this->client->generate($credential, (string) $task['prompt'], $kind);

        try {
            $annex = $this->uploadService->storeRemoteImage($bytes, 'ai-' . $kind . '.png', null, null);
        } catch (ApiException $e) {
            // 例如 upload.image_exts 不含 png：写明原因，不静默改格式。
            throw new ThemeAiImageException($e->code()->value);
        }

        return [
            'kind'     => $kind,
            'annex_id' => (int) $annex['id'],
            'url'      => Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']),
        ];
    }

    /**
     * 落地后、`markDone` 之前先把结果写进 `ai_task.result`（仅 `processing` 行）：重投递看到
     * 已有结果就只补标记完成，不再调图片接口（幂等）。
     *
     * @param array{kind: string, annex_id: int, url: string} $result
     */
    public function persistResult(int $taskId, array $result): void
    {
        Db::name('ai_task')
            ->where('id', $taskId)
            ->where('status', AiJobService::STATUS_PROCESSING)
            ->update([
                'result'     => (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /** 每成功生成一张图折算的花费（分，`theme_ai.image_cost_cents`，默认 0）。 */
    public function imageCostCents(): int
    {
        return (int) ($this->configService->get('theme_ai')['image_cost_cents'] ?? 0);
    }

    /**
     * @param array<string, mixed> $task
     *
     * @return array<string, mixed>
     */
    private function decodeParams(array $task): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string) ($task['params'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }
}
