<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\service\plugin\kanjutheme\ShortDramaFeedService;
use app\Request;
use think\Response;

/**
 * 短剧竖屏 feed / 沉浸页（数据来自 {@see ShortDramaFeedService}）。
 */
final class ShortDrama extends Base
{
    private const LIMIT = 12;

    public function index(Request $request): Response
    {
        $feed = $this->feedService()->feed($request, self::LIMIT, '');

        return $this->render('short_drama/index', [
            'short_id'    => null,
            'items'       => $feed['items'],
            'next_cursor' => $feed['next_cursor'],
            'feed_source' => $feed['source'],
        ]);
    }

    public function show(Request $request, string $id = ''): Response
    {
        $id    = (string) $request->param('id', $id);
        $items = $this->feedService()->feedItemsForSsr($request, self::LIMIT);
        $total = max(1, count($items));

        $index = 0;
        if (ctype_digit($id)) {
            $asInt = (int) $id;
            $found = false;
            foreach ($items as $i => $it) {
                if ((int) ($it['vod_id'] ?? $it['id'] ?? 0) === $asInt) {
                    $index = $i;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $pin = $this->feedService()->cardForVod($request, $asInt);
                if ($pin !== null) {
                    $items = array_values(array_filter(
                        $items,
                        static fn (array $it): bool => (int) ($it['vod_id'] ?? $it['id'] ?? 0) !== $asInt,
                    ));
                    array_unshift($items, $pin);
                    $index = 0;
                    $found = true;
                }
            }
            // 仅在 id 无法解析为影片、且落在当前 feed 条数内时，保留旧的「按序号」回落（非 vod_id 直链）。
            if (!$found && $asInt >= 1 && $asInt <= $total) {
                $index = ($asInt - 1) % $total;
            }
        }

        return $this->render('short_drama/show', [
            'short_id'    => $id,
            'short_index' => $index,
            'items'       => $items,
        ]);
    }

    private function feedService(): ShortDramaFeedService
    {
        /** @var ShortDramaFeedService $svc */
        $svc = app(ShortDramaFeedService::class);

        return $svc;
    }
}
