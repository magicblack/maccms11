<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

/**
 * 豆瓣（v10 `DoubanExternalSourceProvider`）。只需 `enabled`。搜索 URL 模板里 `{query}`/`__query__` 换成 rawurlencode 的关键词、`{limit}`/`__limit__` 换成条数；
 * 最近列表读响应的 `subjects`。`item_key` = `subject_<id>`；响应没给 `url` 时用 `movie.douban.com/subject/<id>/`。
 */
final class DoubanSource implements ExternalSourceProvider
{
    /**
     * @param array{enabled: bool, search_url: string, recent_url: string, referer: string, user_agent: string} $config
     */
    public function __construct(private readonly array $config, private readonly ExternalSourceHttp $http)
    {
    }

    public function code(): string
    {
        return 'douban';
    }

    public function label(): string
    {
        return 'Douban';
    }

    public function search(string $keyword, array $options = []): array
    {
        $keyword = trim($keyword);
        if (!$this->config['enabled'] || $keyword === '') {
            return [];
        }
        $limit = max(1, min(20, (int) ($options['limit'] ?? 8)));
        $tpl   = trim($this->config['search_url']);
        if ($tpl === '') {
            return [];
        }
        $url  = str_replace(['{query}', '{limit}', '__query__', '__limit__'], [rawurlencode($keyword), (string) $limit, rawurlencode($keyword), (string) $limit], $tpl);
        $json = $this->http->getJson('douban', $url, $this->headers());

        return array_slice($this->normalizeSearch($json), 0, $limit);
    }

    public function fetchRecent(array $options = []): array
    {
        if (!$this->config['enabled']) {
            return [];
        }
        $limit = max(1, min(50, (int) ($options['limit'] ?? 20)));
        $tpl   = trim($this->config['recent_url']);
        if ($tpl === '') {
            return [];
        }
        $json = $this->http->getJson('douban', str_replace(['{limit}', '__limit__'], (string) $limit, $tpl), $this->headers());
        $rows = isset($json['subjects']) && is_array($json['subjects']) ? $json['subjects'] : [];

        return array_slice($this->normalizeRecent($rows), 0, $limit);
    }

    /** @return list<string> */
    private function headers(): array
    {
        return [
            'Accept: application/json',
            'Referer: ' . trim($this->config['referer']),
            'User-Agent: ' . trim($this->config['user_agent']),
        ];
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeSearch(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id    = trim((string) ($row['id'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            if ($id === '' || $title === '') {
                continue;
            }
            $url      = trim((string) ($row['url'] ?? ''));
            $url      = $url === '' ? 'https://movie.douban.com/subject/' . $id . '/' : $url;
            $subTitle = trim((string) ($row['sub_title'] ?? ''));
            $year     = trim((string) ($row['year'] ?? ''));
            $rate     = (float) ($row['rate'] ?? 0);
            $snippet  = $subTitle;
            if ($year !== '') {
                $snippet .= ($snippet === '' ? '' : ' | ') . $year;
            }
            if ($rate > 0) {
                $snippet .= ($snippet === '' ? '' : ' | ') . '★ ' . round($rate, 1);
            }
            $out[] = [
                'item_key'     => 'subject_' . $id, 'item_mid' => 1, 'item_title' => $title, 'item_subtitle' => $subTitle, 'item_snippet' => $snippet,
                'item_url'     => $url, 'item_cover' => (string) ($row['cover'] ?? ''), 'item_score' => $rate, 'item_release_date' => $year,
                'item_payload' => (string) json_encode($row, JSON_UNESCAPED_UNICODE),
            ];
        }

        return $out;
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeRecent(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id    = trim((string) ($row['id'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            if ($id === '' || $title === '') {
                continue;
            }
            $url   = trim((string) ($row['url'] ?? ''));
            $url   = $url === '' ? 'https://movie.douban.com/subject/' . $id . '/' : $url;
            $rate  = (float) ($row['rate'] ?? 0);
            $out[] = [
                'item_key'     => 'subject_' . $id, 'item_mid' => 1, 'item_title' => $title, 'item_subtitle' => 'Douban',
                'item_snippet' => $rate > 0 ? '★ ' . round($rate, 1) : '', 'item_url' => $url, 'item_cover' => (string) ($row['cover'] ?? ''),
                'item_score'   => $rate, 'item_release_date' => '', 'item_payload' => (string) json_encode($row, JSON_UNESCAPED_UNICODE),
            ];
        }

        return $out;
    }
}
