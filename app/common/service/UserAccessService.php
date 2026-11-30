<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 会员组内容权限判定（阶段 7「用户与账号」计划任务包 7A）。
 *
 * v10 `check_user_popedom()`（`application/common/controller/All.php:1076`）的
 * v11 落点：单点判定服务，Vod/Art/Manga 三个 PublicService 的
 * `isPlayBlocked()`/`isDownBlocked()`/`isBlocked()` 均改为调用本类，
 * 不再各自硬编码 `return true`。
 *
 * 判定口径（v10 后台 `application/admin/view_new/group/info.html:113-118`
 * 五个 checkbox，列序固定）：
 *   1=list（分类列表）2=detail 3=play 4=down 5=trysee（试看）
 * 一个会员组要放行某个 `type_id` 的某个动作，须同时满足：
 *   - `type_rules`（v10 `group_type`）包含该 `type_id`，或包含通配 `*`
 *     （阶段 7A 协调者裁定新增，`*` 视为命中全部分类）；
 *   - `popedom[type_id][列序]` 为真值——找不到该 `type_id` 的具体键时，
 *     回退查 `popedom['*'][列序]`（通配权限项，同样是协调者裁定新增）。
 * 两者缺一即拒（本类内称"该组不放行"）。用户可能同时属于多个组
 * （`user_group_map`，v11 取舍 1 的多组并集），只要**任一**有效组放行即视为
 * 允许——与 v10 `check_user_popedom()` 对 `$group_ids` 的 foreach + break
 * 同一并集语义。
 *
 * 通配 `*` 用途：`database/migrations/20260913000002_seed_default_user_groups.php`
 * 播种的出厂默认三组（1 游客、2 默认会员、3 VIP）均用 `*` 表达"安装即全部
 * 开放"（对齐 v10 `install.sql` 默认，站长自行按分类收紧），具体数据来源见
 * `DefaultUserGroupSeed`。后台创建/编辑组时（`UserGroupService`）`*` 与具体
 * `type_id` 可以在 `type_rules` 里混用（如 `["*"]` 或 `[1, 2, "*"]`，后者
 * 无实际意义但不禁止）。
 *
 * 有效组计算（v11 取舍 1）：
 *   - 游客（`$userId<=0`）固定视为组 1。
 *   - 登录会员：`user_group_map` 无任何映射行时视为组 2（默认会员）。
 *   - 有映射行时，每一行是否计入按「`status=1` 且（`group_id<=2` 或
 *     `user.vip_end_at > now`）」现场判定——付费组（`group_id>2`）一旦
 *     `vip_end_at` 已过期立即不计入，不依赖任何被动触发或定时任务
 *     （定时清理 `user_group_map` 陈旧行的 `php think user:expire-vip`
 *     只是数据卫生，不影响本类的判定正确性）。
 *
 * 缓存：`user_group` 表的定义（`type_rules`/`popedom`/`status`）走
 * `CacheKey` 域 `user_group`（`UserGroupService` 写操作后 `bumpDomain()`
 * 令下一次请求立即读到新值）；用户与组的映射关系（`user_group_map`）
 * 是逐用户的小表现查，不缓存。
 */
final class UserAccessService
{
    /** 游客固定视为的会员组 ID（v11 取舍 1）。 */
    private const GUEST_GROUP_ID = 1;

    /** 登录会员无任何组映射时视为的默认会员组 ID（v11 取舍 1）。 */
    private const DEFAULT_GROUP_ID = 2;

    /** `type_rules`/`popedom` 里表示"全部分类"的通配键（阶段 7A 协调者裁定）。 */
    private const WILDCARD = '*';

    private const CACHE_TTL = 300;

