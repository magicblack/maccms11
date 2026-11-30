<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\util\CacheKey;
use app\common\util\DeadlockRetry;
use InvalidArgumentException;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;

/**
 * 影片/文章/漫画/演员/角色/专题/网址导航顶踩与评分（阶段 6C「顶踩与评分」
 * 计划新增 `vod`/`art`/`manga`；阶段 9 任务包 9B「评论」新增 `comment`
 * （仅顶踩，无评分）；阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」
 * 新增 `topic`/`actor`/`role`/`website`）。
 *
 * **默认行为照 v10（任务包 P1「可见性与投票累加照 v10」，作者 2026-09-30
 * 裁定：目标是 v10 能升级到 v11，业务结果不同的一律改回 v10）**：v10
 * `Ajax::digg()`/`score()`、`api/Vod|Art::digg()/update_score()`、
 * `api/Comment::digg()` 全程不判断登录，顶踩/评分是**累加**计数（顶 `up+1`、
 * 踩 `down+1`、评分 `score_num+1` 且 `score_all+分值`），唯一的防重复是一枚
 * 30 秒过期的 Cookie，键为「内容 + 动作」（不含方向：30 秒内先顶后踩同样
 * 被挡），30 秒后同一浏览器可再次累加。v11 无状态，把这枚 Cookie 换成
 * Valkey 里的 30 秒窗口键（身份 = 登录用户或来源 IP 桶，即调用方传入的
 * `$identity`；键含内容类型、内容 id、动作 digg|score），命中即抛
 * `too_many_requests`（兼容层回成 v10 的 `1002 您已参与过了！`）。v10 的
 * `where` 只有主键，**不检查内容 `status`**，只有 Vod/Art/Manga 的
 * `infoData()` 会经 `RecycleBinTrait::mergeRecycleWhere()` 默认排除回收站
 * （`*_recycle_time > 0`），所以未审核内容照常计票；v11 对应 `recycled_at`
 * 非空（`topic`/`actor`/`role`/`website` 在 v10 没有回收站，v11 的
 * `recycled_at` 等价于 v10 的物理删除，同样排除）。评论目标不存在时 v10
 * `setInc` 是空操作、回显默认值 0，不报错，这里同样静默返回零增量。
 * 计数仍走 `CounterBuffer` 异步批量落库（架构强制，见 `conventions.md`
 * 第 7 节），回显值由调用方按「落库快照 + 本次增量」现算。评分值照 v10 接受
 * 任意正整数（任务包 PS D6，见 {@see score()}），`vote.unique_voter` 打开时仍限 1-10。
 *
 * **v11 早先自加的更严格口径改为可选配置，默认关闭**（`config.vote`）：
 * - `vote.unique_voter`：一身份一票、改票替换（下文「去重策略」一节），
 *   开启后不再套用 30 秒窗口（已有更强的去重）。
 * - `vote.rate_limit`：同一身份对同一内容的同一类动作 5 分钟最多 20 次。
 *
 * 以下「去重策略」「改票语义」「并发安全」各节描述的是 `vote.unique_voter`
 * 开启时的路径。
 *
 * 作者硬性裁定（阶段 6 总计划「作者裁定」第 3 条 + user_record 列注释修正
 * 批次「遗留」第 1 条）：不新增列，`user_record.type=6`（顶踩）时
 * `points` 编码 `0=踩 1=顶`；`type=7`（评分）时 `points` 就是评分分值
 * （1-10 整数）。读写 `points` 前必须先判 `type`——本类的 `digg()`/`score()`
 * 各自只处理自己的 `type`，从不用同一段代码同时解释两种含义。
 *
 * 去重策略（阶段 6 总计划 v11 取舍第 3 条）：
 * - **登录会员**：去重状态就是 `user_record` 本身（`uk_user_obj` 唯一键
 *   `[user_id,mid,type,rid,sid,nid]`，`sid=nid=0`），一人一票，**同步**写
 *   （conventions.md 第 7 节「一人一票」不进异步缓冲）。
 * - **游客**：没有可持久化的身份，写 `user_record`（`user_id=0`）会让所有
 *   游客共享同一行、互相覆盖，因此改用 Valkey 键（`ClientIdentity` 算出的
 *   `ip:<bucket>` 身份 + 内容），TTL 24 小时，同样存"上一次提交的值"而不是
 *   一个布尔标记，从而在游客改票时也能算出正确的增量。
 *
 * 无论哪条路径，"是否已经投过票/评过分"的判定都以**上一次存的值是否为
 * `null`**（从未投票）为准，不能用 PHP 的 falsy 判断（`points=0` 表示
 * "投过、投的是踩"，不是"没投过"——这正是要求里"踩=0 不被当成未设置"那条
 * 硬性测试要挡住的坑）。
 *
 * 真正的计数变化（`vod`/`art`/`manga` 表的 `up`/`down`/`score_all`/
 * `score_num`/`score`）走异步缓冲（`conventions.md` 第 7 节「点赞/踩数、
 * 评分聚合」属可容错类）：`CounterBuffer::incr()` 写 Valkey，由
 * `php think buffer:flush <name>` 批量落库，具体累加与 `score` 重算在
 * `app\common\buffer\flusher\ContentDiggFlusher`/`ContentScoreFlusher`。
 *
 * 改票语义：顶改踩（或反之）——旧方向 -1、新方向 +1，两笔増量在同一次请求
 * 内一起写入缓冲；改评分——`score_all` 增量为"新分-旧分"，`score_num`
 * 增量恒为 0（人次不因改评分重复计入）。同一票/同一分值重复提交是纯
 * 幂等操作：不改 `user_record`/Valkey 状态、不写缓冲、直接返回。
 *
 * **并发安全（独立审核 P1，2026-09-13 修复）**：早期实现是「先读旧值→
 * 判断→再写新值」两步分离，两个并发请求（同一会员/同一游客身份，先后
 * 提交不同方向）都可能在对方写入前完成读取，各自算出的增量都把对方的
 * 存在当成"从未投票"，flush 后出现 `up`/`down` 同时 +1 的幽灵计数（或
 * 同方向双击/客户端重试各自被记一次，多算 +1）。现改为**原子读旧写新**：
 * - **会员**：`swapMemberVote()` 用 `DeadlockRetry::run()` 包住
 *   `Db::transaction()`：先 `INSERT IGNORE` 一行哨兵值占位（保证行一定
 *   存在，`points` 用 `65535`——`smallint unsigned` 的上限，顶踩合法值只有
 *   `0/1`、评分只有 `1-10`，取不到这个值，从不与真实值混淆），再
 *   `SELECT ... FOR UPDATE` 在同一事务内锁住这一行读旧值（哨兵值视为
 *   "从未投票"），最后在锁内直接写真实新值再提交——全程持有行锁，
 *   第二个并发请求的 `SELECT ... FOR UPDATE` 会阻塞到第一个事务提交为止，
 *   读到的必然是第一个已提交的真实值，不会是哨兵（哨兵只在插入它的那个
 *   事务提交前存在，提交前必定已被同一事务内的真实值覆盖）。首次插入的
 *   唯一键竞争交给 `DeadlockRetry`（同 `ConfigService::update()`/
 *   `TagService` 既有先例）兜底 1213/40001。
 * - **游客**：`atomicGuestSwap()` 用一段 Lua 脚本在 Valkey 里原子完成
 *   "读旧值→若与新值不同则写新值并刷新 24 小时 TTL"，Redis/Valkey 单线程
 *   执行 `EVAL` 保证同一时刻只有一个请求的脚本在跑，天然无 TOCTOU 缺口。
 *
 * `digg()`/`score()` 都只在这一次原子操作返回后才知道旧值，据此计算的
 * 缓冲增量与最终落库的 `user_record`/Valkey 状态在因果上是同一次操作
 * 产生的结果，不再有"读的时候是一个值、写的时候基于另一个值"的窗口。
 */
