<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\search\MeiliMid;
use app\common\service\UserAccessLogWriter;
use InvalidArgumentException;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 内容权限购买（阶段 11「会员变现」计划任务包 11C）。落地
 * `app\common\service\VodPublicService`/`ArtPublicService`/`MangaPublicService`
 * 此前"`points`/`points_play`/`points_down`/`points_detail` 命中恒不解锁"
 * 的占位实现（各自类文档标注"阶段 11，本阶段不解锁"）——本类是那句注释
 * 里承诺的解锁路径，三个 PublicService 改为调用 `isUnlocked()` 判断。
 *
 * 解锁记录持久化在 `content_unlock`（而不是 `PasswordUnlockService` 那种
 * 带 TTL 的 Valkey 会话证据）：购买是一次性付费获得永久权限，不应该随
 * 会话/缓存过期而失效。
 *
 * **维度粒度**：Vod 三个价格列（`points`/`points_play`/`points_down`）
 * 天然对应三个独立可购买的维度 `view`/`play`/`down`，各自单独解锁。
 * Art/Manga 只有两个价格列（`points`/`points_detail`），但两个
 * PublicService 现有的 `_points_locked` 缓存标记本就是两列合并成的
 * **单一**布尔值（`points>0 || points_detail>0` 命中即整体拦截，没有
 * 区分"查看详情"与"翻页/看章节"两级），因此本类对 art/manga 同样只开放
 * 单一维度 `view`，购买价格取哪一列见 {@see resolvePrice()}——
 * 与现状的"合并判定"口径一致，不在本任务包内额外发明两个 PublicService
 * 都不存在的更细粒度判定（真正拆分成两级需要改动两个 PublicService 的
 * 缓存结构，超出本任务包"落地已声明的解锁路径"范围）。
 *
 * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2：unlock() 扣分成功
 * （非幂等重放）后追加三级消费分佣
 * （InviteCommissionService::distributeIfEnabled()），对应 v10
 * index/controller/User.php::ajax_buy_popedom()（User.php:289）/
 * api/controller/Payment.php（:492）调用 reward($fee, true)
 * （$strict=true）——分佣的记账写入失败会导致整单回滚，异常原样向上
 * 抛出，由本方法既有的 Db::transaction() 闭包统一回滚。与
 * GroupUpgradeService::upgrade()（$strict=false，失败只记日志不回滚）
 * 是两种不同的容错级别，照抄 v10 两条链路本就不一致的行为，不做统一
 * （详见 InviteCommissionService 类文档）。
 *
 * 阶段 19「运维支撑与合规收尾」计划任务包 19N「积分购买单条内容」：接入
 * v10 `vod_points_type`/`art_points_type`/`manga_points_type` 三键
 * （`ConfigService` `user` scope，该字段注释有完整语义说明）——三键只
 * 改变 {@see resolvePrice()} 用哪一列供价，不改变本类既有的维度粒度。
 *
 * `resolvePrice()` 取代了原先按 `mid:dimension` 查表拿"表名+列名"的
 * `PRICE_COLUMNS`/`FALLBACK_PRICE_COLUMNS` 常量表——列名不再是静态的，
 * 需要按配置动态选择，因此改为接收一整行已查出的价格列，`unlock()`/
 * 三个 PublicService 的 `buildDetail()` 共用同一份口径，不允许出现
 * "购买时按 A 列定价，锁判定按 B 列判断"这种价格与锁不一致的分裂。
 *
 * **集/页/话坐标**：`*_points_type` 为 `false`
 * （按集/页/话计价）时，购买记录的粒度从「内容+维度」细到「内容+维度+坐标」，每买一集/页/话扣一次分；
 * 为 `true`（整片/整篇/整部）时坐标恒 `(0,0)`。归一化只在 {@see coordinates()} 一处做，
 * `isUnlocked()`/`unlock()`/`unlockRecordId()` 都先归一化再读写——判定与写入都在**当前配置**下
 * 归一化（与 v10 一致：站长把计价方式改了，旧记录按新坐标匹配不上）。坐标含义：
 * vod play/down 为 `(线路 sid, 集 nid)`、vod view 恒 `(0,0)`；art view 为 `(页码, 0)`；
 * manga view 为 `(来源 sid, 章节 nid)`；序号都从 1 起。已购判定**不比价**（v10 `Ulog::infoData`
 * 把当前价也作为匹配条件，事后改价会让已购失配；本类沿用 `content_unlock.points` 只做快照）。
 */
