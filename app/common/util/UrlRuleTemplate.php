<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * URL 规则模板的纯字符串引擎（阶段 14「SEO、静态化、多域名」计划任务包
 * 14E「URL 规则」，计划取舍 6）。`config.url_rule` 各内容类型的模板字符串
 * 由本类校验（`isValidTemplate()`）、渲染（`build()`）、反解
 * （`parse()`）——三个方法都是纯字符串操作，**不使用任何 eval 类机制**
 * （不调用 `eval()`、不使用 `preg_replace()` 的 `/e` 修饰符、不把模板字符串
 * 喂给任何模板引擎如 Twig/think-template），因此模板内容本身不具备被
 * 执行为代码的能力——这是取舍 6「不接受任意表达式，只接受白名单占位符」
 * 的实现基础。
 *
 * **占位符语法**：`{name}`，`name` 必须是 {@see PLACEHOLDERS} 白名单内的
 * 10 个之一（`id`/`en`/`type_id`/`type_en`/`year`/`month`/`day`/`page`/
 * `sid`/`nid`——后两个是阶段 19 伪静态路由引擎设计批次一新增，对应播放/
 * 下载/漫画章节页的播放源序号与集数/话数，取值范围 `[0, PHP_INT_MAX]`
 * ——与 `id`/`page` 的下限 1 不同，`sid`/`nid` 允许 0，同既有路由
 * `pattern(['sid' => '\d+'])` 允许 `0` 的口径一致）。
 *
 * **可选分页尾段**（阶段 19 批次一新增，设计文档 §3.5）：当 `{page}` 是模板
 * 的最后一个分段且不带任何字面前后缀（即该分段整体恰好是字符串
 * `{page}`）时，`build()`/`parse()` 把这一整段（连同它前面的 `/`）视为
 * 可选——`page` 参数为 `1` 或缺省时 `build()` 省略该段，`parse()` 同时
 * 接受"模板分段数"与"模板分段数减一"两种真实路径长度，命中后者时补一个
 * `page=1`。这条规则只对"最后一段恰好是纯 `{page}`"生效，模板里其它位置
 * 的 `{page}`、或与字面量共享分段的 `{page}`（如 `{en}-{page}.html`，已经
 * 违反"每分段一个占位符"，本来就不合法）不受影响，不引入"任意分段可变
 * 长度"的歧义空间——两种候选长度都是与模板结构绑定的固定值，`parse()`
 * 仍然是确定性的。
 *
 * ** 扩展（v10 伪静态形态，作者 2026-10-08「表达不了就扩展引擎」）**：
 * - **一段多占位符**：v10 `vodplay/<id>-<sid>-<nid>`、`index_{sid}_{nid}` 这类形态。同一分段允许多个占位符，
 *   条件是相邻占位符之间夹着**非空且含非数字字符**的字面量，且该段**至多一个别名占位符**（`en`/`type_en`）。
 *   反解时数字占位符只匹配数字，别名只有一个，所以别名左侧各段从左往右、右侧各段从右往左都能唯一定位，
 *   别名取剩下的部分——任何合法路径至多一种切分，`build()`/`parse()` 互逆（见 {@see parseMultiSegment()}）。
 *   `{id}{page}`（无分隔）、`{id}-{en}-{type_en}`（两个别名）、`{id}-1-{sid}` 之类分隔全是数字的仍然拒绝。
 * - **结尾 `/`**：v10 `rewrite.suffix_hide=1` 把 `.html` 换成 `/`（`/voddetail/1/`），模板允许以单个 `/` 结尾
 *   （仍禁止 `//`），反解时最后一段是空字面量、与路径结尾的 `/` 精确对应。
 *
 * **结构限制（保证 build()/parse() 双向一致且不产生歧义，验收标准第 10
 * 条）**：
 * - 模板必须以单个 `/` 开头、不以 `/` 结尾，不含 `//`、`..`、`?`、`#`
 *   （取舍：query string／fragment／协议相对地址／路径穿越／绝对 URL
 *   均不允许出现在模板里——模板只描述站内路径，`http://`/`//host/...`
 *   这类绝对地址不满足"以单个 `/` 开头"，天然被这条规则挡掉，不需要
 *   再单独识别 `://`）。
 * - **每个 `/` 分隔的路径分段最多允许出现一个占位符**（`{id}-{en}` 这种
 *   同一分段里塞两个占位符不允许，需要拆成 `/{id}/{en}` 两个分段）。
 *   这是保证 `parse()` 对任意分段都能用"锚定首尾的单一分组正则"精确、
 *   确定地反解回原值的关键简化——分段内允许字面量前缀/后缀包裹一个
 *   占位符（如 `{en}.html`、`v{id}`），`preg_quote` 后的前后缀在
 *   `^prefix(.+)suffix$` 下总能正确定位这一个分组的边界，不依赖占位符
 *   实际取值里是否恰好也包含前缀/后缀的字面内容（详见 `parse()` 的
 *   文档）。放弃的灵活性是"同一分段多个占位符"（如 `{id}-{en}.html`），
 *   现实中把它拆成多段（`/{id}/{en}.html`）就能达到同样的信息量，
 *   换来的是"任意合法模板都可证明可逆"而不必逐模板人工审查歧义。
 * - 同一个占位符名字在整个模板里**不允许重复出现**（`/{id}/{id}` 拒绝）
 *   ——重复出现没有实际意义，且会在 `parse()` 里产生"该用哪一次出现的
 *   值覆盖结果"这类不必要的歧义。
 * - 模板整体字符集限定为 `[A-Za-z0-9_.\-\/{}]`（加上 `FormatCharGuard`
 *   的控制字符/格式字符黑名单）。
 *
 * **模板引擎语法一律非法（取舍 6 核心），且不靠单独一条黑名单子串扫描，
 * 而是下面几条本来就存在的规则组合起来天然覆盖，没有专门开一个可能会
 * 漏收新变体的黑名单分支**：
 * - `{$id}`／`{:id}`：花括号内的内容会被当成占位符名字去核对白名单
 *   （见 `isValidSegment()`），`$id`/`:id` 都不是白名单里的 8 个名字之一，
 *   直接判定非法；即使白名单判断被绕过，`$`/`:` 也不在整体字符集里，
 *   charset 校验会先一步拒绝。
 * - `{{id}}`：整体字符集允许花括号本身，但 `isValidSegment()` 摘掉唯一
 *   一次成功匹配的 `{id}` 之后，分段里还剩一对多余的 `{`/`}`——这是
 *   「摘掉合法占位符后不应再残留任何大括号」这条独立规则，专门用来堵
 *   嵌套/多余大括号（含 `{{...}}`），与占位符白名单是两条不同的判断。
 * - `<?php`／`<?=`：这两种写法都含 `?`，已经被"不允许出现 query
 *   string"那条规则（`str_contains($template, '?')`）挡在最前面，
 *   且 `<`/空格/`;`/`=` 也都不在整体字符集内。
 *
 * 三类语法分别落在三条独立、各自有明确业务含义的规则上（占位符白名单／
 * 摘除后不留残余大括号／禁止 query string），而不是一条"看见这几个子串
 * 就拒绝"的黑名单——黑名单式匹配容易漏掉未列举的变体，这里改为"你必须
 * 落在几条正面规则划定的范围内，落不进去的一律拒绝"，覆盖面不依赖穷举。
 *
 * **跨内容类型无歧义**：`parse()` 只接受调用方明确指定的单一模板字符串
 * 去反解，本类完全不关心"另一个内容类型是否恰好用了相同结构的模板"——
 * 上层 `UrlRuleService::parse(string $type, string $path)` 已经把
 * "用哪个类型的模板"这件事通过参数固定下来，不存在"反解出来不知道属于
 * 哪个类型"的问题。两个类型模板结构相同（比如都用 `/{type_en}/{en}`）
 * 只要分别按各自类型解析，各自都能确定地拿回参数，不构成本类要处理的
 * 歧义。
 *
 * **别名（`en`/`type_en`）取值约束**：`build()` 只接受
 * `^[A-Za-z0-9_-]+$` 的别名值（不含 `/`）。别名若含 `/` 会被 `build()`
 * 以 `InvalidArgumentException` 拒绝——这不是本类的省略，而是明确决定：
 * 允许 `/` 会让该占位符的取值跨越分段边界，破坏"一分段一值"的解析前提，
 * 因此在写入路径这一步就堵死，而不是等到 `parse()` 阶段才发现反解不回去。
 *
 * **长度上限不在这里做**：`isValidTemplate()` 本身不限制模板字符串长度，
 * 当前唯一调用方 `ConfigService::update()` 在更早一步的通用
 * `assertType()`／`isValidString()` 里已经按各字段定义的 `max`（`url_rule`
 * 组均为 255）做了长度校验。将来若有新调用方绕开 `ConfigService` 直接
 * 调用本类，需要自己保证传入长度合理——本类不重复这道防线。
 */
