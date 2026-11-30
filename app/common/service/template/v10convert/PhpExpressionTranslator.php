<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

/**
 * PHP 表达式（ThinkPHP 编译后的形态，如 `$vo['vod_name']`、`mac_url_img($vo['vod_pic'])`）→ Twig 表达式。
 *
 * 用 `token_get_all()` 切记号，再用优先级爬升解析成小语法树，最后生成**全括号**的 Twig 表达式——不靠正则拼接，
 * 也不依赖 Twig 与 PHP 运算符优先级恰好一致。只支持模板里会出现的表达式子集：字面量、变量、下标与属性、函数调用
 * （{@see V10FunctionMap} 白名单）、一元/二元/三元运算、`??`、数组字面量、类型转换、`isset()`/`empty()`。
 * 赋值、`new`、闭包、静态调用、方法调用、变量函数等一律抛 {@see V10ConvertException}（进报告，不转换）。
 *
 * 语义对照：`==`/`!=`/`<`… 照搬（Twig 3 编译成 PHP 比较）；`===` → `is same as`；`.` → `~`；`!`/`&&`/`||` → `not`/`and`/`or`；
 * `isset()` → `v10_isset()`、`empty()` → `v10_empty()`（PHP 语义：`0`、`'0'` 也算空，Twig 的 `is empty` 不是）。
 */
final class PhpExpressionTranslator
{
    /** Twig 关键字：作变量名或属性名时要换写法。 */
    private const TWIG_RESERVED = ['true', 'false', 'null', 'none', 'and', 'or', 'not', 'in', 'is', 'matches', 'starts', 'ends', 'with', 'b-and', 'b-or', 'b-xor', 'same', 'as', 'defined', 'loop', '_self', '_context', '_charset'];

    /** 二元运算符 => [优先级, 右结合]（PHP 8 优先级，数字越大越紧）。 */
    private const BINARY = [
        'or' => [1, false], 'xor' => [2, false], 'and' => [3, false],
        '??' => [6, true],
        '||' => [7, false], '&&' => [8, false],
        '|'  => [9, false], '^' => [10, false], '&' => [11, false],
        '==' => [12, false], '!=' => [12, false], '===' => [12, false], '!==' => [12, false], '<>' => [12, false],
        '<'  => [13, false], '<=' => [13, false], '>' => [13, false], '>=' => [13, false],
        '.'  => [14, false],
        '+'  => [15, false], '-' => [15, false],
        '*'  => [16, false], '/' => [16, false], '%' => [16, false],
    ];

    private const TERNARY_PRECEDENCE = 5;

    private const UNARY_PRECEDENCE = 18;

    /** @var list<array{0: string, 1: string}> 记号：[类型, 文本]；类型为 token_name() 或单字符本身 */
    private array $tokens = [];

    private int $pos = 0;

    /**
     * 翻译一个表达式，返回 Twig 表达式文本。
     */
    public function translate(string $php): string
    {
        return $this->emit($this->parse($php));
    }

    /**
     * 解析表达式，返回语法树。
     *
     * @return array<int, mixed>
     */
    public function parse(string $php): array
    {
        $this->tokens = self::tokenize($php);
        $this->pos    = 0;
        if ($this->tokens === []) {
            throw new V10ConvertException('空表达式');
        }
        $node = $this->parseExpression(0);
        $rest = $this->peek();
        if ($rest !== null) {
            throw new V10ConvertException('无法解析的表达式（多余的「' . $rest[1] . '」）：' . $php);
        }

        return $node;
    }

