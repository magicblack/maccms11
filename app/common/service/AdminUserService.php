<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;
use app\common\util\PasswordPolicy;
use app\common\validate\ConcernsStrictIntegers;
use DateTimeImmutable;
use Exception;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 后台会员管理（阶段 7「用户与账号」计划任务包 7C，`/admin/users`，
 * 权限点 `user.read`/`user.manage`）。
 *
 * 只做会员账号本身的查询与管理动作：列表（筛选）、详情（含有效组/主组/
 * 画像/邀请关系摘要）、改状态（封禁/启用/待激活）、分配会员组与 VIP 到期、
 * 重置密码、新增会员、编辑基础资料（阶段 19「运维支撑与合规收尾」计划
 * 任务包 19S 新增，见下方「新增/编辑基础资料」一节）、批量删除。会员组的
 * 定义（`user_group` 表本身的 CRUD）不在本类范围，见 `UserGroupService`
 * （`/admin/user-groups`，阶段 7A）；组权限判定不在本类范围，见
 * `UserAccessService`；积分余额调整不在本类范围，见
 * `PointsLedgerService::adminAdjust()`（`POST /admin/users/{id}/points/
 * adjust`，阶段 11A）——`v10 功能对齐总表` P1-10 点名的"编辑积分"这一项
 * 由它承载，本类不重复实现。
 *
 * **响应一律不含 `password` 列**——所有查询显式 `field()` 白名单，不用
 * `select()`/`find()` 取全部列。
 *
 * **新增/编辑基础资料**（19S）：`create()`（`POST /admin/users`）/
 * `updateProfile()`（`PUT /admin/users/{id}`）只管账号名/密码（仅
 * `create()`）/昵称/QQ/邮箱/手机/头像 URL/密保问答这组"基础资料"，
 * **不接受** `status`/`group_ids`/`vip_end_at`/`points`——这四项各自已有
 * 专职端点（`updateStatus()`/`updateGroups()`/`points/adjust`），本类不
 * 重复实现一遍其中任何一段业务规则（分组的付费组+VIP到期校验、积分的
 * 记账唯一入口约束）。`nick_name`/`qq`/`email`/`phone` 的格式规则与"不做
 * 唯一性校验"口径逐字复用 `UserProfileService` 的既定常量/私有方法
 * 独立实现一份（同该类"跨域安全计数器不抽公共基类"的既有风格），保证
 * 管理员改资料与会员自服务改资料是同一套格式约束，不会出现"自服务端
 * 拒绝、管理员端放行"的分裂。
 *
 * **批量删除**（`batchDelete()`，`DELETE /admin/users`）：照 v10
 * `User::del()` 直接物理删主表一行（作者 2026-09-25 裁定，见
 *  第 1.4 节）——命中的
 * id **一律删除**，不做财务足迹检查（`points_log`/`payment_order`/
 * `cash`/`coupon_user`/`seckill_user`/`mall_order` 等财务记录同 v10 一样
 * 保留不动，删除后这些记录会失去会员归属，这是本次裁定明确接受的后果，
 * 不是遗漏）。`AdminUserService` 早前版本曾加过一道"命中财务足迹即跳过"
 * 的护栏（阶段 18R 已有先于本批次存在的"不提供批量删除"决定，理由正是
 * 这一点），该护栏已按裁定移除，响应也不再有 `blocked` 字段。**仍然清理
 * `user_group_map`**（v10 没有这张表，`group_id` 是 `user` 表内联 CSV 列
 * 随主表一起消失，v11 拆表后不清理会留下"组仍被已删除会员引用"的幽灵行，
 * 让 `UserGroupService::delete()` 的 `user_group_in_use` 检查对着不存在
 * 的会员永久拒绝删除该组——这是纯粹由 v11 表拆分引入的新问题，v10 没有
 * 对应场景可参照，不属于本次裁定覆盖的范围，继续按"结构分解产生的孤儿
 * 引用必须清理"处理）；不清理 `user_profile`/`user_record`/`user_follow`/
 * `user_access_log`/`dynamic`/`user_pm`——这些在 v10 同样是独立表且
 * `delData()` 同样不清理它们，保持与 v10 一致的"孤儿数据不管"。
 */
