<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\InstallDir;
use think\facade\Db;
use Throwable;

/**
 * 后台列表行附带的「所属影片」名称与前台详情链接：v10 角色列表（`view_new/role/index.html:94`
 * `mac_url_vod_detail($vo.data)`）、播放失败列表（`view_new/vodplayfail/index.html:54` `vod_link`）都在行里给出影片名
 * 并链到前台详情页。链接按当前 `url_rule.vod` 生成（{@see UrlRuleService::build()}），带安装目录前缀；影片不存在或
 * 规则生成失败时链接为 `null`，名称为空串，不让一行坏数据拖垮整页。
 */
final class VodAdminLinks
{
    public function __construct(private readonly UrlRuleService $urlRuleService)
    {
    }

    /**
     * @param array<int, int> $vodIds 一页行里的影片 id（可重复、可含 0）
     *
     * @return array<int, array{name: string, link: string|null}> vod_id => 名称与链接，只含库里存在的影片
     */
    public function forIds(array $vodIds): array
    {
        $ids = array_values(array_unique(array_filter($vodIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        /** @var array<int|string, string> $names */
        $names = Db::name('vod')->whereIn('id', $ids)->column('name', 'id');
        $dir   = InstallDir::current();

        $result = [];
        foreach ($names as $id => $name) {
            try {
                $link = InstallDir::prefix($this->urlRuleService->build('vod', ['id' => (int) $id]), $dir);
            } catch (Throwable) {
                $link = null;
            }
            $result[(int) $id] = ['name' => (string) $name, 'link' => $link];
        }

        return $result;
    }
}
