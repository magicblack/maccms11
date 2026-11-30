<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\openapi\OpenApiNonceGuard;
use app\common\service\openapi\OpenApiSignatureService;
use app\common\service\openapi\OpenAppService;
use app\common\util\ClientIp;
use app\common\util\Clock;
use app\Request;
use Closure;
use think\facade\Db;
use think\Response;

/**
 * 对外 API 签名鉴权中间件（阶段 15「API 平台」计划任务包 15B，v11 取舍 1），
 * 建在 15A `open_app` 表与 `OpenAppService`/`OpenAppCredentialCache` 之上。
 * 路由用法同 `AdminPermission`：
 * `Route::xxx(...)->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_READ)`
 * ——第二个参数是该端点要求的 scope（`app\common\service\openapi\OpenAppScope`
 * 的一个取值），15D 编排具体端点时按此挂载，本包不新增任何正式路由。
 *
 * **五个检查按固定顺序执行**（详见 `docs/contracts/open-api.md`「签名鉴权」
 * 小节）：签名 → 时间戳窗口 → nonce → 禁用状态 → scope。任何一步失败立即
 * 拒绝，不再往下检查；失败原因分别返回五个不同的错误码，不合并成通用码。
 *
 * **调用流水**：无论鉴权成功还是失败，只要已经解析出 `app_id`（即
 * `X-App-Key` 命中了一个真实存在的应用），都会调
 * `OpenAppService::logCall()` 记一条（15A 的既有异步缓冲写入路径，本类
 * 不直接 INSERT）。四个请求头缺失或 `X-App-Key` 查无此应用时，没有可
 * 归属的 `app_id`，不记流水。
 */
final class OpenApiAuthMiddleware
{
    /**
     * 时间戳允许的偏差窗口，双向对称（|服务端当前时间 - X-Timestamp| <=
     * 该值才算合法）。**选择双向而不是只允许过去**：客户端时钟可能偏快也
     * 可能偏慢，NTP 同步误差、虚拟机时钟漂移都是常见的真实场景，单向
     * （只允许时间戳 <= 服务端当前时间）会让时钟偏快的合法客户端的每一次
     * 请求都被拒绝，而放宽成双向并不会削弱重放防护——重放攻击的本质是
     * "拿一个已经发生过的合法请求再发一次"，攻击者重放时真实墙钟时间必然
     * 晚于原始请求，时间戳会随重放延迟单调地显得更"旧"，双向窗口对这种
     * 攻击的防护效果与单向完全一致；而"伪造一个未来时间戳"对没有密钥的
     * 攻击者没有任何帮助（signature 校验已经先一步挡住了他们，见下方
     * `verifySignature()`）。
     *
     * **上面这条"双向与单向等价"的论证有一个隐含前提：nonce TTL 必须
     * >= 2 倍时间窗**（见 `NONCE_TTL_SECONDS` 的说明），否则等价性不成立
     * ——独立审核发现的真实边界：客户端把 `X-Timestamp` 主动设成
     * "服务端当前时间 + 300"（本设计明确允许的时钟偏快场景）。设该请求
     * 在真实时刻 `T0` 首次被处理：它自己能通过窗口检查
     * （`|T0 - (T0+300)| = 300 <= 300`），nonce 从真实时刻 `T0` 起开始计
     * TTL。重放发生在真实时刻 `T_replay`：窗口检查只要求
     * `|T_replay - (T0+300)| <= 300`，即 `T_replay <= T0+600` 都仍合法；
     * 若 nonce TTL 只有 300 秒，`T_replay ∈ (T0+300, T0+600]` 这段区间内
     * nonce 早已过期、`SET NX` 会重新成功，重放被放行——设计意图的 5
     * 分钟窗口被这个组合悄悄翻倍成 10 分钟。TTL 取 2 倍窗口
     * （`T_replay` 需要 `> T0+TTL` 才能让 nonce 过期，同时窗口要求
     * `T_replay <= T0+2×窗口`；`TTL = 2×窗口` 时两个条件变成
     * `T_replay > T0+2×窗口` 与 `T_replay <= T0+2×窗口`，互斥，缺口精确
     * 归零）能让"nonce 存活期"必然覆盖"窗口仍判定为合法的最迟重放时刻"，
     * 缺口才会被完全消除。
     */
    private const TIMESTAMP_WINDOW_SECONDS = 300;

    /**
     * nonce 记录 TTL = 2 倍时间戳窗口（600 秒），**不能**只等于时间戳窗口
     * 本身——理由见上面 `TIMESTAMP_WINDOW_SECONDS` 文档最后一段推导：
     * 时间戳允许被诚实地设到"当前+窗口"这个上限（双向容忍时钟偏快），
     * 这会让"窗口仍判定为合法"的最迟重放时刻比首次请求的真实处理时刻晚
     * 2 倍窗口，nonce 的存活期必须覆盖到这个时刻，否则会在
     * `(窗口, 2×窗口]` 这段真实时间区间内出现可重放缺口。
     */
    private const NONCE_TTL_SECONDS = 600;

