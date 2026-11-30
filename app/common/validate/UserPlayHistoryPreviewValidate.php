<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/user/play-history-preview` 查询参数。
 * 默认 page=1、per_page=3 兼容侧栏；历史页可传更大 per_page。
 */
final class UserPlayHistoryPreviewValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'integer|gt:0',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.gt'           => 'mid 必须大于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
