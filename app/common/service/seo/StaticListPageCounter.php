<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ActorPublicService;
use app\common\service\LivePublicService;
use app\common\service\RolePublicService;
use app\common\service\TopicPublicService;
use app\common\service\VodPublicService;
use app\common\service\WebsitePublicService;
use app\web\controller\Plot;
use think\App;

/**
 * 列表页型一共有几页（，v10 `Make.php` `topic_index`/`actor_index`/`role_index`/`plot_index` 按模板分页大小算 `page_count`、
 * 生成第 1..N 页）。直接调各列表页控制器背后的同一个公开列表服务、同一份缺省查询（不带筛选、缺省 `per_page`），取 `total`/`per_page`，
 * 与访客打开 `/actor`、`/actor?page=N` 看到的分页一致。至少 1 页（空列表也有第 1 页）。
 *
 * 服务按需从容器取，不在构造时注入六个列表服务（`StaticWarmTaskService` 登记任务时只在含列表页型时才用到）。
 */
final class StaticListPageCounter
{
    /** 计数用的游客身份：影片列表的可见性只区分会员与游客，计数恒按游客（同列表页本身恒按游客缓存）。 */
    private const GUEST_IDENTITY = 'ip:static-warm';

    public function __construct(private readonly App $app)
    {
    }

    public static function supports(string $pageType): bool
    {
        return in_array($pageType, StaticPageTypes::LIST_TYPES, true) || $pageType === StaticPageTypes::PLOT_INDEX;
    }

    public function pageCount(string $pageType, string $lang): int
    {
        $result = match ($pageType) {
            StaticPageTypes::ACTOR_INDEX   => $this->app->make(ActorPublicService::class)->list([], $lang),
            StaticPageTypes::ROLE_INDEX    => $this->app->make(RolePublicService::class)->list([], $lang),
            StaticPageTypes::TOPIC_INDEX   => $this->app->make(TopicPublicService::class)->list([], $lang),
            StaticPageTypes::WEBSITE_INDEX => $this->app->make(WebsitePublicService::class)->list([], $lang),
            StaticPageTypes::LIVE_INDEX    => $this->app->make(LivePublicService::class)->list([]),
            // 同 `Plot::listPage()` 的查询。
            StaticPageTypes::PLOT_INDEX => $this->app->make(VodPublicService::class)->list(['plot' => '1', 'order' => 'time', 'page' => 1, 'per_page' => Plot::PER_PAGE], $lang, self::GUEST_IDENTITY),
            default                     => null,
        };
        if ($result === null || (int) $result['per_page'] < 1) {
            return 1;
        }

        return max(1, (int) ceil((int) $result['total'] / (int) $result['per_page']));
    }
}