final class AdminUserService
{
    use ConcernsStrictIntegers;

    /** `GET /admin/users` 查询参数允许的筛选键（`page`/`per_page` 由控制器单独处理，不在这里）。 */
    private const ALLOWED_LIST_FILTER_KEYS = [
        'name', 'nick_name', 'status', 'group_id', 'vip_end_from', 'vip_end_to', 'created_from', 'created_to',
    ];

    private const ALLOWED_STATUS_VALUES = [0, 1, 2];

    /** `PUT /admin/users/{id}/status` 请求体允许的顶层键。 */
    private const ALLOWED_STATUS_KEYS = ['status'];

    /** 封禁状态：必须同步调用 `UserAuthService::invalidateAllTokens()`（计划明确要求）。 */
    private const STATUS_BANNED = 2;

    /** `PUT /admin/users/{id}/groups` 请求体允许的顶层键。 */
    private const ALLOWED_GROUPS_KEYS = ['group_ids', 'primary_group_id', 'vip_end_at'];

    /**
     * 游客组：任何情况下都不能分配给会员（独立审核 P3→做）——组 1 是
     * `UserAccessService` 给「无任何组映射」的登录会员/游客兜底用的语义占位，
     * 不是一个可以被主动挑选的"套餐"，选它没有业务意义，且一旦允许会跟
     * "无映射行时视为组 2"的取舍 1 混淆判断。存在且 `status=1`（出厂默认
     * 不会被停用）也照样拒绝，独立于 `assertGroupsExistAndActive()` 的
     * 存在性/启用性判断。
     */
    private const GUEST_GROUP_ID = 1;

    /**
     * 与 `UserAccessService::effectiveGroupIds()` 的取舍 1 同一条界线：
     * `group_id<=2`（游客/默认会员）免费，不看 `vip_end_at`；`>2` 视为付费组，
     * 必须 `vip_end_at` 有效（未过期）才计入有效组。分配组时如果这里选了付费
     * 组却没有有效到期时间，判定阶段会静默失效（映射行还在，只是不算数），
     * 容易造成"后台看着分了组，前台却没生效"的误解，所以在写入前直接挡（独立
     * 审核 P2）。
     */
    private const FREE_GROUP_MAX_ID = 2;

    /** `PUT /admin/users/{id}/password` 请求体允许的顶层键。 */
    private const ALLOWED_PASSWORD_KEYS = ['new_password'];

    /** 与 `user_group.id`（smallint unsigned）合法区间一致。 */
    private const MAX_GROUP_ID = 65535;

    /** 与 `user` 表列宽一致的响应字段（不含 `password`）。 */
    private const USER_FIELDS = [
        'id', 'name', 'nick_name', 'qq', 'email', 'phone', 'status',
        'points', 'points_froze', 'vip_end_at', 'pid', 'pid_2', 'pid_3',
        'invite_code', 'invite_count', 'login_count', 'login_at', 'last_login_at',
        'created_at', 'updated_at',
    ];

    /** `POST /admin/users` 请求体允许的顶层键（见类文档「新增/编辑基础资料」）。 */
    private const ALLOWED_CREATE_KEYS = [
        'name', 'password', 'nick_name', 'qq', 'email', 'phone', 'status', 'portrait', 'question', 'answer',
    ];

    /** `PUT /admin/users/{id}` 请求体允许的顶层键，比 `ALLOWED_CREATE_KEYS` 少 `password`、多不了别的。 */
    private const ALLOWED_PROFILE_KEYS = [
        'name', 'nick_name', 'qq', 'email', 'phone', 'portrait', 'question', 'answer',
    ];

    /** 与 `user.name`（`string` limit 30）列宽一致。 */
    private const NAME_MAX_LENGTH = 30;

    /** 与 `user.portrait`/`question`/`answer`（`string` limit 255）列宽一致。 */
    private const TEXT_255_MAX_LENGTH = 255;

