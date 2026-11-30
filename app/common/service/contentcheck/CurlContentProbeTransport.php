<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;
use CurlHandle;
use CurlMultiHandle;

/**
 * 资源检测并发探测。
 *
 * - 并发 {@see self::CONCURRENCY}，滚动补位；每个地址只读前 {@see self::READ_BYTES} 字节（判断 m3u8 头 / 是否为网页），读满即中止。
 * - SSRF：地址来自采集源。每一跳先经 {@see SafeHttpClient::validateForSend()}（与全站出站同一套协议白名单 + DNS + 私网判定）拿到已校验 IP，
 *   再用 `CURLOPT_RESOLVE` 钉住连接（防 DNS rebinding）；不让 curl 自动跟随，3xx 由本类逐跳重验，最多 {@see self::MAX_REDIRECTS} 跳。
 *   内网 / 保留地址记为 `skip`（不可检测），解析失败记为网络层失败。
 * - 同一次运行内按地址缓存结果；解析 / 连接失败的主机记为死主机，同主机后续地址直接判失败（v10 `$deadHosts`）。
 */
final class CurlContentProbeTransport implements ContentProbeTransportInterface
{
    public const CONCURRENCY      = 20;
    public const READ_BYTES       = 4096;
    public const MAX_REDIRECTS    = 3;
    private const CONNECT_TIMEOUT = 8;
    private const TOTAL_TIMEOUT   = 15;
    private const USER_AGENT      = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    /** @var array<string, array{ok: bool, msg: string, net?: bool, skip?: bool}> */
    private array $urlCache = [];

    /** @var array<string, string> 主机 => 失败原因 */
    private array $deadHosts = [];

    public function __construct(private readonly SafeHttpClient $guard = new SafeHttpClient())
    {
    }

    public function probeMany(array $jobs): array
    {
        $results = [];
        /** @var list<array{key: string, url: string, type: string, hops: int}> $queue */
        $queue = [];
        foreach ($jobs as $url => $type) {
            $url = (string) $url;
            if (isset($this->urlCache[$url])) {
                $results[$url] = $this->urlCache[$url];

                continue;
            }
            $queue[] = ['key' => $url, 'url' => $url, 'type' => $type, 'hops' => 0];
        }
        if ($queue === []) {
            return $results;
        }

        $mh = curl_multi_init();
        /** @var array<int, array{key: string, url: string, type: string, hops: int, host: string}> $active */
        $active = [];
        /** @var array<int, string> $bufs */
        $bufs = [];

        $this->fill($mh, $queue, $active, $bufs, $results);
        while ($active !== []) {
            curl_multi_exec($mh, $running);
            while (($info = curl_multi_info_read($mh)) !== false) {
                /** @var CurlHandle $ch */
                $ch    = $info['handle'];
                $id    = spl_object_id($ch);
                $job   = $active[$id];
                $errno = (int) $info['result'];
                $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $next  = in_array($code, [301, 302, 303, 307, 308], true) ? (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
                if ($next !== '' && $job['hops'] < self::MAX_REDIRECTS && preg_match('#^https?://#i', $next) === 1) {
                    // 跳转：下一跳重新排队，出队时同样走 SSRF 校验 + 钉 IP
                    $queue[] = ['key' => $job['key'], 'url' => $next, 'type' => $job['type'], 'hops' => $job['hops'] + 1];
                } else {
                    $res = self::judge($job['type'], $job['url'], $bufs[$id] ?? '', $code, (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), $errno);
                    if (in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)) {
                        $this->deadHosts[$job['host']] = $res['msg'];
                    }
                    $results[$job['key']] = $this->urlCache[$job['key']] = $res;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[$id], $bufs[$id]);
                $this->fill($mh, $queue, $active, $bufs, $results);
            }
            if ($active !== []) {
                curl_multi_select($mh, 1.0);
            }
        }
        curl_multi_close($mh);

        return $results;
    }

