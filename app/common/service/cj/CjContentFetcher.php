<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\service\http\SafeHttpClient;

/**
 * 抓一个详情页并按节点规则抽取字段（阶段 8「采集与数据交换」计划 8D，
 * v10 `Collection::get_content()`）：`app\common\job\Cj\ContentJob` 与
 * 「规则测试·预览详情字段」（`POST /admin/cj-nodes/{id}/test-detail`）共用
 * 同一份逻辑。正文分页（`content_page_start`/`content_page_end` 圈出分页
 * 导航区域）：
 *
 * - `content_page_rule=2`（上下页模式）：从首页分页区域找链接文本包含
 *   `content_nextpage` 标记的那个链接，跟过去取正文，如此反复，直到找不到
 *   下一页或达到 `MAX_HOPS` 跳（防止配置错误导致的无限链）。
 * - `content_page_rule=1`（全部罗列模式）：只看首页分页区域列出的全部链接
 *   （去重），逐个取正文，不再检查这些子页自身的分页区域（与 v10 行为
 *   一致——`get_content()` 对罗列出来的子页固定传 `$page=1`）。
 *
 * 每一跳都经 `SafeHttpClient`（SSRF/大小/超时防线），累计正文长度按
 * `CjRuleEngine::MAX_HTML_LENGTH` 截断。
 */
final class CjContentFetcher
{
    /** 分页链跟随上限，防止配置错误（如 nextpage 标记误配导致自我循环）拖垮一个 Job。 */
    private const MAX_HOPS = 30;

    public function __construct(private readonly SafeHttpClient $httpClient)
    {
    }

    /**
     * @param array<string, mixed> $node `cj_node` 原始行
     *
     * @return array{title: string, type: string, content: string, custom: array<string, string>}
     */
    public function fetch(array $node, string $url): array
    {
        $html = $this->fetchHtml($node, $url);

        $title = CjRuleEngine::extractField($html, (string) $node['title_rule'], (string) $node['title_html_rule']);
        $type  = CjRuleEngine::extractField($html, (string) $node['type_rule'], (string) $node['type_html_rule']);

        $customConfig = (array) json_decode((string) $node['customize_config'], true);
        $custom       = [];
        foreach ($customConfig as $field) {
            if (!is_array($field) || !isset($field['en_name'])) {
                continue;
            }
            $custom[(string) $field['en_name']] = CjRuleEngine::extractField(
                $html,
                (string) ($field['rule'] ?? ''),
                (string) ($field['html_rule'] ?? ''),
            );
        }

        $parts   = [CjRuleEngine::extractField($html, (string) $node['content_rule'], (string) $node['content_html_rule'])];
        $visited = [$url];

        $pageStart = (string) $node['content_page_start'];
        $pageEnd   = (string) $node['content_page_end'];
        if ($pageStart !== '' && $pageEnd !== '') {
            $pageRule = (int) $node['content_page_rule'];
            if ($pageRule === 2) {
                $parts = array_merge($parts, $this->followPrevNext($node, $html, $url, $visited));
            } elseif ($pageRule === 1) {
                $parts = array_merge($parts, $this->fetchAllListed($node, $html, $url, $visited));
            }
        }

        $joiner  = (int) $node['content_page'] === 1 ? '[page]' : '';
        $content = implode($joiner, $parts);
        if (strlen($content) > CjRuleEngine::MAX_HTML_LENGTH) {
            $content = substr($content, 0, CjRuleEngine::MAX_HTML_LENGTH);
        }

        return ['title' => $title, 'type' => $type, 'content' => $content, 'custom' => $custom];
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string>         $visited
     *
     * @return list<string>
     */
    private function followPrevNext(array $node, string $html, string $currentUrl, array &$visited): array
    {
        $nextMarker  = (string) $node['content_nextpage'];
        $parts       = [];
        $currentHtml = $html;

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $pageArea = CjRuleEngine::cutHtml($currentHtml, (string) $node['content_page_start'], (string) $node['content_page_end']);
            if ($pageArea === '') {
                break;
            }

            $links   = CjRuleEngine::extractPaginationLinks($pageArea);
            $nextUrl = null;
            foreach ($links as $link) {
                if ($link['href'] === '#' || $nextMarker === '' || !str_contains($link['text'], $nextMarker)) {
                    continue;
                }
                $resolved = CjRuleEngine::resolveUrl($link['href'], $currentUrl, (string) $node['page_base']);
                if (in_array($resolved, $visited, true)) {
                    continue;
                }
                $nextUrl = $resolved;

                break;
            }

            if ($nextUrl === null) {
                break;
            }

            $visited[]   = $nextUrl;
            $currentHtml = $this->fetchHtml($node, $nextUrl);
            $currentUrl  = $nextUrl;
            $piece       = CjRuleEngine::extractField($currentHtml, (string) $node['content_rule'], (string) $node['content_html_rule']);
            if ($piece !== '' && !in_array($piece, $parts, true)) {
                $parts[] = $piece;
            }
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string>         $visited
     *
     * @return list<string>
     */
    private function fetchAllListed(array $node, string $html, string $baseUrl, array &$visited): array
    {
        $pageArea = CjRuleEngine::cutHtml($html, (string) $node['content_page_start'], (string) $node['content_page_end']);
        if ($pageArea === '') {
            return [];
        }

        $links   = CjRuleEngine::extractPaginationLinks($pageArea);
        $targets = [];
        foreach ($links as $link) {
            if ($link['href'] === '' || $link['href'] === '#') {
                continue;
            }
            $resolved = CjRuleEngine::resolveUrl($link['href'], $baseUrl, (string) $node['page_base']);
            if (!in_array($resolved, $targets, true) && !in_array($resolved, $visited, true)) {
                $targets[] = $resolved;
            }
        }

        $parts = [];
        foreach (array_slice($targets, 0, self::MAX_HOPS) as $target) {
            $visited[] = $target;
            $subHtml   = $this->fetchHtml($node, $target);
            $piece     = CjRuleEngine::extractField($subHtml, (string) $node['content_rule'], (string) $node['content_html_rule']);
            if ($piece !== '' && !in_array($piece, $parts, true)) {
                $parts[] = $piece;
            }
        }

        return $parts;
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
