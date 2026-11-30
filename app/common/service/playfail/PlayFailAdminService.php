<?php

declare(strict_types=1);

namespace app\common\service\playfail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\VodAdminLinks;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 播放失败反馈后台管理（阶段 12「后台管理全集」计划任务包 12C）：
 * `GET/PUT /admin/play-fails*`。计数列（`fail_count`/`switch_count`）
 * 只读——它们由 `app\common\buffer\flusher\VodPlayFailFlusher` 异步累加，
 * 本类不直接改；能改的只有 `status`（处理状态 0=未处理 1=已处理，
 * 20260918001101 迁移新增）与批量清理。
 *
 *  照 v10 `Vodplayfail.php:14-65` 补齐：列表 `wd`（影片名模糊）、`order`（默认失败次数降序，`time` 最近失败）、
 * 行附影片前台链接 `vod_link`；按 ids 删除任意状态的记录（{@see self::deleteByIds()}）、清空全表（{@see self::clearAll()}）。
 */
final class PlayFailAdminService
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    private const LIST_KNOWN_KEYS = ['vod_id', 'sid', 'status', 'wd', 'fail_count_min', 'flag', 'last_fail_from', 'last_fail_to', 'order', 'page', 'per_page'];

    /** 单次清理最多处理的行数，避免一次请求扫描/删除过多行拖长响应时间。 */
    private const CLEANUP_LIMIT = 5000;

    /** 清空全表时每批删除的行数（按 id 分批，单条 DELETE 不锁太多行）。 */
    private const CLEAR_BATCH = 2000;

    public function __construct(private readonly VodAdminLinks $vodAdminLinks)
    {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        if (array_diff_key($query, array_flip(self::LIST_KNOWN_KEYS)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $builder = Db::name('vod_play_fail');

        // ：列表与批量共用同一套筛选校验（新增 fail_count_min/
        // flag/last_fail_from/last_fail_to，见 PlayFailFilter）。
        $filterRaw = array_intersect_key($query, array_flip(PlayFailFilter::ALLOWED_KEYS));
        PlayFailFilter::fromArray($filterRaw)->applyToQuery($builder);

        $order = $query['order'] ?? 'count';
        if (!in_array($order, ['count', 'time'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $order === 'time'
            ? $builder->order('last_fail_at', 'desc')
            : $builder->order('fail_count', 'desc')->order('last_fail_at', 'desc');

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();
        $links = $this->vodAdminLinks->forIds(array_map(static fn (array $row): int => (int) $row['vod_id'], $rows));

        return [
            'items'    => array_map(fn (array $row): array => $this->format($row) + ['vod_link' => $links[(int) $row['vod_id']]['link'] ?? null], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateStatus(int $id, mixed $status): array
    {
        if (!$this->strictUint($status) || !in_array((int) $status, [0, 1], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $row = Db::name('vod_play_fail')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        Db::name('vod_play_fail')->where('id', $id)->update(['status' => (int) $status]);

        $row['status'] = (int) $status;

        return $this->format($row);
    }

    /**
     * 批量清理：只清理 `status=1`（已处理）且 `last_fail_at < before` 的
     * 记录——硬编码只允许清"已处理"状态，防止误清尚待人工核实的未处理
     * 记录；`before` 必填，避免"不带条件的清空整表"。单次最多处理
     * `CLEANUP_LIMIT` 条（`LIMIT`），超出的下次再调用本端点继续清。
     *
     * **故障隔离**：先一次性 `SELECT` 出候选 id，再逐条用条件更新
     * `WHERE id=? AND status=1` 删除——`status=1` 这个前提在 `SELECT` 之后、
     * 真正删除之前，可能被另一个并发的 `PUT .../status` 请求改回
     * `status=0`（管理员发现这条其实还没处理好，撤销"已处理"标记），此时
     * 条件删除影响 0 行，记入 `failed`（原因 `status_changed`）而不是把整
     * 批判定失败；任何未预期的单行异常同样 `catch(Throwable)` 记入
     * `failed`（原因 `error`）、继续处理剩余候选，不让一条脏数据拖垮整批
     * （同 `app\common\job\Notify\PushJob` 的 per-item 故障隔离范式）。
     *
     * @return array{deleted: int, failed: array<int, array{id: int, reason: string}>}
     */
    public function cleanup(string $before): array
    {
        $before = trim($before);
        if ($before === '' || strtotime($before) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = Db::name('vod_play_fail')
            ->where('status', 1)
            ->where('last_fail_at', '<', $before)
            ->order('id', 'asc')
            ->limit(self::CLEANUP_LIMIT)
            ->column('id');

        $deleted = 0;
        $failed  = [];

        foreach ($ids as $id) {
            $id = (int) $id;

            try {
                $affected = Db::name('vod_play_fail')->where(['id' => $id, 'status' => 1])->delete();

                if ($affected > 0) {
                    $deleted++;
                } else {
                    $failed[] = ['id' => $id, 'reason' => 'status_changed'];
                }
            } catch (Throwable $e) {
                Log::record(sprintf('play-fail cleanup id=%d 失败，已跳过：%s', $id, $e->getMessage()), 'warning');
                $failed[] = ['id' => $id, 'reason' => 'error'];
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * 按 ids 删除，不看处理状态（v10 `Vodplayfail::del()` `fail_id in ids`）；不存在的 id 忽略。
     *
     * @param mixed $ids 1-1000 个正整数
     */
    public function deleteByIds(mixed $ids): int
    {
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 1000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($ids as $id) {
            if (!$this->strictPosInt($id)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return (int) Db::name('vod_play_fail')->whereIn('id', array_map('intval', $ids))->delete();
    }

    /**
     * 清空全表（v10 `Vodplayfail::del()` `all=1` → `fail_id > 0`），不论处理状态、不设上限；按 id 每批
     * {@see self::CLEAR_BATCH} 行删到空，返回删除总数。
     */
    public function clearAll(): int
    {
        $deleted = 0;
        while (true) {
            $ids = Db::name('vod_play_fail')->order('id', 'asc')->limit(self::CLEAR_BATCH)->column('id');
            if ($ids === []) {
                return $deleted;
            }
            $deleted += (int) Db::name('vod_play_fail')->whereIn('id', $ids)->delete();
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'vod_id'        => (int) $row['vod_id'],
            'vod_name'      => (string) $row['vod_name'],
            'sid'           => (int) $row['sid'],
            'nid'           => (int) $row['nid'],
            'flag'          => (string) $row['flag'],
            'fail_count'    => (int) $row['fail_count'],
            'switch_count'  => (int) $row['switch_count'],
            'first_fail_at' => $row['first_fail_at'] !== null ? (string) $row['first_fail_at'] : null,
            'last_fail_at'  => $row['last_fail_at']  !== null ? (string) $row['last_fail_at'] : null,
            'last_fail_ip'  => (string) $row['last_fail_ip'],
            'status'        => (int) $row['status'],
        ];
    }
}
