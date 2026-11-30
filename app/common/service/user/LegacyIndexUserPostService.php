<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\captcha\LegacyCaptchaSession;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyCashApiService;
use app\common\service\legacyapi\LegacyCsrfGuard;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\points\PointsLedgerService;
use app\common\service\trade\CashService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\trade\MallOrderService;
use app\common\service\UserAuthService;
use app\common\service\UserBindService;
use app\common\service\UserFindPasswordService;
use app\common\service\UserPortraitService;
use app\common\service\UserProfileService;
use app\common\util\LegacyApiEnvelope;
use app\common\util\LegacyJumpPage;
use app\Request;
use think\facade\Db;
use think\file\UploadedFile;
use think\Response;

/**
 * v10 前台 `index.php/user/<动作>` 的表单提交：转换后的 v10 模板把注册、
 * 找回密码、资料、绑定、头像、升级、提现、商城兑换的表单 POST 到这些旧地址。业务全部委托既有 Service，本类只解析 v10 参数、
 * 按 v10 的判断顺序拼回 `{code,msg}` 信封；未登录的整页跳转由控制器（`MemberPageGuard`）完成。
 *
 * 与 v10 的偏离见 「偏离」一节。
 */
final class LegacyIndexUserPostService
{
    /** v10 `upgrade()` 认的时长档位（`model/User.php:1050`）。 */
    private const UPGRADE_LONGS = ['day', 'week', 'month', 'year'];

    /** v10 `upgrade()`：`group_id < 3` 不是自定义收费会员组（1 游客、2 普通会员）。 */
    private const MIN_PAID_GROUP_ID = 3;

    /** v10 前台 Cookie 有效期（`model/User.php:768-773`）。 */
    private const COOKIE_TTL = 2592000;

    public function __construct(
        private readonly LegacyUserService $legacyUserService,
        private readonly UserAuthService $userAuthService,
        private readonly UserFindPasswordService $findPasswordService,
        private readonly UserProfileService $profileService,
        private readonly UserBindService $bindService,
        private readonly UserPortraitService $portraitService,
        private readonly GroupUpgradeService $groupUpgradeService,
        private readonly CashService $cashService,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly MallOrderService $mallOrderService,
        private readonly LegacyCaptchaSession $captchaSession,
        private readonly ConfigService $configService,
    ) {
    }

    /** `reg`（`User.php:498-512`）。 */
    public function reg(Request $request): Response
    {
        return $this->legacyUserService->indexRegister($request);
    }

    /** `reg_msg`（`User.php:525-530` → `model/User.php::reg_msg()`/`send_msg()`，`type=3`）。 */
    public function regMsg(Request $request): Response
    {
        [$ac, $to] = self::acTo($request);
        if ($ac === null || $to === '') {
            return LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err'));
        }

        return $this->sendMsg(fn () => $this->userAuthService->sendRegisterCode($ac, $to));
    }

    /**
     * `regcheck`（`User.php:486-496`）：通过回 `{"code":1,"msg":"ok"}`；不通过时 v10 回的是被检查的字符串本身（纯文本）。
     */
    public function regcheck(Request $request): Response
    {
        $t   = htmlspecialchars(urldecode(trim((string) $request->param('t', ''))));
        $str = htmlspecialchars(urldecode(trim((string) $request->param('str', ''))));

        $check = match ($t) {
            'user_name'  => fn () => $this->userAuthService->registerCheck('name', $str, null),
            'user_email' => fn () => $this->userAuthService->registerCheck('email', $str, null),
            'verify'     => fn () => $this->userAuthService->registerCheck('captcha', $str, $this->captchaSession->captchaId($request)),
            default      => null,
        };

        try {
            if ($check !== null) {
                $check();
            }
        } catch (ApiException) {
            return Response::create($str, 'html');
        }

        return LegacyApiEnvelope::fail(1, 'ok');
    }

