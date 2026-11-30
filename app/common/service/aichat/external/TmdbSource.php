<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

/**
 * TMDB（v10 `TmdbExternalSourceProvider`）。需要 `enabled` 且 `api_key` 非空。搜索 `/search/multi`（`include_adult=false`），
 * 最近 `/trending/all/day`；`person` 类型、无 id、无标题的条目丢弃。`item_key` = `<media_type>_<id>`，链接 `themoviedb.org/(tv|movie)/<id>`。
 */
final class TmdbSource implements ExternalSourceProvider
{
    /**
     * @param array{enabled: bool, api_key: string, base_url: string, image_base_url: string, language: string, region: string} $config
     */
    public function __construct(private readonly array $config, private readonly ExternalSourceHttp $http)
    {
    }

    public function code(): string
    {
        return 'tmdb';
    }

    public function label(): string
    {
        return 'TMDB';
    }

    public function search(string $keyword, array $options = []): array
    {
        $keyword = trim($keyword);
        if ($keyword === '' || !$this->isEnabled()) {
            return [];
        }
        $limit = max(1, min(20, (int) ($options['limit'] ?? 8)));
        $rows  = $this->request('/search/multi', [
            'query' => $keyword, 'page' => 1, 'include_adult' => 'false', 'language' => $this->language(), 'region' => trim($this->config['region']),
        ]);

        return array_slice($this->normalize($rows), 0, $limit);
    }

    public function fetchRecent(array $options = []): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $limit = max(1, min(50, (int) ($options['limit'] ?? 20)));
        $rows  = $this->request('/trending/all/day', ['language' => $this->language()]);

        return array_slice($this->normalize($rows), 0, $limit);
    }

    private function isEnabled(): bool
    {
        return $this->config['enabled'] && trim($this->config['api_key']) !== '';
    }

    private function language(): string
    {
        $lang = trim($this->config['language']);

        return $lang === '' ? 'zh-CN' : $lang;
    }

    /**
     * @param array<string, scalar> $params
     *
     * @return array<mixed>
     */
    private function request(string $path, array $params): array
    {
        $base              = rtrim(trim($this->config['base_url']), '/');
        $base              = $base === '' ? 'https://api.themoviedb.org/3' : $base;
        $params['api_key'] = trim($this->config['api_key']);

        $json = $this->http->getJson('tmdb', $base . $path . '?' . http_build_query($params), ['Accept: application/json']);

        return !empty($json['results']) && is_array($json['results']) ? $json['results'] : [];
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function normalize(array $rows): array
    {
        $image = rtrim(trim($this->config['image_base_url']), '/');
        $image = $image === '' ? 'https://image.tmdb.org/t/p/w500' : $image;

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mediaType = strtolower((string) ($row['media_type'] ?? ''));
            $id        = (int) ($row['id'] ?? 0);
            $title     = trim((string) ($row['title'] ?? ($row['name'] ?? '')));
            if ($mediaType === 'person' || $id <= 0 || $title === '') {
                continue;
            }
            $release  = trim((string) ($row['release_date'] ?? ($row['first_air_date'] ?? '')));
            $overview = trim((string) ($row['overview'] ?? ''));
            $vote     = (float) ($row['vote_average'] ?? 0);
            if ($overview === '') {
                $overview = implode(' · ', array_filter([
                    $mediaType !== '' ? strtoupper($mediaType) : '',
                    $release,
                    $vote > 0 ? 'TMDB ★ ' . round($vote, 1) : '',
                ]));
            }
            $poster = trim((string) ($row['poster_path'] ?? ''));

            $out[] = [
                'item_key'          => $mediaType . '_' . $id,
                'item_mid'          => 1,
                'item_title'        => $title,
                'item_subtitle'     => strtoupper($mediaType === '' ? 'mixed' : $mediaType),
                'item_snippet'      => $overview,
                'item_url'          => 'https://www.themoviedb.org/' . ($mediaType === 'tv' ? 'tv' : 'movie') . '/' . $id,
                'item_cover'        => $poster === '' ? '' : $image . $poster,
                'item_score'        => $vote,
                'item_release_date' => $release,
                'item_payload'      => (string) json_encode($row, JSON_UNESCAPED_UNICODE),
            ];
        }

        return $out;
    }
}
