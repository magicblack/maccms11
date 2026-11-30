<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DeadlockRetry;
use app\common\util\PasswordPolicy;
use app\common\util\SecretMask;
use think\facade\Db;

/**
 * 后台管理员账号管理（docs/contracts/admin-admins.md，阶段 12「后台管理
 * 全集」计划任务包 12A），权限点 `admin.read`/`admin.update`/`admin.delete`。
 * 只做管理员账号本身的增删改查；口令哈希/校验复用既有
 * `app\common\service\AdminAuthService`（本类只在改密码后调用其
 * `invalidateAllTokens()`，不重新实现哈希/校验逻辑），登录鉴权与限流不在
 * 本类范围。
 *
 * **响应一律不含 `password` 列**（所有查询显式 `field()` 白名单，不用
 * `select()`/`find()` 取全部列，与 `AdminUserService` 同一纪律），
 * `password` 字段固定回显 `SecretMask::MASK`——`admin.password` 按建号
 * 约束恒非空，因此这不是"隐藏空值"，而是"该字段永远只回显占位串"。
 *
 * 硬要求（计划「关键取舍」8/9 + 协调者三轮追加，见 docs/contracts/admin-admins.md）：
 * 1. 最后一个可登录超管保护：`status=1` 且 `auth` 含 `*` 的账号数量会不会
 *    降到 0，是统一判定——`delete()`/`updateStatus()`/`update()`（改 auth）
 *    三条路径都要经过同一个 `assertSurvivesWithLock()`，判定依据是
 *    "操作生效后的最终状态"，不是"操作类型"（协调者第一轮返工要求：改 auth
 *    把最后一个超管的 `*` 拿掉，效果与删除/禁用它完全一样，必须同等拦截）。
 *    判定与写入在同一个 `Db::transaction()` 内，判定前用
 *    `SELECT ... ORDER BY id LOCK` 锁住当前全部"启用超管"行（不是只锁目标
 *    行）——否则两个并发请求各自处理不同的超管账号，各自的 SELECT 都能在
 *    对方 COMMIT 之前读到"还有另一个超管"，从而都通过判定，导致启用超管
 *    数量清零（TOCTOU，协调者第二轮返工要求，见
 *    `assertSurvivesWithLock()`/`lockEnabledSuperAdminRows()`）。
 * 2. `password` 字段走 `SecretMask`：`update()` 收到该字段时，只接受
 *    `SecretMask::MASK`（视为未修改，不touch 数据库 `password` 列），
 *    收到其它值一律 422——真正修改口令必须走 `updatePassword()`。
 * 3. `update()` 请求体含 `auth` 键且目标 id 等于当前登录管理员自身时一律
 *    拒绝（`admin_self_auth_forbidden`），不比较新旧值是否相同。
 * 4. RBAC 子集约束（协调者返工要求）：任何写入 `auth` 的操作（`create()`/
 *    `update()`）授予的权限集合必须是操作者自身权限集合的子集，操作者
 *    `auth` 含 `*` 时视为全集，可授任意权限；否则不能授出自己没有的权限
 *    点，尤其不能授出 `*`——否则任何持有 `admin.update` 的账号都能新建一个
 *    `auth:["*"]` 的超管再登录它，等价于完整提权链，见
 *    `assertAuthGrantWithinSelf()`。硬要求 3（禁止改自己的 auth）与本条各
 *    自独立、都要满足。
 * 5. 目标子集约束：作用在另一个管理员身上的写操作（`update()`/
 *    `updateStatus()`/`updatePassword()`/`delete()`）要求目标现有的 `auth`
 *    是操作者 `auth` 的子集，操作者含 `*` 视为全集；目标含 `*` 时只有超管能
 *    操作。否则 403 `admin_target_exceeds_self`——硬要求 4 只管「授出去的权限」，
 *    改掉超管口令再登录它是同一条提权链的另一个入口。操作者是自己时不受本条
 *    约束，见 `assertTargetWithinSelf()`。
 */
final class AdminManageService
{
    /** `admin` 表响应字段白名单，不含 `password`/`random`。 */
    private const ADMIN_FIELDS = [
        'id', 'name', 'status', 'auth', 'lang',
        'login_at', 'login_ip', 'login_count', 'last_login_at', 'last_login_ip',
        'created_at', 'updated_at',
    ];

    /** `GET /admin/admins` 查询参数允许的筛选键（`page`/`per_page` 由控制器单独处理）。 */
    private const ALLOWED_LIST_FILTER_KEYS = ['name', 'status'];

