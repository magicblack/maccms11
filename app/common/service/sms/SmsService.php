<?php

declare(strict_types=1);

namespace app\common\service\sms;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Sms\SendJob;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use think\facade\Db;
use think\facade\Queue;

/**
 * 短信发送入口（阶段 10「通知体系」计划任务包 10C「短信通道」）：限频、
 * 验证码哈希+TTL+尝试次数、队列入队、失败分类，全部收在这里——照抄
 * `app\common\service\mail\MailService` 的既定分工，控制器/后续调用方只
 * 调用本类的公开方法，不直接碰 `msg` 表或 `SmsDriverInterface`。
 *
 * **发送一律走队列**（`sms.send`，v11 取舍 2；队列命名照
 * `docs/contracts/conventions.md` 第 7 节 `<domain>.<action>` 格式，与
 * 10B `mail.send` 同一套约定——计划原文写的 `notify.sms` 是早于 10B 落地
 * 前的旧措辞，10B 已经用 `mail.send` 取代了计划里的 `notify.mail`，这里
 * 延续 10B 实际确立的命名先例，避免两个通道用两套不一致的队列命名规则）：
 * `enqueueVerificationCode()` 只负责校验、限频、写 `msg` 台账、入队，真正
 * 调用 `SmsDriverInterface::send()` 的是 `deliver()`——只有
 * `app\common\job\Sms\SendJob` 调用它。
 */
final class SmsService
{
    /** `msg.type`：1=短信（0=邮件，见 `MailService`）。 */
    private const TYPE_SMS = 1;

    public const SCENE_REGISTER      = 'register';
    public const SCENE_BIND          = 'bind';
    public const SCENE_FIND_PASSWORD = 'find_password';

