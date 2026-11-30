<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/ai/suggestions` 查询参数形状校验（阶段 16「AI 与数据分析」
 * 计划任务包 16D）。出现本表之外的查询键由控制器 `array_diff_key()`
 * 拦截 422（同 `AdminContentQualityListValidate` 既定写法）。`status` 不传按
 * `pending`，`all` 不过滤。
 */
final class AdminAiSuggestionsListValidate extends Validate
{
    // 注意：think-validate 的 min/max 校验的是字符串长度，不是数值大小，
    // 数值下限必须用 egt（>=），同 `Pagination` 既有注释。
    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'integer|in:1,2,12',
        'rid'      => 'integer|egt:1',
        'type'     => 'in:tag,summary,seo_title,seo_description,type_id',
        'status'   => 'in:pending,accepted,rejected,reverted,all',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 只能是 1（vod）、2（art）、12（manga）',
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 1',
        'type.in'          => 'type 只能是 tag、summary、seo_title、seo_description、type_id 之一',
        'status.in'        => 'status 只能是 pending、accepted、rejected、reverted、all 之一',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
