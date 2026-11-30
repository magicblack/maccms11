<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/search/suggest` 查询参数的形状校验（阶段 5A「搜索服务与前台
 * 接口」计划）。分工同 `SearchListValidate`：`wd`、未知顶层键交给
 * `app\common\service\SearchService`。`module` 取值同 `SearchListValidate`
 * （阶段 19 任务包 P1-12 新增 `topic`/`actor`/`role`/`website`）。
 */
final class SearchSuggestValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'module' => 'in:all,vod,art,manga,topic,actor,role,website',
    ];

    /** @var array<string, string> */
    protected $message = [
        'module.in' => 'module 取值不合法',
    ];
}
