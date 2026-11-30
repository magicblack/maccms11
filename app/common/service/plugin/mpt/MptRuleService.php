<?php

declare(strict_types=1);

namespace app\common\service\plugin\mpt;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * `mpt`（会员付费点播）插件（阶段 18「插件体系」计划任务包 18D）的规则维度
 * 解锁——阶段 11C 的 `app\common\service\trade\ContentUnlockService` 已经
 * 完整实现"按单个内容付费解锁"（价格来源是内容表自己的价格列，只能一片
 * 一片定价），本类补的是 11C 覆盖不到的粒度：按分类（`type_id`）或专题
 * （`topic_id`）**批量定价**——解锁一条规则即对该分类/专题下的全部影片
 * 永久生效，不逐片记录、不逐片扣分。
 *
 * 本类是核心 Service（不是插件代码本身），供 `plugin\mpt\MptPlugin`（钩子
 * 处理）与 `app\common\service\VodPublicService::isPlayBlocked()`/
 * `isDownBlocked()`（播放/下载门禁接入点）共同调用——与
 * `ContentUnlockService` 被 `VodPublicService` 直接消费是同一种架构位置，
 * 不是"插件反过来依赖核心"。
 *
 * **规则维度覆盖播放与下载两个维度，不分开定价（独立审核 P0 返工）**：
 * `plugin_mpt_unlock` 的唯一索引锚定在 `(user_id, scope_type, scope_id)`，
 * 表里没有 dimension 列——数据模型本身表达的是"解锁这个分类/专题"，一次
 * 解锁对该范围下全部影片的播放与下载**同时**生效。这与 11C 用
 * `points`/`points_play`/`points_down` 三个独立价格列、因此天然分三个
 * 独立维度不是同一种模型：11C 有三个价格来源就有三次独立购买决策，`mpt`
 * 只有一个 `points`，没有对应的第二个价格供"只买播放不买下载"消费。首个
 * 版本只接入 `isPlayBlocked()`、遗漏 `isDownBlocked()`，导致完全绕开
 * 播放限制、下载维度直接返回明文地址（把整部片源送出去）；现在
 * `isVodUnlocked()` 被两处对称调用，不再区分维度。
 *
 * **规则匹配**：一部影片可能同时命中"所属分类的规则"与"所属专题（可能
 * 不止一个）的规则"，此时取积分**最低**的一条（价格并列时取 `id` 更小的
 * 一条，保证确定性）——用户只需要解锁其中命中的任意一条规则即视为对该
 * 影片放行（`isVodUnlocked()`）。
 *
 * **与插件生命周期联动**：`plugin.status` 不是"已启用"（未安装/已安装
 * 未启用/未注册）时，`findApplicableRule()` 恒返回 null（不产生任何
 * 规则维度的限制），`unlock()` 拒绝并抛 `ErrorCode::PluginNotEnabled`——
 * 与 `HookDispatcher::activeListeners()` 只对已启用插件生效同一口径：
 * 站长禁用插件后，规则维度的定价与解锁购买入口都应该同步失效，不能出现
 * "钩子已经不再标注需付费，但播放仍然被规则拦下"这种不一致。已实测
 * 卸载插件（含 `drop_data=true` 真删表）之后访问详情端点：仍 200、
 * `access_restricted=false`、不再有 `mpt_*` 键——`isEnabled()` 先短路，
 * 永远走不到已删的表。
 *
 * **扣费唯一入口**：`unlock()` 经 `PointsLedgerService::record()`
 * （`PointsBizTypeRegistry::MPT_RULE_UNLOCK`），幂等键
 * `mpt_scope:<scope_type>:<scope_id>`（独立审核 P1-1 返工后改为按范围
 * 而非按规则 ID，见下）；`plugin_mpt_unlock` 的
 * `(user_id, scope_type, scope_id)` 唯一索引是并发下的第二层兜底——两层
 * 防线与 `ContentUnlockService::unlock()` 完全同构，见该类文档。
 *
 * **解锁记录锚定范围而非规则 ID（独立审核 P1-1 返工）**：第一版
 * `plugin_mpt_unlock` 的唯一索引是 `(user_id, rule_id)`，实测坐实一个
 * 真实的重复扣费缺陷——站长删除规则 A（分类 X，50 分）重建同分类规则 B
 * 后，已经付过费的用户被要求对同一个分类再付一次，`(用户, 规则 A)` 那行
 * 记录永久成为查不到任何规则的孤儿。根因是"解锁记录认规则 ID、规则认
 * scope"两者语义不一致：规则本身没有稳定 ID 语义（改范围要新建，本类
 * `updateRule()` 文档已经这样约定），真正稳定不变的是
 * `(scope_type, scope_id)` 这个业务身份。改为解锁记录直接锚定
 * `(scope_type, scope_id)` 后，删除规则再在同一范围内建新规则，
 * `findApplicableRule()` 找到的是新规则，但 `isUnlockedByScope()` 查的
 * 是范围而不是规则 ID，老用户的解锁记录天然继续命中，不会被要求二次
 * 付费。`rule_id` 列仍然保留在表里，但只是"当次解锁时命中的是哪条规则"
 * 的审计快照，不参与唯一性判定，规则被删除/替换后也不回填更新。
 *
 * **请求内缓存，避免同一请求内重复查询（独立审核 P1-2 返工）**：
 * `present()` 在同一次请求里先后调用 `isPlayBlocked()`、
 * `isDownBlocked()`，随后又通过 `vod.detail_output` 钩子调用
 * `findApplicableRuleForVod()`——三个入口在第一版里各自独立查询
 * `isEnabled()`/规则匹配/解锁状态，同一部命中规则的影片一次详情请求
 * 实测触发 13 条 SQL（对照未安装插件时的 3 条，其中 2 条与 mpt 无关）。
 * 本类现在持有三个**仅生命周期等于一次请求**的实例属性缓存
 * （`$enabledCache`/`$ruleCache`/`$unlockedCache`）——`MptRuleService`
 * 经容器 `make()` 解析，同一次请求内的构造函数自动注入
 * （`VodPublicService`）与 `app(MptRuleService::class)`（`MptPlugin`
 * 钩子处理里现取）解析到的是同一个实例，缓存能够跨这三个调用入口共享；
 * 不同请求之间因为 `dispatchRequest()`/生产环境每请求都是全新的
 * `App`/容器实例，缓存不会跨请求泄漏，classic 模式（本仓库唯一部署
 * 形态，不用 worker）下也不存在同一进程处理多个请求、缓存跨请求脏读的
 * 风险。
 *
 * **已知限制——这不是持久化缓存，命中规则的详情请求仍然强依赖 MySQL**：
 * 上面这层缓存只消除"同一请求内的重复查询"，不消除"该请求要不要查
 * MySQL"——`isEnabled()`/`findApplicableRule()` 每个新请求仍然各查一次
 * 库，且没有接 Valkey。这意味着：一个 Valkey 缓存已经命中、在 18D 之前
 * 完全不需要碰 MySQL 的公开影片详情页，只要该影片所属分类/专题挂了
 * `mpt` 规则，现在就会因为这几条查询而**新增**对 MySQL 的依赖——
 * `docker pause mysql` 下该请求会挂起（`config/database.php` 全仓没有
 * 配置任何读超时，这是仓库级的系统性缺口，不在本包修，已知悉并计入
 * 阶段收口清单）。是否要为 `isEnabled()`/规则匹配结果加 Valkey 级缓存，
 * 留给后续任务包按实际访问量决定；本包只保证同一请求内不重复查询，不
 * 声称消除了对 MySQL 的依赖。
 *
 * **取舍 6（不得直接写内容表）**：本类对 `vod`/`type`/`content_relation`
 * 的全部访问都是只读（`value()`/`column()`/`find()`/`select()`），唯一的
 * 写操作分别落在 `plugin_mpt_rule`/`plugin_mpt_unlock`/`user`（经
 * `PointsLedgerService::record()`）三张表，不直接写 `vod`/`type`/`topic`
 * 等内容表——与 `ContentUnlockService` 读 `vod`/`art`/`manga` 价格列但
 * 不写它们是同一先例。
 */