final class ContentUnlockService
{
    public const DIMENSION_VIEW = 'view';
    public const DIMENSION_PLAY = 'play';
    public const DIMENSION_DOWN = 'down';

    /** @var array<string, array<int, string>> 每个 mid 合法的维度集合（校验用）。 */
    private const VALID_DIMENSIONS = [
        'vod'   => [self::DIMENSION_VIEW, self::DIMENSION_PLAY, self::DIMENSION_DOWN],
        'art'   => [self::DIMENSION_VIEW],
        'manga' => [self::DIMENSION_VIEW],
    ];

    /** `unlock()` 需要从内容表查出的价格列集合，按 mid 区分（vod 三列独立，art/manga 两列合并判定）。 */
    private const PRICE_ROW_COLUMNS = [
        'vod'   => ['points', 'points_play', 'points_down'],
        'art'   => ['points', 'points_detail'],
        'manga' => ['points', 'points_detail'],
    ];

    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly InviteCommissionService $inviteCommissionService,
        private readonly ConfigService $configService,
        private readonly UserAccessLogWriter $accessLogWriter,
    ) {
    }

    /**
     * 单一定价口径（v10 `check_user_popedom()`/`mac_content_read_points_
     * amount()` 的 v11 落点，见类文档「阶段 19N」一节）：给一行已经查出的
     * 内容记录（至少含 `points`，vod 还需 `points_play`/`points_down`，
     * art/manga 还需 `points_detail`），按 `$mid.'_points_type'` 配置算出
     * `$dimension` 该收多少积分。三个 PublicService 的 `buildDetail()`
     * （算 `_points*_locked` 布尔与展示用的价格数字）与本类 `unlock()`
     * （实际扣分）**必须**调用同一份实现，否则会出现"锁判定用了这一列，
     * 扣分却扣了另一列"的价格分裂——本方法就是那唯一实现。
     *
     * v10 语义（`vod_points_type`/`art_points_type` 出厂 `'1'`，即整篇；
     * `manga_points_type` v10 无出厂项，按非 `'1'` 处理；P4 起 v11 默认同
     * v10，详见 `ConfigService` `user` scope 该字段注释）：
     * - vod：`points_type=0` 时 play/down 各自独立按
     *   `points_play`/`points_down` 定价；`=1`（整片）时 play/down 改用
     *   与详情页相同的 `points` 列，`points_play`/`points_down` 原样忽略
     *   （即便历史遗留非零值）。`view` 维度恒用 `points` 列，不受此键
     *   影响——v10 本没有这个维度，`view` 是 v11 阶段 11C 在 vod 详情页
     *   新增的独立付费墙（见类文档「维度粒度」），不属于本键要还原的
     *   v10 行为，故不受它调节。
     * - art/manga：`points_type=0` 时优先取 `points_detail`
     *   （非 0 生效，`points` 被忽略），`points_detail<=0` 才回退
     *   `points`——`mac_content_read_points_amount()` 原样口径。`=1`
     *   （整资源）时只认 `points`，`points_detail` 恒被忽略。
     *
     * @param array<string, mixed> $row 内容记录（DB 行或等价数组），列名见 {@see PRICE_ROW_COLUMNS}
     */
    public function resolvePrice(string $mid, string $dimension, array $row): int
    {
        $pointsType = (bool) $this->configService->get('user')[$mid . '_points_type'];
        $points     = (int) ($row['points'] ?? 0);

        if ($mid === 'vod') {
            return match ($dimension) {
                self::DIMENSION_VIEW => $points,
                self::DIMENSION_PLAY => $pointsType ? $points : (int) ($row['points_play'] ?? 0),
                self::DIMENSION_DOWN => $pointsType ? $points : (int) ($row['points_down'] ?? 0),
                default              => 0,
            };
        }

        // art/manga：合并单一维度 view。
        if ($pointsType) {
            return $points;
        }

        $detail = (int) ($row['points_detail'] ?? 0);

        return $detail > 0 ? $detail : $points;
    }

    /**
     * 该内容类型当前是否按集/页/话计价（`user.<mid>_points_type` 为 `false`）。
     */
    public function isPerEpisode(string $mid): bool
    {
        return !(bool) $this->configService->get('user')[$mid . '_points_type'];
    }

    /**
     * 该维度是否需要集/页/话坐标：按集/页/话计价，且不是 vod 的 `view`（v10 没有这个维度，恒整片）。
     */
    public function requiresCoordinates(string $mid, string $dimension): bool
    {
        if ($mid === 'vod' && $dimension === self::DIMENSION_VIEW) {
            return false;
        }

        return $this->isPerEpisode($mid);
    }

    /**
     * 坐标归一化（唯一实现，见类文档「集/页/话坐标」）：整片/整篇/整部计价、或 vod `view` 恒 `(0,0)`；
     * 否则 art 取 `(页码, 0)`（忽略 `$nid`），vod/manga 取 `(sid, nid)`。负数按 0 处理。
     *
     * @return array{0: int, 1: int}
     */
    public function coordinates(string $mid, string $dimension, int $sid, int $nid): array
    {
        if (!$this->requiresCoordinates($mid, $dimension)) {
            return [0, 0];
        }

        return $mid === 'art' ? [max(0, $sid), 0] : [max(0, $sid), max(0, $nid)];
    }

    /**
     * 按集/页/话计价时，`(sid, nid)` 是否指向真实存在的集/页/话（v10 不校验，会写一条无效坐标记录并扣分，
     * 本类对非法输入收紧）。不需要坐标的维度恒返回 `true`（坐标被忽略）。
     *
     * 存在性来源：vod 查 `vod_play_url`/`vod_down_url`（`(vod_id,sid,nid)` 唯一键），art 按
     * `title`/`note`/`content` 的 `$$$` 分页数（与 `ArtPublicService` 同一口径），manga 查 `manga_chapter`。
     */
    public function coordinatesExist(string $mid, string $dimension, int $targetId, int $sid, int $nid): bool
    {
        if (!$this->requiresCoordinates($mid, $dimension)) {
            return true;
        }

        if ($sid < 1) {
            return false;
        }

        if ($mid === 'art') {
            /** @var array<string, mixed>|null $row */
            $row = Db::name('art')->where('id', $targetId)->field(['title', 'note', 'content'])->find();
            if ($row === null) {
                return false;
            }

            $count = max(...array_map(
                static fn (string $value): int => $value === '' ? 0 : count(explode('$$$', $value)),
                [(string) $row['title'], (string) $row['note'], (string) $row['content']],
            ));

            return $sid <= $count;
        }

        if ($nid < 1) {
            return false;
        }

        $table = match (true) {
            $mid       === 'manga'              => 'manga_chapter',
            $dimension === self::DIMENSION_DOWN => 'vod_down_url',
            default                             => 'vod_play_url',
        };
        $ownerColumn = $mid === 'manga' ? 'manga_id' : 'vod_id';

        return Db::name($table)->where($ownerColumn, $targetId)->where('sid', $sid)->where('nid', $nid)->count() > 0;
    }

    /**
     * 当前会员在某内容某维度已购买的坐标清单（按集/页/话计价的展示用，一次查询）。只返回真实坐标
     * （`(0,0)` 是整部粒度的旧记录，在按集/页/话计价下不解锁任何一集）。
     *
     * @return array<int, array{sid: int, nid: int}>
     */
    public function unlockedCoordinates(int $userId, string $mid, string $dimension, int $targetId): array
    {
        if ($userId <= 0) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('content_unlock')
            ->where('user_id', $userId)->where('mid', $mid)->where('dimension', $dimension)->where('target_id', $targetId)
            ->where(function ($query): void {
                $query->where('sid', '>', 0)->whereOr('nid', '>', 0);
            })
            ->order('sid')->order('nid')
            ->field(['sid', 'nid'])
            ->select()->toArray();

        return array_map(static fn (array $row): array => ['sid' => (int) $row['sid'], 'nid' => (int) $row['nid']], $rows);
    }

    /**
     * 详情/播放/下载响应里"是否需要购买/价格/是否已解锁"三件套（阶段
     * 19N 要求 4：照 v10 `popedom.points`/`popedom.confirm` 的字段语义
     * 给前端可用的结构化数据，而不是只有一个笼统的 `access_restricted`
     * 布尔）。`$required`/`$price` 由调用方传入（PublicService 缓存里已有
     * 的 `_points*_locked`/`_points*_price`，与购买时 {@see resolvePrice()}
     * 同源，不在这里重新查库），本方法只负责拼装 + 查一次是否已解锁。
     *
     * `$exempt`（阶段 19N 返工新增，`UserAccessService::isPointsExempt()`
     * 结果，由调用方传入避免重复查会员组缓存）：`required` 仍如实反映
     * "该内容是否设了价"（内容自身的事实，不因人而异），但豁免会员的
     * `unlocked` 恒为 `true`——判定顺序照 v10：先查会员组豁免，豁免时不
     * 再看是否已购买。
     *
     * 按集/页/话计价且该维度收费时不存在「整体已解锁」：`unlocked` 只在不需要购买或豁免时为
     * `true`，另带 `per_episode: true` 与 `unlocked_episodes`（已购坐标清单，art 的坐标是 `{sid: 页码, nid: 0}`），
     * 由调用方逐集/页/话判定。整片/整篇/整部计价时输出形状不变（没有这两个键）。
     *
     * @return array{required: bool, points: int, unlocked: bool, per_episode?: bool, unlocked_episodes?: array<int, array{sid: int, nid: int}>}
     */
    public function purchaseState(int $userId, string $mid, string $dimension, int $targetId, bool $required, int $price, bool $exempt = false): array
    {
        if ($required && $this->requiresCoordinates($mid, $dimension)) {
            return [
                'required'          => true,
                'points'            => $price,
                'unlocked'          => $exempt,
                'per_episode'       => true,
                'unlocked_episodes' => $this->unlockedCoordinates($userId, $mid, $dimension, $targetId),
            ];
        }

        return [
            'required' => $required,
            'points'   => $required ? $price : 0,
            'unlocked' => !$required || $exempt || $this->isUnlocked($userId, $mid, $dimension, $targetId),
        ];
    }

    /**
     * v10 `ajax_ulog`/`add_ulog` 写播放（4）/下载（5）记录前的收费判断（`mid==1 && ulog_type>3`，`index/controller/User.php:76-85`）：
     * 影片不存在（含回收站）返回 `null`；该维度要价大于 0 且本人未解锁（按集计价时看这一集）返回 `true`；否则 `false`。
     * `api.php/user/add_ulog` 与原生 `POST /api/user/records`（`type=5`，）共用。
     */
    public function vodRecordPaywalled(int $userId, string $dimension, int $vodId, int $sid, int $nid): ?bool
    {
        /** @var array<string, mixed>|null $vod */
        $vod = Db::name('vod')->where('id', $vodId)->whereNull('recycled_at')
            ->field(self::PRICE_ROW_COLUMNS['vod'])->find();
        if ($vod === null) {
            return null;
        }

        return $this->resolvePrice('vod', $dimension, $vod) > 0
            && !$this->isUnlocked($userId, 'vod', $dimension, $vodId, $sid, $nid);
    }

    /**
     * v10 兼容入口（`api.php/payment/buy_popedom`）专用：内容当前要价（积分），与 {@see self::unlock()}
     * 扣费用的是同一个 {@see self::resolvePrice()}；内容不存在返回 `null`。
     */
    public function quotePrice(string $mid, string $dimension, int $targetId): ?int
    {
        $columns = self::PRICE_ROW_COLUMNS[$mid] ?? null;
        if ($columns === null || !in_array($dimension, self::VALID_DIMENSIONS[$mid], true)) {
            throw new InvalidArgumentException('unknown content unlock target: ' . $mid . ':' . $dimension);
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name($mid)->where('id', $targetId)->field($columns)->find();

        return $row === null ? null : $this->resolvePrice($mid, $dimension, $row);
    }

    /**
     * 会员是否还有下载额度（`user.down_quota`）。{@see self::unlock()} 的额度兑换分支与 v10 兼容入口
     * 判断「本次购买会不会走额度」共用这一处。
     */
    public function hasDownQuota(int $userId): bool
    {
        return (int) Db::name('user')->where('id', $userId)->value('down_quota') > 0;
    }

    /**
     * v10 兼容入口专用：某会员某内容维度的解锁记录 id（没有返回 0），对应 v10 购买成功回显的 `ulog_id`。
     */
    public function unlockRecordId(int $userId, string $mid, string $dimension, int $targetId, int $sid = 0, int $nid = 0): int
    {
        [$sid, $nid] = $this->coordinates($mid, $dimension, $sid, $nid);

        return (int) Db::name('content_unlock')
            ->where('user_id', $userId)->where('mid', $mid)->where('dimension', $dimension)->where('target_id', $targetId)
            ->where('sid', $sid)->where('nid', $nid)
            ->value('id');
    }

    /**
     * 是否已购买。`$sid`/`$nid` 是集/页/话坐标（art 的 `$sid` 是页码），按当前配置归一化后再匹配
     * （整片/整篇/整部计价时被忽略，见类文档「集/页/话坐标」）；按集/页/话计价且该维度需要坐标时，
     * 不传坐标（`(0,0)`）永远是「未购买」。
     */
    public function isUnlocked(int $userId, string $mid, string $dimension, int $targetId, int $sid = 0, int $nid = 0): bool
    {
        if ($userId <= 0) {
            return false;
        }

        [$sid, $nid] = $this->coordinates($mid, $dimension, $sid, $nid);

        return Db::name('content_unlock')
            ->where('user_id', $userId)
            ->where('mid', $mid)
            ->where('dimension', $dimension)
            ->where('target_id', $targetId)
            ->where('sid', $sid)
            ->where('nid', $nid)
            ->count() > 0;
    }

    /**
     * `POST /api/trade/content/unlock`：花积分购买一个维度的永久访问权限。
     * 已购买过时幂等返回既有状态，不重复扣分。
     *
     * 不做会员组积分豁免短路（作者 2026-09-29「平滑迁移 v10」口径）：v10
     * `ajax_buy_popedom()` / `Payment::buy_popedom()` 本身没有豁免判断，
     * 豁免（`check_user_popedom()`）只决定页面要不要弹购买框，直接调购买接口
     * 照样扣分；本方法与之一致。详情页的「已解锁」展示仍由
     * `purchaseState()` 的 `$exempt` 参数与三个 PublicService 负责，不受影响。
     *
     * `$sid`/`$nid`：集/页/话坐标（art 的 `$sid` 是页码），见类文档「集/页/话坐标」；按集/页/话计价时必须指向真实存在
     * 的集/页/话，否则 `validation_failed`（不扣分、不写记录）；整片/整篇/整部计价时被忽略。
     *
     * `$ip`/`$userName`：传了 `$ip` 才在购买**成功**
     * （事务已提交，且不是幂等重放）后写一条 `buy` 风控日志（异步缓冲，见 {@see UserAccessLogWriter}）；
     * 不传 `$ip` 的内部调用不写日志。积分购买与下载额度兑换两条分支都写；已购、积分不足、要价为 0、
     * 并发败者（重放）、事务回滚都不写。写入失败只记日志，不影响购买结果（v10 `record()` 的 try/catch 语义）。
     *
     * @return array{unlocked: bool, points: int, already: bool}
     *
     * @throws ApiException validation_failed / not_found / points_insufficient_balance
     */
    public function unlock(int $userId, string $mid, string $dimension, int $targetId, int $sid = 0, int $nid = 0, ?string $ip = null, ?string $userName = null): array
    {
        $columns = self::PRICE_ROW_COLUMNS[$mid] ?? null;
        if ($columns === null || !in_array($dimension, self::VALID_DIMENSIONS[$mid], true)) {
            throw new InvalidArgumentException('unknown content unlock target: ' . $mid . ':' . $dimension);
        }

        if ($this->isUnlocked($userId, $mid, $dimension, $targetId, $sid, $nid)) {
            return ['unlocked' => true, 'points' => 0, 'already' => true];
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name($mid)->where('id', $targetId)->field($columns)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if (!$this->coordinatesExist($mid, $dimension, $targetId, $sid, $nid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        [$sid, $nid] = $this->coordinates($mid, $dimension, $sid, $nid);

        $price = $this->resolvePrice($mid, $dimension, $row);
        if ($price <= 0) {
            // 该内容本就不收费（或该维度在当前 points_type 下不适用其
            // 独立价格列）——没有可购买的东西，视为参数错误。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // v10 `ajax_buy_popedom()` / `Payment::buy_popedom()` 的下载额度兑换：视频下载（`vod:down`）、
        // 要价 > 0、会员有下载额度（`user.down_quota`，v10 `user_down_quota`）时，消耗 1 个额度
        // 代替积分，购买记录的积分价记 0（v10 `consumeDownQuota()` 把 `ulog_points` 清零）。
        // 额度是先于积分判断的（v10 在「积分是否足够」之前就走额度路径）。
        if ($mid === 'vod' && $dimension === self::DIMENSION_DOWN && $this->hasDownQuota($userId)) {
            $replay = Db::transaction(function () use ($userId, $targetId, $sid, $nid): bool {
                try {
                    Db::name('content_unlock')->insert([
                        'user_id'    => $userId,
                        'mid'        => 'vod',
                        'dimension'  => self::DIMENSION_DOWN,
                        'target_id'  => $targetId,
                        'sid'        => $sid,
                        'nid'        => $nid,
                        'points'     => 0,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                } catch (DuplicateException) {
                    return true;
                }

                $affected = Db::name('user')->where('id', $userId)->where('down_quota', '>=', 1)
                    ->update(['down_quota' => Db::raw('down_quota - 1')]);
                if ($affected === 0) {
                    throw new ApiException(ErrorCode::PointsInsufficientBalance);
                }

                return false;
            });

            if (!$replay) {
                $this->logBuy($userId, $mid, $targetId, $ip, $userName);
            }

            return ['unlocked' => true, 'points' => 0, 'already' => $replay];
        }

        // 坐标非 (0,0) 时追加 `:sid:nid`（每集/页/话一条独立流水）；(0,0) 保持原格式，
        // 整片/整篇/整部计价与既有流水的幂等行为不变。
        $idempotencyKey = $mid . ':' . $dimension . ':' . $targetId . ($sid > 0 || $nid > 0 ? ':' . $sid . ':' . $nid : '');

        // 阶段 19N 并发验收修订：返回值须能分辨"本次调用真的扣了分"还是
        // "撞上了并发的另一方，本次其实是幂等重放"——`$ledger['idempotent_
        // replay']` 是唯一权威判据（见下方对 `content_unlock` 插入分支为
        // 何不参与这个判断的说明），闭包把它 `return` 出来，不能像此前那样
        // 在闭包外无条件写死 `'already' => false`：真并发下败者的扣分会被
        // `record()` 内部整体回滚（同一事务的 SAVEPOINT 效果，见
        // `PointsLedgerService::record()` 类文档 catch 分支注释），若仍对
        // 败者返回"本次扣了 $price 分"，前端会展示一次并未真实发生的扣款。
        $idempotentReplay = Db::transaction(function () use ($userId, $mid, $dimension, $targetId, $sid, $nid, $price, $idempotencyKey): bool {
            $ledger = $this->pointsLedgerService->record(
                $userId,
                PointsBizTypeRegistry::CONTENT_UNLOCK,
                $idempotencyKey,
                -$price,
                $idempotencyKey,
                '内容权限购买',
            );

            if (!$ledger['idempotent_replay']) {
                // 19I-2：strict 语义——分佣失败原样向上抛，触发本事务整单
                // 回滚，见类文档「阶段 19」一节与 InviteCommissionService
                // 类文档。
                $this->inviteCommissionService->distributeIfEnabled($userId, $ledger['id'], $price);
            }

            try {
                Db::name('content_unlock')->insert([
                    'user_id'    => $userId,
                    'mid'        => $mid,
                    'dimension'  => $dimension,
                    'target_id'  => $targetId,
                    'sid'        => $sid,
                    'nid'        => $nid,
                    'points'     => $price,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (DuplicateException) {
                // 理论上不会与 `$ledger['idempotent_replay']===false` 同时
                // 发生（`points_log`/`content_unlock` 两处唯一键覆盖的是
                // 同一组 `(mid,dimension,target_id,user)`，先赢下 `points_log`
                // 的那一方必然也先赢下这里），保留只是防御性兜底，不参与
                // `already` 的判断——真正的判据始终是 `$ledger['idempotent_
                // replay']`。
            }

            return $ledger['idempotent_replay'];
        });

        if (!$idempotentReplay) {
            $this->logBuy($userId, $mid, $targetId, $ip, $userName);
        }

        return [
            'unlocked' => true,
            'points'   => $idempotentReplay ? 0 : $price,
            'already'  => $idempotentReplay,
        ];
    }

    /**
     * 购买成功的 `buy` 风控日志。必须在 `Db::transaction()` **返回之后**调用（事务已提交，
     * 避免回滚仍留下购买痕迹，v10 `Payment.php:514` 注释同理）；`mid` 用 v10 数值（`MeiliMid`：vod=1、
     * art=2、manga=12），映射不到的不写。`$ip === null`（内部调用）不写。
     */
    private function logBuy(int $userId, string $mid, int $targetId, ?string $ip, ?string $userName): void
    {
        if ($ip === null) {
            return;
        }

        $v10Mid = MeiliMid::midForTable($mid);
        if ($v10Mid === null) {
            return;
        }

        try {
            $this->accessLogWriter->record('buy', $userId, (string) $userName, $ip, $v10Mid, $targetId);
        } catch (Throwable $e) {
            Log::warning('购买 buy 风控日志写入失败，不影响购买结果：' . $e->getMessage());
        }
    }
}
