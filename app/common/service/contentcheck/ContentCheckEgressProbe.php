<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

/**
 * 外网连通性探测：并发 HEAD 四个公网站点，任一返回 HTTP 状态码（> 0）即视为外网通；
 * 结果在进程内缓存 60 秒。目标是写死的公网地址（不来自用户输入），不经 SafeHttpClient。
 */
final class ContentCheckEgressProbe implements ContentCheckEgressProbeInterface
{
    private const URLS = [
        'https://www.baidu.com/',
        'https://www.qq.com/',
        'https://www.cloudflare.com/cdn-cgi/trace',
        'https://www.google.com/generate_204',
    ];

    private const CACHE_SECONDS = 60;

    /** @var array{0: bool, 1: int}|null */
    private ?array $cache = null;

    public function ok(): bool
    {
        if ($this->cache !== null && time() - $this->cache[1] < self::CACHE_SECONDS) {
            return $this->cache[0];
        }

        $mh      = curl_multi_init();
        $handles = [];
        foreach (self::URLS as $url) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_NOBODY         => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_USERAGENT      => 'Mozilla/5.0',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }

        // 任一站点有响应即可提前结束，不必等被墙 / 超时的那几个
        $ok = false;
        do {
            curl_multi_exec($mh, $running);
            while (($info = curl_multi_info_read($mh)) !== false) {
                if ((int) curl_getinfo($info['handle'], CURLINFO_HTTP_CODE) > 0) {
                    $ok = true;
                }
            }
            if (!$ok && $running > 0) {
                curl_multi_select($mh, 1.0);
            }
        } while (!$ok && $running > 0);

        foreach ($handles as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        $this->cache = [$ok, time()];

        return $ok;
    }
}
