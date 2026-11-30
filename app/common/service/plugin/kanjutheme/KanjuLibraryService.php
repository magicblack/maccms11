<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\UserRecordService;
use think\facade\Db;

/** 资料库批量状态 / 同步（§2.13）。 */
final class KanjuLibraryService
{
    /** 单次同步条数上限（核心每用户写入限流 120 次/分钟，一批不超过它的一半）。 */
    private const SYNC_MAX = 50;

    public function __construct(private readonly UserRecordService $records)
    {
    }

    /**
     * @param list<int> $ids
     *
     * @return array{items: list<array<string, mixed>>}
     */
    public function status(int $userId, array $ids): array
    {
        if ($userId <= 0) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn ($v): int => (int) $v, $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['items' => []];
        }
        $rows = Db::name('user_record')
            ->where('user_id', $userId)
            ->where('mid', 1)
            ->whereIn('rid', $ids)
            ->field('rid, type')
            ->select()
            ->toArray();
        $byRid = [];
        foreach ($rows as $row) {
            $rid           = (int) $row['rid'];
            $byRid[$rid][] = (int) $row['type'];
        }
        $items = [];
        foreach ($ids as $id) {
            $types   = $byRid[$id] ?? [];
            $items[] = [
                'vod_id'    => $id,
                'favorited' => in_array(2, $types, true),
                'want'      => in_array(3, $types, true),
                'watching'  => in_array(4, $types, true),
            ];
        }

        return ['items' => $items];
    }

    /**
     * 批量写入收藏/想看/播放历史：逐条走核心 {@see UserRecordService::upsert()}，限流、播放目标校验、
     * 动态与任务打点都与 `POST /api/user/records` 同一口径（不另写 user_record）；另外只认已上架未回收的影片。
     *
     * @param array<mixed> $changes 客户端原样提交的数组，非数组/非法元素跳过
     *
     * @return array{upserted: int}
     *
     * @throws ApiException validation_failed（超过 {@see self::SYNC_MAX} 条）/ too_many_requests
     */
    public function sync(User $user, array $changes): array
    {
        if (count($changes) > self::SYNC_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $valid = [];
        foreach ($changes as $change) {
            if (!is_array($change)) {
                continue;
            }
            $vodId = (int) ($change['vod_id'] ?? 0);
            $type  = (int) ($change['type'] ?? 0);
            if ($vodId > 0 && in_array($type, [2, 3, 4], true)) {
                $valid[] = $change + ['vod_id' => $vodId, 'type' => $type];
            }
        }
        // 核心 upsert 只对播放历史校验影片存在，收藏/想看不校验；这里统一只认已上架未回收的影片
        $visible = $valid === [] ? [] : array_flip(array_map('intval', Db::name('vod')
            ->whereIn('id', array_values(array_unique(array_column($valid, 'vod_id'))))
            ->where('status', 1)
            ->whereNull('recycled_at')
            ->column('id')));

        $upserted = 0;
        foreach ($valid as $change) {
            $vodId = (int) $change['vod_id'];
            $type  = (int) $change['type'];
            if (!isset($visible[$vodId])) {
                continue;
            }
            $data = ['mid' => 1, 'type' => $type, 'rid' => $vodId];
            if ($type === 4) {
                $data['sid'] = max(1, (int) ($change['sid'] ?? 1));
                $data['nid'] = max(1, (int) ($change['nid'] ?? 1));
            }
            try {
                $this->records->upsert($user, $data);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::TooManyRequests) {
                    throw $e;
                }
                continue;
            }
            ++$upserted;
        }

        return ['upserted' => $upserted];
    }
}
