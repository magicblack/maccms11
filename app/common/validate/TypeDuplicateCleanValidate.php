<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/types/duplicates/clean` 入参校验。
 *
 * 请求有界：`actions` ≤ 100、每个 `delete_ids` ≤ 100，由本校验器唯一把关（Service 不重复检查）。
 */
final class TypeDuplicateCleanValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'actions'                => 'require|array|min:1|max:100|is_list',
        'actions.*.keep_id'      => 'require|strict_pos_int|between:1,65535',
        'actions.*.delete_ids'   => 'require|array|min:1|max:100|is_list',
        'actions.*.delete_ids.*' => 'require|strict_pos_int|between:1,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'actions.require'                  => 'actions 不能为空',
        'actions.max'                      => 'actions 最多 100 项',
        'actions.*.keep_id.strict_pos_int' => 'keep_id 必须是正整数',
        'actions.*.delete_ids.max'         => 'delete_ids 最多 100 项',
    ];
}
