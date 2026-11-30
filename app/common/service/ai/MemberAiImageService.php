<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ai\MemberAiImageJob;
use app\common\service\ConfigService;
use app\common\service\upload\UploadService;
use app\common\util\FormatCharGuard;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Queue;

/**
 * 会员 AI 文生图。v10 无此能力，出厂关闭（`config.ai.member_image_enabled`）。
 *
 * - **任务**：复用 `ai_task`（`task_kind = member_image`，scope `ai`，站点级日调用次数上限在 `AiJobService::enqueue()` 内照旧生效）；
 *   归属与扣费流水在 `ai_member_image`。出图在队列 `ai.task.member` 的 {@see MemberAiImageJob} 里做，请求内不出图；
 *   `GET` 只读，不推进任何状态（参考站 `KanjuAiImageService` 在轮询里同步「处理」，v11 不这样做）。
 * - **凭据**：{@see ImageAiConfigResolver}（`ai_cover` 优先，其次 `theme_ai` 的图像凭据），入队时只检查可用，任务内重新解析，不存进任务。
 * - **额度**：创建时 `AiMemberQuotaService::charge(…, 'ai_image')`，与任务写入同一事务；任务终态失败时按 `ledger_id` 退还。
 * - **并发**：同一会员进行中（queued/running）的任务数不超过 `member_image_concurrency`；事务里先锁会员行，同一会员的创建请求串行，
 *   统计与插入之间不会被并发请求插队。
 * - **产物**：`UploadService::storeRemoteImage(…, null, null)`（对象存储 + 附件台账，未被引用，按 `upload.retain_days` 回收），不写节点本地磁盘。
 */
final class MemberAiImageService
{
    public const TASK_KIND = 'member_image';

    private const PROMPT_VERSION = 'v1';

    /** `GET /api/ai/images/statuses` 一次最多查询的任务数。 */
    public const STATUSES_MAX = 50;

