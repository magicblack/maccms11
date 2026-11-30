<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use app\common\util\SiteUrl;

/**
 * 友情链接「检测回链」（，v10 `admin/controller/Index.php:223 check_back_link` →
 * `common.php:901 mac_check_back_link`）：抓对方页面，看页面源码里是否含本站地址（`site.url` 的主机部分）或手机域名。
 * 网址导航列表的「检测」（v10 `view_new/website/index.html:130`，）同用本类。
 *
 * v10 判定就是 `strpos($html, $site_url) !== false`（区分大小写的子串匹配，不解析 HTML、不要求是 `<a>`），
 * 抓取失败时 `$html` 为空串，结果就是「回链异常」。v11 逐点照做，但抓取走 {@see SafeHttpClient}
 * （v10 用裸 curl 且关证书校验，v11 不允许出站请求绕过 SSRF 防线与响应体上限）；被拦截 / 超大 / 网络失败同样
 * 判为异常，另给出 `error` 原因供后台提示。
 */
final class LinkBackCheckService
{
    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
    ) {
    }

    /**
     * @return array{normal: bool, site_url: string, wap_url: string, error: ?string}
     */
    public function check(string $url): array
    {
        // ：v10 比对的 `site_url`/`site_wapurl` 都不带协议（`common.php:897-934`），对方页面写 `https://域名`、
        // `//域名` 都算；v11 `site.url` 带协议，取主机部分。手机域名是默认站点绑定的 `mobile` 域名。
        $siteUrl = SiteUrl::withoutScheme((string) $this->configService->get('site')['url']);
        $wapUrl  = (string) $this->domainResolver->mobileDomainForSite(null);

        // 没配站点地址就没有可检测的目标（v10 空串 `strpos` 在 PHP 7 下为 false、PHP 8 下为 0，行为不一致，
        // v11 明确判为异常，不把「什么都没检查」报成正常）。
        if ($siteUrl === '') {
            return ['normal' => false, 'site_url' => $siteUrl, 'wap_url' => $wapUrl, 'error' => 'site_url_empty'];
        }

        try {
            $html = $this->httpClient->get($url)->body;
        } catch (BlockedUrlException) {
            return ['normal' => false, 'site_url' => $siteUrl, 'wap_url' => $wapUrl, 'error' => 'blocked'];
        } catch (ResponseTooLargeException) {
            return ['normal' => false, 'site_url' => $siteUrl, 'wap_url' => $wapUrl, 'error' => 'too_large'];
        } catch (NetworkException) {
            return ['normal' => false, 'site_url' => $siteUrl, 'wap_url' => $wapUrl, 'error' => 'network'];
        }

        // v10 两个地址各判一次、以后一次为准（只含主站地址、不含手机地址时报异常）； 定为任一命中即正常。
        $normal = str_contains($html, $siteUrl) || ($wapUrl !== '' && str_contains($html, $wapUrl));

        return ['normal' => $normal, 'site_url' => $siteUrl, 'wap_url' => $wapUrl, 'error' => null];
    }
}
