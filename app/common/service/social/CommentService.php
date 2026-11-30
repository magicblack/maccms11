<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\captcha\CaptchaService;
use app\common\service\ConfigService;
use app\common\service\ContentVoteService;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\service\task\TaskProgressService;
use app\common\service\UrlRuleService;
use app\common\service\user\LegacyUserPortrait;
use app\common\service\UserAccessLogWriter;
use app\common\util\BatchDeleteTarget;
use app\common\util\ClientIp;
use app\common\util\FormatCharGuard;
use app\common\util\GbookText;
use think\facade\Db;
use Throwable;

/**
 * 评论（阶段 9「互动与社交」计划任务包 9B）：前台提交/列表（含楼中楼）/
 * 顶踩/举报，后台列表/审核/屏蔽/删除的业务逻辑全部在本类，
 * `app\api\controller\Comment`/`app\admin\controller\Comment` 只做
 * 「入参校验 → 调用本类 → 出参」。
 *
 * **存储口径照 v10（任务包 PS D38，作者 2026-09-30 裁定；此前「v11 取舍第 6 条」的
 * 「存原文、出站靠 JSON 转义」作废）**：v10 `index\Comment::saveData()`（:95）与
 * `api\Comment::submit()`（:157）写入前 `htmlentities(mac_filter_words(content))`，昵称
 * `htmlentities(trim(name))`，`common\model\Comment::saveData()`（:228-238）再对
 * `comment_name`/`comment_content` 过 `mac_filter_xss()`；读出时 `listData()`（:47,56）与
 * `api\Comment::commentRowForApi()`（:114）对内容调 `mac_restore_htmlfilter()`。v11 共用
 * {@see GbookText}（同留言板，第 7 项）：`content`/游客 `name` 入库为「二次转义」形态，
 * 读出 `content` 经 restore 还原一层（结果是「HTML 实体转义后的文本」，前端不得再当纯
 * 文本转义、也不得当 HTML 之外的东西渲染），`name` 不还原（同 v10）。`[em:N]` 表情码转
 * `<img>` 是 v10 输出层（`mac_em_replace`）的事，旧入口 `api.php` 输出时做，见
 * `LegacyCommentApiService`。转义会使文本变长，按转义后的长度对照列宽（`content` 1000、
 * `name` 60），超出 422。
 *
 * **楼中楼结构**（本类实现者裁定，见交付报告「设计取舍」）：只做两层——
 * 顶层评论（`pid=0`）与它的回复（`pid>0` 指向某条顶层评论）。`GET
 * /api/comments` 返回分页后的顶层评论，每条**内嵌全部**可见回复（不对
 * 回复单独分页），选择理由：多数内容的单条评论下回复数量有限，一次性
 * 返回避免"先看列表、再逐条评论各发一次请求拉回复"的往返开销；已知限制
 * （回复数很大的单条评论会让该页响应体变大）见交付报告，留待后续视实际
 * 数据分布再决定是否拆分独立分页端点。不允许对回复再回复
 * （`pid` 必须指向一条 `pid=0` 的顶层评论），对应 `comment_parent_invalid`。
 *
 * **回复计数**（v10 事实第 3 条 + v11 取舍第 2/8/9 条）：`up`/`down`/
 * `reply_count`/`report` 均为可容错计数，走 `CounterBuffer` 异步批量落库，
 * 不在请求内直接 `UPDATE`。`reply_count` 只在回复"当下即可见"
 * （提交时 `audit=0`，或提交时待审、之后被后台审核通过）时才累加。
 *
 * **站内通知接线**（阶段 10「通知体系」计划任务包 10A）：`create()` 里
 * 回复当下即可见（同 `reply_count` 累加同一判定）且父评论作者是登录会员、
 * 且不是自己回复自己时，调用 `NotifyService::send()` 发 `comment.reply`；
 * 若回复提交时待审（`audit=true`），同一条 `comment.reply` 改到 `audit()`
 * 里"这一批中 `pid>0` 的行审核通过"那一刻发出（同 `reply_count` 累加
 * 同一判定：待审回复要到审核通过才第一次"当下即可见"）。`audit()` 批量
 * 通过后还会给每条评论的登录会员作者发 `comment.approved`。均只调用
 * `NotifyService` 这一个入口，不直接写 `notify` 表。
 */
final class CommentService
{
    /** `comment.mid` 列注释（迁移 `20260910000011`）：评论可挂载的模块全集。 */
    private const MID_LIST = [1, 2, 3, 8, 9, 11, 12];

