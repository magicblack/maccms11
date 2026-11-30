<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

/**
 * 追剧日历频道列：按 resolveCalChannels 定义把当日条目收成 channels[]。
 */
final class WatchCalendarChannels
{
    /**
     * 当日「本日共 N / 日徽章」= 页面上各频道列 total 相加（含热播）。
     * 与 build() 各列 total 同源；热播与内容列重叠会重复计入——产品口径要求上面 N=下面四列之和。
     *
     * @param list<array{key?: string, name?: string, match?: string, kinds?: list<string>, type_ids?: list<int>}> $channels
     * @param list<array<string, mixed>>                                                                          $items
     */
    public static function contentDayTotal(array $channels, array $items): int
    {
        $sum = 0;
        foreach ($channels as $col) {
            $sum += count(self::matchItems($col, $items));
        }

        return $sum;
    }

    /**
     * @param array{match?: string, kinds?: list<string>, type_ids?: list<int>} $col
     * @param list<array<string, mixed>>                                       $items
     *
     * @return list<array<string, mixed>>
     */
    public static function matchItems(array $col, array $items): array
    {
        $match = (string) ($col['match'] ?? '');

        return match ($match) {
            'hits'  => $items,
            'kinds' => array_values(array_filter(
                $items,
                static fn (array $it): bool => in_array((string) ($it['content_kind'] ?? ''), $col['kinds'] ?? [], true),
            )),
            default => array_values(array_filter(
                $items,
                static function (array $it) use ($col): bool {
                    $tid = (int) ($it['type_id'] ?? 0);

                    return $tid > 0 && in_array($tid, $col['type_ids'] ?? [], true);
                },
            )),
        };
    }

    /**
     * @param list<array{key: string, name: string, match: string, kinds: list<string>, type_ids: list<int>, more: string}> $channels
     * @param list<array<string, mixed>>                                                                                    $items 已含 type_id, content_kind, heat_score
     *
     * @return list<array{key: string, name: string, more: string, total: int, preview: list<array<string, mixed>>, cursor: ?string}>
     */
    public static function build(array $channels, array $items, int $limit, int $offset = 0): array
    {
        $limit  = max(1, $limit);
        $offset = max(0, $offset);
        $out    = [];
        foreach ($channels as $col) {
            $matched = self::matchItems($col, $items);
            usort($matched, static function (array $a, array $b): int {
                return ((float) ($b['heat_score'] ?? 0)) <=> ((float) ($a['heat_score'] ?? 0))
                    ?: ((int) ($b['vod_id'] ?? 0))       <=> ((int) ($a['vod_id'] ?? 0));
            });
            $total   = count($matched);
            $preview = array_slice($matched, $offset, $limit);
            $nextOff = $offset + count($preview);
            $out[]   = [
                'key'     => $col['key'],
                'name'    => $col['name'],
                'more'    => $col['more'],
                'total'   => $total,
                'preview' => $preview,
                'cursor'  => $nextOff < $total
                    ? base64_encode((string) json_encode(['o' => $nextOff], JSON_THROW_ON_ERROR))
                    : null,
            ];
        }

        return $out;
    }
}
