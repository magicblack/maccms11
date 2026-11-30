<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\task\TaskProgressService;
use app\common\service\user\AdminUserDisplay;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\Clock;
use think\facade\Db;

/**
 * 分享（阶段 9「互动与社交」计划任务包 9C「留言板 + 分享」）。
 *
 * **要求登录**（本类实现者裁定，超出派单原文的一处设计取舍，见交付报告）：
 * `share_log` 的按天去重唯一索引 `uk_user_content_day(user_id,mid,rid,
 * share_date)`（迁移 `20260910000011`）只按 `user_id` 区分身份，游客统一
 * `user_id=0`——如果允许游客分享，同一天内的第一个游客分享某内容后，
 * 当天其余所有游客对**同一内容**的分享都会被误判成"重复分享"而悄悄丢弃
 * （`user_id=0` 对所有游客共享同一去重桶）。评论/留言板的游客去重靠"每条
 * 各自一行、天然不冲突"，分享的"按天去重"却依赖一个能唯一区分个体的
 * 身份，IP 不在唯一索引里、无法替代 `user_id` 使用（迁移已经定稿不改）。
 * 因此要求登录，与 v11 取舍第 13 条「弹幕/聊天室/私信/关注/动态一律要求
 * 登录」保持同一处理方式（游客不分享，未登录提交 401 `unauthenticated`）。
 *
 * **按天去重是幂等的正常返回，不是报错**（派单原文）：用
 * `INSERT ... ON DUPLICATE KEY UPDATE id = id` 的方式，在唯一索引冲突时
 * 让这次写入"什么都不改"（MySQL 文档：受影响行数在这种情况下为 0，插入新
 * 行为 1），据此原子地区分"这是今天第一次分享"（真正新建了一行，据此触发
 * 计数）与"今天已经分享过"（0 行受影响，不重复计数），不需要先查后写的两步
 * （避免竞态），也不需要捕获数据库异常。
 *
 * **计数**（派单原文：`CounterBuffer` + flusher，不在请求内 `UPDATE`）：
 * 只对 `mid=1`（vod）内容生效——`share_log.mid` 支持全部 7 种模块
 * （同 `comment`/`gbook` 的 mid 枚举），但目前**只有 `vod` 表建过
 * `share_count` 列**（`art`/`manga`/`topic`/`actor`/`role`/`website` 均
 * 没有，见迁移 `20260910000004`/`20260910000005`/`20260910000006`/
 * `20260910000007`）。已知限制（见交付报告）：其它模块的分享只写
 * `share_log`（供 `GET /admin/share-logs` 统计与去重），不会有对应内容表
 * 列被累加——这不是遗漏，是现有 schema 里根本不存在可累加的目标列，新增
 * 6 张表的列超出本任务包范围（改动既有内容表的 schema）。
 *
 * **天粒度用服务器时区的日期**（派单原文：时钟必须可注入），经由
 * `app\common\util\Clock` 取当前时间戳、`date('Y-m-d', ...)` 按 PHP
 * 进程时区（`config/app.php` 的 `default_timezone`，全站统一时区，非
 * 每请求可变）换算成日期串写入 `share_date`。
 */
final class ShareService
{
    /** 同 `CommentService::MID_LIST`/`share_log.mid` 列注释：可分享的模块全集。 */
    private const MID_LIST = [1, 2, 3, 8, 9, 11, 12];

