<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use think\Response;

/**
 * Same-origin HLS/media proxy used by the lulu theme player.
 * Browser requests to some CDNs fail CORS or land on a geo 404 shell,
 * while a server-side fetch of the same m3u8 succeeds. This endpoint
 * only fetches public http(s) media URLs (allowlisted path/host/port)
 * and rewrites playlists so segments stay same-origin.
 *
 * DNS 先解析并钉死 IP（CURLOPT_RESOLVE），避免校验与请求两次解析的 rebinding。
 */
final class MediaProxy extends BaseController
{
    public function show(): Response
    {
        $method = strtoupper($this->request->method());
        if ($method === 'OPTIONS') {
            return Response::create('', 'html', 204);
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return Response::create('method not allowed', 'html', 405)->header(['Allow' => 'GET, HEAD, OPTIONS']);
        }

        $raw       = (string) $this->request->get('u', '');
        $checkOnly = (string) $this->request->get('check', '') !== '';
        $target    = self::validateUrl($raw, $checkOnly);
        if ($target === null) {
            return Response::create('bad url', 'html', 400)->header(['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if ($checkOnly) {
            $fetched = self::fetchOnce($target);
            $status  = $fetched['status'];
            $body    = $fetched['body'];
            if ($status >= 300 && $status < 400 && $fetched['location'] !== '') {
                $loc = self::validateUrl(self::absUrl($target, $fetched['location']), true);
                if ($loc !== null) {
                    $fetched = self::fetchOnce($loc);
                    $status  = $fetched['status'];
                    $body    = $fetched['body'];
                }
            }
            if (str_contains($body, '请使用国内网络')) {
                $status = 404;
            }

            return Response::create(
                json_encode(['status' => $status], JSON_UNESCAPED_UNICODE),
                'html',
                200
            )->header(['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        $current     = $target;
        $status      = 0;
        $body        = '';
        $contentType = '';
        for ($hop = 0; $hop < 5; $hop++) {
            $current = self::validateUrl($current);
            if ($current === null) {
                return Response::create('bad redirect', 'html', 400)->header(['Content-Type' => 'text/plain; charset=utf-8']);
            }
            $fetched = self::fetchOnce($current);
            if ($fetched['error'] !== null) {
                return Response::create('upstream error', 'html', 502)->header(['Content-Type' => 'text/plain; charset=utf-8']);
            }
            $status      = $fetched['status'];
            $body        = $fetched['body'];
            $contentType = $fetched['contentType'];
            if ($status >= 300 && $status < 400 && $fetched['location'] !== '') {
                $current = self::absUrl($current, $fetched['location']);
                continue;
            }
            break;
        }

        if ($status < 200 || $status >= 300) {
            $code = ($status >= 400 && $status < 600) ? $status : 502;

            return Response::create('upstream ' . $status, 'html', $code)->header(['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $isPlaylist = str_contains(strtolower($contentType), 'mpegurl')
            || str_contains(strtolower($contentType), 'm3u8')
            || str_starts_with(ltrim($body), '#EXTM3U');

        $headers = ['X-Content-Type-Options' => 'nosniff'];
        if ($isPlaylist) {
            $body                     = self::rewritePlaylist($body, $current);
            $headers['Content-Type']  = 'application/vnd.apple.mpegurl';
            $headers['Cache-Control'] = 'public, max-age=15';
        } else {
            $headers['Content-Type']  = $contentType !== '' ? $contentType : 'application/octet-stream';
            $headers['Cache-Control'] = 'public, max-age=60';
        }

        if ($method === 'HEAD') {
            $body = '';
        }

        return Response::create($body, 'html', 200)->header($headers);
    }

    private static function absUrl(string $base, string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            return $base;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref) === 1) {
            return $ref;
        }
        $p = parse_url($base);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return $ref;
        }
        $scheme = (string) $p['scheme'];
        $origin = $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($ref, '//')) {
            return $scheme . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . $ref;
        }
        $path = (string) ($p['path'] ?? '/');
        $dir  = preg_replace('#/[^/]*$#', '/', $path);
        if (!is_string($dir) || $dir === '') {
            $dir = '/';
        }
        $full = $dir . $ref;
        $full = (string) preg_replace('#/\./#', '/', $full);
        while (preg_match('#/[^/]+/\.\./#', $full) === 1) {
            $full = (string) preg_replace('#/[^/]+/\.\./#', '/', $full, 1);
        }

        return $origin . $full;
    }

    /**
     * 解析主机到公网 IP；任一解析结果落在私网/保留段则拒绝。
     */
    private static function resolvePublicIp(string $host): ?string
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '0.0.0.0') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ok = (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

            return $ok ? $host : null;
        }
        $ips = [];
        $a   = @gethostbynamel($host);
        if (is_array($a)) {
            $ips = array_merge($ips, $a);
        }
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $row) {
                if (!empty($row['ipv6'])) {
                    $ips[] = (string) $row['ipv6'];
                }
            }
        }
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return (string) $ips[0];
    }

