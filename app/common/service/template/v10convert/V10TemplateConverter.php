<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

use Closure;

/**
 * 单个 v10 模板文件（ThinkPHP 5.0 `.html` 语法 + maccms 标签库）→ Twig。
 *
 * 处理顺序照 ThinkPHP `Template::parse()`：`{literal}` → `{include}` → `{php}` / `<?php` → 标签库（maccms 预载在前、Cx 内置在后，
 * 闭合标签按名字用栈配对，配不上的原样当文本，`TagLib::parseTag()`）→ 普通标签（`{$…}`、`{:…}`、`{~…}`、`{/*…*\/}`）。
 * 每一步把已经生成的 Twig 换成占位符（保留原文换行数，报告行号据此计算），最后把剩下的原文里 Twig 自己的定界符
 * （`{{`、`{%`、`{#`）转义成字面量，再把占位符还原。
 *
 * 不能转换的标签：`{php}` 块原样注释（`{# v10-php … #}`，偏离表第 1 条）；其它（名单外函数、不支持的语法）也注释掉并进报告，
 * 块标签不能转换时整块不输出（`{% if false %}`），不让半截的 Twig 把页面打挂。
 */
final class V10TemplateConverter
{
    /** maccms 标签库（`application/common/taglib/Maccms.php:8-30`），全部是闭合标签，前缀 `maccms:`。 */
    public const MACCMS_TAGS = ['link', 'area', 'lang', 'year', 'class', 'version', 'state', 'letter', 'type', 'comment', 'gbook', 'role', 'actor', 'topic', 'art', 'manga', 'vod', 'website', 'foreach', 'for'];

    /** Cx 闭合标签（含别名）=> 规范名（`think/template/taglib/Cx.php:27-52`）。`php` 在前一步已经处理。 */
    private const CX_CLOSE = [
        'volist'  => 'volist', 'iterate' => 'volist', 'foreach' => 'foreach', 'if' => 'if', 'switch' => 'switch', 'case' => 'case',
        'compare' => 'compare', 'eq' => 'compare', 'equal' => 'compare', 'notequal' => 'compare', 'neq' => 'compare', 'gt' => 'compare',
        'lt'      => 'compare', 'egt' => 'compare', 'elt' => 'compare', 'heq' => 'compare', 'nheq' => 'compare',
        'range'   => 'range', 'in' => 'range', 'notin' => 'range', 'between' => 'range', 'notbetween' => 'range',
        'empty'   => 'empty', 'notempty' => 'notempty', 'present' => 'present', 'notpresent' => 'notpresent',
        'defined' => 'defined', 'notdefined' => 'notdefined', 'for' => 'for', 'function' => 'function',
    ];

    /** Cx 自闭合标签（含别名）=> 规范名。 */
    private const CX_SINGLE = [
        'elseif' => 'elseif', 'else' => 'else', 'default' => 'default', 'assign' => 'assign', 'define' => 'define',
        'load'   => 'load', 'import' => 'load', 'css' => 'load', 'js' => 'load', 'url' => 'url',
    ];

    /** 允许直接写表达式的 Cx 标签（`'expression' => true`）。 */
    private const EXPRESSION_TAGS = ['foreach', 'if', 'elseif', 'switch', 'case', 'url'];

    /** 输出时不做 HTML 转义的来源：正文类字段、产出 HTML 的函数（与 v11 default 主题对正文的处理一致，偏离表第 2 条）。 */
    private const RAW_FIELD_PATTERN = '/_(content|detail|blurb)\z/';

    private const RAW_FUNCTIONS = ['mac_url_content_img', 'mac_em_replace', 'php_json_encode'];

    private const MAX_INCLUDE_DEPTH = 10;

    /** @var array<int, string> 占位符编号 => Twig */
    private array $chunks = [];

    private ConvertReport $report;

    private string $relPath = '';

    private PhpExpressionTranslator $translator;

    /** @var array<int, array{close: string, kind: string}> 已配对块标签：开始位置 => 收尾 */
    private array $openFrames = [];

    /**
     * @param Closure(string): ?string $includeLoader v10 include 名（如 `public/head`）→ 源码；不存在返回 null
     */
    public function __construct(private readonly Closure $includeLoader)
    {
        $this->translator = new PhpExpressionTranslator();
    }

    public function convert(string $source, string $relPath, ConvertReport $report): string
    {
        $this->chunks     = [];
        $this->report     = $report;
        $this->relPath    = $relPath;
        $this->openFrames = [];
        $report->file($relPath);

        $content = str_replace("\r\n", "\n", $source);
        $content = $this->parseLiteral($content);
        $content = $this->parseInclude($content, 0);
        $content = $this->parseLiteral($content);
        $content = $this->parsePhp($content);
        $content = $this->parseTagLibs($content);
        $content = $this->rewriteAssetPaths($content);
        $content = $this->parseNormalTags($content);

        return $this->finish($content);
    }

    // ---------------------------------------------------------------- 占位符

    private function placeholder(string $twig, string $original): string
    {
        $id                = count($this->chunks);
        $this->chunks[$id] = $twig;

        return "\x02" . $id . str_repeat("\n", substr_count($original, "\n")) . "\x03";
    }

    private static function lineAt(string $content, int $offset): int
    {
        return 1 + substr_count(substr($content, 0, $offset), "\n");
    }

