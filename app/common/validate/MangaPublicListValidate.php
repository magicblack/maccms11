<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/mangas` 查询参数的形状/范围校验（阶段 3C「文章漫画前台」计划，
 * 口径同 2D2 `VodPublicListValidate`）。只做 think-validate 能表达的
 * 类型/范围校验；未知顶层键的拒绝、`class`/`tag`/`author` 这类自由文本
 * 筛选的语义交给 `app\common\service\MangaPublicService`。
 */
final class MangaPublicListValidate extends Validate
{
    /**
     * ：v10 的多值与区间写法（`letter=0-9`/`A,B`、`level=all`/`1,3`、`year=2000-2010`）。含 `|` 的正则必须放在这里，
     * 写在规则串里会被 think-validate 当成规则分隔符拆开。
     *
     * @var array<string, string>
     */
    protected $regex = [
        'v10_letter' => '/^(?:0[-~,]9|[A-Za-z0-9](?:,[A-Za-z0-9]){0,49})$/',
        'v10_level'  => '/^(?:all|[0-9](?:,[0-9]){0,9})$/',
    ];

    /** @var array<string, string> */
    protected $rule = [
        'type_id'    => 'integer|gt:0',
        'letter'     => 'regex:v10_letter',
        'is_vip'     => 'in:0,1',
        'age_rating' => 'in:0,1,2',
        'level'      => 'regex:v10_level',
        'tid'        => 'integer|egt:0',
        'order'      => 'in:time,time_add,id,hits,hits_day,hits_week,hits_month,score,up,down,level,rnd',
        'sort'       => 'in:asc,desc',
        'page'       => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'tid.integer'      => 'tid 必须是整数',
        'tid.egt'          => 'tid 不能小于 0',
        'type_id.integer'  => 'type_id 必须是整数',
        'type_id.gt'       => 'type_id 必须大于 0',
        'letter.regex'     => 'letter 只能是单个 A-Z/0-9 字符、逗号分隔的多个字符或 0-9',
        'is_vip.in'        => 'is_vip 取值不合法',
        'age_rating.in'    => 'age_rating 取值不合法',
        'level.regex'      => 'level 只能是 0-9、逗号分隔的多个 0-9 或 all',
        'order.in'         => 'order 取值不合法',
        'sort.in'          => 'sort 只能是 asc 或 desc',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
