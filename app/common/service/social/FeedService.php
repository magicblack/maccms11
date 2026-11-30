<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\user\AdminUserDisplay;
use app\common\util\BatchDeleteTarget;
use think\facade\Db;

/**
 * 动态流读取（阶段 9「互动与社交」计划任务包 9E）：「自己的」与「关注的人
 * 的」两个时间线（派单原文口径；
 * 通篇提到的"某内容下的动态"时间线不在本任务包交付范围内，见交付报告
 * 「设计取舍」）。
 *
 * **游标分页**（v11 取舍：动态流是高写入表，不用 `offset`）：`dynamic.id`
 * 是真实自增列且插入顺序即时间顺序，直接拿它做游标——`cursor` 是上一页最后
 * 一条的 id，下一页取 `id < cursor` 中最新的 `limit` 条。翻页游标基于 id
 * 严格单调，新动态插入后 id 只会更大，不会插进"已经翻过去的区间"，因此
 * "旧游标翻页不重复不跳漏"是这套游标天然的性质，不需要额外补偿逻辑。
 *
 * **可见性**：按 `DynamicService::isVisible()` 逐行过滤（读取时校验方案，
 * 见该类文档）。过滤发生在按 `limit` 取到的这一页原始行之后——`next_cursor`
 * 取这一页**原始**（过滤前）最后一行的 id，不是过滤后剩余行的 id，因此
 * 不会因为某一页恰好全部不可见而跳过底下还没翻到的行；代价是某一页返回
 * 的 `items` 可能少于 `limit`（甚至为空但 `next_cursor` 非空），客户端需要
 * 按 `next_cursor` 是否为 null 判断是否翻完，不能用"这一页 items 是否为空"
 * 判断（`api-feed.md` 已写明）。
 *
 * **批量删除**（`adminDelete()`，阶段 19「运维支撑与合规收尾」计划任务
 * 包 19S，对应 v10 `Dynamics::del()`）：直接物理删 `dynamic` 行，无任何
 * 连带清理——动态本就是纯展示流水，不驱动任何计数/权限判定，删除不影响
 * 其它表，同 v10 行为。权限点 `social.delete`（新增，与 Follow 批量删除
 * 共用，见 `FollowService` 类文档）。
 */
final class FeedService
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT     = 100;

    public function __construct(private readonly DynamicService $dynamicService)
    {
    }

    /**
     * `GET /api/feed/me`：当前登录用户自己产生的动态。
     *
     * @return array{items: array<int, array<string, mixed>>, next_cursor: int|null}
     */
    public function myTimeline(int $userId, ?int $cursor, ?int $limit): array
    {
        return $this->timelineFor([$userId], $cursor, $this->normalizeLimit($limit));
    }

    /**
     * `GET /api/feed/following`：当前登录用户关注的人产生的动态，按时间
     * （即 id）倒序；关注关系解除后，被取关者的历史动态不再出现——不需要
     * 任何"取关时清理"的额外代码，`DynamicService::isVisible()` 对
     * `type=follow` 之外的其它六类动态并不检查关注关系，但本方法的候选集合
     * 本身就是"当前仍在关注的人"（`user_follow.status=1` 实时查询），
     * 取关瞬间对方就从候选集合里消失，其历史动态自然不再进入这条时间线。
     *
     * @return array{items: array<int, array<string, mixed>>, next_cursor: int|null}
     */
    public function followingTimeline(int $userId, ?int $cursor, ?int $limit): array
    {
        /** @var array<int, int> $followingIds */
        $followingIds = Db::name('user_follow')->where(['user_id' => $userId, 'status' => 1])->column('follow_uid');

        if ($followingIds === []) {
            return ['items' => [], 'next_cursor' => null];
        }

        return $this->timelineFor($followingIds, $cursor, $this->normalizeLimit($limit));
    }

    /**
     * `GET /admin/feed`：权限点 `social.read`，只读、不受任何可见性过滤——
     * 后台需要看到全部动态（含源内容已被删除/屏蔽的），用于排查与审计。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('dynamic');

        foreach (['user_id', 'mid', 'rid'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }
        if (array_key_exists('type', $query)) {
            $builder->where('type', (string) $query['type']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            // ：v10 `common/model/Dynamics.php::listData()` 带会员名（昵称优先）与头像
            'items'    => AdminUserDisplay::attach(array_map(self::format(...), $rows), 'user_id', 'user_name', 'user_portrait'),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `DELETE /admin/feed`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S，对应 v10 `Dynamics::del()`）：`{ids: int[]}` 或 `{all: true}`，形状校验（必填/
     * 去重/上限 1000）在 `BatchDeleteTarget::parse()`。直接物理删，无连带清理，见
     * 类文档「批量删除」一节。
     *
     * `$ids === null` 即 `{all:true}` 整表清空，分块删到没有行为止。
     *
     * @param array<int, int>|null $ids
     *
     * @return int 实际删除的行数
     */
    public function adminDelete(?array $ids): int
    {
        return BatchDeleteTarget::delete('dynamic', $ids);
    }

    /**
     * @param array<int, int> $userIds
     *
     * @return array{items: array<int, array<string, mixed>>, next_cursor: int|null}
     */
    private function timelineFor(array $userIds, ?int $cursor, int $limit): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('dynamic')->whereIn('user_id', $userIds);

        if ($cursor !== null) {
            $builder->where('id', '<', $cursor);
        }

        // 多取一条判断"是否还有下一页"，避免"恰好取满 limit 条但其实已经是
        // 最后一页"时误判还有更多、多打一次空转请求。
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $builder->order('id', 'desc')->limit($limit + 1)->select()->toArray();

        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);

        $nextCursor = $hasMore ? (int) $rows[count($rows) - 1]['id'] : null;

        $items = array_map(
            self::format(...),
            array_values(array_filter($rows, fn (array $row): bool => $this->dynamicService->isVisible($row))),
        );
        // ：v10 `Dynamics::feedData()` 带发起人名字（昵称优先）与头像，一页一次批量查
        $items = AdminUserDisplay::attach($items, 'user_id', 'user_name', 'user_portrait');

        return ['items' => $items, 'next_cursor' => $hasMore ? $nextCursor : null];
    }

    private function normalizeLimit(?int $limit): int
    {
        if ($limit === null) {
            return self::DEFAULT_LIMIT;
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $limit;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'type'       => (string) $row['type'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'pid'        => (int) $row['pid'],
            'text'       => (string) $row['text'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
