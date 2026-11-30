<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\auth\LegacyPasswordVerifier;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\CollationKey;
use migration\support\Convert;
use migration\support\Dedup;
use migration\support\Ledger;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_user` → `user` + `user_group_map`（阶段 7 计划任务包 7E「v10 会员迁移」）。
 * 公共口径与 `ArtStep`/`VodStep` 一致：分块处理（keyset 按 `user_id` 升序，
 * 默认 500，`--chunk` 可调 1-2000）、`ChunkedTargetGuard` 覆盖保护、账本按行
 * 哈希跳过未变化行——`mac_user` 在真实站点上可能是十万行级的大表，不能像
 * `UserGroupStep`/`AdminStep` 那样整表读进 PHP 数组。
 *
 * 与内容类 Step 的差异：`user.name` 有真实唯一约束（`uk_name`），而 v10
 * `mac_user` 只有普通索引、允许重名——去重复用 `AdminStep` 的做法
 * （`Dedup::assignUnique()` + `CollationKey`），但去重必须看到全表的
 * `(user_id, user_name)` 才能判定，因此 `run()`/`precheck()` 先用一次轻量
 * 查询建好「全表去重后的最终名字」「全表 id 集合」「目标会员组 id 全集」
 * 「邀请码去重结果」几张映射表（`buildContext()`），再按块读取完整行做转换——
 * 这样既满足"不整表读入完整行"的分块要求，又能做到跨块去重。`user` 表除
 * 主键外只有这一个唯一约束，不像 `admin`/`type` 还需要 `TargetGuard` 的
 * `target_conflict` 分支：`ChunkedTargetGuard` 本身也不提供这一检查（其类
 * 文档已注明"vod 系列目标表除主键外没有其它唯一约束"），这里的正确性来自
 * 另一层不变式——`ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget()`/
 * `checkTargetPage()` 保证目标 `user` 表要么整表为空、要么全部行都是本 CLI
 * 迁移写入过的（否则整步骤拒绝执行），因此重跑时不可能出现"v10 侧新分配的
 * 名字与 v11 原生注册用户重名"这种跨批次冲突，批内去重（`buildContext()`）
 * 已经足够；写入后仍用 `upsertVerified()` 二次核对唯一键（同 `AdminStep`），
 * 作为写入路径本身的防御。
 *
 * **列的"归属"划分（独立审核 7E 返工 P1-1，最核心的设计变更）**：`user` 表
 * 不是纯只读的历史归档表——7A/7B/7C/7D 已经给它接了大量运行期写入路径
 * （改密、改资料、封禁、分配 VIP/组、邀请码生成与计数、md5 登录重写……），
 * 逐个源码核实（见下方"运行期写入路径清单"）后，把列分成两类：
 *
 * - **`MIGRATION_OWNED_COLUMNS`**（迁移持续拥有）：核实过当前 v11 代码库
 *   里没有任何运行期写入路径的列。这些列参与"目标行自上次迁移后是否被
 *   站长改过"的判定（`target_modified`），也是重跑时判断"要不要重新写这一
 *   行"的依据（`Ledger` 按行哈希）。
 * - 不在这份清单里的列（下面统称"应用层拥有"）：一律从上述哈希判定与
 *   `upsertVerified()` 的 `ON DUPLICATE KEY UPDATE` 列表中剔除——它们只在
 *   **本行第一次被插入**时由迁移写一次初始值，此后迁移永远不再碰它们，
 *   不管源库这一列后面变不变。**7E-fix P3**：这意味着源库这些列后续的变化
 *   对报告完全零信号——`run()` 用独立账本子命名空间（`APP_OWNED_LEDGER_STEP`）
 *   单独追踪它们的源库取值，每次运行统计"自上次判定后又变化"的行数，跑完
 *   一次性汇总成一条 `user_app_owned_source_changed` info（`appOwnedAttributes()`/
 *   `USER_APP_OWNED_SOURCE_CHANGED`）——纯提示，不影响任何写入决策。
 *
 * 不这样做会有两个后果，都已被独立审核第一轮命中：
 * 1. 只要任何一个已迁移会员登录过一次（md5 重写密码）、改过资料/密码、被
 *    封禁、被分配过 VIP/组，`target_modified` 就会命中，`guard()` 拒绝整
 *    步——`run()` 在 `guard()` 失败时直接整体 `return`，等于所有会员（包括
 *    全新的、从未处理过的源库行）都写不进去；这在真实站点上线后几乎必然
 *    在几分钟内发生。
 * 2. 即使某次因为其它列（如改名去重结果变化）触发了重写，`upsertVerified()`
 *    原先对全部列做 `ON DUPLICATE KEY UPDATE`，会把 `password`/`status`/
 *    `vip_end_at`/`updated_at` 等应用层已经改过的值覆盖回 v10 迁移时的
 *    快照——最直接的例子就是把已经重写成 bcrypt 的密码覆盖回裸 md5。
 *
 * **运行期写入路径清单**（本仓库当前代码，逐列核实结论）：
 * - `password`：`UserAuthService::login()`（v10 旧形态口令首登重写， 起旧形态以 `v10md5$` 前缀写入）/
 *   `UserProfileService::changePassword()` / `AdminUserService::resetPassword()`。
 * - `updated_at`：以上全部路径都会一并更新。
 * - `status`：`AdminUserService::updateStatus()`（封禁/解封）。
 * - `nick_name`/`qq`/`email`/`phone`：`UserProfileService::updateProfile()`
 *   （会员中心自助改资料）。
 * - `vip_end_at`：`AdminUserService::updateGroups()`（后台分配会员组时可选
 *   携带）。
 * - `invite_code`：`UserInviteService::generateCode()`（原值为空时懒生成）。
 * - `invite_count`：`UserInviteService::creditInviteCount()`（邀请人计数
 *   原子 +1）。
 * - `invite_reward_at`/`invite_reward_level`：当前代码库没有任何写入路径
 *   （字段存在但功能未实现），出于与 `invite_count` 同族、未来大概率一起
 *   出现写入路径的前瞻考虑，一并排除在 `MIGRATION_OWNED_COLUMNS` 之外。
 * - `points`/`points_froze`：当前代码库没有任何写入路径（积分消耗/获取
 *   体系尚未实现，`ArtService`/`VodService`/`MangaService` 的 `points` 是
 *   内容表自己的同名列，与 `user.points` 无关），出于"积分体系是明确会在
 *   后续阶段做的既定功能"的前瞻考虑，同样排除。
 * - `login_ip`/`last_login_ip`/`login_count`/`login_at`/`last_login_at`：
 *   当前 `UserAuthService::login()` 并未实际写这几列（登录审计走的是
 *   `user_access_log`，与这几列是两套机制），但语义上这些就是"每次登录都
 *   会变"的运行期状态，一旦补上写入路径就会立刻触发 `target_modified`，
 *   前瞻性排除。
 *
 * `MIGRATION_OWNED_COLUMNS` 因此只剩：`name`（`uk_name`，且当前也没有任何
 * "改登录账号名"的入口）、`portrait`/`portrait_thumb`/`openid_qq`/
 * `openid_weixin`/`question`/`answer`/`lang`/`extend`/`random`/`down_quota`
 * （均无写入路径）、`pid`/`pid_2`/`pid_3`/`reg_ip`/`created_at`（只在会员
 * 创建那一刻确定，此后语义上不会变——v11 原生注册 `UserAuthService::
 * register()` 只在插入新行时写一次 `pid` 链，不会回头改已存在的行）。
 *
 * v10 事实：`user_status` 只有禁用(0)/启用(1)二态（`application/admin/
 * view_new/user/info.html` 的两个 radio 分别标 disable/enable）——但独立
 * 审核 7E 返工 P2-5 指出，v10 语义上这个"禁用"经常同时承担"新注册待人工
 * 审核"的含义（v10 本身没有区分），直接映射成 v11 的"封禁"（2）并不准确。
 * 协调者裁定：v10 0 → v11 **0（待激活）**，保留"未审核/待处理"语义；v10 1
 * （启用）→ v11 1（正常）。v11 三态下 `status !== 1` 一律拒绝登录
 * （`UserAuthService::login()`），待激活与封禁在登录效果上一致，只是语义
 * 与后续人工处理方式不同（待激活可能后续被审核通过，封禁需要管理员主动
 * 解封）——迁移本身不产生真正的"封禁"（2），这个状态只能由 7C 的后台封禁
 * 操作在迁移之后产生。
 *
 * `group_id` 逗号串拆入 `user_group_map`：首个保留下来的 id 记 `sort=0`
 * （主组），其余按原顺序递增；元素 <=0（`user_group_map_invalid`）、
 * 等于游客组 1（`user_group_map_guest_skipped`——会员不应属于游客组，
 * v11 取舍第 1 条"游客视为组 1"是给未登录访客的默认口径，不代表注册会员
 * 可以真的挂在游客组下）、或在目标 `user_group` 表不存在（
 * `user_group_map_orphan`）的元素一律丢弃、只 warn，不拒绝整行；一个会员
 * 丢弃后若一个组都不剩，`UserAccessService`（v11 取舍第 1 条）按"登录会员
 * 无映射视为组 2"处理，不需要在这里补写一条默认映射行。
 *
 * **`user_group_map` 的独立变更检测与"站长改动不覆盖"**（独立审核 7E 返工
 * P1-2）：`group_ids` 不是 `attributes` 的一部分，原先只在 `attributes`
 * 的整体哈希不变时才被认为"没有变化"——这导致"源库只改了 `group_id`、其它
 * 列都没变"时，`user_group_map` 完全不会被重新计算，也没有任何提示。现在
 * `group_ids` 用独立的账本子命名空间（`GROUP_LEDGER_STEP`）单独追踪：每次
 * 都会把"这次从源库算出来的 group_ids"与"账本记录的上次判定结果"比较，
 * 变化时才继续往下走；这时再把"目标 `user_group_map` 现在实际的内容"与
 * "账本记录的上次判定结果"比较——一致就说明这段时间没人手动改过，安全套用
 * 新值；不一致就说明站长在这之后用 7C 的分配组端点改过，按"站长改动不覆盖"
 * 原则跳过写入、只 warn（`user_group_map_target_modified`），并把这次源库
 * 算出的值记为新的判定基线（避免源库状态没变时同一个冲突反复报警；源库
 * 后面再变一次，会作为新的冲突重新报一次）。**7E-fix P2-1**：以上比较之前
 * 先看目标现状是否已经等于这次的期望值，相等则视为一致，静默更新基线、
 * 不告警——否则"源库变 B→站长改 C（告警一次，基线记为 B）→站长改回 A→
 * 源库变回 A"这种时序，最后一步 actual 已经等于新 desired（A），但基线还
 * 停在 B，会被旧逻辑误判成新冲突再报一次。
 *
 * `vip_end_at`：`user_end_time` 经 `Convert::unixToDatetime()`（0 → NULL）；
 * 只在首次插入时写一次，此后属于应用层拥有（见上）。
 *
 * `invite_code`/`invite_count`/`invite_reward_at`/`invite_reward_level`：
 * v10 现行仓库（含站点二次开发）的 `mac_user` 确实带有这四列（`user_invite_
 * code`/`user_invite_count`/`user_invite_reward_time`/`user_invite_reward_
 * level`，`<v10 源码目录>/official_maccms10_schema.sql` 与
 * `application/install/sql/install.sql` 两份 schema 逐字段一致确认过），
 * 直接迁入；读取一律用 `$row['user_invite_xxx'] ?? <默认值>`，容错真正的
 * 官方旧版本裸装（没有这四列）时留空，不因缺列报错。**`invite_code` 查重**
 * （独立审核 7E 返工 P2-3）：v11 `user.invite_code` 没有唯一约束（迁移前
 * 大量为空，应用层——`UserInviteService::generateCode()`——兜底查重生成），
 * 迁移同样必须在应用层做：`buildContext()` 一次性算出"目标库已有的非空
 * 邀请码"（覆盖此前已迁移的行与 v11 原生生成的邀请码）与"本批次内按
 * `user_id` 升序先到先得"的结果，冲突（撞已有值或撞批内更早的行）的一律
 * 清空为 `''`、warn（`user_invite_code_duplicate`），不拒绝整行。由于
 * `invite_code` 属于应用层拥有的列，这份查重结果只影响**首次插入**该行时
 * 写的初始值，重跑不会因为源库这一列变化而重新触发。
 *
 * `pid`/`pid_2`/`pid_3`：v10 应用层在注册时一次性继承写入源库，本步骤原样
 * 搬运，不重新计算；指向的 id 在源库 `mac_user` 中不存在时只 warn
 * （`user_pid_orphan`），照写原值（没有外键约束，纯信息性字段）。**已知
 * 局限**（独立审核 7E 返工 P3，写入计划「实施修订」）：这里的"不存在"是
 * 拿源库 `mac_user` 的全量 id 集合做参照，而不是"确实被本步骤成功迁移进
 * v11 `user` 表的 id 集合"——如果某个被引用的 id 自身因为不合法（如
 * `user_name` 为空）被跳过未写入，本检查不会发现这种情况下产生的真正
 * 孤儿引用（参照集合比理想中的"目标表已迁移 id 集合"更大，属于漏判而非
 * 误判）。`pid` 链没有外键约束、纯信息性展示用途，为此再做一次全量二次
 * 扫描不划算，接受这个已知局限。
 */
final class UserStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const NAME_MAX_LENGTH = 30;
    private const NAME_MIN_LENGTH = 3;

    // 与 app\api\controller\Auth::register() 的 `name` 校验正则一致
    // （字母/数字/下划线/短横线/中文），仅用于迁移时的格式提醒（warn），
    // 不用来拒绝行——v10 历史数据允许比这更宽松的字符集。
    private const NAME_FORMAT_PATTERN = '/^[A-Za-z0-9_\x{4e00}-\x{9fa5}-]+$/u';

    private const GUEST_GROUP_ID = 1;

    /** v10 user_status：1=启用。其余（含 0=禁用/未审核）映射为 v11 待激活。 */
    private const V10_STATUS_ENABLED = 1;

    private const V11_STATUS_PENDING = 0;
    private const V11_STATUS_NORMAL  = 1;

    /**
     * 迁移持续拥有、参与 `target_modified` 判定与重跑时"是否需要重写"判定
     * 的列——不含 `id`。清单来源与理由见类文档"运行期写入路径清单"。
     *
     * @var array<int, string>
     */
    private const MIGRATION_OWNED_COLUMNS = [
        'name', 'portrait', 'portrait_thumb', 'openid_qq', 'openid_weixin',
        'question', 'answer', 'lang', 'extend', 'random', 'down_quota',
        'pid', 'pid_2', 'pid_3', 'reg_ip', 'created_at',
    ];

    /**
     * `user_group_map` 独立变更检测用的账本子命名空间（同一张
     * `migration_ledger` 表，`step` 列区分），不是真实 Step 名字，不会与
     * `StepRegistry` 里的任何步骤冲突。
     */
    private const GROUP_LEDGER_STEP = 'user_group_map';

    /**
     * 应用层拥有列的独立变更检测账本子命名空间（同 `GROUP_LEDGER_STEP` 机制，
     * 见 `appOwnedAttributes()`/`run()` 末尾的汇总 `info()`）：只用于统计
     * "这些列源库这次又变了"的行数，纯提示、不影响任何写入决策
     * （独立审核 7E-fix P3）。
     */
    private const APP_OWNED_LEDGER_STEP = 'user_app_owned_source';

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(self::MIN_CHUNK, min(self::MAX_CHUNK, $chunkSize));
    }

    public function name(): string
    {
        return 'user';
    }

    /**
     * 预检用：迁移时会写入的会员 id——与 `run()`/`precheck()` 同一个 {@see self::transformRow()} 返回非 null 的行，
     * 诊断信息丢弃（`precheck()` 已经报过）。
     *
     * @return array<int, int>
     */
    public function plannedIds(): array
    {
        $context = $this->buildContext();
        $report  = new Report();
        $ids     = [];
        $cursor  = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                if ($this->transformRow($row, $context, $report) !== null) {
                    $ids[] = (int) $row['user_id'];
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['user_id'];
        }

        return $ids;
    }

    public function precheck(Report $report): void
    {
        $context = $this->buildContext();

        $cursor = 0;
        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                // 只关心 transformRow() 顺带写进 $report 的诊断信息（name 重复/
                // 格式、pid 孤儿、group_id 无效、邀请码冲突），不需要转换结果
                // 本身，precheck 不写库。
                $this->transformRow($row, $context, $report);
            }

            $cursor = (int) $rows[array_key_last($rows)]['user_id'];
        }

        $this->guard($report);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $context             = $this->buildContext();
        $ledger              = new Ledger();
        $cursor              = 0;
        $appOwnedChangedRows = 0;
        $passwordTaggedRows  = 0;

        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));

            $items = [];
            foreach ($rows as $row) {
                $item = $this->transformRow($row, $context, $report);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $ids = array_map(static fn (array $item): string => (string) $item['attributes']['id'], $items);

            $attrLedgerHashes     = $ledger->tableGetHashes($this->name(), $ids);
            $groupLedgerHashes    = $ledger->tableGetHashes(self::GROUP_LEDGER_STEP, $ids);
            $appOwnedLedgerHashes = $ledger->tableGetHashes(self::APP_OWNED_LEDGER_STEP, $ids);
            $actualGroupsByUser   = $this->loadActualGroupIds(array_map('intval', $ids));

            Db::transaction(function () use ($items, $ledger, $attrLedgerHashes, $groupLedgerHashes, $appOwnedLedgerHashes, $actualGroupsByUser, $report, &$appOwnedChangedRows, &$passwordTaggedRows): void {
                $attrHashes     = [];
                $groupHashes    = [];
                $appOwnedHashes = [];

                foreach ($items as $item) {
                    $id = (string) $item['attributes']['id'];

                    $newAttrHash     = RowHash::compute($this->ownedAttributes($item['attributes']));
                    $attrHashes[$id] = $newAttrHash;

                    if (($attrLedgerHashes[$id] ?? null) !== $newAttrHash) {
                        $this->upsertVerified($item['attributes'], $report);
                    }

                    // ：口令是应用层拥有列，只在本行首次写入时落库；首次写入且加了前缀的计数，见本方法末尾。
                    if (!isset($attrLedgerHashes[$id]) && str_starts_with((string) $item['attributes']['password'], LegacyPasswordVerifier::PREFIX)) {
                        ++$passwordTaggedRows;
                    }

                    // 独立审核 7E-fix P3：应用层拥有列一旦首次写入就不再由
                    // 迁移同步，源库这些列后续再变化也不会有任何提示——用
                    // 同一套"独立账本子命名空间"机制单独追踪它们的源库取值，
                    // 只统计变化行数（不影响写入决策，也不逐行 warn，纯 info
                    // 汇总，见本方法末尾的 report->info()）。
                    // ：口令按 v10 原值参与哈希（不是加前缀后的写入值），本 issue 之前迁移过的库重跑时不会把
                    // 每个旧形态会员都误报成「源库取值变化」。`array_replace` 保持键序，哈希与改动前一致。
                    $newAppOwnedHash      = RowHash::compute($this->appOwnedAttributes(array_replace($item['attributes'], ['password' => $item['source_password']])));
                    $previousAppOwnedHash = $appOwnedLedgerHashes[$id] ?? null;
                    $appOwnedHashes[$id]  = $newAppOwnedHash;
                    if ($previousAppOwnedHash !== null && $previousAppOwnedHash !== $newAppOwnedHash) {
                        ++$appOwnedChangedRows;
                    }

                    $userId           = (int) $item['attributes']['id'];
                    $groupHashes[$id] = $this->applyGroupMap(
                        $userId,
                        $item['group_ids'],
                        $groupLedgerHashes[$id]      ?? null,
                        $actualGroupsByUser[$userId] ?? [],
                        $report,
                    );
                }

                $ledger->tablePutRows($this->name(), $attrHashes);
                $ledger->tablePutRows(self::GROUP_LEDGER_STEP, $groupHashes);
                $ledger->tablePutRows(self::APP_OWNED_LEDGER_STEP, $appOwnedHashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['user_id'];
        }

        $report->info(
            $this->name(),
            ReportCode::USER_APP_OWNED_SOURCE_CHANGED,
            'mac_user',
            0,
            "共 {$appOwnedChangedRows} 行的应用层拥有列（password/nick_name/qq/email/phone/status/vip_end_at/邀请码等，详见类文档）源库取值自上次迁移判定后又发生变化，迁移不会同步覆盖，仅提示",
        );

        // ：只给计数，不回显任何口令或哈希。
        $report->info(
            $this->name(),
            ReportCode::USER_PASSWORD_LEGACY_TAGGED,
            'mac_user',
            0,
            "共 {$passwordTaggedRows} 个会员的 v10 口令是旧形态（md5 或明文），已加 v10md5\$ 前缀写入（明文先转 md5，不再明文落库）；会员用原口令登录、改密、绑定照常，首次登录或改密后改写为 bcrypt",
        );
    }

    // ---- 全表轻量上下文（去重名字 + 源库 id 全集 + 目标会员组 id 全集 + 邀请码去重）----

    /**
     * @return array{finalNames: array<int, string>, sourceIdSet: array<int, bool>, validGroupIds: array<int, bool>, inviteCodes: array<int, string>}
     */
    private function buildContext(): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery()->name('user');

        // 独立审核 7E-fix P2-2：本方法只用到 user_id/user_name（去重）与
        // user_invite_code（邀请码去重），不需要整表其它列——`mac_user` 在
        // 真实站点上可能是十万行级大表，SELECT * 会白白把不用的列（含大
        // 字段）也搬一遍。user_invite_code 在真正的官方旧版本裸装上可能不
        // 存在（类文档），field() 指定不存在的列会直接报 SQL 错误，因此先
        // 探测一次实际存在的列，只选交集——保留原有"缺列容错留空"的效果。
        $existingColumns = $query->getTableFields();
        $wantedColumns   = array_values(array_intersect(['user_id', 'user_name', 'user_invite_code'], $existingColumns));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->field($wantedColumns)->order('user_id', 'asc')->select()->toArray();

        $sourceIdSet = [];
        $dedupInput  = [];
        foreach ($rows as $row) {
            $id               = (int) $row['user_id'];
            $sourceIdSet[$id] = true;
            $dedupInput[]     = ['id' => $id, 'value' => (string) $row['user_name']];
        }

        // 独立审核第三轮 P1-1a 同款理由：`user.name` 是 utf8mb4_0900_ai_ci
        // （大小写/重音不敏感），纯 PHP mb_strtolower() 折叠不出这套等价关系。
        // 独立审核 7E 返工 P2-4：先按 500 个一批把全部原始名字的比较键批量
        // 算好，`Dedup::assignUnique()` 的 `$normalize` 闭包优先查这份预算
        // 好的映射，只有加后缀重试时产生的新字符串（原始数据里不存在）才会
        // 退回逐值查询——不改 `Dedup`/`CollationKey` 原有方法，`AdminStep`
        // 等既有调用方不受影响。
        $originalNames   = array_map(static fn (array $row): string => (string) $row['value'], $dedupInput);
        $precomputedKeys = CollationKey::keysBatched($originalNames);
        $normalize       = static function (string $value) use (&$precomputedKeys): string {
            if (!isset($precomputedKeys[$value])) {
                $precomputedKeys[$value] = CollationKey::key($value);
            }

            return $precomputedKeys[$value];
        };
        $finalNames = Dedup::assignUnique($dedupInput, self::NAME_MAX_LENGTH, [], $normalize);

        /** @var array<int, int|string> $groupIds */
        $groupIds = Db::name('user_group')->column('id');

        $validGroupIds = [];
        foreach ($groupIds as $groupId) {
            $validGroupIds[(int) $groupId] = true;
        }

        $inviteCodes = $this->resolveInviteCodes($rows);

        return [
            'finalNames'    => $finalNames,
            'sourceIdSet'   => $sourceIdSet,
            'validGroupIds' => $validGroupIds,
            'inviteCodes'   => $inviteCodes,
        ];
    }

    /**
     * 邀请码去重（独立审核 7E 返工 P2-3）：按 `user_id` 升序先到先得；先占用
     * 目标库已有的非空邀请码（覆盖此前已迁移的行与 v11 原生 `generateCode()`
     * 生成的邀请码），再逐行判定批内冲突。冲突（含撞已有值、撞批内更早的
     * 行）一律清空为 `''`，具体 warn 在 `transformRow()` 里对照原始值与
     * 这里的判定结果之后再报——这样报告的 source_id 能精确定位到"是哪一行
     * 被清空了"，而不是本方法里那种只有批量视角、拿不到 Report 上下文的写法。
     *
     * @param array<int, array<string, mixed>> $rows buildContext() 已经查好的 user_id/user_name/user_invite_code 三列（P2-2 起不再整表 SELECT *），源库缺 user_invite_code 列时 $row 里没有这个 key
     *
     * @return array<int, string> user_id => 去重后的最终邀请码（可能是空串）
     */
    private function resolveInviteCodes(array $rows): array
    {
        // 按 id 索引（不是只取值的扁平集合）：重跑时同一个 id 自己已经持有
        // 的邀请码不算"冲突"——否则每次重跑都会把已经成功迁移过的邀请码
        // 误判成"跟目标库已有值冲突"（目标库那份"已有值"其实就是它自己上
        // 次迁移写进去的），产生假警告。
        /** @var array<int, string> $existingByUser */
        $existingByUser = Db::name('user')->where('invite_code', '<>', '')->column('invite_code', 'id');

        $taken = [];
        foreach ($existingByUser as $code) {
            $taken[$code] = true;
        }

        $resolved = [];
        foreach ($rows as $row) {
            $id   = (int) $row['user_id'];
            $code = trim((string) ($row['user_invite_code'] ?? ''));

            if ($code === '') {
                $resolved[$id] = '';

                continue;
            }

            $alreadyOwnsThisCode = ($existingByUser[$id] ?? null) === $code;

            if (!$alreadyOwnsThisCode && isset($taken[$code])) {
                $resolved[$id] = '';

                continue;
            }

            $taken[$code]  = true;
            $resolved[$id] = $code;
        }

        return $resolved;
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名/列集合不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_user';

        $targetNonEmpty = Db::name('user')->count() > 0;
        $ledgerEmpty    = $ledger->tableIsEmpty($this->name());

        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, $targetNonEmpty, $ledgerEmpty)) {
            return false;
        }

        if ($ledgerEmpty) {
            return true;
        }

        $ok = true;

        $cursor = 0;
        while (true) {
            /** @var array<int, array<string, mixed>> $page */
            $page = Db::name('user')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
            if ($page === []) {
                break;
            }

            $ids  = array_map(static fn (array $r): int => (int) $r['id'], $page);
            $keys = array_map(static fn (int $id): string => (string) $id, $ids);

            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);
            $sourceExists = $this->sourceExistsForIds($ids);

            // 只拿"迁移持续拥有"的列参与哈希比对——见类文档，应用层写入路径
            // （改密、封禁、改资料、VIP、邀请码……）不应被判定成"站长改过
            // 迁移数据"。
            $targetPage = array_map(static fn (array $r): array => [
                'key'        => (string) $r['id'],
                'id'         => (int) $r['id'],
                'attributes' => array_intersect_key($r, array_flip(self::MIGRATION_OWNED_COLUMNS)),
            ], $page);

            if (!ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $targetPage, $ledgerHashes, $sourceExists)) {
                $ok = false;
            }

            $cursor = $ids[array_key_last($ids)];
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $pageSize);
            if ($page === []) {
                break;
            }

            $keys = array_map(static fn (array $r): string => $r['rkey'], $page);
            $ids  = array_map('intval', $keys);

            $sourceExists = $this->sourceExistsForIds($ids);
            $targetExists = $this->targetExistsForIds($ids);

            $ledgerPage = array_map(static fn (array $r): array => ['key' => $r['rkey'], 'id' => (int) $r['rkey']], $page);

            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists)) {
                $ok = false;
            }

            $afterKey = $keys[array_key_last($keys)];
        }

        return $ok;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, bool>
     */
    private function sourceExistsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, int|string> $existing */
        $existing    = $query->name('user')->whereIn('user_id', $ids)->column('user_id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, bool>
     */
    private function targetExistsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, int|string> $existing */
        $existing    = Db::name('user')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /**
     * 批量读取目标 `user_group_map` 现状（按 `sort` 升序），供 `applyGroupMap()`
     * 判定"目标是否自上次迁移后被站长改过"用。
     *
     * @param array<int, int> $userIds
     *
     * @return array<int, array<int, int>> user_id => 按 sort 排好序的 group_id 列表
     */
    private function loadActualGroupIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var array<int, array{user_id: int|string, group_id: int|string}> $rows */
        $rows = Db::name('user_group_map')
            ->whereIn('user_id', $userIds)
            ->order('user_id', 'asc')
            ->order('sort', 'asc')
            ->field(['user_id', 'group_id'])
            ->select()
            ->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['user_id']][] = (int) $row['group_id'];
        }

        return $result;
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('user')->where('user_id', '>', $afterId)->order('user_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed> $row v10 mac_user 一行
     * @param array{finalNames: array<int, string>, sourceIdSet: array<int, bool>, validGroupIds: array<int, bool>, inviteCodes: array<int, string>} $context
     *
     * @return array{attributes: array<string, mixed>, group_ids: array<int, int>, source_password: string}|null
     */
    public function transformRow(array $row, array $context, Report $report): ?array
    {
        $id = (int) $row['user_id'];

        // 独立审核第二轮 P3-14 同款边界检查（AdminStep/UserGroupStep 一致）：
        // 命中即判 error、不写入。id 是自增主键，实际数据不会出现，仅作
        // 防御性保留。
        if ($id <= 0) {
            $report->error($this->name(), ReportCode::USER_ID_INVALID, 'mac_user', $id, "user_id={$id} 不合法（必须 > 0），已跳过、不写入");

            return null;
        }

        $originalName = (string) $row['user_name'];
        if ($originalName === '') {
            $report->error($this->name(), ReportCode::USER_NAME_EMPTY, 'mac_user', $id, 'user_name 为空，已跳过、不写入');

            return null;
        }

        $finalName = $context['finalNames'][$id] ?? $originalName;
        if ($finalName !== $originalName) {
            $report->warn($this->name(), ReportCode::USER_NAME_DEDUPLICATED, 'mac_user', $id, "user_name '{$originalName}' 与已迁移的其它会员重复（按数据库排序规则比较），已改为 '{$finalName}'");
        }

        if (mb_strlen($finalName) < self::NAME_MIN_LENGTH || preg_match(self::NAME_FORMAT_PATTERN, $finalName) !== 1) {
            $report->warn($this->name(), ReportCode::USER_NAME_FORMAT_INVALID, 'mac_user', $id, "user_name '{$finalName}' 不符合 v11 注册用户名格式（3-30 位字母/数字/下划线/短横线/中文），迁移不因此拒绝，已原样写入");
        }

        // v10 0（禁用/未审核）→ v11 0（待激活）；v10 1（启用）→ v11 1（正常）
        // ——协调者裁定，见类文档"v10 事实"段落。迁移本身不产生真正的
        // "封禁"（2），那只能由 7C 的后台操作在迁移之后产生。
        $status = (int) $row['user_status'] === self::V10_STATUS_ENABLED ? self::V11_STATUS_NORMAL : self::V11_STATUS_PENDING;

        $pid  = (int) $row['user_pid'];
        $pid2 = (int) $row['user_pid_2'];
        $pid3 = (int) $row['user_pid_3'];
        foreach (['user_pid' => $pid, 'user_pid_2' => $pid2, 'user_pid_3' => $pid3] as $field => $value) {
            if ($value !== 0 && !isset($context['sourceIdSet'][$value])) {
                $report->warn($this->name(), ReportCode::USER_PID_ORPHAN, 'mac_user', $id, "{$field}={$value} 在源库 mac_user 中不存在，已照写原值");
            }
        }

        $createdAt = Convert::unixToDatetime((int) $row['user_reg_time']);

        $originalInviteCode = trim((string) ($row['user_invite_code'] ?? ''));
        $resolvedInviteCode = $context['inviteCodes'][$id] ?? '';
        if ($originalInviteCode !== '' && $resolvedInviteCode === '') {
            $report->warn($this->name(), ReportCode::USER_INVITE_CODE_DUPLICATE, 'mac_user', $id, "user_invite_code '{$originalInviteCode}' 与 v11 目标库已有邀请码或本批次内其它行冲突，已清空");
        }

        // ：v10 旧形态（md5 / 明文）加 `v10md5$` 前缀写入，明文先转 md5，不再明文落库；bcrypt 与空串原样。
        $attributes = [
            'id'             => $id,
            'name'           => $finalName,
            'password'       => LegacyPasswordVerifier::tagV10((string) $row['user_pwd']),
            'nick_name'      => (string) $row['user_nick_name'],
            'qq'             => (string) $row['user_qq'],
            'email'          => (string) $row['user_email'],
            'phone'          => (string) $row['user_phone'],
            'status'         => $status,
            'portrait'       => (string) $row['user_portrait'],
            'portrait_thumb' => (string) $row['user_portrait_thumb'],
            'openid_qq'      => (string) $row['user_openid_qq'],
            'openid_weixin'  => (string) $row['user_openid_weixin'],
            'question'       => (string) $row['user_question'],
            'answer'         => (string) $row['user_answer'],
            // v10 无对应字段，留空；仅用于无前缀入口的跳转决策（v11 user 表
            // 列注释），不影响登录/鉴权。
            'lang'         => '',
            'points'       => (int) $row['user_points'],
            'points_froze' => (int) $row['user_points_froze'],
            'down_quota'   => (int) $row['user_down_quota'],
            'extend'       => (int) $row['user_extend'],
            'random'       => (string) $row['user_random'],
            'vip_end_at'   => Convert::unixToDatetime((int) $row['user_end_time']),
            'pid'          => $pid,
            'pid_2'        => $pid2,
            'pid_3'        => $pid3,
            // 若源库（真正的官方旧版本裸装）没有这四列，容错留空/置 0，不报错
            // （类文档：本仓库当前 v10 现行版本确认带有这四列）。
            'invite_code'         => $resolvedInviteCode,
            'invite_count'        => (int) ($row['user_invite_count'] ?? 0),
            'invite_reward_at'    => Convert::unixToDatetime((int) ($row['user_invite_reward_time'] ?? 0)),
            'invite_reward_level' => (int) ($row['user_invite_reward_level'] ?? 0),
            'reg_ip'              => Convert::ipToString((int) $row['user_reg_ip']),
            'login_ip'            => Convert::ipToString((int) $row['user_login_ip']),
            'last_login_ip'       => Convert::ipToString((int) $row['user_last_login_ip']),
            'login_count'         => (int) $row['user_login_num'],
            'login_at'            => Convert::unixToDatetime((int) $row['user_login_time']),
            'last_login_at'       => Convert::unixToDatetime((int) $row['user_last_login_time']),
            'created_at'          => $createdAt,
            // v10 没有"资料最后更新时间"这一来源字段，迁移当次以注册时间
            // 作为初始值（比留 NULL 更有信息量，且是确定性的纯函数）。
            'updated_at' => $createdAt,
        ];

        $groupIds = $this->resolveGroupIds($id, (string) $row['group_id'], $context['validGroupIds'], $report);

        return ['attributes' => $attributes, 'group_ids' => $groupIds, 'source_password' => (string) $row['user_pwd']];
    }

    /**
     * @param array<int, bool> $validGroupIds
     *
     * @return array<int, int>
     */
    private function resolveGroupIds(int $userId, string $raw, array $validGroupIds, Report $report): array
    {
        /** @var array<int, int> $tokens */
        $tokens = Convert::csvToJsonArray($raw, true);

        $kept = [];
        foreach ($tokens as $groupId) {
            if ($groupId <= 0) {
                $report->warn($this->name(), ReportCode::USER_GROUP_MAP_INVALID, 'mac_user', $userId, "group_id 中的 {$groupId} 不合法（必须 > 0），已丢弃");

                continue;
            }

            if ($groupId === self::GUEST_GROUP_ID) {
                $report->warn($this->name(), ReportCode::USER_GROUP_MAP_GUEST_SKIPPED, 'mac_user', $userId, 'group_id 中含游客组（1），会员不应属于游客组，已丢弃该项');

                continue;
            }

            if (!isset($validGroupIds[$groupId])) {
                $report->warn($this->name(), ReportCode::USER_GROUP_MAP_ORPHAN, 'mac_user', $userId, "group_id={$groupId} 在目标 user_group 表不存在，已丢弃该项");

                continue;
            }

            $kept[] = $groupId;
        }

        return array_values(array_unique($kept));
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function ownedAttributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(self::MIGRATION_OWNED_COLUMNS));
    }

    /**
     * `ownedAttributes()` 的补集：应用层拥有的列（`id` 也排除——它是主键，
     * 不参与变化检测）。独立审核 7E-fix P3 的独立账本子命名空间
     * （`APP_OWNED_LEDGER_STEP`）用它来发现"源库这些列后续又变了"，纯统计
     * 用途，不影响任何写入决策。
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function appOwnedAttributes(array $attributes): array
    {
        return array_diff_key($attributes, array_flip(self::MIGRATION_OWNED_COLUMNS), ['id' => true]);
    }

    /**
     * `user_group_map` 独立变更检测与"站长改动不覆盖"（见类文档）。返回值是
     * 这次判定后应该记入账本的哈希——不管是"套用了新值"还是"跳过、维持
     * 站长的改动"，都要更新账本，否则下次还是拿旧基线比较，可能反复报警
     * 或者漏判后续源库变化。
     *
     * @param array<int, int> $desiredGroupIds resolveGroupIds() 算出的、这次源库应该对应的组
     * @param array<int, int> $actualGroupIds  目标 user_group_map 现在实际的内容（按 sort 排好序）
     *
     * @return string 应该记入 GROUP_LEDGER_STEP 账本的新哈希
     */
    private function applyGroupMap(int $userId, array $desiredGroupIds, ?string $appliedHash, array $actualGroupIds, Report $report): string
    {
        $desiredHash = RowHash::compute(['group_ids' => $desiredGroupIds]);
        $actualHash  = RowHash::compute(['group_ids' => $actualGroupIds]);

        // 独立审核 7E-fix P2-1：冲突判定前先看目标现状是否已经和这次源库
        // 期望值一致——不管是迁移写的、还是站长凑巧（或者改了一圈又改回来）
        // 把目标改成了同一个值，都不算冲突。不这样做会漏判"源库变 B→站长
        // 改 C（告警一次，基线记为 B）→站长改回 A→源库变回 A"这种时序：
        // 此时 actual 已经等于新的 desired（A），但基线仍停在上一次记的 B，
        // 走旧的"appliedHash!==actualHash"判定会把这次正常一致误判成新冲突，
        // 重复告警。命中就静默把基线更新为这个一致值，不告警、不写库
        // （已经一致，没有什么需要覆盖的）。
        if ($desiredHash === $actualHash) {
            return $desiredHash;
        }

        if ($appliedHash !== null && $appliedHash === $desiredHash) {
            // 源库这次没有新变化（不管目标现状是迁移写的还是站长后台改过
            // 的——上面已经排除了"现状恰好等于期望值"的情况，这里走到说明
            // 二者确实不同），维持原判定，不写入、不重复报告。
            return $appliedHash;
        }

        if ($appliedHash !== null && $appliedHash !== $actualHash) {
            // 目标当前状态不是我们上次写入/确认过的那份——大概率是 7C 后台
            // 分配组端点改过。源库这次又要求变成新值：按"站长改动不覆盖"，
            // 跳过写入，只 warn；把这次源库期望值记为新基线，避免源库状态
            // 不再变化时同一个冲突反复报警。
            $report->warn(
                $this->name(),
                ReportCode::USER_GROUP_MAP_TARGET_MODIFIED,
                'mac_user',
                $userId,
                'group_id 对应的会员组归属自上次迁移写入后已被站长在 v11 后台修改（如分配组端点），本次源库变化未覆盖，已跳过',
            );

            return $desiredHash;
        }

        // 目标现状与上次写入/确认的一致（或是本步骤第一次处理这个用户），
        // 可以安全套用新值。
        Db::name('user_group_map')->where('user_id', $userId)->delete();
        $sort = 0;
        foreach ($desiredGroupIds as $groupId) {
            Db::name('user_group_map')->insert(['user_id' => $userId, 'group_id' => $groupId, 'sort' => $sort]);
            ++$sort;
        }

        return $desiredHash;
    }

    /**
     * 写入后立刻核对，语义同 `AdminStep::upsertVerified()`：`user.name` 是
     * `uk_name` 唯一约束，`id` 故意不放进 `ON DUPLICATE KEY UPDATE` 列表，
     * 否则唯一键冲突时 MySQL 会把冲突行的主键也顺带改成本次的 id，下面的
     * 核对就会"碰巧"通过。`ON DUPLICATE KEY UPDATE` 只覆盖
     * `MIGRATION_OWNED_COLUMNS`（见类文档）——`INSERT` 的值列表仍然是全部
     * 列，新行第一次写入时完整赋初始值；已存在的行重跑时应用层拥有的列
     * （password/status/vip_end_at/邀请码……）一律不受影响。
     *
     * @param array<string, mixed> $attributes
     */
    private function upsertVerified(array $attributes, Report $report): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('user');
        $query->duplicate(self::MIGRATION_OWNED_COLUMNS)->insert($attributes);

        /** @var \think\db\Query $verify */
        $verify = Db::name('user');
        $actual = $verify->where('id', $attributes['id'])->value('name');

        if ($actual !== $attributes['name']) {
            $report->error(
                $this->name(),
                ReportCode::UNIQUE_KEY_COLLISION,
                'mac_user',
                $attributes['id'],
                "写入 id={$attributes['id']}（name='{$attributes['name']}'）后核对发现该 id 下的 name 不是刚写入的值，"
                . 'ON DUPLICATE KEY UPDATE 疑似顶替了另一行，已整步回滚',
            );

            throw new \RuntimeException('unique key collision on user id=' . $attributes['id']);
        }
    }
}
