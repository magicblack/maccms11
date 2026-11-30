<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

/**
 * 转换报告里「未转换」项的手改指引：告诉站长用哪个 Twig 写法、哪个 v11 变量或函数替代。
 *
 * 作者 2026-10-11 决定不承诺「v10 默认模板转换后不用手改」，所以 `{php}` 块不翻译，只给指引：
 * - v10 默认模板里几处常见的 `{php}` 块（按去掉空白后的原文认）给出可直接照抄的 Twig 片段；
 * - 其它 `{php}` 块按里面出现的 PHP 写法与函数逐条给对照；
 * - 名单外函数（{@see V10FunctionMap}）给出 v11 里的替代，没有替代的照实写。
 *
 * 纯函数，不读文件、不查库。
 */
final class V10ManualGuide
{
    /**
     * v10 默认模板（maccms10 e6fc164d）里的 `{php}` 原文 => 可直接替换 `{# v10-php … #}` 注释的 Twig 片段。
     *
     * `mac_tpl_vod_type_cover()`（v10 `application/common.php:47`）：在 `theme.list_cover.vod`（每项 `{id, cover}`）里先找本分类，
     * 再沿父分类找，找不到为 `v`。v10 分类只有两级，所以片段只查本分类与父分类：影片行的父分类是 `type_id_1`，分类行是 `type_pid`。
     * `mac_tpl_art_cover()`（`:114`）读 `theme.list_cover.art`，非 `h` 一律 `v`。
     */
    public const KNOWN_SNIPPETS = [
        // widget/play_list_con.html:5
        "{php}\$rec_thumb_orient = (mac_tpl_vod_type_cover(isset(\$vo['type_id']) ? (int) \$vo['type_id'] : 0) === 'h') ? 'h' : 'v';\$rec_img_class = 'play_vlist_img' . (\$rec_thumb_orient === 'h' ? ' play_vlist_img--h' : '');{/php}" => <<<'TWIG'
            {% set _cover_rows = tplconfig.theme.list_cover.vod|default([]) %}
            {% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == (vo.type_id|default(0)) ~ '')|first %}
            {% if not _cover_hit and (vo.type_id_1|default(0)) > 0 %}{% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == vo.type_id_1 ~ '')|first %}{% endif %}
            {% set rec_thumb_orient = (_cover_hit and (_cover_hit.cover|default('v')) == 'h') ? 'h' : 'v' %}
            {% set rec_img_class = 'play_vlist_img' ~ (rec_thumb_orient == 'h' ? ' play_vlist_img--h' : '') %}
            TWIG,
        // widget/rank_top.html:1
        "{php}\$rank_thumb_orient = (mac_tpl_vod_type_cover(isset(\$vo['type_id']) ? (int) \$vo['type_id'] : 0) === 'h') ? 'h' : 'v';{/php}" => <<<'TWIG'
            {% set _cover_rows = tplconfig.theme.list_cover.vod|default([]) %}
            {% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == (vo.type_id|default(0)) ~ '')|first %}
            {% if not _cover_hit and (vo.type_id_1|default(0)) > 0 %}{% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == vo.type_id_1 ~ '')|first %}{% endif %}
            {% set rank_thumb_orient = (_cover_hit and (_cover_hit.cover|default('v')) == 'h') ? 'h' : 'v' %}
            TWIG,
        // module/typezb.html:28（当前分类页 $obj）
        "{php}\$type_poster_class = (mac_tpl_vod_type_cover(isset(\$obj['type_id']) ? (int) \$obj['type_id'] : 0) === 'h') ? 'mac-poster--h' : 'mac-poster--v';{/php}" => <<<'TWIG'
            {% set _cover_rows = tplconfig.theme.list_cover.vod|default([]) %}
            {% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == (obj.type_id|default(0)) ~ '')|first %}
            {% if not _cover_hit and (obj.type_pid|default(0)) > 0 %}{% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == obj.type_pid ~ '')|first %}{% endif %}
            {% set type_poster_class = (_cover_hit and (_cover_hit.cover|default('v')) == 'h') ? 'mac-poster--h' : 'mac-poster--v' %}
            TWIG,
        // module/typezb.html:39（{maccms:type} 循环里的分类行 $vo）
        "{php}\$type_poster_class = (mac_tpl_vod_type_cover(isset(\$vo['type_id']) ? (int) \$vo['type_id'] : 0) === 'h') ? 'mac-poster--h' : 'mac-poster--v';{/php}" => <<<'TWIG'
            {% set _cover_rows = tplconfig.theme.list_cover.vod|default([]) %}
            {% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == (vo.type_id|default(0)) ~ '')|first %}
            {% if not _cover_hit and (vo.type_pid|default(0)) > 0 %}{% set _cover_hit = _cover_rows|filter(r => (r.id|default('')) ~ '' == vo.type_pid ~ '')|first %}{% endif %}
            {% set type_poster_class = (_cover_hit and (_cover_hit.cover|default('v')) == 'h') ? 'mac-poster--h' : 'mac-poster--v' %}
            TWIG,
        // art/index.html:12（art/show.html、art/type.html 同一段）
        "{php}\$art_poster_class = (mac_tpl_art_cover() === 'h') ? 'mac-poster--h' : 'mac-poster--v';\n    \$mac_show_reset_tid = (isset(\$obj['type_pid']) && (int)\$obj['type_pid'] > 0) ? (int)\$obj['type_pid'] : (int)(\$obj['type_id'] ?? 0);{/php}" => <<<'TWIG'
            {% set art_poster_class = (tplconfig.theme.list_cover.art|default('v')) == 'h' ? 'mac-poster--h' : 'mac-poster--v' %}
            {% set mac_show_reset_tid = (obj.type_pid|default(0)) > 0 ? obj.type_pid : (obj.type_id|default(0)) %}
            TWIG,
    ];

    /**
     * 名单外函数 => v11 里的替代写法。v10 默认模板 `{php}` 块里出现的全部名单外函数、以及 v10 `common.php` 里模板可能直接调用的函数。
     */
    public const FUNCTION_HINTS = [
        'mac_tpl_vod_type_cover'      => "v11 没有这个函数。改读 `tplconfig.theme.list_cover.vod`（每项 `{id, cover}`）：先找本分类 ID，找不到再找父分类 ID，都没有为 `v`。写法：`{% set _hit = tplconfig.theme.list_cover.vod|default([])|filter(r => r.id ~ '' == <分类ID> ~ '')|first %}`，父分类同理，再 `(_hit and _hit.cover == 'h') ? 'h' : 'v'`；完整片段见 v10 默认模板 `widget/rank_top` 的指引",
        'mac_tpl_art_cover'           => "v11 没有这个函数。改读变量：`(tplconfig.theme.list_cover.art|default('v')) == 'h' ? 'h' : 'v'`",
        'mac_tpl_manga_cover'         => "v11 没有这个函数。改读变量：`(tplconfig.theme.list_cover.manga|default('v')) == 'h' ? 'h' : 'v'`",
        'mac_tpl_vod_playlink_on'     => '改用变量 `mac_vod_playlink`（开为 1，关为 0）',
        'mac_theme_index_hotvod_tabs' => "v11 没有这个函数。标签页配置在 `tplconfig.theme.hotvod.tabs`（每项 `{id, name}`），名称为空时用 `{maccms:type ids=\"<id>\"}` 取分类名",
        'mac_td_section'              => 'v11 没有 v10 的主题设计首页分区配置；首页区块用 v11 后台「页面设计」排，转换包里直接写死需要的区块',
        'mac_tpl_exists'              => "不需要判断文件是否存在：改用 `{% include '@v10/<文件>.twig' ignore missing %}`",
        'mac_tpl_file'                => "不需要取模板文件路径：改用 `{% include '@v10/<文件>.twig' %}`",
        'mac_param_url'               => '改用变量 `param`（已按 v10 `mac_param_url()` 处理过）',
        'mac_get_page'                => '改用变量 `param.page`',
        'mac_url_actor_search'        => "改用 `mac_url_search(<参数>, 'actor')`",
        'mac_url_art_search'          => "改用 `mac_url_search(<参数>, 'art')`",
        'mac_url_website_search'      => "改用 `mac_url_search(<参数>, 'website')`",
        'mac_url_manga_down'          => '漫画没有下载页；阅读地址用 `mac_url_manga_play(<漫画>, <参数>)`',
        'mac_user_fav_state'          => 'v11 模板拿不到登录用户的收藏状态（页面缓存按游客生成）；在页面里用前端脚本调收藏接口取状态',
        'mac_user_has_digg'           => 'v11 模板拿不到访客的顶踩状态；在页面里用前端脚本读 cookie 或调接口取状态',
        'mac_format_count'            => "改用 `<字符串>|split(',')|length`",
        'mac_format_size'             => '名单外，没有替代；需要的话在后台把大小写成文字，或用 `(<字节数> / 1048576)|round(2)` 自己拼单位',
        'mac_escape'                  => '名单外，没有替代；URL 参数用 `|url_encode`',
        'mac_unescape'                => '名单外，没有替代；在前端脚本里用 `decodeURIComponent()`',
        'model'                       => 'v11 模板不能直接查库；用列表标签取数据（`{maccms:vod}`、`{maccms:art}`、`{maccms:type}` 等，参数同 v10）',
        'request'                     => '改用变量 `param.<参数名>`（已转义）或 `_GET.<参数名>`',
        'cookie'                      => 'v11 模板读不到 cookie（页面缓存按游客生成）；需要按 cookie 区分的内容改用前端脚本',
        'json_decode'                 => '不需要解码：v11 交给模板的扩展字段已经是数组（如 `vo.type_extend.<键>`），直接用点语法读',
        'usort'                       => 'v11 主题禁用 `|sort`；在后台配置里按需要的顺序保存，或用列表标签的 `order`/`by` 排序',
        'array_map'                   => '改用 Twig 过滤器 `|map(v => …)`',
        'array_filter'                => '改用 Twig 过滤器 `|filter(v => …)`',
        'array_rand'                  => '随机取一项改用 Twig 函数 `random(<数组>)`',
        'function_exists'             => '删掉这层判断：v11 里能用的函数都已经登记',
        'method_exists'               => '删掉这层判断：v11 交给模板的都是数组，没有对象方法',
        'is_object'                   => '删掉这层判断：v11 交给模板的都是数组',
        'html_entity_decode'          => '名单外；需要原样输出 HTML 时用 `|raw`（只用于可信内容）',
        'preg_match'                  => '改用 Twig 运算符 `matches`：`<字符串> matches \'/正则/\'`',
        'preg_replace'                => '改用 `|replace({\'旧\': \'新\'})`；需要正则替换的没有替代',
        'preg_split'                  => "改用 `|split('<分隔符>')`",
    ];

    /** 块里的 PHP 写法 => 对应的 Twig 写法。 */
    private const CONSTRUCT_HINTS = [
        '/\$\w+\s*\[\s*\]\s*=/'                            => "数组追加 `\$a[] = x` → `{% set a = a|merge([x]) %}`",
        '/\$\w+(?:\s*\[[^\]]*\])*\s*(?:\.=|\+=|-=)/'       => "复合赋值 `\$a .= x` → `{% set a = a ~ x %}`（`+=` 同理写成 `a + x`）",
        '/\$\w+\s*=(?![=>])/'                              => "赋值 `\$a = …` → `{% set a = … %}`（变量名去掉 `\$`）",
        '/\bforeach\s*\(/'                                 => "`foreach (\$list as \$k => \$v)` → `{% for k, v in list %}…{% endfor %}`",
        '/\bfor\s*\(/'                                     => "`for (\$i = a; \$i <= b; \$i++)` → `{% for i in a..b %}…{% endfor %}`",
        '/\bwhile\s*\(/'                                   => '`while` 没有对应写法；改成 `{% for %}` 遍历已有数据',
        '/\b(?:if|elseif|else)\b/'                         => '`if / elseif / else` → `{% if … %}…{% elseif … %}…{% else %}…{% endif %}`',
        '/\becho\b|\bprint\b|^<\?=/'                       => '`echo x` → `{{ x }}`',
        '/\bisset\s*\(/'                                   => '`isset($a[\'b\'])` → `v10_isset(a.b)`（或 `a.b is defined`）',
        '/\bempty\s*\(/'                                   => '`empty($a)` → `v10_empty(a)`（PHP 语义，`0` 与 `\'0\'` 也算空）',
        '/\$\w+\s*\[\s*[\'"]/'                             => "下标 `\$vo['vod_name']` → `vo.vod_name`",
        '/->/'                                             => '对象写法 `$a->b` → `a.b`（v11 交给模板的都是数组）',
        '/[\'")\]]\s*\.\s*[\$\'"(]|\$\w+\s*\.\s*[\$\'"(]/' => '字符串拼接 `.` → `~`',
        '/===|!==/'                                        => '`===` → `is same as(…)`（多数场合直接写 `==` 即可），`!==` → `is not same as(…)`',
        '/&&|\|\|/'                                        => '`&&` / `||` / `!` → `and` / `or` / `not`',
        '/\(\s*(?:int|string|bool|float)\s*\)/'            => "类型转换 `(int)\$a` → `php_intval(a)`；只是防空值时用 `a|default(0)`",
        '/\?\?/'                                           => "`\$a ?? x` → `a ?? x`（Twig 同样支持）或 `a|default(x)`",
        '/\bfunction\b|\bfn\s*\(/'                         => '模板里不能定义函数或闭包；重复的片段改成 `{% macro %}`，或拆成单独文件用 `{% include %}`',
        '/\btry\b|\bcatch\b/'                              => '`try / catch` 没有对应写法，删掉，只保留正常分支的输出',
        '/\breturn\b/'                                     => '`return` 没有对应写法；把后面的输出放进 `{% if %}` 里',
    ];

    /** 当作语言结构、不当函数名报告的词。 */
    private const NOT_FUNCTIONS = ['array', 'if', 'elseif', 'else', 'for', 'foreach', 'while', 'switch', 'function', 'fn', 'isset', 'empty', 'echo', 'print', 'return', 'use', 'catch', 'list', 'unset', 'include', 'require', 'new', 'and', 'or', 'match'];

    /** 每个 `{php}` 块都附上的总体说明。 */
    public const PHP_GENERAL = '`{php}` 块在 v11 不执行：看这段代码给后面的模板准备了哪些变量，用下面的 Twig 写法改写后替换转换结果里这一处 `{# v10-php … #}` 注释；只为后端准备数据、模板里没用到的，直接删掉注释';

    /** 认得出的 v10 默认模板 `{php}` 块：直接给片段。 */
    public const SNIPPET_GENERAL = '这是 v10 默认模板里的原文，下面的替代片段照 v10 的取值逻辑写好了，整段替换转换结果里这一处 `{# v10-php … #}` 注释即可';

    /** 其它未转换项（非 `{php}`、也不是名单外函数）的兜底说明。 */
    public const OTHER_GENERAL = '照「说明」一栏的原因改写这一处：变量写法见 `docs/v10-template-convert-guide.md` 第四节；转换结果里这一处已注释成 `{# v10-unconverted … #}`，改好后替换它';

    private function __construct()
    {
    }

    /**
     * v10 默认模板里已知 `{php}` 块的可照抄片段；不认识的返回 null。按去掉全部空白后的原文比较（缩进、换行不同也能认出来）。
     */
    public static function snippet(string $raw): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::KNOWN_SNIPPETS as $source => $twig) {
                $map[self::squash($source)] = $twig;
            }
        }

        return $map[self::squash($raw)] ?? null;
    }

    /**
     * `{php}` 块的逐条指引：总体说明 + 块里出现的写法对照 + 每个函数的替代。
     *
     * @return list<string>
     */
    public static function forPhpBlock(string $raw): array
    {
        if (self::snippet($raw) !== null) {
            return [self::SNIPPET_GENERAL];
        }
        $hints = [self::PHP_GENERAL];
        $code  = self::stripStrings($raw);
        foreach (self::CONSTRUCT_HINTS as $regex => $hint) {
            if (preg_match($regex, $code) === 1) {
                $hints[] = $hint;
            }
        }
        foreach (self::functionNames($code) as $name) {
            $hints[] = self::forFunction($name);
        }

        return $hints;
    }

    /**
     * 一个函数在 v11 模板里怎么写：名单内的给 Twig 名，名单外的给替代或照实说没有。
     */
    public static function forFunction(string $name): string
    {
        $lower = strtolower(ltrim($name, '\\'));
        $twig  = V10FunctionMap::twigName($lower);
        if ($twig !== null) {
            return '`' . $lower . '()` → Twig 里写 `' . $twig . '()`';
        }
        if (isset(self::FUNCTION_HINTS[$lower])) {
            return '`' . $lower . '()`：' . self::FUNCTION_HINTS[$lower];
        }

        return '`' . $lower . '()` 不在 v11 允许名单内，没有替代：看它算出了什么，改用 Twig 写法或模板里已有的变量，用不到就删掉';
    }

    /**
     * 代码里调用到的函数名（小写、去重、按出现顺序），不含语言结构与方法调用。
     *
     * @return list<string>
     */
    public static function functionNames(string $code): array
    {
        preg_match_all('/(?<![\$\w>:\\\\])\\\\?([A-Za-z_]\w*)\s*\(/', self::stripStrings($code), $m);
        $names = [];
        foreach ($m[1] as $name) {
            $lower = strtolower($name);
            if (!in_array($lower, self::NOT_FUNCTIONS, true) && !in_array($lower, $names, true)) {
                $names[] = $lower;
            }
        }

        return $names;
    }

    private static function squash(string $text): string
    {
        return (string) preg_replace('/\s+/', '', $text);
    }

    /** 把字符串字面量换成空串，免得字符串里的 `if (`、`=` 被当成代码。 */
    private static function stripStrings(string $code): string
    {
        return (string) preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/s', "''", $code);
    }
}
