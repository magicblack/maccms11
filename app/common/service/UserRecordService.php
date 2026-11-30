<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\social\DynamicService;
use app\common\service\task\TaskProgressService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\user\PlayHistoryMerge;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;

/**
 * 前台会员「收藏/想看/播放历史与续播」读写（阶段 6 计划任务包 6B「收藏与
 * 观看历史」）：`user_record` 表的读写落点，`upsert()` 处理 `type` 2（收藏）、
 * 3（想看）、4（播放历史/续播，含章节阅读进度），以及  起的
 * 1（浏览，委托 {@see self::recordBrowse()}；阶段 6 计划 6B 原先不含浏览记录，
 * 现为照 v10 `MAC.Ulog.Set()` 详情页写入而放行，**只放行写入**——
 * `list()`/`clear()` 的默认聚合仍是 `WRITABLE_TYPES` 三种，不含浏览）。
 * `type` 6/7（顶踩/评分）与 `points` 列重载语义属 6C，本类完全不读写
 * `points`——恒写 0。
 *
 * **`type` 5（下载历史，阶段 19「运维支撑与合规收尾」计划任务包 19U
 * 顺手补，v10 事实：`User::downs()`）**：不走 `upsert()`
 * 这条通用写入路径——`upsert()` 的 `WRITABLE_TYPES` 白名单不含 5，写入
 * 独立走 {@see self::recordDownload()}。客户端经 `POST /api/user/records`
 * 写 `type=5`时由 `upsert()` 分流到
 * {@see self::recordClientDownload()}，先过 v10 的收费判断再写。`list()`/`clear()` 显式传
 * `type=5` 时放行（见 `READABLE_ONLY_TYPES`；`clear()` 放行自 THM-1，v10
 * `User::ulog_del()` 允许 type 1-5 清空，只删本人记录），不传 `type` 时
 * `list()` 的默认过滤集合不受影响，仍是 `WRITABLE_TYPES` 三种。
 *
 * `recordDownload()` 的调用方阶段 19L3b 起有两处：服务端
 * `app\web\controller\Down::show()` 渲染下载页时无条件记一条（原生
 * v11 入口，下载权限已由 `Down::show()` 自己的解锁判定挡过一次）；
 * `app\common\service\user\LegacyUserService::addUlog()`（v10 `add_ulog`
 * 兼容层，type=5）在确认"免费或已通过 `trade\ContentUnlockService`
 * 解锁"后调用（v10 允许客户端显式写 `type=5`，见该类文档「与 v10
 * 仍然成立的偏离」第 1 条核实结论）——本方法自身不做任何权限判断，
 * 两处调用方各自负责在调用前完成各自的权限校验，恶意客户端仍然无法
 * 绕过 `LegacyUserService` 的解锁校验直接落一条虚假的付费下载记录。
 *
 * 观看历史/收藏一律需要登录（阶段 6 计划「v11 取舍」第 4 条），本类的每个
 * 公开方法都要求调用方已持有 `User`（由 Controller 层的 `UserAuth` 中间件
 * 保证），游客态不经过这里。
 *
 * 续播/收藏写入统一走 `INSERT ... ON DUPLICATE KEY UPDATE`（ThinkORM 查询
 * 构造器 `duplicate()`，与 `SearchService::resolveOrderedIds()`/
 * `TypeI18n::upsert()` 既有写法同款），依赖 `user_record` 的
 * `uk_user_obj` 唯一键 `[user_id,mid,type,rid,sid,nid]` 做原子 upsert，
 * 不照搬 v10 `Ulog::recordReadChapter()` 的 `GET_LOCK` 方案（计划「v11
 * 取舍」第 5 条）——单条 SQL 语句本身由 InnoDB 保证原子性，不需要应用层
 * 互斥锁。
 */
final class UserRecordService
{
    /** 模块 ID（`user_record.mid` 注释，迁移 20260910000008）。 */
    private const MID_VOD     = 1;
    private const MID_ART     = 2;
    private const MID_TOPIC   = 3;
    private const MID_ACTOR   = 8;
    private const MID_ROLE    = 9;
    private const MID_WEBSITE = 11;
    private const MID_MANGA   = 12;

    /** `user_record.type`（迁移 20260913000001 修正后的注释）本类处理的三种取值。 */
    private const TYPE_COLLECT  = 2;
    private const TYPE_WANT     = 3;
    private const TYPE_PLAY     = 4;
    private const TYPE_DOWNLOAD = 5;

    /**
     * 浏览（阶段 19L「v10 旧入口兼容」计划批次四返工新增，专供
     * {@see self::recordBrowse()} 使用）。**刻意不放进 `WRITABLE_TYPES`**——
     * 那个常量同时是原生 `GET/DELETE /api/user/records`（不传 `type` 时的
     * 默认聚合、`clear()` 的白名单）的过滤依据（独立审核 P2 的既有决定，
     * 见 `WRITABLE_TYPES` 类文档："不会把 6A/6C 等其它批次写入的
     * `type=1/5/6/7` 行也混进列表"），并入会让原生端点的默认列表悄悄多出
     * "浏览历史"这一类数据，且需要同步改 openapi 契约——那是原生 v11
     * 端点的行为变化，不是"旧协议兼容层"该顺手做的事。`app\common\service\
     * user\LegacyUserService` 的 `get_ulog`/`del_ulog` 的 `type=1` 分支
     * 因此不走 `list()`/`clear()`，改为直接查 `user_record` 表（同
     * `get_orders` 的既定处理方式：没有对应 Service 方法覆盖的读写，直接
     * 查表）。 起 `clear()` 是原生端点上唯一放行 `type=1` 的点
     * （见 `CLEAR_ONLY_TYPES`，v10 `ulog_del` 允许清空 type 1–5）。
     */
    private const TYPE_BROWSE = 1;

    /**
     * 本类处理的全部 `type` 取值，`upsert()`/`list()`/`clear()` 三处共用同一份
     * 白名单（独立审核 P2：`list()` 原先不传 `type` 时不做任何过滤，会把
     * 6A/6C 等其它批次写入的 `type=1/5/6/7` 行也混进列表；现在统一成
     * "不传 `type` 时按这份白名单整体过滤，传了但不在白名单里 422"，与
     * `clear()` 原有口径一致）。
     *
     * @var array<int, int>
     */
    private const WRITABLE_TYPES = [self::TYPE_COLLECT, self::TYPE_WANT, self::TYPE_PLAY];

    /**
     * `list()` 显式传 `type` 时额外放行的只读类型（阶段 19U 新增，见类
     * 文档「`type` 5」一节），THM-1 起 `clear()` 也放行这份白名单（v10
     * `User::ulog_del()` 允许 type 1-5 清空，下载历史属于其中一种）。不并入
     * `WRITABLE_TYPES`——`upsert()` 仍然只认三种可写类型，不受这份白名单影响。
     *
     * @var array<int, int>
     */
    private const READABLE_ONLY_TYPES = [self::TYPE_DOWNLOAD];

