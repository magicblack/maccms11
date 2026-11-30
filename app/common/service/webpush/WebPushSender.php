<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;
use RuntimeException;

/**
 * 单条 Web Push 投递（阶段 10「通知体系」计划任务包 10D）：把「一个
 * `push_subscription` + 一份通知 payload」组装成一次带 VAPID 鉴权、
 * `aes128gcm` 加密正文的 HTTP POST，交给可注入的 `PushTransportInterface`
 * 发出。`app\common\job\Notify\PushJob` 按 `NetworkErrorKind` 分类处理本类
 * 抛出的异常（同 8B 定下的重试口径）。
 *
 * 发送目标 `endpoint` 先经 `SafeHttpClient::validateForSend()` 过 SSRF
 * 校验（v11 取舍 8）——不复用 `SafeHttpClient::get()`/`post()`（后者不存在，
 * 见 `PushTransportInterface` 类文档），只复用其地址判定这一步。
 */
final class WebPushSender
{
    private const CONNECT_TIMEOUT = 5.0;
    private const TOTAL_TIMEOUT   = 10.0;

    /** 推送服务收到消息后为订阅方保留的最长时间（秒）。 */
    private const TTL_SECONDS = 4 * 3600;

    public function __construct(
        private readonly SafeHttpClient $safeHttpClient,
        private readonly PushTransportInterface $transport = new CurlPushTransport(),
    ) {
    }

    /**
     * @param array{endpoint: string, p256dh: string, auth: string} $subscription
     * @param array<string, mixed>                                  $payload
     * @param array<string, mixed>                                  $vapidConfig `ConfigService::get('webpush')` 的返回值
     *
     * @throws PushSubscriptionGoneException 404/410：订阅已失效，调用方应删除该行
     * @throws NetworkException              Timeout/ServerError/ConnectionFailed 可重试；ClientError（除 404/410 外的 4xx）不可重试
     * @throws \app\common\service\http\BlockedUrlException 订阅级不可重试：`endpoint` 命中 SSRF 拦截（私网/回环/保留地址或非法协议）
     * @throws RuntimeException              订阅级不可重试：`p256dh`/`auth` 格式无效导致加密失败；
     *                                        或批次级：VAPID 密钥未配置/格式无效（见 {@see assertVapidConfigured()}，
     *                                        调用方应在循环外先调一次，让配置性错误整批失败，不要落进
     *                                        per-item 捕获里被误判成"这条订阅有问题"）
     */
    public function send(array $subscription, array $payload, array $vapidConfig): void
    {
        $vapidPrivateKey = $this->assertVapidConfigured($vapidConfig);
        $vapidPublicKey  = (string) $vapidConfig['vapid_public_key'];
        $vapidSubject    = (string) $vapidConfig['vapid_subject'];
        $endpoint        = $subscription['endpoint'];

        [, $host, $ip] = $this->safeHttpClient->validateForSend($endpoint);

        $body = WebPushEncryptor::encrypt(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $subscription['p256dh'],
            $subscription['auth'],
        );

        $jwt = VapidTokenBuilder::build($vapidPrivateKey, $vapidSubject, $endpoint);

        $headers = [
            'Authorization'    => sprintf('vapid t=%s, k=%s', $jwt, $vapidPublicKey),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type'     => 'application/octet-stream',
            'TTL'              => (string) self::TTL_SECONDS,
        ];

        $response = $this->transport->send($endpoint, $host, $ip, $headers, $body, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);

        $status = $response->status;

        if ($status >= 200 && $status < 300) {
            return;
        }

        if ($status === 404 || $status === 410) {
            throw new PushSubscriptionGoneException(sprintf('订阅已失效（HTTP %d）：%s', $status, $endpoint));
        }

        if ($status >= 500) {
            throw NetworkException::serverError($endpoint, $status);
        }

        // 其余 4xx（400/401/403/413 等）：请求本身被拒绝，不是"暂时拿不到
        // 响应"，同 `NetworkErrorKind::ClientError` 语义，不重试。
        throw NetworkException::clientError($endpoint, $status);
    }

    /**
     * 校验 `config.webpush` 的 VAPID 密钥是否配置齐全、格式有效，返回解码
     * 后的私钥 PEM。独立审核 P0 返工：`app\common\job\Notify\PushJob` 必须
     * 在批次循环**开始前**单独调一次本方法（不在 per-item try/catch 内），
     * 让"整批共用的配置没配好"在第一步就让整个批次失败，不会被循环内
     * 「订阅级不可重试错误」的捕获逻辑误判成"这条订阅有问题"——否则一个
     * 格式错误的 VAPID 私钥会导致批次里每一条合法订阅都在
     * {@see \app\common\service\webpush\VapidTokenBuilder::build()} 签名失败，
     * 被逐条误删。
     *
     * @param array<string, mixed> $vapidConfig `ConfigService::get('webpush')` 的返回值
     *
     * @throws RuntimeException VAPID 公钥/私钥未配置、私钥不是合法的 base64 编码、
     *                          或解码后不是合法的 PEM 私钥
     */
    public function assertVapidConfigured(array $vapidConfig): string
    {
        $vapidPublicKey        = (string) $vapidConfig['vapid_public_key'];
        $vapidPrivateKeyStored = (string) $vapidConfig['vapid_private_key'];

        if (trim($vapidPrivateKeyStored) === '' || trim($vapidPublicKey) === '') {
            throw new RuntimeException('config.webpush 未配置 VAPID 密钥');
        }

        // `ConfigService` 的通用 `string` 类型字段不允许控制字符（含换行，
        // 见 `ConfigService::isValidString()`/`FormatCharGuard`，防日志注入/
        // 打乱 JSON 输出的通用规则，对全部 scope 一视同仁），而 PEM 格式的
        // EC 私钥本身必然带换行——因此 `config.webpush.vapid_private_key`
        // 存的是 **base64 编码后的 PEM**（单行），这里解码还原成
        // `openssl_sign()` 认识的真正 PEM。管理员生成密钥时需要额外做一次
        // `base64`（契约文档 `docs/contracts/api-push.md` 给了完整命令），
        // 不是本类的临时权宜——ConfigService 是全仓库共用的通用配置组件，
        // 不为这一个字段专门开控制字符白名单特例。
        $vapidPrivateKey = (string) base64_decode($vapidPrivateKeyStored, true);
        if ($vapidPrivateKey === '') {
            throw new RuntimeException('config.webpush.vapid_private_key 不是合法的 base64 编码');
        }

        // 顺带校验私钥本身是可解析的 PEM——不只是"非空 base64"。管理员填了
        // 格式错误但恰好通过上面两项检查的私钥时，若不在这里拦下来，后面
        // 每一条订阅都会在 VapidTokenBuilder::build() 签名失败，被
        // PushJob 的 per-item 捕获误判成"这条订阅有问题"逐个删除合法订阅。
        if (@openssl_pkey_get_private($vapidPrivateKey) === false) {
            throw new RuntimeException('config.webpush.vapid_private_key 不是合法的 PEM 私钥');
        }

        return $vapidPrivateKey;
    }
}