final class ContentVoteService
{
    private const CACHE_TTL = 300;

    /** 游客去重状态 TTL：24 小时（阶段 6 总计划 v11 取舍第 3 条）。 */
    private const GUEST_TTL = 86400;

    /** v10 顶踩/评分 Cookie 的有效期（`cookie($cookie, 't', 30)`）。 */
    private const WINDOW_TTL = 30;

    /**
     * 写入限流（`vote.rate_limit` 开启时才生效）：同一身份对同一内容的同一类动作（顶踩或评分各自计数），
     * 5 分钟内最多 20 次——参照 `PasswordUnlockService` 的固定窗口写法，
     * 阈值比密码校验（10 次）宽，因为顶踩/评分是低敏感度的正常交互，只
     * 防脚本化高频改票/改分，不误伤"手滑改了几次主意"的正常用户
     * （本类新引入的机制，无 v10 先例，实现者提案）。
     */
    private const ATTEMPT_WINDOW = 300;
    private const ATTEMPT_MAX    = 20;

    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /**
     * user_record.mid（阶段 6 总计划「背景」表），与 `MeiliMid`/
     * `SearchService::MID_MAP` 共用同一份全站编号。`comment` 是阶段 9
     * 任务包 9B「评论」新增：评论顶踩的目标是评论本身，不是任何内容模块，
     * `mid=13` 是专门为它开辟的去重占位值（不与任何真实内容模块编号冲突，
     * 见迁移 `20260916000001_add_comment_vote_mid`），只在本类内部使用，
     * 不对外暴露为业务枚举。`topic`/`actor`/`role`/`website` 四类是阶段
     * 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」新增。
     */
    private const MID = [
        'vod'     => 1, 'art' => 2, 'topic' => 3, 'actor' => 8, 'role' => 9,
        'website' => 11, 'manga' => 12, 'comment' => 13,
    ];

