<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/search` 查询参数的形状/范围校验（阶段 5A「搜索服务与前台接口」
 * 计划）。只做 think-validate 能表达的类型/范围校验；`wd` 的 trim/空值/长度
 * 校验、未知顶层键的拒绝交给 `app\common\service\SearchService`（同
 * `ArtPublicListValidate` 的分工）。
 *
 * `module` 非法值一律 422（v11 取舍第 9 条：不像 v10 那样静默回落 `all`）。
 * 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」新增 `topic`/`actor`/
 * `role`/`website` 四类取值，与 `SearchService::MODULES` 同步。
 */
final class SearchListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'module'   => 'in:all,vod,art,manga,topic,actor,role,website',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'module.in'        => 'module 取值不合法',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
