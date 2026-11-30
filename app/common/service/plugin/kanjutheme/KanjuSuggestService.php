<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\exception\ApiException;
use app\common\service\SearchService;

/** 热词 + 可执行搜片 plan（§2.7）。 */
final class KanjuSuggestService
{
    public function __construct(
        private readonly SearchService $search,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function suggest(string $mode, string $q, string $lang, string $ip, string $visitorId): array
    {
        $mode  = $mode === 'input' ? 'input' : 'home';
        $items = [];
        foreach ($this->search->hotWords(12, 7) as $row) {
            $keyword = trim($row['keyword']);
            if ($keyword === '') {
                continue;
            }
            $items[] = [
                'keyword' => $keyword,
                'count'   => $row['count'],
                'plan'    => [
                    'scope'  => 'all',
                    'mode'   => 'fast',
                    'action' => $mode === 'home' ? 'chip_submit' : 'input_submit',
                    'q'      => $keyword,
                ],
            ];
        }

        if ($mode === 'input' && trim($q) !== '') {
            // 核心联想只认 wd/module/lang（多传 limit 会 422），并按 (IP, 访客) 限流——IP 写死会让全站共用一个额度。
            // 搜索关闭（search_disabled）时只回热词，不让整个联想 500/403。
            try {
                $suggest = $this->search->suggest(['wd' => $q], $lang, $ip, $visitorId);
            } catch (ApiException) {
                $suggest = ['items' => []];
            }
            foreach (array_slice($suggest['items'], 0, 8) as $it) {
                $keyword = trim((string) ($it['name'] ?? ''));
                if ($keyword === '') {
                    continue;
                }
                $items[] = [
                    'keyword' => $keyword,
                    'count'   => 0,
                    'plan'    => [
                        'scope'  => 'all',
                        'mode'   => 'fast',
                        'action' => 'input_submit',
                        'q'      => $keyword,
                    ],
                ];
            }
        }

        return ['mode' => $mode, 'items' => $items];
    }
}
