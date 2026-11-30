<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\captcha\LegacyCaptchaSession;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\service\UserAuthService;
use app\common\util\ClientIp;
use app\Request;
use think\facade\Db;

/**
 * v10 前台 `index.php/comment/{saveData,report,digg}`、`index.php/gbook/saveData` 的写操作。
 *
 * v10 `application/index/controller/Comment.php`、`Gbook.php`。业务全部委托既有 Service（#2 第一节第 6 条）：
 * 发表评论 {@see CommentService::create()}、举报 {@see CommentService::report()}、顶踩 {@see CommentService::vote()}、
 * 留言 {@see GbookService::store()}；本类只做「v10 参数形状 → Service 调用」与「v11 异常 → v10 `{code,msg}`」。
 *
 * 与 `api.php/comment/*`（{@see \app\common\service\legacyapi\LegacyCommentApiService}）的差别都照 v10 `index` 模块：
 * - 游客署名恒为「游客」（v10 `index` 不读 `comment_name`/`gbook_name`）；成功文案「感谢你的留言！」/审核中
 *   「谢谢，我们会尽快审核你的留言！」；
 * - 举报、顶踩的去重窗口是 `comment.timespan` 秒（v10 `cookie($cookie, 't', comment.timespan)`），不是 86400/30 秒。
 *   `timespan=0` 时 v10 种的是浏览器会话 Cookie（关浏览器才失效），无状态下没有「会话」，取 `api.php` 同一动作的窗口
 *   （举报 86400、顶踩 30 秒）；
 * - 图形码照 v10 `captcha_check($param['verify'])`：答案在 `verify` 参数，会话取 #815 的 {@see LegacyCaptchaSession}。
 *
 * 会员识别：v10 Cookie 三件套 / JWT（{@see LegacyUserAuthResolver}），其次 v11 页面登录态（升级后在 v11 页面登录的会员）。
 *
 * 校验顺序：mid 与「内容为空」在调用 Service 前判定（同 `api.php` 兼容层），其余（图形码 → 登录 → 冷却 → 敏感词）
 * 由 Service 按 v10 顺序判定。只在一次请求同时有多个错误时，返回的码可能与 v10 不同。
 */
final class LegacyIndexSocialService
{
    /** v10 `index\Comment::saveData()` 的 `comment_mid` 白名单。 */
    private const COMMENT_MID = ['1', '2', '3', '8', '9', '11', '12'];

    /** v10 `saveData()` 把模块名换成 mid 的对照表。 */
    private const MID_NAMES = ['vod' => '1', 'art' => '2', 'topic' => '3', 'actor' => '8', 'role' => '9', 'website' => '11', 'manga' => '12'];

    /** `comment.timespan=0` 时的窗口，同 `api.php` 的举报（{@see CommentService::report()}）。 */
    private const REPORT_FALLBACK_SECONDS = 86400;

    /** `comment.timespan=0` 时的窗口，同 `api.php` 的顶踩（{@see \app\common\service\ContentVoteService::digg()}）。 */
    private const DIGG_FALLBACK_SECONDS = 30;

    private const MSG_HAVED = 'index/haved';

    public function __construct(
        private readonly CommentService $commentService,
        private readonly GbookService $gbookService,
        private readonly ConfigService $configService,
        private readonly LegacyCaptchaSession $captchaSession,
        private readonly LegacyUserAuthResolver $legacyAuth,
        private readonly UserAuthService $userAuthService,
    ) {
    }