    public function __construct(
        private readonly Clock $clock,
        private readonly OpenAppService $openAppService,
        private readonly OpenApiSignatureService $signatureService,
        private readonly OpenApiNonceGuard $nonceGuard,
    ) {
    }

    public function handle(Request $request, Closure $next, string $requiredScope): Response
    {
        $method = strtoupper($request->method(true));
        $path   = $request->baseUrl();

        $appKey    = self::headerString($request, 'X-App-Key');
        $timestamp = self::headerString($request, 'X-Timestamp');
        $nonce     = self::headerString($request, 'X-Nonce');
        $signature = self::headerString($request, 'X-Signature');

        if ($appKey === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            $this->reject(ErrorCode::OpenAppSignatureInvalid, null, $appKey, $request, $method, $path);
        }

        /** @var array<string, mixed>|null $credential */
        $credential = Db::name('open_app')->where('app_key', $appKey)->field(['id', 'app_secret'])->find();
        if ($credential === null) {
            // 未登记的 app_key 与"查到了但签名算错"归同一个码，不借错误码
            // 差异泄露 app_key 是否存在（同登录场景 invalid_credentials 的
            // 既有口径）。
            $this->reject(ErrorCode::OpenAppSignatureInvalid, null, $appKey, $request, $method, $path);
        }
        $appId = (int) $credential['id'];

        $rawQuery       = (string) parse_url($request->url(), PHP_URL_QUERY);
        $canonicalQuery = $this->signatureService->canonicalizeQuery($rawQuery);
        $bodyHash       = $this->signatureService->hashBody($request->getContent());
        $stringToSign   = $this->signatureService->buildStringToSign($method, $path, $canonicalQuery, $bodyHash, $timestamp, $nonce);

        if (!$this->signatureService->verify((string) $credential['app_secret'], $stringToSign, $signature)) {
            $this->reject(ErrorCode::OpenAppSignatureInvalid, $appId, $appKey, $request, $method, $path);
        }

        // 契约（`docs/contracts/open-api.md`）规定 `X-Timestamp` 是「十进制
        // 整数字符串，不含小数」——用 `ctype_digit()` 严格匹配这个格式，
        // 不用更宽松的 `is_numeric()`：后者会接受 "123.5"、"1e10"、"+123"
        // 这类契约之外的形式，更严重的是会接受"数字前缀 + 垃圾后缀"这类
        // 输入（`is_numeric("300abc")` 为 `false` 没错，但如果只删掉这个
        // 判断、只留 `(float) $timestamp` 强转，PHP 对这类字符串的转换会
        // 静默截断成 `300.0`，让攻击者拼出一个"字面量对上签名、数值上却
        // 是别的时间戳"的输入——这属于本仓库约定里明确点名的"防御性单行"
        // 类别，见下方专门用例）。
        if (!ctype_digit($timestamp) || abs($this->clock->now() - (float) $timestamp) > self::TIMESTAMP_WINDOW_SECONDS) {
            $this->reject(ErrorCode::OpenAppTimestampExpired, $appId, $appKey, $request, $method, $path);
        }

        if (!$this->nonceGuard->consume($appKey, $nonce, self::NONCE_TTL_SECONDS)) {
            $this->reject(ErrorCode::OpenAppNonceReplayed, $appId, $appKey, $request, $method, $path);
        }

        $effective = $this->openAppService->getEffective($appId);
        if ((int) $effective['status'] !== OpenAppService::STATUS_ENABLED) {
            $this->reject(ErrorCode::OpenAppDisabled, $appId, $appKey, $request, $method, $path);
        }

        if (!in_array($requiredScope, $effective['scope'], true)) {
            $this->reject(ErrorCode::OpenAppScopeDenied, $appId, $appKey, $request, $method, $path);
        }

        $response = $next($request);

        $this->openAppService->logCall($appId, $appKey, $method, $path, $response->getCode(), ClientIp::resolve($request));

        return $response;
    }

    /**
     * `think\Request::header()` 的返回类型声明是 `array|string|null`（不传
     * `$name` 时才会返回整个数组），传具体请求头名时实际运行时只会是
     * `string|null`——这里做一次防御性收窄，既满足 PHPStan，也确保收到
     * 异常输入时按"缺失"处理而不是让 `(string)` 强转数组报错。
     */
    private static function headerString(Request $request, string $name): string
    {
        $value = $request->header($name);

        return is_string($value) ? $value : '';
    }

    private function reject(ErrorCode $code, ?int $appId, string $appKey, Request $request, string $method, string $path): never
    {
        if ($appId !== null) {
            $this->openAppService->logCall($appId, $appKey, $method, $path, $code->httpStatus(), ClientIp::resolve($request));
        }

        throw new ApiException($code);
    }
}
