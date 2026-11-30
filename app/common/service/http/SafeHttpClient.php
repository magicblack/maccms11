<?php

declare(strict_types=1);

namespace app\common\service\http;

use LogicException;

/**
 * 出站 HTTP 客户端的 SSRF 与资源上限防线（阶段 8「采集与数据交换」计划 8A，
 * v11 取舍 4）。采集抓取资源站页面、下载封面图等一切"服务端主动发起、目标
 * URL 来自站长配置或第三方响应"的请求一律经本类，不得直接使用 curl /
 * file_get_contents / stream_context。
 *
 * 规则（v11 取舍 4）：
 * - 只允许 http/https，包括每一跳重定向的目标。
 * - 目标主机解析出的全部 IP（非字面量 IP 时才会调用 DNS 解析器）都必须不落
 *   在私网／回环／链路本地／保留地址范围内（IPv4+IPv6）——命中任意一个候选
 *   IP 即拦截，不是"挑一个可用的就放行"。
 * - 连接 5 秒／总耗时 20 秒超时。
 * - 响应体按调用方声明的 $maxBytes 截断式拦截（页面 5 MB、图片 10 MB，见
 *   MAX_PAGE_BYTES / MAX_IMAGE_BYTES）。
 * - 重定向逐跳复检（Location 目标同样跑一遍协议 + DNS + IP 校验），最多跟随
 *   MAX_REDIRECTS 跳，超限视为连接失败。
 *
 * DNS 解析器与底层传输均可构造器注入，供测试用固定夹具模拟"域名解析到私网"
 * "重定向到私网""超大响应""超时/4xx/5xx"等场景，不依赖真实网络（验收标准 2）。
 */
final class SafeHttpClient
{
    public const DEFAULT_CONNECT_TIMEOUT = 5.0;
    public const DEFAULT_TOTAL_TIMEOUT   = 20.0;

    /** 页面响应体上限：5 MB（v11 取舍 4）。 */
    public const MAX_PAGE_BYTES = 5 * 1024 * 1024;

    /** 图片响应体上限：10 MB（v11 取舍 4/6）。 */
    public const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    /**
     * 默认出站 User-Agent（阶段 18N-A3）：与 v10 `mac_curl_get()`/
     * `mac_curl_post()` 写死的值完全一致。线上检测发现至少 2 个资源站对
     * 空 UA 返回 403，带上浏览器 UA 才返回 200，正式采集同样会被这类站点
     * 拒绝，因此在这一层统一兜底，调用方无需逐个传。
     */
    public const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/45.0.2454.101 Safari/537.36';

    private const MAX_REDIRECTS = 5;