    /**
     * v10 `Comment::saveData()`。
     *
     * @return array{code: int, msg: string}
     */
    public function commentSave(Request $request): array
    {
        $param = (array) $request->param();
        $mid   = self::scalar($param, 'comment_mid');
        $rid   = self::scalar($param, 'comment_rid');
        if ($mid === '' || $mid === '0') {
            $mid = self::scalar($param, 'mid');
        }
        if ($rid === '' || $rid === '0') {
            $rid = self::scalar($param, 'rid');
        }
        if ($mid !== '' && !is_numeric($mid)) {
            $mid = self::MID_NAMES[strtolower(trim($mid))] ?? $mid;
        }
        // v10：有些模板把 comment_mid 误传成 4（评论自身），同时带了合法的 mid 时以 mid 为准。
        if ($mid === '4' && in_array(self::scalar($param, 'mid'), self::COMMENT_MID, true)) {
            $mid = self::scalar($param, 'mid');
        }

        $content = self::scalar($param, 'comment_content');
        if ($content === '') {
            return ['code' => 1004, 'msg' => LegacyLang::t('index/require_content')];
        }
        if (!in_array($mid, self::COMMENT_MID, true)) {
            return ['code' => 1006, 'msg' => LegacyLang::t('index/mid_err')];
        }

        $data = [
            'mid'     => (int) $mid,
            'rid'     => (int) $rid,
            'pid'     => (int) self::scalar($param, 'comment_pid'),
            'content' => $content,
        ] + $this->captcha($request, $param, (bool) $this->configService->get('comment')['verify']);

        try {
            $row = $this->commentService->create($this->user($request), ClientIp::resolve($request), $data);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CaptchaInvalid, ErrorCode::CaptchaServiceUnavailable => ['code' => 1002, 'msg' => LegacyLang::t('verify_err')],
                ErrorCode::Unauthenticated                                      => ['code' => 1003, 'msg' => LegacyLang::t('index/require_login')],
                ErrorCode::ValidationFailed                                     => ['code' => 1004, 'msg' => LegacyLang::t('index/require_content')],
                ErrorCode::TooManyRequests                                      => ['code' => 1005, 'msg' => LegacyLang::t('frequently')],
                ErrorCode::WordFilterRejected                                   => ['code' => 1007, 'msg' => LegacyLang::t('index/blacklist_keyword')],
                ErrorCode::CommentParentInvalid                                 => ['code' => 1001, 'msg' => LegacyLang::t('param_err')],
                default                                                         => ['code' => 1002, 'msg' => LegacyLang::t('save_err')],
            };
        }

