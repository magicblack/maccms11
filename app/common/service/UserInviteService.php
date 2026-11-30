<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\points\PointsBizTypeRegistry;
use think\facade\Db;

/**
 * 邀请关系（阶段 7「用户与账号」计划任务包 7D「邀请关系与用户画像」，v11
 * 取舍第 5 条）：邀请码生成、注册时建立 pid 链、邀请人数计数、下线分页
 * 查询。**本类不涉及任何积分发放**——积分购买/邀请奖励/三级分润全部归
 * 阶段 11（v11 取舍第 4 条），本批次只建立"关系"数据。
 *
 * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2 追加 `summary()`
 * （会员端邀请概况聚合视图，`GET /api/user/invite/summary`，设计文档第
 * 4.7 节）——**只读聚合，不写任何数据、不发放任何积分**，与类文档上一段
 * 的"不涉及积分发放"不矛盾，放在本类是因为它需要的邀请码/下线计数与
 * `generateCode()`/`listInvitees()` 同源，避免另开一个只有一个方法的
 * Service。
 *
 * 邀请码规则：8 位，大写字母 + 数字，去掉容易混淆的字符（`0`/`O`、`1`/`I`/
 * `L`），共 31 个候选字符；`user.invite_code` 列**没有唯一索引**（v11 取舍
 * 第 5 条明确"列无唯一约束，靠生成时查重 + 注册时精确匹配"，存量 v10 数据
 * 大量为空，加唯一约束会在迁移阶段冲突），因此并发安全靠生成时"查重后
 * 条件更新"而不是数据库唯一约束或应用层互斥锁：
 * 1. 已有邀请码直接返回（幂等，不占用下面的查重/更新路径）；
 * 2. 随机生成候选码，查一次是否已被别的会员占用；
 * 3. 空闲则用 `WHERE id=? AND invite_code=''` 条件更新，仅在本行仍为空
 *    时才写入，`affected_rows===1` 才算成功，否则重试（本会员的邀请码
 *    在这期间被并发请求写入 → 直接读回复用，天然幂等；候选码被另一会员
 *    抢先占用 → 换新候选码重试）。
 *
 * **已知残余风险**（协调者可接受，未做进一步加固）：第 2/3 步之间存在极
 * 短的查-写间隙，理论上两个并发请求可能在这个间隙内都查到同一候选码"空
 * 闲"、都把它写给了不同会员，从而产生重复邀请码。8 位候选空间约 8.5×10¹¹
 * （31⁸），任意两次随机抽样发生碰撞的概率可忽略不计（50 次并发抽样的碰撞
 * 概率约 1.4×10⁻⁶）；真正需要杜绝这类极端情况须引入唯一索引或应用层互斥
 * 锁，与 v11 取舍第 5 条"生成时查重 + 注册时精确匹配"这一明确选定的方案
 * 冲突，故本批次不做，留作已知风险记录。
 */
final class UserInviteService
{
    private const MAX_ATTEMPTS = 20;

    /** 一键生成按 id 分批（v10 `chunk(500)`）。 */
    private const BULK_CHUNK = 500;

    private const INVITEE_ALLOWED_QUERY_KEYS = ['level', 'page', 'per_page'];

    /** `summary()` 汇总的四类邀请相关积分流水（不含冲正——19I-2 目前无调用方，见设计文档第 4.5 节）。 */
    private const SUMMARY_POINTS_BIZ_TYPES = [
        PointsBizTypeRegistry::INVITE_REGISTER,
        PointsBizTypeRegistry::INVITE_VISIT,
        PointsBizTypeRegistry::INVITE_MILESTONE,
        PointsBizTypeRegistry::INVITE_COMMISSION,
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly InviteCodeGenerator $codeGenerator,
    ) {
    }

    /**
     * 幂等：已有邀请码直接返回；否则生成一个新的写入并返回。
     *
     * @throws \RuntimeException 候选码连续冲突超过重试上限（理论上不可能
     *         触发，见类注释「已知残余风险」的概率量级）
     */
    public function generateCode(User $user): string
    {
        if ($user->invite_code !== '') {
            return $user->invite_code;
        }

        $code              = $this->assignCode((int) $user->id);
        $user->invite_code = $code;

        return $code;
    }

