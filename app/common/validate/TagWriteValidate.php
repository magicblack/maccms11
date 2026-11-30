<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 标签创建/重命名入参校验（阶段 1「配置入库」计划）。名称规范化（去首尾空白、
 * 合并连续空白）与唯一性判定在 app\common\service\TagService。
 *
 * 独立审核第一轮 P3-3：真正的业务上限（255，）按*规范化之后*的长度判断，放在
 * `TagService::assertNameValid()` 里——放在这里按*原始*输入判断会错位："
 * 热血   番剧"这类带大量可折叠空白的输入，原始长度可能超过上限但规范化后
 * 没超，不该被这里提前拒绝。这里只保留一个远大于业务上限的宽松上限，纯粹
 * 防止一次提交塞进不合理长度的字符串（早期挡掉明显异常输入，不承担业务
 * 语义）。
 */
final class TagWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name' => 'require|string|max:500',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require' => 'name 不能为空',
        'name.max'     => 'name 长度不能超过 500',
    ];
}