        return self::thanks((int) $row['status']);
    }

    /**
     * v10 `Comment::report()`。
     *
     * @return array{code: int, msg: string}
     */
    public function commentReport(Request $request): array
    {
        $id = (int) self::scalar((array) $request->param(), 'id');
        if ($id < 1) {
            return ['code' => 1001, 'msg' => LegacyLang::t('param_err')];
        }

        try {
            $this->commentService->report($id, ClientIp::resolve($request), $this->identity($request), $this->window(self::REPORT_FALLBACK_SECONDS));
        } catch (ApiException $e) {
            return $e->code() === ErrorCode::TooManyRequests
                ? ['code' => 1002, 'msg' => LegacyLang::t(self::MSG_HAVED)]
                : ['code' => 1001, 'msg' => LegacyLang::t('param_err')];
        }

        return ['code' => 1, 'msg' => LegacyLang::t('opt_ok')];
    }

    /**
     * v10 `Comment::digg()`：`type` 为 `up`/`down` 时投票，其它非空值只回读计数；回显 = 落库快照 + 本次增量
     * （同 `api.php/comment/digg`）。
     *
     * @return array{code: int, msg: string, data?: array{comment_up: int, comment_down: int}}
     */
    public function commentDigg(Request $request): array
    {
        $param = (array) $request->param();
        $id    = (int) self::scalar($param, 'id');
        $type  = self::scalar($param, 'type');
        if ($id < 1 || $type === '' || $type === '0') {
            return ['code' => 1001, 'msg' => LegacyLang::t('param_err')];
        }

        $row   = Db::name('comment')->where('id', $id)->field(['up', 'down'])->find() ?? ['up' => 0, 'down' => 0];
        $delta = ['up' => 0, 'down' => 0];
        if ($type === 'up' || $type === 'down') {
            try {
                $delta = $this->commentService->vote($id, $type, $this->user($request), $this->identity($request), $this->window(self::DIGG_FALLBACK_SECONDS));
            } catch (ApiException $e) {
                return $e->code() === ErrorCode::TooManyRequests
                    ? ['code' => 1002, 'msg' => LegacyLang::t(self::MSG_HAVED)]
                    : ['code' => 1001, 'msg' => LegacyLang::t('param_err')];
            }
        }

        return ['code' => 1, 'msg' => LegacyLang::t('opt_ok'), 'data' => [
            'comment_up'   => (int) $row['up']   + $delta['up'],
            'comment_down' => (int) $row['down'] + $delta['down'],
        ]];
    }

    /**
     * v10 `Gbook::saveData()`（`POST gbook/index` 同样转到这里）。冷却窗口 `gbook.timespan`，由 Service 按配置取。
     *
     * @return array{code: int, msg: string}
     */
    public function gbookSave(Request $request): array
    {
        $param   = (array) $request->param();
        $content = self::scalar($param, 'gbook_content');
        if ($content === '') {
            return ['code' => 1004, 'msg' => LegacyLang::t('index/require_content')];
        }

        $data = [
            'content' => $content,
            'rid'     => max(0, (int) self::scalar($param, 'gbook_rid')),
        ] + $this->captcha($request, $param, (bool) $this->configService->get('gbook')['verify']);

        try {
            $row = $this->gbookService->store($this->user($request), ClientIp::resolve($request), $data);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CaptchaInvalid, ErrorCode::CaptchaServiceUnavailable => ['code' => 1002, 'msg' => LegacyLang::t('verify_err')],
                ErrorCode::Unauthenticated                                      => ['code' => 1003, 'msg' => LegacyLang::t('index/require_login')],
                ErrorCode::ValidationFailed, ErrorCode::WordFilterRejected      => ['code' => 1004, 'msg' => LegacyLang::t('index/require_content')],
                ErrorCode::TooManyRequests                                      => ['code' => 1005, 'msg' => LegacyLang::t('frequently')],
                default                                                         => ['code' => 1002, 'msg' => LegacyLang::t('save_err')],
            };
        }

        return self::thanks((int) $row['status']);
    }

    /**
     * 图形码开启时把会话里的 `captcha_id` 与 `verify` 交给 Service；会话缺失或 `verify` 为空时传空串（Service 判 1002）。
     *
     * @param array<string, mixed> $param
     *
     * @return array{captcha_id?: string, captcha_code?: string}
     */
    private function captcha(Request $request, array $param, bool $enabled): array
    {
        if (!$enabled) {
            return [];
        }
        $code = self::scalar($param, 'verify');

        return ['captcha_id' => $code === '' ? '' : $this->captchaSession->captchaId($request), 'captcha_code' => $code];
    }

    private function user(Request $request): ?User
    {
        return $this->legacyAuth->resolve($request) ?? $this->userAuthService->resolvePageUser($request);
    }

    /** 去重身份：会员 `u:<id>`，游客 `ip:<桶>`（同 `ClientIdentity`）。 */
    private function identity(Request $request): string
    {
        $user = $this->user($request);

        return $user !== null ? 'u:' . $user->id : 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request));
    }

    private function window(int $fallback): int
    {
        $timespan = (int) $this->configService->get('comment')['timespan'];

        return $timespan > 0 ? $timespan : $fallback;
    }

    /**
     * @return array{code: int, msg: string}
     */
    private static function thanks(int $status): array
    {
        return ['code' => 1, 'msg' => LegacyLang::t($status === 1 ? 'index/thanks_msg' : 'index/thanks_msg_audit')];
    }

    /**
     * @param array<string, mixed> $param
     */
    private static function scalar(array $param, string $key): string
    {
        return isset($param[$key]) && is_scalar($param[$key]) ? trim((string) $param[$key]) : '';
    }
}
