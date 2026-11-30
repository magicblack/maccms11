<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

/**
 * IMDb 建议接口（v10 `ImdbExternalSourceProvider`）。只需 `enabled`（`api_key` 配置项 v10 就没读过）。URL 模板的 `__prefix__` 是关键词首字符小写
 * （不是 a-z0-9 时用 `x`），`__query__` 是 rawurlencode 的关键词。读响应的 `d` 数组：`id`、`l`（标题）必填，`y` 年份、`s` 演员、`i.imageUrl` 封面。
 * 最近列表就是用 `recent_seed_query`（缺省 `popular`）搜一次。
 */
final class ImdbSource implements ExternalSourceProvider
{
    /**
     * @param array{enabled: bool, search_url: string, recent_seed_query: string, user_agent: string} $config
     */
    public function __construct(private readonly array $config, private readonly ExternalSourceHttp $http)
    {
    }

    public function code(): string
    {
        return 'imdb';
    }

    public function label(): string
    {
        return 'IMDb';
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
        $prefix = strtolower(substr($keyword, 0, 1));
        if (preg_match('/[a-z0-9]/', $prefix) !== 1) {
            $prefix = 'x';
        }
        $url  = str_replace(['__query__', '__prefix__', '__limit__'], [rawurlencode($keyword), $prefix, (string) $limit], $tpl);
        $json = $this->http->getJson('imdb', $url, ['Accept: application/json', 'User-Agent: ' . trim($this->config['user_agent'])]);
        if (empty($json['d']) || !is_array($json['d'])) {
            return [];
        }

        return array_slice($this->normalize($json['d']), 0, $limit);
    }

    public function fetchRecent(array $options = []): array
    {
        if (!$this->config['enabled']) {
            return [];
        }
        $limit = max(1, min(50, (int) ($options['limit'] ?? 20)));

        return $this->search(trim($this->config['recent_seed_query']), ['limit' => $limit]);
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function normalize(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id    = trim((string) ($row['id'] ?? ''));
            $title = trim((string) ($row['l'] ?? ''));
            if ($id === '' || $title === '') {
                continue;
            }
            $year    = isset($row['y']) ? (string) $row['y'] : '';
            $snippet = isset($row['s']) ? (string) $row['s'] : '';
            if ($year !== '') {
                $snippet .= ($snippet === '' ? '' : ' | ') . $year;
            }
            $cover = !empty($row['i']) && is_array($row['i']) && !empty($row['i']['imageUrl']) ? (string) $row['i']['imageUrl'] : '';

            $out[] = [
                'item_key'     => $id, 'item_mid' => 1, 'item_title' => $title, 'item_subtitle' => 'IMDb', 'item_snippet' => $snippet,
                'item_url'     => 'https://www.imdb.com/title/' . $id . '/', 'item_cover' => $cover, 'item_score' => 0, 'item_release_date' => $year,
                'item_payload' => (string) json_encode($row, JSON_UNESCAPED_UNICODE),
            ];
        }

        return $out;
    }
}
