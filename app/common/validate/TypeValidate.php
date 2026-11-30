<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 分类创建/更新入参校验（分类切片计划：Controller 只做入参校验 → 调 Service）。
 *
 * `en` 允许空——由 app\common\service\TypeService 用 app\common\util\Pinyin
 * 自动生成（v10 规则对照：`type_en` 为空时用 `Pinyin::get()`，无分隔、保留大小写）；
 * 非空时只允许 `a-z0-9-`（大小写不敏感，手填值入库前 Service 转小写，独立审核第一轮 P2.10）。
 * `logo`/`pic`/`jump_url` 允许空串（不设置），非空时须是绝对 URL 或站内绝对路径
 * （规范第十章「入参走校验器（长度、字符集、URL 格式）」，不在入库时改写数据）。
 *
 * 独立审核第一轮 P1.1：`regex` 的正则本身含 `|`，think-validate 对字符串写法的
 * 规则一律先按 `|` 切分再逐条解析（见 think\Validate::checkItem()），正则里的 `|`
 * 会被误当成规则分隔符，直接把 logo/pic/jump_url 校验拆成几段乱码规则、校验时
 * 抛未捕获异常变成 500。数组写法（`['string', 'max' => 255, 'regex' => ...]`）
 * 不会走这次 `explode('|', ...)`，从根上避免这个坑。
 *
 * 独立审核第一轮 P3.17：改成非 final——`TypeUpdateValidate` 要继承它，只覆盖
 * `pid` 必填这一条规则（PUT 更新时不允许省略 pid 静默当 0）。
 *
 * 独立审核第二轮 P1：数值类字段一律先过 `strict_uint`/`strict_pos_int`
 * （`app\common\validate\ConcernsStrictIntegers`），不能只靠 think-validate
 * 内置的 `integer`/`in`/`between` ——那几条要么不严格（`integer` 见
 * ConcernsStrictIntegers 顶部说明），要么用宽松比较（`in:1,2,...`/
 * `between:0,65535` 拿 `1.5`/`"1.0"` 这类值去比较时会按数值大小判定，不检查
 * 是不是真的整数）。
 *
 * 独立审核第三轮 P2.1/P2.2：`sort`/`pid`/`status`/`union_ids` 只要出现在
 * 请求体里，就不允许是 `""`/`null`（`ConcernsStrictIntegers::uintIfPresent()`
 * 顶部说明了为什么不能只靠 think-validate 的 `must`）；`union_ids` 额外要求
 * 是 list（不能是 JSON 对象）、元素在 1-65535 之间（`unionIdsList()`）。这几
 * 个字段列进 `$must`，保证对应规则一定会被调用到。
 *
 * 独立审核第三轮 P3.4：`pid` 的上限本来就是 `between:0,65535`——下限特意留
 * 着 0（顶级分类的哨兵值），跟 `ids`/批量 `id`（引用已存在的正整数主键，
 * 不可能是 0，改成 `between:1,65535`）不是同一回事，这里不用改。
 */
class TypeValidate extends Validate
{
    use ConcernsStrictIntegers;

    /**
     * 独立审核第三轮 P2.1：think-validate 对非 `require` 规则，值是 `''`/`null`
     * 时直接跳过整条规则——这几个字段列在这里，保证对应的规则方法一定会被
     * 调用到（是否"键不存在就放行"由规则方法自己用 `array_key_exists()`
     * 判断，见 `ConcernsStrictIntegers::uintIfPresent()`/`unionIdsList()`）。
     *
     * @var array<int, string>
     */
    protected $must = ['sort', 'pid', 'status', 'union_ids'];

    // 只允许：空串｜https?:// 开头的绝对 URL｜单个 `/` 开头的站内绝对路径。
    // 独立审核第二轮 P2.3：
    // - `(?!\/|\\\\)` 把原来只拒绝第二个字符是 `/` 的协议相对 URL（`//evil.
    //   example`），扩到同时拒绝第二个字符是 `\`（`/\evil.example`）——
    //   浏览器对反斜杠的归一化跟正斜杠一样，同样会被当成协议相对地址处理；
    // - 末尾加 `D`（PCRE_DOLLAR_ENDONLY）：默认情况下 `$` 除了匹配字符串末尾，
    //   还会匹配"结尾换行符之前"那个位置，`"https://a.example/x\n"` 这种带
    //   尾随换行的输入会被误判成合法 URL；`D` 修饰符让 `$` 只匹配真正的
    //   字符串末尾。
    protected const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    /** @var array<string, mixed> */
    protected $rule = [
        'name'       => 'require|string|max:60',
        'en'         => ['string', 'max' => 60, 'regex' => '/^[a-zA-Z0-9-]*$/'],
        'sort'       => 'uint_if_present:0,65535',
        'mid'        => 'require|strict_uint|in:1,2,3,8,9,11,12',
        'pid'        => 'uint_if_present:0,65535',
        'status'     => 'uint_if_present:0,1',
        'tpl'        => 'string|max:30',
        'tpl_list'   => 'string|max:30',
        'tpl_detail' => 'string|max:30',
        'tpl_play'   => 'string|max:30',
        'tpl_down'   => 'string|max:30',
        'seo_key'    => 'string|max:255',
        'seo_des'    => 'string|max:255',
        'seo_title'  => 'string|max:255',
        'union_ids'  => 'union_ids_list',
        'extend'     => 'array',
        'logo'       => ['string', 'max' => 255, 'regex' => self::URL_OR_EMPTY],
        'pic'        => ['string', 'max' => 1024, 'regex' => self::URL_OR_EMPTY],
        'jump_url'   => ['string', 'max' => 255, 'regex' => self::URL_OR_EMPTY],
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'             => 'name 不能为空',
        'name.max'                 => 'name 长度不能超过 60',
        'en.regex'                 => 'en 只允许字母、数字与短横线',
        'mid.require'              => 'mid 不能为空',
        'mid.strict_uint'          => 'mid 必须是非负整数',
        'mid.in'                   => 'mid 取值非法',
        'sort.uint_if_present'     => 'sort 不能为空，且必须是 0-65535 之间的非负整数',
        'pid.uint_if_present'      => 'pid 不能为空，且必须是 0-65535 之间的非负整数',
        'status.uint_if_present'   => 'status 不能为空，且只能是 0 或 1',
        'union_ids.union_ids_list' => 'union_ids 必须是数组（不能是对象），元素必须是 1-65535 之间的正整数',
        'extend.array'             => 'extend 必须是数组',
        'logo.regex'               => 'logo 必须是合法 URL',
        'pic.regex'                => 'pic 必须是合法 URL',
        'jump_url.regex'           => 'jump_url 必须是合法 URL',
    ];

    /**
     * 独立审核第三轮 P2.1/P2.2：`union_ids` 键存在时不允许是 `null`/非数组；
     * 必须是 list（拒绝 JSON 对象 `{"a":1}` 解码出来的关联数组）；元素必须是
     * 1-65535 之间的正整数（拒绝 `""`/`null`/负数/0/超大数字字符串——比如
     * `"9223372036854775808"` 用 `(int)` 转会溢出成 `PHP_INT_MAX`，但那依然
     * 远大于 65535，上限检查照样能挡住）。真的没传这个键则放行（可选字段，
     * 缺省当空数组处理）。
     *
     * @param array<string, mixed> $data
     */
    protected function unionIdsList(mixed $value, mixed $rule, array $data, string $field): bool
    {
        if (!array_key_exists($field, $data)) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        if ($value === []) {
            return true;
        }

        if (!array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!$this->strictPosInt($item) || (int) $item > 65535) {
                return false;
            }
        }

        return true;
    }
}