final class MptRuleService
{
    public const SCOPE_TYPE  = 'type';
    public const SCOPE_TOPIC = 'topic';

    /** @var array<int, string> */
    private const SCOPE_TYPES = [self::SCOPE_TYPE, self::SCOPE_TOPIC];

    /** `content_relation` 专题关联的 `mid` 常量，同 `TopicService::MID`/`TopicPublicService::MID`。 */
    private const RELATION_MID_TOPIC = 3;

    /** `content_relation.dst_mid`：1=影片，同 `TopicPublicService::MID_VOD`。 */
    private const RELATION_MID_VOD = 1;

    /** 请求级缓存：`plugin.status` 是否已启用，`null` 表示尚未查询过。 */
    private ?bool $enabledCache = null;

    /**
     * 请求级缓存：`vodId` => 命中的规则（或 `null` 表示确认没有命中）。
     *
     * @var array<int, array{id: int, scope_type: string, scope_id: int, points: int}|null>
     */
    private array $ruleCache = [];

    /**
     * 请求级缓存："{scope_type}:{scope_id}" => 当前用户是否已解锁该范围。
     * 同一个 Service 实例在同一次请求内只服务同一个用户身份，不需要把
     * `user_id` 也编进缓存键。
     *
     * @var array<string, bool>
     */
    private array $unlockedCache = [];

