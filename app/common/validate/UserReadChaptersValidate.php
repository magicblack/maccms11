<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/user/read-chapters` 查询参数校验。跨字段规则（`mid=12` 必须带
 * `sid`、`mid=2` 忽略 `sid`）与未知键的拒绝在 `UserRecordService`。
 */
final class UserReadChaptersValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid' => 'require|integer|in:2,12',
        'rid' => 'require|integer|gt:0',
        'sid' => 'integer|egt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require' => 'mid 必填',
        'mid.integer' => 'mid 必须是整数',
        'mid.in'      => 'mid 只能是 2（文章/小说）或 12（漫画）',
        'rid.require' => 'rid 必填',
        'rid.integer' => 'rid 必须是整数',
        'rid.gt'      => 'rid 必须大于 0',
        'sid.integer' => 'sid 必须是整数',
        'sid.egt'     => 'sid 不能小于 0',
    ];
}
