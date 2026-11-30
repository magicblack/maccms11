<?php

declare(strict_types=1);

namespace app\common\validate;

/**
 * 独立审核第二轮 P1：think-validate 内置的 `integer` 规则并不严格——
 * `think\Validate::is()` 对 `integer`/`int` 的判定是
 * `is_numeric($value) && is_int((int)$value)`（见
 * vendor/topthink/think-validate/src/Validate.php），既不是走
 * `FILTER_VALIDATE_INT`（那是 `filter()` 规则用的表，跟 `integer` 类型判定是
 *两套东西，上一轮注释里写「integer 走 FILTER_VALIDATE_INT」是记错了，一并
 * 更正），也完全不检查字符串形态：`1.5`（float）、`"1.5"`、`"1e3"` 这些值
 * `is_numeric()` 为真，`(int)` 强转后又确实是整数，于是全部判定通过，
 * 之后 `TypeService` 里的 `intval()` 会把 `1.5` 悄悄转成 `1`——`DELETE
 * /admin/types {"ids":[1.5]}` 会返回 200 并真的删掉 id=1。
 *
 * 这个 trait 提供两条严格规则，只接受"看起来就是整数"的值：PHP 原生 int，
 * 或者 `ctype_digit` 判定为纯数字、且不以 `0` 开头（除非整体就是 `"0"`）的
 * 字符串——`1.5`、`"1.5"`、`"1e3"`、`"1abc"`、负数字符串、空字符串统统落地
 * 到 false。用于所有需要严格整数语义的字段（`ids.*`、`union_ids.*`、`pid`、
 * batch 的 `id`/`sort`，以及 `sort`/`mid`/`status` 等非负整数字段），
 * Service 层的 `intval()`/`(int)` 转换建立在"已经过这层严格校验"的前提上，
 * 不再是静默纠错的最后一道防线。
 *
 * 另附 `is_list`：JSON 对象 `{"a":1}` 解码成 PHP 关联数组后 `is_array()` 为
 * 真，但不是"数组"语义上的列表——`ids` 这类字段必须是 list，用
 * `array_is_list()` 挡掉对象形态的输入。
 */
trait ConcernsStrictIntegers
{
    /**
     * 严格非负整数：PHP int（且 >= 0），或纯数字字符串（`ctype_digit`）且不
     * 带前导 0（`"0"` 本身除外）。
     */
    public function strictUint(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }

        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return false;
        }

        return $value === '0' || $value[0] !== '0';
    }

    /**
     * 严格正整数：同 strictUint，但排除 0。
     */
    public function strictPosInt(mixed $value): bool
    {
        return $this->strictUint($value) && (int) $value > 0;
    }

    /**
     * 值必须是数组，且是「列表」（键从 0 连续递增），不是 JSON 对象解码出来的
     * 关联数组。
     */
    public function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /**
     * 独立审核第三轮 P2.1：think-validate 对非 `require` 规则，值是 `null`/`''`
     * 时直接跳过整条规则（见 `Validate::checkItem()` 里 `must`/`require`/
     * `(!is_null($value) && '' !== $value)` 那个短路判断），导致 `sort:""`、
     * `pid:null` 这类值完全不会走到 `strict_uint`/`between` 就被当成"跳过"
     * （即通过），要么静默落成 0，要么绕过整型转换直接把 `null` 写进
     * NOT NULL 列触发未捕获的 PDO 异常（500）。
     *
     * 这几个字段（`sort`/`pid`/`status`）语义上是"可选，缺省有默认值"——真的
     * 不传是合法的；但只要键出现在请求体里，就不允许是 `""`/`null`。
     * think-validate 的 `must` 只能按字段名强制"这个字段的所有规则 token 都要
     * 跑"，没法只强制某一个 token、又保留"完全没传时其它 token 照常跳过"的
     * 语义，所以这里把"判断键是否存在"和"严格整数 + 范围"合并成一条规则，
     * 配合 `$must` 列出该字段，保证这条规则本身一定会被调用到：
     * - 键不存在（`array_key_exists($field, $data)` 为假）→ 判定通过（可选，
     *   没传就没传）；
     * - 键存在但值是 `""`/`null`/非法整数/超出范围 → 判定失败（422）；
     * - 键存在且是合法整数 → 按 `$rule`（`"min,max"`）校验范围。
     *
     * @param array<string, mixed> $data
     */
    public function uintIfPresent(mixed $value, mixed $rule, array $data, string $field): bool
    {
        if (!array_key_exists($field, $data)) {
            return true;
        }

        if (!$this->strictUint($value)) {
            return false;
        }

        if (!is_string($rule) || $rule === '') {
            return true;
        }

        [$min, $max] = array_map('intval', explode(',', $rule));
        $intValue    = (int) $value;

        return $intValue >= $min && $intValue <= $max;
    }

    /**
     * 阶段 2A 独立审核第一轮 P3-3：同 `uintIfPresent()` 的道理，但用于字符串
     * 字段（`code`/`name`/`show_name`/`tip`/`parse_url` 等）——这些字段本身不
     * 是 `require`，键不存在时"没传"是合法的；但只要键出现在请求体里，就不
     * 允许是 `null`（或其它非字符串类型，如数组/布尔），否则会绕过 `string`
     * 类型检查、被 Service 层的 `(string)` 强转悄悄改写成 `''`/`"Array"`。
     * `$rule` 是可选的最大长度（`max:N` 的 N），省略则只做类型检查。
     *
     * @param array<string, mixed> $data
     */
    public function stringIfPresent(mixed $value, mixed $rule, array $data, string $field): bool
    {
        if (!array_key_exists($field, $data)) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        if (!is_string($rule) || $rule === '') {
            return true;
        }

        return mb_strlen($value) <= (int) $rule;
    }

    /**
     * 独立审核第二轮 P3-7：同 `stringIfPresent()`，但长度按 `trim()` 后计算——
     * `name`/`show_name`/`tip` 这几个字段的 Service 层（`assertText()`）本身
     * 先 trim 再判长度，如果这里仍按原始（未 trim）长度判定，会出现「trim 后
     * 明明没超限，却在 Validate 层就先被拒绝，Service 层的 trim 根本没有机会
     * 生效」的不一致——一个刚好卡在长度上限、但首尾带空白的合法值会被误判成
     * 422。类型检查（必须是字符串）仍按原始值判定，不受 trim 影响。
     *
     * @param array<string, mixed> $data
     */
    public function trimmedStringIfPresent(mixed $value, mixed $rule, array $data, string $field): bool
    {
        if (!array_key_exists($field, $data)) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        if (!is_string($rule) || $rule === '') {
            return true;
        }

        return mb_strlen(trim($value)) <= (int) $rule;
    }

    /**
     * 独立审核第二轮 P3-2：同 `stringIfPresent()` 的道理，但用于对象型字段
     * （`options`）——键不存在时"没传"合法（保持库里原值不变），但键存在时
     * 不允许是 `null`，否则会绕过 `array` 类型检查、被 Service 层的
     * `$data['options'] ?? null` 悄悄和"完全没传"混为一谈，行为上等价于
     * "传了 null 也当作没传"，与其它字段（`code`/`name`/…）"传 null 就是非法"
     * 的口径不一致。
     *
     * @param array<string, mixed> $data
     */
    public function arrayIfPresent(mixed $value, mixed $rule, array $data, string $field): bool
    {
        if (!array_key_exists($field, $data)) {
            return true;
        }

        return is_array($value);
    }
}