    /**
     * 是否是「变量 = 表达式」形式（`{~$a = 1}`、`{assign}`），是则返回 [变量 Twig 名, 值 Twig 表达式]。
     *
     * @return array{0: string, 1: string}|null
     */
    public function translateAssignment(string $php): ?array
    {
        $tokens = self::tokenize($php);
        if (count($tokens) < 3 || $tokens[0][0] !== 'T_VARIABLE' || $tokens[1][1] !== '=') {
            return null;
        }
        $name = substr($tokens[0][1], 1);
        $rest = '';
        foreach (array_slice($tokens, 2) as $t) {
            $rest .= $t[1] . ' ';
        }

        return [self::variableName($name), $this->translate($rest)];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private static function tokenize(string $php): array
    {
        $raw = token_get_all('<?php ' . $php . ';');
        $out = [];
        foreach ($raw as $t) {
            if (is_array($t)) {
                $name = token_name($t[0]);
                if (in_array($name, ['T_OPEN_TAG', 'T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT'], true)) {
                    continue;
                }
                $out[] = [$name, $t[1]];
            } else {
                $out[] = [$t, $t];
            }
        }
        // 去掉为了让 token_get_all 收尾而补的分号（以及表达式自带的结尾分号）。
        while ($out !== [] && $out[count($out) - 1][1] === ';') {
            array_pop($out);
        }

        return $out;
    }

    /** @return array{0: string, 1: string}|null */
    private function peek(int $offset = 0): ?array
    {
        return $this->tokens[$this->pos + $offset] ?? null;
    }

    private function peekText(int $offset = 0): ?string
    {
        $t = $this->peek($offset);

        return $t === null ? null : strtolower($t[1]);
    }

    /** @return array{0: string, 1: string} */
    private function next(): array
    {
        $t = $this->tokens[$this->pos] ?? null;
        if ($t === null) {
            throw new V10ConvertException('表达式不完整');
        }
        $this->pos++;

        return $t;
    }

    private function expect(string $text): void
    {
        $t = $this->next();
        if ($t[1] !== $text) {
            throw new V10ConvertException('表达式缺少「' . $text . '」，遇到「' . $t[1] . '」');
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function parseExpression(int $minPrecedence): array
    {
        $left = $this->parseUnary();

        while (true) {
            $op = $this->peekText();
            if ($op === null) {
                break;
            }
            if ($op === '?') {
                if (self::TERNARY_PRECEDENCE < $minPrecedence) {
                    break;
                }
                $this->next();
                if ($this->peekText() === ':') {
                    $this->next();
                    $else = $this->parseExpression(self::TERNARY_PRECEDENCE + 1);
                    $left = ['tern', $left, null, $else];
                    continue;
                }
                $then = $this->parseExpression(0);
                $this->expect(':');
                $else = $this->parseExpression(self::TERNARY_PRECEDENCE + 1);
                $left = ['tern', $left, $then, $else];
                continue;
            }
            if (!isset(self::BINARY[$op])) {
                break;
            }
            [$prec, $right] = self::BINARY[$op];
            if ($prec < $minPrecedence) {
                break;
            }
            $this->next();
            $rhs  = $this->parseExpression($right ? $prec : $prec + 1);
            $left = ['bin', $op === '<>' ? '!=' : $op, $left, $rhs];
        }

        return $left;
    }

    /**
     * @return array<int, mixed>
     */
    private function parseUnary(): array
    {
        $t = $this->peek();
        if ($t === null) {
            throw new V10ConvertException('表达式不完整');
        }
        if ($t[1] === '!' || $t[1] === '-' || $t[1] === '+') {
            $this->next();

            return ['un', $t[1], $this->parseExpression(self::UNARY_PRECEDENCE)];
        }
        if ($t[1] === '@') {
            // 错误抑制符：Twig 非严格模式下未定义变量本来就是 null，直接忽略。
            $this->next();

            return $this->parseUnary();
        }
        $casts = ['T_INT_CAST' => 'intval', 'T_STRING_CAST' => 'strval', 'T_DOUBLE_CAST' => 'floatval', 'T_BOOL_CAST' => 'boolval', 'T_ARRAY_CAST' => 'array'];
        if (isset($casts[$t[0]])) {
            $this->next();

            return ['cast', $casts[$t[0]], $this->parseExpression(self::UNARY_PRECEDENCE)];
        }

        return $this->parsePostfix($this->parsePrimary());
    }

    /**
     * @param array<int, mixed> $node
     *
     * @return array<int, mixed>
     */
    private function parsePostfix(array $node): array
    {
        while (true) {
            $t = $this->peek();
            if ($t === null) {
                return $node;
            }
            if ($t[1] === '[') {
                $this->next();
                if ($this->peekText() === ']') {
                    throw new V10ConvertException('不支持 `[]` 追加写法');
                }
                $key = $this->parseExpression(0);
                $this->expect(']');
                $node = ['idx', $node, $key];
                continue;
            }
            if ($t[0] === 'T_OBJECT_OPERATOR' || $t[0] === 'T_NULLSAFE_OBJECT_OPERATOR') {
                $this->next();
                $name = $this->next();
                if ($name[0] !== 'T_STRING') {
                    throw new V10ConvertException('不支持动态属性名');
                }
                if ($this->peekText() === '(') {
                    throw new V10ConvertException('不支持对象方法调用：->' . $name[1] . '()');
                }
                $node = ['idx', $node, ['lit', $name[1]]];
                continue;
            }
            if ($t[0] === 'T_INC' || $t[0] === 'T_DEC') {
                throw new V10ConvertException('不支持自增自减');
            }
            if ($t[1] === '=' || str_ends_with($t[0], '_EQUAL') && !in_array($t[0], ['T_IS_EQUAL', 'T_IS_NOT_EQUAL', 'T_IS_IDENTICAL', 'T_IS_NOT_IDENTICAL', 'T_IS_SMALLER_OR_EQUAL', 'T_IS_GREATER_OR_EQUAL'], true)) {
                throw new V10ConvertException('表达式里不支持赋值');
            }

            return $node;
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function parsePrimary(): array
    {
        $t = $this->next();
        switch ($t[0]) {
            case 'T_VARIABLE':
                $name = substr($t[1], 1);
                if ($name === 'this') {
                    throw new V10ConvertException('不支持 $this');
                }

                return ['var', $name];
            case 'T_LNUMBER':
                return ['lit', (int) $t[1]];
            case 'T_DNUMBER':
                return ['lit', (float) $t[1]];
            case 'T_CONSTANT_ENCAPSED_STRING':
                return ['lit', self::unquote($t[1])];
            case 'T_ARRAY':
                $this->expect('(');

                return $this->parseArrayLiteral(')');
            case 'T_ISSET':
                $this->expect('(');
                $args = $this->parseArguments();

                return ['isset', $args];
            case 'T_EMPTY':
                $this->expect('(');
                $args = $this->parseArguments();
                if (count($args) !== 1) {
                    throw new V10ConvertException('empty() 只能有一个参数');
                }

                return ['empty', $args[0]];
            case 'T_STRING':
            case 'T_NAME_FULLY_QUALIFIED':
                return $this->parseName($t[1]);
            case 'T_VARIABLE_VARIABLE':
            case 'T_NEW':
            case 'T_FUNCTION':
            case 'T_FN':
            case 'T_STATIC':
            case 'T_INCLUDE':
            case 'T_INCLUDE_ONCE':
            case 'T_REQUIRE':
            case 'T_REQUIRE_ONCE':
            case 'T_EVAL':
            case 'T_EXIT':
            case 'T_PRINT':
            case 'T_ECHO':
            case 'T_LIST':
                throw new V10ConvertException('不支持的语法：' . $t[1]);
        }
        if ($t[1] === '(') {
            $inner = $this->parseExpression(0);
            $this->expect(')');

            return $inner;
        }
        if ($t[1] === '[') {
            return $this->parseArrayLiteral(']');
        }
        if ($t[1] === '"') {
            return $this->parseInterpolated();
        }
        if ($t[1] === '`') {
            throw new V10ConvertException('不支持反引号命令执行');
        }
        if ($t[1] === '$') {
            throw new V10ConvertException('不支持可变变量');
        }

        throw new V10ConvertException('无法解析的记号「' . $t[1] . '」');
    }

    /**
     * @return array<int, mixed>
     */
    private function parseName(string $name): array
    {
        $lower = strtolower(ltrim($name, '\\'));
        if ($this->peekText() === '(') {
            $this->next();
            $args = $this->parseArguments();

            return ['call', $lower, $args];
        }
        if ($this->peek() !== null && $this->peek()[0] === 'T_DOUBLE_COLON') {
            throw new V10ConvertException('不支持静态调用：' . $name . '::');
        }
        if ($lower === 'true' || $lower === 'false') {
            return ['lit', $lower === 'true'];
        }
        if ($lower === 'null') {
            return ['lit', null];
        }
        if (array_key_exists($name, V10FunctionMap::CONSTANTS)) {
            return ['lit', V10FunctionMap::CONSTANTS[$name]];
        }
        if (isset(V10FunctionMap::V10_CONSTANTS[$name])) {
            return ['var', V10FunctionMap::V10_CONSTANTS[$name]];
        }

        throw new V10ConvertException('不支持的常量：' . $name);
    }

    /**
     * 解析到右括号为止的参数列表（左括号已消费）。
     *
     * @return list<array<int, mixed>>
     */
    private function parseArguments(): array
    {
        $args = [];
        if ($this->peekText() === ')') {
            $this->next();

            return $args;
        }
        while (true) {
            if ($this->peek() !== null && $this->peek()[0] === 'T_ELLIPSIS') {
                throw new V10ConvertException('不支持参数展开');
            }
            $args[] = $this->parseExpression(0);
            $t      = $this->next();
            if ($t[1] === ')') {
                return $args;
            }
            if ($t[1] !== ',') {
                throw new V10ConvertException('参数列表里遇到「' . $t[1] . '」');
            }
            if ($this->peekText() === ')') {
                $this->next();

                return $args;
            }
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function parseArrayLiteral(string $close): array
    {
        $items = [];
        if ($this->peekText() === $close) {
            $this->next();

            return ['arr', $items];
        }
        while (true) {
            $value = $this->parseExpression(0);
            $key   = null;
            if ($this->peek() !== null && $this->peek()[0] === 'T_DOUBLE_ARROW') {
                $this->next();
                $key   = $value;
                $value = $this->parseExpression(0);
            }
            $items[] = [$key, $value];
            $t       = $this->next();
            if ($t[1] === $close) {
                return ['arr', $items];
            }
            if ($t[1] !== ',') {
                throw new V10ConvertException('数组字面量里遇到「' . $t[1] . '」');
            }
            if ($this->peekText() === $close) {
                $this->next();

                return ['arr', $items];
            }
        }
    }

    /**
     * 双引号字符串里的变量插值（`"a{$b}c"`、`"a$b"`），拼成 `~` 连接。
     *
     * @return array<int, mixed>
     */
    private function parseInterpolated(): array
    {
        $parts = [];
        while (true) {
            $t = $this->next();
            if ($t[1] === '"') {
                break;
            }
            if ($t[0] === 'T_ENCAPSED_AND_WHITESPACE') {
                $parts[] = ['lit', stripcslashes(str_replace('\\$', '$', $t[1]))];
                continue;
            }
            if ($t[0] === 'T_VARIABLE') {
                $node = ['var', substr($t[1], 1)];
                if ($this->peekText() === '[') {
                    $this->next();
                    $k = $this->next();
                    $this->expect(']');
                    $node = ['idx', $node, ['lit', $k[0] === 'T_NUM_STRING' ? (int) $k[1] : $k[1]]];
                }
                $parts[] = $node;
                continue;
            }
            if ($t[0] === 'T_CURLY_OPEN') {
                $parts[] = $this->parseExpression(0);
                $this->expect('}');
                continue;
            }

            throw new V10ConvertException('不支持的字符串插值写法');
        }
        if ($parts === []) {
            return ['lit', ''];
        }
        $node = array_shift($parts);
        foreach ($parts as $p) {
            $node = ['bin', '.', $node, $p];
        }

        return $node;
    }

    private static function unquote(string $literal): string
    {
        $q    = $literal[0];
        $body = substr($literal, 1, -1);
        if ($q === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
        }

        return stripcslashes(str_replace('\\$', '$', $body));
    }

    /**
     * 语法树 → Twig 表达式。
     *
     * @param array<int, mixed> $node
     */
    public function emit(array $node): string
    {
        switch ($node[0]) {
            case 'lit':
                return self::literal($node[1]);
            case 'var':
                return self::variableName((string) $node[1]);
            case 'idx':
                return $this->emitIndex($node);
            case 'un':
                $inner = $this->emit($node[2]);

                return $node[1] === '!' ? '(not ' . $inner . ')' : '(' . $node[1] . $inner . ')';
            case 'cast':
                if ($node[1] === 'array') {
                    return 'v10_to_array(' . $this->emit($node[2]) . ')';
                }

                return 'php_' . $node[1] . '(' . $this->emit($node[2]) . ')';
            case 'bin':
                return $this->emitBinary((string) $node[1], $node[2], $node[3]);
            case 'tern':
                $cond = $this->emit($node[1]);
                $else = $this->emit($node[3]);
                if ($node[2] === null) {
                    return '(' . $cond . ' ?: ' . $else . ')';
                }

                return '(' . $cond . ' ? ' . $this->emit($node[2]) . ' : ' . $else . ')';
            case 'arr':
                return $this->emitArray($node[1]);
            case 'isset':
                return 'v10_isset(' . implode(', ', array_map(fn (array $a): string => $this->emit($a), $node[1])) . ')';
            case 'empty':
                return 'v10_empty(' . $this->emit($node[1]) . ')';
            case 'call':
                return $this->emitCall((string) $node[1], $node[2]);
        }

        throw new V10ConvertException('内部错误：未知语法节点');
    }

    /**
     * @param array<int, mixed> $node
     */
    private function emitIndex(array $node): string
    {
        $base = $this->emit($node[1]);
        $key  = $node[2];
        if ($key[0] === 'lit' && is_string($key[1]) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $key[1]) === 1 && !in_array(strtolower($key[1]), self::TWIG_RESERVED, true)) {
            return $base . '.' . $key[1];
        }

        return $base . '[' . $this->emit($key) . ']';
    }

    /**
     * @param array<int, mixed> $l
     * @param array<int, mixed> $r
     */
    private function emitBinary(string $op, array $l, array $r): string
    {
        $a = $this->emit($l);
        $b = $this->emit($r);

        return match ($op) {
            '==='       => '(' . $a . ' is same as(' . $b . '))',
            '!=='       => '(' . $a . ' is not same as(' . $b . '))',
            '&&', 'and' => '(' . $a . ' and ' . $b . ')',
            '||', 'or'  => '(' . $a . ' or ' . $b . ')',
            'xor'       => '(' . $a . ' b-xor ' . $b . ')',
            '.'         => '(' . $a . ' ~ ' . $b . ')',
            '|'         => '(' . $a . ' b-or ' . $b . ')',
            '&'         => '(' . $a . ' b-and ' . $b . ')',
            '^'         => '(' . $a . ' b-xor ' . $b . ')',
            default     => '(' . $a . ' ' . $op . ' ' . $b . ')',
        };
    }

    /**
     * @param list<array{0: array<int, mixed>|null, 1: array<int, mixed>}> $items
     */
    private function emitArray(array $items): string
    {
        $hasKey = false;
        foreach ($items as $item) {
            if ($item[0] !== null) {
                $hasKey = true;
                break;
            }
        }
        if (!$hasKey) {
            return '[' . implode(', ', array_map(fn (array $i): string => $this->emit($i[1]), $items)) . ']';
        }
        $parts = [];
        $auto  = 0;
        foreach ($items as $item) {
            if ($item[0] === null) {
                $key = self::literal($auto++);
            } elseif ($item[0][0] === 'lit') {
                $key = self::literal($item[0][1]);
                if (is_int($item[0][1])) {
                    $auto = $item[0][1] + 1;
                }
            } else {
                $key = '(' . $this->emit($item[0]) . ')';
            }
            $parts[] = $key . ': ' . $this->emit($item[1]);
        }

        return '{' . implode(', ', $parts) . '}';
    }

    /**
     * @param list<array<int, mixed>> $args
     */
    private function emitCall(string $name, array $args): string
    {
        $twig = V10FunctionMap::twigName($name);
        if ($twig === null) {
            throw V10ConvertException::forbiddenFunction($name);
        }

        return $twig . '(' . implode(', ', array_map(fn (array $a): string => $this->emit($a), $args)) . ')';
    }

    public static function literal(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if ($value === true) {
            return 'true';
        }
        if ($value === false) {
            return 'false';
        }
        if (is_int($value)) {
            return $value < 0 ? '(' . $value . ')' : (string) $value;
        }
        if (is_float($value)) {
            $s = var_export($value, true);

            return $value < 0 ? '(' . $s . ')' : $s;
        }

        // Twig 单引号字符串会过 stripcslashes()，所以反斜杠与单引号都要转义。
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value) . "'";
    }

    public static function variableName(string $name): string
    {
        if (in_array(strtolower($name), self::TWIG_RESERVED, true)) {
            return '_context[' . self::literal($name) . ']';
        }

        return $name;
    }
}
