<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\wechat\WechatMessageDispatchService;
use app\common\service\wechat\WechatSignatureService;
use app\common\util\ClientIp;
use think\App;
use think\facade\Log;
use think\Response;

/**
 * 微信公众号被动回复入口（`GET/POST /api/wechat`，阶段 19「微信公众号
 * 对接」计划  §4）。
 *
 * 同一个路径，GET 是微信公众平台「服务器配置」页面的一次性连通性验证
 * （`verify()`），POST 是日常消息/事件推送（`receive()`）——与既有
 * `vods`（GET）/`vods/:id/hit`（POST）等「同段不同 method」写法一致。
 * 两条路由均**不挂 `UserAuth`**（微信服务器没有本站会话），同
 * `Trade::notify()`/`OAuth::callback()` 的既有「第三方回调」范式。
 *
 * `weixin.status=false`（默认）时两个方法都直接回纯文本 `closed`，不做
 * 任何签名校验、不解析请求体（照抄 v10 `Wechat::index()` 的第一道判断，
 * 设计 §4 最后一段）。
 *
 * **维护模式**：本控制器**不在** `app\common\middleware\MaintenanceMode`
 * 的豁免清单里——这是「设计没覆盖、照 v10 行为照搬」的判断点：v10
 * `api\controller\Wechat` 继承自 `api\controller\Base`，其构造函数会先
 * 检查 `site_status`（维护模式），命中即直接返回 503 JSON、不执行
 * `Wechat::index()` 的任何逻辑（`application/api/controller/Base.php`
 * 逐行核实），也就是说 v10 本身并不豁免这个入口。这与既有的
 * `trade/pay/notify/:driver`/`ingest/:type` 豁免不同——那两处的豁免理由
 * 是「维护期间丢弃会造成资金对不上账」「对端是系统而非真人」，微信
 * Webhook 是纯被动只读回复（设计 §5.4 已核实：不落库、无副作用），维护
 * 期间丢弃不产生任何数据不一致的后果，没有同等强度的业务理由要求豁免，
 * 因此维持 v10 原有的「不豁免」。命中维护模式时，与其它未豁免的 api
 * 路由一样，由 `MaintenanceMode` 中间件统一返回 503 JSON
 * `error.site_maintenance`（微信服务器会因响应不是合法 XML/`success`
 * 而重试、最终提示故障，与 v10 返回一段 JSON 效果类似，均不是合法的
 * 微信协议响应，这一点两代行为一致，不是 v11 的新缺陷）。
 */
final class Wechat extends BaseController
{
    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly WechatSignatureService $signatureService,
        private readonly WechatMessageDispatchService $dispatchService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /api/wechat`：URL 验证握手（设计 §5.2）。签名正确原样回显
     * `echostr`（不经过 `htmlspecialchars`/`strip_tags`，设计 §1.2/§5.1
     * 已说明理由：微信服务器发什么就该原样返回什么）；签名错误/`token`
     * 未配置/参数缺失/触发限频，一律空响应体 200（照抄 v10「校验失败什么
     * 都不输出」，不报错、不泄露失败原因）。
     */
    public function verify(): Response
    {
        $config = $this->configService->get('weixin');
        if (!(bool) $config['status']) {
            return $this->plainText('closed');
        }

        $ip                                      = ClientIp::resolve($this->request);
        [$rateLimitMax, $rateLimitWindowSeconds] = $this->signatureService->resolveRateLimitParams($config);
        if ($this->signatureService->isRateLimited($ip, $rateLimitMax, $rateLimitWindowSeconds)) {
            return $this->plainText('');
        }

        /** @var array<string, mixed> $query */
        $query = (array) $this->request->get();
        if (!$this->signatureService->verifySignature((string) $config['token'], $query)) {
            return $this->plainText('');
        }

        $echostr = isset($query['echostr']) && is_scalar($query['echostr']) ? (string) $query['echostr'] : '';

        return $this->plainText($echostr);
    }

    /**
     * `POST /api/wechat`：消息/事件推送（设计 §5.3/§6/§7/§8）。验签
     * 通过前**不解析请求体**（先验签后解析，设计 §5.3/§6）；验签失败
     * （含时间戳超出容差）与触发限频一律返回纯文本 `success`（微信官方
     * 文档定义的「收到消息但不回复」合法应答），不返回错误信息、不返回
     * XML（设计 §5.5：不能让攻击者用响应差异探测出失败原因），并记一条
     * 脱敏的 Warning 日志（只记来源 IP，不记完整 query string）。
     */
    public function receive(): Response
    {
        $config = $this->configService->get('weixin');
        if (!(bool) $config['status']) {
            return $this->plainText('closed');
        }

        $ip                                      = ClientIp::resolve($this->request);
        [$rateLimitMax, $rateLimitWindowSeconds] = $this->signatureService->resolveRateLimitParams($config);
        if ($this->signatureService->isRateLimited($ip, $rateLimitMax, $rateLimitWindowSeconds)) {
            return $this->plainText('success');
        }

        /** @var array<string, mixed> $query */
        $query     = (array) $this->request->get();
        $timestamp = isset($query['timestamp']) && is_scalar($query['timestamp']) ? (string) $query['timestamp'] : '';

        $signatureOk = $this->signatureService->verifySignature((string) $config['token'], $query);
        $freshOk     = $signatureOk
            && $this->signatureService->isTimestampFresh($timestamp, (int) $config['timestamp_tolerance_seconds']);

        if (!$signatureOk || !$freshOk) {
            Log::warning('微信公众号 Webhook POST 验签失败，来源 IP=' . $ip);

            return $this->plainText('success');
        }

        $rawBody = $this->request->getInput();
        $lang    = (string) $this->configService->get('lang')['default'];

        $content = $this->dispatchService->dispatch($rawBody, $config, $lang);

        $contentType = str_starts_with($content, '<xml>')
            ? 'application/xml; charset=utf-8'
            : 'text/plain; charset=utf-8';

        return Response::create($content, 'html')->header(['Content-Type' => $contentType]);
    }

    private function plainText(string $content): Response
    {
        return Response::create($content, 'html')->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
