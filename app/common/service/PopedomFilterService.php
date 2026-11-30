<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\ClientIdentity;
use think\facade\Db;

/**
 * 前台列表按会员组可见分类过滤。
 *
 * v10：`ENTRANCE=='index'` 且开关为 1 时，`Vod`/`Art`/`Manga`/`Type` 四个 `listData()` 追加
 * `type_id NOT IN (全部分类 - 当前会员组 group_type)`。v11 对应：
 *
 * - 只对 web 应用生效：web 中间件 {@see \app\common\middleware\PopedomFilterResolve} 在每个请求开头调
 *   {@see self::activate()}（原生 `/api/*` 不调用，同 v10 的 `api.php` 不过滤）；服务实例随容器按请求创建，
 *   状态不跨请求（无状态铁律）。
 * - 隐藏集合 = 全部分类 - 当前身份有效会员组 `type_rules` 的并集（任一组含 `*` 即全部可见，集合为空）。
 *   出厂默认三组都是 `["*"]`，所以只开开关不改会员组时不隐藏任何分类。
 * - 三个公开服务的 `list()` 用 {@see self::hiddenTypeIds()} 追加 `type_id NOT IN`（同时进入列表缓存键），
 *   `TypeService::publicTree()` 用 {@see self::filterTree()} 去掉被隐藏的分类。
 */
final class PopedomFilterService
{
    /** @var array<int, int> */
    private array $hidden = [];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UserAccessService $userAccess,
    ) {
    }

    public function isEnabled(): bool
    {
        return (bool) $this->configService->get('content_list')['popedom_filter'];
    }

    /** 按本次请求的身份计算并记住隐藏集合；是否开启由调用方（中间件）先判断。 */
    public function activate(string $identity): void
    {
        $this->hidden = [];

        $scope = $this->userAccess->visibleTypeScope(ClientIdentity::parseUserId($identity));
        if ($scope['all']) {
            return;
        }

        /** @var array<int, int> $allIds */
        $allIds       = array_map('intval', Db::name('type')->column('id'));
        $this->hidden = array_values(array_diff($allIds, $scope['ids']));
    }

    /**
     * 游客组身份下被隐藏的分类：全站 RSS / sitemap 的页面缓存不分身份，v10 爬虫与游客都按游客组计算
     * （v10 `Rss` 是 index 入口，`{maccms:vod}` 走 `listCacheData()` 过滤）。开关关闭时为空，与本次请求身份无关。
     *
     * @return array<int, int>
     */
    public function guestHiddenTypeIds(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $scope = $this->userAccess->visibleTypeScope(0);
        if ($scope['all']) {
            return [];
        }

        /** @var array<int, int> $allIds */
        $allIds = array_map('intval', Db::name('type')->column('id'));
        $hidden = array_values(array_diff($allIds, $scope['ids']));
        sort($hidden);

        return $hidden;
    }

    /**
     * @return array<int, int>
     */
    public function hiddenTypeIds(): array
    {
        return $this->hidden;
    }

    /**
     * 去掉被隐藏的分类（顶层与子分类各自判断，同 v10 `type_id NOT IN` 逐行过滤）。
     *
     * @param array<int, array<string, mixed>> $tree `TypeService::publicTree()` 形状
     *
     * @return array<int, array<string, mixed>>
     */
    public function filterTree(array $tree): array
    {
        if ($this->hidden === []) {
            return $tree;
        }

        $out = [];
        foreach ($tree as $node) {
            if (in_array((int) $node['id'], $this->hidden, true)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = array_values(array_filter(
                    $node['children'],
                    fn (mixed $child): bool => !is_array($child) || !in_array((int) ($child['id'] ?? 0), $this->hidden, true),
                ));
            }
            $out[] = $node;
        }

        return $out;
    }
}