    public function __construct(private readonly PointsLedgerService $pointsLedgerService)
    {
    }

    /**
     * @return array<int, string>
     */
    public static function scopeTypes(): array
    {
        return self::SCOPE_TYPES;
    }

    /** 请求级缓存，见类文档"请求内缓存"一节。 */
    private function isEnabled(): bool
    {
        if ($this->enabledCache === null) {
            $this->enabledCache = (int) Db::name('plugin')->where('slug', 'mpt')->where('status', 2)->count() > 0;
        }

        return $this->enabledCache;
    }

    /**
     * 播放/下载门禁共用的入口（`VodPublicService::isPlayBlocked()`/
     * `isDownBlocked()` 对称调用，独立审核 P0 返工前只有前者调用）：给定
     * 一部影片的 `type_id`/`id`，是否命中规则维度限制、当前身份是否已经
     * 解锁。插件未启用或没有任何命中的规则时恒放行（不拦）。
     */
    public function isVodUnlocked(int $userId, int $vodTypeId, int $vodId): bool
    {
        $rule = $this->findApplicableRule($vodTypeId, $vodId);
        if ($rule === null) {
            return true;
        }

        return $this->isUnlockedByScope($userId, $rule['scope_type'], $rule['scope_id']);
    }

    /**
     * `plugin\mpt\MptPlugin::handle()`（`vod.detail_output` 钩子）专用：
     * 钩子入参只有 `id`（`docs/contracts/plugin.md` §4 锁定的契约形状
     * `{id, identity, ext}`，不含 `type_id`），本方法多读一次 `vod.type_id`
     * 再委托 `findApplicableRule()`——是本类唯一直接触碰 `vod` 表的地方
     * （只读，同 `ContentUnlockService` 读价格列的既有先例，见类文档
     * "取舍 6"）。命中结果按 `vodId` 缓存（见类文档"请求内缓存"一节），
     * `VodPublicService::isPlayBlocked()`/`isDownBlocked()` 若已经在本次
     * 请求内先调用过 `findApplicableRule()`，本方法直接复用缓存、不再
     * 重新查一次 `type_id` 与规则表。
     *
     * @return array{id: int, scope_type: string, scope_id: int, points: int}|null
     */
    public function findApplicableRuleForVod(int $vodId): ?array
    {
        if (array_key_exists($vodId, $this->ruleCache)) {
            return $this->ruleCache[$vodId];
        }

        if (!$this->isEnabled()) {
            return $this->ruleCache[$vodId] = null;
        }

        /** @var int|string|null $typeId */
        $typeId = Db::name('vod')->where('id', $vodId)->value('type_id');
        if ($typeId === null) {
            return $this->ruleCache[$vodId] = null;
        }

        return $this->findApplicableRule((int) $typeId, $vodId);
    }

