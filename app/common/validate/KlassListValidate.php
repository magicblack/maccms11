<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/classes` 的 `mid` 查询参数校验（独立审核第一轮 P3-1）。
 *
 * 原实现直接 `(int) $this->request->get('mid')`：`"abc"` 被静默转成 `0`
 * （`0` 恰好是 `class.mid` 的合法值"通用"，等于用户拼错了参数却安静地拿到一份
 * "通用"分类的列表，而不是报错）；`"1.5"` 被静默截断成 `1`；`mid[]=1`（查询
 * 字符串里的数组写法）经 `(int)` 强转数组会得到 `1`（非空数组恒真值）——同样
 * 悄悄接受了一个不该合法的参数形态。只在 `mid` 出现（非 `null`/`''`）时校验，
 * 不强制必填（不传表示不按 mid 过滤）。
 */
final class KlassListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /**
     * 独立审核第二轮 P3-5：光是非负整数还不够——`mid` 取值上限是 openapi
     * `/admin/classes` 的 `mid` 参数枚举（`0,1,2,3,8,9,11,12`，与
     * `TypeService::ALLOWED_MID` 加 `0`=通用一致），`?mid=99` 这类合法非负
     * 整数但系统根本没有的 mid 应该 422，而不是安静地返回一份空列表。
     *
     * @var array<string, string>
     */
    protected $rule = [
        'mid' => 'strict_uint|in:0,1,2,3,8,9,11,12',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.strict_uint' => 'mid 必须是非负整数',
        'mid.in'          => 'mid 取值不在允许集合内',
    ];
}