    private const VOD_MID = 1;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CounterBuffer $counterBuffer,
        private readonly Clock $clock,
        private readonly TaskProgressService $taskProgressService,
        private readonly DynamicService $dynamicService,
    ) {
    }

    /**
     * `POST /api/share`：记录一次分享，按天去重，`mid=1` 时异步累加
     * `vod.share_count`。
     *
     * @param array<string, mixed> $data 已经过 `ShareCreateValidate` 的请求体
     *
     * @throws ApiException unauthenticated / validation_failed / too_many_requests
     */
    public function store(?User $user, string $ip, array $data): void
    {
        if ($user === null) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        $mid      = (int) $data['mid'];
        $rid      = (int) $data['rid'];
        $platform = (string) $data['platform'];

        if (!in_array($mid, self::MID_LIST, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg      = $this->configService->get('share');
        $timespan = (int) $cfg['timespan'];
        if ($timespan > 0) {
            $this->rateLimiter->assert('share_post', 'user:' . $user->id, 1, $timespan);
        }

        $now       = (int) $this->clock->now();
        $shareDate = date('Y-m-d', $now);

        /** @var \think\db\Query $query */
        $query    = Db::name('share_log');
        $affected = $query->duplicate(['id' => Db::raw('id')])->insert([
            'user_id'    => $user->id,
            'mid'        => $mid,
            'rid'        => $rid,
            'platform'   => $platform,
            'ip'         => $ip,
            'share_date' => $shareDate,
            'created_at' => date('Y-m-d H:i:s', $now),
        ]);

        // affected=0 表示唯一索引冲突（今天已经分享过，MySQL 对
        // `ON DUPLICATE KEY UPDATE` 把目标列设成与当前值相同时，受影响行数
        // 就是 0）——本次不是"新分享"，不重复计数。
        if ($affected > 0 && $mid === self::VOD_MID) {
            $this->counterBuffer->incr('vod_share_count', (string) $rid, 'share_count', 1);
        }

        // P2c U3：照 v10 `Share::record()`——`saveData()` 返回 code=1（含当天重复分享
        // 命中去重时同样返回 code=1）就触发任务进度 `addProgress($uid,'share_vod',1)`，
        // 与 mid 无关（v10 对 art/topic 等模块的分享同样计入）。原「只在当天首次分享
        // 真正计数时打点」的 v11 收紧撤销；打点仍是旁路（`increment()` 内部吞异常）。
        $this->taskProgressService->increment($user->id, TaskProgressService::ACTION_SHARE);

        if ($affected > 0) {
            // 19L-5 批次六 D54 附（原「未实现，已知限制」，本批次补齐）：
            // v10 `ShareLog::saveData()` 分享成功后额外写一条
            // `Dynamics::saveData()` 动态流记录；v11 等价物是经
            // {@see DynamicService::record()} 写一条 `type='share'` 的
            // `dynamic` 行，同样只在当天首次分享（真正新建了 `share_log`
            // 行）时写，与上面 `share_count` 累加共用同一个 `$affected > 0`
            // 幂等判断，重复分享不会重复写动态。`type='share'` 恒可见
            // （{@see DynamicService::isVisible()} 的 `'share' => true`
            // 分支），不需要 `extra['source_id']`。
            $this->dynamicService->record($user->id, 'share', $mid, $rid);
        }
    }

    /**
     * `GET /admin/share-logs`：只读列表 + 按 `mid`/`rid`/`platform` 统计
     * 总数，权限点 `share.read`。
     *
     * @param array<string, mixed> $query 已经过 `ShareLogAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('share_log');

        foreach (['mid', 'rid', 'user_id'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }
        if (array_key_exists('platform', $query) && (string) $query['platform'] !== '') {
            $builder->where('platform', (string) $query['platform']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            // ：v10 `common/model/ShareLog.php::listData()` 带会员名（昵称优先）与头像
            'items'    => AdminUserDisplay::attach(array_map(self::formatAdmin(...), $rows), 'user_id', 'user_name', 'user_portrait'),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `DELETE /admin/share-logs`：照 v10 ShareLog::del() 物理删除分享日志。
     * ids 形态支持单条/批量；all 形态可附带 mid/rid/platform 条件，空条件
     * 即清空全表。删除日志不回写分享计数、不删除动态，保持 v10 结果。
     *
     * @param array<int, int> $ids
     * @param array<string, int|string> $filters
     */
    public function adminDelete(array $ids = [], bool $all = false, array $filters = []): int
    {
        $query = Db::name('share_log');
        if (!$all) {
            return $ids === [] ? 0 : (int) $query->whereIn('id', array_values(array_unique($ids)))->delete();
        }

        foreach (['mid', 'rid', 'user_id'] as $key) {
            if (array_key_exists($key, $filters)) {
                $query->where($key, (int) $filters[$key]);
            }
        }
        if (array_key_exists('platform', $filters) && (string) $filters['platform'] !== '') {
            $query->where('platform', (string) $filters['platform']);
        }

        // 恒带一个条件：空条件（或筛选值为空串被忽略）即清空全表，ORM 拒绝无 WHERE 的 DELETE
        $query->where('id', '>', 0);

        return (int) $query->delete();
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatAdmin(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'platform'   => (string) $row['platform'],
            'ip'         => (string) $row['ip'],
            'share_date' => (string) $row['share_date'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * 19L-5 批次六（v10 旧入口兼容 G2 互动社交）D54：v10 源码
     * `ShareLog::_checkContentExists($mid, $rid)` 的等价物——只给
     * `app\common\service\legacyapi\LegacyShareApiService::record()` 用，
     * **不接入原生 `store()`**（原生 `POST /api/share` 派单原文只要求校验
     * `mid` 在 {@see self::MID_LIST} 内，从未要求校验 `rid` 对应的内容真的
     * 存在；v10 有这一层校验，v11 原生端点没有，属于本任务包新增的
     * v11-missing 能力，只补在兼容层）。
     *
     * v10 `table_map` 只覆盖 5 个模块（`vod`/`art`/`topic`/`actor`/
     * `manga`），比 {@see self::MID_LIST} 的 7 个模块窄——v10 从未支持过
     * `role`(9)/`website`(11) 的分享内容存在性校验，这里照抄 v10 的窄表，
     * 不用 v11 更宽的 `MID_LIST`。
     *
     * @param int $mid v10 窄表未覆盖的模块（9/11）一律返回 false（v10 对应
     *                 行为：`table_map` 查不到直接 `return false`）
     */
    public function legacyContentExists(int $mid, int $rid): bool
    {
        $table = match ($mid) {
            1       => 'vod',
            2       => 'art',
            3       => 'topic',
            8       => 'actor',
            12      => 'manga',
            default => null,
        };
        if ($table === null) {
            return false;
        }

        /** @var \think\db\Query $query */
        $query = Db::name($table);

        return $query->where('id', $rid)->find() !== null;
    }

    /**
     * 19L-5 批次六 D54：v10 源码 `Share::history()`/`ShareLog::listData()`
     * 的等价物——v11-missing 能力，只给兼容层用。**只返回调用者自己的
     * 分享记录**（v10 源码 `listData()` 的既有安全注释：`history` 动作
     * 自己拼 `$where = ['user_id' => $user_id]`，`user_id` 取自登录态，
     * 不接受调用方传参覆盖——同一处 IDOR 防线原样照抄，本方法不接受
     * 外部 `user_id` 参数，只接受调用方已解析出的登录用户 id）。
     *
     * 分页夹取（v10 源码同款 clamp 语义，非拒绝式）：`page = max(1, ...)`，
     * `limit = min(100, max(1, ...))`。排序按 `created_at desc`（v10
     * `share_time desc` 的等价列）。
     *
     * `user_name`/`user_portrait` 取当前用户自己这一行（v10 源码按
     * `user_id` 批量查 `user` 表装饰每一行的 `user_name`/`user_portrait`，
     * 本方法的结果集只属于同一个 `user_id`，等价于装饰同一份用户信息）。
     * 头像沿用 D37（已改回 v10（作者 2026-10-08 裁定，）：无头像输出 v10 默认图，见 {@see LegacyUserPortrait}）。
     *
     * @return array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>}
     */
    public function legacyHistoryForUser(int $userId, int $page, int $limit): array
    {
        $page  = max(1, $page);
        $limit = min(100, max(1, $limit));

        /** @var \think\db\Query $builder */
        $builder = Db::name('share_log')->where('user_id', $userId);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $limit)->select()->toArray();

        /** @var \think\db\Query $userQuery */
        $userQuery = Db::name('user');
        $userRow   = $userQuery->where('id', $userId)->field(['name', 'nick_name', 'portrait'])->find();
        $userName  = '';
        $portrait  = '';
        if ($userRow !== null) {
            $userName = ((string) $userRow['nick_name']) !== '' ? (string) $userRow['nick_name'] : (string) $userRow['name'];
            $portrait = (string) $userRow['portrait'];
        }

        $list = array_map(static function (array $row) use ($userId, $userName, $portrait): array {
            return [
                'share_id'       => (int) $row['id'],
                'user_id'        => $userId,
                'share_mid'      => (int) $row['mid'],
                'share_rid'      => (int) $row['rid'],
                'share_platform' => (string) $row['platform'],
                'share_ip'       => (string) $row['ip'],
                'share_day'      => (int) str_replace('-', '', (string) $row['share_date']),
                'share_time'     => (string) $row['created_at'] !== '' ? strtotime((string) $row['created_at']) : 0,
                'user_name'      => $userName,
                'user_portrait'  => LegacyUserPortrait::of($portrait),
            ];
        }, $rows);

        return [
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
            'list'  => $list,
        ];
    }
}