    /**
     * 只有 `clear()` 额外放行的类型（，v10 `User::ulog_del()` 允许清空
     * type 1–5，浏览记录属于其中一种）。**不得**并入 `WRITABLE_TYPES` 或
     * `READABLE_ONLY_TYPES`：那会连带改变 `upsert()` 的可写类型与 `list()` 的
     * 默认聚合。
     *
     * @var array<int, int>
     */
    private const CLEAR_ONLY_TYPES = [self::TYPE_BROWSE];

    /**
     * 收藏/想看允许的模块：v11 已存在计数字段的全部内容模块（vod/art/topic/
     * actor/role/website/manga，`user_access_log.mid` 注释同一份枚举）。
     *
     * @var array<int, int>
     */
    private const ALLOWED_MID_FOR_COLLECT_WANT = [
        self::MID_VOD, self::MID_ART, self::MID_TOPIC, self::MID_ACTOR,
        self::MID_ROLE, self::MID_WEBSITE, self::MID_MANGA,
    ];

    /**
     * 播放历史/续播（含章节阅读进度）允许的模块：视频（按秒计进度）、
     * 文章/漫画（按页/章节计进度），与 v10 `Ulog::validateReadChapter()`
     * 的 `mid ∈ {2,12}` 章节白名单 + vod 视频进度合并。
     *
     * @var array<int, int>
     */
    private const ALLOWED_MID_FOR_PLAY = [self::MID_VOD, self::MID_ART, self::MID_MANGA];

    /** `GET /api/user/records`、`DELETE /api/user/records` 允许的查询键。 */
    /** v10 `User::ulog()` 认的 `mid` 与 `type` 筛选值。 */
    private const LEGACY_ULOG_MIDS  = [self::MID_VOD, self::MID_ART, self::MID_TOPIC, self::MID_ACTOR];
    private const LEGACY_ULOG_TYPES = [self::TYPE_BROWSE, self::TYPE_COLLECT, self::TYPE_WANT, self::TYPE_PLAY, self::TYPE_DOWNLOAD];

    /** 客户端写下载记录（`type=5`，）认的 `mid`：v10 `Ulog::saveData()` 的白名单。 */
    private const DOWNLOAD_RECORD_MIDS = [self::MID_VOD, self::MID_ART, self::MID_TOPIC, self::MID_ACTOR, self::MID_MANGA];

    private const ALLOWED_LIST_QUERY_KEYS  = ['mid', 'type', 'rid', 'page', 'per_page', 'hide_finished'];
    private const ALLOWED_CLEAR_QUERY_KEYS = ['mid', 'type'];

    private const ALLOWED_READ_CHAPTER_QUERY_KEYS = ['mid', 'rid', 'sid'];
    private const READ_CHAPTER_MIDS               = [self::MID_ART, self::MID_MANGA];

    /**
     * 写入类端点（`upsert()`/`delete()`/`clear()` 三个方法共用同一个按
     * `user_id` 计数的预算，不是每个端点各自 120 次）限流：固定窗口 60 秒
     * 120 次（独立审核 P2）。阈值定得比登录限流宽得多——续播进度上报这类
     * 高频调用本就是正常使用场景（前端每 10~15 秒上报一次进度），120 次/
     * 60 秒留了充分余量，只用来挡异常脚本化调用（如短时间内对同一账号
     * 疯狂收藏/清空），不影响正常前端交互节奏。
     *
     * **已知残余风险（本批不解决）**：只做了速率限制，没有对单个用户在
     * `user_record` 里的总行数设上限——一个账号理论上可以通过合法速率
     * （120 次/60 秒，长期跑）堆积出海量收藏/播放历史行。这是"防滥用速率"
     * 与"防数据量膨胀"两个不同维度的问题，本批次只做前者；后者留待后续
     * （比如给收藏/想看设置单用户条数上限）一并处理。
     */
    private const WRITE_RATE_LIMIT_WINDOW = 60;
    private const WRITE_RATE_LIMIT_MAX    = 120;

    /**
     * 固定窗口原子计数：INCR，若这次 INCR 是本窗口第一次（返回值为 1）才
     * 设置 TTL。KEYS[1] = 计数器 key，ARGV[1] = 窗口秒数。返回新计数值。
     * 与 `UserAuthService`/`AdminAuthService` 的同名脚本逐字一致（同一种
     * 正确做法，独立维护一份——两个鉴权 Service 的类注释已经解释过为什么
     * 不抽公共基类：诉求会分叉，先各自独立实现，等真的收敛了再谈抽取；
     * 本类是第三处独立实现，同一理由继续适用，未新造别的限流形态）。
     */
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(
        private readonly ArtPublicService $artPublicService,
        private readonly MangaPublicService $mangaPublicService,
        private readonly Cache $cache,
        private readonly DynamicService $dynamicService,
        private readonly TaskProgressService $taskProgressService,
        private readonly UserAccessLogWriter $accessLogWriter,
        private readonly ContentUnlockService $contentUnlock,
    ) {
    }

    /**
     * `upsert()`/`delete()`/`clear()` 三个写入端点共用同一个按 `user_id`
     * 计数的固定窗口预算（见 `WRITE_RATE_LIMIT_WINDOW`/`WRITE_RATE_LIMIT_MAX`
     * 类常量的注释）。超限抛 429，带 `Retry-After`（当前窗口剩余秒数）。
     *
     * @throws ApiException too_many_requests
     */
    private function assertWriteRateLimit(int $userId): void
    {
        $key   = self::writeRateLimitKey($userId);
        $count = $this->incrementFixedWindow($key, self::WRITE_RATE_LIMIT_WINDOW);

        if ($count > self::WRITE_RATE_LIMIT_MAX) {
            $retryAfter = $this->ttl($key);

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
        }
    }

    /**
     * 固定窗口原子计数：本窗口第一次调用才设置 TTL，之后的调用只加计数、不
     * 重置窗口（与 `UserAuthService::incrementFixedWindow()` 逐字同一实现，
     * 该类类注释已解释过为什么不抽公共基类）。
     *
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 续播/收藏写入限流在 Valkey 挂起时判定为"已超限"，返回既有 429，不再
     * 让 `RedisException` 冒泡成 500。先查请求内短路标记
     * （`TimeoutAwareRedis::isUnavailableThisRequest()`），命中就不再触碰
     * socket 直接判定超限；否则真正尝试一次，命令级失败同样判定超限。
     *
     * @throws ApiException too_many_requests
     */
    private function incrementFixedWindow(string $key, int $window): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey($key);