    /** 已在 processing 的任务被再次投递时，租约过期才接管（同 {@see ThemeAiImageService::LEASE_SECONDS}）。 */
    public const LEASE_SECONDS = ImageAiConfigResolver::TIMEOUT_MAX + 60;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly AiMemberQuotaService $quotaService,
        private readonly ImageAiConfigResolver $resolver,
        private readonly AiThemeImageClient $client,
        private readonly UploadService $uploadService,
    ) {
    }

    /** 会员文生图是否开启（`config.ai.member_image_enabled`）。 */
    public function enabled(): bool
    {
        return (bool) ($this->configService->get('ai')['member_image_enabled'] ?? false);
    }

    /** prompt 字数上限（`config.ai.member_image_prompt_max`）。 */
    public function promptMax(): int
    {
        return max(1, (int) $this->configService->get('ai')['member_image_prompt_max']);
    }

    /**
     * 会话消息里存的出图任务换成最新状态：不是本人的、已不存在的任务原样保留入队时的样子。
     *
     * @param mixed $stored 消息 payload 的 `images`
     *
     * @return list<array<string, mixed>>
     */
    public function refreshStored(int $userId, mixed $stored): array
    {
        if (!is_array($stored) || $stored === []) {
            return [];
        }
        $ids = [];
        foreach ($stored as $item) {
            if (is_array($item) && is_int($item['id'] ?? null)) {
                $ids[] = $item['id'];
            }
        }
        $fresh = [];
        foreach ($userId > 0 && $ids !== [] ? $this->rows($userId, array_slice(array_values(array_unique($ids)), 0, self::STATUSES_MAX)) : [] as $row) {
            $fresh[$row['id']] = $row;
        }

        return array_values(array_map(static fn (mixed $item): mixed => is_array($item) && is_int($item['id'] ?? null) && isset($fresh[$item['id']]) ? $fresh[$item['id']] : $item, $stored));
    }

    /**
     * `POST /api/ai/images`。返回新任务的公开视图（`status = queued`）。
     *
     * @return array{id: int, status: string, url: string|null, error: string|null, thread_id: string|null, created_at: string}
     *
     * @throws ApiException ai_member_image_disabled（403）、validation_failed（422）、theme_ai_image_disabled / theme_ai_image_key_missing（凭据不可用）、
     *                      ai_member_image_busy（429）、ai_member_quota_exceeded（429）、ai_daily_quota_exceeded（429）
     */
    public function create(int $userId, string $prompt, ?string $threadId): array
    {
        $cfg = $this->configService->get('ai');
        if (!$this->enabled()) {
            throw new ApiException(ErrorCode::AiMemberImageDisabled);
        }
        $prompt = trim($prompt);
        if ($prompt === '' || mb_strlen($prompt) > (int) $cfg['member_image_prompt_max'] || FormatCharGuard::hasDisallowedMultilineChar($prompt)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($threadId !== null && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $threadId) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 凭据只在这里检查「能不能出图」，不存进任务：任务执行时重新解析。
        $this->resolver->resolve();

        $concurrency = (int) $cfg['member_image_concurrency'];
        $taskId      = (int) Db::transaction(function () use ($userId, $prompt, $threadId, $concurrency): int {
            // 锁会员行：同一会员的创建请求在此排队，「统计进行中 → 插入」之间不会被并发请求插队。
            Db::name('user')->where('id', $userId)->lock(true)->value('id');
            if ($this->activeCount($userId) >= $concurrency) {
                throw new ApiException(ErrorCode::AiMemberImageBusy);
            }

            $taskId   = $this->aiJobService->enqueueWithoutTaskJob($prompt, self::PROMPT_VERSION, null, null, 'ai', null, self::TASK_KIND, $threadId === null ? [] : ['thread_id' => $threadId]);
            $ledgerId = $this->quotaService->charge($userId, 'ai_image', 1, 'ai_task', (string) $taskId);
            Db::name('ai_member_image')->insert([
                'task_id'    => $taskId,
                'user_id'    => $userId,
                'ledger_id'  => $ledgerId,
                'thread_id'  => $threadId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            return $taskId;
        });
        Queue::push(MemberAiImageJob::class, ['task_id' => $taskId], 'ai.task.member');

        return $this->show($userId, $taskId);
    }

    /**
     * `GET /api/ai/images/{id}`：只读，只能看自己的任务（别人的或不存在 404）。
     *
     * @return array{id: int, status: string, url: string|null, error: string|null, thread_id: string|null, created_at: string}
     */
    public function show(int $userId, int $id): array
    {
        $rows = $this->rows($userId, [$id]);
        if ($rows === []) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $rows[0];
    }

    /**
     * `GET /api/ai/images/statuses?ids=`：只读批量；不是本人的、不存在的 id 不出现在结果里，按请求顺序返回。
     *
     * @param list<int> $ids
     *
     * @return list<array{id: int, status: string, url: string|null, error: string|null, thread_id: string|null, created_at: string}>
     */
    public function statuses(int $userId, array $ids): array
    {
        if ($ids === [] || count($ids) > self::STATUSES_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->rows($userId, array_values(array_unique($ids)));
    }

    // ───────────────────── 任务内（MemberAiImageJob 调用） ─────────────────────

    /** @param array<string, mixed> $task `ai_task` 行 */
    public function mayResume(array $task): bool
    {
        if ((int) ($task['attempts'] ?? 0) > 0) {
            return true;
        }
        $updatedAt = strtotime((string) ($task['updated_at'] ?? ''));

        return $updatedAt === false || $updatedAt < time() - self::LEASE_SECONDS;
    }

    /**
     * 已落地过的结果（重投递时只补标记完成，不再出图）；没有返回 null。
     *
     * @param array<string, mixed> $task
     *
     * @return array{annex_id: int, url: string}|null
     */
    public function storedResult(array $task): ?array
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string) ($task['result'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['annex_id'], $decoded['url'])) {
            return null;
        }

        return ['annex_id' => (int) $decoded['annex_id'], 'url' => (string) $decoded['url']];
    }

    /**
     * 出图并落地：重新解析凭据 → 调图片接口 → 对象存储 + 附件台账。
     *
     * @param array<string, mixed> $task `ai_task` 行（processing）
     *
     * @return array{annex_id: int, url: string}
     *
     * @throws ThemeAiImageException                         确定性失败
     * @throws \app\common\service\http\NetworkException    超时/连接失败/5xx
     * @throws \app\common\service\http\BlockedUrlException 端点命中 SSRF 校验
     * @throws AiTestEnvironmentBlockedException            测试环境护栏
     */
    public function execute(array $task): array
    {
        try {
            $credential = $this->resolver->resolve();
        } catch (ApiException $e) {
            throw new ThemeAiImageException($e->code() === ErrorCode::ThemeAiImageDisabled ? 'image_ai_disabled' : 'image_ai_key_missing');
        }
        $this->aiJobService->setChannel((int) $task['id'], AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE, $credential['model']);

        $bytes = $this->client->generate($credential, (string) $task['prompt'], self::TASK_KIND);

        try {
            $annex = $this->uploadService->storeRemoteImage($bytes, 'ai-member.png', null, null);
        } catch (ApiException $e) {
            throw new ThemeAiImageException($e->code()->value);
        }

        return ['annex_id' => (int) $annex['id'], 'url' => Filesystem::disk((string) $annex['disk'])->url((string) $annex['path'])];
    }

    /**
     * 落地后、`markDone` 之前先写结果（仅 processing 行），重投递看到已有结果就不再出图。
     *
     * @param array{annex_id: int, url: string} $result
     */
    public function persistResult(int $taskId, array $result): void
    {
        Db::name('ai_task')
            ->where('id', $taskId)
            ->where('status', AiJobService::STATUS_PROCESSING)
            ->update(['result' => (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** 任务终态失败：退还创建时扣的会员额度（退还是条件更新，重复调用只退一次）。 */
    public function refund(int $taskId): void
    {
        $ledgerId = (int) Db::name('ai_member_image')->where('task_id', $taskId)->value('ledger_id');
        $this->quotaService->refund($ledgerId);
    }

    /** 该会员 queued/running 的任务数。 */
    private function activeCount(int $userId): int
    {
        /** @var \think\db\Query $query */
        $query = Db::name('ai_member_image');

        return (int) $query->alias('m')
            ->join('ai_task t', 't.id = m.task_id')
            ->where('m.user_id', $userId)
            ->whereIn('t.status', [AiJobService::STATUS_QUEUED, AiJobService::STATUS_PROCESSING])
            ->count();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array{id: int, status: string, url: string|null, error: string|null, thread_id: string|null, created_at: string}>
     */
    private function rows(int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var \think\db\Query $query */
        $query = Db::name('ai_member_image');
        $rows  = $query->alias('m')
            ->join('ai_task t', 't.id = m.task_id')
            ->where('m.user_id', $userId)
            ->whereIn('m.task_id', $ids)
            ->field('m.task_id, m.thread_id, m.created_at, t.status, t.result')
            ->select()
            ->toArray();
        $byId = [];
        foreach ($rows as $row) {
            $status = (int) $row['status'];
            $result = $status === AiJobService::STATUS_DONE ? $this->storedResult($row) : null;

            $byId[(int) $row['task_id']] = [
                'id'     => (int) $row['task_id'],
                'status' => match ($status) {
                    AiJobService::STATUS_QUEUED     => 'queued',
                    AiJobService::STATUS_PROCESSING => 'running',
                    AiJobService::STATUS_DONE       => 'succeeded',
                    default                         => 'failed',
                },
                'url' => $result['url'] ?? null,
                // 失败原因只给粗分类：服务商原文可能含内部细节，不对会员展示。
                'error'      => $status           === AiJobService::STATUS_FAILED ? 'generation_failed' : null,
                'thread_id'  => $row['thread_id'] === null ? null : (string) $row['thread_id'],
                'created_at' => date(DATE_ATOM, (int) strtotime((string) $row['created_at'])),
            ];
        }

        return array_values(array_filter(array_map(static fn (int $id): ?array => $byId[$id] ?? null, $ids)));
    }
}
