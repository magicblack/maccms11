<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/roles` 查询参数的形状/范围校验（阶段 4D「前台与计数」计划）。
 * 只做 think-validate 能表达的类型/范围校验；未知顶层键的拒绝交给
 * `app\common\service\RolePublicService`。
 */
final class RolePublicListValidate extends Validate
{
    /**
     * ：v10 `letter`（单个 A-Z/0-9、逗号多值或 `0-9`），同 `ActorPublicListValidate`。含 `|` 的正则必须放这里。
     *
     * @var array<string, string>
     */
    protected $regex = [
        'v10_letter' => '/^(?:0[-~,]9|[A-Za-z0-9](?:,[A-Za-z0-9]){0,49})$/',
    ];

    /** @var array<string, string> */
    protected $rule = [
        'vod_id' => 'integer|gt:0',
        // ：v10 名字（`rid` = `vod_id`，`by` 排序字段、`order` 升降序；`by`/`order` 非法值照 v10 回落缺省，不报错）。
        'rid'    => 'integer|egt:0',
        'letter' => 'regex:v10_letter',
        // ：v10 `wd`（角色名/英文名包含匹配）。
        'wd'       => 'max:100',
        'by'       => 'max:20',
        'order'    => 'max:10',
        'level'    => 'integer|between:0,9',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.integer'   => 'vod_id 必须是整数',
        'vod_id.gt'        => 'vod_id 必须大于 0',
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 0',
        'letter.regex'     => 'letter 只能是单个 A-Z/0-9 字符、逗号分隔的多个字符或 0-9',
        'by.max'           => 'by 过长',
        'order.max'        => 'order 过长',
        'level.integer'    => 'level 必须是整数',
        'level.between'    => 'level 必须在 0 到 9 之间',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
