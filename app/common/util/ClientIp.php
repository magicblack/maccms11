<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use app\Request;

/**
 * 可信代理感知的客户端 IP 解析（审核 P2 决议第 8 条）。
 *
 * 默认不信任任何反向代理：直接用连接层 `REMOTE_ADDR`。只有当 `REMOTE_ADDR`
 * 命中可信代理列表时，才会读 `X-Forwarded-For`，取其中最右侧一个
 * 不在信任列表内的地址作为真实客户端 IP——从右往左找是因为 XFF 是逐跳追加的，
 * 最右侧是离本服务器最近的一跳，只有它是本服务器直接连接、可验证身份的一跳；
 * 更左侧的地址都是客户端自己或中间人可以随意伪造的输入，不能信任。
 *
 * 可信代理列表= env `TRUSTED_PROXIES`（`config('app.trusted_proxies')`）与后台 `security.trusted_proxies`
 * （v10 顶层 `trusted_proxies`）的并集，按请求缓存在 `app\Request` 上。XFF 缺失或取不出合法 IP 时，照 v10
 * `mac_get_client_ip()`（`common.php:1550-1578`）依次读 {@see self::V10_HEADERS}，取第一个合法 IP。XFF 排在前面是偏离
 * （类别 2）：常见反代默认只覆盖 XFF，访客自带的 `X-Real-IP` 等头会被原样转发，先认它们等于让访客自报 IP。
 */
final class ClientIp
{
    /** v10 `mac_get_client_ip()` 认的代理头，按 v10 顺序。 */
    private const V10_HEADERS = ['CF-Connecting-IP', 'Ali-CDN-Real-IP', 'X-Real-IP', 'Client-IP', 'Proxy-User'];

    /**
     * 可信代理感知的 HTTPS 判定（阶段 19A「安全响应头」，供
     * `app\common\middleware\SecurityHeaders` 决定要不要下发
     * `Strict-Transport-Security`）。
     *
     * `think\Request::isSsl()` 无条件信任请求头 `X-Forwarded-Proto`——
     * 与本类对 `X-Forwarded-For` 的谨慎口径（只在 `REMOTE_ADDR` 命中
     * `trusted_proxies` 时才采信代理头）不一致，不能直接用；这里复用同一份
     * `trusted_proxies()`/`ipInList()`，只有连接层信号（`HTTPS`/
     * `SERVER_PORT`）判不出结果、且 `REMOTE_ADDR` 命中可信代理列表时，才
     * 采信 `X-Forwarded-Proto`。不信任任何反向代理（默认配置）时，一条
     * 伪造的 `X-Forwarded-Proto: https` 头不会让 HTTP 请求被误判成 HTTPS。
     */
    public static function isHttps(Request $request): bool
    {
        $https = $request->server('HTTPS');
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        if ((string) $request->server('SERVER_PORT') === '443') {
            return true;
        }

        $remote = (string) ($request->server('REMOTE_ADDR') ?? $request->ip());
        if (!self::ipInList($remote, self::trustedProxies($request))) {
            return false;
        }

        $proto = $request->header('X-Forwarded-Proto');

        return is_string($proto) && strtolower(trim($proto)) === 'https';
    }

    public static function resolve(Request $request): string
    {
        $remote = (string) ($request->server('REMOTE_ADDR') ?? $request->ip());

        $trusted = self::trustedProxies($request);

        if ($trusted === [] || !self::ipInList($remote, $trusted)) {
            return $remote;
        }

        return self::fromForwardedFor($request, $trusted) ?? self::fromV10Headers($request) ?? $remote;
    }

    /**
     * @param array<int, string> $trusted
     */
    private static function fromForwardedFor(Request $request, array $trusted): ?string
    {
        $forwarded = $request->header('X-Forwarded-For');

        if (!is_string($forwarded) || trim($forwarded) === '') {
            return null;
        }

        $chain = array_values(array_filter(array_map('trim', explode(',', $forwarded)), static fn (string $ip): bool => $ip !== ''));

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            if (!self::ipInList($chain[$i], $trusted)) {
                // XFF 是请求方完全可控的头，选中的这一段必须先验证「确实是个
                // 合法 IP」再采信——带端口号（`1.2.3.4:8080`）、纯文本
                // （`not-an-ip`）、带控制字符（换行等）都不是合法 IP，不能把畸形值
                // 直接当成客户端地址用去做限流 key 或写审计日志（审核第二轮 P2
                // 决议第 4 条）；交给后面的 v10 头或连接层 REMOTE_ADDR。
                return filter_var($chain[$i], FILTER_VALIDATE_IP) !== false ? $chain[$i] : null;
            }
        }