        try {
            /** @var int|false $count */
            $count = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $window], 1));
            if ($count === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
        }

        return (int) $count;
    }

    private static function logFailClosed(string $key, string $reason): void
    {
        Log::record(
            sprintf('UserRecordService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $ttl         = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($prefixedKey));

        return is_int($ttl) && $ttl > 0 ? $ttl : self::WRITE_RATE_LIMIT_WINDOW;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }

    private static function writeRateLimitKey(int $userId): string
    {
        return 'ratelimit:user_record_write:' . $userId;
    }

    /**
     * 写入/更新一条记录（收藏、想看、播放进度、章节阅读进度）。
     *
     * @param array<string, mixed> $data 已经过 Controller 层形状校验的请求体
     *                                   （mid/type/rid 必填整数，sid/nid/
     *                                   position/duration 可选整数）
     *
     * `$ip`：传了才写 v10 风控日志（`fav`/`want`/`play`，见 {@see self::logAccess()}）；内部调用不传。
     *
     * @return array<string, mixed> 格式化后的记录（见 format()）
     *
     * @throws ApiException validation_failed / not_found / too_many_requests
     */
    public function upsert(User $user, array $data, ?string $ip = null): array
    {
        // ：type=1（浏览，v10 `MAC.Ulog.Set()` 在详情页写入）委托 recordBrowse()。
        // 必须在 assertWriteRateLimit() 之前分流：recordBrowse() 自己做限流，
        // 两处都做会让一次请求计两次数。
        if ((int) $data['type'] === self::TYPE_BROWSE) {
            return $this->recordBrowse($user, (int) $data['mid'], (int) $data['rid']);
        }
        // ：type=5（下载记录，v10 `ajax_ulog` 允许客户端写）先过收费判断，再走 recordDownload()（它自己做限流）。
        if ((int) $data['type'] === self::TYPE_DOWNLOAD) {
            return $this->recordClientDownload($user, $data, $ip);
        }

        $this->assertWriteRateLimit($user->id);

        $mid  = (int) $data['mid'];
        $type = (int) $data['type'];
        $rid  = (int) $data['rid'];
        $sid  = array_key_exists('sid', $data) ? (int) $data['sid'] : 0;
        $nid  = array_key_exists('nid', $data) ? (int) $data['nid'] : 0;

        if (!in_array($type, self::WRITABLE_TYPES, true) || $rid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $position = 0;
        $duration = 0;

        if ($type === self::TYPE_PLAY) {
            [$sid, $nid] = $this->assertPlayTargetValid($mid, $rid, $sid, $nid, $user->id);

            if ($mid === self::MID_VOD) {
                $position = max(0, array_key_exists('position', $data) ? (int) $data['position'] : 0);
                $duration = max(0, array_key_exists('duration', $data) ? (int) $data['duration'] : 0);
                // 数值容错：已观看秒数不能超过总时长（与 v10 Ulog api 控制器
                // saveProgress() 调用前的容错同一口径）。
                if ($duration > 0 && $position > $duration) {
                    $position = $duration;
                }
            }
            // 文章/漫画阅读进度不使用 position/duration（保持 0），只靠
            // sid/nid 记录"读到了哪一页/哪一章"。
        } else {
            if (!in_array($mid, self::ALLOWED_MID_FOR_COLLECT_WANT, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            // 收藏/想看不使用子定位字段，统一归零，避免同一内容因客户端
            // 误传 sid/nid 而在 uk_user_obj 下产生多行。
            $sid = 0;
            $nid = 0;
        }

        // 动态流（阶段 9 任务包 9E）：只在"收藏"（type=2）**新增**时写一条
        // 动态，不能靠 upsert 之后判断——`duplicate()` upsert 对已存在的行
        // 同样会成功返回，必须在写入前先探测这一行是否已存在，否则重复收藏/
        // 更新播放进度会重复写入动态。`DynamicService::isVisible()` 对
        // `fav` 类型实时查 `user_record` 是否还存在这一行，取消收藏（`DELETE
        // /api/user/records/{id}`）后对应动态自动从时间线消失，不需要额外
        // 清理代码。
        $isNewFav = $type                                                                                                                                    === self::TYPE_COLLECT
            && Db::name('user_record')->where(['user_id' => $user->id, 'mid' => $mid, 'type' => $type, 'rid' => $rid, 'sid' => $sid, 'nid' => $nid])->find() === null;

        $now   = date('Y-m-d H:i:s');
        $touch = self::touchValue();

        $row = [
            'user_id' => $user->id,
            'mid'     => $mid,
            'type'    => $type,
            'rid'     => $rid,
            'sid'     => $sid,
            'nid'     => $nid,
            // 6B 范围不涉及积分（6C 才会读写 points，见类 docblock），恒写 0。
            'points'     => 0,
            'position'   => $position,
            'duration'   => $duration,
            'touch'      => $touch,
            'created_at' => $now,
        ];

        // ：视频播放页加载时 `mac-ulog-set.js`（照 v10 `MAC.Ulog.Set()`）只带
        // mid/type/rid/sid/nid，不带进度。v10 的这次写入不碰进度；这里同样——请求没带
        // position/duration 时命中既有行不覆盖它们（否则每次打开播放页都把续播进度清零）。
        // 显式带了（含显式 0 = 回到开头）才覆盖。其它 type 的这两列恒为 0，照旧更新。
        $progressOmitted = false;
        if ($type === self::TYPE_PLAY && $mid === self::MID_VOD) {
            $progressOmitted = !array_key_exists('position', $data) && !array_key_exists('duration', $data);
        }

        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        $query->duplicate(array_merge($progressOmitted ? [] : ['position', 'duration'], [
            'created_at',
            // 保证 touch 单调递增：即使两次 upsert 落在同一微秒（自动化测试里
            // 完全可能），也不会让新记录的 touch 与旧记录相等。
            'touch' => Db::raw('GREATEST(' . $touch . ', touch + 1)'),
        ]))->insert($row);

        /** @var array<string, mixed>|null $saved */
        $saved = Db::name('user_record')->where([
            'user_id' => $user->id, 'mid' => $mid, 'type' => $type,
            'rid'     => $rid, 'sid' => $sid, 'nid' => $nid,
        ])->find();

        if ($saved === null) {
            // 理论上到不了：upsert 刚写完紧接着按同一唯一键查询。真出现说明
            // 连接/事务状态有更深的问题，不静默吞掉（同 UserAuthService::
            // register() 里 insertGetId 后 find() 落空的处理口径）。
            throw new \RuntimeException('user_record row missing immediately after upsert');
        }

        if ($isNewFav) {
            $this->dynamicService->record($user->id, 'fav', $mid, $rid);
            // 阶段 11「会员变现」计划任务包 11B：任务进度服务端自增既有行为
            // 点之一，只在真正新增收藏（而非续播进度等其它 upsert）时打点。
            $this->taskProgressService->increment($user->id, TaskProgressService::ACTION_FAVORITE);
        }

        $this->logAccess($user, $ip, $type, $mid, $rid, $data);

        return self::format($saved);
    }

    /**
     * v10 风控日志映射 `[2 => 'fav', 3 => 'want', 4 => 'play', 5 => 'down']`（`application/index/controller/User.php:88-122`、
     * `application/api/controller/User.php:665-700`）：写入成功之后记一条，带 `mid`/`rid`，按动作+IP+用户节流。
     * `type=4` 只对「视频、且请求没带 `position`/`duration`」写 `play`：带进度字段的是播放进度上报（v10
     * `Ulog::saveProgress()` 不埋点），`mid=2/12` 是章节阅读进度（v10 `record_read_chapter` 在映射之前就 return）。
     *
     * @param array<string, mixed> $data
     */
    private function logAccess(User $user, ?string $ip, int $type, int $mid, int $rid, array $data): void
    {
        if ($ip === null) {
            return;
        }

        $action = match (true) {
            $type === self::TYPE_COLLECT => 'fav',
            $type === self::TYPE_WANT    => 'want',
            $type === self::TYPE_PLAY && $mid === self::MID_VOD
                                      && !array_key_exists('position', $data) && !array_key_exists('duration', $data) => 'play',
            default                                                                                                   => null,
        };

        if ($action !== null) {
            $this->accessLogWriter->record($action, $user->id, '', $ip, $mid, $rid);
        }
    }

    /**
     * v10 `ulog_type=1`（浏览）兼容用途新增（阶段 19L「v10 旧入口兼容」
     * 计划批次四返工）。**核实结论**（读 v10 `application/index/controller/
     * User.php::ajax_ulog()` 与 `application/api/controller/User.php::
     * add_ulog()` 全文得出，写进交付说明）：v10 后端**从未**在"访问内容
     * 详情页"这个动作上自动服务端写入浏览记录——`ulog_type=1` 与
     * 2（收藏）/3（想看）/4（播放）完全一样，都要靠前端在页面渲染后主动
     * 调用同一个 `add_ulog`/`ajax_ulog` 接口显式写入一行，v10 服务端没有
     * 任何"渲染详情页 = 自动记一条浏览"的隐式埋点。因此这里不是要给
     * 六个内容详情控制器分别加访问钩子，而是照抄 `upsert()` 已有的
     * "同一张表、同一套 duplicate-key upsert SQL"新增第四种可写类型——
     * 唯一的字段差异是浏览不使用 `sid`/`nid`/`position`/`duration`
     * 子定位字段（同收藏/想看），恒为 0。
     *
     * @return array<string, mixed> 格式化后的记录（见 format()）
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function recordBrowse(User $user, int $mid, int $rid): array
    {
        $this->assertWriteRateLimit($user->id);

        if (!in_array($mid, self::ALLOWED_MID_FOR_COLLECT_WANT, true) || $rid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $now   = date('Y-m-d H:i:s');
        $touch = self::touchValue();

        $row = [
            'user_id'    => $user->id,
            'mid'        => $mid,
            'type'       => self::TYPE_BROWSE,
            'rid'        => $rid,
            'sid'        => 0,
            'nid'        => 0,
            'points'     => 0,
            'position'   => 0,
            'duration'   => 0,
            'touch'      => $touch,
            'created_at' => $now,
        ];

        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        $query->duplicate([
            'created_at',
            'touch' => Db::raw('GREATEST(' . $touch . ', touch + 1)'),
        ])->insert($row);

        /** @var array<string, mixed>|null $saved */
        $saved = Db::name('user_record')->where([
            'user_id' => $user->id, 'mid' => $mid, 'type' => self::TYPE_BROWSE,
            'rid'     => $rid, 'sid' => 0, 'nid' => 0,
        ])->find();

        if ($saved === null) {
            throw new \RuntimeException('user_record row missing immediately after upsert');
        }

        return self::format($saved);
    }

    /**
     * 客户端写下载记录（`POST /api/user/records` 的 `type=5`，），照 v10 `ajax_ulog`：`mid` 只认
     * {@see self::DOWNLOAD_RECORD_MIDS}；影片（`mid=1`）不存在 404、下载收费且本人未解锁（按集计价看这一集）403，其它 `mid` 不查价。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found / forbidden / too_many_requests
     */
    private function recordClientDownload(User $user, array $data, ?string $ip): array
    {
        $mid = (int) $data['mid'];
        $rid = (int) $data['rid'];
        $sid = array_key_exists('sid', $data) ? (int) $data['sid'] : 0;
        $nid = array_key_exists('nid', $data) ? (int) $data['nid'] : 0;

        if (!in_array($mid, self::DOWNLOAD_RECORD_MIDS, true) || $rid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($mid === self::MID_VOD) {
            $paywalled = $this->contentUnlock->vodRecordPaywalled($user->id, ContentUnlockService::DIMENSION_DOWN, $rid, $sid, $nid);
            if ($paywalled === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
            if ($paywalled) {
                throw new ApiException(ErrorCode::Forbidden);
            }
        }

        return $this->recordDownload($user, $mid, $rid, $sid, $nid, $ip);
    }

    /**
     * 记一条下载历史（阶段 19U 新增，v10 事实：`Ulog::recordDown()` 经
     * `Vod::downer()` 调用）。upsert 语义同 `upsert()`——同一
     * `[user_id,mid,type,rid,sid,nid]` 重复访问只更新 `created_at`/
     * `touch`，不会在 `user_record` 里堆积重复行；不写入动态流、不打
     * 任务进度点（下载不是"收藏"这类需要广播的社交行为）。
     *
     * 阶段 19L3b 起有两处调用方（见类文档「`type` 5」一节）：
     * `app\web\controller\Down::show()`——渲染下载页时无条件记一条，
     * 必须包在 try/catch 里（同 `InviteVisitService::trackVisit()`
     * 既定口径），记录下载历史是下载页的附加效果，不应该因为这里的任何
     * 异常而让下载页本身渲染失败；`app\common\service\user\
     * LegacyUserService::addUlog()`——v10 `add_ulog` 兼容层 type=5，
     * 客户端可达，因此**与 `upsert()`/`recordBrowse()` 一样做写入限流**
     * （阶段 19U 初版"不做限流"的判断只成立于"仅服务端调用"这个前提，
     * 该前提已被阶段 19L3b 打破，限流补齐同步而非事后另开一批）。
     *
     * @return array<string, mixed> 格式化后的记录（见 format()）
     *
     * @throws ApiException too_many_requests
     */
    public function recordDownload(User $user, int $mid, int $rid, int $sid, int $nid, ?string $ip = null): array
    {
        $this->assertWriteRateLimit($user->id);

        $now   = date('Y-m-d H:i:s');
        $touch = self::touchValue();

        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        $query->duplicate([
            'created_at',
            'touch' => Db::raw('GREATEST(' . $touch . ', touch + 1)'),
        ])->insert([
            'user_id'    => $user->id,
            'mid'        => $mid,
            'type'       => self::TYPE_DOWNLOAD,
            'rid'        => $rid,
            'sid'        => $sid,
            'nid'        => $nid,
            'points'     => 0,
            'position'   => 0,
            'duration'   => 0,
            'touch'      => $touch,
            'created_at' => $now,
        ]);

        /** @var array<string, mixed>|null $saved */
        $saved = Db::name('user_record')->where([
            'user_id' => $user->id, 'mid' => $mid, 'type' => self::TYPE_DOWNLOAD,
            'rid'     => $rid, 'sid' => $sid, 'nid' => $nid,
        ])->find();

        if ($saved === null) {
            throw new \RuntimeException('user_record row missing immediately after upsert');
        }

        // ：旧入口 `add_ulog` type=5 传 `$ip` 才写 `down`（v10 `$__ualMap[5]`）；`Down::show()` 服务端渲染
        // 时不传，v10 此处没有埋点。
        if ($ip !== null) {
            $this->accessLogWriter->record('down', $user->id, '', $ip, $mid, $rid);
        }

        return self::format($saved);
    }

    /**
     * `GET /api/user/records`：分页列表，可按 `mid`/`type`/`rid`过滤，
     * `hide_finished=1` 过滤掉"已看完"（`mid=1 且 type=4 且 percent>=95`）
     * 的续播记录，不影响其它 mid/type 的记录。
     *
     * 独立审核 P2：不传 `type` 时按 `WRITABLE_TYPES` 整体过滤（不会把
     * 浏览/下载与 6A/6C 等其它批次写入的 `type=6/7` 行也混进列表）；显式传
     * 1（浏览，）、5（下载）才返回这两类，其它取值 422（虽然
     * `UserRecordListValidate` 的 `in:1,2,3,4,5` 已经在 Controller 层挡了一次，
     * Service 层再判一次是防御性写法，不依赖调用方一定经过那个 Validate）。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function list(User $user, array $query): array
    {
        self::assertNoUnknownKeys($query, self::ALLOWED_LIST_QUERY_KEYS);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')->where('user_id', $user->id);

        if (array_key_exists('mid', $query)) {
            $builder->where('mid', (int) $query['mid']);
        }
        if (array_key_exists('rid', $query)) {
            $builder->where('rid', (int) $query['rid']);
        }
        if (array_key_exists('type', $query)) {
            $type = (int) $query['type'];
            // ：显式 `type=1` 返回浏览记录（v10 `ajax_ulog` 列表），不并入默认聚合。
            if (!in_array($type, self::WRITABLE_TYPES, true) && !in_array($type, self::READABLE_ONLY_TYPES, true) && $type !== self::TYPE_BROWSE) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $builder->where('type', $type);
        } else {
            $builder->whereIn('type', self::WRITABLE_TYPES);
        }
        if ((int) ($query['hide_finished'] ?? 0) === 1) {
            // 「已看完」= mid=1 且 type=4 且 position*100 >= duration*95
            // （95% 口径，见 format() 同款判定）；其余 mid/type 的记录不受影响。
            $builder->whereRaw('NOT (mid = 1 AND type = 4 AND duration > 0 AND position * 100 >= duration * 95)');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::format(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `/user/plays` 页面专用：把本人 `type=4` 的**逐集行**按 `mid:rid` 合并成
     * 「一部剧一行」再分页，行的形状与 {@see self::list()} 一致（`format()` 之后的字段），另带
     * `episode_watched`（看过的不同集数）与 `group_ids`（组内全部 `user_record.id`），
     * 由 {@see \app\common\service\UserRecordMemberTwigService} 补集数后交给 `plays_list` 模板。
     * 合并逻辑见 {@see PlayHistoryMerge}。
     *
     * 合并必须先于分页：`per_page` 是按**组**切的，不是按行——否则同一部剧的十几集会挤掉别的剧。
     * 取行上限 {@see PlayHistoryMerge::MAX_ROWS}，超过时只合并最近这批并记 warning（老剧暂时不出现）。
     *
     * `GET /api/user/records` 仍然返回逐集行（`vod-play-progress.js`/`reader-read-progress.js`
     * 按 `rid+sid+nid` 精确读写进度，不能合并），本方法只服务页面。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listPlayMerged(User $user, ?int $mid, int $page, int $perPage): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')
            ->where('user_id', $user->id)
            ->where('type', self::TYPE_PLAY);
        if ($mid !== null && $mid > 0) {
            $builder->where('mid', $mid);
        }

        // 多取一行只为判断是否被 MAX_ROWS 截断，不参与合并。
        $limit = PlayHistoryMerge::MAX_ROWS + 1;
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->limit($limit)->select()->toArray();

        PlayHistoryMerge::warnIfTruncated($user->id, count($rows));
        if (count($rows) > PlayHistoryMerge::MAX_ROWS) {
            $rows = array_slice($rows, 0, PlayHistoryMerge::MAX_ROWS);
        }

        $merge = new PlayHistoryMerge();
        $page  = max(1, $page);

        $result          = $merge->paginate($merge->group($rows), $page, $perPage);
        $result['items'] = array_map(static fn (array $row): array => self::format($row) + [
            'episode_watched' => (int) $row['episode_watched'],
            'group_ids'       => $row['group_ids'],
        ], $result['items']);

        return $result;
    }

    /**
     * 前台访问日志页 `/user/ulog`：本人记录，`mid` 只认
     * 1/2/3/8、`type` 只认 1–5，其它取值不过滤（v10 `in_array` 判断后才加条件）；不传 `type` 时取 v10 ulog 的
     * 全部五种类型（{@see self::list()} 的默认聚合不含浏览与下载，这里不适用）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function legacyUlogList(User $user, ?int $mid, ?int $type, int $page, int $perPage): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')->where('user_id', $user->id);

        if ($mid !== null && in_array($mid, self::LEGACY_ULOG_MIDS, true)) {
            $builder->where('mid', $mid);
        }
        if ($type !== null && in_array($type, self::LEGACY_ULOG_TYPES, true)) {
            $builder->where('type', $type);
        } else {
            $builder->whereIn('type', self::LEGACY_ULOG_TYPES);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::format(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * v10 `api.php/user/get_ulog`：本人记录，`type`/`mid` 非空才过滤（v10 `!empty()`
     * 判断后 `intval`，不设白名单），不传 `type` 即全部类型。返回原始行（含 `points`、`created_at`），由兼容层拼 v10 形状。
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function legacyApiUlogRows(User $user, int $mid, int $type, int $page, int $perPage, int $rid = 0): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')->where('user_id', $user->id);
        if ($type !== 0) {
            $builder->where('type', $type);
        }
        if ($mid !== 0) {
            $builder->where('mid', $mid);
        }
        // `index.php/user/ajax_ulog` 的 `id`。
        if ($rid !== 0) {
            $builder->where('rid', $rid);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * v10 `api.php/user/del_ulog` 的 `ids`：一条 `DELETE ... IN` 删掉本人名下
     * 命中的全部记录，不逐条走 `delete()`（那条路每次都过限频，批量删除时超额部分会被静默跳过）。
     *
     * @param array<int, int> $ids
     */
    public function legacyDeleteMany(User $user, array $ids, ?int $type = null): int
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $builder = Db::name('user_record')->where('user_id', $user->id)->whereIn('id', $ids);
        if ($type !== null) {
            $builder->where('type', $type);
        }

        return (int) $builder->delete();
    }

    /**
     * `GET /api/user/read-chapters`：按作品返回会员读过的章节与最近阅读位置
     * （v10 `Ulog::readChapterData()` 的原生对应物）。只统计 `type=4` 且
     * `nid>0` 的行，`read_chapters` 去重升序、`last_chapter` 取最近到访。
     *
     * @param array<string, mixed> $query
     *
     * @return array{mid: int, rid: int, sid: int, read_chapters: array<int, int>, read_count: int, last_chapter: int, last_read_at: ?string}
     *
     * @throws ApiException validation_failed
     */
    public function readChapters(User $user, array $query): array
    {
        self::assertNoUnknownKeys($query, self::ALLOWED_READ_CHAPTER_QUERY_KEYS);

        $mid = (int) ($query['mid'] ?? 0);
        $rid = (int) ($query['rid'] ?? 0);
        $sid = (int) ($query['sid'] ?? 0);
        self::assertReadChapterTarget($mid, $rid, $sid);
        $sid = self::readChapterStorageSid($mid, $sid);

        $chapters = $this->readChapterPages($user->id, $mid, $rid, $sid);
        $last     = $this->readChapterLast($user->id, $mid, $rid, $sid);

        return [
            'mid'           => $mid,
            'rid'           => $rid,
            'sid'           => $sid,
            'read_chapters' => $chapters,
            'read_count'    => count($chapters),
            'last_chapter'  => $last['nid'],
            'last_read_at'  => $last['created_at'],
        ];
    }

    /**
     * @throws ApiException validation_failed
     */
    private static function assertReadChapterTarget(int $mid, int $rid, int $sid): void
    {
        if (!in_array($mid, self::READ_CHAPTER_MIDS, true) || $rid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($mid === self::MID_MANGA && $sid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /** v11 文章记录恒存 `sid=0`（v10 存 1），v10 客户端传进来的 1 要折回去。 */
    private static function readChapterStorageSid(int $mid, int $sid): int
    {
        return $mid === self::MID_ART ? 0 : $sid;
    }

    /**
     * 已读章节的查询条件：同一会员 + 同一作品 + 同一线路 + `type=4` + `nid > 0`。
     *
     * @return array<string, mixed>
     */
    private static function readChapterWhere(int $userId, int $mid, int $rid, int $sid): array
    {
        return ['user_id' => $userId, 'mid' => $mid, 'type' => self::TYPE_PLAY, 'rid' => $rid, 'sid' => $sid];
    }

    /**
     * @return array<int, int>
     */
    private function readChapterPages(int $userId, int $mid, int $rid, int $sid): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')->where(self::readChapterWhere($userId, $mid, $rid, $sid))->where('nid', '>', 0);

        $nids = $builder->group('nid')->order('nid', 'asc')->column('nid');

        return array_map('intval', $nids);
    }

    /**
     * @return array{nid: int, created_at: ?string}
     */
    private function readChapterLast(int $userId, int $mid, int $rid, int $sid): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record')->where(self::readChapterWhere($userId, $mid, $rid, $sid))->where('nid', '>', 0);

        $row = $builder->field('nid,created_at')
            ->order('touch', 'desc')->order('created_at', 'desc')->order('id', 'desc')
            ->find();

        if (empty($row)) {
            return ['nid' => 0, 'created_at' => null];
        }

        return ['nid' => (int) $row['nid'], 'created_at' => (string) $row['created_at']];
    }

    /**
     * `DELETE /api/user/records/{id}`：仅能删除当前用户自己的记录。
     *
     * @throws ApiException not_found / too_many_requests
     */
    public function delete(User $user, int $id): void
    {
        $this->assertWriteRateLimit($user->id);

        $deleted = Db::name('user_record')->where(['id' => $id, 'user_id' => $user->id])->delete();

        if ($deleted === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * `DELETE /api/user/records`：按 `type`（必填）+ `mid`（可选）清空。
     *
     * @param array<string, mixed> $query
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function clear(User $user, array $query): void
    {
        $this->assertWriteRateLimit($user->id);

        self::assertNoUnknownKeys($query, self::ALLOWED_CLEAR_QUERY_KEYS);

        if (!array_key_exists('type', $query)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $type = (int) $query['type'];
        if (!in_array($type, array_merge(self::WRITABLE_TYPES, self::READABLE_ONLY_TYPES, self::CLEAR_ONLY_TYPES), true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $where = ['user_id' => $user->id, 'type' => $type];
        if (array_key_exists('mid', $query)) {
            $where['mid'] = (int) $query['mid'];
        }

        Db::name('user_record')->where($where)->delete();
    }

    /**
     * 校验播放历史/续播的目标是否合法，返回归一化后的 `[sid, nid]`。
     *
     * - `mid=1`（视频）：按秒计的进度，不校验 vod 是否存在（与 v10
     *   `Ulog` api 控制器 `saveProgress()` 同一口径——播放进度上报本就
     *   高频且可容错，内容被删除后残留的进度行不影响任何读路径）。
     * - `mid=2`（文章）：`nid` 是页码（`GET /api/arts/{id}/pages/{page}`
     *   同一套 1 起页码），无"线路"概念，`sid` 恒归零；页号越界或文章
     *   不可见统一 404（复用 `ArtPublicService::page()`，与该公开端点
     *   完全同一套可见性判定，不重复实现）。
     * - `mid=12`（漫画）：`sid`/`nid` 对应 `manga_chapter` 表的来源线路
     *   序号/章节序号（均从 1 起，`MangaService` 校验落点同一口径），
     *   不存在统一 404（复用 `MangaPublicService::chapter()`）。
     *
     * @return array{0: int, 1: int} [sid, nid]
     *
     * @throws ApiException validation_failed / not_found
     */
    private function assertPlayTargetValid(int $mid, int $rid, int $sid, int $nid, int $userId): array
    {
        if (!in_array($mid, self::ALLOWED_MID_FOR_PLAY, true) || $sid < 0 || $nid < 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($mid === self::MID_VOD) {
            return [$sid, $nid];
        }

        // `ArtPublicService::page()`/`MangaPublicService::chapter()` 的
        // `$identity` 只影响返回结构里 restricted 内容是否置空（阶段 6A
        // 合并后的新参数，见 `ClientIdentity::resolve()`），不影响本方法
        // 唯一关心的"是否为 null"（页码/章节是否存在）判定；这里已经确定
        // 调用方是登录会员（Controller 层 `UserAuth` 中间件保证），直接按
        // `ClientIdentity::resolve()` 同一格式拼登录态身份串，不需要为此
        // 引入 Request/UserAuthService 依赖。
        $identity = 'u:' . $userId;

        if ($mid === self::MID_ART) {
            if ($nid < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($this->artPublicService->page($rid, $nid, $this->artPublicService->defaultLang(), $identity) === null) {
                throw new ApiException(ErrorCode::NotFound);
            }

            return [0, $nid];
        }

        // mid === self::MID_MANGA
        if ($sid < 1 || $nid < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($this->mangaPublicService->chapter($rid, $sid, $nid, $this->mangaPublicService->defaultLang(), $identity) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return [$sid, $nid];
    }

    /**
     * 微秒序号，用作 `touch` 的基础值（与 v10 `Ulog::recordReadChapter()`
     * 的 `ulog_touch` 同一计算方式：`(int) round(microtime(true) * 1e6)`）。
     */
    private static function touchValue(): int
    {
        return (int) round(microtime(true) * 1_000_000);
    }

    /**
     * @param array<string, mixed> $row `user_record` 原始行（含 DB 内部列）
     *
     * @return array<string, mixed> 对外字段：不暴露 `user_id`/`points`/`touch`
     *                               ——`user_id` 恒为调用者自己，`points`/
     *                               `touch` 是内部记账/排序用途，非契约字段。
     */
    private static function format(array $row): array
    {
        $duration = (int) $row['duration'];
        $position = (int) $row['position'];

        $percent = $duration > 0 ? min(100, intdiv($position * 100, $duration)) : 0;
        // 「已看完」口径（阶段 6 计划「v11 取舍」第 4 条）：duration>0 且
        // position/duration >= 95%。用整数比较 position*100 >= duration*95
        // 而不是先算浮点百分比再比较，避免浮点误差在 94.9%/95.0%/95.1% 这类
        // 边界值上产生误判（与 v10 `Ulog::continueWatchData()` 同一整数算法）。
        $finished = $duration > 0 && $position * 100 >= $duration * 95;

        return [
            'id'         => (int) $row['id'],
            'mid'        => (int) $row['mid'],
            'type'       => (int) $row['type'],
            'rid'        => (int) $row['rid'],
            'sid'        => (int) $row['sid'],
            'nid'        => (int) $row['nid'],
            'position'   => $position,
            'duration'   => $duration,
            'percent'    => $percent,
            'finished'   => $finished,
            'created_at' => (string) $row['created_at'],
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

    /**
     * v10 `api.php/ulog/progress`、`ulog/merge` 的落库（`application/api/controller/Ulog.php:369-414` `saveProgress()`，）：
     * **同一影片同一集只记一条，不区分 `sid`**，换线路时把既有行的 `sid` 改成最后一次使用的线路。v11 的唯一键含 `sid`
     * （原生端点按线路各记一行），所以这里先取出本人该片该集的全部行：有同线路的行就留它，否则留最近一行，其余删掉，
     * 再改写留下的那行；都没有则新增。`$onlyAhead`（merge）：既有进度不比本次靠前时跳过（v10 视为成功）。
     * `duration` 传 0 时不覆盖已记的总时长（v10 `Db::raw('ulog_duration')`）。调用方已按 v10 把 `point` 钳到 `[0, duration]`。
     */
    public function saveLegacyVodProgress(User $user, int $vodId, int $sid, int $nid, int $point, int $duration, bool $onlyAhead): void
    {
        $now   = date('Y-m-d H:i:s');
        $touch = self::touchValue();

        Db::transaction(function () use ($user, $vodId, $sid, $nid, $point, $duration, $onlyAhead, $now, $touch): void {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name('user_record')->lock(true)
                ->where(['user_id' => $user->id, 'mid' => self::MID_VOD, 'type' => self::TYPE_PLAY, 'rid' => $vodId, 'nid' => $nid])
                ->order('created_at', 'desc')->order('id', 'desc')->select()->toArray();

            if ($rows === []) {
                Db::name('user_record')->insert([
                    'user_id' => $user->id, 'mid' => self::MID_VOD, 'type' => self::TYPE_PLAY, 'rid' => $vodId, 'sid' => $sid, 'nid' => $nid,
                    'points'  => 0, 'position' => $point, 'duration' => $duration, 'touch' => $touch, 'created_at' => $now,
                ]);

                return;
            }

            $keep = $rows[0];
            foreach ($rows as $row) {
                if ((int) $row['sid'] === $sid) {
                    $keep = $row;
                    break;
                }
            }
            if ($onlyAhead && $point <= (int) $keep['position']) {
                return;
            }

            $others = array_values(array_filter(array_map(static fn (array $r): int => (int) $r['id'], $rows), static fn (int $id): bool => $id !== (int) $keep['id']));
            if ($others !== []) {
                Db::name('user_record')->whereIn('id', $others)->delete();
            }
            Db::name('user_record')->where('id', (int) $keep['id'])->update([
                'sid'        => $sid,
                'position'   => $point,
                'duration'   => $duration > 0 ? $duration : (int) $keep['duration'],
                'touch'      => max($touch, (int) $keep['touch'] + 1),
                'created_at' => $now,
            ]);
        });
    }

    /**
     * v10 `api.php/ulog/get_progress`（`Ulog.php:90-144`）：本人该片最近一条播放进度；`$nid` 非 null 时只看该集。
     *
     * @return array{sid: int, nid: int, position: int, duration: int, created_at: string}|null
     */
    public function legacyVodProgress(User $user, int $vodId, ?int $nid): ?array
    {
        $query = Db::name('user_record')->where(['user_id' => $user->id, 'mid' => self::MID_VOD, 'type' => self::TYPE_PLAY, 'rid' => $vodId]);
        if ($nid !== null) {
            $query->where('nid', $nid);
        }
        /** @var array<string, mixed>|null $row */
        $row = $query->order('created_at', 'desc')->order('id', 'desc')->field('sid,nid,position,duration,created_at')->find();

        return $row === null ? null : [
            'sid'        => (int) $row['sid'],
            'nid'        => (int) $row['nid'],
            'position'   => (int) $row['position'],
            'duration'   => (int) $row['duration'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * v10 `api.php/ulog/continue_list` 的取数（`application/common/model/Ulog.php:162-194` `continueWatchData()`）：
     * 本人视频播放历史按时间倒序分页；`$hideFinished` 时去掉「已看完」（总时长 > 0 且进度 ≥ 95%）。`total` 按 v10
     * 在过滤影片是否存在**之前**计数，影片已删除的行由调用方跳过（v10 同样只是不输出该行）。
     *
     * @return array{total: int, rows: array<int, array{id: int, rid: int, sid: int, nid: int, position: int, duration: int, created_at: string}>}
     */
    public function legacyContinueList(User $user, int $page, int $limit, bool $hideFinished): array
    {
        $query = Db::name('user_record')->where(['user_id' => $user->id, 'mid' => self::MID_VOD, 'type' => self::TYPE_PLAY]);
        if ($hideFinished) {
            $query->whereRaw('(duration <= 0 OR position * 100 < duration * 95)');
        }

        $total = (clone $query)->count();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('created_at', 'desc')->order('id', 'desc')->limit(($page - 1) * $limit, $limit)
            ->field('id,rid,sid,nid,position,duration,created_at')->select()->toArray();

        return [
            'total' => $total,
            'rows'  => array_map(static fn (array $r): array => [
                'id'         => (int) $r['id'],
                'rid'        => (int) $r['rid'],
                'sid'        => (int) $r['sid'],
                'nid'        => (int) $r['nid'],
                'position'   => (int) $r['position'],
                'duration'   => (int) $r['duration'],
                'created_at' => (string) $r['created_at'],
            ], $rows),
        ];
    }

    /**
     * v10 `api.php/ulog/delete_progress`（`Ulog.php:264-301`）：只删**本人**该片的播放历史（`$nid` 非 null 时只删该集），返回删除行数。
     */
    public function deleteLegacyVodProgress(User $user, int $vodId, ?int $nid): int
    {
        $query = Db::name('user_record')->where(['user_id' => $user->id, 'mid' => self::MID_VOD, 'type' => self::TYPE_PLAY, 'rid' => $vodId]);
        if ($nid !== null) {
            $query->where('nid', $nid);
        }

        return (int) $query->delete();
    }

    /** `user_record.mid` => 内容表名 + 标题列（前端缺口清单处置计划 §3，与本类顶部 `MID_*` 常量同一份枚举）。 */
    private const MID_CONTENT_TABLES = [
        self::MID_VOD     => 'vod',
        self::MID_ART     => 'art',
        self::MID_TOPIC   => 'topic',
        self::MID_ACTOR   => 'actor',
        self::MID_ROLE    => 'role',
        self::MID_WEBSITE => 'website',
        self::MID_MANGA   => 'manga',
    ];

    /** `GET /admin/user-records`、`DELETE /admin/user-records` 允许的查询键。 */
    private const ALLOWED_ADMIN_LIST_QUERY_KEYS = ['mid', 'type', 'user_id', 'from', 'to', 'page', 'per_page'];

    /** 按 `created_at` 筛选的跨度上限，同 `TaskService::LOG_MAX_RANGE_SECONDS`（业务事件记录量级，非 `access_log` 式抽样日志）。 */
    private const ADMIN_LIST_MAX_RANGE_SECONDS = 90 * 86400;

    /**
     * `GET /admin/user-records`（阶段 18「部署编排」计划任务包 18S，前端
     * 缺口 #3）：v10 会员日志 `ulog`（v11 表名 `user_record`）后台只读
     * 列表，**不是** 17E 访问风控日志 `access_log`。`user_record` 全表列
     * + `user_name`（`user` 表）+ 内容标题 `title`（按 `mid`+`rid` 查
     * 对应内容表，查不到给空字符串）。前端清单建议的 `ip`/`ua`/`url`/
     * `referer` 在 v10 `ulog` 与 v11 `user_record` 都不存在，不提供。
     *
     * 标题批量解析：一页内按 `mid` 分组后各发一次 `whereIn()`，查询次数
     * 与本页行数 N 无关（同 `TaskService::adminListLogs()`/
     * `GbookService::resolveUserNames()` 既定写法，禁止逐行查询）。
     *
     * @param array<string, mixed> $query 已经过 `AdminUserRecordsListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed（`from`/`to` 未成对出现，或区间超过 90 天）
     */
    public function adminList(array $query): array
    {
        self::assertNoUnknownKeys($query, self::ALLOWED_ADMIN_LIST_QUERY_KEYS);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('user_record');

        if (array_key_exists('mid', $query)) {
            $builder->where('mid', (int) $query['mid']);
        }
        if (array_key_exists('type', $query)) {
            $builder->where('type', (int) $query['type']);
        }
        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }

        $hasFrom = array_key_exists('from', $query) && (string) $query['from'] !== '';
        $hasTo   = array_key_exists('to', $query)   && (string) $query['to']   !== '';

        if ($hasFrom xor $hasTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasFrom && $hasTo) {
            $fromTs = strtotime((string) $query['from']);
            $toTs   = strtotime((string) $query['to']);
            if ($fromTs === false || $toTs === false || $toTs < $fromTs || ($toTs - $fromTs) > self::ADMIN_LIST_MAX_RANGE_SECONDS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $builder->whereBetween('created_at', [(string) $query['from'], (string) $query['to']]);
        }

        $total = (clone $builder)->count();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $userIds   = array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
        $userNames = self::resolveUserNames($userIds);
        $titles    = self::resolveTitles($rows);

        return [
            'items'    => array_map(static fn (array $row): array => self::adminFormat($row, $userNames, $titles), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `DELETE /admin/user-records`（阶段 18「部署编排」计划任务包 18S，
     * 前端缺口 #3）：`{ids: int[]}`，形状校验（必填/去重/上限 1000）在
     * `UserRecordIdsValidate`，写审计由 `AdminAuditLogger` 自动记录。
     * **不提供 `{all: true}`**（阶段 18 计划「范围外」一节）。删除即
     * 删掉会员的收藏/观看历史/评分/想看记录，允许删，不做额外拦截
     * （计划原文）。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际删除的行数
     */
    public function adminDelete(array $ids): int
    {
        $ids = array_values(array_unique($ids));

        return (int) Db::name('user_record')->whereIn('id', $ids)->delete();
    }

    /**
     * @param array<int, int> $userIds
     *
     * @return array<int, string> user_id => 展示昵称
     */
    private static function resolveUserNames(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('user')->whereIn('id', $userIds)->field(['id', 'name', 'nick_name'])->select()->toArray();

        $names = [];
        foreach ($rows as $row) {
            $nickName                = (string) ($row['nick_name'] ?? '');
            $names[(int) $row['id']] = $nickName !== '' ? $nickName : (string) $row['name'];
        }

        return $names;
    }

    /**
     * 一页内按 `mid` 分组后各发一次 `whereIn('id', rid 列表)`，查询次数
     * 与本页行数、命中的 `mid` 种类数无关（`mid` 种类数上限是 v11 已知的
     * 7 个内容模块，是有界常量，不随数据量增长）。
     *
     * @param array<int, array<string, mixed>> $rows `user_record` 原始行
     *
     * @return array<string, string> "{mid}:{rid}" => 标题，查不到的键不出现
     */
    private static function resolveTitles(array $rows): array
    {
        $ridsByMid = [];
        foreach ($rows as $row) {
            $mid = (int) $row['mid'];
            $rid = (int) $row['rid'];
            if (!array_key_exists($mid, self::MID_CONTENT_TABLES) || $rid <= 0) {
                continue;
            }
            $ridsByMid[$mid][$rid] = true;
        }

        $titles = [];
        foreach ($ridsByMid as $mid => $ridSet) {
            $table = self::MID_CONTENT_TABLES[$mid];
            /** @var array<int, array<string, mixed>> $contentRows */
            $contentRows = Db::name($table)->whereIn('id', array_keys($ridSet))->field(['id', 'name'])->select()->toArray();
            foreach ($contentRows as $contentRow) {
                $titles[$mid . ':' . (int) $contentRow['id']] = (string) $contentRow['name'];
            }
        }

        return $titles;
    }

    /**
     * @param array<string, mixed> $row       `user_record` 原始行
     * @param array<int, string>   $userNames user_id => 展示昵称
     * @param array<string, string> $titles   "{mid}:{rid}" => 标题
     *
     * @return array<string, mixed> 表内全部列 + `user_name` + `title`
     */
    private static function adminFormat(array $row, array $userNames, array $titles): array
    {
        $userId = (int) $row['user_id'];
        $mid    = (int) $row['mid'];
        $rid    = (int) $row['rid'];

        return [
            'id'         => (int) $row['id'],
            'user_id'    => $userId,
            'user_name'  => $userNames[$userId] ?? '',
            'mid'        => $mid,
            'type'       => (int) $row['type'],
            'rid'        => $rid,
            'title'      => $titles[$mid . ':' . $rid] ?? '',
            'sid'        => (int) $row['sid'],
            'nid'        => (int) $row['nid'],
            'points'     => (int) $row['points'],
            'position'   => (int) $row['position'],
            'duration'   => (int) $row['duration'],
            'touch'      => (int) $row['touch'],
            'created_at' => $row['created_at'] !== null ? (string) $row['created_at'] : null,
        ];
    }
}