    private function finish(string $content): string
    {
        // 剩下的都是原文：把 Twig 的定界符转义成字面量输出。
        $parts = preg_split('/(\x02\d+\n*\x03)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out   = '';
        foreach ($parts as $part) {
            if (preg_match('/\A\x02(\d+)\n*\x03\z/', $part, $m) === 1) {
                $out .= $this->restore($this->chunks[(int) $m[1]]);
                continue;
            }
            $out .= self::escapeText($part);
        }

        return $out;
    }

    private function restore(string $twig): string
    {
        return (string) preg_replace_callback('/\x02(\d+)\n*\x03/', fn (array $m): string => $this->restore($this->chunks[(int) $m[1]]), $twig);
    }

    /**
     * 原文里出现的 `{{`、`{%`、`{#` 会被 Twig 当成语法，换成输出字面量 `{` 的写法。
     */
    public static function escapeText(string $text): string
    {
        return (string) preg_replace('/\{(?=[{%#])/', "{{ '{' }}", $text);
    }

    /**
     * Twig 注释：正文里的 `#}` 会提前结束注释、让后面的 v10 原文变成模板语法，所以拆开。
     */
    public static function comment(string $label, string $original): string
    {
        return '{# ' . $label . "\n" . str_replace('#}', '# }', $original) . "\n#}";
    }

    // ---------------------------------------------------------------- literal / include / php

    private function parseLiteral(string $content): string
    {
        return (string) preg_replace_callback(
            '/\{literal\}(.*?)\{\/literal\}/is',
            fn (array $m): string => $this->placeholder(self::escapeText($m[1]), $m[0]),
            $content,
        );
    }

    private function parseInclude(string $content, int $depth): string
    {
        $regex = '/\{include\b(?>(?:(?!file=).)*)\bfile=([\'"])(?P<name>[\$\w\-\/\.\:@,\\\\]+)\1(?>[^}]*)\}/is';

        return (string) preg_replace_callback($regex, function (array $m) use ($content, $depth): string {
            $line  = self::lineAt($content, (int) strpos($content, $m[0]));
            $attrs = self::parseAttr($m[0]);
            $file  = (string) ($attrs['file'] ?? '');
            unset($attrs['file']);

            $out     = '';
            $inlined = '';
            foreach (explode(',', $file) as $name) {
                $name = trim($name);
                if ($name === '') {
                    continue;
                }
                if (str_starts_with($name, '$')) {
                    $this->report->add($this->relPath, $line, ConvertReport::UNCONVERTED, $m[0], 'include 的文件名是变量，转换时无法确定；请改成固定文件名', ConvertReport::KIND_OTHER, ["把文件名写死：`{% include '@v10/<文件>.twig' %}`；要按条件选文件时写成 `{% if … %}{% include '@v10/a.twig' %}{% else %}{% include '@v10/b.twig' %}{% endif %}`"]);
                    $out .= $this->placeholder(self::comment('v10-unconverted', $m[0]), '');
                    continue;
                }
                $normalized = self::normalizeIncludeName($name);
                $source     = ($this->includeLoader)($normalized);
                if ($source === null) {
                    $this->report->add($this->relPath, $line, ConvertReport::PARTIAL, $m[0], 'include 的文件 ' . $normalized . ' 不存在，v10 同样输出为空；已省略');
                    continue;
                }
                if ($attrs !== []) {
                    // v10 编译期把被包含文件的源码内联进来，`[参数名]` 按文本替换（`Template::parseInclude()`）。
                    if ($depth >= self::MAX_INCLUDE_DEPTH) {
                        $this->report->add($this->relPath, $line, ConvertReport::UNCONVERTED, $m[0], 'include 嵌套超过 ' . self::MAX_INCLUDE_DEPTH . ' 层（可能是循环包含）', ConvertReport::KIND_OTHER, ['检查被包含文件是否又包含了自己；去掉循环后重新转换']);
                        continue;
                    }
                    $text = str_replace("\r\n", "\n", $source);
                    foreach ($attrs as $k => $v) {
                        $text = str_replace('[' . $k . ']', str_starts_with($v, '$') ? '{' . $v . '}' : $v, $text);
                    }
                    $inlined .= $this->parseInclude($this->parseLiteral($text), $depth + 1);
                    continue;
                }
                $this->report->converted($this->relPath);
                $out .= $this->placeholder("{% include '@v10/" . $normalized . ".twig' %}", '');
            }
            if ($attrs !== [] && $inlined !== '') {
                $this->report->converted($this->relPath);
            }

            return $out . $inlined . str_repeat("\n", substr_count($m[0], "\n"));
        }, $content);
    }

    /**
     * v10 include 名 → 包内 `html/` 下的相对路径（不带扩展名）：去掉开头的 `/` 与 `.html`，`:` 当目录分隔（`parseTemplateFile()`）。
     */
    public static function normalizeIncludeName(string $name): string
    {
        $name = str_replace(':', '/', ltrim($name, '/'));
        if (str_ends_with(strtolower($name), '.html')) {
            $name = substr($name, 0, -5);
        }

        return $name;
    }

    private function parsePhp(string $content): string
    {
        $replace = function (array $m) use (&$content): string {
            $offset = (int) $m[0][1];
            $this->report->add($this->relPath, self::lineAt($content, $offset), ConvertReport::UNCONVERTED, $m[0][0], '{php} 块不执行（v11 主题禁止运行 PHP），已注释；需要的逻辑请改用 Twig 写法', ConvertReport::KIND_PHP, V10ManualGuide::forPhpBlock($m[0][0]), V10ManualGuide::snippet($m[0][0]));

            return $this->placeholder(self::comment('v10-php', $m[0][0]), $m[0][0]);
        };

        $content = self::replaceWithOffsets('/\{php\}.*?\{\/php\}/is', $content, $replace);

        return self::replaceWithOffsets('/<\?(?:php\b|=).*?(?:\?>|\z)/is', $content, $replace);
    }

    /**
     * preg_replace_callback 带偏移（回调里能算行号）。
     *
     * @param callable(array<int, array{0: string, 1: int}>): string $callback
     */
    private static function replaceWithOffsets(string $regex, string $content, callable $callback): string
    {
        if (preg_match_all($regex, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return $content;
        }
        $replacements = [];
        foreach ($matches as $m) {
            $replacements[] = [$m[0][1], strlen($m[0][0]), $callback($m)];
        }
        foreach (array_reverse($replacements) as [$pos, $len, $str]) {
            $content = substr_replace($content, $str, $pos, $len);
        }

        return $content;
    }

    // ---------------------------------------------------------------- 标签库

    private function parseTagLibs(string $content): string
    {
        $closeNames = [];
        foreach (self::MACCMS_TAGS as $t) {
            $closeNames['maccms:' . $t] = 'maccms:' . $t;
        }
        $closeNames += self::CX_CLOSE;
        $alternation = implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), array_keys($closeNames)));