    /**
     * 后台「一键生成邀请码」：给全部 `invite_code` 为空的
     * 会员各生成一个，按 id 分批，不看状态（v10 同）。返回本次生成数。
     */
    public function generateMissingCodes(): int
    {
        $generated = 0;
        $afterId   = 0;

        while (true) {
            /** @var list<int|string> $ids */
            $ids = Db::name('user')->where('invite_code', '')->where('id', '>', $afterId)->order('id', 'asc')->limit(self::BULK_CHUNK)->column('id');
            if ($ids === []) {
                return $generated;
            }

            foreach ($ids as $id) {
                $this->assignCode((int) $id);
                $generated++;
            }

            $afterId = (int) end($ids);
        }
    }

    /**
     * 按 id 给一个当前为空的会员写邀请码（并发口径见类文档）；本行已被并发写入时返回那一个。后台新建会员也走这里（，
     * v10 `User::saveData()` 新建即生成）。
     */
    public function assignCode(int $userId): string
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $candidate = $this->codeGenerator->next();

            $taken = Db::name('user')->where('invite_code', $candidate)->count() > 0;
            if ($taken) {
                continue;
            }

            $affected = Db::name('user')
                ->where('id', $userId)
                ->where('invite_code', '')
                ->update(['invite_code' => $candidate, 'updated_at' => date('Y-m-d H:i:s')]);

            if ($affected === 1) {
                return $candidate;
            }