    /**
     * 阶段 19K「整体缓存结构化数组」收口：`groupDefinitions()` 缓存命中分支
     * 对每条会员组记录的缺键兜底默认值，写法与理由同 `VodPublicService::
     * DETAIL_SAFE_DEFAULTS`——三个字段都按"该组不放行任何东西"取值（fail
     * closed）：`status` 缺键按 0（非启用，`effectiveGroups()` 据此把该组
     * 整条排除）；`type_rules`/`popedom` 缺键按空数组（`isAllowed()` 里
     * `in_array($typeId, [], true)` 恒为 false，该组对任何分类都不放行），
     * 不能让旧缓存在权限判定新增字段后意外放行本该受限的内容。
     *
     * `points_exempt`（阶段 19N 返工新增）缺键按 `false`（不豁免）——
     * 同一条 fail closed 原则：旧缓存形状不该让权限判定新增字段后意外
     * 免掉本该收积分的内容。
     *
     * @var array{status: int, type_rules: array<int, int|string>, popedom: array<int|string, array<int, mixed>>, points_exempt: bool}
     */
    private const GROUP_SAFE_DEFAULTS = [
        'status'        => 0,
        'type_rules'    => [],
        'popedom'       => [],
        'points_exempt' => false,
    ];

    /**
     * 动作名 -> `popedom` 数组下标（与后台 `group/info.html` 的 5 个
     * checkbox 列序一一对应）。
     *
     * @var array<string, int>
     */
    private const ACTION_COLUMNS = [
        'list'   => 1,
        'detail' => 2,
        'play'   => 3,
        'down'   => 4,
        'trysee' => 5,
    ];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * `$userId` 对 `$typeId` 分类的 `$action` 动作是否被允许。
     *
     * `$action` 必须是 `list`/`detail`/`play`/`down`/`trysee` 之一，均为
     * 本类内部约定的常量集合（不来自用户输入），传入其它值视为编程错误。
     */
    public function isAllowed(int $userId, int $typeId, string $action): bool
    {
        if (!isset(self::ACTION_COLUMNS[$action])) {
            throw new \InvalidArgumentException("unknown user access action: {$action}");
        }

        // ：会员系统总开关关闭时一律放行（v10 `check_user_popedom()` `All.php:1075` 的空分支）。
        if (!$this->memberSystemEnabled()) {
            return true;
        }

        return $this->groupAllows($userId, $typeId, $action);
    }

    /**
     * 只看会员组定义、不看会员系统总开关的判定：会员中心权限页与旧 `auth/permission` 用它，
     * 对应 v10 `model('User')->popedom()`（不读 `user.status`）；内容门禁一律用 {@see isAllowed()}。
     */
    public function groupAllows(int $userId, int $typeId, string $action): bool
    {
        if (!isset(self::ACTION_COLUMNS[$action])) {
            throw new \InvalidArgumentException("unknown user access action: {$action}");
        }
        $column = (string) self::ACTION_COLUMNS[$action];

        foreach ($this->effectiveGroups($userId) as $group) {
            if (!in_array($typeId, $group['type_rules'], true) && !in_array(self::WILDCARD, $group['type_rules'], true)) {
                continue;
            }

            /** @var array<int, mixed>|null $columns */
            $columns = $group['popedom'][$typeId] ?? $group['popedom'][self::WILDCARD] ?? null;
            if ($columns !== null && !empty($columns[$column])) {
                return true;
            }
        }

        return false;
    }

    /**
     * 该用户可见的分类范围：所有有效组 `type_rules` 的并集，
     * 任一有效组含通配 `*` 即全部可见（`all` 为真）。v10 只看单个组的 `group_type`，v11 是多组并集（取舍 1）。
     *
     * @return array{all: bool, ids: array<int, int>}
     */
    public function visibleTypeScope(int $userId): array
    {
        $ids = [];
        foreach ($this->effectiveGroups($userId) as $group) {
            foreach ($group['type_rules'] as $rule) {
                if ($rule === self::WILDCARD) {
                    return ['all' => true, 'ids' => []];
                }
                $ids[(int) $rule] = (int) $rule;
            }
        }

        return ['all' => false, 'ids' => array_values($ids)];
    }