    /**
     * 给定影片的分类/专题归属，找出命中它的、积分最低的一条启用规则；
     * 插件未启用或没有任何命中时返回 null。结果按 `vodId` 缓存（见类
     * 文档"请求内缓存"一节）。
     *
     * @return array{id: int, scope_type: string, scope_id: int, points: int}|null
     */
    public function findApplicableRule(int $vodTypeId, int $vodId): ?array
    {
        if (array_key_exists($vodId, $this->ruleCache)) {
            return $this->ruleCache[$vodId];
        }

        if (!$this->isEnabled()) {
            return $this->ruleCache[$vodId] = null;
        }

        /** @var array<int, array{id: int|string, scope_type: string, scope_id: int|string, points: int|string}> $candidates */
        $candidates = [];

        /** @var array<string, mixed>|null $typeRule */
        $typeRule = Db::name('plugin_mpt_rule')
            ->where('scope_type', self::SCOPE_TYPE)
            ->where('scope_id', $vodTypeId)
            ->where('status', 1)
            ->field(['id', 'scope_type', 'scope_id', 'points'])
            ->find();
        if ($typeRule !== null) {
            $candidates[] = $typeRule;
        }

        /** @var array<int, int|string> $topicIds */
        $topicIds = Db::name('content_relation')
            ->where('src_mid', self::RELATION_MID_TOPIC)
            ->where('dst_mid', self::RELATION_MID_VOD)
            ->where('dst_id', $vodId)
            ->column('src_id');

        if ($topicIds !== []) {
            /** @var array<int, array{id: int|string, scope_type: string, scope_id: int|string, points: int|string}> $topicRules */
            $topicRules = Db::name('plugin_mpt_rule')
                ->where('scope_type', self::SCOPE_TOPIC)
                ->whereIn('scope_id', $topicIds)
                ->where('status', 1)
                ->field(['id', 'scope_type', 'scope_id', 'points'])
                ->select()->toArray();
            array_push($candidates, ...$topicRules);
        }

        if ($candidates === []) {
            return $this->ruleCache[$vodId] = null;
        }

        usort($candidates, static function (array $a, array $b): int {
            return ((int) $a['points'] <=> (int) $b['points']) ?: ((int) $a['id'] <=> (int) $b['id']);
        });

        return $this->ruleCache[$vodId] = [
            'id'         => (int) $candidates[0]['id'],
            'scope_type' => (string) $candidates[0]['scope_type'],
            'scope_id'   => (int) $candidates[0]['scope_id'],
            'points'     => (int) $candidates[0]['points'],
        ];
    }

    /**
     * 当前身份是否已经解锁过 `(scope_type, scope_id)` 这个范围——独立
     * 审核 P1-1 返工后，解锁记录锚定范围而不是规则 ID（见类文档），规则
     * 删除重建不影响已付费用户的判定结果。请求级缓存见类文档。
     */
    public function isUnlockedByScope(int $userId, string $scopeType, int $scopeId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $cacheKey = $scopeType . ':' . $scopeId;
        if (array_key_exists($cacheKey, $this->unlockedCache)) {
            return $this->unlockedCache[$cacheKey];
        }

        return $this->unlockedCache[$cacheKey] = Db::name('plugin_mpt_unlock')
            ->where('user_id', $userId)
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->count() > 0;
    }

