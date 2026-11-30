<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/content-quality` 查询参数形状校验（阶段 16「AI 与数据
 * 分析」计划任务包 16E）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422（同 `AdminPaymentCallbacksListValidate`
 * 既定写法）。
 */
final class AdminContentQualityListValidate extends Validate
{
    // 注意：think-validate 的 min/max 校验的是字符串长度，不是数值大小，
    // 数值下限必须用 egt（>=），同 `Pagination` 既有注释。
    /** @var array<string, string> */
    protected $rule = [
        'mid'  => 'integer|in:1,2,12',
        'sort' => 'in:asc,desc',
        // ：总分是两位小数，区间端点同样允许最多两位小数（v10 `floatval`）。
        'min_score'          => 'regex:/^\d{1,3}(\.\d{1,2})?$/|between:0,100',
        'max_score'          => 'regex:/^\d{1,3}(\.\d{1,2})?$/|between:0,100',
        'exclude_cold_start' => 'in:0,1',
        'page'               => 'integer|egt:1',
        'per_page'           => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'           => 'mid 必须是整数',
        'mid.in'                => 'mid 只能是 1（vod）、2（art）、12（manga）',
        'sort.in'               => 'sort 只能是 asc 或 desc',
        'min_score.regex'       => 'min_score 必须是数字，最多两位小数',
        'min_score.between'     => 'min_score 必须在 0 到 100 之间',
        'max_score.regex'       => 'max_score 必须是数字，最多两位小数',
        'max_score.between'     => 'max_score 必须在 0 到 100 之间',
        'exclude_cold_start.in' => 'exclude_cold_start 只能是 0 或 1',
        'page.integer'          => 'page 必须是整数',
        'page.egt'              => 'page 不能小于 1',
        'per_page.integer'      => 'per_page 必须是整数',
        'per_page.between'      => 'per_page 必须在 1 到 100 之间',
    ];
}
