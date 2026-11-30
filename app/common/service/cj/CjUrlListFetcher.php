<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\service\http\SafeHttpClient;

/**
 * 抓一页列表页并抽取详情页链接（阶段 8「采集与数据交换」计划 8D）：
 * `app\common\job\Cj\UrlJob` 与「规则测试·预览列表页」（`POST
 * /admin/cj-nodes/{id}/test-url-list`）共用同一份逻辑，保证"预览看到的"
 * 与"真实抓取产出的"一致。出站请求统一走 `SafeHttpClient`（SSRF/大小/
 * 超时防线），字符集非 UTF-8 时按节点配置的 `source_charset` 转码。
 */
final class CjUrlListFetcher
{
    public function __construct(private readonly SafeHttpClient $httpClient)
    {
    }

    /**
     * @param array<string, mixed> $node `cj_node` 原始行
     *
     * @return list<array{url: string, title: string}>
     */
    public function fetch(array $node, string $listUrl): array
    {
        $html = $this->fetchHtml($node, $listUrl);

        $raw = CjRuleEngine::extractUrlList(
            $html,
            (string) $node['url_start'],
            (string) $node['url_end'],
            (string) $node['url_contain'],
            (string) $node['url_except'],
        );

        $items = [];
        foreach ($raw as $entry) {
            $title = trim($entry['title']);
            if ($entry['href'] === '' || $title === '') {
                continue;
            }
            $url = CjRuleEngine::resolveUrl($entry['href'], $listUrl, (string) $node['page_base']);
            if (preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }
            $items[] = ['url' => $url, 'title' => $title];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function fetchHtml(array $node, string $url): string
    {
        $body = $this->httpClient->get($url, SafeHttpClient::MAX_PAGE_BYTES)->body;

        return CjCharset::toUtf8($body, (string) $node['source_charset']);
    }
}
