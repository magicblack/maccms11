<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

/**
 * ThinkPHP 5.0 模板引擎里「模板写法 → PHP 表达式」那一层的逐行照抄（maccms10 `thinkphp/library/think/Template.php`
 * `parseVar()`/`parseVarFunction()`，`template/TagLib.php` `parseCondition()`/`autoBuildVar()`）。
 *
 * 先照 v10 的规则得到 PHP 表达式，再交给 {@see PhpExpressionTranslator} 译成 Twig：两层分开，v10 的怪癖（比如条件里
 * 第一个 `:` 之前的内容被丢掉、`|` 一律当过滤器分隔）原样保留，不在翻译层另行「修正」。
 */
final class ThinkVarCompiler
{
    /** `TagLib::$comparison`（带两侧空格、不区分大小写）。 */
    private const COMPARISON = [' nheq ' => ' !== ', ' heq ' => ' === ', ' neq ' => ' != ', ' eq ' => ' == ', ' egt ' => ' >= ', ' gt ' => ' > ', ' elt ' => ' <= ', ' lt ' => ' < '];

    private function __construct()
    {
    }

    /**
     * `Template::parseVar()`：`$a.b.c` → `$a['b']['c']`，`$a:b` → `$a->b`；`$Think.*`、`$Request.*` 换成兼容层变量。
     */
    public static function parseVar(string $varStr): string
    {
        $varStr = trim($varStr);
        if (preg_match_all('/\$[a-zA-Z_](?>\w*)(?:[:\.][0-9a-zA-Z_](?>\w*))+/', $varStr, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return $varStr;
        }
        $list = $matches[0];
        while ($list !== []) {
            [$text, $offset] = array_pop($list);
            if (str_contains($text, '.')) {
                $vars  = explode('.', $text);
                $first = array_shift($vars);
                if ($first === '$Think') {
                    $parse = self::thinkVar($vars, $text);
                } elseif ($first === '$Request') {
                    $method = strtolower((string) array_shift($vars));
                    $parse  = self::requestVar($method, $vars, $text);
                } else {
                    $parse = $first . "['" . implode("']['", $vars) . "']";
                }
            } else {
                $parse = str_replace(':', '->', $text);
            }
            $varStr = substr_replace($varStr, $parse, (int) $offset, strlen($text));
        }

        return $varStr;
    }

    /**
     * `Template::parseVarFunction()`：`$x|f1|f2=a,b` → `f2(f1($x),a,b)`；参数里有 `###` 时放到 `###` 处；`default` 特殊处理。
     */
    public static function parseVarFunction(string $varStr): string
    {
        // v10：`false == strpos($varStr, '|')`——`|` 在第 0 位同样视为没有过滤器。
        $pos = strpos($varStr, '|');
        if ($pos === false || $pos === 0) {
            return $varStr;
        }
        $parts = explode('|', $varStr);
        $name  = (string) array_shift($parts);
        foreach ($parts as $part) {
            $args = explode('=', $part, 2);
            $fun  = trim($args[0]);
            if ($fun === 'default') {
                $default = $args[1] ?? '';
                $name    = !str_contains($name, '(')
                    ? '(isset(' . $name . ') && (' . $name . " !== '')?" . $name . ':' . $default . ')'
                    : '(' . $name . ' ?: ' . $default . ')';
                continue;
            }
            if (isset($args[1])) {
                $name = str_contains($args[1], '###')
                    ? $fun . '(' . str_replace('###', $name, $args[1]) . ')'
                    : $fun . '(' . $name . ',' . $args[1] . ')';
            } elseif ($args[0] !== '') {
                $name = $fun . '(' . $name . ')';
            }
        }

        return $name;
    }

    /**
     * `TagLib::parseCondition()`：条件里第一个 `:`（位置 > 0）之前的内容丢掉（v10 怪癖照抄），比较运算符单词换成符号，再 parseVar。
     */
    public static function parseCondition(string $condition): string
    {
        $colon = strpos($condition, ':');
        if ($colon !== false && $colon > 0) {
            $condition = ' ' . substr($condition, $colon + 1);
        }
        $condition = str_ireplace(array_keys(self::COMPARISON), array_values(self::COMPARISON), $condition);

        return self::parseVar($condition);
    }

    /**
     * `TagLib::autoBuildVar()`：`:func()` 去冒号当函数调用；字母开头补 `$`；再 parseVar + parseVarFunction。
     */
    public static function autoBuildVar(string $name): string
    {
        $flag = substr($name, 0, 1);
        if ($flag === ':') {
            $name = substr($name, 1);
        } elseif ($flag !== '$' && preg_match('/[a-zA-Z_]/', $flag) === 1) {
            if (isset(V10FunctionMap::V10_CONSTANTS[$name])) {
                return $name;
            }
            $name = '$' . $name;
        }

        return self::parseVarFunction(self::parseVar($name));
    }

    /**
     * 比较类型单词 → PHP 运算符（`tagCompare()` 里的 `parseCondition(' ' . $type . ' ')`）。
     */
    public static function comparisonOperator(string $type): string
    {
        $type = strtolower($type);
        $type = match ($type) {
            'equal'    => 'eq',
            'notequal' => 'neq',
            default    => $type,
        };

        return trim(self::COMPARISON[' ' . $type . ' '] ?? throw new V10ConvertException('未知的比较类型：' . $type));
    }

    /**
     * @param list<string> $vars
     */
    private static function thinkVar(array $vars, string $text): string
    {
        $type  = strtoupper(trim((string) array_shift($vars)));
        $param = implode('.', $vars);

        return match ($type) {
            'GET'    => "\$_GET['" . $param . "']",
            'SERVER' => "\$_SERVER['" . strtoupper($param) . "']",
            'NOW'    => "date('Y-m-d g:i a',time())",
            'CONST'  => isset(V10FunctionMap::V10_CONSTANTS[$param]) ? $param : throw new V10ConvertException('不支持的常量：' . $text),
            'CONFIG' => "config('" . $param . "')",
            'LANG'   => "lang('" . $param . "')",
            default  => throw new V10ConvertException('不支持的特殊变量：' . $text),
        };
    }

    /**
     * @param list<string> $vars
     */
    private static function requestVar(string $method, array $vars, string $text): string
    {
        $param = implode('.', $vars);
        if (in_array($method, ['param', 'get', 'route'], true)) {
            return $param === '' ? '$_GET' : "\$_GET['" . $param . "']";
        }
        if ($method === 'server') {
            return "\$_SERVER['" . strtoupper($param) . "']";
        }

        throw new V10ConvertException('不支持的请求变量：' . $text);
    }
}
