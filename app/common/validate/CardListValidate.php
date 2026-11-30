<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/cards` 查询参数校验（阶段 18R「列表筛选参数与批量操作」
 * 计划 #18 节，阶段 19W「后台运营补齐（二）」计划补 `time`）。出现本表
 * 之外的查询键由控制器 `array_diff_key()` 拦截 422（口径同
 * `AdminOrdersListValidate`/`CouponListValidate`）。
 *
 * `time`（生成时间筛选，照抄 v10 `Card::index()` 的 `time` 下拉：
 * 「最新一批」/「当天」/「近一周」/「近一月」四档，改成可读英文枚举）：
 * - `latest`：`created_at >= MAX(created_at)`（v10 `time=1`，同一次
 *   `batchCreate()` 调用生成的卡在同一秒写入，天然圈出"最后一批"）。
 * - `today`：`created_at >= 今天零点`（v10 `time=0`）。
 * - `week`：`created_at >= 7 天前零点`（v10 `time=7`）。
 * - `month`：`created_at >= 30 天前零点`（v10 `time=30`）。
 */
final class CardListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'sale_status' => 'integer|in:0,1',
        'use_status'  => 'integer|in:0,1',
        'time'        => 'string|in:latest,today,week,month',
        'wd'          => 'string|max:100',
        'page'        => 'integer|egt:1',
        'per_page'    => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'sale_status.in'   => 'sale_status 只能是 0 或 1',
        'use_status.in'    => 'use_status 只能是 0 或 1',
        'time.in'          => 'time 只能是 latest、today、week 或 month',
        'wd.max'           => 'wd 长度不能超过 100',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