    /** user_record.type：6=顶踩 7=评分（作者裁定）。 */
    private const TYPE_DIGG  = 6;
    private const TYPE_SCORE = 7;

    /** @var array<int, string> */
    private const ALLOWED_CONTENT_TYPES = [
        'vod', 'art', 'manga', 'comment', 'topic', 'actor', 'role', 'website',
    ];

    /**
     * 各内容类型「能被投票」判定读取的列（v10 口径：只排除回收站，不看审核
     * `status`，见类文档）。`comment` 表没有 `recycled_at`（评论没有回收站，
     * 只判存在）；`vod`/`art`/`manga` 对应 v10 `*_recycle_time`，
     * `topic`/`actor`/`role`/`website` 的 `recycled_at` 列由迁移
     * `20260912000001_add_recycled_at_to_actor_role`/
     * `20260912000002_add_recycled_at_to_topic_website` 补齐。
     *
     * @var array<string, array<int, string>>
     */
    private const VISIBILITY_COLUMNS = [
        'vod'     => ['id', 'recycled_at'],
        'art'     => ['id', 'recycled_at'],
        'manga'   => ['id', 'recycled_at'],
        'comment' => ['id'],
        'topic'   => ['id', 'recycled_at'],
        'actor'   => ['id', 'recycled_at'],
        'role'    => ['id', 'recycled_at'],
        'website' => ['id', 'recycled_at'],
    ];

    /**
     * 会员路径原子读旧写新用的哨兵值：`user_record.points` 是
     * `smallint unsigned`（见迁移 `20260913000001_fix_user_record_type_points_comments`），
     * 上限 65535，顶踩合法值只有 `0/1`、评分只有 `1-10`，取不到这个值，
     * 用来标记"这一行是本次操作刚占位插入的，还没有真实投票"。
     */
    private const NEVER_VOTED_SENTINEL = 65535;

