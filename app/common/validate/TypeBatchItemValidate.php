<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/types/batch` 单行校验（分类切片计划，v10 规则对照的 batch 端点）。
 *
 * 独立审核第二轮：
 * - P1：`id`/`sort` 改用严格整数规则（`app\common\validate\ConcernsStrictIntegers`），
 *   不再用 think-validate 宽松的 `integer`；`sort` 补 `between:0,65535`，
 *   与 `app\common\validate\TypeValidate` 对齐。
 * - P2.2：`en` 正则放宽成大小写都收（跟创建/更新接口一致），大小写在
 *   `app\common\service\TypeService::batchUpdate()` 里统一转小写后再校验唯一性
 *   ——这里如果继续只收小写，会把"合法但是大写"的 en 挡在校验层，跟创建/
 *   更新接口的口径不一致。
 *
 * 独立审核第三轮：
 * - P2.1：`sort` 键存在时不允许是 `""`/`null`（同 app\common\validate\TypeValidate，
 *   见 ConcernsStrictIntegers::uintIfPresent() 顶部说明），列进 `$must`。
 * - P3.4：`id` 加上限 `between:1,65535`（与 smallint 一致），超大 id 现在在
 *   校验层就 422，不用等 Service 查不到再 404。
 *
 * ：`name` 可空（照 v10 `Type::batch()` 存「未知」，见 `TypeService::batchUpdate()`）。
 */
final class TypeBatchItemValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    protected $must = ['sort'];

    /** @var array<string, mixed> */
    protected $rule = [
        'id'         => 'require|strict_pos_int|between:1,65535',
        'name'       => 'string|max:60',
        'sort'       => 'uint_if_present:0,65535',
        'en'         => 'string|max:60|regex:/^[a-zA-Z0-9-]*$/',
        'tpl'        => 'string|max:30',
        'tpl_list'   => 'string|max:30',
        'tpl_detail' => 'string|max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'id.require'           => 'id 不能为空',
        'id.strict_pos_int'    => 'id 必须是正整数',
        'id.between'           => 'id 必须在 1-65535 之间',
        'sort.uint_if_present' => 'sort 不能为空，且必须是 0-65535 之间的非负整数',
        'en.regex'             => 'en 只允许字母、数字与短横线',
    ];
}