        $events = [];
        // 闭合标签：按名字分别入栈配对，配不上的不处理（`TagLib::parseTag()`）。
        if (preg_match_all('/\{(?:(' . $alternation . ')\b(?>[^}]*)|\/(' . $alternation . '))\}/is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            $stacks = [];
            foreach ($matches as $m) {
                if (($m[1][0] ?? '') === '') {
                    $name = strtolower($m[2][0]);
                    if (!empty($stacks[$name])) {
                        $begin    = array_pop($stacks[$name]);
                        $events[] = ['pos' => $begin[1], 'len' => strlen($begin[0]), 'type' => 'begin', 'name' => $name, 'raw' => $begin[0], 'pair' => $m[0][1]];
                        $events[] = ['pos' => $m[0][1], 'len' => strlen($m[0][0]), 'type' => 'end', 'name' => $name, 'raw' => $m[0][0], 'pair' => $begin[1]];
                    }
                } else {
                    $stacks[strtolower($m[1][0])][] = $m[0];
                }
            }
        }
        $single = implode('|', array_keys(self::CX_SINGLE));
        if (preg_match_all('/\{(' . $single . ')\b(?>[^}]*)\}/is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches as $m) {
                $events[] = ['pos' => $m[0][1], 'len' => strlen($m[0][0]), 'type' => 'single', 'name' => strtolower($m[1][0]), 'raw' => $m[0][0], 'pair' => -1];
            }
        }
        usort($events, static fn (array $a, array $b): int => $a['pos'] <=> $b['pos']);

        $switches = [];
        $outputs  = [];
        foreach ($events as $e) {
            $line               = self::lineAt($content, $e['pos']);
            $outputs[$e['pos']] = [$e['len'], $this->convertEvent($e, $line, $switches)];
        }
        krsort($outputs);
        foreach ($outputs as $pos => [$len, $twig]) {
            $content = substr_replace($content, $this->placeholder($twig, substr($content, $pos, $len)), $pos, $len);
        }

        return $content;
    }

    /**
     * @param array{pos: int, len: int, type: string, name: string, raw: string, pair: int} $e
     * @param list<array{var: string, cases: int, default: bool}>                            $switches
     */
    private function convertEvent(array $e, int $line, array &$switches): string
    {
        if ($e['type'] === 'end') {
            $frame = $this->openFrames[$e['pair']] ?? null;
            if ($frame === null) {
                return '';
            }
            if ($frame['kind'] === 'switch') {
                $sw = array_pop($switches);

                return $sw !== null && ($sw['cases'] > 0 || $sw['default']) ? '{% endif %}' : '';
            }

            return $frame['close'];
        }

        try {
            if ($e['type'] === 'single') {
                $twig = $this->convertSingle($e['name'], $e['raw'], $switches);
            } else {
                [$twig, $close, $kind]       = $this->convertBegin($e['name'], $e['raw'], $switches);
                $this->openFrames[$e['pos']] = ['close' => $close, 'kind' => $kind];
            }
            $this->report->converted($this->relPath);

            return $twig;
        } catch (V10ConvertException $ex) {
            $this->report->add($this->relPath, $line, ConvertReport::UNCONVERTED, $e['raw'], $ex->getMessage() . ($e['type'] === 'begin' ? '；整块未输出，请手改' : '；已注释，请手改'), ConvertReport::KIND_OTHER, $ex->guide());
            if ($e['type'] === 'begin') {
                $this->openFrames[$e['pos']] = ['close' => '{% endif %}', 'kind' => 'block'];

                return '{% if false %}' . self::comment('v10-unconverted', $e['raw']);
            }

            return self::comment('v10-unconverted', $e['raw']);
        }
    }