    /**
     * 后台列表「所属内容」：mid → 内容表（同时也是 `UrlRuleService::build()` 的页型），照 v10
     * `common/model/Comment.php` `listData()`（:58-100）按 `comment_mid` 查的 7 张表。
     */
    private const MID_TARGET_TABLE = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    private const GUEST_NAME_MAX_LEN = 60;

    /** `comment.name` 列宽（迁移 `20260910000011`），转义后的入库文本不得超过。 */
    private const NAME_COL_LEN = 60;

    /** `comment.content` 列宽（同上）。 */
    private const CONTENT_COL_LEN = 1000;

    /** v10 `comment-report-<id>` Cookie 有效期（`cookie($cookie, 't', 86400)`）。 */
    private const REPORT_WINDOW_SECONDS = 86400;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly ContentVoteService $contentVote,
        private readonly CounterBuffer $counterBuffer,
        private readonly DynamicService $dynamicService,
        private readonly NotifyService $notifyService,
        private readonly TaskProgressService $taskProgressService,
        private readonly CaptchaService $captchaService,
        private readonly UserAccessLogWriter $accessLogWriter,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /**
     * `GET /api/comments`：只返回 `status=1` 的顶层评论（`pid=0`），每条
     * 内嵌其全部 `status=1` 的回复。
     *
     * @param array<string, mixed> $query 已经过 `CommentListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException comment_disabled / validation_failed
     */
    public function list(array $query): array
    {
        $cfg = $this->assertEnabled();

        $mid = (int) $query['mid'];
        $rid = (int) $query['rid'];
        $this->assertKnownMid($mid);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : (int) $cfg['pagesize'];

        /** @var \think\db\Query $builder */
        $builder = Db::name('comment')->where(['mid' => $mid, 'rid' => $rid, 'pid' => 0, 'status' => 1]);

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $parentIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        /** @var array<int, array<string, mixed>> $replies */
        $replies = $parentIds === [] ? [] : Db::name('comment')
            ->whereIn('pid', $parentIds)->where('status', 1)
            ->order('created_at', 'asc')->order('id', 'asc')
            ->select()->toArray();

        $repliesByParent = [];
        foreach ($replies as $reply) {
            $repliesByParent[(int) $reply['pid']][] = $reply;
        }

        $allRows   = [...$rows, ...$replies];
        $names     = $this->resolveUserNames($allRows);
        $groupInfo = $this->resolveUserGroups($allRows);

        $portraits = LegacyUserPortrait::forUserIds(array_map(
            static fn (array $row): int => (int) $row['user_id'],
            $allRows,
        ));

        $items = array_map(
            fn (array $row): array => $this->formatTopLevel(
                $row,
                $repliesByParent[(int) $row['id']] ?? [],
                $names,
                $portraits,
                $groupInfo['groups'],
                $groupInfo['vip'],
            ),
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 会员中心「我的评论」（阶段 19「运维支撑与合规收尾」计划任务包 19U
     * 顺手补， P2-14——v10 本身
     * 没有对应实现，`Comment::index()`/`ajax()` 均按内容 `mid+rid` 查询，
     * 从未提供"跨内容查自己发过的评论"这个维度，本方法是新增能力，非
     * 复刻）：本人发过的**全部**评论/回复（含待审/被屏蔽的 `status=0`
     * ——`comment.status` 只有两态，`block()`/待审共用同一个取值，见
     * `create_social_tables` 迁移列注释——本人当然看得到自己写了什么，
     * 可见性限制只对别人生效，同 `GbookService::list()` 对登录会员自己
     * 留言的既定口径），跨 `mid`/`rid` 混排，按时间倒序。
     *
     * 不解析内容标题——同 `UserRecordService::list()`（前台自查列表）既有
     * 口径，标题解析只在后台列表（`adminList()`）里做；前台页面如需标题，
     * 按 `mid`/`rid` 调对应内容的既有公开详情接口即可，不在这里重复实现
     * 一份标题解析。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listMine(User $user, int $page, int $perPage): array
    {
        $builder = Db::name('comment')->where('user_id', $user->id);

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'pid'        => (int) $row['pid'],
            'content'    => GbookText::restore((string) $row['content']),
            'status'     => (int) $row['status'],
            'up'         => (int) $row['up'],
            'down'       => (int) $row['down'],
            'created_at' => (string) $row['created_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * `POST /api/comments`：提交评论/回复。
     *
     * @param array<string, mixed> $data          已经过 `CommentCreateValidate` 的请求体
     * @param bool                 $blackKeywords 是否查 `social.black_keywords`
     *
     * @return array<string, mixed> 新建评论的对外表示
     *
     * @throws ApiException comment_disabled / validation_failed / unauthenticated /
     *                       comment_parent_invalid / word_filter_rejected / too_many_requests /
     *                       captcha_invalid / captcha_service_unavailable
     */
    public function create(?User $user, string $ip, array $data, bool $blackKeywords = true): array
    {
        $cfg = $this->assertEnabled();

        $mid = (int) $data['mid'];
        $rid = (int) $data['rid'];
        $pid = array_key_exists('pid', $data) ? (int) $data['pid'] : 0;
        $this->assertKnownMid($mid);

        // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
        // `comment.verify`）。默认 `false`（保持现状）。放在登录门槛
        // 判断之前，同 v10 `Comment::saveData()` 顺序。
        if ((bool) $cfg['verify']) {
            $captchaId   = isset($data['captcha_id']) ? (string) $data['captcha_id'] : '';
            $captchaCode = isset($data['captcha_code']) ? (string) $data['captcha_code'] : '';
            if ($captchaId === '' || $captchaCode === '' || !$this->captchaService->verify($captchaId, $captchaCode)) {
                throw new ApiException(ErrorCode::CaptchaInvalid);
            }
        }

        if ($user === null && (bool) $cfg['login']) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        // U6：游客昵称缺省用「游客」（v10 `api\Comment::submit()`：`trim($param['comment_name'] ??
        // lang('controller/visitor'))`——只在**未提交**该字段时缺省，提交了就用提交的值）。
        $guestName = '';
        if ($user === null) {
            $guestName = array_key_exists('name', $data) ? trim((string) $data['name']) : lang('social.visitor');
            if (mb_strlen($guestName) > self::GUEST_NAME_MAX_LEN || FormatCharGuard::hasDisallowedChar($guestName)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $timespan = (int) $cfg['timespan'];
        if ($timespan > 0) {
            // v10 语义：限频身份恒为来源 IP，不区分登录/游客（同一 IP 下无论
            // 是否登录都受同一条冷却时间约束）。
            $this->rateLimiter->assert('comment_post', 'ip:' . ClientIp::rateLimitBucket($ip), 1, $timespan);
        }

        if ($pid > 0) {
            $parent = Db::name('comment')
                ->where(['id' => $pid, 'mid' => $mid, 'rid' => $rid, 'pid' => 0, 'status' => 1])
                ->find();
            if ($parent === null) {
                throw new ApiException(ErrorCode::CommentParentInvalid);
            }
        }

        $filtered = $this->wordFilter->filter((string) $data['content']);
        if (!$filtered->allowed) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：黑名单关键字，照 v10 `index/controller/Comment.php:126-133` 查 `htmlentities(mac_filter_words(正文))`。
        // v10 旧入口 `api.php/comment/submit`（`api/controller/Comment.php`）不查此表，兼容层传 `$blackKeywords=false`。
        if ($blackKeywords && $this->wordFilter->hitsBlackKeyword(GbookText::encode($filtered->text))) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：`social.filter_guest_name` 开启时游客昵称同正文过敏感词与（按 `$blackKeywords`）黑名单关键字。
        if ($user === null) {
            $filteredName = $this->wordFilter->filterGuestName($guestName, $blackKeywords);
            if (!$filteredName->allowed) {
                throw new ApiException(ErrorCode::WordFilterRejected);
            }
            $guestName = $filteredName->text;
        }

        // D38：照 v10 入库形态（`htmlentities` 再 `mac_filter_xss`），按转义后的长度对照列宽。
        $storeContent = self::assertFits(GbookText::forStorage($filtered->text), self::CONTENT_COL_LEN);
        // ：会员存发表当下的昵称（无昵称用登录名），与游客同一入库形态；v10
        // `api\Comment::submit()`（:161-163）、`index\Comment::saveData()`（:107-115）。
        $storeName = self::assertFits(GbookText::forStorage($user === null ? $guestName : self::memberName($user)), self::NAME_COL_LEN);

        $status = (bool) $cfg['audit'] ? 0 : 1;
        $now    = date('Y-m-d H:i:s');

        $row = [
            'mid'         => $mid,
            'rid'         => $rid,
            'pid'         => $pid,
            'user_id'     => $user !== null ? $user->id : 0,
            'status'      => $status,
            'name'        => $storeName,
            'ip'          => $ip,
            'content'     => $storeContent,
            'up'          => 0,
            'down'        => 0,
            'reply_count' => 0,
            'report'      => 0,
            'created_at'  => $now,
        ];

        $id = Db::name('comment')->insertGetId($row);

        if ($pid > 0 && $status === 1) {
            $this->counterBuffer->incr('comment_reply_count', (string) $pid, 'reply_count', 1);

            // 阶段 10「通知体系」任务包 10A 接线：回复当下即可见（同上面
            // reply_count 累加同一个条件）才通知父评论作者，避免在待审
            // 阶段就把"有人回复了你"提前透给对方；游客父评论（`user_id=0`）
            // 与"自己回复自己"均不产生通知。
            $parentUserId = (int) $parent['user_id'];
            if ($parentUserId > 0 && ($user === null || $parentUserId !== $user->id)) {
                $this->notifyService->send(
                    $parentUserId,
                    NotifyTypeRegistry::TYPE_COMMENT_REPLY,
                    lang('notify.comment_reply_title'),
                    $filtered->text,
                );
            }
        }

        if ($user !== null) {
            // 动态流（阶段 9 任务包 9E）：无论此刻 `status` 是否待审都写入，
            // `DynamicService::isVisible()` 读取时实时查 `comment.status`，
            // 待审评论审核通过的瞬间对应动态自动出现，不需要在 audit() 里
            // 补一次写入。游客评论没有会员身份，不产生动态（同 `fav`/
            // `follow` 口径：动态流只记录登录会员的行为）。
            $this->dynamicService->record(
                $user->id,
                $pid > 0 ? 'reply' : 'comment',
                $mid,
                $rid,
                $pid,
                mb_substr($storeContent, 0, 200),
                ['source_id' => $id],
            );

            // 阶段 11「会员变现」计划任务包 11B：任务进度服务端自增既有
            // 行为点之一，仅登录会员发表评论/回复计数（游客不计入任务）。
            $this->taskProgressService->increment($user->id, TaskProgressService::ACTION_COMMENT);

            // （v10 `application/api/controller/Comment.php:171-181`）：登录会员发表评论成功
            // （待审评论也记）写 `comment` 风控日志；游客不记。
            $this->accessLogWriter->record('comment', $user->id, '', $ip, $mid, $rid);
        }

        $displayName = $user !== null ? self::memberName($user) : $storeName;

        return [
            'id'          => (int) $id,
            'mid'         => $mid,
            'rid'         => $rid,
            'pid'         => $pid,
            'user_id'     => $user !== null ? $user->id : 0,
            'user_name'   => $displayName,
            'content'     => GbookText::restore($storeContent),
            'status'      => $status,
            'up'          => 0,
            'down'        => 0,
            'reply_count' => 0,
            'created_at'  => $now,
        ];
    }

    /**
     * `POST /api/comments/{id}/vote`：顶/踩，复用 `ContentVoteService` 的
     * 计数口径（`comment` 内容类型，见该类文档）：默认照 v10 累加、同身份
     * 30 秒窗口，评论不存在或未审核都照常受理（不存在时零增量、不报错）。
     *
     * 返回值（阶段 19L 批次六「v10 旧入口兼容 G2 互动社交」新增使用方：
     * `Legacy\CommentApiService::digg()` 需要回显 v10 `Comment::digg()`
     * 语义的 `{up, down}` 增量）：`ContentVoteService::digg()` 内部本就
     * 算好这份增量（幂等重复提交时为 `{up:0, down:0}`），此前只是原样
     * 丢弃；本次改为直接透传，不改变任何既有行为——原生 `app\api\
     * controller\Comment::vote()` 是本方法目前唯一的调用方，它一直忽略
     * 返回值（直接 `ApiResponse::noContent()`），这次的签名放宽对它零影响。
     *
     * `$windowSeconds`：同身份去重窗口，缺省 30 秒；`index.php/comment/digg` 传 `comment.timespan`。
     *
     * @return array{up: int, down: int} 本次投票产生的增量
     *
     * @throws ApiException comment_disabled / comment_vote_window_closed /
     *                       validation_failed / too_many_requests
     */
    public function vote(int $id, string $direction, ?User $user, string $identity, ?int $windowSeconds = null): array
    {
        $cfg = $this->assertEnabled();
        $this->assertVoteWindowOpen($cfg);

        return $this->contentVote->digg('comment', $id, $direction, $user, $identity, $windowSeconds);
    }

    /**
     * `POST /api/comments/{id}/report`：只累加举报计数（v11 取舍第 9 条），不进入
     * 人工审核队列（阶段 17 范围）。无需登录。
     *
     * **照 v10（任务包 P2a D43）**：v10 `api\Comment::report()`（:194-204）先查
     * `comment-report-<id>` Cookie（命中 -> 1002），再 `setInc('comment_report')`——
     * `setInc` 对不存在的 `comment_id` 是空操作，**不存在、未审核的评论也一样返回成功**
     * 并种下 86400 秒 Cookie。v11 对应：按 (身份, 评论 id) 在 Valkey 里放 86400 秒窗口
     * （`SocialRateLimiter::acquireWindow()`，会员 id／来源 IP 桶，Cookie 的无状态
     * 等价物），命中 -> `too_many_requests`；评论存在（不看 `status`）才累加计数，
     * 不存在则静默成功、零增量。
     *
     * v11 早先自加的「同一来源 IP 在 `report_window` 秒内最多 `report_max` 次」改为
     * 可选：`report_max=0`（默认）关闭，>0 才生效（身份固定按来源 IP，
     * `ClientIp::rateLimitBucket()` 聚合，不区分登录/游客）。
     *
     * `$windowSeconds`：去重窗口，缺省 86400 秒（`api.php`）；`index.php/comment/report` 传 `comment.timespan`
     * （v10 `index\Comment::report()` 的 Cookie 有效期，）。
     *
     * @throws ApiException comment_disabled / too_many_requests
     */
    public function report(int $id, string $ip, string $identity, ?int $windowSeconds = null): void
    {
        $cfg = $this->assertEnabled();

        $this->rateLimiter->assert('comment_report', 'ip:' . ClientIp::rateLimitBucket($ip), (int) $cfg['report_max'], (int) $cfg['report_window']);

        $this->rateLimiter->acquireWindow('comment_report:' . $id, $identity, $windowSeconds ?? self::REPORT_WINDOW_SECONDS);

        if (Db::name('comment')->where('id', $id)->value('id') !== null) {
            $this->counterBuffer->incr('comment_report', (string) $id, 'report', 1);
        }
    }

    /**
     * `GET /admin/comments`：不受 `config.comment.status` 影响——后台管理
     * 需要在评论功能关闭期间仍能查看/清理历史数据。
     *
     * @param array<string, mixed> $query 已经过 `CommentAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('comment');

        foreach (['mid', 'rid', 'status'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        if (array_key_exists('report', $query)) {
            if ((int) $query['report'] === 0) {
                $builder->where('report', 0);
            } else {
                $builder->where('report', '>', 0);
            }
        }

        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }

        if (array_key_exists('keyword', $query) && trim((string) $query['keyword']) !== '') {
            $like = '%' . self::escapeLike(trim((string) $query['keyword'])) . '%';
            $builder->where(function ($q) use ($like): void {
                $q->whereLike('content', $like)->whereOr('name', 'like', $like);
            });
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $targets    = $this->resolveTargets($rows);
        $loginNames = self::loginNames($rows);

        return [
            'items' => array_map(
                static fn (array $row): array => self::formatAdmin($row, $loginNames) + ['target' => $targets[(int) $row['mid']][(int) $row['rid']] ?? null],
                $rows,
            ),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 转义后的入库文本超过列宽时按校验失败处理（v10 转义会使文本变长，同 `GbookService`）。
     *
     * @throws ApiException validation_failed
     */
    /** 会员署名：`nick_name` 非空用昵称，否则用登录名（v10 `user_nick_name ?: user_name`）。 */
    private static function memberName(User $user): string
    {
        return (string) $user->nick_name !== '' ? (string) $user->nick_name : (string) $user->name;
    }

    private static function assertFits(string $stored, int $maxLen): string
    {
        if (mb_strlen($stored) > $maxLen) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $stored;
    }

    /**
     * `LIKE` 通配符转义（同 `GbookService::escapeLike()` 既定写法）。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * `POST /admin/comments/audit`：批量把待审（`status=0`）评论改为
     * `status=1`。回复（`pid>0`）在这一刻才第一次满足"`pid>0` 且状态为 1"，
     * 据此给父评论 `reply_count` 累加（异步缓冲）。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际生效（此前确实是 status=0）的行数
     */
    public function audit(array $ids): int
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('comment')->whereIn('id', $ids)->where('status', 0)->field(['id', 'pid', 'user_id', 'content'])->select()->toArray();

        if ($rows === []) {
            return 0;
        }

        $affectedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        Db::name('comment')->whereIn('id', $affectedIds)->update(['status' => 1]);

        // 阶段 10「通知体系」任务包 10A 接线：这一批里 `pid>0` 的行，批量
        // 取父评论 `user_id`——待审回复要到审核通过这一刻才第一次"当下即
        // 可见"（同 `reply_count` 累加同一判定），此时才通知父评论作者
        // "有人回复了你"，同 `create()` 里"提交时立即可见"分支的判定条件
        // 完全一致，只是触发时机不同。
        $pids = array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => (int) $row['pid'], $rows),
            static fn (int $pid): bool => $pid > 0,
        )));
        /** @var array<int, int> $parentOwners pid => user_id */
        $parentOwners = $pids === [] ? [] : array_map(
            'intval',
            Db::name('comment')->whereIn('id', $pids)->column('user_id', 'id'),
        );

        foreach ($rows as $row) {
            $pid      = (int) $row['pid'];
            $authorId = (int) $row['user_id'];

            if ($pid > 0) {
                $this->counterBuffer->incr('comment_reply_count', (string) $pid, 'reply_count', 1);

                $parentUserId = $parentOwners[$pid] ?? 0;
                if ($parentUserId > 0 && $parentUserId !== $authorId) {
                    $this->notifyService->send(
                        $parentUserId,
                        NotifyTypeRegistry::TYPE_COMMENT_REPLY,
                        lang('notify.comment_reply_title'),
                        (string) $row['content'],
                    );
                }
            }

            // 登录会员的评论审核通过后通知作者；游客评论（`user_id=0`）
            // 无收件对象，不通知。
            if ($authorId > 0) {
                $this->notifyService->send(
                    $authorId,
                    NotifyTypeRegistry::TYPE_COMMENT_APPROVED,
                    lang('notify.comment_approved_title'),
                    (string) $row['content'],
                );
            }
        }

        return count($affectedIds);
    }

    /** `up`/`down` 列是 `mediumint unsigned`。 */
    private const VOTE_COUNT_MAX = 16777215;

    /**
     * `GET /admin/comments/{id}`：单条评论详情，
     * 形状同列表项。评论功能关闭期间同样可查（同 `adminList()`）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminShow(int $id): array
    {
        $row = $this->findForAdmin($id);

        return self::formatAdmin($row, self::loginNames([$row]));
    }

    /**
     * `PUT /admin/comments/{id}`：
     * 后台编辑单条评论。v10 编辑表单只有三项可改：`comment_content`（必填）、`comment_up`、`comment_down`
     * （`comment_name` 是只读输入框），v11 同样只接受 `content`/`up`/`down`，局部更新（键存在才改），至少给一个。
     *
     * `content` 照 v10 **后台保存**的口径只过一层 `mac_filter_xss`（{@see GbookText::filterXss()}，）：v10
     * `admin/controller/Comment.php:56 info()` 直接调 `model('Comment')->saveData()`，后者只做 `mac_filter_xss`
     * （`common/model/Comment.php:221-237`）；`htmlentities` 是**前台发表**才有的（`index/controller/Comment.php:95`）。
     * 详情读出时 {@see formatAdmin()} 解一层，所以「读出 → 原样保存」往返不变（同 `GbookService::adminUpdate()`）。
     * 按转义后长度对照列宽；**不过敏感词过滤**（v10 后台保存不过词库）；不重写 `status`/`pid`/计数等其它列，不触发通知。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> 更新后的详情
     *
     * @throws ApiException not_found / validation_failed
     */
    public function adminUpdate(int $id, array $data): array
    {
        if ($data === [] || array_diff_key($data, ['content' => true, 'up' => true, 'down' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->findForAdmin($id);

        $columns = [];
        if (array_key_exists('content', $data)) {
            if (!is_string($data['content']) || trim($data['content']) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $columns['content'] = self::assertFits(GbookText::filterXss($data['content']), self::CONTENT_COL_LEN);
        }
        foreach (['up', 'down'] as $key) {
            if (array_key_exists($key, $data)) {
                if (!is_int($data[$key]) || $data[$key] < 0 || $data[$key] > self::VOTE_COUNT_MAX) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $columns[$key] = $data[$key];
            }
        }

        Db::name('comment')->where('id', $id)->update($columns);

        $row = $this->findForAdmin($id);

        return self::formatAdmin($row, self::loginNames([$row]));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private function findForAdmin(int $id): array
    {
        $row = Db::name('comment')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * `POST /admin/comments/block`：批量屏蔽（`status=1` -> `0`）。已知限制
     * （见交付报告）：屏蔽一条此前已计入父评论 `reply_count` 的回复不会
     * 回退该计数，与 `ContentVoteService`/`ContentHitsFlusher` 系列"计数只
     * 增不减"的既有口径一致。
     *
     * @param array<int, int> $ids
     */
    public function block(array $ids): int
    {
        return (int) Db::name('comment')->whereIn('id', $ids)->where('status', 1)->update(['status' => 0]);
    }

    /**
     * `DELETE /admin/comments`：物理删除；`$ids === null` 即一键清空整表。
     *
     * @param array<int, int>|null $ids
     */
    public function delete(?array $ids): int
    {
        return BatchDeleteTarget::delete('comment', $ids);
    }

    /**
     * 独立评论页在判定内容之前先判开关，同 v10 `Comment::__construct()`。
     *
     * @throws ApiException comment_disabled
     */
    public function assertEnabledForPage(): void
    {
        $this->assertEnabled();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException comment_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('comment');

        if (!(bool) $cfg['status']) {
            throw new ApiException(ErrorCode::CommentDisabled);
        }

        return $cfg;
    }

    private function assertKnownMid(int $mid): void
    {
        if (!in_array($mid, self::MID_LIST, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param array<string, mixed> $cfg `config.comment` 生效值
     *
     * @throws ApiException comment_vote_window_closed
     */
    private function assertVoteWindowOpen(array $cfg): void
    {
        $start = (int) $cfg['updown_start'];
        $end   = (int) $cfg['updown_end'];
        $hour  = (int) date('G');

        if ($hour < $start || $hour >= $end) {
            throw new ApiException(ErrorCode::CommentVoteWindowClosed);
        }
    }

    /**
     * 批量解析评论作者的展示昵称：登录会员优先 `nick_name`，为空时回退登录
     * 用户名 `name`（注册时不强制填写昵称）；游客用 `comment.name` 快照
     * （由调用方直接读取，不经过本方法）。
     *
     * @param array<int, array<string, mixed>> $rows 含 `user_id` 键的评论行
     *
     * @return array<int, string> user_id => 展示昵称
     */
    private function resolveUserNames(array $rows): array
    {
        $userIds = [];
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            if ($userId > 0) {
                $userIds[$userId] = true;
            }
        }

        if ($userIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $users */
        $users = Db::name('user')->whereIn('id', array_keys($userIds))->field(['id', 'name', 'nick_name'])->select()->toArray();

        $names = [];
        foreach ($users as $user) {
            $nickName                 = (string) $user['nick_name'];
            $names[(int) $user['id']] = $nickName !== '' ? $nickName : (string) $user['name'];
        }

        return $names;
    }

    /**
     * 评论列表会员组与 VIP 标记（kanju 金边卡）：组取 `user_group_map.sort` 最小的主组；付费组（id>2）只在
     * `user.vip_end_at > now` 时计入，过期退回默认会员组 2——与 {@see \app\common\service\UserAccessService::primaryGroupId()}
     * 同一口径（那边逐用户查，这里一页评论批量查两次）。`is_vip` = 主组为付费组。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{groups: array<int, int>, vip: array<int, bool>}
     */
    private function resolveUserGroups(array $rows): array
    {
        $userIds = [];
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            if ($userId > 0) {
                $userIds[$userId] = true;
            }
        }
        if ($userIds === []) {
            return ['groups' => [], 'vip' => []];
        }
        $ids = array_keys($userIds);

        /** @var array<int, array<string, mixed>> $maps */
        $maps = Db::name('user_group_map')
            ->whereIn('user_id', $ids)
            ->field(['user_id', 'group_id', 'sort'])
            ->order('sort', 'asc')
            ->order('group_id', 'asc')
            ->select()
            ->toArray();
        $now       = date('Y-m-d H:i:s');
        $vipActive = [];
        foreach (Db::name('user')->whereIn('id', $ids)->column('vip_end_at', 'id') as $uid => $endAt) {
            $vipActive[(int) $uid] = $endAt !== null && (string) $endAt > $now;
        }

        $groups = [];
        foreach ($maps as $map) {
            $uid = (int) $map['user_id'];
            if (isset($groups[$uid])) {
                continue;
            }
            $gid          = (int) $map['group_id'];
            $groups[$uid] = $gid > 2 && !($vipActive[$uid] ?? false) ? 2 : $gid;
        }

        $vip = [];
        foreach ($groups as $uid => $gid) {
            $vip[$uid] = $gid > 2;
        }

        return ['groups' => $groups, 'vip' => $vip];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $names
     * @param array<int, string>   $portraits {@see LegacyUserPortrait::forUserIds()}
     * @param array<int, int>      $groups    {@see self::resolveUserGroups()}
     * @param array<int, bool>     $vip
     *
     * @return array<string, mixed>
     */
    private function formatComment(array $row, array $names, array $portraits, array $groups = [], array $vip = []): array
    {
        $userId  = (int) $row['user_id'];
        $groupId = $userId > 0 ? (int) ($groups[$userId] ?? 2) : 0;
        $isVip   = $userId > 0 && ($vip[$userId] ?? false);
        $member  = (string) $row['id'];

        return [
            'id'            => (int) $row['id'],
            'mid'           => (int) $row['mid'],
            'rid'           => (int) $row['rid'],
            'pid'           => (int) $row['pid'],
            'user_id'       => $userId,
            'user_name'     => $userId > 0 ? ($names[$userId] ?? '') : (string) $row['name'],
            'user_portrait' => LegacyApiSupport::imageUrl($portraits[$userId] ?? LegacyUserPortrait::of(null)),
            'group_id'      => $groupId,
            'is_vip'        => $isVip,
            'content'       => GbookText::restore((string) $row['content']),
            // 顶踩计数走 CounterBuffer 异步落库，列表不能只读库表快照：
            // 点赞成功后立刻刷新会退回旧值（同 `ContentVoteService::displayedDigg()`
            // 对影片详情的处理）。库里是快照，加上尚未 flush 的缓冲增量才是当前值。
            'up'         => max(0, (int) $row['up'] + $this->counterBuffer->peek('comment_digg', $member, 'up')),
            'down'       => max(0, (int) $row['down'] + $this->counterBuffer->peek('comment_digg', $member, 'down')),
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed>            $row
     * @param array<int, array<string, mixed>> $replies
     * @param array<int, string>               $names
     * @param array<int, string>               $portraits
     * @param array<int, int>                  $groups
     * @param array<int, bool>                 $vip
     *
     * @return array<string, mixed>
     */
    private function formatTopLevel(array $row, array $replies, array $names, array $portraits, array $groups = [], array $vip = []): array
    {
        $data                = $this->formatComment($row, $names, $portraits, $groups, $vip);
        $data['reply_count'] = (int) $row['reply_count'];
        $data['replies']     = array_map(
            fn (array $reply): array => $this->formatComment($reply, $names, $portraits, $groups, $vip),
            $replies,
        );

        return $data;
    }

    /**
     * ：后台列表每行的所属内容 `{name, url}`（v10 `listData()` 的 `data` +
     * `admin/view_new/comment/index.html:78-86` 的标题链接）。按 mid 分组，每个 mid 一次 `whereIn`；
     * 内容不存在时不出现在结果里（调用方得 `null`，即 v10「数据已删除」）。链接生成失败时 `url` 为空串。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<int, array{name: string, url: string}>> mid → rid → target
     */
    private function resolveTargets(array $rows): array
    {
        $ridsByMid = [];
        foreach ($rows as $row) {
            $ridsByMid[(int) $row['mid']][(int) $row['rid']] = true;
        }

        $out = [];
        foreach ($ridsByMid as $mid => $rids) {
            $table = self::MID_TARGET_TABLE[$mid] ?? null;
            if ($table === null) {
                continue;
            }
            $names = Db::name($table)->whereIn('id', array_keys($rids))->column('name', 'id');
            foreach ($names as $id => $name) {
                try {
                    $url = $this->urlRuleService->build($table, ['id' => (int) $id]);
                } catch (Throwable) {
                    $url = '';
                }
                $out[$mid][(int) $id] = ['name' => (string) $name, 'url' => $url];
            }
        }

        return $out;
    }

    /**
     * ：这些行作者当前的登录账号（`user.name`），按 `user_id` 取。`name` 列是发表时的署名快照，
     * 设了昵称的会员存的是昵称，后台据此找不到账号去封禁。游客（`user_id = 0`）与已删除的会员不在结果里。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private static function loginNames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) $row['user_id'], $rows), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        /** @var array<int|string, mixed> $names */
        $names = Db::name('user')->whereIn('id', $ids)->column('name', 'id');
        $out   = [];
        foreach ($names as $id => $name) {
            $out[(int) $id] = (string) $name;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $loginNames {@see loginNames()}
     *
     * @return array<string, mixed>
     */
    private static function formatAdmin(array $row, array $loginNames): array
    {
        return [
            'id'          => (int) $row['id'],
            'mid'         => (int) $row['mid'],
            'rid'         => (int) $row['rid'],
            'pid'         => (int) $row['pid'],
            'user_id'     => (int) $row['user_id'],
            'user_name'   => $loginNames[(int) $row['user_id']] ?? '',
            'name'        => (string) $row['name'],
            'ip'          => (string) $row['ip'],
            'content'     => GbookText::restore((string) $row['content']),
            'status'      => (int) $row['status'],
            'up'          => (int) $row['up'],
            'down'        => (int) $row['down'],
            'reply_count' => (int) $row['reply_count'],
            'report'      => (int) $row['report'],
            'created_at'  => (string) $row['created_at'],
        ];
    }
}