    /** `SET key NX EX ttl`：抢到返回 1，窗口已存在返回 0。 */
    private const WINDOW_LUA = <<<'LUA'
        if redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[1]) then
            return 1
        end
        return 0
        LUA;

    private const GUEST_SWAP_LUA = <<<'LUA'
        local old = redis.call('GET', KEYS[1])
        if old == ARGV[1] then
            return old
        end
        redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[2])
        return old
        LUA;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly CacheKey $cacheKey,
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 返回本次实际写入缓冲的增量（供兼容层按真实结果回显计数）。默认（v10）
     * 路径：每次成功提交 `+1`（顶 `up+1`、踩 `down+1`）；评论目标不存在时
     * 静默返回零增量（v10 `setInc` 空操作）。`vote.unique_voter` 开启时：首次
     * 投票 `+1`，改票旧方向 `-1`、新方向 `+1`，同方向重复提交两者皆 `0`。
     *
     * `$windowSeconds`：v10 去重 Cookie 的秒数，缺省 30（`api.php` 与原生端点）；`index.php/comment/digg` 传
     * `comment.timespan`（v10 `index\Comment::digg()`，）。
     *
     * @return array{up: int, down: int}
     *
     * @throws ApiException not_found / validation_failed / too_many_requests
     */
    public function digg(string $contentType, int $id, string $direction, ?User $user, string $identity, ?int $windowSeconds = null): array
    {
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $mid = $this->midFor($contentType);
        $this->assertRateLimit('digg', $contentType, $id, $identity);

        $unique = $this->uniqueVoter();
        if (!$unique) {
            // v10：先查 Cookie（1002），再累加，最后才回读内容行（查不到再报 1002）。
            $this->acquireWindow('digg', $contentType, $id, $identity, $windowSeconds ?? self::WINDOW_TTL);
        }

        $delta = ['up' => 0, 'down' => 0];

        if (!$this->isVisible($contentType, $id)) {
            if ($contentType === 'comment') {
                return $delta;
            }

            throw new ApiException(ErrorCode::NotFound);
        }

        $bufferName = $contentType . '_digg';
        $member     = (string) $id;
        $newField   = $direction;

        if (!$unique) {
            $this->counterBuffer->incr($bufferName, $member, $newField, 1);
            ++$delta[$newField];

            return $delta;
        }

        $newValue = $direction === 'up' ? 1 : 0;
        $oldValue = $this->swapVote($mid, self::TYPE_DIGG, $id, $user, $identity, $newValue);

        if ($oldValue === $newValue) {
            // 幂等：同方向重复提交（含并发重复请求）不产生任何变化——
            // swapVote() 已经原子地判断过，这里的 return 只是不再写缓冲。
            return $delta;
        }

        if ($oldValue !== null) {
            $oldField = $oldValue === 1 ? 'up' : 'down';
            $this->counterBuffer->incr($bufferName, $member, $oldField, -1);
            --$delta[$oldField];
        }
        $this->counterBuffer->incr($bufferName, $member, $newField, 1);
        ++$delta[$newField];

        return $delta;
    }

    /**
     * 详情回显：现查库表快照 + 尚未 flush 的缓冲增量。
     * `VodPublicService::cachedDetail()` 会把 `up`/`down` 冻进 300s 缓存，
     * 不能拿缓存里的数字直接展示，否则点赞成功刷新页面会退回旧值。
     *
     * @return array{up: int, down: int}
     */
    public function displayedDigg(string $contentType, int $id): array
    {
        if (!isset(self::MID[$contentType])) {
            throw new InvalidArgumentException("未知内容类型：{$contentType}");
        }

        $row        = Db::name($contentType)->where('id', $id)->field(['up', 'down'])->find();
        $bufferName = $contentType . '_digg';

        return [
            'up'   => max(0, (int) ($row['up'] ?? 0) + $this->counterBuffer->peek($bufferName, (string) $id, 'up')),
            'down' => max(0, (int) ($row['down'] ?? 0) + $this->counterBuffer->peek($bufferName, (string) $id, 'down')),
        ];
    }

    /**
     * 批量版 {@see displayedDigg()}：一次查库取快照，逐 id 叠加未 flush 的缓冲增量。
     *
     * @param list<int> $ids
     *
     * @return array<int, array{up: int, down: int}>
     */
    public function displayedDiggMany(string $contentType, array $ids): array
    {
        if (!isset(self::MID[$contentType])) {
            throw new InvalidArgumentException("未知内容类型：{$contentType}");
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $snapshot = [];
        foreach (Db::name($contentType)->whereIn('id', $ids)->field(['id', 'up', 'down'])->select()->toArray() as $row) {
            $snapshot[(int) $row['id']] = ['up' => (int) $row['up'], 'down' => (int) $row['down']];
        }

        $bufferName = $contentType . '_digg';
        $out        = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'up'   => max(0, ($snapshot[$id]['up'] ?? 0) + $this->counterBuffer->peek($bufferName, (string) $id, 'up')),
                'down' => max(0, ($snapshot[$id]['down'] ?? 0) + $this->counterBuffer->peek($bufferName, (string) $id, 'down')),
            ];
        }

        return $out;
    }

    /**
     * 返回本次实际写入缓冲的增量（同 {@see digg()}）。默认（v10）路径：
     * 每次成功提交 `score_all=+分值, score_num=+1`。`vote.unique_voter` 开启
     * 时：首次评分同上，改分 `score_all=新-旧, score_num=0`，同分重复提交
     * 两者皆 `0`。
     *
     * @return array{score_all: int, score_num: int}
     *
     * @throws ApiException not_found / validation_failed / too_many_requests
     */
    public function score(string $contentType, int $id, int $scoreValue, ?User $user, string $identity): array
    {
        // 任务包 PS D6：默认照 v10 接受任意正整数（`api\Vod::update_score()`:761 只判 `$score > 0`）；
        // 上限 16777215 是 `score_all`（mediumint unsigned）的物理上限。可选的 `vote.unique_voter`
        // 打开后评分值要写进 `user_record.points`（smallint，哨兵 65535），仍限 1-10。
        $max = $this->uniqueVoter() ? 10 : 16777215;
        if ($scoreValue < 1 || $scoreValue > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $mid = $this->midFor($contentType);
        $this->assertRateLimit('score', $contentType, $id, $identity);

        // v10 `score()`：先回读内容行（查不到 1002），再查 Cookie（1002），最后累加。
        if (!$this->isVisible($contentType, $id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $bufferName = $contentType . '_score';
        $member     = (string) $id;

        if (!$this->uniqueVoter()) {
            $this->acquireWindow('score', $contentType, $id, $identity);
            $this->counterBuffer->incr($bufferName, $member, 'score_all', $scoreValue);
            $this->counterBuffer->incr($bufferName, $member, 'score_num', 1);

            return ['score_all' => $scoreValue, 'score_num' => 1];
        }

        $oldValue = $this->swapVote($mid, self::TYPE_SCORE, $id, $user, $identity, $scoreValue);

        if ($oldValue === $scoreValue) {
            return ['score_all' => 0, 'score_num' => 0];
        }

        $delta = $scoreValue - ($oldValue ?? 0);

        $this->counterBuffer->incr($bufferName, $member, 'score_all', $delta);
        if ($oldValue === null) {
            $this->counterBuffer->incr($bufferName, $member, 'score_num', 1);
        }

        return ['score_all' => $delta, 'score_num' => $oldValue === null ? 1 : 0];
    }

    /**
     * 仅检查、不占用 30 秒窗口：兼容层对 v10 里「`type` 非空但既不是 up 也
     * 不是 down」的请求（v10 先查 Cookie、命中即 1002，未命中则什么都不做）
     * 用它复刻同一个 1002。`vote.unique_voter` 开启时窗口不适用。
     *
     * @throws ApiException too_many_requests
     */
    public function assertWindowOpen(string $action, string $contentType, int $id, string $identity): void
    {
        if ($this->uniqueVoter()) {
            return;
        }

        $key = $this->windowKey($action, $contentType, $id, $identity);
        try {
            $exists = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->exists($this->store()->getCacheKey($key)));
            if (!is_int($exists)) {
                throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
            }
            if ($exists > 0) {
                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $this->ttl($key, self::WINDOW_TTL))]);
            }
        } catch (RedisException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 原子地把"上一次的值"换成 `$newValue`，返回换之前的值（`null`=从未
     * 投过/评过分）——调用方必须用 `=== null` 判断"未投过"，不能用 falsy
     * （`0` 是合法的"踩"）。若旧值与新值相同（幂等重复提交，含并发重复
     * 请求），底层不做任何写入，原样返回旧值供调用方判断跳过缓冲写入。
     */
    private function swapVote(int $mid, int $type, int $id, ?User $user, string $identity, int $newValue): ?int
    {
        if ($user !== null) {
            return $this->swapMemberVote($user->id, $mid, $type, $id, $newValue);
        }

        return $this->atomicGuestSwap($this->guestKey($mid, $type, $id, $identity), $newValue);
    }

    /**
     * 会员路径：`DeadlockRetry::run()` 包住整个事务（同 `ConfigService::update()`/
     * `TagService` 既有先例，兜底并发首次插入 `uk_user_obj` 可能触发的
     * 1213/40001）。事务内先 `INSERT IGNORE` 占位保证行存在，再
     * `SELECT ... FOR UPDATE` 锁住这一行读旧值，最后在同一把锁内写真实新值
     * 再提交——见类文档"并发安全"一节。
     */
    private function swapMemberVote(int $userId, int $mid, int $type, int $rid, int $newValue): ?int
    {
        return DeadlockRetry::run(function () use ($userId, $mid, $type, $rid, $newValue): ?int {
            return Db::transaction(function () use ($userId, $mid, $type, $rid, $newValue): ?int {
                $where = ['user_id' => $userId, 'mid' => $mid, 'type' => $type, 'rid' => $rid, 'sid' => 0, 'nid' => 0];

                /** @var \think\db\PDOConnection $connection */
                $connection = Db::connect();
                $connection->execute(
                    <<<'SQL'
                        INSERT IGNORE INTO `user_record`
                            (`user_id`, `mid`, `type`, `rid`, `sid`, `nid`, `points`, `created_at`)
                        VALUES
                            (:user_id, :mid, :type, :rid, 0, 0, :sentinel, :created_at)
                        SQL,
                    [
                        'user_id'    => $userId,
                        'mid'        => $mid,
                        'type'       => $type,
                        'rid'        => $rid,
                        'sentinel'   => self::NEVER_VOTED_SENTINEL,
                        'created_at' => date('Y-m-d H:i:s'),
                    ],
                );

                /** @var \think\db\Query $query */
                $query   = Db::name('user_record');
                $current = (int) $query->where($where)->lock(true)->value('points');

                $oldValue = $current === self::NEVER_VOTED_SENTINEL ? null : $current;

                if ($oldValue === $newValue) {
                    return $oldValue;
                }

                Db::name('user_record')->where($where)->update([
                    'points'     => $newValue,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);

                return $oldValue;
            });
        });
    }

    /**
     * 游客路径：Lua 脚本在 Valkey 里原子完成"读旧值→若不同则写新值并刷新
     * TTL"，返回旧值（`null`=键不存在/从未投过）。Redis/Valkey 单线程执行
     * `EVAL`，同一时刻只有一个请求的脚本在跑，天然无 TOCTOU 缺口。
     */
    private function atomicGuestSwap(string $key, int $newValue): ?int
    {
        $prefixedKey = $this->store()->getCacheKey($key);

        try {
            $old = RawRedis::run($this->store(), function (\Redis $redis) use ($prefixedKey, $newValue): string|false {
                $redis->clearLastError();
                $value = $redis->eval(
                    self::GUEST_SWAP_LUA,
                    [$prefixedKey, (string) $newValue, (string) self::GUEST_TTL],
                    1,
                );
                if ($redis->getLastError() !== null || ($value !== false && !is_string($value))) {
                    throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
                }

                return $value;
            });
        } catch (RedisException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        return $old === false ? null : (int) $old;
    }

    private function guestKey(int $mid, int $type, int $id, string $identity): string
    {
        return 'vote:' . $mid . ':' . $type . ':' . $id . ':' . $identity;
    }

    private function assertRateLimit(string $action, string $contentType, int $id, string $identity): void
    {
        if (!$this->voteFlag('rate_limit')) {
            return;
        }

        $key   = 'voteattempt:' . $action . ':' . $contentType . ':' . $id . ':' . $identity;
        $count = $this->incrementFixedWindow($key, self::ATTEMPT_WINDOW);

        if ($count > self::ATTEMPT_MAX) {
            $retryAfter = $this->ttl($key);

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
        }
    }

    private function uniqueVoter(): bool
    {
        return $this->voteFlag('unique_voter');
    }

    private function voteFlag(string $name): bool
    {
        $cfg = $this->configService->get('vote');

        return (bool) ($cfg[$name] ?? false);
    }

    private function windowKey(string $action, string $contentType, int $id, string $identity): string
    {
        return 'votewin:' . $action . ':' . $contentType . ':' . $id . ':' . $identity;
    }

    /**
     * v10 的 30 秒 Cookie 在无状态架构下的等价物：`SET key NX EX 30`。抢到
     * 才放行；已存在即 `too_many_requests`（`Retry-After` = 剩余秒数）。
     * Valkey 不可用时同限流计数一样 fail-closed。
     *
     * @throws ApiException too_many_requests
     */
    private function acquireWindow(string $action, string $contentType, int $id, string $identity, int $ttl = self::WINDOW_TTL): void
    {
        $key   = $this->windowKey($action, $contentType, $id, $identity);
        $store = $this->store();

        try {
            $acquired = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::WINDOW_LUA, [$store->getCacheKey($key), (string) $ttl], 1));
            if ($acquired === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $ttl]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $ttl]);
        }

        if ($acquired !== 1) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $this->ttl($key, $ttl))]);
        }
    }

    private function isVisible(string $contentType, int $id): bool
    {
        $key   = $this->cacheKey->make($contentType, '_', 'vote-visible:' . $id);
        $store = $this->store();
        try {
            $cached = RawRedis::run($store, function (\Redis $redis) use ($store, $key): mixed {
                $redis->clearLastError();
                $value = $store->get($key);
                if ($redis->getLastError() !== null) {
                    throw new RedisCommandException('投票可见性缓存读取失败');
                }

                return $value;
            });
            if ($cached !== null) {
                return (bool) $cached;
            }

        } catch (RedisException|RedisCommandException $exception) {
            Log::warning('投票可见性缓存读取失败，直接查库：' . $exception->getMessage());
        }

        $columns = self::VISIBILITY_COLUMNS[$contentType];
        $row     = Db::name($contentType)->where('id', $id)->field($columns)->find();
        $visible = $row !== null && (!in_array('recycled_at', $columns, true) || $row['recycled_at'] === null);

        try {
            RawRedis::run($store, function (\Redis $redis) use ($store, $key, $visible): void {
                $redis->clearLastError();
                if (!$store->set($key, $visible, self::CACHE_TTL) || $redis->getLastError() !== null) {
                    throw new RedisCommandException('投票可见性缓存写入失败');
                }
            });

        } catch (RedisException|RedisCommandException $exception) {
            Log::warning('投票可见性缓存写入失败，放弃回写：' . $exception->getMessage());
        }

        return $visible;
    }

    private function midFor(string $contentType): int
    {
        if (!in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new InvalidArgumentException("不支持的内容类型：{$contentType}");
        }

        return self::MID[$contentType];
    }

    /**
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 顶踩/评分写入限流在 Valkey 挂起时判定为"已超限"，返回既有 429，不再
     * 让 `RedisException` 冒泡成 500。先查请求内短路标记
     * （`TimeoutAwareRedis::isUnavailableThisRequest()`），命中就不再触碰
     * socket 直接判定超限；否则真正尝试一次，命令级失败同样判定超限。
     * **不影响 `atomicGuestSwap()`**（游客投票的原子读旧写新，不是限流，
     * Valkey 故障时仍是未捕获异常 → 500，范围外，见交付报告）。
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
            sprintf('ContentVoteService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    private function ttl(string $key, int $fallback = self::ATTEMPT_WINDOW): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $ttl         = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($prefixedKey));

        return is_int($ttl) && $ttl > 0 ? $ttl : $fallback;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