            // affected===0：要么本会员的邀请码已被另一次并发请求写入（幂等
            // 直接返回那一个），要么候选码被别的会员抢先占用（继续下一轮
            // 换新候选码重试）。
            /** @var string|null $current */
            $current = Db::name('user')->where('id', $userId)->value('invite_code');
            if ($current !== null && $current !== '') {
                return $current;
            }
        }

        throw new \RuntimeException('invite code generation exhausted retries for user_id=' . $userId);
    }

    /**
     * 注册时解析 `invite_code` 参数：未提供/空串、查无此码、邀请人 `status !== 1`（待激活或已封禁）一律返回 `null`
     * ——不建立 pid 链，注册照常进行（，照 v10 `User::register()`/`loginOrRegister()` 的
     * `getUserIdByInviteCode()` 查不到即 0、静默忽略）。三种情形结果相同，不泄露「码存在但账号状态异常」。
     * 邀请人状态异常时视为无邀请人是 v11 的安全收紧（v10 不看状态，会给被封禁账号记邀请奖励）。
     */
    public function resolveInviter(?string $inviteCode): ?User
    {
        if ($inviteCode === null) {
            return null;
        }

        $normalized = strtoupper(trim($inviteCode));
        if ($normalized === '') {
            return null;
        }

        /** @var User|null $inviter */
        $inviter = User::where('invite_code', $normalized)->find();

        // ：`utf8mb4_0900_ai_ci` 下软连字符等可忽略字符与空串相等，`invite_code` 出厂空串，SQL 命中后再逐字节核对，
        // 免得这类输入被记到任意一个还没有邀请码的会员头上。
        return $inviter !== null && self::codeMatches($inviter, $normalized) && $inviter->status === 1 ? $inviter : null;
    }

    /**
     * 旧入口 `uid` 参数指定邀请人（v10 `User::register()` 在 `invite_code` 为空时用 `$param['uid']`）：
     * 不存在或状态异常返回 `null`，口径同 {@see resolveInviter()}。
     */
    public function resolveInviterById(int $userId): ?User
    {
        if ($userId <= 0) {
            return null;
        }

        /** @var User|null $inviter */
        $inviter = User::find($userId);

        return $inviter !== null && $inviter->status === 1 ? $inviter : null;
    }


    /**
     * v10 一次性继承规则（v10 事实一节）：`pid`=邀请人，`pid_2`=邀请人的
     * `pid`，`pid_3`=邀请人的 `pid_2`；邀请人自身没有上级时对应位置为 0。
     * 未提供邀请人时三列均为 0（`user` 表默认值）。
     *
     * @return array{pid: int, pid_2: int, pid_3: int}
     */
    public function buildPidChain(?User $inviter): array
    {
        if ($inviter === null) {
            return ['pid' => 0, 'pid_2' => 0, 'pid_3' => 0];
        }

        return [
            'pid'   => $inviter->id,
            'pid_2' => $inviter->pid,
            'pid_3' => $inviter->pid_2,
        ];
    }

    /**
     * 邀请人 `invite_count` 原子 +1（`Db::raw()` 原地递增，同
     * `SearchService::resolveOrderedIds()` 既有写法，单条 UPDATE 语句由
     * InnoDB 保证原子性，不需要应用层加锁）。调用方须在会员注册的同一个
     * 事务内调用，保证"新会员写入"与"邀请人计数 +1"同生共死。
     */
    public function creditInviteCount(int $inviterId): void
    {
        Db::name('user')->where('id', $inviterId)->update([
            'invite_count' => Db::raw('invite_count + 1'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * `GET /api/user/invitees`：按层级分页查询当前会员的下线，只返回下线
     * 的公开字段（`id`/`nick_name`/`created_at`），不返回 `name`（登录账号）/
     * `email`/`phone` 等可用于联系或登录的敏感字段。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function listInvitees(User $user, array $query): array
    {
        self::assertNoUnknownKeys($query, self::INVITEE_ALLOWED_QUERY_KEYS);

        if (!array_key_exists('level', $query)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $level  = (int) $query['level'];
        $column = match ($level) {
            1       => 'pid',
            2       => 'pid_2',
            3       => 'pid_3',
            default => null,
        };

        if ($column === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $builder = Db::name('user')->where($column, $user->id);

        $total = (clone $builder)->count();
        $rows  = $builder->field(['id', 'nick_name', 'created_at'])
            ->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'nick_name'  => (string) $row['nick_name'],
                'created_at' => $row['created_at'],
            ], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * v10 `api.php/user/get_reward_list` 兼容用途新增（阶段 19L「v10 旧
     * 入口兼容」计划批次四返工，`app\common\service\user\LegacyUserService::
     * getRewardList()` 调用）：v10 该动作直接 `Db::name('User')->select()`
     * 不做字段收紧，暴露 `user_id`/`user_name`/`user_nick_name`/
     * `user_invite_code`/`user_invite_count`/`user_reg_time`（没有选
     * `user_pwd` 等真正敏感字段，只是没有显式收紧成白名单）。
     *
     * **与 {@see self::listInvitees()} 是两个独立方法，不是共用一份输出
     * 靠参数切换**：`listInvitees()` 专供 v11 原生端点
     * `GET /api/user/invitees` 使用，`tests/Feature/UserInviteHttpTest.php`
     * 明确断言 `not->toHaveKey('name')`（"只暴露公开字段：id/nick_name/
     * created_at，不含 name/email/phone"，安全动机的既定收紧）——v10 协议
     * 兼容层必须暴露 `name`（对应这里的 `name`），两者字段收紧策略正好
     * 相反，合并成一个方法、用参数切换默认暴露范围，只要有一次疏忽把
     * 默认值选错，就会把 v10 兼容层的宽字段集泄露到原生端点，风险不对称，
     * 因此宁可接受少量重复也保持两个独立方法。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listInviteesLegacy(User $user, int $level, int $page, int $perPage): array
    {
        $column = match ($level) {
            2       => 'pid_2',
            3       => 'pid_3',
            default => 'pid',
        };

        $builder = Db::name('user')->where($column, $user->id);

        $total = (clone $builder)->count();
        $rows  = $builder->field(['id', 'name', 'nick_name', 'invite_code', 'invite_count', 'created_at'])
            ->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'           => (int) $row['id'],
                'name'         => (string) $row['name'],
                'nick_name'    => (string) $row['nick_name'],
                'invite_code'  => (string) $row['invite_code'],
                'invite_count' => (int) $row['invite_count'],
                'created_at'   => $row['created_at'],
            ], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 默认主题 `/user/reward` 页：`level` 2/3 取 `pid_2`/`pid_3`，
     * 其余一律一级（v10 `else` 分支）；`id desc`（v10 `user_id desc`）。
     *
     * @return array{items: array<int, array{id: int, name: string, nick_name: string, created_at: mixed}>, total: int, page: int, pagecount: int}
     */
    public function pageInvitees(User $user, int $level, int $page, int $limit): array
    {
        $column = match ($level) {
            2       => 'pid_2',
            3       => 'pid_3',
            default => 'pid',
        };
        $builder = Db::name('user')->where($column, $user->id);
        $total   = (clone $builder)->count();
        $rows    = $builder->field(['id', 'name', 'nick_name', 'created_at'])->order('id', 'desc')->page($page, $limit)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'name'       => (string) $row['name'],
                'nick_name'  => (string) $row['nick_name'],
                'created_at' => $row['created_at'],
            ], $rows),
            'total'     => $total,
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
        ];
    }

    /**
     * 默认主题 `/user/invite` 页：一级下线 `id desc` 分页，
     * 每行带 `invite_count` 与本页一级下线各自的二级下线 `sub_invitees`（一次 `whereIn` 查出，`id desc`）/`sub_count`。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, pagecount: int}
     */
    public function invitePageList(User $user, int $page, int $limit): array
    {
        $builder = Db::name('user')->where('pid', $user->id);
        $total   = (clone $builder)->count();
        $rows    = $builder->field(['id', 'name', 'nick_name', 'invite_code', 'invite_count', 'created_at'])
            ->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $subMap = [];
        if ($rows !== []) {
            $subs = Db::name('user')->whereIn('pid', array_column($rows, 'id'))
                ->field(['id', 'name', 'nick_name', 'invite_count', 'created_at', 'pid'])->order('id', 'desc')->select()->toArray();
            foreach ($subs as $sub) {
                $subMap[(int) $sub['pid']][] = [
                    'id'           => (int) $sub['id'],
                    'name'         => (string) $sub['name'],
                    'nick_name'    => (string) $sub['nick_name'],
                    'invite_count' => (int) $sub['invite_count'],
                    'created_at'   => $sub['created_at'],
                ];
            }
        }

        return [
            'items' => array_map(static function (array $row) use ($subMap): array {
                $sub = $subMap[(int) $row['id']] ?? [];

                return [
                    'id'           => (int) $row['id'],
                    'name'         => (string) $row['name'],
                    'nick_name'    => (string) $row['nick_name'],
                    'invite_code'  => (string) $row['invite_code'],
                    'invite_count' => (int) $row['invite_count'],
                    'created_at'   => $row['created_at'],
                    'sub_invitees' => $sub,
                    'sub_count'    => count($sub),
                ];
            }, $rows),
            'total'     => $total,
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
        ];
    }

    /**
     * `GET /api/user/invite/summary`：会员端邀请概况聚合视图（阶段 19
     * 「邀请奖励与多级分佣体系」计划任务包 19I-2，设计文档第 4.7 节）。
     * 全部数据来自已有列/已有查询的组合，只在这里第一次被聚合到一起：
     *
     * - `invite_code`：当前邀请码（可能是空串——`generateCode()` 未调用
     *   过时的默认值，本方法不代为生成）；
     * - `invitees`：一/二/三级下线人数，计算口径与 `listInvitees()` 完全
     *   一致（同一批 `pid`/`pid_2`/`pid_3` 等于当前会员 id 的行数）；
     * - `milestone`：里程碑总开关、当前邀请人数、已发放到的档位、下一档
     *   还差多少人（`null` 表示关闭或已经没有更高档位）；
     * - `points_totals`：四类邀请相关积分流水各自的历史累计（`biz_type`
     *   分组求和，不含冲正——19I-2 目前无调用方）。
     *
     * @return array{
     *     invite_code: string,
     *     invitees: array{level_1: int, level_2: int, level_3: int},
     *     milestone: array{status: bool, invite_count: int, reward_level: int, next_tier: array{count: int, remaining: int}|null},
     *     points_totals: array<string, int>
     * }
     */
    public function summary(User $user): array
    {
        $invitees = [
            'level_1' => Db::name('user')->where('pid', $user->id)->count(),
            'level_2' => Db::name('user')->where('pid_2', $user->id)->count(),
            'level_3' => Db::name('user')->where('pid_3', $user->id)->count(),
        ];

        /** @var array{milestone_status: bool, milestone_tiers: string} $inviteConfig */
        $inviteConfig = $this->configService->get('invite');
        $inviteCount  = (int) $user->invite_count;
        $rewardLevel  = (int) $user->invite_reward_level;

        $nextTier = null;
        foreach (InviteMilestoneService::decodeTiers((string) $inviteConfig['milestone_tiers']) as $tier) {
            if ($tier['count'] > $rewardLevel) {
                $nextTier = ['count' => $tier['count'], 'remaining' => max(0, $tier['count'] - $inviteCount)];

                break;
            }
        }

        $pointsTotals = [];
        foreach (self::SUMMARY_POINTS_BIZ_TYPES as $bizType) {
            $pointsTotals[$bizType] = (int) Db::name('points_log')
                ->where('user_id', $user->id)
                ->where('biz_type', $bizType)
                ->sum('points');
        }

        return [
            'invite_code' => $user->invite_code,
            'invitees'    => $invitees,
            'milestone'   => [
                'status'       => (bool) $inviteConfig['milestone_status'],
                'invite_count' => $inviteCount,
                'reward_level' => $rewardLevel,
                'next_tier'    => $nextTier,
            ],
            'points_totals' => $pointsTotals,
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     */
    private static function assertNoUnknownKeys(array $query, array $allowedKeys): void
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /** 库中邀请码（不区分大小写，同输入的 strtoupper()）与输入逐字节一致；空串永不匹配。 */
    public static function codeMatches(User $user, string $normalized): bool
    {
        $stored = (string) $user->invite_code;

        return $stored !== '' && hash_equals(strtoupper($stored), $normalized);
    }
}
