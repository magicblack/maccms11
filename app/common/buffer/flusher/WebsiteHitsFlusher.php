<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 网址导航点击计数刷写（阶段 4D「前台与计数」计划，与 `art`/`manga`/`vod`
 * 一致：日/周/月归零口径、「已删除内容遗留计数丢弃」均由通用基类
 * `ContentHitsFlusher` 提供，本类只声明缓冲 name 与表名。注意这只是点击量
 * `hits*`，带回流量 `referer*` 是另一套列，由 `WebsiteRefererFlusher`
 * 单独处理，不走这个类。
 */
final class WebsiteHitsFlusher extends ContentHitsFlusher
{
    public function __construct()
    {
        parent::__construct('website_hits', 'website');
    }
}