    /** @var array<int, string> */
    private const VERIFY_SCENES = [self::SCENE_REGISTER, self::SCENE_BIND, self::SCENE_FIND_PASSWORD];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly AliyunSmsDriver $aliyunDriver,
        private readonly TencentSmsDriver $tencentDriver,
        private readonly TencentV5SmsDriver $tencentV5Driver,
    ) {
    }

    /**
     * 发一个验证码到 `$target`（手机号），`$scene` 决定用哪个模板 code
     * （`register`/`bind`/`find_password`，对齐 v10 三个短信模板
     * `tpl_code_reg`/`tpl_code_bind`/`tpl_code_findpass`）。
     *
     * 同一 `(target, scene)` 的旧码在发新码后立即失效（`consumed_at` 置
     * 当前时间）——scene 内隔离，同 `MailService::enqueueVerificationCode()`
     * 既定语义。
     *
     * @throws ApiException sms_not_configured（驱动为空）/ too_many_requests（单目标限频或全站每小时上限）/ validation_failed（scene 不在登记集合内）
     */
    public function enqueueVerificationCode(string $target, string $scene): void
    {
        if (!in_array($scene, self::VERIFY_SCENES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg = $this->configService->get('sms');

        // ：驱动为空 = 未启用，同 v10 `mac_send_sms()` 先判 `sms.type` 直接返回 9005，不限频、不写台账、不入队。
        if ((string) $cfg['driver'] === '') {
            throw new ApiException(ErrorCode::SmsNotConfigured);
        }

        $this->rateLimiter->assert('sms_verify_code', $target, (int) $cfg['verify_code_rate_max'], (int) $cfg['verify_code_rate_window']);
        $this->rateLimiter->assert('sms_hourly', 'global', (int) $cfg['hourly_limit'], 3600);

        $code     = self::generateCode();
        $codeHash = hash('sha256', $code);
        $now      = date('Y-m-d H:i:s');
        $expires  = date('Y-m-d H:i:s', time() + (int) $cfg['verify_code_ttl_seconds']);

        Db::name('msg')
            ->where(['target' => $target, 'scene' => $scene, 'type' => self::TYPE_SMS])
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now]);

        $templateCode = self::templateCodeForScene($cfg, $scene);

        $msgId = (int) Db::name('msg')->insertGetId([
            'user_id'     => 0,
            'type'        => self::TYPE_SMS,
            'scene'       => $scene,
            'status'      => 0,
            'target'      => $target,
            'code'        => $codeHash,
            'content'     => mb_substr(sprintf('scene=%s template=%s', $scene, $templateCode), 0, 255),
            'created_at'  => $now,
            'expires_at'  => $expires,
            'attempts'    => 0,
            'consumed_at' => null,
        ]);

        $this->pushSendJob($msgId, $target, $templateCode, ['code' => $code]);
    }

    /**
     * 校验验证码。成功即把该行标记 `consumed_at`（一次性，不能重放）；
     * 失败递增 `attempts`，达到 `verify_code_max_attempts` 时同样标记
     * `consumed_at`（作废）。不区分具体失败原因，统一
     * `sms_verify_code_invalid`——同 `MailService::verifyCode()` 既定口径。
     *
     * @throws ApiException sms_verify_code_invalid
     */
    public function verifyCode(string $target, string $scene, string $code): void
    {
        $cfg         = $this->configService->get('sms');
        $maxAttempts = (int) $cfg['verify_code_max_attempts'];

        /** @var array<string, mixed>|null $row */
        $row = Db::name('msg')
            ->where(['target' => $target, 'scene' => $scene, 'type' => self::TYPE_SMS])
            ->whereNull('consumed_at')
            ->order('id', 'desc')
            ->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::SmsVerifyCodeInvalid);
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            Db::name('msg')->where('id', $row['id'])->update(['consumed_at' => date('Y-m-d H:i:s')]);

            throw new ApiException(ErrorCode::SmsVerifyCodeInvalid);
        }

        if (hash_equals((string) $row['code'], hash('sha256', $code))) {
            Db::name('msg')->where('id', $row['id'])->update(['consumed_at' => date('Y-m-d H:i:s')]);

            return;
        }

        $attempts = (int) $row['attempts'] + 1;
        $update   = ['attempts' => $attempts];
        if ($attempts >= $maxAttempts) {
            $update['consumed_at'] = date('Y-m-d H:i:s');
        }
        Db::name('msg')->where('id', $row['id'])->update($update);

        throw new ApiException(ErrorCode::SmsVerifyCodeInvalid);
    }

    /**
     * `app\common\job\Sms\SendJob` 专用：真正调用 `SmsDriverInterface::send()`。
     * 驱动选择按 `config.sms.driver` 显式 `match()`（`resolveDriver()`），
     * 不做配置值拼类名的动态实例化。
     *
     * @param array<int|string, string> $params
     *
     * @throws BlockedUrlException
     * @throws NetworkException
     */
    public function deliver(int $msgId, string $to, string $templateCode, array $params): void
    {
        $cfg = $this->configService->get('sms');

        $driver = $this->resolveDriver((string) $cfg['driver']);

        $smsConfig = new SmsConfig(
            accessKeyId: (string) $cfg['access_key_id'],
            accessKeySecret: (string) $cfg['access_key_secret'],
            signName: (string) $cfg['sign_name'],
            appId: (string) $cfg['app_id'],
            appKey: (string) $cfg['tencent_v5_appkey'],
        );

        $driver->send($smsConfig, new SmsMessage($to, $templateCode, $params));

        Db::name('msg')->where('id', $msgId)->update(['status' => 1]);
    }

    public function markFailed(int $msgId, string $reason): void
    {
        Db::name('msg')->where('id', $msgId)->update([
            'content' => mb_substr('[failed] ' . $reason, 0, 255),
        ]);
    }

    /**
     * `POST /admin/config/sms/test`（阶段 13「系统设置与外部整合」任务包
     * 13C）：连通性测试，同步发送（不入队，站长需要立即拿到结果）、不写
     * `msg` 台账（不是一次真实的业务发信）。直接复用 `deliver()` 同款的
     * 驱动解析与凭据组装逻辑，只返回成功/失败与失败原因分类，不回显任何
     * 凭据——同 `MailService::testConnection()` 既定口径（`admin-sms.md`
     * 原先记录的"范围取舍：不做连通性测试端点"由本包补齐）。
     *
     * `$templateCode`/`$params` 由调用方传入而非固定读某个场景的配置——
     * 服务商模板正文登记在控制台，站长测试时用哪个已报备模板、带什么变量
     * 由站长自己决定，不替他猜。
     *
     * @param array<int|string, string> $params
     *
     * @return array{ok: bool, reason: string}
     */
    public function testConnection(int $adminId, string $to, string $templateCode, array $params): array
    {
        $cfg = $this->configService->get('sms');

        $this->rateLimiter->assert('sms_config_test', 'admin:' . $adminId, (int) $cfg['test_rate_max'], (int) $cfg['test_rate_window']);

        if ((string) $cfg['driver'] === '') {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        try {
            $driver = $this->resolveDriver((string) $cfg['driver']);
        } catch (ApiException) {
            return ['ok' => false, 'reason' => 'driver_invalid'];
        }

        $smsConfig = new SmsConfig(
            accessKeyId: (string) $cfg['access_key_id'],
            accessKeySecret: (string) $cfg['access_key_secret'],
            signName: (string) $cfg['sign_name'],
            appId: (string) $cfg['app_id'],
            appKey: (string) $cfg['tencent_v5_appkey'],
        );

        try {
            $driver->send($smsConfig, new SmsMessage($to, $templateCode, $params));
        } catch (BlockedUrlException) {
            return ['ok' => false, 'reason' => 'host_blocked'];
        } catch (NetworkException $e) {
            return ['ok' => false, 'reason' => self::reasonForKind($e->kind)];
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private static function templateCodeForScene(array $cfg, string $scene): string
    {
        $field = match ($scene) {
            self::SCENE_REGISTER      => 'template_code_register',
            self::SCENE_BIND          => 'template_code_bind',
            self::SCENE_FIND_PASSWORD => 'template_code_find_password',
            default                   => throw new ApiException(ErrorCode::ValidationFailed),
        };

        return (string) $cfg[$field];
    }

    /**
     * @throws ApiException sms_driver_invalid
     */
    private function resolveDriver(string $driver): SmsDriverInterface
    {
        return match ($driver) {
            SmsDriverRegistry::DRIVER_ALIYUN     => $this->aliyunDriver,
            SmsDriverRegistry::DRIVER_TENCENT    => $this->tencentDriver,
            SmsDriverRegistry::DRIVER_TENCENT_V5 => $this->tencentV5Driver,
            default                              => throw new ApiException(ErrorCode::SmsDriverInvalid),
        };
    }

    /**
     * @param array<int|string, string> $params
     */
    private function pushSendJob(int $msgId, string $to, string $templateCode, array $params): void
    {
        Queue::push(SendJob::class, [
            'msg_id'        => $msgId,
            'to'            => $to,
            'template_code' => $templateCode,
            'params'        => $params,
        ], 'sms.send');
    }

    private static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private static function reasonForKind(NetworkErrorKind $kind): string
    {
        return match ($kind) {
            NetworkErrorKind::Timeout          => 'timeout',
            NetworkErrorKind::ClientError      => 'client_error',
            NetworkErrorKind::ServerError      => 'server_error',
            NetworkErrorKind::ConnectionFailed => 'connection_failed',
        };
    }
}