    /** 与 `user.email`（`string` limit 120）列宽一致，逐字复用 `UserProfileService::EMAIL_MAX_LENGTH`。 */
    private const EMAIL_MAX_LENGTH = 120;

    /**
     * QQ/手机号格式，逐字复用 `UserProfileService::QQ_PATTERN`/`PHONE_PATTERN`
     * （类文档「新增/编辑基础资料」一节已说明为什么独立维护一份而不是共用）。
     */
    private const QQ_PATTERN    = '/^\d{5,15}$/';
    private const PHONE_PATTERN = '/^\d{5,20}$/';

    public function __construct(
        private readonly UserAccessService $userAccessService,
        private readonly UserAuthService $userAuthService,
        private readonly UserInviteService $userInviteService,
    ) {
    }

    /**
     * @param array<string, mixed> $query GET 查询参数（`page`/`per_page` 已由控制器摘除）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     *
     * @throws ApiException validation_failed
     */
    public function list(array $query, int $page, int $perPage): array
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, self::ALLOWED_LIST_FILTER_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $builder = Db::name('user');

        if (array_key_exists('name', $query)) {
            $name = $this->assertFilterString($query['name']);
            if ($name !== '') {
                $builder->whereLike('name', '%' . self::escapeLike($name) . '%');
            }
        }

        // ：评论/留言署名是昵称快照，按当前 `nick_name` 找人；与 `name` 同时给出时两者都要满足。
        if (array_key_exists('nick_name', $query)) {
            $nickName = $this->assertFilterString($query['nick_name']);
            if ($nickName !== '') {
                $builder->whereLike('nick_name', '%' . self::escapeLike($nickName) . '%');
            }
        }

        if (array_key_exists('status', $query)) {
            $builder->where('status', $this->assertStatus($query['status']));
        }

        if (array_key_exists('group_id', $query)) {
            if (!$this->strictPosInt($query['group_id']) || (int) $query['group_id'] > self::MAX_GROUP_ID) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            /** @var array<int, int> $userIds */
            $userIds = array_map('intval', Db::name('user_group_map')->where('group_id', (int) $query['group_id'])->column('user_id'));
            if ($userIds === []) {
                return ['items' => [], 'total' => 0];
            }
            $builder->whereIn('id', $userIds);
        }

