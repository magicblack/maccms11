<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\captcha\CaptchaService;
use app\common\service\ConfigService;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\util\BatchDeleteTarget;
use app\common\util\ClientIp;
use app\common\util\FormatCharGuard;
use app\common\util\GbookText;
use app\common\validate\Pagination;
use think\facade\Db;

/**
 * 留言板（阶段 9「互动与社交」计划任务包 9C「留言板 + 分享」）：前台提交/
 * 分页列表，后台列表/回复/审核通过/驳回/删除的业务逻辑全部在本类，
 * `app\api\controller\Gbook`/`app\admin\controller\Gbook` 只做「入参校验 →
 * 调用本类 → 出参」。写法照 `app\common\service\social\CommentService`
 * 的既定口径（错误码/限频/敏感词/存储口径均复用同一套契约）。
 *
 * 与评论的关键差异：留言板**不挂载到具体内容**——没有 `mid`，只有一个
 * `rid`（v10 事实第 4 条：留言板分区，默认分区 0），不做楼中楼，管理员
 * 回复直接写在同一行的 `reply`/`replied_at` 两列（不产生新行）。
 *
 * **存储口径**（照 v10，平滑迁移；与评论不同，评论 D38 另包）：前台留言的
 * `content`/游客 `name` 入库前 `htmlentities()` 再过 `mac_filter_xss()`（见
 * {@see GbookText}），后台回复只过 `mac_filter_xss()`；读出时 `content`/`reply`
 * 经 `mac_restore_htmlfilter()` 语义还原一层，结果是「HTML 实体转义后的文本」，
 * 前台模板照 v10 用 `|raw` 输出。`name` 不还原（同 v10）。
 *
 * **列表可见性**（独立审核 9C 第一轮 P1-1 返工裁定）：`status=1`（已通过）
 * 的留言恒可见；此外**仅登录会员**能看到自己提交的全部留言（含待审/被
 * 屏蔽，按 `user_id` 精确匹配）。游客一律只看得到 `status=1`——不做「按来
 * 源 IP 近似判断自己的留言」，因为 CGNAT／公司网／校园网下同一出口 IP 对
 * 应多个互不相关的访客是常态，而被暴露的恰好是「待审核／被驳回」的内容
 * （可能正因违规才被驳回），这与 `CommentService::list()`「只按 `status=1`
 * 过滤、从无按 IP 放行待审内容」的既有口径不是同一量级，是 9C 新造的风险
 * 面，不能援引「IP 近似」的既有先例——那条先例只覆盖限频与审计（如
 * `SocialRateLimiter` 的按 IP 计数、`gbook.ip` 落库供审计），不覆盖读可见
 * 性的访问控制。游客提交成功后想立即看到自己那条，走 `store()` 的响应体
 * 直接返回新建行（见下方 `store()`），不依赖「下一次 GET 列表」也能查到。
 */
final class GbookService
{
    private const GUEST_NAME_MAX_LEN = 60;

    /** `gbook.name` 列宽（迁移 `20260910000011`），转义后的入库文本不得超过。 */
    private const NAME_COL_LEN = 60;

    /** `gbook.content`/`gbook.reply` 列宽（同上）。 */
    private const CONTENT_COL_LEN = 1000;

    /** `gbook.rid` 是 `int unsigned`，超出即严格模式 Out of range → 500。 */
    private const RID_MAX = 4294967295;

    /** v10 `gbook-report-<id>` Cookie 有效期（`cookie($cookie, 't', 86400)`）。 */
    private const REPORT_WINDOW_SECONDS = 86400;

