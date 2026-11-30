<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 下载器创建/更新入参校验（阶段 2A「播放器／播放服务器／下载器」计划）。
 * 规则同 `PlayerWriteValidate`；无 `target`/`parse_url`/`is_parse`/`tip`。
 *
 * 独立审核第一轮 P1-1：非 final——`DownloaderImportValidate` 要继承它。
 */
class DownloaderWriteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /**
     * 独立审核第一轮 P3-3：见 `PlayerWriteValidate::$must` 同一处说明。
     *
     * @var array<int, string>
     */
    protected $must = ['status', 'sort', 'code', 'name', 'show_name', 'options'];

    /** @var array<string, mixed> */
    protected $rule = [
        'code' => 'string_if_present:64',
        // 独立审核第二轮 P3-7：name/show_name 长度按 trim 后计算，见
        // `ConcernsStrictIntegers::trimmedStringIfPresent()`。
        'name'      => 'trimmed_string_if_present:60',
        'show_name' => 'trimmed_string_if_present:60',
        'status'    => 'uint_if_present:0,1',
        'sort'      => 'uint_if_present:0,65535',
        // 独立审核第二轮 P3-2：`options:null` 也要 422，见 `arrayIfPresent()`。
        'options' => 'array_if_present',
    ];

    /** @var array<string, string> */
    protected $message = [
        'code.string_if_present'              => 'code 不能为空，且必须是字符串，长度不能超过 64',
        'name.trimmed_string_if_present'      => 'name 不能为空，且必须是字符串，去除首尾空白后长度不能超过 60',
        'show_name.trimmed_string_if_present' => 'show_name 不能为空，且必须是字符串，去除首尾空白后长度不能超过 60',
        'status.uint_if_present'              => 'status 不能为空，且只能是 0 或 1',
        'sort.uint_if_present'                => 'sort 不能为空，且必须是 0-65535 之间的非负整数',
        'options.array_if_present'            => 'options 不能为空，且必须是对象',
    ];
}
