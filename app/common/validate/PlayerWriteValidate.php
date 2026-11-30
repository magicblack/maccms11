<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 播放器创建/更新入参校验（阶段 2A「播放器／播放服务器／下载器」计划）。
 *
 * `code` 的格式规则（纯数字加 `_`、`^[A-Za-z0-9_-]{1,30}$`）、创建时必填、
 * 更新时不可修改、重复判定，以及 `options` 白名单/`parse_url` 协议相对地址
 * 拒绝，全部在 `app\common\service\PlayerService`——这里只做宽松的类型/长度
 * 校验（同 `TagWriteValidate`/`ClassWriteValidate` 的分工：Validate 管形状，
 * Service 管业务规则）。
 *
 * 独立审核第一轮 P1-1：非 final——`PlayerImportValidate` 要继承它，只把
 * `code` 从"可选"改成"必填"（同 `TypeValidate`/`TypeUpdateValidate` 的写法）。
 */
class PlayerWriteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /**
     * 独立审核第一轮 P3-3：字符串字段跟数值字段（`uint_if_present`）同样的
     * 道理——键不存在时"没传"合法，但键存在时不允许是 `null`（think-validate
     * 对非 `require` 规则，值是 `null`/`''` 时整条规则直接跳过，见
     * `ConcernsStrictIntegers::stringIfPresent()` 顶部说明），所以这几个字段
     * 也要列进 `$must`，保证 `string_if_present` 一定被调用到。
     *
     * @var array<int, string>
     */
    protected $must = [
        'status', 'sort', 'target', 'is_parse', 'code', 'name', 'show_name',
        'parse_url', 'tip', 'options',
    ];

    /** @var array<string, mixed> */
    protected $rule = [
        'code' => 'string_if_present:64',
        // 独立审核第二轮 P3-7：name/show_name/tip 长度按 trim 后计算，见
        // `ConcernsStrictIntegers::trimmedStringIfPresent()`。
        'name'      => 'trimmed_string_if_present:60',
        'show_name' => 'trimmed_string_if_present:60',
        'status'    => 'uint_if_present:0,1',
        'sort'      => 'uint_if_present:0,65535',
        'target'    => 'uint_if_present:0,1',
        'parse_url' => 'string_if_present:255',
        'is_parse'  => 'uint_if_present:0,1',
        'tip'       => 'trimmed_string_if_present:255',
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
        'target.uint_if_present'              => 'target 不能为空，且只能是 0 或 1',
        'parse_url.string_if_present'         => 'parse_url 不能为空，且必须是字符串，长度不能超过 255',
        'is_parse.uint_if_present'            => 'is_parse 不能为空，且只能是 0 或 1',
        'tip.trimmed_string_if_present'       => 'tip 不能为空，且必须是字符串，去除首尾空白后长度不能超过 255',
        'options.array_if_present'            => 'options 不能为空，且必须是对象',
    ];
}