    /** `findpass`（`User.php:570-579` → `model/User.php::findpass()`）：密保问答找回。 */
    public function findpass(Request $request): Response
    {
        $name     = trim((string) $request->param('user_name', ''));
        $question = trim((string) $request->param('user_question', ''));
        $answer   = trim((string) $request->param('user_answer', ''));
        $pwd      = trim((string) $request->param('user_pwd', ''));
        $pwd2     = trim((string) $request->param('user_pwd2', ''));
        $verify   = trim((string) $request->param('verify', ''));

        foreach ([$name, $question, $answer, $pwd, $pwd2, $verify] as $value) {
            if ($value === '' || $value === '0') {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
            }
        }

        try {
            $this->findPasswordService->findByQuestion($name, $question, $answer, $pwd, $pwd2, $this->captchaSession->captchaId($request), $verify);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CaptchaInvalid, ErrorCode::CaptchaServiceUnavailable => LegacyApiEnvelope::fail(1002, LegacyLang::t('verify_err')),
                ErrorCode::ValidationFailed                                     => LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/pass_not_same_pass2')),
                ErrorCode::PasswordTooWeak                                      => LegacyApiEnvelope::fail(1003, LegacyLang::t('legacy/pass_weak')),
                ErrorCode::FindPasswordAnswerMismatch                           => LegacyApiEnvelope::fail(1004, LegacyLang::t('model/user/findpass_not_found')),
                default                                                         => LegacyApiEnvelope::fail(1005, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/findpass_ok'));
    }

    /** `findpass_msg`（`User.php:581-591` → `send_msg()`，`type=2`）。 */
    public function findpassMsg(Request $request): Response
    {
        [$ac, $to] = self::acTo($request);
        if ($ac === null || $to === '') {
            return LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err'));
        }

        return $this->sendMsg(fn () => $this->findPasswordService->sendCode($ac, $to), $ac);
    }

    /**
     * `findpass_reset`（`User.php:593-600` → `model/User.php::findpass_reset()`）：目标取 `user_email`，为空再取 `to`；
     * `ac` 不是 `email` 一律按手机处理（v10 的 `else` 分支）。
     */
    public function findpassReset(Request $request): Response
    {
        $to = trim((string) $request->param('user_email', ''));
        if ($to === '') {
            $to = trim((string) $request->param('to', ''));
        }
        $ac   = (string) $request->param('ac', '') === 'email' ? 'email' : 'phone';
        $code = trim((string) $request->param('code', ''));
        $pwd  = trim((string) $request->param('user_pwd', ''));
        $pwd2 = trim((string) $request->param('user_pwd2', ''));

        if (strlen($pwd) < 6) {
            return LegacyApiEnvelope::fail(2002, LegacyLang::t('model/user/pass_length_err'));
        }
        if ($pwd !== $pwd2) {
            return LegacyApiEnvelope::fail(2003, LegacyLang::t('model/user/pass_not_same_pass2'));
        }
        if ($to === '' || $code === '') {
            return LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err'));
        }
        if ($ac === 'email' && preg_match('/\w+([-+.]\w+)*@\w+([-.]\w+)*\.\w+([-.]\w+)*/', $to) !== 1) {
            return LegacyApiEnvelope::fail(2005, LegacyLang::t('model/user/email_format_err'));
        }
        if ($ac === 'phone' && preg_match('/^1{1}\d{10}$/', $to) !== 1) {
            return LegacyApiEnvelope::fail(2007, LegacyLang::t('model/user/phone_format_err'));
        }

        try {
            $this->findPasswordService->resetByCode($ac, $to, $code, $pwd, $pwd2);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::NotFound => $ac === 'email'
                    ? LegacyApiEnvelope::fail(2006, LegacyLang::t('model/user/email_err'))
                    : LegacyApiEnvelope::fail(2008, LegacyLang::t('model/user/phone_err')),
                ErrorCode::PasswordTooWeak                                                                     => LegacyApiEnvelope::fail(2002, LegacyLang::t('legacy/pass_weak')),
                ErrorCode::MailVerifyCodeInvalid, ErrorCode::SmsVerifyCodeInvalid, ErrorCode::ValidationFailed => LegacyApiEnvelope::fail(9002, LegacyLang::t('model/user/msg_not_found')),
                default                                                                                        => LegacyApiEnvelope::fail(2009, LegacyLang::t('model/user/pass_reset_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/pass_reset_ok'));
    }

    /**
     * `info`（`User.php:465-484` → `model/User.php::info()`）：结果用 `success()`/`error()` 跳转（AJAX 时是 JSON）。
     * 昵称非空才改；`user_qq` 在场就写（空串即清空）；密保问答只在表单带了时才写（偏离 4：v10 默认资料页不带这两项，
     * v10 每次保存都把密保清空）。改密时原密码、两次新密码按 v10 顺序判断，资料与改密同一事务。
     */
    public function info(Request $request, User $user): Response
    {
        if (LegacyCsrfGuard::check($request) !== null) {
            return LegacyJumpPage::error($request, LegacyLang::t('param_err'));
        }

        $param  = (array) $request->param();
        $pwdOld = trim((string) ($param['user_pwd'] ?? ''));
        $pwd1   = trim((string) ($param['user_pwd1'] ?? ''));
        $pwd2   = trim((string) ($param['user_pwd2'] ?? ''));
        $change = $pwdOld !== '' || $pwd1 !== '' || $pwd2 !== '';

        if ($change) {
            if ($pwdOld === '') {
                return LegacyJumpPage::error($request, LegacyLang::t('model/user/input_old_pass'));
            }
            if ($pwd1 === '' || $pwd2 === '') {
                return LegacyJumpPage::error($request, LegacyLang::t('model/user/input_require'));
            }
            if ($pwd1 !== $pwd2) {
                return LegacyJumpPage::error($request, LegacyLang::t('model/user/pass_not_same_pass2'));
            }
        }

        $profile = [];
        if (!empty($param['user_nick_name'])) {
            $profile['nick_name'] = trim((string) $param['user_nick_name']);
        }
        if (array_key_exists('user_qq', $param)) {
            $profile['qq'] = trim((string) $param['user_qq']);
        }
        if (array_key_exists('user_question', $param) || array_key_exists('user_answer', $param)) {
            $profile['question'] = trim((string) ($param['user_question'] ?? ''));
            $profile['answer']   = trim((string) ($param['user_answer'] ?? ''));
        }

        try {
            Db::transaction(function () use ($user, $profile, $change, $pwdOld, $pwd2): void {
                if ($profile !== []) {
                    $this->profileService->updateProfile($user, $profile);
                }
                if ($change) {
                    $this->profileService->changePassword($user, $pwdOld, $pwd2);
                }
            });
        } catch (ApiException $e) {
            return LegacyJumpPage::error($request, match ($e->code()) {
                ErrorCode::OldPasswordIncorrect => LegacyLang::t('model/user/old_pass_err'),
                ErrorCode::PasswordTooWeak      => LegacyLang::t('legacy/new_pass_weak'),
                ErrorCode::TooManyRequests      => LegacyLang::t('legacy/rate_limited'),
                default                         => LegacyLang::t('param_err'),
            });
        }

        return LegacyJumpPage::success($request, LegacyLang::t('save_ok'));
    }

    /** `bindmsg`（`User.php:415-424` → `send_msg()`，`type=1`）。 */
    public function bindmsg(Request $request, User $user): Response
    {
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        [$ac, $to] = self::acTo($request);
        if ($ac === null || $to === '') {
            return LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err'));
        }

        return $this->sendMsg(fn () => $this->bindService->sendCode($user, $ac, $to));
    }

    /** `bind`（`User.php:426-448` → `model/User.php::bind()`）：当前密码 → 验证码 → 转移绑定。 */
    public function bind(Request $request, User $user): Response
    {
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        $pwd = trim((string) $request->param('user_pwd', ''));
        if ($pwd === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('model/user/input_old_pass'));
        }
        [$ac, $to] = self::acTo($request);
        $code      = trim((string) $request->param('code', ''));
        // 参数不全时传空渠道：`bind()` 先判当前密码、再判渠道（9001），与 v10 `bind()` → `check_msg()` 同序。
        $complete = $ac !== null && $to !== '' && $code !== '';

        try {
            $this->bindService->bind($user, $complete ? $ac : '', $to, $code, $pwd);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::OldPasswordIncorrect => LegacyApiEnvelope::fail(1002, LegacyLang::t('model/user/old_pass_err')),
                ErrorCode::TooManyRequests      => LegacyApiEnvelope::fail(1020, LegacyLang::t('legacy/rate_limited')),
                ErrorCode::EmailHostNotAllowed  => LegacyApiEnvelope::fail(1001, LegacyLang::t('model/user/email_host_not_allowed')),
                ErrorCode::ValidationFailed     => LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err')),
                default                         => LegacyApiEnvelope::fail(9002, LegacyLang::t('model/user/msg_not_found')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/update_bind_ok'));
    }

    /** `unbind`（`User.php:450-463` → `model/User.php::unbind()`）：`ac` → 当前密码 → 清空。 */
    public function unbind(Request $request, User $user): Response
    {
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        $ac = (string) $request->param('ac', '');
        if (!in_array($ac, ['email', 'phone'], true)) {
            return LegacyApiEnvelope::fail(2001, LegacyLang::t('param_err'));
        }
        $pwd = trim((string) $request->param('user_pwd', ''));
        if ($pwd === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('model/user/input_old_pass'));
        }

        try {
            $this->bindService->unbind($user, $ac, $pwd);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::OldPasswordIncorrect => LegacyApiEnvelope::fail(1002, LegacyLang::t('model/user/old_pass_err')),
                ErrorCode::TooManyRequests      => LegacyApiEnvelope::fail(1020, LegacyLang::t('legacy/rate_limited')),
                default                         => LegacyApiEnvelope::fail(2002, LegacyLang::t('param_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/update_unbind_ok'));
    }

    /**
     * `portrait` 的 POST（`User.php:533-568`）：开关关闭回 `code=0`；`op=remove` 过 CSRF 后清空头像、回默认图；
     * 否则上传 `file`（偏离 6：存储走 {@see UserPortraitService}，不落本地磁盘）。成功信封 `{code:1,msg,file}`。
     */
    public function portrait(Request $request, User $user): Response
    {
        if ($this->configService->get('user')['portrait_status'] !== true) {
            return LegacyApiEnvelope::fail(0, LegacyLang::t('index/portrait_tip1'));
        }

        if ((string) $request->param('op', '') === 'remove') {
            if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
                return $csrf;
            }
            $this->portraitService->remove($user);
            $file = LegacyUserPortrait::of('');

            return json(['code' => 1, 'msg' => LegacyLang::t('del_ok'), 'file' => $file])
                ->cookie('user_portrait', $file, ['expire' => self::COOKIE_TTL]);
        }

        $upload = $request->file('file');
        if (!$upload instanceof UploadedFile) {
            return LegacyApiEnvelope::fail(0, LegacyLang::t('admin/upload/upload_faild'));
        }

        try {
            $result = $this->portraitService->upload($user, $upload);
        } catch (ApiException $e) {
            return LegacyApiEnvelope::fail(0, LegacyLang::t(match ($e->code()) {
                ErrorCode::PortraitDisabled   => 'index/portrait_tip1',
                ErrorCode::UploadExtForbidden => 'admin/upload/forbidden_ext',
                default                       => 'admin/upload/upload_faild',
            }));
        }

        return json(['code' => 1, 'msg' => LegacyLang::t('admin/upload/upload_success'), 'file' => $result['portrait']])
            ->cookie('user_portrait', $result['portrait'], ['expire' => self::COOKIE_TTL]);
    }

    /**
     * `upgrade` 的 POST（`User.php:738-748` → `model/User.php::upgrade()`）：时长 1001 → 组号 1002 → 组不存在 1003 →
     * 组关闭 1004 → 积分 1005；成功写 `group_id`/`group_name` Cookie。每次提交都是一次独立购买（v10 没有幂等）。
     */
    public function upgrade(Request $request, User $user): Response
    {
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        $groupId = (int) $request->param('group_id', 0);
        $long    = (string) $request->param('long', '');

        if (!in_array($long, self::UPGRADE_LONGS, true)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/illegal_operation'));
        }
        if ($groupId < self::MIN_PAID_GROUP_ID) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('model/user/select_diy_group_err'));
        }
        $status = $this->groupUpgradeService->groupStatus($groupId);
        if ($status === null) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/group_not_found'));
        }
        if ($status === 0) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('model/user/group_is_close'));
        }

        try {
            $this->groupUpgradeService->upgrade($user->id, $groupId, $long, 'legacy_upgrade:' . bin2hex(random_bytes(12)));
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1005, LegacyLang::t('model/user/potins_not_enough')),
                ErrorCode::GroupUpgradeInvalid       => LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/group_not_found')),
                default                              => LegacyApiEnvelope::fail(1009, LegacyLang::t('model/user/update_group_err')),
            };
        }

        return self::withGroupCookies(LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/update_group_ok')), $groupId);
    }

    /**
     * `cash` 的 POST（`User.php:1174-1185` → `model/Cash.php::saveData()`）：开关 1005 → 收款信息必填 1001 → 下限 1006 →
     * 余额 1007（v10 必填排在余额之后，只在多项同时不合格时先报哪一条有差别）。金额换算、冻结同 `api.php/cash/create`
     * （{@see CashService::applyByMoney()}）。
     */
    public function cash(Request $request, User $user): Response
    {
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        $money     = (float) $request->param('cash_money', 0);
        $bankName  = htmlspecialchars(urldecode(trim((string) $request->param('cash_bank_name', ''))));
        $bankNo    = htmlspecialchars(urldecode(trim((string) $request->param('cash_bank_no', ''))));
        $payeeName = htmlspecialchars(urldecode(trim((string) $request->param('cash_payee_name', ''))));

        $cfg = $this->cashService->legacyConfig();
        if (!$cfg['status']) {
            return LegacyApiEnvelope::fail(1005, LegacyLang::t('model/cash/not_open'));
        }
        if ($bankName === '' || $bankNo === '' || $payeeName === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $this->cashService->applyByMoney($user->id, $money, $bankName, $bankNo, $payeeName);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CashDisabled              => LegacyApiEnvelope::fail(1005, LegacyLang::t('model/cash/not_open')),
                ErrorCode::CashAmountBelowMin        => LegacyApiEnvelope::fail(1006, LegacyLang::t('model/cash/min_money_err') . '：' . LegacyCashApiService::minMoneyText($cfg)),
                ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1007, LegacyLang::t('model/cash/mush_money_err')),
                default                              => LegacyApiEnvelope::fail(1004, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /** `cash_del`（`User.php:1202-1227`）：本人记录，待审核的退回冻结积分（{@see CashService::legacyDelete()}）。 */
    public function cashDel(Request $request, User $user): Response
    {
        $targets = self::delTargets($request);
        if ($targets === false) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        $this->cashService->legacyDelete($user->id, $targets);

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    /** `plog_del`（`User.php:1147-1172`）：只删本人积分流水，不改余额。 */
    public function plogDel(Request $request, User $user): Response
    {
        $targets = self::delTargets($request);
        if ($targets === false) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        $this->pointsLedgerService->deleteOwnLedger($user->id, $targets);

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    /**
     * `ajax_mall_exchange`（`User.php:1127-1145` → `model/MallOrder.php::exchange()`）：非 POST 1001 → CSRF → 兑换；
     * 成功 `info` = `{order_id, delivery}`，VIP 商品另写 `group_id`/`group_name` Cookie。
     */
    public function ajaxMallExchange(Request $request, User $user): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        if (($csrf = LegacyCsrfGuard::check($request)) !== null) {
            return $csrf;
        }
        $goodsId  = (int) $request->post('goods_id', 0);
        $quantity = max(1, (int) $request->post('quantity', 1));
        if ($goodsId < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $order = $this->mallOrderService->redeem($user->id, $goodsId, $quantity);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::MallGoodsUnavailable                               => LegacyApiEnvelope::fail(1002, LegacyLang::t('mall/goods_not_available')),
                ErrorCode::ValidationFailed, ErrorCode::MallStockInsufficient => LegacyApiEnvelope::fail(1004, LegacyLang::t('mall/stock_not_enough')),
                ErrorCode::PointsInsufficientBalance                          => LegacyApiEnvelope::fail(1006, LegacyLang::t('mall/points_not_enough')),
                ErrorCode::MallCardStockEmpty                                 => LegacyApiEnvelope::fail(2001, LegacyLang::t('mall/card_stock_empty')),
                default                                                       => LegacyApiEnvelope::fail(2001, LegacyLang::t('mall/exchange_fail')),
            };
        }

        /** @var array<string, mixed> $delivery */
        $delivery = (array) ($order['delivery'] ?? []);
        if (($delivery['type'] ?? '') === 'vip') {
            $delivery = self::v10VipDelivery($delivery);
        }
        $response = LegacyApiEnvelope::ok(['order_id' => (int) $order['id'], 'delivery' => $delivery], LegacyLang::t('mall/exchange_ok'));

        return ($delivery['type'] ?? '') === 'vip' ? self::withGroupCookies($response, (int) $delivery['group_id']) : $response;
    }

    /**
     * v10 `send_msg()` 的结果映射：限频 9002、邮箱域名 1001、目标未登记 2006/2008（偏离 2）、其余发送失败 9009。
     *
     * @param callable(): void $send
     */
    private function sendMsg(callable $send, ?string $notFoundChannel = null): Response
    {
        try {
            $send();
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::ValidationFailed    => LegacyApiEnvelope::fail(9001, LegacyLang::t('param_err')),
                ErrorCode::TooManyRequests     => LegacyApiEnvelope::fail(9002, LegacyLang::t('model/user/do_not_send_frequently')),
                ErrorCode::EmailHostNotAllowed => LegacyApiEnvelope::fail(1001, LegacyLang::t('model/user/email_host_not_allowed')),
                ErrorCode::NotFound            => $notFoundChannel === 'email'
                    ? LegacyApiEnvelope::fail(2006, LegacyLang::t('model/user/email_err'))
                    : LegacyApiEnvelope::fail(2008, LegacyLang::t('model/user/phone_err')),
                default => LegacyApiEnvelope::fail(9009, LegacyLang::t('model/user/msg_send_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/msg_send_ok'));
    }

    /**
     * v10 `send_msg()`/`check_msg()` 的 `ac` 白名单与 `to`（`htmlspecialchars(urldecode(trim()))`）。
     *
     * @return array{0: 'email'|'phone'|null, 1: string}
     */
    private static function acTo(Request $request): array
    {
        $ac = (string) $request->param('ac', '');

        return [
            in_array($ac, ['email', 'phone'], true) ? $ac : null,
            htmlspecialchars(urldecode(trim((string) $request->param('to', '')))),
        ];
    }

    /**
     * v10 `plog_del`/`cash_del` 的 `ids`/`all`：两者都空回 `false`；`all=1` 回 `null`（本人全部）；否则逗号分隔取绝对值整数。
     *
     * @return array<int, int>|false|null
     */
    private static function delTargets(Request $request): array|false|null
    {
        $ids = htmlspecialchars(urldecode(trim((string) $request->param('ids', ''))));
        $all = (string) $request->param('all', '');

        if (($ids === '' || $ids === '0') && ($all === '' || $all === '0')) {
            return false;
        }
        if ($all === '1') {
            return null;
        }

        $targets = [];
        foreach (explode(',', $ids) as $id) {
            $id           = abs((int) $id);
            $targets[$id] = $id;
        }

        return array_values($targets);
    }

    /**
     * v11 VIP 发货记录 → v10 `grantBenefit()` 的 `info`（`model/MallOrder.php:229`）：`user_end_time` 为时间戳，另带组名。
     *
     * @param array<string, mixed> $delivery
     *
     * @return array<string, mixed>
     */
    private static function v10VipDelivery(array $delivery): array
    {
        $groupId = (int) ($delivery['group_id'] ?? 0);
        $endAt   = (string) ($delivery['vip_end_at'] ?? '');

        return [
            'type'          => 'vip',
            'group_id'      => $groupId,
            'days'          => (int) ($delivery['days'] ?? 0),
            'user_end_time' => $endAt !== '' ? (int) strtotime($endAt) : 0,
            'group_name'    => (string) Db::name('user_group')->where('id', $groupId)->value('name'),
        ];
    }

    private static function withGroupCookies(Response $response, int $groupId): Response
    {
        $option = ['expire' => self::COOKIE_TTL];

        return $response
            ->cookie('group_id', (string) $groupId, $option)
            ->cookie('group_name', (string) Db::name('user_group')->where('id', $groupId)->value('name'), $option);
    }
}