    /**
     * 试看分钟数：单片覆盖（`$contentOverrideMinutes > 0`）优先，否则取全局
     * 配置 `ConfigService::get('user')['trysee']`（v10 `maccms.user.trysee`）。
     * 调用方只在"确认处于试看态"（`isAllowed(...,'trysee')` 为真且直接
     * `play`/`down` 权限缺失）时才应调用本方法；本方法自身不判定是否应当
     * 试看，纯粹是"分钟数取哪个值"这一件事。
     */
    public function tryseeMinutes(int $contentOverrideMinutes): int
    {
        if ($contentOverrideMinutes > 0) {
            return $contentOverrideMinutes;
        }

        return (int) $this->configService->get('user')['trysee'];
    }

    /**
     * 会员组积分豁免（阶段 19「运维支撑与合规收尾」计划任务包 19N「积分
     * 购买单条内容」返工）：`$userId` 的有效会员组集合里，只要**任一**组
     * `points_exempt=true`，即视为对全部积分内容豁免购买——不区分具体
     * `type_id`，与 v10 `check_user_popedom()` 的 `max($group_ids) < 3`
     * 判断同一口径（v10 那条判断本就不按 `type_rules` 过滤，是纯粹"用户
     * 所属各组 id 取最大值"的全局判断，此处对应"是否存在一个豁免组"，同样
     * 不按 `type_rules` 过滤）。
     *
     * 调用方（`VodPublicService`/`ArtPublicService`/`MangaPublicService`
     * 的积分门禁分支）必须在查 `ContentUnlockService::isUnlocked()`/价格
     * **之前**调用本方法——豁免时直接跳过积分维度，不查是否已购买、不算
     * 价格（判定顺序照 v10：先查会员组豁免，再查已购/积分）。
     *
     * 游客（`$userId<=0`）恒为 `false`——`effectiveGroupIds()` 把游客算作
     * 固定组 1，出厂种子里组 1 从不豁免（见 `DefaultUserGroupSeed`），且
     * v10 游客的 `group_id` 恒为最低档，同样不豁免。
     */
    public function isPointsExempt(int $userId): bool
    {
        // ：会员系统总开关关闭时积分维度整体跳过（v10 同一空分支跳过全部积分购买判定）。
        if (!$this->memberSystemEnabled()) {
            return true;
        }

        foreach ($this->effectiveGroups($userId) as $group) {
            if ($group['points_exempt']) {
                return true;
            }
        }

        return false;
    }

    /**
     * VIP 专属分类（阶段 19L「v10 旧入口兼容」计划批次五新增，v10
     * `application/common.php::mac_get_vip_exclusive_type_ids()` 的落点）：
     * 在 `$typeIds`（调用方已按 v10 口径筛成 `mid` 属于 vod/art/manga 的分类）
     * 里，**游客组（1）与默认会员组（2）都没有 `play`（popedom 列序 3）权限、
     * 但至少一个付费组（id>2）有**的那些分类。
     *
     * 逐条照抄 v10：遍历**全部**会员组定义（v10 `Group::getCache('group_list')`
     * 不按 `group_status` 过滤），单组是否放行沿用 {@see isAllowed()} 同一套
     * `type_rules` + `popedom`（含通配 `*`）判定；结果顺序按 `$typeIds` 原序。
     *
     * @param array<int, int> $typeIds
     *
     * @return array<int, int>
     */
    public function vipExclusiveTypeIds(array $typeIds): array
    {
        $column      = (string) self::ACTION_COLUMNS['play'];
        $definitions = $this->groupDefinitions();

        $result = [];
        foreach ($typeIds as $typeId) {
            $openToBase = false;
            $openToVip  = false;
            foreach ($definitions as $groupId => $group) {
                if (!in_array($typeId, $group['type_rules'], true) && !in_array(self::WILDCARD, $group['type_rules'], true)) {
                    continue;
                }

                /** @var array<int, mixed>|null $columns */
                $columns = $group['popedom'][$typeId] ?? $group['popedom'][self::WILDCARD] ?? null;
                if ($columns === null || empty($columns[$column])) {
                    continue;
                }

                if ($groupId <= self::DEFAULT_GROUP_ID) {
                    $openToBase = true;
                } else {
                    $openToVip = true;
                }
            }

            if ($openToVip && !$openToBase) {
                $result[] = $typeId;
            }
        }

        return $result;
    }