    private static function validateUrl(string $url, bool $allowSharePage = false): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) {
            return null;
        }
        $p = parse_url($url);
        if (!$p || empty($p['scheme']) || empty($p['host']) || !empty($p['user']) || !empty($p['pass'])) {
            return null;
        }
        $scheme = strtolower((string) $p['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }
        $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port !== 80 && $port !== 443) {
            return null;
        }
        if (self::resolvePublicIp((string) $p['host']) === null) {
            return null;
        }
        $path    = (string) ($p['path'] ?? '/');
        $isMedia = preg_match('/\.(m3u8|ts|m4s|mp4|key|aac|vtt|webvtt|jpg|jpeg|png|webp)(\z|\?)/i', $path) === 1;
        $isShare = $allowSharePage && preg_match('#/share/[0-9a-fA-F]{8,}#', $path)                        === 1;
        if (!$isMedia && !$isShare) {
            return null;
        }

        return $url;
    }

    /**
     * @return array{status:int,body:string,contentType:string,location:string,error:?string}
     */
    private static function fetchOnce(string $url): array
    {
        $p = parse_url($url);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'location' => '', 'error' => 'parse'];
        }
        $host   = (string) $p['host'];
        $scheme = strtolower((string) $p['scheme']);
        $port   = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);
        $ip     = self::resolvePublicIp($host);
        if ($ip === null) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'location' => '', 'error' => 'dns'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'location' => '', 'error' => 'init'];
        }
        // 钉死校验时解析到的 IP，消除 DNS rebinding TOCTOU
        $resolveHost = $host;
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $resolveHost = '[' . $host . ']';
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER     => ['Accept: */*'],
            CURLOPT_HEADER         => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // IPv6 地址须加方括号，否则 CURLOPT_RESOLVE 解析失败
            CURLOPT_RESOLVE => [$resolveHost . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
        ]);
        $blob       = curl_exec($ch);
        $status     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $err        = curl_error($ch);
        curl_close($ch);
        if (!is_string($blob)) {
            return ['status' => 0, 'body' => '', 'contentType' => '', 'location' => '', 'error' => $err !== '' ? $err : 'exec'];
        }
        $headerBlob = substr($blob, 0, $headerSize);
        $body       = substr($blob, $headerSize);
        $headers    = [];
        foreach (preg_split("/\r\n|\n|\r/", $headerBlob) ?: [] as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }

        return [
            'status'      => $status,
            'body'        => $body,
            'contentType' => $headers['content-type'] ?? '',
            'location'    => $headers['location']     ?? '',
            'error'       => null,
        ];
    }

    private static function rewritePlaylist(string $body, string $baseUrl): string
    {
        $proxyBase = '/api/media-proxy?u=';
        $lines     = preg_split("/\r\n|\n|\r/", $body);
        if ($lines === false) {
            return $body;
        }
        $out = [];
        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                $out[] = preg_replace_callback('/URI="([^"]+)"/', static function (array $m) use ($baseUrl, $proxyBase): string {
                    $abs = self::validateUrl(self::absUrl($baseUrl, $m[1]));
                    if ($abs === null) {
                        return $m[0];
                    }

                    return 'URI="' . $proxyBase . rawurlencode($abs) . '"';
                }, $line);
                continue;
            }
            $abs = self::validateUrl(self::absUrl($baseUrl, $line));
            if ($abs === null) {
                $out[] = $line;
                continue;
            }
            $out[] = $proxyBase . rawurlencode($abs);
        }

        return implode("\n", $out) . "\n";
    }
}