    private const ALLOWED_SCHEMES = ['http', 'https'];

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly DnsResolverInterface $resolver = new SystemDnsResolver(),
        private readonly HttpTransportInterface $transport = new CurlHttpTransport(),
        private readonly bool $allowPrivateNetwork = false,
    ) {
    }

    /**
     * ：照 v10 `PushHttp::guardUrl()` 在 `monitor.webhook_allow_private=1` 时的行为——协议白名单之后不再做任何 IP 判定
     * （私网、回环、链路本地含云元数据一律放行）。DNS 解析与钉 IP、超时、体积上限、POST 不跟随重定向不变。
     * 只给告警外部渠道与外部心跳用，由站长显式打开的开关控制；以及  AI 短视频连站长自建的 MoneyPrinterTurbo（v10 `addons/mpt` 不拦私网，
     * 地址只来自站长配置），不得用于别处。
     */
    public function withPrivateNetworkAllowed(): self
    {
        return new self($this->resolver, $this->transport, true);
    }

    /**
     * `$connectTimeout`/`$totalTimeout`/`$followRedirects`：
     * 监控外部心跳照 v10 `MonitorCron::pingHeartbeat()` 用 3 秒 / 5 秒且不跟随重定向；不跟随时 3xx 同 {@see post()} 原样返回。
     *
     * @param array<string,string> $headers
     *
     * @throws BlockedUrlException
     * @throws ResponseTooLargeException
     * @throws NetworkException
     */
    public function get(
        string $url,
        int $maxBytes = self::MAX_PAGE_BYTES,
        array $headers = [],
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
        bool $followRedirects = true,
    ): SafeHttpResponse {
        // 在进入重定向递归之前补一次默认 UA，后续每一跳都复用同一份
        // $headers，天然带着同一个值，不需要在 fetch() 里逐跳重复判断。
        return $this->fetch('GET', $url, $maxBytes, $this->withDefaultUserAgent($headers), self::MAX_REDIRECTS, $followRedirects, '', $connectTimeout, $totalTimeout);
    }

    /**
     * 阶段 19「支付驱动对齐」计划任务包 19B 新增：带请求体的 POST（微信
     * 支付 XML 统一下单、JeePay JSON 统一下单等真实网关协议要求的调用
     * 形状）。与 `get()` 共用同一套地址校验、SSRF 防线、默认 UA、超时、
     * 响应体上限。
     *
     * **重定向策略与 `get()` 不同：POST 不跟随重定向**——3xx 响应连同
     * `Location` 头直接原样返回给调用方，调用方自行判断（真实支付网关的
     * 统一下单接口一般不会返回 3xx，这里的差异只是为了不把"响应恰好是
     * 3xx"这个边界情况错误地当成"要继续追一跳 GET"处理，POST 请求体在
     * 语义上不应该被静默转发到另一个地址）。4xx/5xx 判定与 `get()` 一致，
     * 仍抛 `NetworkException`。
     *
     * `$connectTimeout`/`$totalTimeout`：单次请求的连接/总超时秒数，
     * 告警推送渠道（钉钉、Telegram 等）传 3 秒 / 5 秒，对齐 v10 `PushHttp` 的硬超时，避免一个挂住的外部渠道拖住整轮评估。
     *
     * 底层传输必须额外实现 {@see HttpBodyTransportInterface}（生产默认
     * `CurlHttpTransport` 已实现），否则抛 `LogicException`——这是开发期
     * 配置错误（注入了一个只支持 GET 的传输却调用 POST），不是运行期
     * 业务异常，故意不包成 `ApiException`。
     *
     * @param array<string,string> $headers
     *
     * @throws BlockedUrlException
     * @throws ResponseTooLargeException
     * @throws NetworkException
     */
    public function post(
        string $url,
        string $body,
        array $headers = [],
        int $maxBytes = self::MAX_PAGE_BYTES,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
    ): SafeHttpResponse {
        return $this->fetch('POST', $url, $maxBytes, $this->withDefaultUserAgent($headers), self::MAX_REDIRECTS, false, $body, $connectTimeout, $totalTimeout);
    }

    /**
     * ：带请求体的 PUT（又拍云 REST 上传）。地址校验、SSRF 防线、默认 UA、超时、响应体上限、不跟随重定向、4xx/5xx 抛
     * `NetworkException`，全部同 {@see self::post()}；底层传输同样须实现 {@see HttpBodyTransportInterface}。
     *
     * @param array<string,string> $headers
     *
     * @throws BlockedUrlException
     * @throws ResponseTooLargeException
     * @throws NetworkException
     */
    public function put(
        string $url,
        string $body,
        array $headers = [],
        int $maxBytes = self::MAX_PAGE_BYTES,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
    ): SafeHttpResponse {
        return $this->fetch('PUT', $url, $maxBytes, $this->withDefaultUserAgent($headers), self::MAX_REDIRECTS, false, $body, $connectTimeout, $totalTimeout);
    }

    /**
     * ：GET 下载，响应体逐块写进 `$sink`（大文件，不进内存），返回写入的字节数。地址校验、SSRF 防线、默认 UA、超时同 {@see get()}；
     * **不跟随重定向**（3xx 视为连接失败）——下载请求常带鉴权头，跟随重定向等于把凭据重放到别的主机（v10 `addons/mpt/service/Safety.php`
     * 的 `downloadToFile()` 同样 `CURLOPT_FOLLOWLOCATION=0`）。累计超过 `$maxBytes` 立即中止并抛 `ResponseTooLargeException`，
     * 此时 `$sink` 里可能已有部分内容，由调用方丢弃。底层传输须实现 {@see HttpStreamTransportInterface}，否则抛 `LogicException`。
     *
     * @param resource             $sink
     * @param array<string,string> $headers
     *
     * @throws BlockedUrlException
     * @throws ResponseTooLargeException
     * @throws NetworkException
     */
    public function download(
        string $url,
        $sink,
        int $maxBytes,
        array $headers = [],
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
    ): int {
        [, $host, $ip] = $this->validate($url);
        if (!$this->transport instanceof HttpStreamTransportInterface) {
            throw new LogicException('注入的 HttpTransportInterface 实现未实现 HttpStreamTransportInterface，不支持流式下载');
        }

        $start = ftell($sink);
        $raw   = $this->transport->sendToStream('GET', $url, $host, $ip, $this->withDefaultUserAgent($headers), $sink, $connectTimeout, $totalTimeout, $maxBytes);
        if ($raw->truncated) {
            throw new ResponseTooLargeException($url, $maxBytes);
        }
        if (in_array($raw->status, self::REDIRECT_STATUSES, true)) {
            throw NetworkException::connectionFailed($url, (string) lang('http.download_no_redirect'));
        }
        if ($raw->status >= 400 && $raw->status < 500) {
            throw NetworkException::clientError($url, $raw->status);
        }
        if ($raw->status >= 500) {
            throw NetworkException::serverError($url, $raw->status);
        }
        $end = ftell($sink);

        return $start !== false && $end !== false ? $end - $start : 0;
    }

    /**
     * ：同一套 SSRF 校验、DNS 钉 IP、超时与体积上限，只把底层 curl 换成不校验 TLS 证书的副本——给 JeePay 照 v10
     * `verify_ssl=0` 对接自签名证书的自建网关用； AI 短视频照 v10 `addons/mpt` 的 `verify_ssl=0` 对接自建 MoneyPrinterTurbo 同样用它，
     * 不得用于别处。注入的不是 `CurlHttpTransport`（测试假传输，不做 TLS）时原样返回。已放行私网的副本保持放行。
     */
    public function withoutTlsVerification(): self
    {
        if (!$this->transport instanceof CurlHttpTransport) {
            return $this;
        }

        return new self($this->resolver, $this->transport->withoutTlsVerification(), $this->allowPrivateNetwork);
    }

    /**
     * 调用方已传 User-Agent（大小写不敏感）时原样保留，不覆盖、不重复；
     * 未传时补上 DEFAULT_USER_AGENT。
     *
     * @param array<string,string> $headers
     *
     * @return array<string,string>
     */
    private function withDefaultUserAgent(array $headers): array
    {
        foreach (array_keys($headers) as $name) {
            if (strtolower($name) === 'user-agent') {
                return $headers;
            }
        }

        $headers['User-Agent'] = self::DEFAULT_USER_AGENT;

        return $headers;
    }

    /**
     * 只做 SSRF 校验（协议白名单 + 目标 IP 黑名单，不含超时/大小限制/重定向
     * 跟随），不发起任何请求——供需要自己控制请求方法/请求体（POST 且带
     * 二进制正文）、因而不能走 `get()`/`fetch()` 整条流水线的调用方复用同一
     * 套地址判定（阶段 10「通知体系」计划任务包 10D，v11 取舍 8：Web Push
     * 发送目标是订阅时上报的 `endpoint`，同样必须先过一遍这里的 SSRF 检查，
     * 不能让站内业务把它当成任意内网探测口）。
     *
     * @return array{0:string,1:string,2:string} [scheme, host, 已校验的连接用 IP]
     *
     * @throws BlockedUrlException
     * @throws NetworkException DNS 解析失败
     */
    public function validateForSend(string $url): array
    {
        return $this->validate($url);
    }

    /**
     * 只做**不需要网络**的静态判定：协议白名单 + 字面量 IP（含非规范写法）
     * 是否命中黑名单；主机部分是域名时一律放行，不做 DNS 解析（阶段 10
     * 「通知体系」计划任务包 10D 独立审核第二轮 P1 返工）。
     *
     * 供"只需要拦掉确定的攻击载荷、不需要也不应该做真正网络判定"的入口层
     * 场景使用（如 `PushSubscriptionService::subscribe()`——不需要登录的
     * 匿名端点，同步 DNS 查询会被用来堵塞 worker；域名解析结果本就会
     * "事后变脸"，真正发请求的那一层必须重新校验，入口层校验通过不代表
     * 已经过完整 SSRF 校验）。**不能**替代 `validateForSend()`/`get()`——
     * 真正会发起网络请求的调用方必须走那两个方法，不能只调本方法就当作
     * "已经过 SSRF 校验"。
     *
     * @throws BlockedUrlException URL 无法解析、协议不在白名单，或字面量 IP
     *                              （含非规范写法）命中私网/回环/保留地址黑名单
     */
    public function assertNotObviouslyBlocked(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new BlockedUrlException($url, (string) lang('http.unparsable'));
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new BlockedUrlException($url, (string) lang('http.scheme_denied', ['scheme' => $scheme]));
        }

        $host = (string) $parts['host'];
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $literalIp = filter_var($host, FILTER_VALIDATE_IP);

        if ($literalIp === false && SsrfGuard::isNonCanonicalIpLiteral($host)) {
            throw new BlockedUrlException($url, (string) lang('http.noncanonical_ip_host', ['host' => $host]));
        }

        if ($literalIp !== false && SsrfGuard::isBlockedIp($literalIp)) {
            throw new BlockedUrlException($url, (string) lang('http.private_ip', ['ip' => $literalIp]));
        }
    }

    /**
     * `collect.param` 是站长在后台填写的附加请求参数（v10 遗留的原始查询串
     * 语义）。v11 取舍 4 要求"解析为键值对再用 http_build_query 编码，不做
     * 字符串拼接"——直接把 `$rawParams` 拼在 URL 后面，会让参数值里带的
     * `&`/`#` 之类字符破坏 URL 结构，甚至覆盖调用方已经设置好的参数键。
     */
    public static function appendRawParams(string $url, string $rawParams): string
    {
        if (trim($rawParams) === '') {
            return $url;
        }

        parse_str($rawParams, $parsed);
        if ($parsed === []) {
            return $url;
        }

        $extra = http_build_query($parsed);
        if ($extra === '') {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . $extra;
    }

    /**
     * @param array<string,string> $headers
     */
    private function fetch(
        string $method,
        string $url,
        int $maxBytes,
        array $headers,
        int $redirectsLeft,
        bool $followRedirects,
        string $body,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        float $totalTimeout = self::DEFAULT_TOTAL_TIMEOUT,
    ): SafeHttpResponse {
        [, $host, $ip] = $this->validate($url);

        if ($body !== '') {
            if (!$this->transport instanceof HttpBodyTransportInterface) {
                throw new LogicException('注入的 HttpTransportInterface 实现未实现 HttpBodyTransportInterface，不支持带请求体的请求');
            }

            $raw = $this->transport->sendWithBody(
                $method,
                $url,
                $host,
                $ip,
                $headers,
                $body,
                $connectTimeout,
                $totalTimeout,
                $maxBytes,
            );
        } else {
            $raw = $this->transport->send(
                $method,
                $url,
                $host,
                $ip,
                $headers,
                $connectTimeout,
                $totalTimeout,
                $maxBytes,
            );
        }

        if ($raw->truncated) {
            throw new ResponseTooLargeException($url, $maxBytes);
        }

        if (in_array($raw->status, self::REDIRECT_STATUSES, true) && isset($raw->headers['location'])) {
            if (!$followRedirects) {
                // POST，或 get() 显式不跟随：3xx 连同响应体原样返回给调用方（见
                // post() 类文档）。
                return new SafeHttpResponse($raw->status, $raw->headers, $raw->body, $url);
            }

            if ($redirectsLeft <= 0) {
                throw NetworkException::connectionFailed($url, (string) lang('http.too_many_redirects'));
            }

            $nextUrl = $this->resolveRedirect($url, $raw->headers['location']);

            return $this->fetch($method, $nextUrl, $maxBytes, $headers, $redirectsLeft - 1, $followRedirects, $body, $connectTimeout, $totalTimeout);
        }

        if ($raw->status >= 400 && $raw->status < 500) {
            throw NetworkException::clientError($url, $raw->status);
        }

        if ($raw->status >= 500) {
            throw NetworkException::serverError($url, $raw->status);
        }

        return new SafeHttpResponse($raw->status, $raw->headers, $raw->body, $url);
    }

    /**
     * @return array{0:string,1:string,2:string} [scheme, host, 已校验的连接用 IP]
     */
    private function validate(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new BlockedUrlException($url, (string) lang('http.unparsable'));
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new BlockedUrlException($url, (string) lang('http.scheme_denied', ['scheme' => $scheme]));
        }

        $host = (string) $parts['host'];

        // parse_url() 对 URL 里的 IPv6 字面量主机（`http://[::1]/`）保留方
        // 括号（PHP 手册未文档化的行为，实测 `parse_url('http://[::1]/')`
        // 的 host 是字符串 `[::1]`，不是 `::1`）——filter_var(FILTER_VALIDATE_IP)
        // 不认带括号的形式，必须先去掉才能识别出这是字面量 IP。
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $literalIp = filter_var($host, FILTER_VALIDATE_IP);

        // 8A 审核遗留 P2（2026-09-14）：`2130706433`（纯十进制）/`0x7f.1`（含
        // 十六进制段）/`127.1`（少于 4 段的点分数字）这类非规范 IPv4 字面量，
        // `filter_var(FILTER_VALIDATE_IP)` 会判定为不合法，此前直接落入下面
        // 的 DNS 解析分支——现实里这类"主机名"绝大多数会解析失败而被拦下，
        // 但那只是巧合（依赖 DNS 查询失败），不是显式判定；一旦解析器实现
        // 变化或恰好有同名 DNS 记录，就可能绕过 SSRF 检查。这里在真正走 DNS
        // 之前显式识别并拒绝这类写法，不依赖解析结果。
        if (!$this->allowPrivateNetwork && $literalIp === false && SsrfGuard::isNonCanonicalIpLiteral($host)) {
            throw new BlockedUrlException($url, (string) lang('http.noncanonical_ip_host', ['host' => $host]));
        }

        $candidates = $literalIp !== false ? [$host] : $this->resolver->resolve($host);

        if ($candidates === []) {
            throw NetworkException::connectionFailed($url, (string) lang('http.dns_failed'));
        }

        if ($this->allowPrivateNetwork) {
            return [$scheme, $host, $candidates[0]];
        }

        foreach ($candidates as $ip) {
            if (SsrfGuard::isBlockedIp($ip)) {
                throw new BlockedUrlException($url, (string) lang('http.private_ip', ['ip' => $ip]));
            }
        }

        return [$scheme, $host, $candidates[0]];
    }

    private function resolveRedirect(string $currentUrl, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $base = parse_url($currentUrl);
        if ($base === false) {
            throw new BlockedUrlException($currentUrl, (string) lang('http.redirect_source_unparsable'));
        }

        $scheme = (string) ($base['scheme'] ?? 'http');
        $host   = (string) ($base['host'] ?? '');
        $port   = isset($base['port']) ? ':' . $base['port'] : '';

        // 8A 审核遗留 P3（2026-09-14）：`Location: //host/x` 是协议相对
        // URL（沿用当前协议、换成 `//` 之后的新主机），不是"同主机下的绝对
        // 路径"——必须在下面单斜杠分支之前单独判断，否则 `str_starts_with($location, '/')`
        // 会先命中，把 `//evil.example/x` 拼成 `http://original-host//evil.example/x`
        // 这种指向原主机的怪路径，而不是真正跳到 `http://evil.example/x`，
        // 逐跳复检就形同虚设（新主机从未被真正校验过）。
        if (str_starts_with($location, '//')) {
            return sprintf('%s:%s', $scheme, $location);
        }

        if (str_starts_with($location, '/')) {
            return sprintf('%s://%s%s%s', $scheme, $host, $port, $location);
        }

        $basePath = (string) ($base['path'] ?? '/');
        $dir      = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);

        return sprintf('%s://%s%s%s%s', $scheme, $host, $port, $dir, $location);
    }
}