        return null;
    }

    /** v10 `mac_get_client_ip()`：按头顺序取第一个合法 IP；值是逗号列表时取其中第一个合法 IP。 */
    private static function fromV10Headers(Request $request): ?string
    {
        foreach (self::V10_HEADERS as $name) {
            $value = $request->header($name);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }

            foreach (explode(',', $value) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * 供限流 key 使用的聚合桶：IPv4 原样返回（限流按单地址）；IPv6 聚合到
     * /64——同一用户/同一 ISP 分配的前缀下换着用不同地址（隐私扩展地址、
     * 多设备）太常见，不聚合的话限流形同虚设；但只聚合到 /64 而不是更粗的
     * 前缀，避免把同一 ISP 下不相关的用户一起误伤（审核第二轮 P2 决议第 4
     * 条）。resolve() 本身仍然返回真实、未聚合的地址（比如写审计日志要看
     * 真实来源 IP），聚合只在算限流 key 这一步做。
     */
    public static function rateLimitBucket(string $ip): string
    {
        $bin = @inet_pton($ip);

        if ($bin === false || strlen($bin) !== 16) {
            // 非法地址或 IPv4（4 字节）：不聚合，原样返回。
            return $ip;
        }

        // IPv4-mapped IPv6（::ffff:a.b.c.d，`::ffff:0:0/96` 网段）：前 12 字节
        // 是固定的 10 个 0x00 + 2 个 0xff，真正区分身份的只有末尾 4 字节的
        // IPv4 部分。不先还原成 IPv4 就直接按 IPv6 规则截前 64 位的话，这 12
        // 字节固定前缀会让所有 mapped 地址落进同一个
        // `0000000000000000::/64` 桶——双栈部署下 REMOTE_ADDR/XFF 取到 mapped
        // 形式时，相当于全站所有 IPv4 客户端共享一个限流计数器（审核第三轮
        // 第 1 条）。还原后走 IPv4 分支（不聚合），与该地址的纯 IPv4 表示形式
        // 得到同一个桶。
        $mapped = self::unmapIpv4($ip);
        if ($mapped !== $ip) {
            return $mapped;
        }

        return bin2hex(substr($bin, 0, 8)) . '::/64';
    }

    /**
     * IPv4-mapped IPv6（`::ffff:a.b.c.d`，含 `::ffff:0102:0304` 写法）还原成 IPv4 文本；其它输入（纯 IPv4、
     * 其它 IPv6、非法串）原样返回。`rateLimitBucket()` 与 IP 归属查询（`IpRegionService`，）共用，
     * 避免同一风险一处还原、一处不还原。
     */
    public static function unmapIpv4(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16 || substr($bin, 0, 12) !== "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            return $ip;
        }

        $v4 = @inet_ntop(substr($bin, 12, 4));

        return $v4 !== false ? $v4 : $ip;
    }

    /**
     * `rateLimitBucket()` 的反变换（阶段 17「监控与安全」计划任务包
     * 17D 新增）：该方法给 IPv6 生成的桶标识是「16 位十六进制紧凑串 +
     * `::/64`」，**不是标准 IPv6 记法**——`inet_pton()` 无法直接解析
     * （标准记法每 4 位十六进制之间要有冒号）。`AnomalyDetector` 需要把
     * `AdminAuthService` 登录限流器 Valkey key 里的这段桶标识还原成
     * 合法 CIDR 字符串，才能喂给 `ipMatches()` 做白名单判断、落库存进
     * `access_anomaly`/`ip_block`。IPv4 桶本身就是合法 IP（`rateLimitBucket()`
     * 对 IPv4 原样返回），原样返回即可，不需要变换。
     */
    public static function bucketToCidr(string $bucket): string
    {
        if (strlen($bucket) !== 21 || !str_ends_with($bucket, '::/64')) {
            return $bucket;
        }

        $hex = substr($bucket, 0, 16);
        if (!ctype_xdigit($hex)) {
            return $bucket;
        }

        return implode(':', str_split($hex, 4)) . '::/64';
    }

    /**
     * env 与后台配置的并集；后台配置每个请求只读一次（env 是进程内数组读取，不缓存）。后台配置读不到（Valkey/数据库故障）时
     * 只用 env，不让取 IP 失败。
     *
     * @return array<int, string>
     */
    private static function trustedProxies(Request $request): array
    {
        if ($request->adminTrustedProxies === null) {
            $request->adminTrustedProxies = '';
            try {
                $request->adminTrustedProxies = (string) (app(ConfigService::class)->get('security')['trusted_proxies'] ?? '');
            } catch (\Throwable $e) {
                \think\facade\Log::record('security.trusted_proxies 读取失败，只用 env：' . $e->getMessage(), 'warning');
            }
        }

        $entries = [];
        foreach ([(string) config('app.trusted_proxies', ''), $request->adminTrustedProxies] as $raw) {
            foreach (explode(',', $raw) as $entry) {
                $entry = trim($entry);
                if ($entry !== '') {
                    $entries[] = $entry;
                }
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * 阶段 17「监控与安全」计划任务包 17D：由 `private` 放宽为 `public`，
     * 供 `app\common\service\security\IpBlockService`（白名单判断、
     * 封禁网段匹配）复用同一份 CIDR 匹配实现，不重复造第二份——两份
     * 实现随时间推移几乎必然在边界情况（IPv4-mapped IPv6、掩码越界等）
     * 上产生分歧，而白名单/封禁判断恰恰是安全关键路径，必须与
     * `trusted_proxies` 用的是同一套久经考验的逻辑。方法本身无改动。
     *
     * @param array<int, string> $list IP 或 CIDR（如 `10.0.0.0/8`）
     */
    public static function ipInList(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            if (self::ipMatches($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 阶段 17「监控与安全」计划任务包 17D：同 {@see self::ipInList()}
     * 放宽为 `public`，供 `IpBlockService` 判断单个 IP 是否落在某个
     * 封禁网段内时直接复用，逻辑本身无改动。
     */
    public static function ipMatches(string $ip, string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return $ip === $entry;
        }

        [$subnet, $maskBits] = explode('/', $entry, 2);

        $ipBin     = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            if ($subnetBin === false) {
                self::logInvalidCidr($entry, '网段地址不是合法 IP');
            }

            return false;
        }

        // 掩码必须是纯数字字符串且落在该地址族的合法范围内（IPv4 0-32，
        // IPv6 0-128）。不能直接 (int) 强转——PHP 的 (int)"abc" 静默得到 0，
        // 会让一条写错的 trusted_proxies 配置（比如 "10.0.0.0/abc"）变成
        // /0，等于信任全网任意地址当可信代理（审核第二轮 P2 决议第 4 条）。
        if (!preg_match('/^\d+$/', $maskBits)) {
            self::logInvalidCidr($entry, '掩码不是非负整数');

            return false;
        }

        $maxBits = strlen($subnetBin) * 8;
        $bits    = (int) $maskBits;

        if ($bits > $maxBits) {
            self::logInvalidCidr($entry, sprintf('掩码 %d 超出地址族上限 /%d', $bits, $maxBits));

            return false;
        }

        $bytes         = intdiv($bits, 8);
        $remainderBits = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        if ($remainderBits === 0) {
            return true;
        }

        $mask = chr((0xFF << (8 - $remainderBits)) & 0xFF);

        return (substr($ipBin, $bytes, 1) & $mask) === (substr($subnetBin, $bytes, 1) & $mask);
    }

    private static function logInvalidCidr(string $entry, string $reason): void
    {
        \think\facade\Log::record(
            sprintf('trusted_proxies 里的条目 "%s" 不是合法 CIDR，已忽略：%s', $entry, $reason),
            'warning',
        );
    }
}