    /**
     * `POST /api/mpt/rules/unlock`：花积分解锁一条规则命中的整个
     * 分类/专题（对该范围下全部影片的播放与下载两个维度永久生效，见类
     * 文档"规则维度覆盖播放与下载两个维度"）。已解锁过时幂等返回既有
     * 状态，不重复扣分（验收标准 10）；同一范围换了另一条规则（原规则
     * 被删除重建）也不会被要求二次付费（独立审核 P1-1 返工）。
     *
     * @return array{unlocked: bool, points: int, already: bool}
     *
     * @throws ApiException not_found / plugin_not_enabled / mpt_rule_disabled / points_insufficient_balance
     */
    public function unlock(int $userId, int $ruleId): array
    {
        if (!$this->isEnabled()) {
            throw new ApiException(ErrorCode::PluginNotEnabled);
        }

        $rule = Db::name('plugin_mpt_rule')->where('id', $ruleId)->find();
        if ($rule === null) {
            throw new ApiException(ErrorCode::MptRuleNotFound);
        }

        if ((int) $rule['status'] !== 1) {
            throw new ApiException(ErrorCode::MptRuleDisabled);
        }

        $scopeType = (string) $rule['scope_type'];
        $scopeId   = (int) $rule['scope_id'];

        if ($this->isUnlockedByScope($userId, $scopeType, $scopeId)) {
            return ['unlocked' => true, 'points' => 0, 'already' => true];
        }

        $price          = (int) $rule['points'];
        $idempotencyKey = 'mpt_scope:' . $scopeType . ':' . $scopeId;

        Db::transaction(function () use ($userId, $ruleId, $scopeType, $scopeId, $price, $idempotencyKey): void {
            $this->pointsLedgerService->record(
                $userId,
                PointsBizTypeRegistry::MPT_RULE_UNLOCK,
                $idempotencyKey,
                -$price,
                $scopeType . ':' . $scopeId,
                '分类/专题批量解锁',
            );

            try {
                Db::name('plugin_mpt_unlock')->insert([
                    'user_id'    => $userId,
                    'scope_type' => $scopeType,
                    'scope_id'   => $scopeId,
                    'rule_id'    => $ruleId,
                    'points'     => $price,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (DuplicateException) {
                // 并发下另一个请求已经先行插入并完成扣分（`record()` 用同
                // 一个幂等键，本次调用不会重复扣分，见类文档幂等设计）。
            }
        });

        // 把本次解锁的结果直接写回缓存——万一同一请求内后续还会再判定
        // 一次这个范围（目前的调用路径不会，但写上更稳妥），不会因为
        // 缓存里还留着"解锁前"的 false 而判断错误。
        $this->unlockedCache[$scopeType . ':' . $scopeId] = true;

        return ['unlocked' => true, 'points' => $price, 'already' => false];
    }

    /**
     * 后台规则列表（`GET /admin/plugins/mpt/rules`）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listRules(int $page, int $perPage, ?string $scopeType = null, ?int $status = null): array
    {
        $builder = Db::name('plugin_mpt_rule');

        if ($scopeType !== null) {
            $builder->where('scope_type', $scopeType);
        }
        if ($status !== null) {
            $builder->where('status', $status);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::formatRule(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function showRule(int $id): array
    {
        $row = Db::name('plugin_mpt_rule')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::MptRuleNotFound);
        }

        return self::formatRule($row);
    }

    /**
     * `POST /admin/plugins/mpt/rules`。`scope_id` 必须命中对应表
     * （`type`/`topic`）的真实行，同一个 `(scope_type, scope_id)` 只允许
     * 存在一条规则（`uk_scope` 唯一索引兜底，此处先查后插只是给出更清晰
     * 的错误码，不是唯一的防线）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found / mpt_rule_scope_duplicate
     */
    public function createRule(string $scopeType, int $scopeId, int $points): array
    {
        $this->assertScopeTarget($scopeType, $scopeId);

        if ($points <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $exists = Db::name('plugin_mpt_rule')->where('scope_type', $scopeType)->where('scope_id', $scopeId)->count() > 0;
        if ($exists) {
            throw new ApiException(ErrorCode::MptRuleScopeDuplicate);
        }

        $now = date('Y-m-d H:i:s');

        try {
            $id = Db::name('plugin_mpt_rule')->insertGetId([
                'scope_type' => $scopeType,
                'scope_id'   => $scopeId,
                'points'     => $points,
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::MptRuleScopeDuplicate);
        }

        return $this->showRule((int) $id);
    }

    /**
     * `PUT /admin/plugins/mpt/rules/{id}`：只允许改 `points`/`status`，
     * `scope_type`/`scope_id` 一经创建不可变（改范围等于变成另一条规则，
     * 应该新建而不是原地改）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found
     */
    public function updateRule(int $id, ?int $points, ?int $status): array
    {
        $row = Db::name('plugin_mpt_rule')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::MptRuleNotFound);
        }

        $attributes = ['updated_at' => date('Y-m-d H:i:s')];

        if ($points !== null) {
            if ($points <= 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['points'] = $points;
        }

        if ($status !== null) {
            if (!in_array($status, [0, 1], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = $status;
        }

        Db::name('plugin_mpt_rule')->where('id', $id)->update($attributes);

        return $this->showRule($id);
    }

    /**
     * `DELETE /admin/plugins/mpt/rules/{id}`。已存在的解锁记录
     * （`plugin_mpt_unlock`）不级联删除，也不需要级联——独立审核 P1-1
     * 返工后解锁记录锚定 `(scope_type, scope_id)` 而不是 `rule_id`（见
     * 类文档），删除规则后若站长在同一范围重建新规则，已经真实付费的
     * 用户的解锁记录会自动继续对新规则生效，不会被要求二次付费；如果
     * 站长不重建，`findApplicableRule()` 从此再也查不到这个范围，新用户
     * 也不再需要付费（等同于该范围恢复"未定价"状态）。
     *
     * @throws ApiException not_found
     */
    public function deleteRule(int $id): void
    {
        $row = Db::name('plugin_mpt_rule')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::MptRuleNotFound);
        }

        Db::name('plugin_mpt_rule')->where('id', $id)->delete();
    }

    /**
     * 后台解锁记录查询（`GET /admin/plugins/mpt/unlocks`）。`rule_id` 是
     * 当次解锁时命中的规则快照，规则被删除/替换后不会回填更新（独立
     * 审核 P1-1 返工后真正的身份是 `scope_type`+`scope_id`，见类文档），
     * 因此额外支持按 `scope_type`/`scope_id` 过滤，比按可能已经失效的
     * `rule_id` 过滤更可靠。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listUnlocks(
        int $page,
        int $perPage,
        ?int $userId = null,
        ?int $ruleId = null,
        ?string $scopeType = null,
        ?int $scopeId = null,
    ): array {
        $builder = Db::name('plugin_mpt_unlock');

        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        if ($ruleId !== null) {
            $builder->where('rule_id', $ruleId);
        }
        if ($scopeType !== null) {
            $builder->where('scope_type', $scopeType);
        }
        if ($scopeId !== null) {
            $builder->where('scope_id', $scopeId);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'scope_type' => (string) $row['scope_type'],
            'scope_id'   => (int) $row['scope_id'],
            'rule_id'    => (int) $row['rule_id'],
            'points'     => (int) $row['points'],
            'created_at' => (string) $row['created_at'],
        ], $rows), 'total' => $total];
    }

    /**
     * @throws ApiException validation_failed / not_found
     */
    private function assertScopeTarget(string $scopeType, int $scopeId): void
    {
        if (!in_array($scopeType, self::SCOPE_TYPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $table  = $scopeType === self::SCOPE_TYPE ? 'type' : 'topic';
        $exists = Db::name($table)->where('id', $scopeId)->count() > 0;
        if (!$exists) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRule(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'scope_type' => (string) $row['scope_type'],
            'scope_id'   => (int) $row['scope_id'],
            'points'     => (int) $row['points'],
            'status'     => (int) $row['status'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