    /** 回复通知正文摘要的最大字符数（`mb_strlen`），超出截断并补 `…`。 */
    private const REPLY_NOTIFY_SUMMARY_LEN = 100;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CaptchaService $captchaService,
        private readonly CounterBuffer $counterBuffer,
        private readonly NotifyService $notifyService,
    ) {
    }

    /**
     * `GET /api/gbook`：`rid` 分区内，`status=1` 的留言 + **仅登录会员**自己
     * 提交的留言（含待审/被屏蔽），按时间倒序分页。游客一律只看 `status=1`
     * （独立审核 9C 第一轮 P1-1 返工裁定，见类文档「列表可见性」）。
     *
     * @param array<string, mixed> $query 已经过 `GbookListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException gbook_disabled / validation_failed（page 超过 Pagination::PAGE_MAX）
     */
    public function list(?User $user, array $query): array
    {
        $cfg = $this->assertEnabled();

        $rid     = array_key_exists('rid', $query) ? (int) $query['rid'] : 0;
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : (int) $cfg['pagesize'];
        // ：web `/gbook` 不经 GbookListValidate、只做 `(int)` 强转，超大页码会让 `->page()` 的 offset 溢出成 float
        Pagination::assertPageWithinMax($page);

        /** @var \think\db\Query $builder */
        $builder = Db::name('gbook')->where('rid', $rid);
        if ($user !== null) {
            $builder->where(function ($q) use ($user): void {
                $q->where('status', 1)->whereOr('user_id', $user->id);
            });
        } else {
            $builder->where('status', 1);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $names = $this->resolveUserNames($rows);

        return [
            'items'    => array_map(fn (array $row): array => $this->format($row, $names), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 会员中心「我的留言」（阶段 19「运维支撑与合规收尾」计划任务包 19U
     * 顺手补，同 `CommentService::listMine()` 类文档「v10 本身没有对应
     * 实现」的说明——`Gbook::index()`/`ajax()` 均按留言板分区 `rid` 查询，
     * 从未提供"跨分区查自己发过的留言"这个维度）：本人发过的**全部**
     * 留言（含待审/被屏蔽的 `status=0`——`gbook.status` 只有两态，同
     * `CommentService::listMine()` 类文档「两态」说明），跨 `rid` 混排，
     * 按时间倒序；不解析标题，理由同 `CommentService::listMine()`。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listMine(User $user, int $page, int $perPage): array
    {
        $builder = Db::name('gbook')->where('user_id', $user->id);

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'rid'        => (int) $row['rid'],
            'content'    => GbookText::restore((string) $row['content']),
            'status'     => (int) $row['status'],
            'reply'      => GbookText::restore((string) $row['reply']),
            'replied_at' => $row['replied_at'] !== null ? (string) $row['replied_at'] : null,
            'created_at' => (string) $row['created_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * `POST /api/gbook`：提交留言。
     *
     * `$legacy`：旧入口 `api.php/gbook/submit` 传 `true`，照 v10 `api\Gbook::submit()`（`:107-133`）
     * 不看 `gbook.status`、不校验验证码、不额外限制游客昵称的长度与字符（只受列宽约束）；登录门槛、敏感词、
     * 冷却窗口与入库形态和原生端点共用；`gbook.legacy_submit=false` 时旧入口一律 `gbook_disabled`。
     *
     * @param array<string, mixed> $data 已经过 `GbookCreateValidate` 的请求体
     *
     * @return array<string, mixed> 新建留言的对外表示
     *
     * @throws ApiException gbook_disabled / validation_failed / unauthenticated /
     *                       word_filter_rejected / too_many_requests /
     *                       captcha_invalid / captcha_service_unavailable
     */
    public function store(?User $user, string $ip, array $data, ?int $windowSeconds = null, bool $legacy = false): array
    {
        $cfg = $legacy ? $this->configService->get('gbook') : $this->assertEnabled();
        // ：旧入口开关关闭时拒绝（旧入口本不看 `status`/`verify`，这是站长唯一能挡住它的办法）。
        if ($legacy && !(bool) ($cfg['legacy_submit'] ?? true)) {
            throw new ApiException(ErrorCode::GbookDisabled);
        }

        // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
        // `gbook.verify`）。默认 `false`（保持现状）。放在登录门槛判断
        // 之前，同 v10 `Gbook::saveData()` 顺序。
        if (!$legacy && (bool) $cfg['verify']) {
            $captchaId   = isset($data['captcha_id']) ? (string) $data['captcha_id'] : '';
            $captchaCode = isset($data['captcha_code']) ? (string) $data['captcha_code'] : '';
            if ($captchaId === '' || $captchaCode === '' || !$this->captchaService->verify($captchaId, $captchaCode)) {
                throw new ApiException(ErrorCode::CaptchaInvalid);
            }
        }

        if ($user === null && (bool) $cfg['login']) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        // U6：游客昵称缺省用「游客」（v10 `api\Gbook::submit()`：`$name ?: lang('controller/visitor')`，
        // 提交时不再要求必填昵称）。
        $guestName = '';
        if ($user === null) {
            $guestName = trim((string) ($data['name'] ?? ''));
            if ($guestName === '') {
                $guestName = lang('social.visitor');
            }
            if (!$legacy && (mb_strlen($guestName) > self::GUEST_NAME_MAX_LEN || FormatCharGuard::hasDisallowedChar($guestName))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $content = trim((string) $data['content']);
        // `content_max_len` 为 0（出厂值，）＝不限制，只受列宽约束（v10 无此限制）。
        $maxLen = (int) $cfg['content_max_len'];
        if ($content === '' || ($maxLen > 0 && mb_strlen($content) > $maxLen)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // D36：v10 `gbook_timespan` Cookie 冷却窗口（`index\Gbook::saveData()` 秒数取
        // `config.gbook.timespan`，`api\Gbook::submit()` 固定 30 秒，由 `$windowSeconds`
        // 传入）。窗口按身份（会员 id／来源 IP 桶）放在 Valkey，只在保存成功后才
        // 算数：本方法之后任何一步失败都归还占位（v10 `code>1` 时不种 Cookie）。
        $window         = $windowSeconds ?? (int) $cfg['timespan'];
        $windowIdentity = self::windowIdentity($user, $ip);
        $this->rateLimiter->acquireWindow('gbook_post', $windowIdentity, $window);

        try {
            return $this->insertRow($user, $ip, $data, $cfg, $content, $guestName);
        } catch (\Throwable $e) {
            $this->rateLimiter->releaseWindow('gbook_post', $windowIdentity);

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function insertRow(?User $user, string $ip, array $data, array $cfg, string $content, string $guestName): array
    {
        $filtered = $this->wordFilter->filter($content);
        if (!$filtered->allowed) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：`social.filter_guest_name` 开启时游客昵称同正文过敏感词（留言板不查黑名单关键字，同正文）。
        if ($user === null) {
            $filteredName = $this->wordFilter->filterGuestName($guestName, false);
            if (!$filteredName->allowed) {
                throw new ApiException(ErrorCode::WordFilterRejected);
            }
            $guestName = $filteredName->text;
        }

        // 照 v10 入库形态（转义后的文本），转义会让文本变长，必须按转义后的长度
        // 对照列宽，否则严格模式下 MySQL 抛 Data too long 变成 500。
        $storeContent = self::assertFits(GbookText::forStorage($filtered->text), self::CONTENT_COL_LEN);
        // ：会员存发表当下的昵称（无昵称用登录名），与游客同一入库形态；v10
        // `api\Gbook::submit()`（:122-125）、`index\Gbook::saveData()`（:83-91）。
        $storeName = self::assertFits(GbookText::forStorage($user === null ? $guestName : self::memberName($user)), self::NAME_COL_LEN);

        $rid = array_key_exists('rid', $data) ? (int) $data['rid'] : 0;
        // 旧入口的 `gbook_rid` 由客户端提交：超出列范围或为负的伪造值丢弃为 0（普通留言），不能让入库抛 500。
        if ($rid < 0 || $rid > self::RID_MAX) {
            $rid = 0;
        }
        $status = (bool) $cfg['audit'] ? 0 : 1;
        $now    = date('Y-m-d H:i:s');

        $row = [
            'rid'        => $rid,
            'user_id'    => $user !== null ? $user->id : 0,
            'status'     => $status,
            'name'       => $storeName,
            'ip'         => $ip,
            'content'    => $storeContent,
            'reply'      => '',
            'replied_at' => null,
            'created_at' => $now,
        ];

        $id = Db::name('gbook')->insertGetId($row);

        $displayName = $user !== null ? self::memberName($user) : $storeName;

        return [
            'id'         => (int) $id,
            'rid'        => $rid,
            'user_id'    => $user !== null ? $user->id : 0,
            'user_name'  => $displayName,
            'content'    => GbookText::restore($storeContent),
            'status'     => $status,
            'reply'      => '',
            'replied_at' => null,
            'created_at' => $now,
        ];
    }

    /**
     * v10 旧入口兼容（`Legacy\GbookApiService::report()` 调用）：留言举报。
     *
     * v10 `api\Gbook::report()`（:141-150）：`id<1` -> 1001；`gbook-report-<id>`
     * Cookie（86400 秒）命中 -> 1002；然后 `setInc('gbook_up')`。`gbook_up` 列在
     * v10 库里不存在，v10 这一步必然报错（v10 自身缺陷，无可照搬的结果），v11
     * 建了真正的 `gbook.report` 列（迁移 `20260927000101`）：只累加计数、不进入人工
     * 审核队列；存在性 + `status=1` 校验保留（只有公开可见的留言才谈得上被举报）。
     *
     * D36：去重照 v10 按 (身份, 留言 id) 86400 秒放在 Valkey（会员 id／来源 IP
     * 桶，无状态版的 Cookie）。v11 额外加的「同一来源 IP 每 `report_window` 秒最多
     * `report_max` 次」改为可选，`report_max=0`（默认）即关闭。
     *
     * @throws ApiException gbook_disabled / not_found / too_many_requests
     */
    public function report(int $id, string $ip, string $identity): void
    {
        $cfg = $this->assertEnabled();

        $this->rateLimiter->assert('gbook_report', 'ip:' . ClientIp::rateLimitBucket($ip), (int) $cfg['report_max'], (int) $cfg['report_window']);

        $domain = 'gbook_report:' . $id;
        $this->rateLimiter->acquireWindow($domain, $identity, self::REPORT_WINDOW_SECONDS);

        $exists = Db::name('gbook')->where(['id' => $id, 'status' => 1])->field(['id'])->find();
        if ($exists === null) {
            $this->rateLimiter->releaseWindow($domain, $identity);

            throw new ApiException(ErrorCode::NotFound);
        }

        $this->counterBuffer->incr('gbook_report', (string) $id, 'report', 1);
    }

    /**
     * `GET /admin/gbook`：不受 `config.gbook.status` 影响——后台管理需要在
     * 留言板功能关闭期间仍能查看/清理历史数据（同 `CommentService::adminList()`
     * 既定口径）。
     *
     * @param array<string, mixed> $query 已经过 `GbookAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('gbook');

        if (array_key_exists('rid', $query)) {
            $builder->where('rid', (int) $query['rid']);
        }
        if (array_key_exists('status', $query)) {
            $builder->where('status', (int) $query['status']);
        }
        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }
        // ：v10 `admin/controller/Gbook.php:22-32`——type 1 留言（rid=0）/2 举报（rid>0），reply 非空只看已回复。
        if (array_key_exists('type', $query)) {
            if ((int) $query['type'] === 1) {
                $builder->where('rid', 0);
            } else {
                $builder->where('rid', '>', 0);
            }
        }
        // replied=0（未回复）：v10 后台下拉有「未回复」，但 `!empty($param['reply'])` 让它也只出已回复的行，属 v10 明显 bug，
        // 这里按选项本意筛 `replied_at` 为空（偏离类别 3，见计划）。
        if (array_key_exists('replied', $query)) {
            if ((int) $query['replied'] === 1) {
                $builder->whereNotNull('replied_at');
            } else {
                $builder->whereNull('replied_at');
            }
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
        $loginNames = self::loginNames($rows);

        return [
            'items'    => array_map(static fn (array $row): array => self::formatAdmin($row, $loginNames), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `POST /admin/gbook/{id}/reply`：管理员回复，写在同一行的 `reply`/
     * `replied_at`，不产生新行（同 v10 事实第 4 条）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function reply(int $id, string $reply): array
    {
        return $this->adminUpdate($id, ['reply' => $reply]);
    }

    /**
     * `GET /admin/gbook/{id}`。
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
     * `PUT /admin/gbook/{id}`：
     * 只改 `content`/`reply`（昵称只读），局部更新、至少一个键、其它键 422。两者照 v10 过 `mac_filter_xss`；
     * `content` 不能为空；`reply` 非空才写 `replied_at`（v10 `!empty(gbook_reply)`），空串清空回复、回复时间不变。
     * 回复改成新的非空内容时按 `config.gbook.reply_notify` 给作者发站内通知，见 {@see notifyReply()}。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / not_found
     */
    public function adminUpdate(int $id, array $data): array
    {
        if ($data === [] || array_diff_key($data, ['content' => true, 'reply' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $before = $this->findForAdmin($id);

        $columns = [];
        if (array_key_exists('content', $data)) {
            if (!is_string($data['content']) || trim($data['content']) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $columns['content'] = self::assertFits(GbookText::filterXss($data['content']), self::CONTENT_COL_LEN);
        }
        if (array_key_exists('reply', $data)) {
            if (!is_string($data['reply'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $columns['reply'] = self::assertFits(GbookText::filterXss($data['reply']), self::CONTENT_COL_LEN);
            if ($columns['reply'] !== '' && $columns['reply'] !== '0') {
                $columns['replied_at'] = date('Y-m-d H:i:s');
            }
        }

        Db::name('gbook')->where('id', $id)->update($columns);

        if (isset($columns['replied_at']) && $columns['reply'] !== (string) $before['reply']) {
            $this->notifyReply($before, $columns['reply']);
        }

        $row = $this->findForAdmin($id);

        return self::formatAdmin($row, self::loginNames([$row]));
    }

    /**
     * ：管理员把回复改成一个新的非空内容后，给留言作者发一条 `gbook.reply` 站内通知。v10 没有这个能力，
     * 所以只在 `config.gbook.reply_notify` 开启时才发；游客留言（`user_id=0`）没有收件人，不发。
     * 每次回复内容变化各发一条，重复保存同一回复不再发（调用方判断）。
     *
     * `$reply` 是入库形态（`mac_filter_xss` 后的实体转义文本），还原一层成纯文本再截断——通知内容在各前台都按文本转义输出，
     * 直接存实体会把 `'` 显示成 `&#039;`。还原后仍 `strip_tags` 一次，保证通知内容里没有标签。
     * 链接只能带一个查询参数：`NotifyLink::sanitize()` 会把站内路径里的 `&` 转成 `&amp;`。
     *
     * @param array<string, mixed> $gbook 回复前的留言行
     */
    private function notifyReply(array $gbook, string $reply): void
    {
        $userId = (int) $gbook['user_id'];
        if ($userId <= 0 || !(bool) $this->configService->get('gbook')['reply_notify']) {
            return;
        }

        $text = trim(strip_tags(htmlspecialchars_decode($reply, ENT_QUOTES)));
        if (mb_strlen($text) > self::REPLY_NOTIFY_SUMMARY_LEN) {
            $text = mb_substr($text, 0, self::REPLY_NOTIFY_SUMMARY_LEN) . '…';
        }

        $id   = (int) $gbook['id'];
        $rid  = (int) $gbook['rid'];
        $link = ($rid > 0 ? '/gbook?rid=' . $rid : '/gbook') . '#gbook-' . $id;

        $this->notifyService->send($userId, NotifyTypeRegistry::TYPE_GBOOK_REPLY, lang('notify.gbook_reply_title'), $text, $link);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private function findForAdmin(int $id): array
    {
        $row = Db::name('gbook')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * `POST /admin/gbook/approve`：批量把待审（`status=0`）留言改为
     * `status=1`。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际生效（此前确实是 status=0）的行数
     */
    public function approve(array $ids): int
    {
        return (int) Db::name('gbook')->whereIn('id', $ids)->where('status', 0)->update(['status' => 1]);
    }

    /**
     * `POST /admin/gbook/reject`：批量驳回，`status` 恒回落到 0（覆盖「驳回
     * 一条待审留言」与「撤回一条已通过留言」两种场景，同 `CommentService::
     * block()` 的存储层含义——本表 `status` 只有二值，不区分"待审"与
     * "被驳回/屏蔽"，同 comment 表既定口径）。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际生效（此前确实是 status=1）的行数
     */
    public function reject(array $ids): int
    {
        return (int) Db::name('gbook')->whereIn('id', $ids)->where('status', 1)->update(['status' => 0]);
    }

    /**
     * `DELETE /admin/gbook`：物理删除；`$ids === null` 即一键清空整表。
     *
     * @param array<int, int>|null $ids
     */
    public function delete(?array $ids): int
    {
        return BatchDeleteTarget::delete('gbook', $ids);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException gbook_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('gbook');

        if (!(bool) $cfg['status']) {
            throw new ApiException(ErrorCode::GbookDisabled);
        }

        return $cfg;
    }

    /**
     * 批量解析留言作者的展示昵称，同 `CommentService::resolveUserNames()`。
     *
     * @param array<int, array<string, mixed>> $rows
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
     * @param array<string, mixed> $row
     * @param array<int, string>   $names
     *
     * @return array<string, mixed>
     */
    private function format(array $row, array $names): array
    {
        $userId = (int) $row['user_id'];

        return [
            'id'         => (int) $row['id'],
            'rid'        => (int) $row['rid'],
            'user_id'    => $userId,
            'user_name'  => $userId > 0 ? ($names[$userId] ?? '') : (string) $row['name'],
            'content'    => GbookText::restore((string) $row['content']),
            'status'     => (int) $row['status'],
            'reply'      => GbookText::restore((string) $row['reply']),
            'replied_at' => $row['replied_at'] !== null ? (string) $row['replied_at'] : null,
            'created_at' => (string) $row['created_at'],
        ];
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
            'id'         => (int) $row['id'],
            'rid'        => (int) $row['rid'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => $loginNames[(int) $row['user_id']] ?? '',
            'name'       => (string) $row['name'],
            'ip'         => (string) $row['ip'],
            'content'    => GbookText::restore((string) $row['content']),
            'status'     => (int) $row['status'],
            'reply'      => GbookText::restore((string) $row['reply']),
            'replied_at' => $row['replied_at'] !== null ? (string) $row['replied_at'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * 冷却窗口身份：登录会员 `u:<id>`，游客来源 IP 桶 `ip:<bucket>`（同 `ClientIdentity`）。
     */
    private static function windowIdentity(?User $user, string $ip): string
    {
        return $user !== null ? 'u:' . $user->id : 'ip:' . ClientIp::rateLimitBucket($ip);
    }

    /**
     * 转义后的入库文本超过列宽时按校验失败处理（v10 转义会使文本变长）。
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
     * `LIKE` 通配符转义（同 `VodService::escapeLike()` 既定写法）。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
