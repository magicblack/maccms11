<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ConfigService;

/**
 * 采集入库后是否投递封面下载：照 v10 `$config_sync_pic = $param['sync_pic_opt'] > 0 ? $param['sync_pic_opt'] : $config['pic']`
 * （`Collect.php:620,1436,1770,2045,2367,3018`，`$config` 是本类型的 `collect.<类型>`）。资源站 `sync_pic_opt`：
 * `1` 恒开启、`2` 恒关闭、`0` 跟随全局——按条目的内容类型读 `collect.sync_pic_<类型>`（v10 每类一个 `pic` 开关，出厂都是关）。
 */
final class CollectImageSyncPolicy
{
    /** 内容 `mid` => `collect.sync_pic_<类型>` 的类型后缀。 */
    private const TYPES = [
        CollectIngestService::MID_VOD     => 'vod',
        CollectIngestService::MID_ART     => 'art',
        CollectIngestService::MID_MANGA   => 'manga',
        CollectIngestService::MID_ACTOR   => 'actor',
        CollectIngestService::MID_ROLE    => 'role',
        CollectIngestService::MID_WEBSITE => 'website',
    ];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function enabled(int $syncPicOpt, int $mid): bool
    {
        return match ($syncPicOpt) {
            1       => true,
            2       => false,
            default => isset(self::TYPES[$mid]) && (bool) ($this->configService->get('collect')['sync_pic_' . self::TYPES[$mid]] ?? false),
        };
    }
}