    /**
     * 主组 id（阶段 7「用户与账号」计划任务包 7B，`GET /api/auth/me` 展示用；
     * v10 `user_group_map.sort=0` 语义，见 `database/migrations/
     * 20260910000008_create_user_tables.php` 该表注释）：取 `sort` 最小的
     * 一条映射行；若该行对应的组当前不在有效组集合内（已停用或 VIP 已过期），
     * 退回默认会员组——"主组"标签本就是给前端展示用的摘要信息，展示一个
     * 已经不再实际生效的组会造成误导，不如与 `isAllowed()` 判定时实际采信
     * 的有效组集合口径一致。游客（`$userId<=0`）与无任何映射的会员同
     * `effectiveGroupIds()` 一样分别恒为组 1/组 2。
     */
    public function primaryGroupId(int $userId): int
    {
        if ($userId <= 0) {
            return self::GUEST_GROUP_ID;
        }

        /** @var int|string|null $primary */
        $primary = Db::name('user_group_map')->where('user_id', $userId)->order('sort', 'asc')->value('group_id');

        $effectiveIds = $this->effectiveGroupIds($userId);

        if ($primary === null || !in_array((int) $primary, $effectiveIds, true)) {
            return self::DEFAULT_GROUP_ID;
        }

        return (int) $primary;
    }

    /** 会员系统总开关 `user.status`（v10 `maccms.user.status`），缺键按开启（出厂值）。 */
    private function memberSystemEnabled(): bool
    {
        return (bool) ($this->configService->get('user')['status'] ?? true);
    }

    /**
     * @return array<int, array{id: int, type_rules: array<int, int|string>, popedom: array<int|string, array<int, mixed>>, points_exempt: bool}>
     */
    private function effectiveGroups(int $userId): array
    {
        $definitions = $this->groupDefinitions();

        $groups = [];
        foreach ($this->effectiveGroupIds($userId) as $groupId) {
            if (isset($definitions[$groupId]) && $definitions[$groupId]['status'] === 1) {
                $groups[] = $definitions[$groupId];
            }
        }

        return $groups;
    }

    /**
     * 有效组 id 集合（阶段 7「用户与账号」计划任务包 7B：从 private 改为
     * public，供 `UserProfileService::summary()` 等只读展示场景直接复用，
     * 见计划头「7A 实施修订与验收记录——`UserAccessService` 已合并，有效组/
     * 主组直接复用」）。判定口径不变，见类文档「有效组计算」一节。
     *
     * @return array<int, int>
     */
    public function effectiveGroupIds(int $userId): array
    {
        if ($userId <= 0) {
            return [self::GUEST_GROUP_ID];
        }

        /** @var array<int, int> $mapped */
        $mapped = array_map('intval', Db::name('user_group_map')->where('user_id', $userId)->column('group_id'));
        if ($mapped === []) {
            return [self::DEFAULT_GROUP_ID];
        }

        $vipEndAt  = Db::name('user')->where('id', $userId)->value('vip_end_at');
        $vipActive = $vipEndAt !== null && (string) $vipEndAt > date('Y-m-d H:i:s');

        $effective = [];
        foreach ($mapped as $groupId) {
            if ($groupId <= self::DEFAULT_GROUP_ID || $vipActive) {
                $effective[] = $groupId;
            }
        }

        return $effective === [] ? [self::DEFAULT_GROUP_ID] : $effective;
    }