        $vipFrom = array_key_exists('vip_end_from', $query) ? $this->parseFilterDateTime($query['vip_end_from']) : null;
        $vipTo   = array_key_exists('vip_end_to', $query) ? $this->parseFilterDateTime($query['vip_end_to']) : null;
        if ($vipFrom !== null && $vipTo !== null && $vipFrom > $vipTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($vipFrom !== null) {
            $builder->where('vip_end_at', '>=', $vipFrom);
        }
        if ($vipTo !== null) {
            $builder->where('vip_end_at', '<=', $vipTo);
        }

        $createdFrom = array_key_exists('created_from', $query) ? $this->parseFilterDateTime($query['created_from']) : null;
        $createdTo   = array_key_exists('created_to', $query) ? $this->parseFilterDateTime($query['created_to']) : null;
        if ($createdFrom !== null && $createdTo !== null && $createdFrom > $createdTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($createdFrom !== null) {
            $builder->where('created_at', '>=', $createdFrom);
        }
        if ($createdTo !== null) {
            $builder->where('created_at', '<=', $createdTo);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->field(self::USER_FIELDS)->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        if ($rows === []) {
            return ['items' => [], 'total' => $total];
        }

        $userIds     = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $groupIdsMap = $this->fetchGroupIdsByUser($userIds);

        $items = array_map(
            fn (array $row): array => $this->formatSummary($row, $groupIdsMap[(int) $row['id']] ?? []),
            $rows,
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = $this->findOrFail($id);

        $summary = $this->formatSummary($row, $this->fetchGroupIdsByUser([$id])[$id] ?? []);

        return array_merge($summary, [
            'primary_group_id'    => $this->userAccessService->primaryGroupId($id),
            'effective_group_ids' => $this->userAccessService->effectiveGroupIds($id),
            'profile'             => $this->formatProfile($id),
        ]);
    }

    /**
     * 改状态：0=待激活 1=正常 2=封禁。封禁必须同步使该会员当前全部 token
     * 立即失效（计划明确要求核对接上）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found
     */
    public function updateStatus(int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_STATUS_KEYS);

        if (!array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $status = $this->assertStatus($data['status']);

        $this->findOrFail($id);
        $this->applyStatus($id, $status, 'updateStatus');

        return $this->detail($id);
    }

    /**
     * `PUT /admin/users/batch-status`（阶段 18R「列表筛选参数与批量操作」
     * 计划 #19 节）：批量改状态，复用 `applyStatus()`——与单条
     * `updateStatus()` 走同一段业务规则（封禁必须同步失效会话），不绕过
     * Service 直接 `update()`。不存在的 id 忽略，只对实际存在的行生效；
     * `ids` 去重后逐个处理，返回实际影响的会员数。写审计日志由全局中间件
     * `AdminAuditLogger` 自动完成，不需要在这里手写。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际影响的会员数（不含不存在的 id）
     */
    public function batchStatus(array $ids, int $status): int
    {
        $status = $this->assertStatus($status);

        $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
        if ($uniqueIds === []) {
            return 0;
        }

        /** @var array<int, int> $existingIds */
        $existingIds = array_map('intval', Db::name('user')->whereIn('id', $uniqueIds)->column('id'));

        foreach ($existingIds as $existingId) {
            $this->applyStatus($existingId, $status, 'batchStatus');
        }

        return count($existingIds);
    }

    /**
     * `updateStatus()`/`batchStatus()` 共用的唯一实现：写状态列 + 封禁时
     * 同步失效会话。只构建写入与副作用，不做校验/查详情——那是各自调用方
     * 的关注点（`updateStatus()` 要返回详情，`batchStatus()` 只要影响数）。
     */
    private function applyStatus(int $id, int $status, string $action): void
    {
        Db::name('user')->where('id', $id)->update([
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        if ($status === self::STATUS_BANNED) {
            $this->invalidateTokensOrLog($id, $action);
        }
    }

    /**
     * 分配会员组与 VIP 到期：`group_ids` 全量替换 `user_group_map`（必须
     * 提供，逐个校验对应会员组存在且 `status=1`，且不含游客组 id=1——独立
     * 审核 P3→做），可选 `primary_group_id`（必须是 `group_ids` 之一，写
     * `sort=0`），可选 `vip_end_at`（字符串可解析日期或 `null` 清空）。
     * `group_ids` 含付费组（id>2）时，最终生效的 `vip_end_at`（本次请求提供
     * 的，否则沿用库里已有值）必须非空且未过期，否则 422
     * validation_failed（独立审核 P2，契约口径）。写入后前台下一次请求即读
     * 到新数据——`UserAccessService::effectiveGroupIds()` 每次都现查
     * `user_group_map`/`user.vip_end_at`，不缓存逐用户结果，不需要额外的
     * 缓存失效动作。
     *
     * 已知 TOCTOU（独立审核 P3，记录不改）：`assertGroupsExistAndActive()`
     * 的存在性/启用性检查在写事务之外，理论上检查通过后、事务提交前那个组
     * 被另一个后台请求停用/删除，写入的映射行会指向一个此刻已失效的组。
     * 后果止步于"多了一行不计入有效组的映射"——`UserAccessService` 判定时
     * 现查 `user_group.status`，天然会把它过滤掉，不会造成越权，代价是换成
     * 悲观锁/`SELECT ... FOR UPDATE` 换取的一致性收益，对这个后台低频操作
     * 不成比例，暂不处理。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / user_group_invalid / not_found
     */
    public function updateGroups(int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_GROUPS_KEYS);
        $row = $this->findOrFail($id);

        if (!array_key_exists('group_ids', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $groupIds = $this->assertGroupIds($data['group_ids']);

        $primaryGroupId = null;
        if (array_key_exists('primary_group_id', $data)) {
            if (!$this->strictPosInt($data['primary_group_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $primaryGroupId = (int) $data['primary_group_id'];
            if (!in_array($primaryGroupId, $groupIds, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        } elseif ($groupIds !== []) {
            $primaryGroupId = $groupIds[0];
        }

        $vipEndAtProvided = array_key_exists('vip_end_at', $data);
        $vipEndAt         = $vipEndAtProvided ? $this->assertVipEndAt($data['vip_end_at']) : null;

        if ($groupIds !== []) {
            $this->assertGroupsExistAndActive($groupIds);
        }

        // 独立审核 P2：group_ids 里只要出现一个付费组（id>2），最终生效的
        // vip_end_at（本次请求提供的，否则沿用库里已有的）必须非空且未来，
        // 否则 422——不然分配会当场被 UserAccessService::effectiveGroupIds()
        // 的判定过滤掉，后台看着分了组、前台却不生效。
        $hasPaidGroup = false;
        foreach ($groupIds as $groupId) {
            if ($groupId > self::FREE_GROUP_MAX_ID) {
                $hasPaidGroup = true;

                break;
            }
        }
        if ($hasPaidGroup) {
            $effectiveVipEndAt = $vipEndAtProvided ? $vipEndAt : ($row['vip_end_at'] === null ? null : (string) $row['vip_end_at']);
            if ($effectiveVipEndAt === null || strtotime($effectiveVipEndAt) <= time()) {
                // ：专门错误码，后台能提示「包时截止时间必须晚于当前时间」而不是笼统的参数校验失败（v10 同义文案）。
                throw new ApiException(ErrorCode::UserVipEndAtMustFuture);
            }
        }

        // 主组（primaryGroupId）排在最前、写 sort=0，其余按提交顺序（排除
        // 主组）依次写 sort=1,2,...——v10 逗号串顺序语义的 v11 等价物
        // （database/migrations/20260910000008 该表注释）。算在事务外——
        // 纯内存计算，不需要占着事务时间；$primaryGroupId 在 $groupIds
        // 非空时必然已被上面两段逻辑之一赋值为非空。
        $orderedGroupIds = [];
        if ($primaryGroupId !== null) {
            $orderedGroupIds[] = $primaryGroupId;
        }
        foreach ($groupIds as $groupId) {
            if ($groupId !== $primaryGroupId) {
                $orderedGroupIds[] = $groupId;
            }
        }

        Db::transaction(function () use ($id, $orderedGroupIds, $vipEndAtProvided, $vipEndAt): void {
            Db::name('user_group_map')->where('user_id', $id)->delete();

            if ($orderedGroupIds !== []) {
                $rows = [];
                foreach ($orderedGroupIds as $sort => $groupId) {
                    $rows[] = ['user_id' => $id, 'group_id' => $groupId, 'sort' => $sort];
                }
                Db::name('user_group_map')->insertAll($rows);
            }

            if ($vipEndAtProvided) {
                Db::name('user')->where('id', $id)->update([
                    'vip_end_at' => $vipEndAt,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        });

        return $this->detail($id);
    }

    /**
     * 重置会员密码：`PasswordPolicy` 强度校验 + `password_hash` +
     * 使该会员当前全部 token 立即失效（同封禁口径）。管理员代重置不校验
     * 旧密码（管理员本就有权限操作该会员账号，不存在"确认调用方就是本人"
     * 的旧密码校验场景）。
     *
     * @param array<string, mixed> $data
     *
     * @throws ApiException validation_failed / password_too_weak / not_found
     */
    public function resetPassword(int $id, array $data): void
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_PASSWORD_KEYS);
        $this->findOrFail($id);

        if (!array_key_exists('new_password', $data) || !is_string($data['new_password'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($data['new_password']);

        Db::name('user')->where('id', $id)->update([
            'password'   => password_hash($data['new_password'], PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->invalidateTokensOrLog($id, 'resetPassword');
    }

    /**
     * 新增会员（阶段 19「运维支撑与合规收尾」计划任务包 19S）：`name`/
     * `password` 必填，其余基础资料字段可选。**不接受 `group_ids`/
     * `vip_end_at`/`points`**——新建后用既有 `updateGroups()`/`points/
     * adjust` 端点补齐，理由见类文档。`status` 可选，默认 `1`（正常）；
     * 新建行没有历史会话，不需要 `invalidateTokensOrLog()`。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / user_name_duplicate / password_too_weak
     */
    public function create(array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_CREATE_KEYS);

        if (!array_key_exists('name', $data) || !array_key_exists('password', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $name = $this->assertGuardedName($data['name']);

        if (!is_string($data['password'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        PasswordPolicy::validate($data['password']);

        $status = array_key_exists('status', $data) ? $this->assertStatus($data['status']) : 1;

        $attributes = [
            'name'       => $name,
            'password'   => password_hash($data['password'], PASSWORD_DEFAULT),
            'status'     => $status,
            'nick_name'  => array_key_exists('nick_name', $data) ? $this->assertNickName($data['nick_name']) : '',
            'qq'         => array_key_exists('qq', $data) ? $this->assertPattern($data['qq'], self::QQ_PATTERN) : '',
            'email'      => array_key_exists('email', $data) ? $this->assertEmail($data['email']) : '',
            'phone'      => array_key_exists('phone', $data) ? $this->assertPattern($data['phone'], self::PHONE_PATTERN) : '',
            'portrait'   => array_key_exists('portrait', $data) ? $this->assertText255($data['portrait']) : '',
            'question'   => array_key_exists('question', $data) ? $this->assertText255($data['question']) : '',
            'answer'     => array_key_exists('answer', $data) ? $this->assertText255($data['answer']) : '',
            'random'     => bin2hex(random_bytes(16)),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $id = (int) Db::name('user')->insertGetId($attributes);
        } catch (DuplicateException) {
            // 并发唯一性兜底：先查后插仍可能被并发请求抢先，`uk_name`
            // 唯一索引兜底，同 `UserAuthService::register()` 既定写法。
            throw new ApiException(ErrorCode::UserNameDuplicate);
        }

        $this->userInviteService->assignCode($id);

        return $this->detail($id);
    }

    /**
     * 编辑基础资料（阶段 19「运维支撑与合规收尾」计划任务包 19S）：部分
     * 更新，未出现的键保持原值。**不接受 `status`/`password`/
     * `group_ids`/`vip_end_at`/`points`**，理由见类文档。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / user_name_duplicate / not_found
     */
    public function updateProfile(int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_PROFILE_KEYS);
        $this->findOrFail($id);

        $attributes = [];

        if (array_key_exists('name', $data)) {
            $name = $this->assertGuardedName($data['name']);
            if (Db::name('user')->where('name', $name)->where('id', '<>', $id)->find() !== null) {
                throw new ApiException(ErrorCode::UserNameDuplicate);
            }
            $attributes['name'] = $name;
        }

        if (array_key_exists('nick_name', $data)) {
            $attributes['nick_name'] = $this->assertNickName($data['nick_name']);
        }

        if (array_key_exists('qq', $data)) {
            $attributes['qq'] = $this->assertPattern($data['qq'], self::QQ_PATTERN);
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = $this->assertEmail($data['email']);
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = $this->assertPattern($data['phone'], self::PHONE_PATTERN);
        }

        if (array_key_exists('portrait', $data)) {
            $attributes['portrait'] = $this->assertText255($data['portrait']);
        }

        if (array_key_exists('question', $data)) {
            $attributes['question'] = $this->assertText255($data['question']);
        }

        if (array_key_exists('answer', $data)) {
            $attributes['answer'] = $this->assertText255($data['answer']);
        }

        if ($attributes !== []) {
            $attributes['updated_at'] = date('Y-m-d H:i:s');

            try {
                Db::name('user')->where('id', $id)->update($attributes);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::UserNameDuplicate);
            }
        }

        return $this->detail($id);
    }

    /**
     * 批量删除（阶段 19「运维支撑与合规收尾」计划任务包 19S；作者
     * 2026-09-25 裁定改为照 v10 `User::del()` 直接删，见类文档「批量删除」
     * 一节与  第 1.4 节）：
     * 不存在的 id 忽略（同 `batchStatus()` 既定口径），存在的 id **一律
     * 物理删除**，不做财务足迹检查。
     *
     * @param array<int, int> $ids
     *
     * @return array{deleted: int}
     */
    public function batchDelete(array $ids): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
        if ($uniqueIds === []) {
            return ['deleted' => 0];
        }

        /** @var array<int, int> $existingIds */
        $existingIds = array_map('intval', Db::name('user')->whereIn('id', $uniqueIds)->column('id'));

        foreach ($existingIds as $existingId) {
            Db::name('user_group_map')->where('user_id', $existingId)->delete();
            Db::name('user')->where('id', $existingId)->delete();
            $this->invalidateTokensOrLog($existingId, 'batchDelete');
        }

        return ['deleted' => count($existingIds)];
    }

    /**
     * 统一封装 `UserAuthService::invalidateAllTokens()` 调用（独立审核
     * P2）：调用方（封禁/重置密码）已经把 DB 状态改完了，这一步失败绝不能
     * 悄悄吞掉——旧 token 会继续有效，等同于封禁/改密没有真的生效，是安全
     * 事故。先记一条带 `user_id` 的 error 日志（`$e->getMessage()`
     * 只可能来自 Valkey EVAL/连接失败本身的报错文本，不涉及密码），再原样
     * 抛出，让调用方看到 500——框架 `ExceptionHandle::report()` 本身也会记
     * 一条通用异常日志，但那条没有业务语境（是谁的 token 没失效），这里
     * 补的是"哪个会员"这条线索。
     *
     * @throws Throwable
     */
    private function invalidateTokensOrLog(int $userId, string $action): void
    {
        try {
            $this->userAuthService->invalidateAllTokens($userId);
        } catch (Throwable $e) {
            Log::record(
                sprintf('AdminUserService::%s invalidateAllTokens 失败 user_id=%d：%s', $action, $userId, $e->getMessage()),
                'error',
            );

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('user')->where('id', $id)->field(self::USER_FIELDS)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<int, int> $userIds
     *
     * @return array<int, array<int, int>> user_id -> 按 sort 升序排列的 group_id 列表
     */
    private function fetchGroupIdsByUser(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $rows = Db::name('user_group_map')
            ->whereIn('user_id', $userIds)
            ->order('user_id', 'asc')->order('sort', 'asc')
            ->field(['user_id', 'group_id'])
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['user_id']][] = (int) $row['group_id'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $groupIds
     *
     * @return array<string, mixed>
     */
    private function formatSummary(array $row, array $groupIds): array
    {
        return [
            'id'            => (int) $row['id'],
            'name'          => (string) $row['name'],
            'nick_name'     => (string) $row['nick_name'],
            'qq'            => (string) $row['qq'],
            'email'         => (string) $row['email'],
            'phone'         => (string) $row['phone'],
            'status'        => (int) $row['status'],
            'points'        => (int) $row['points'],
            'points_froze'  => (int) $row['points_froze'],
            'vip_end_at'    => $row['vip_end_at'] === null ? null : (string) $row['vip_end_at'],
            'pid'           => (int) $row['pid'],
            'pid_2'         => (int) $row['pid_2'],
            'pid_3'         => (int) $row['pid_3'],
            'invite_code'   => (string) $row['invite_code'],
            'invite_count'  => (int) $row['invite_count'],
            'login_count'   => (int) $row['login_count'],
            'login_at'      => $row['login_at']      === null ? null : (string) $row['login_at'],
            'last_login_at' => $row['last_login_at'] === null ? null : (string) $row['last_login_at'],
            'created_at'    => $row['created_at']    === null ? null : (string) $row['created_at'],
            'updated_at'    => $row['updated_at']    === null ? null : (string) $row['updated_at'],
            'group_ids'     => $groupIds,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatProfile(int $userId): ?array
    {
        $row = Db::name('user_profile')->where('user_id', $userId)->find();
        if ($row === null) {
            return null;
        }

        $preferTypes = json_decode((string) $row['prefer_types'], true);

        return [
            'prefer_types'        => is_array($preferTypes) ? $preferTypes : [],
            'avg_completion_rate' => (float) $row['avg_completion_rate'],
            'watch_cnt_window'    => (int) $row['watch_cnt_window'],
            'pay_amount_window'   => (float) $row['pay_amount_window'],
            'activity_level'      => (int) $row['activity_level'],
            'last_active_at'      => $row['last_active_at'] === null ? null : (string) $row['last_active_at'],
            'calc_date'           => $row['calc_date']      === null ? null : (string) $row['calc_date'],
        ];
    }

    private function assertStatus(mixed $value): int
    {
        if (!$this->strictUint($value) || !in_array((int) $value, self::ALLOWED_STATUS_VALUES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $value;
    }

    private function assertFilterString(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return trim($value);
    }

    /**
     * `name`/`nick_name` 模糊筛选转义 LIKE 特殊字符（与 `VodService::escapeLike()` 同一
     * 做法，独立维护一份），避免调用方传入 `%`/`_` 时被当成通配符而不是
     * 字面量字符。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * 筛选用的日期区间边界：接受 `Y-m-d` 或 `Y-m-d H:i:s`（`DateTimeImmutable`
     * 原生可解析的格式，与 `VodService::parsePublishedAt()` 同一做法），
     * 规范化成 `Y-m-d H:i:s` 后再进比较——`user.vip_end_at`/`created_at`
     * 列本身就是这个格式。
     */
    private function parseFilterDateTime(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        try {
            $dt = new DateTimeImmutable($value);
        } catch (Exception) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $dt->format('Y-m-d H:i:s');
    }

    /**
     * `vip_end_at` 写入值：`null` 表示清空到期时间，字符串按
     * `parseFilterDateTime()` 同一套解析规则。
     */
    private function assertVipEndAt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->parseFilterDateTime($value);
    }

    /**
     * @return array<int, int>
     */
    private function assertGroupIds(mixed $value): array
    {
        if (!$this->isList($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $groupIds = [];
        foreach ($value as $item) {
            if (!$this->strictPosInt($item) || (int) $item > self::MAX_GROUP_ID) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $groupIds[] = (int) $item;
        }

        if (count($groupIds) !== count(array_unique($groupIds))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $groupIds;
    }

    /**
     * @param array<int, int> $groupIds
     *
     * @throws ApiException user_group_invalid
     */
    private function assertGroupsExistAndActive(array $groupIds): void
    {
        if (in_array(self::GUEST_GROUP_ID, $groupIds, true)) {
            throw new ApiException(ErrorCode::UserGroupInvalid);
        }

        $activeCount = Db::name('user_group')->whereIn('id', $groupIds)->where('status', 1)->count();
        if ($activeCount !== count($groupIds)) {
            throw new ApiException(ErrorCode::UserGroupInvalid);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * `name`（登录账号）：非空、trim 后长度不超过列宽、不含
     * `FormatCharGuard` 拦截的控制/格式字符（同 `UserGroupService::
     * assertGuardedName()` 同款做法）。唯一性由调用方（`create()`/
     * `updateProfile()`）各自负责，本方法只管格式。
     */
    private function assertGuardedName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::NAME_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 逐字复用 `UserProfileService::assertNickName()`（类文档「新增/编辑
     * 基础资料」一节已说明为什么独立维护一份）。
     */
    private function assertNickName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if (mb_strlen($value) > self::NAME_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 逐字复用 `UserProfileService::assertEmail()`。
     */
    private function assertEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (mb_strlen($value) > self::EMAIL_MAX_LENGTH || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 逐字复用 `UserProfileService::assertPattern()`（QQ/手机号）。空
     * 字符串表示清空该字段。
     */
    private function assertPattern(mixed $value, string $pattern): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (preg_match($pattern, $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * `portrait`/`question`/`answer`（`user` 表 `string` limit 255）：
     * 不做格式校验（`portrait` 是任意字符串 URL，同 v10 `mac_url_img()`
     * 允许外链的口径；`question`/`answer` 是自由文本），只挡列宽与
     * `FormatCharGuard` 控制/格式字符。
     */
    private function assertText255(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if (mb_strlen($value) > self::TEXT_255_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }
}
