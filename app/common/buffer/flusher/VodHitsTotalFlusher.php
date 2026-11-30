<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 影片点击「只加总数」刷写：v10 旧入口供应 `ac=detail` 的 `detail_inc_hits` 是
 * `Vod::fieldData(['vod_id'=>..], ['vod_hits'=>['inc',1]])`（`Provide.php:144-150`），只加
 * `vod_hits` 一列。原生 `POST /api/vods/{id}/hit` 仍走 `vod_hits` 缓冲的四列滚动口径
 * （`VodHitsFlusher`），两者互不影响。
 */
final class VodHitsTotalFlusher extends ContentHitsFlusher
{
    public function __construct()
    {
        parent::__construct('vod_hits_total', 'vod', true, true);
    }
}
