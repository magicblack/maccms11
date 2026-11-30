<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/user/points/ledger`、`GET /admin/users/:id/points/ledger` 共用
 * 的查询参数形状校验（阶段 11「会员变现」计划任务包 11A）。`start_date`/
 * `end_date` 的具体解析、区间跨度上限校验在
 * `app\common\service\points\PointsLedgerService::assertDateRange()`（同
 * `AdminUserService::parseFilterDateTime()` 既定写法：接受 `DateTimeImmutable`
 * 可解析的日期串，不在 Validate 层用正则锁死格式）。出现本表之外的查询键
 * 由控制器 `array_diff_key()` 拦截 422。
 */
final class PointsLedgerListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'biz_type'   => 'string|max:50',
        'start_date' => 'string|max:32',
        'end_date'   => 'string|max:32',
        'page'       => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'biz_type.string'   => 'biz_type 必须是字符串',
        'biz_type.max'      => 'biz_type 长度不能超过 50',
        'start_date.string' => 'start_date 必须是字符串',
        'start_date.max'    => 'start_date 长度不合法',
        'end_date.string'   => 'end_date 必须是字符串',
        'end_date.max'      => 'end_date 长度不合法',
        'page.integer'      => 'page 必须是整数',
        'page.egt'          => 'page 不能小于 1',
        'page.elt'          => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer'  => 'per_page 必须是整数',
        'per_page.between'  => 'per_page 必须在 1 到 100 之间',
    ];
}