    /** `POST /admin/admins` 请求体允许的顶层键。 */
    private const ALLOWED_CREATE_KEYS = ['name', 'password', 'status', 'auth', 'lang'];

    /** `PUT /admin/admins/{id}` 请求体允许的顶层键（不含 `status`，状态改动走专门端点）。 */
    private const ALLOWED_UPDATE_KEYS = ['name', 'auth', 'lang', 'password'];

    /** `PUT /admin/admins/{id}/status` 请求体允许的顶层键。 */
    private const ALLOWED_STATUS_KEYS = ['status'];

    /** `PUT /admin/admins/{id}/password` 请求体允许的顶层键。 */
    private const ALLOWED_PASSWORD_KEYS = ['new_password'];

    /** 与 `admin.name` varchar(30) 列宽一致。 */
    private const MAX_NAME_LENGTH = 30;

    /** 单个权限点字符串的长度上限，纯粹防呆（如误粘贴整段 JSON），不是业务规则。 */
    private const MAX_AUTH_ITEM_LENGTH = 60;

    private const ALLOWED_STATUS_VALUES = [0, 1];

    public function __construct(
        private readonly AdminAuthService $adminAuthService,
        private readonly AdminPermissionCatalogService $permissionCatalog,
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

        $builder = Db::name('admin');

        if (array_key_exists('name', $query)) {
            if (!is_string($query['name'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $name = trim($query['name']);
            if ($name !== '') {
                $builder->whereLike('name', '%' . self::escapeLike($name) . '%');
            }
        }

        if (array_key_exists('status', $query)) {
            $builder->where('status', $this->assertStatus($query['status']));
        }

        $total = (clone $builder)->count();
        $rows  = $builder->field(self::ADMIN_FIELDS)->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map([$this, 'formatRow'], $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->formatRow($this->findOrFail($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / admin_auth_grant_exceeds_self
     */
    public function create(array $data, int $actingAdminId): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_CREATE_KEYS);

        if (!array_key_exists('name', $data) || !array_key_exists('password', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $name = $this->assertName($data['name']);
        $this->assertNameNotTaken($name, null);

        if (!is_string($data['password'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        PasswordPolicy::validate($data['password']);

        $status = array_key_exists('status', $data) ? $this->assertStatus($data['status']) : 1;
        $auth   = array_key_exists('auth', $data) ? $this->assertAuth($data['auth']) : [];
        $lang   = array_key_exists('lang', $data) ? $this->assertLang($data['lang']) : '';

        // 硬要求 4：新建账号被授予的 auth 必须是操作者自身权限集合的子集，
        // 堵住"用 admin.update 新建一个 auth:["*"] 的超管再登录它"这条完整
        // 提权链——不能只靠"禁止改自己的 auth"，POST 新建不受那条规则约束。
        $this->assertAuthGrantWithinSelf($actingAdminId, $auth);

        $now = date('Y-m-d H:i:s');
        $id  = Db::name('admin')->insertGetId([
            'name'       => $name,
            'password'   => password_hash($data['password'], PASSWORD_DEFAULT),
            'random'     => bin2hex(random_bytes(16)),
            'status'     => $status,
            'auth'       => json_encode($auth, JSON_UNESCAPED_UNICODE),
            'lang'       => $lang,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->detail((int) $id);
    }

    /**
     * 修改管理员基本信息与权限点：`name`/`auth`/`lang`/`password`（后者
     * 只接受 `SecretMask::MASK` 占位串，视为未修改）。状态改动不在这里，
     * 见 `updateStatus()`。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / admin_self_auth_forbidden / admin_auth_grant_exceeds_self / admin_last_super_admin_protected / not_found
     */
    public function update(int $id, array $data, int $actingAdminId): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_UPDATE_KEYS);
        $target = $this->findOrFail($id);
        // 硬要求 5：目标的现有权限不得超出操作者。
        $this->assertTargetWithinSelf($target, $actingAdminId);

        // 硬要求 3：改自己的 auth 一律拒绝，不比较新旧值是否相同——只要请求体
        // 携带 auth 键、目标就是自己，直接 403，别的管理员的 auth 不受此限。
        if (array_key_exists('auth', $data) && $id === $actingAdminId) {
            throw new ApiException(ErrorCode::AdminSelfAuthForbidden);
        }

        $update = ['updated_at' => date('Y-m-d H:i:s')];

        if (array_key_exists('name', $data)) {
            $name = $this->assertName($data['name']);
            $this->assertNameNotTaken($name, $id);
            $update['name'] = $name;
        }

        $grantsAuth = array_key_exists('auth', $data);
        $newAuth    = null;
        if ($grantsAuth) {
            $newAuth = $this->assertAuth($data['auth']);

            // 硬要求 4：授予的权限集合必须是操作者自身权限集合的子集。
            $this->assertAuthGrantWithinSelf($actingAdminId, $newAuth);

            $update['auth'] = json_encode($newAuth, JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('lang', $data)) {
            $update['lang'] = $this->assertLang($data['lang']);
        }

        // 硬要求 2：password 字段只接受占位串（视为未修改），其它值一律拒绝——
        // 真正改口令必须走 updatePassword()，这里不 touch password 列。
        if (array_key_exists('password', $data) && !SecretMask::isMask($data['password'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($grantsAuth) {
            // 硬要求 1（统一判定 + TOCTOU 修复）：判定与写入必须在同一个锁住
            // 全部启用超管行的事务内，见 assertSurvivesWithLock() PHPDoc。
            // status 现查（不用事务外 $row 的旧快照）——虽然本端点不改 status，
            // 但要用最新值判断这次改动后是否仍是"启用超管"。
            DeadlockRetry::run(function () use ($id, $newAuth, $update): void {
                Db::transaction(function () use ($id, $newAuth, $update): void {
                    $current = Db::name('admin')->where('id', $id)->field(['status'])->find();
                    if ($current === null) {
                        throw new ApiException(ErrorCode::NotFound);
                    }
                    $becomesEnabledSuperAdmin = (int) $current['status'] === 1 && in_array('*', $newAuth, true);
                    $this->assertSurvivesWithLock($id, $becomesEnabledSuperAdmin);

                    Db::name('admin')->where('id', $id)->update($update);
                });
            });
        } else {
            Db::name('admin')->where('id', $id)->update($update);
        }

        return $this->detail($id);
    }

    /**
     * 改状态（0=禁用 1=正常）。禁用命中"最后一个可登录超管"时 422，见类文档。
     * 无需额外调用 `invalidateAllTokens()`——`AdminAuthService::findAdminByToken()`
     * 每次都现查 `status`，禁用后该管理员当前所有 token 立即失效。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / admin_target_exceeds_self / admin_last_super_admin_protected / not_found
     */
    public function updateStatus(int $id, array $data, int $actingAdminId): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_STATUS_KEYS);

        if (!array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $status = $this->assertStatus($data['status']);

        // 硬要求 5：目标的现有权限不得超出操作者。
        $this->assertTargetWithinSelf($this->findOrFail($id), $actingAdminId);

        // 硬要求 1（统一判定 + TOCTOU 修复）：判定与写入必须在同一个锁住全部
        // 启用超管行的事务内，见 assertSurvivesWithLock() PHPDoc。auth 现查
        // （不用事务外的旧快照）；改成 status=1（启用/维持启用）永远不会让
        // 启用超管数减少，判定函数内部会据此直接放行。
        DeadlockRetry::run(function () use ($id, $status): void {
            Db::transaction(function () use ($id, $status): void {
                $current = Db::name('admin')->where('id', $id)->field(['auth'])->find();
                if ($current === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }
                $becomesEnabledSuperAdmin = $status === 1 && in_array('*', $this->decodeAuth($current['auth']), true);
                $this->assertSurvivesWithLock($id, $becomesEnabledSuperAdmin);

                Db::name('admin')->where('id', $id)->update([
                    'status'     => $status,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        });

        return $this->detail($id);
    }

    /**
     * 管理员代重置另一账号的密码：不校验旧密码（同 `AdminUserService::resetPassword()`
     * 对会员的口径——调用方本就持有 `admin.update` 权限），`PasswordPolicy`
     * 强度校验 + `password_hash` + 复用 `AdminAuthService::invalidateAllTokens()`
     * 使该管理员当前全部设备 token 立即失效。
     *
     * @param array<string, mixed> $data
     *
     * @throws ApiException validation_failed / admin_target_exceeds_self / password_too_weak / not_found
     */
    public function updatePassword(int $id, array $data, int $actingAdminId): void
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_PASSWORD_KEYS);
        // 硬要求 5：目标的现有权限不得超出操作者——否则改掉超管口令再登录它就拿到全部权限。
        $this->assertTargetWithinSelf($this->findOrFail($id), $actingAdminId);

        if (!array_key_exists('new_password', $data) || !is_string($data['new_password'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($data['new_password']);

        Db::name('admin')->where('id', $id)->update([
            'password'   => password_hash($data['new_password'], PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->adminAuthService->invalidateAllTokens($id);
    }

    /**
     * 删除管理员（硬删除）。命中"最后一个可登录超管"时 422，见类文档；判定
     * 与删除在同一个锁住全部启用超管行的事务内完成，见
     * `assertSurvivesWithLock()` PHPDoc（TOCTOU 修复）。
     *
     * @throws ApiException admin_last_super_admin_protected / not_found
     */
    /**
     * @throws ApiException admin_delete_self_forbidden（照 v10 `Admin.php` `del()` 的 `del_cur_err`，）
     */
    public function delete(int $id, int $actingAdminId): void
    {
        $target = $this->findOrFail($id);
        if ($id === $actingAdminId) {
            throw new ApiException(ErrorCode::AdminDeleteSelfForbidden);
        }
        // 硬要求 5：目标的现有权限不得超出操作者。
        $this->assertTargetWithinSelf($target, $actingAdminId);

        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $this->assertSurvivesWithLock($id, false);

                Db::name('admin')->where('id', $id)->delete();
            });
        });
    }

    /**
     * 硬要求 1（统一判定，协调者第一轮返工要求 + TOCTOU 修复，协调者第二轮
     * 返工要求）：无论走 DELETE、改 status、还是改 auth，判定依据统一是
     * "这次操作生效后，`status=1` 且 `auth` 含 `*` 的账号数会不会变成 0"，
     * 而不是"操作类型是删除还是禁用"。
     *
     * **必须在调用方已经开启的 `Db::transaction()` 内调用**，且判定与实际
     * 写入必须在同一个事务里——本方法内部用
     * `lockEnabledSuperAdminRows()`（`SELECT ... ORDER BY id LOCK`）锁住
     * *当前全部*"启用超管"行，不是只锁目标行：如果只锁目标行，两个并发
     * 请求分别处理不同的超管账号（比如并发 DELETE A 和 DELETE B），各自的
     * SELECT 都能在对方 COMMIT 之前读到"还有另一个超管还活着"，于是都通过
     * 判定，最终两个都被删除、启用超管数量清零——这正是本方法要堵住的
     * TOCTOU 竞态。`ORDER BY id` 保证所有并发事务以同一顺序请求这些行锁，
     * 不会因为加锁顺序不同互相死锁；万一仍然侥幸撞上死锁（1213/40001），
     * 由调用方套一层 `DeadlockRetry::run()` 在事务外重试。
     *
     * 判定：`$id` 如果不在这次锁住的"启用超管"集合里（本来就不是，或者已
     * 被并发操作移出），这次操作不可能让计数减少，直接放行；是的话，看
     * `$becomesEnabledSuperAdmin`——操作生效后 `$id` 自己还是不是"启用
     * 超管"，是则算它自己存活，放行；否则看排除 `$id` 后集合里还剩几个，
     * 剩 0 个才拒绝。
     *
     * @throws ApiException admin_last_super_admin_protected
     */
    private function assertSurvivesWithLock(int $id, bool $becomesEnabledSuperAdmin): void
    {
        $lockedIds = array_map(static fn (array $row): int => (int) $row['id'], $this->lockEnabledSuperAdminRows());

        if (!in_array($id, $lockedIds, true)) {
            return;
        }

        if ($becomesEnabledSuperAdmin) {
            return;
        }

        $remaining = array_filter($lockedIds, static fn (int $lockedId): bool => $lockedId !== $id);
        if ($remaining === []) {
            throw new ApiException(ErrorCode::AdminLastSuperAdminProtected);
        }
    }

    /**
     * 锁住当前全部"启用超管"行（`status=1` 且 `auth` 含 `*`），`ORDER BY id`
     * 保证一致的加锁顺序（见 `assertSurvivesWithLock()` PHPDoc）。`auth` 是
     * 原生 MySQL `json` 列（见 `20260910000002_create_admin_tables.php`），
     * 用 `JSON_CONTAINS` 在 SQL 层过滤，不取回全表 `status=1` 行到 PHP 里
     * 再筛（避免锁住无关的普通启用管理员行）。
     *
     * @return array<int, array{id: int|string}>
     */
    private function lockEnabledSuperAdminRows(): array
    {
        return Db::name('admin')
            ->where('status', 1)
            ->whereRaw("JSON_CONTAINS(`auth`, '\"*\"')")
            ->order('id', 'asc')
            ->lock(true)
            ->field(['id'])
            ->select()
            ->toArray();
    }

    /**
     * 硬要求 4（协调者返工要求）：授予的权限集合必须是操作者自身权限集合的
     * 子集——操作者 `auth` 含 `*` 时视为全集，可授任意权限（含 `*`）；否则
     * 不能授出自己没有的权限点，尤其不能授出 `*`。授予空集永远合法（任何人
     * 自身权限集合的子集都包含空集），无需查库。
     *
     * 操作者自身权限固定现查数据库（与"最后超管保护"同一纪律），不信任
     * 请求时刻缓存在模型实例上的 `auth`。
     *
     * @param array<int, string> $grantedAuth
     *
     * @throws ApiException admin_auth_grant_exceeds_self
     */
    private function assertAuthGrantWithinSelf(int $actingAdminId, array $grantedAuth): void
    {
        if ($grantedAuth === []) {
            return;
        }

        $actingRow  = Db::name('admin')->where('id', $actingAdminId)->field(['auth'])->find();
        $actingAuth = $actingRow === null ? [] : $this->decodeAuth($actingRow['auth']);

        if (in_array('*', $actingAuth, true)) {
            return;
        }

        foreach ($grantedAuth as $point) {
            if (!in_array($point, $actingAuth, true)) {
                throw new ApiException(ErrorCode::AdminAuthGrantExceedsSelf);
            }
        }
    }

    /**
     * 硬要求 5：目标是操作者自己时放行；否则目标现有 `auth` 的每个权限点都要在操作者 `auth` 里，
     * 操作者含 `*` 视为全集。判定复用硬要求 4 的子集口径。
     *
     * @param array<string, mixed> $target `findOrFail()` 的结果
     *
     * @throws ApiException admin_target_exceeds_self
     */
    private function assertTargetWithinSelf(array $target, int $actingAdminId): void
    {
        if ((int) $target['id'] === $actingAdminId) {
            return;
        }

        $actingRow  = Db::name('admin')->where('id', $actingAdminId)->field(['auth'])->find();
        $actingAuth = $actingRow === null ? [] : $this->decodeAuth($actingRow['auth']);

        if (in_array('*', $actingAuth, true)) {
            return;
        }

        foreach ($this->decodeAuth($target['auth']) as $point) {
            if (!in_array($point, $actingAuth, true)) {
                throw new ApiException(ErrorCode::AdminTargetExceedsSelf);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function decodeAuth(mixed $rawAuth): array
    {
        $auth = is_string($rawAuth) ? json_decode($rawAuth, true) : $rawAuth;

        return is_array($auth) ? array_values($auth) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('admin')->where('id', $id)->field(self::ADMIN_FIELDS)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'name'          => (string) $row['name'],
            'status'        => (int) $row['status'],
            'auth'          => $this->decodeAuth($row['auth']),
            'lang'          => (string) $row['lang'],
            'login_at'      => $row['login_at'] === null ? null : (string) $row['login_at'],
            'login_ip'      => (string) $row['login_ip'],
            'login_count'   => (int) $row['login_count'],
            'last_login_at' => $row['last_login_at'] === null ? null : (string) $row['last_login_at'],
            'last_login_ip' => (string) $row['last_login_ip'],
            'created_at'    => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at'    => $row['updated_at'] === null ? null : (string) $row['updated_at'],
            // 硬要求 2：绝不回显口令哈希，固定回显占位串——admin.password
            // 按建号约束恒非空，因此这里不需要区分"未配置"的空串场景。
            'password' => SecretMask::MASK,
        ];
    }

    private function assertStatus(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $status = (int) $value;
        if (!in_array($status, self::ALLOWED_STATUS_VALUES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $status;
    }

    private function assertName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $name = trim($value);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $name;
    }

    /**
     * `admin.name` 唯一索引（`uk_name`，utf8mb4_0900_ai_ci，不分大小写/重音）。
     * `$excludeId` 为 null 表示创建场景；更新场景排除自身。
     */
    private function assertNameNotTaken(string $name, ?int $excludeId): void
    {
        $builder = Db::name('admin')->where('name', $name);
        if ($excludeId !== null) {
            $builder->where('id', '<>', $excludeId);
        }

        if ($builder->find() !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @return array<int, string>
     */
    private function assertAuth(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $auth = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || mb_strlen($item) > self::MAX_AUTH_ITEM_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            // ：除 `*` 外必须是权限点目录里的点，填错的不再被静默保存（账号实际拿不到权限）。
            if ($item !== '*' && !$this->permissionCatalog->exists($item)) {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('admin_manage.unknown_permission', ['item' => $item]));
            }
            $auth[] = $item;
        }

        return array_values(array_unique($auth));
    }

    private function assertLang(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return trim($value);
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
     * `name` 模糊筛选转义 LIKE 特殊字符（与 `AdminUserService::escapeLike()` 同一做法）。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