    /**
     * @param list<array{var: string, cases: int, default: bool}> $switches
     *
     * @return array{0: string, 1: string, 2: string} [开头 Twig, 收尾 Twig, 种类]
     */
    private function convertBegin(string $name, string $raw, array &$switches): array
    {
        if (str_starts_with($name, 'maccms:')) {
            return $this->convertMaccms(substr($name, 7), $raw);
        }
        $canonical = self::CX_CLOSE[$name];
        $attrs     = $this->tagAttrs($raw, $name, $canonical);

        switch ($canonical) {
            case 'if':
                return ['{% if ' . $this->expr(ThinkVarCompiler::parseCondition((string) ($attrs['expression'] ?? $attrs['condition'] ?? ''))) . ' %}', '{% endif %}', 'if'];
            case 'volist':
                return $this->volist($attrs['name'] ?? '', $attrs['id'] ?? '', isset($attrs['key']) && $attrs['key'] !== '' ? $attrs['key'] : 'i', $attrs);
            case 'foreach':
                return $this->foreachTag($attrs, 'key');
            case 'compare':
                $type  = $attrs['type'] ?? ($name === 'compare' ? 'eq' : $name);
                $left  = $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? '')));
                $value = (string) ($attrs['value'] ?? '');
                $right = in_array(substr($value, 0, 1), ['$', ':'], true)
                    ? $this->expr(ThinkVarCompiler::autoBuildVar($value))
                    : PhpExpressionTranslator::literal($value);
                $op = ThinkVarCompiler::comparisonOperator($type);

                return ['{% if ' . self::compare($left, $op, $right) . ' %}', '{% endif %}', 'if'];
            case 'range':
                $type  = strtolower($attrs['type'] ?? ($name === 'range' ? 'in' : $name));
                $left  = $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? '')));
                $value = (string) ($attrs['value'] ?? '');
                $list  = in_array(substr($value, 0, 1), ['$', ':'], true)
                    ? $this->expr(ThinkVarCompiler::autoBuildVar($value))
                    : PhpExpressionTranslator::literal($value);
                $test = match ($type) {
                    'in'         => 'v10_in(' . $left . ', ' . $list . ')',
                    'notin'      => '(not v10_in(' . $left . ', ' . $list . '))',
                    'between'    => 'v10_between(' . $left . ', ' . $list . ')',
                    'notbetween' => '(not v10_between(' . $left . ', ' . $list . '))',
                    default      => throw new V10ConvertException('未知的范围类型：' . $type),
                };

                return ['{% if ' . $test . ' %}', '{% endif %}', 'if'];
            case 'empty':
            case 'notempty':
                $v = 'v10_empty(' . $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? ''))) . ')';

                return ['{% if ' . ($canonical === 'empty' ? $v : '(not ' . $v . ')') . ' %}', '{% endif %}', 'if'];
            case 'present':
            case 'notpresent':
                $v = 'v10_isset(' . $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? ''))) . ')';

                return ['{% if ' . ($canonical === 'present' ? $v : '(not ' . $v . ')') . ' %}', '{% endif %}', 'if'];
            case 'defined':
            case 'notdefined':
                $const   = (string) ($attrs['name'] ?? '');
                $defined = isset(V10FunctionMap::V10_CONSTANTS[$const]) ? 'true' : 'false';

                return ['{% if ' . ($canonical === 'defined' ? $defined : ($defined === 'true' ? 'false' : 'true')) . ' %}', '{% endif %}', 'if'];
            case 'switch':
                $var        = '__switch' . count($this->chunks);
                $subject    = $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['expression'] ?? $attrs['name'] ?? '')));
                $switches[] = ['var' => $var, 'cases' => 0, 'default' => false];

                return ['{% set ' . $var . ' = ' . $subject . ' %}', '', 'switch'];
            case 'case':
                if ($switches === []) {
                    throw new V10ConvertException('{case} 不在 {switch} 里');
                }
                $sw    = &$switches[count($switches) - 1];
                $value = (string) ($attrs['expression'] ?? $attrs['value'] ?? '');
                if (in_array(substr($value, 0, 1), ['$', ':'], true)) {
                    $values = [$this->expr(ThinkVarCompiler::autoBuildVar($value))];
                } elseif (strpos($value, '|') > 0) {
                    $values = array_map(static fn (string $v): string => PhpExpressionTranslator::literal($v), explode('|', $value));
                } else {
                    $values = [PhpExpressionTranslator::literal($value)];
                }
                $test = implode(' or ', array_map(static fn (string $v): string => '(' . $sw['var'] . ' == ' . $v . ')', $values));
                $tag  = $sw['cases'] === 0 ? 'if' : 'elseif';
                $sw['cases']++;

                return ['{% ' . $tag . ' ' . $test . ' %}', '', 'case'];
            case 'for':
                return $this->forTag($attrs, 0, 0, 1, 'lt', 'i');
            default:
                throw new V10ConvertException('{' . $name . '} 标签不支持（如 {function} 在模板里定义 PHP 函数）');
        }
    }

    /**
     * @param list<array{var: string, cases: int, default: bool}> $switches
     */
    private function convertSingle(string $name, string $raw, array &$switches): string
    {
        $canonical = self::CX_SINGLE[$name];
        $attrs     = $this->tagAttrs($raw, $name, $canonical);
        switch ($canonical) {
            case 'else':
                return '{% else %}';
            case 'elseif':
                return '{% elseif ' . $this->expr(ThinkVarCompiler::parseCondition((string) ($attrs['expression'] ?? $attrs['condition'] ?? ''))) . ' %}';
            case 'default':
                if ($switches === []) {
                    throw new V10ConvertException('{default /} 不在 {switch} 里');
                }
                $sw            = &$switches[count($switches) - 1];
                $sw['default'] = true;

                return $sw['cases'] === 0 ? '{% if true %}' : '{% else %}';
            case 'assign':
                $target = ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? ''));
                if (preg_match('/\A\$([a-zA-Z_]\w*)\z/', $target, $tm) !== 1) {
                    throw new V10ConvertException('{assign} 只支持给普通变量赋值');
                }
                $value = (string) ($attrs['value'] ?? '');
                $expr  = in_array(substr($value, 0, 1), ['$', ':'], true)
                    ? $this->expr(ThinkVarCompiler::autoBuildVar($value))
                    : PhpExpressionTranslator::literal($value);

                return '{% set ' . PhpExpressionTranslator::variableName($tm[1]) . ' = ' . $expr . ' %}';
            case 'load':
                $file = (string) ($attrs['file'] ?? $attrs['href'] ?? '');
                $out  = '';
                foreach (explode(',', $file) as $val) {
                    $ext = strtolower(pathinfo($val, PATHINFO_EXTENSION));
                    if ($ext === 'js') {
                        $out .= '<script type="text/javascript" src="' . self::escapeText(htmlspecialchars($val, ENT_QUOTES)) . '"></script>';
                    } elseif ($ext === 'css') {
                        $out .= '<link rel="stylesheet" type="text/css" href="' . self::escapeText(htmlspecialchars($val, ENT_QUOTES)) . '" />';
                    } elseif ($ext === 'php') {
                        throw new V10ConvertException('{load} 引入 PHP 文件不支持');
                    }
                }

                return $out;
            case 'url':
                return '{{ v10_url(' . PhpExpressionTranslator::literal((string) ($attrs['link'] ?? '')) . ', ' . PhpExpressionTranslator::literal((string) ($attrs['vars'] ?? '')) . ') }}';
            default:
                throw new V10ConvertException('{' . $name . '} 标签不支持（如 {define} 定义常量）');
        }
    }

    /**
     * `{volist}`：`$key` 是从 1 起的计数，`$mod = 计数-1 % mod`；`foreach($list as $key=>$id)` 里的 `$key`（数组键）
     * 在 key 属性就叫 `key` 时被计数覆盖（`Cx::tagVolist()`）。
     *
     * @param array<string, string> $attrs
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function volist(string $nameAttr, string $id, string $key, array $attrs, ?string $listExpr = null): array
    {
        $list   = $listExpr ?? $this->expr(ThinkVarCompiler::autoBuildVar($nameAttr));
        $offset = isset($attrs['offset']) && $attrs['offset']                                 !== '' && is_numeric($attrs['offset']) ? (int) $attrs['offset'] : 0;
        $length = isset($attrs['length']) && $attrs['length']                                 !== '' && is_numeric($attrs['length']) ? (int) $attrs['length'] : null;
        $mod    = isset($attrs['mod'])    && is_numeric($attrs['mod']) && (int) $attrs['mod'] !== 0 ? (int) $attrs['mod'] : 2;
        $seq    = ($offset !== 0 || $length !== null)
            ? 'v10_slice(' . $list . ', ' . $offset . ', ' . ($length === null ? 'null' : $length) . ')'
            : 'v10_iter(' . $list . ')';
        $idVar  = self::loopVar($id);
        $keyVar = self::loopVar($key);
        $open   = '{% for key, ' . $idVar . ' in ' . $seq . ' %}{% set mod = (loop.index0 % ' . $mod . ') %}{% set ' . $keyVar . ' = loop.index %}';
        $empty  = (string) ($attrs['empty'] ?? '');
        $close  = ($empty !== '' ? '{% else %}' . self::escapeText($empty) : '') . '{% endfor %}';

        return [$open, $close, 'for'];
    }

    /**
     * @param array<string, string> $attrs
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function foreachTag(array $attrs, string $defaultKey, string $defaultItem = ''): array
    {
        if (isset($attrs['expression']) && trim($attrs['expression']) !== '') {
            $expression = trim(ltrim(rtrim(trim($attrs['expression']), ')'), '('));
            if (preg_match('/\A(.+?)\s+as\s+\$(\w+)(?:\s*=>\s*\$(\w+))?\z/is', $expression, $m) !== 1) {
                throw new V10ConvertException('{foreach} 表达式写法不支持：' . $expression);
            }
            $list = $this->expr(ThinkVarCompiler::autoBuildVar(trim($m[1])));
            if (isset($m[3])) {
                return ['{% for ' . self::loopVar($m[2]) . ', ' . self::loopVar($m[3]) . ' in v10_iter(' . $list . ') %}', '{% endfor %}', 'for'];
            }

            return ['{% for ' . self::loopVar($m[2]) . ' in v10_iter(' . $list . ') %}', '{% endfor %}', 'for'];
        }
        $key    = isset($attrs['key']) && $attrs['key'] !== '' ? $attrs['key'] : $defaultKey;
        $item   = isset($attrs['id'])  && $attrs['id']  !== '' ? $attrs['id'] : ($attrs['item'] ?? $defaultItem);
        $list   = $this->expr(ThinkVarCompiler::autoBuildVar((string) ($attrs['name'] ?? '')));
        $offset = isset($attrs['offset']) && $attrs['offset'] !== '' && is_numeric($attrs['offset']) ? (int) $attrs['offset'] : 0;
        $length = isset($attrs['length']) && $attrs['length'] !== '' && is_numeric($attrs['length']) ? (int) $attrs['length'] : null;
        $seq    = ($offset !== 0 || $length !== null)
            ? 'v10_slice(' . $list . ', ' . $offset . ', ' . ($length === null ? 'null' : $length) . ')'
            : 'v10_iter(' . $list . ')';
        $open = '{% for ' . self::loopVar($key) . ', ' . self::loopVar($item) . ' in ' . $seq . ' %}';
        if (isset($attrs['index'])) {
            if (isset($attrs['mod']) && is_numeric($attrs['mod']) && (int) $attrs['mod'] !== 0) {
                $open .= '{% set mod = (loop.index0 % ' . (int) $attrs['mod'] . ') %}';
            }
            $open .= '{% set ' . self::loopVar($attrs['index']) . ' = loop.index %}';
        }
        $empty = (string) ($attrs['empty'] ?? '');

        return [$open, ($empty !== '' ? '{% else %}' . self::escapeText($empty) : '') . '{% endfor %}', 'for'];
    }

    /**
     * `{for}`：`for($name=start; $name cmp end; $name+=step)`。
     *
     * @param array<string, string> $attrs
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function forTag(array $attrs, int|string $start, int|string $end, int|string $step, string $comparison, string $name): array
    {
        $value = function (string $key, int|string $default) use ($attrs): string {
            if (!isset($attrs[$key]) || trim($attrs[$key]) === '') {
                return is_int($default) ? (string) $default : PhpExpressionTranslator::literal($default);
            }
            $v = trim($attrs[$key]);
            if (in_array(substr($v, 0, 1), ['$', ':'], true)) {
                return $this->expr(ThinkVarCompiler::autoBuildVar($v));
            }

            return is_numeric($v) ? $v : PhpExpressionTranslator::literal($v);
        };
        $cmp = strtolower(trim($attrs['comparison'] ?? $comparison));
        ThinkVarCompiler::comparisonOperator($cmp);
        $var = self::loopVar(trim($attrs['name'] ?? $name));

        return ['{% for ' . $var . ' in v10_for_range(' . $value('start', $start) . ', ' . $value('end', $end) . ', ' . $value('step', $step) . ', ' . PhpExpressionTranslator::literal($cmp) . ') %}', '{% endfor %}', 'for'];
    }

    /**
     * maccms 标签库（`Maccms.php`）：列表标签取数后同 volist 循环；`foreach`/`for` 同 Cx。
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function convertMaccms(string $tag, string $raw): array
    {
        $attrs = self::parseAttr($raw);
        if ($tag === 'foreach') {
            return $this->foreachTag($attrs, 'key', 'vo');
        }
        if ($tag === 'for') {
            // ：照 v10 `Maccms::tagFor()` 用 `empty()` 判缺省——`"0"`、`""` 都取缺省值（start 1、end 5、comparison elt、step 1、name i），
            // 再交给 Cx `{for}`。
            foreach (['start' => '1', 'end' => '5', 'comparison' => 'elt', 'step' => '1', 'name' => 'i'] as $key => $default) {
                if (empty($attrs[$key])) {
                    $attrs[$key] = $default;
                }
            }

            return $this->forTag($attrs, 1, 5, 1, 'elt', 'i');
        }

        $id  = isset($attrs['id'])  && $attrs['id']  !== '' ? $attrs['id'] : 'vo';
        $key = isset($attrs['key']) && $attrs['key'] !== '' ? $attrs['key'] : 'key';
        // 取数参数：属性值是 PHP 单引号字符串的片段（`Maccms.php` 用 `'` . json_encode($tag) . `'` 拼进代码），
        // 模板里写 `type="'.$vo['type_id'].'"` 就是字符串拼接——照这个语义翻译。
        $params = [];
        foreach ($attrs as $k => $v) {
            if (in_array($k, ['id', 'key', 'offset', 'length', 'mod', 'empty'], true)) {
                continue;
            }
            $params[] = PhpExpressionTranslator::literal((string) $k) . ': ' . $this->attrValue($v);
        }
        $set = '{% set __LIST__ = v10_list(' . PhpExpressionTranslator::literal($tag) . ', {' . implode(', ', $params) . '}) %}';
        if (($attrs['paging'] ?? '') === 'yes') {
            $set .= '{% set __PAGING__ = __LIST__.paging %}';
        }
        // ：ThinkPHP 5 的 `{volist name="__LIST__['list']"}` 编译成 `$__LIST__ = $__LIST__['list'];`（有 offset/length
        // 时是 `array_slice()` 后的结果）再循环，标签结束后 `$__LIST__` 就是这一页的数据行。v10 默认模板 `comment/ajax.html`
        // 靠这一点：空的 `{maccms:comment}{/maccms:comment}` 只取数，紧接着 `{maccms:foreach name="__LIST__"}` 逐条输出。
        $offset = isset($attrs['offset']) && $attrs['offset'] !== '' && is_numeric($attrs['offset']) ? (int) $attrs['offset'] : 0;
        $length = isset($attrs['length']) && $attrs['length'] !== '' && is_numeric($attrs['length']) ? (int) $attrs['length'] : null;
        $set .= ($offset !== 0 || $length !== null)
            ? '{% set __LIST__ = v10_slice(__LIST__.list, ' . $offset . ', ' . ($length === null ? 'null' : $length) . ') %}'
            : '{% set __LIST__ = __LIST__.list %}';
        [$open, $close] = $this->volist('', $id, $key, array_diff_key($attrs, ['offset' => true, 'length' => true]), '__LIST__');

        return [$set . $open, $close, 'for'];
    }

    private function attrValue(string $value): string
    {
        if (str_contains($value, "'.") || str_contains($value, ".'")) {
            return $this->expr("'" . $value . "'");
        }

        return PhpExpressionTranslator::literal($value);
    }

    /**
     * `TagLib::parseAttr()`：`name="value"` 全部取出；一个都没有、且标签允许表达式时，整段当表达式；别名写进 `type`。
     *
     * @return array<string, string>
     */
    private function tagAttrs(string $raw, string $name, string $canonical): array
    {
        $attrs = self::parseAttr($raw);
        if ($attrs === [] && in_array($canonical, self::EXPRESSION_TAGS, true)) {
            $attrs['expression'] = substr($raw, strlen('{' . $name), -1);
            if (isset(self::CX_SINGLE[$canonical])) {
                // 自闭合写法 `{elseif $a /}` 末尾的 `/` 不是表达式的一部分。
                $attrs['expression'] = rtrim(rtrim($attrs['expression']), '/');
            }
        }
        if ($canonical === 'compare' && $name !== 'compare') {
            $attrs['type'] = $name;
        }
        if ($canonical === 'range' && $name !== 'range') {
            $attrs['type'] = $name;
        }

        return $attrs;
    }

    /**
     * @return array<string, string>
     */
    public static function parseAttr(string $str): array
    {
        $result = [];
        if (preg_match_all('/\s+(?>(?P<name>[\w-]+)\s*)=(?>\s*)([\"\'])(?P<value>(?:(?!\2).)*)\2/is', $str, $m) > 0) {
            foreach ($m['name'] as $i => $n) {
                $result[$n] = $m['value'][$i];
            }
        }

        return $result;
    }

    private static function loopVar(string $name): string
    {
        $name = ltrim(trim($name), '$');
        if (preg_match('/\A[a-zA-Z_]\w*\z/', $name) !== 1) {
            throw new V10ConvertException('循环变量名不合法：' . $name);
        }
        $twig = PhpExpressionTranslator::variableName($name);
        if ($twig !== $name) {
            throw new V10ConvertException('循环变量名与 Twig 关键字冲突：' . $name);
        }

        return $name;
    }

    // ---------------------------------------------------------------- 资源路径

    /**
     * `{$maccms.path_tpl}images/a.png`、`{$maccms.path}template/<包>/asset/css/a.css` → `{{ asset('…') }}`：
     * v10 包根的静态目录在 v11 包里移到了 `asset/` 下，`asset/` 前缀本身去掉。
     */
    private function rewriteAssetPaths(string $content): string
    {
        $regex = '/\{\$maccms(?:\.path_tpl|\[\'path_tpl\'\])\}\/?([\w\-.\/]*)|\{\$maccms(?:\.path|\[\'path\'\])\}template\/[\w\-.]+\/([\w\-.\/]*)/';

        return (string) preg_replace_callback($regex, function (array $m): string {
            $path = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            $path = ltrim($path, '/');
            if (str_starts_with($path, 'asset/')) {
                $path = substr($path, 6);
            } elseif ($path === 'asset') {
                $path = '';
            }
            $this->report->converted($this->relPath);

            return $this->placeholder('{{ asset(' . PhpExpressionTranslator::literal($path) . ') }}', '');
        }, $content);
    }

    // ---------------------------------------------------------------- 普通标签

    private function parseNormalTags(string $content): string
    {
        $regex = '/\{((?:[\$]{1,2}[a-wA-w_]|[\:\~][\$a-wA-w_]|[+]{2}[\$][a-wA-w_]|[-]{2}[\$][a-wA-w_]|\/[\*\/])(?>[^}]*))\}/is';

        return self::replaceWithOffsets($regex, $content, function (array $m) use ($content): string {
            $raw  = $m[0][0];
            $line = self::lineAt($content, (int) $m[0][1]);
            try {
                $twig = $this->normalTag(stripslashes($m[1][0]));
                if ($twig === null) {
                    return $raw;
                }
                $this->report->converted($this->relPath);

                return $this->placeholder($twig, $raw);
            } catch (V10ConvertException $ex) {
                $this->report->add($this->relPath, $line, ConvertReport::UNCONVERTED, $raw, $ex->getMessage() . '；已注释，请手改', ConvertReport::KIND_OTHER, $ex->guide());

                return $this->placeholder(self::comment('v10-unconverted', $raw), $raw);
            }
        });
    }

    /**
     * `Template::parseTag()` 普通标签的各分支；返回 null 表示原样保留（v10 未识别的标签）。
     */
    private function normalTag(string $str): ?string
    {
        $flag = substr($str, 0, 1);
        switch ($flag) {
            case '$':
                $pos = strpos($str, '?');
                if ($pos === false) {
                    return $this->echo(ThinkVarCompiler::parseVarFunction(ThinkVarCompiler::parseVar($str)));
                }

                return $this->ternaryTag($str, $pos);
            case ':':
                return $this->echo(ThinkVarCompiler::parseVar(substr($str, 1)));
            case '~':
                $php    = ThinkVarCompiler::parseVar(substr($str, 1));
                $assign = $this->translator->translateAssignment($php);
                if ($assign !== null) {
                    return '{% set ' . $assign[0] . ' = ' . $assign[1] . ' %}';
                }

                return '{% do ' . $this->expr($php) . ' %}';
            case '+':
            case '-':
                throw new V10ConvertException('不支持 ++/-- 输出');
            case '/':
                $flag2 = substr($str, 1, 1);
                if ($flag2 === '/' || ($flag2 === '*' && str_ends_with(rtrim($str), '*/'))) {
                    return '';
                }

                return null;
        }

        return null;
    }

    /**
     * `{$name?…}` 的几种写法（`Template::parseTag()` `$` 分支带 `?` 的部分，逐行照抄语义）。
     */
    private function ternaryTag(string $str, int $pos): string
    {
        $array = preg_split('/([!=]={1,2}|(?<!-)[><]={0,1})/', substr($str, 0, $pos), 2, PREG_SPLIT_DELIM_CAPTURE) ?: [''];
        $name  = ThinkVarCompiler::parseVarFunction(ThinkVarCompiler::parseVar($array[0]));
        $rest  = ThinkVarCompiler::parseVar(trim(substr($str, $pos + 1)));
        $first = substr($rest, 0, 1);

        if (str_contains($name, ')')) {
            if (isset($array[1])) {
                $name .= $array[1] . ThinkVarCompiler::parseVar($array[2] ?? '');
            }

            return match ($first) {
                '?'     => $this->echo('(' . $name . ') ? ' . $name . ' : ' . substr($rest, 1)),
                '='     => '{% if ' . $this->expr($name) . ' %}' . $this->echo(substr($rest, 1)) . '{% endif %}',
                default => $this->echo($name . '?' . $rest),
            };
        }

        $express = isset($array[1]) ? $name . $array[1] . ThinkVarCompiler::parseVar($array[2] ?? '') : null;

        return match ($first) {
            '?'     => $this->echo(($express ?? 'isset(' . $name . ')') . '?' . $name . ':' . substr($rest, 1)),
            '='     => '{% if ' . $this->expr($express ?? '!empty(' . $name . ')') . ' %}' . $this->echo(substr($rest, 1)) . '{% endif %}',
            ':'     => $this->echo(($express ?? '!empty(' . $name . ')') . '?' . $name . $rest),
            default => $this->echo(($express ?? '!empty(' . $name . ')') . '?' . $rest),
        };
    }

    private function echo(string $php): string
    {
        $ast  = $this->translator->parse($php);
        $twig = $this->translator->emit($ast);

        return self::isRawOutput($ast) || self::isParamField($ast) ? '{{ (' . $twig . ')|raw }}' : '{{ ' . $twig . ' }}';
    }

    /**
     * ：整个输出就是 `$param.<键>` 时不再转义。`param` 是 v10 `mac_param_url()` 的结果，字符串键已经
     * `htmlspecialchars()` 过（{@see \app\common\service\template\v10compat\V10PageContext} 照做），v10 模板 `{$param.name}`
     * 原样输出；再加一层 Twig 转义，`Tom & Jerry` 会显示成 `Tom &amp; Jerry`。只认整个表达式恰好是这一个取值——掺了别的
     * 运算（拼接、函数）照常转义。
     *
     * @param array<int|string, mixed> $node
     */
    private static function isParamField(array $node): bool
    {
        return ($node[0] ?? null) === 'idx' && ($node[1] ?? null) === ['var', 'param'] && ($node[2][0] ?? null) === 'lit' && is_string($node[2][1] ?? null);
    }

    /**
     * 语法树里任一处取了正文类字段、或调用了产出 HTML 的函数，就整体不转义。
     *
     * @param array<int|string, mixed> $node
     */
    private static function isRawOutput(array $node): bool
    {
        if (isset($node[0]) && is_string($node[0])) {
            if ($node[0] === 'idx' && ($node[2][0] ?? null) === 'lit' && is_string($node[2][1]) && preg_match(self::RAW_FIELD_PATTERN, $node[2][1]) === 1) {
                return true;
            }
            if ($node[0] === 'call' && in_array(V10FunctionMap::twigName((string) $node[1]), self::RAW_FUNCTIONS, true)) {
                return true;
            }
        }
        foreach ($node as $child) {
            if (is_array($child) && self::isRawOutput($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP 表达式 → Twig。
     */
    private function expr(string $php): string
    {
        return $this->translator->translate($php);
    }

    /**
     * 两个已译好的 Twig 操作数按 PHP 比较运算符拼接。
     */
    private static function compare(string $left, string $op, string $right): string
    {
        return match ($op) {
            '==='   => '(' . $left . ' is same as(' . $right . '))',
            '!=='   => '(' . $left . ' is not same as(' . $right . '))',
            default => '(' . $left . ' ' . $op . ' ' . $right . ')',
        };
    }
}