    /**
     * 补位到 {@see self::CONCURRENCY} 个在途请求。每一跳出队时都重新做 SSRF 校验。
     *
     * @param list<array{key: string, url: string, type: string, hops: int}>                               $queue
     * @param array<int, array{key: string, url: string, type: string, hops: int, host: string}>               $active
     * @param array<int, string>                                                                         $bufs
     * @param array<string, array{ok: bool, msg: string, net?: bool, skip?: bool}>                       $results
     */
    private function fill(CurlMultiHandle $mh, array &$queue, array &$active, array &$bufs, array &$results): void
    {
        while (count($active) < self::CONCURRENCY && $queue !== []) {
            $job  = array_shift($queue);
            $url  = $job['url'];
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($url === '' || $host === '') {
                $results[$job['key']] = $this->urlCache[$job['key']] = ['ok' => false, 'skip' => true, 'msg' => ''];

                continue;
            }
            if (isset($this->deadHosts[$host])) {
                $results[$job['key']] = $this->urlCache[$job['key']] = ['ok' => false, 'net' => true, 'msg' => $this->deadHosts[$host]];

                continue;
            }
            try {
                [, , $ip] = $this->guard->validateForSend($url);
            } catch (BlockedUrlException) {
                // 内网 / 保留 / 云元数据地址不连接，记为「不可检测」而不是失效
                $results[$job['key']] = $this->urlCache[$job['key']] = ['ok' => false, 'skip' => true, 'msg' => ''];

                continue;
            } catch (NetworkException) {
                $this->deadHosts[$host] = (string) lang('admin.content_check.err_net', [curl_strerror(CURLE_COULDNT_RESOLVE_HOST)]);
                $results[$job['key']]   = $this->urlCache[$job['key']] = ['ok' => false, 'net' => true, 'msg' => $this->deadHosts[$host]];

                continue;
            }

            $ch        = curl_init();
            $id        = spl_object_id($ch);
            $bufs[$id] = '';
            $scheme    = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $port      = (int) (parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80));
            curl_setopt_array($ch, [
                CURLOPT_URL       => $url,
                CURLOPT_RESOLVE   => [sprintf('%s:%d:%s', $host, $port, str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => self::USER_AGENT,
                // 不让 curl 自动跟随：跳转目标未经校验会绕过上面的私网判定，改为在完成回调里逐跳校验
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT        => self::TOTAL_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                // 读够即中止（返回值不等于数据长度会让 curl 以 WRITE_ERROR 结束，按已读内容判断）
                CURLOPT_WRITEFUNCTION => static function (CurlHandle $c, string $data) use (&$bufs, $id): int {
                    $bufs[$id] .= $data;

                    return strlen($bufs[$id]) >= self::READ_BYTES ? 0 : strlen($data);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $active[$id] = $job + ['host' => $host];
        }
    }

    /**
     * v10 `ContentCheck::judge()`。
     *
     * @return array{ok: bool, msg: string, net?: bool}
     */
    public static function judge(string $type, string $url, string $body, int $code, string $contentType, int $errno): array
    {
        if ($errno !== CURLE_OK && !($errno === CURLE_WRITE_ERROR && $body !== '')) {
            return ['ok' => false, 'net' => true, 'msg' => (string) lang('admin.content_check.err_net', [curl_strerror($errno) ?? ('curl errno ' . $errno)])];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'msg' => 'HTTP ' . $code];
        }
        $isHtml = stripos($contentType, 'text/html') !== false;
        if ($type === 'image') {
            return $isHtml ? ['ok' => false, 'msg' => (string) lang('admin.content_check.err_not_image')] : ['ok' => true, 'msg' => ''];
        }
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (str_ends_with($path, '.m3u8') && !str_starts_with(ltrim($body, "\xEF\xBB\xBF \t\r\n"), '#EXTM3U')) {
            return ['ok' => false, 'msg' => (string) lang('admin.content_check.err_not_m3u8')];
        }

        return ['ok' => true, 'msg' => ''];
    }
}
