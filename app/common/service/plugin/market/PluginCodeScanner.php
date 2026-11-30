<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use RuntimeException;

/**
 * Token 扫描只作纵深防御；直接字符串拼接调用、编码混淆、反射与
 * call_user_func 等仍可绕过。真实安全边界是权限、超级管理员、确认与审计。
 */
final class PluginCodeScanner
{
    private const FUNCTIONS = ['shell_exec', 'exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'create_function'];

    public function scan(string $path, ?string $relativePath = null): void
    {
        $code = file_get_contents($path);
        if ($code === false) {
            throw new RuntimeException('无法读取 PHP 文件');
        }
        $tokens = [];
        $lines  = [];
        $line   = 1;
        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                $line = $token[2];
            }
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $tokens[] = $token;
                $lines[]  = $line;
            }
            $line += substr_count(is_array($token) ? $token[1] : $token, "\n");
        }
        $reportedPath = $relativePath ?? basename($path);
        foreach ($tokens as $index => $token) {
            $line = $lines[$index];
            if (!is_array($token)) {
                if ($token === '`') {
                    $this->reject($reportedPath, $line, '反引号执行');
                }
                $line += substr_count($token, "\n");
                continue;
            }
            $line = $token[2];
            $kind = $token[0];
            if ($kind === T_EVAL) {
                $this->reject($reportedPath, $line, 'eval');
            }
            if (in_array($kind, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true) && !$this->literalInclude($tokens, $index)) {
                $this->reject($reportedPath, $line, '动态包含');
            }
            if ($kind === T_VARIABLE && ($tokens[$index + 1] ?? null) === '(') {
                $this->reject($reportedPath, $line, '动态函数调用');
            }
            if (!in_array($kind, [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true) || ($tokens[$index + 1] ?? null) !== '(') {
                $line += substr_count($token[1], "\n");
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            if (in_array($name, self::FUNCTIONS, true)) {
                $this->reject($reportedPath, $line, $name);
            }
            $arguments = $this->arguments($tokens, $index + 1);
            if ($name === 'assert') {
                foreach ($arguments[0] ?? [] as $argumentToken) {
                    if (is_array($argumentToken) && in_array($argumentToken[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC], true)) {
                        $this->reject($reportedPath, $line, 'assert 字符串参数');
                    }
                    if ($argumentToken === '"') {
                        $this->reject($reportedPath, $line, 'assert 字符串参数');
                    }
                }
            }
            if ($name === 'unserialize' && !$this->hasAllowedClasses($arguments[1] ?? [])) {
                $this->reject($reportedPath, $line, 'unserialize 未限制 allowed_classes');
            }
        }
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function literalInclude(array $tokens, int $index): bool
    {
        $cursor        = $index + 1;
        $parenthesized = ($tokens[$cursor] ?? null) === '(';
        if ($parenthesized) {
            $cursor++;
        }
        $value = $tokens[$cursor] ?? null;
        if (!is_array($value) || $value[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return false;
        }
        $cursor++;
        if ($parenthesized) {
            if (($tokens[$cursor] ?? null) !== ')') {
                return false;
            }
            $cursor++;
        }
        return in_array($tokens[$cursor] ?? null, [';', ')', ','], true);
    }

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     * @return array<int, array<int, array{int, string, int}|string>>
     */
    private function arguments(array $tokens, int $start): array
    {
        $arguments = [[]];
        $depth     = 0;
        for ($cursor = $start + 1, $count = count($tokens); $cursor < $count; $cursor++) {
            $token = $tokens[$cursor];
            if ($token === ')' && $depth === 0) {
                break;
            }
            if ($token === ',' && $depth === 0) {
                $arguments[] = [];
                continue;
            }
            if (in_array($token, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($token, [')', ']', '}'], true)) {
                $depth--;
            }
            $arguments[count($arguments) - 1][] = $token;
        }
        return $arguments;
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function hasAllowedClasses(array $tokens): bool
    {
        $first = $tokens[0] ?? null;
        if ($first !== '[' && !(is_array($first) && $first[0] === T_ARRAY)) {
            return false;
        }
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($token === '[' || $token === '(') {
                $depth++;
            } elseif ($token === ']' || $token === ')') {
                $depth--;
            }
            if ($depth !== 1 || !is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || substr($token[1], 1, -1) !== 'allowed_classes') {
                continue;
            }
            $arrow = $tokens[$index + 1] ?? null;
            if (is_array($arrow) && $arrow[0] === T_DOUBLE_ARROW) {
                return true;
            }
        }
        return false;
    }

    private function reject(string $path, int $line, string $construct): never
    {
        throw new PluginCodeRejectedException($path, $line, $construct);
    }
}