final class UrlRuleTemplate
{
    /** @var array<int, string> */
    public const PLACEHOLDERS = ['id', 'en', 'type_id', 'type_en', 'year', 'month', 'day', 'page', 'sid', 'nid'];

    /** 可选分页尾段的字面量形态：最后一段恰好是这个字符串才触发（§3.5）。 */
    private const OPTIONAL_TRAILING_PAGE_SEGMENT = '{page}';

    /** 别名类占位符（`en`/`type_en`）允许的取值字符集。 */
    private const ALIAS_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /** 模板整体允许的字符集（占位符大括号也在其中）。 */
    private const TEMPLATE_CHARSET_PATTERN = '/^[A-Za-z0-9_.\-\/{}]+$/';

    /** 单个 `{...}` 占位符语法（大括号内不允许再嵌套大括号）。 */
    private const PLACEHOLDER_SYNTAX_PATTERN = '/\{([^{}]*)\}/';

    private function __construct()
    {
    }

    /**
     * 模板是否合法（取舍 6 的落地校验，供 `ConfigService::assertUrlRuleConsistent()`
     * 调用）。纯布尔判断，不抛异常——是否抛 422 由调用方决定。
     */
    public static function isValidTemplate(string $template): bool
    {
        // ：允许以单个 `/` 结尾（v10 `suffix_hide=1`），根路径 `/` 本身仍不合法；`//` 由下一条拒绝。
        if ($template === '' || $template[0] !== '/' || $template === '/') {
            return false;
        }

        if (str_contains($template, '..') || str_contains($template, '//')
                                          || str_contains($template, '?') || str_contains($template, '#')) {
            return false;
        }

        if (FormatCharGuard::hasDisallowedChar($template)) {
            return false;
        }

        if (preg_match(self::TEMPLATE_CHARSET_PATTERN, $template) !== 1) {
            return false;
        }

        $segments = explode('/', $template);
        $seen     = [];

        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if (($index === 0 || $index === $last) && $segment === '') {
                continue; // 前导 '/'、结尾 '/'产生的空分段
            }

            if (!self::isValidSegment($segment, $seen)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $seen 引用传递，累计已出现过的占位符名
     */
    private static function isValidSegment(string $segment, array &$seen): bool
    {
        $count = preg_match_all(self::PLACEHOLDER_SYNTAX_PATTERN, $segment, $matches);

        if ($count > 1) {
            return self::isValidMultiSegment($segment, $seen);
        }

        if ($count === 1) {
            $name = $matches[1][0];
            if (!in_array($name, self::PLACEHOLDERS, true)) {
                return false;
            }

            if (isset($seen[$name])) {
                return false; // 同一占位符不允许重复出现
            }

            $seen[$name] = true;

            $stripped = preg_replace(self::PLACEHOLDER_SYNTAX_PATTERN, '', $segment, 1);
        } else {
            $stripped = $segment;
        }

        // preg_replace() 对 non-null 字符串输入必然返回字符串，这里断言只是让
        // PHPStan 满意（其签名整体是可空的联合类型）。
        $stripped ??= '';

        // 去掉唯一一个合法占位符之后，分段里不应再残留任何大括号——挡掉
        // 嵌套/多余大括号（如 `{i{d}}`）这类不构成合法占位符匹配、但也不该
        // 被当成字面量放行的畸形输入。
        return !str_contains($stripped, '{') && !str_contains($stripped, '}');
    }

    /**
     * ：一段多占位符的合法性（见类文档）。逐个核对占位符名、不重复；相邻占位符之间的字面量非空且含非数字字符；
     * 至多一个别名占位符；摘掉占位符后不残留大括号。
     *
     * @param array<string, true> $seen
     */
    private static function isValidMultiSegment(string $segment, array &$seen): bool
    {
        $parts = self::splitSegment($segment);
        if ($parts === null) {
            return false;
        }

        $aliases = 0;
        foreach ($parts['names'] as $name) {
            if (!in_array($name, self::PLACEHOLDERS, true) || isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;
            if ($name === 'en' || $name === 'type_en') {
                ++$aliases;
            }
        }
        if ($aliases > 1) {
            return false;
        }

        $inner = array_slice($parts['literals'], 1, -1);
        foreach ($inner as $literal) {
            if ($literal === '' || ctype_digit($literal)) {
                return false;
            }
        }

        foreach ($parts['literals'] as $literal) {
            if (str_contains($literal, '{') || str_contains($literal, '}')) {
                return false;
            }
        }

        return true;
    }

    /**
     * 把分段拆成「字面量 0、占位符 1、字面量 1、…、占位符 k、字面量 k」。
     *
     * @return array{names: list<string>, literals: list<string>}|null
     */
    private static function splitSegment(string $segment): ?array
    {
        if (preg_match_all(self::PLACEHOLDER_SYNTAX_PATTERN, $segment, $m, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $names    = [];
        $literals = [];
        $cursor   = 0;
        foreach ($m[0] as $i => [$whole, $offset]) {
            $literals[] = substr($segment, $cursor, $offset - $cursor);
            $names[]    = $m[1][$i][0];
            $cursor     = $offset + strlen($whole);
        }
        $literals[] = substr($segment, $cursor);

        return ['names' => $names, 'literals' => $literals];
    }

    /**
     * 按模板生成路径。要求 `$params` 覆盖模板里出现的每一个占位符，且
     * 取值满足对应占位符的取值约束（否则抛 `InvalidArgumentException`，
     * 这是调用方编程错误，不是用户输入校验，因此不用 `ApiException`）。
     *
     * 调用前必须先用 `isValidTemplate()` 确认模板合法——本方法不重新做
     * 结构校验，只按 `{...}` 做字符串替换。
     *
     * **可选分页尾段**（§3.5）：若模板最后一段恰好是纯 `{page}`，且
     * `$params['page']` 缺省或为 `1`，输出省略该段（连同它前面的 `/`），
     * 不要求调用方传 `page`。传入非 `1` 的值时按正常占位符替换。
     *
     * @param array<string, mixed> $params
     */
    public static function build(string $template, array $params): string
    {
        $workingTemplate = $template;

        if (self::hasOptionalTrailingPage($template) && ($params['page'] ?? 1) === 1) {
            $segments = explode('/', $template);
            array_pop($segments);
            $workingTemplate = implode('/', $segments);
            unset($params['page']);
        }

        $result = preg_replace_callback(
            self::PLACEHOLDER_SYNTAX_PATTERN,
            function (array $m) use ($params): string {
                $name = $m[1];
                if (!in_array($name, self::PLACEHOLDERS, true)) {
                    throw new \InvalidArgumentException("unsupported placeholder: {$name}");
                }

                if (!array_key_exists($name, $params)) {
                    throw new \InvalidArgumentException("missing param: {$name}");
                }

                return self::formatValue($name, $params[$name]);
            },
            $workingTemplate
        );

        // preg_replace_callback() 对字符串输入且回调不返回 null 时必返回字符串；
        // 这里的空合并纯粹是安抚 PHPStan 的可空返回类型签名。
        return $result ?? '';
    }

    /**
     * 模板最后一段是否恰好是纯 `{page}`（无字面前后缀）——§3.5 可选分页
     * 尾段规则的触发条件。空模板（`isValidTemplate()` 已拒绝，这里仅防御）
     * 不触发。
     */
    private static function hasOptionalTrailingPage(string $template): bool
    {
        $segments = explode('/', $template);
        $last     = end($segments);

        return $last === self::OPTIONAL_TRAILING_PAGE_SEGMENT;
    }

    private static function formatValue(string $name, mixed $value): string
    {
        return match ($name) {
            'id', 'type_id', 'page' => (string) self::intParam($name, $value, 1, PHP_INT_MAX),
            'sid', 'nid'            => (string) self::intParam($name, $value, 0, PHP_INT_MAX),
            'year'                  => str_pad((string) self::intParam($name, $value, 0, 9999), 4, '0', STR_PAD_LEFT),
            'month'                 => str_pad((string) self::intParam($name, $value, 1, 12), 2, '0', STR_PAD_LEFT),
            'day'                   => str_pad((string) self::intParam($name, $value, 1, 31), 2, '0', STR_PAD_LEFT),
            'en', 'type_en'         => self::aliasParam($name, $value),
            default                 => throw new \InvalidArgumentException("unsupported placeholder: {$name}"),
        };
    }

    private static function intParam(string $name, mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException("param {$name} must be an integer in [{$min}, {$max}]");
        }

        return $value;
    }

    private static function aliasParam(string $name, mixed $value): string
    {
        if (!is_string($value) || !self::isValidAlias($value)) {
            throw new \InvalidArgumentException("param {$name} must match " . self::ALIAS_PATTERN);
        }

        return $value;
    }

    /**
     * `en`/`type_en` 占位符允许的取值字符集判断，暴露给
     * `UrlRuleService::resolveAlias()`（阶段 19 批次一 id_mode=1 场景：
     * 内容行的 `en` 列取值需要先过这条字符集判断，非法时降级用数字
     * id——见该方法类文档 §4.3），避免在两处各自维护一份同样的正则。
     */
    public static function isValidAlias(string $value): bool
    {
        return preg_match(self::ALIAS_PATTERN, $value) === 1;
    }

    /**
     * 反解：给定模板与实际路径，按段匹配还原出各占位符的值。返回 `null`
     * 表示路径不匹配该模板（分段数不同、字面量分段不相等、占位符取值
     * 不满足该占位符的字符集/宽度要求），**不会返回猜测性的部分结果**
     * ——要么完整成功，要么明确失败，不存在"看起来解析出来了、实际是错的"
     * 这种中间状态。
     *
     * **为什么每个分段的匹配是确定的（不依赖分段实际取值的内容）**：
     * `isValidTemplate()` 已保证每个分段最多一个占位符，因此该分段的
     * 正则形如 `^prefix(capture)suffix$`（`prefix`/`suffix` 都是
     * `preg_quote` 过的固定字面量，可能为空串）。`prefix` 被 `^` 锚定在
     * 分段开头，`suffix` 被 `$` 锚定在分段结尾，PCRE 对 `(.+)` 的贪婪
     * 匹配会先占满剩余字符，再从右往左回溯到"仍能让 `suffix` 匹配到
     * 分段末尾"的最靠右位置——而分段末尾的 `suffix` 只可能有一个"离
     * 结尾最近"的落点，`prefix` 同理只可能从开头精确匹配一次。也就是说
     * 无论捕获组内部的实际字符串长什么样（哪怕它自己也包含
     * `prefix`/`suffix` 的字面内容），锚定 + 贪婪回溯的组合总能唯一确定
     * 三段的边界，与 `build()` 拼接时用的边界完全一致。
     *
     * **可选分页尾段**（§3.5）：若模板最后一段恰好是纯 `{page}`，`$path`
     * 的分段数允许是模板分段数（正常反解，含 `page`）或模板分段数减一
     * （省略了该段，补一个 `page => 1`）。
     *
     * @return array<string, int|string>|null
     */
    public static function parse(string $template, string $path): ?array
    {
        if (!self::isValidTemplate($template)) {
            return null;
        }

        $templateSegments = explode('/', $template);
        $pathSegments     = explode('/', $path);

        if (self::hasOptionalTrailingPage($template) && count($pathSegments) === count($templateSegments) - 1) {
            $shortTemplateSegments = $templateSegments;
            array_pop($shortTemplateSegments);

            $result = self::parseSegments($shortTemplateSegments, $pathSegments);
            if ($result === null) {
                return null;
            }

            $result['page'] = 1;

            return $result;
        }

        if (count($templateSegments) !== count($pathSegments)) {
            return null;
        }

        return self::parseSegments($templateSegments, $pathSegments);
    }

    /**
     * @param array<int, string> $templateSegments
     * @param array<int, string> $pathSegments      与 `$templateSegments` 元素个数相同
     *
     * @return array<string, int|string>|null
     */
    private static function parseSegments(array $templateSegments, array $pathSegments): ?array
    {
        $result = [];

        foreach ($templateSegments as $index => $tseg) {
            $pseg = $pathSegments[$index];

            if ($index === 0 && $tseg === '') {
                if ($pseg !== '') {
                    return null;
                }

                continue;
            }

            $decoded = self::parseSegment($tseg, $pseg);
            if ($decoded === null) {
                return null;
            }

            foreach ($decoded as [$name, $value]) {
                if ($name !== null) {
                    /** @var int|string $value */
                    $result[$name] = $value;
                }
            }
        }

        return $result;
    }

    /**
     * @return list<array{0: string|null, 1: int|string|null}>|null `null` 表示不匹配；
     *         每个元素是 `[占位符名, 值]`，占位符名为 `null` 表示该分段是纯字面量（无需写入结果）
     */
    private static function parseSegment(string $tseg, string $pseg): ?array
    {
        if (preg_match_all(self::PLACEHOLDER_SYNTAX_PATTERN, $tseg) > 1) {
            return self::parseMultiSegment($tseg, $pseg);
        }

        if (preg_match(self::PLACEHOLDER_SYNTAX_PATTERN, $tseg, $m) !== 1) {
            // 纯字面量分段。
            return $tseg === $pseg ? [[null, null]] : null;
        }

        $name        = $m[1];
        $placeholder = $m[0];
        $prefix      = substr($tseg, 0, (int) strpos($tseg, $placeholder));
        $suffix      = substr($tseg, strpos($tseg, $placeholder) + strlen($placeholder));

        $pattern = '/^' . preg_quote($prefix, '/') . '(.+)' . preg_quote($suffix, '/') . '$/';
        if (preg_match($pattern, $pseg, $pm) !== 1) {
            return null;
        }

        $value = self::decodeValue($name, $pm[1]);
        if ($value === null) {
            return null;
        }

        return [[$name, $value]];
    }

    /**
     * ：一段多占位符的反解。数字占位符只吃数字（`year`/`month`/`day` 定宽），别名吃 `[A-Za-z0-9_-]+`；字面量
     * `preg_quote` 后锚定首尾。`isValidMultiSegment()` 保证相邻占位符之间夹着含非数字字符的字面量、且至多一个别名，
     * 所以别名左侧的每个数字组在「下一个字面量的第一个非数字字符」处结束，右侧对称，切分唯一；取值再经
     * `decodeValue()` 做与单占位符相同的规范性校验（前导零、范围）。
     *
     * @return list<array{0: string, 1: int|string}>|null
     */
    private static function parseMultiSegment(string $tseg, string $pseg): ?array
    {
        $parts = self::splitSegment($tseg);
        if ($parts === null) {
            return null;
        }

        $pattern = '/^' . preg_quote($parts['literals'][0], '/');
        foreach ($parts['names'] as $i => $name) {
            $pattern .= '(' . self::captureFor($name) . ')' . preg_quote($parts['literals'][$i + 1], '/');
        }
        $pattern .= '$/';

        if (preg_match($pattern, $pseg, $pm) !== 1) {
            return null;
        }

        $out = [];
        foreach ($parts['names'] as $i => $name) {
            $value = self::decodeValue($name, $pm[$i + 1]);
            if ($value === null) {
                return null;
            }
            $out[] = [$name, $value];
        }

        return $out;
    }

    private static function captureFor(string $name): string
    {
        return match ($name) {
            'year'          => '\d{4}',
            'month', 'day'  => '\d{2}',
            'en', 'type_en' => '[A-Za-z0-9_-]+',
            default         => '\d+',
        };
    }

    private static function decodeValue(string $name, string $raw): int|string|null
    {
        return match ($name) {
            'id', 'type_id', 'page' => self::decodeCanonicalInt($raw, 1, PHP_INT_MAX),
            'sid', 'nid'            => self::decodeCanonicalInt($raw, 0, PHP_INT_MAX),
            'year'                  => self::decodeFixedWidthInt($raw, 4, 0, 9999),
            'month'                 => self::decodeFixedWidthInt($raw, 2, 1, 12),
            'day'                   => self::decodeFixedWidthInt($raw, 2, 1, 31),
            'en', 'type_en'         => preg_match(self::ALIAS_PATTERN, $raw) === 1 ? $raw : null,
            default                 => null,
        };
    }

    /**
     * `id`/`type_id`/`page` 是变宽数字，`build()` 从不产生前导零，因此
     * `parse()` 也不接受前导零（`007` 与 `7` 若都被接受为同一个值，
     * 会破坏"只有一种合法写法"这条不变式，也不是 `build()` 可能产生的
     * 输出）——单字符 `0` 除外（`id`/`page` 的取值下限是 1，实际上 `0`
     * 本来就不满足范围，这里的"零本身不算前导零"只是为了不误伤将来
     * 下限可能为 0 的占位符）。
     */
    private static function decodeCanonicalInt(string $raw, int $min, int $max): ?int
    {
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        if (strlen($raw) > 1 && $raw[0] === '0') {
            return null;
        }

        $value = (int) $raw;

        return $value >= $min && $value <= $max ? $value : null;
    }

    private static function decodeFixedWidthInt(string $raw, int $width, int $min, int $max): ?int
    {
        if (strlen($raw) !== $width || !ctype_digit($raw)) {
            return null;
        }

        $value = (int) $raw;

        return $value >= $min && $value <= $max ? $value : null;
    }
}