    /**
     * 全部会员组定义（`id` => `{status,type_rules,popedom,points_exempt}`），
     * 走 Valkey 缓存，域 `user_group`（`UserGroupService` 写操作后
     * `bumpDomain()`）。
     *
     * **Valkey 降级语义（阶段 19V-2 小范围顺带修复）**：原实现裸调
     * `Cache::store('redis')->get()/set()`，Valkey 不可达时会向上抛
     * `RedisException`——`VodPublicService::present()`（及其它内容域的
     * `present()` 同构方法）在渲染详情页时无条件调用 `isAllowed()`，这条
     * 未加保护的读取会让本来已经修好的 `GET /vod/<id>`/`GET /api/vods/<id>`
     * 详情端点在 Valkey 挂起时重新 500（`CacheKey::get()`/`put()` 本身没
     * 问题，问题出在本类绕开了它们，直接裸调）。改成 `$this->cacheKey->
     * get()`/`put()`（本类已经注入 `CacheKey` 用于 `make()`，同一次改动
     * 复用同一个依赖），与 
     * 第 16 节「`CacheKey::get()`/`put()`」的降级语义完全一致：读失败按
     * 未命中处理（本方法即改按当前库内定义重新计算，不是新分支）、写失败
     * 静默放弃。**这不改变 `isAllowed()` 本身任何一条访问控制判定
     * 逻辑**——降级只发生在"能不能读到缓存"这一层，缓存未命中时走的仍然
     * 是同一段 `buildScope`/`Db::name('user_group')->select()` 查库逻辑，
     * 算出来的组定义与命中缓存时逐字节一致，不存在"降级时放宽或收紧权限"
     * 的风险。这是与并行任务包 19N（本文件的主要改动方）重叠面最小的
     * 改法，仅限这两行 Valkey 读写调用，供 19N 落地时核对/合并。
     *
     * @return array<int, array{id: int, status: int, type_rules: array<int, int|string>, popedom: array<int|string, array<int, mixed>>, points_exempt: bool}>
     */
    private function groupDefinitions(): array
    {
        $key = $this->cacheKey->make('user_group', '_', 'definitions');

        /** @var array<int, array{id: int, status: int, type_rules: array<int, int|string>, popedom: array<int|string, array<int, mixed>>}>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return array_map(
                static fn (array $group): array => $group + self::GROUP_SAFE_DEFAULTS,
                $cached,
            );
        }

        $result = [];
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('user_group')->select()->toArray();
        foreach ($rows as $row) {
            $typeRules      = json_decode((string) $row['type_rules'], true);
            $popedomDecoded = json_decode((string) $row['popedom'], true);

            // json_decode 的 PHPStan 内建 stub 把解出来的对象键当纯字符串
            // （照搬 JSON 自身的键类型），但 PHP 数组在实际运行时会把
            // 形如 "1" 这样的纯数字字符串键自动转成 int，非数字字符串键
            // （通配 `*`）则保持字符串——真实类型是 `array<int|string, ...>`，
            // 这里显式标注纠正，否则下游 `isAllowed()` 用数字下标读取时会被
            // phpstan level 8 判定为「键不存在」。
            /** @var array<int|string, array<int, mixed>> $popedom */
            $popedom = is_array($popedomDecoded) ? $popedomDecoded : [];

            $result[(int) $row['id']] = [
                'id'     => (int) $row['id'],
                'status' => (int) $row['status'],
                // 通配 `*` 元素原样保留（不能被 intval() 强转成 0），其余
                // 元素转 int——`json_decode` 出来的 `type_rules` 数组元素
                // 只可能是数字或字面量 `*` 字符串（`UserGroupService::
                // assertValidTypeRules()` 写入前已校验）。
                'type_rules' => is_array($typeRules)
                    ? array_map(static fn (mixed $v): int|string => $v === self::WILDCARD ? self::WILDCARD : (int) $v, array_values($typeRules))
                    : [],
                'popedom'       => $popedom,
                'points_exempt' => (bool) $row['points_exempt'],
            ];
        }

        $this->cacheKey->put($key, $result, self::CACHE_TTL);

        return $result;
    }
}
