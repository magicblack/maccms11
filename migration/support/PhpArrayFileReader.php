<?php

declare(strict_types=1);

namespace migration\support;

/**
 * 安全解析 v10 `application/extra/{vodplayer,vodserver,voddowner}.php`
 * （`var_export()` 生成的 `<?php return array(...);`）——阶段 2E1 计划「做法」
 * 第 2 条：**禁止 `include`/`require`/`eval` v10 文件**。用 `token_get_all()`
 * 对文件的全部 token 做白名单校验，只接受 `var_export` 数组字面量语法允许出现
 * 的 token（`<?php`、`return`、`array`、`(`、`)`、`[`、`]`、`=>`、`,`、`;`、
 * 字符串、整数、浮点、`true`/`false`/`null`、空白、注释、`?>`），出现任何其它
 * token（函数调用、变量、常量、`include` 等）一律拒绝整个文件——白名单校验
 * 在结构解析之前整体做一遍，即使恶意 token 出现在数组值的位置也不会被
 * "解析到那一步才发现"，从源头上保证文件里的代码不会被执行。
 */
final class PhpArrayFileReader
{
    /**
     * 除字面量值 token 外，允许出现的单字符 token（`token_get_all()` 对这些
     * 符号返回的不是 `[id, text, line]` 数组，而是原始字符串本身）。
     *
     * @var array<int, string>
     */
    private const ALLOWED_LITERAL_CHARS = ['(', ')', '[', ']', ',', ';'];

    /**
     * `T_STRING` 只在词法值恰好是这三个关键字（大小写不敏感）之一时才允许——
     * PHP 8 的分词器把 `true`/`false`/`null` 与任意裸词函数名（如 `system`）
     * 统一识别成 `T_STRING`，必须在这里按值区分，不能整体放行 `T_STRING`。
     *
     * @var array<int, string>
     */
    private const ALLOWED_STRING_KEYWORDS = ['true', 'false', 'null'];

    /**
     * 独立审核 P2-1：`read()`/`parse()` 此前对文件体积、数组嵌套深度均无上限——
     * 一份构造出的超大文件（如几百 MB）或极深嵌套（如十万层 `[[[[...]]]]`）
     * 会在 `token_get_all()`/递归下降解析阶段把内存耗尽或栈耗尽，以未捕获的
     * 致命错误（而不是 `UnsafePhpArrayFileException`）崩溃，调用方
     * （`migration\step\{PlayerStep,PlayServerStep,DownloaderStep}`）的
     * `try/catch(UnsafePhpArrayFileException)` 完全接不住。真实 v10
     * `application/extra/*.php` 是几十到几百条目的扁平二维数组，2MB/32 层都
     * 远超正常用量，超限一律当作"这份文件不可信"处理，走同一条
     * `v10_config_file_unsafe` 报告路径。
     */
    private const MAX_FILE_BYTES = 2 * 1024 * 1024; // 2MB

    private const MAX_ARRAY_DEPTH = 32;

    /**
     * @return array<array-key, mixed>
     */
    public static function read(string $path): array
    {
        // 先看文件大小再读，超限直接拒绝——避免对着一份几百 MB 的文件先
        // 完整 file_get_contents() 进内存，白白多占一次内存峰值。
        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_FILE_BYTES) {
            throw new UnsafePhpArrayFileException(sprintf('文件体积超过上限 %d 字节（实际 %d 字节）', self::MAX_FILE_BYTES, $size));
        }

        $code = @file_get_contents($path);
        if ($code === false) {
            throw new \RuntimeException("无法读取文件：{$path}");
        }

        return self::parse($code);
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function parse(string $code): array
    {
        // 直接调用 parse()（不经过 read()）时的第二道体积检查——两个入口都要
        // 挡住，不能只挡 read() 那一条路径。
        if (strlen($code) > self::MAX_FILE_BYTES) {
            throw new UnsafePhpArrayFileException(sprintf('文件体积超过上限 %d 字节（实际 %d 字节）', self::MAX_FILE_BYTES, strlen($code)));
        }

        $tokens = self::tokenize($code);

        $pos = 0;
        self::consume($tokens, $pos, \T_OPEN_TAG);
        self::consume($tokens, $pos, \T_RETURN);
        $value = self::parseValue($tokens, $pos, 0);
        self::consume($tokens, $pos, ';');

        // 结尾允许一个可选的 PHP 闭合标签（`var_export` 产物通常不带，但计划的
        // token 白名单里明确列了它，容许存在）；除此以外必须再没有任何 token。
        // 注：此处故意不在注释里写出该标签的字面文本——单行注释遇到它会提前
        // 结束（这条正是 PHP 的经典坑，之前就是因为在别处的注释里写了这串
        // 字面文本导致本文件解析报语法错误）。
        if (isset($tokens[$pos]) && $tokens[$pos]['type'] === \T_CLOSE_TAG) {
            ++$pos;
        }
        if (isset($tokens[$pos])) {
            throw new UnsafePhpArrayFileException('return 语句结束后还有多余内容');
        }

        if (!is_array($value)) {
            throw new UnsafePhpArrayFileException('顶层返回值不是数组');
        }

        return $value;
    }

    /**
     * 第一遍：整体做 token 白名单校验（不接受任何白名单以外的 token），
     * 同时丢弃空白/注释；第二遍才由 parseValue()/parseArrayBody() 递归下降
     * 解析结构。两遍分开保证"结构还没解析到的位置也已经校验过"，不存在
     * "恶意 token 藏在还没解析到的分支里侥幸放过"的死角。
     *
     * @return array<int, array{type: int|string, text: string}>
     */
    private static function tokenize(string $code): array
    {
        $result = [];

        foreach (token_get_all($code) as $token) {
            if (is_string($token)) {
                if (!in_array($token, self::ALLOWED_LITERAL_CHARS, true)) {
                    throw new UnsafePhpArrayFileException("含不允许的符号：{$token}");
                }

                $result[] = ['type' => $token, 'text' => $token];

                continue;
            }

            [$id, $text] = $token;

            if ($id === \T_WHITESPACE || $id === \T_COMMENT || $id === \T_DOC_COMMENT) {
                continue;
            }

            if ($id === \T_STRING) {
                if (!in_array(strtolower($text), self::ALLOWED_STRING_KEYWORDS, true)) {
                    throw new UnsafePhpArrayFileException("含不允许的标识符：{$text}");
                }

                $result[] = ['type' => $id, 'text' => $text];

                continue;
            }

            $allowed = [
                \T_OPEN_TAG, \T_CLOSE_TAG, \T_RETURN, \T_ARRAY, \T_DOUBLE_ARROW,
                \T_CONSTANT_ENCAPSED_STRING, \T_LNUMBER, \T_DNUMBER,
            ];

            if (!in_array($id, $allowed, true)) {
                throw new UnsafePhpArrayFileException('含不允许的 token：' . token_name($id) . ' (' . $text . ')');
            }

            $result[] = ['type' => $id, 'text' => $text];
        }

        return $result;
    }

    /**
     * @param array<int, array{type: int|string, text: string}> $tokens
     */
    private static function parseValue(array $tokens, int &$pos, int $depth): mixed
    {
        $token = $tokens[$pos] ?? null;
        if ($token === null) {
            throw new UnsafePhpArrayFileException('文件在预期还有内容的位置意外结束');
        }

        if ($token['type'] === \T_ARRAY) {
            ++$pos;
            self::consume($tokens, $pos, '(');

            return self::parseArrayBody($tokens, $pos, ')', $depth + 1);
        }

        if ($token['type'] === '[') {
            ++$pos;

            return self::parseArrayBody($tokens, $pos, ']', $depth + 1);
        }

        if ($token['type'] === \T_CONSTANT_ENCAPSED_STRING) {
            ++$pos;

            return self::decodeStringLiteral($token['text']);
        }

        if ($token['type'] === \T_LNUMBER) {
            ++$pos;

            return (int) $token['text'];
        }

        if ($token['type'] === \T_DNUMBER) {
            ++$pos;

            return (float) $token['text'];
        }

        if ($token['type'] === \T_STRING) {
            ++$pos;

            return match (strtolower($token['text'])) {
                'true'  => true,
                'false' => false,
                'null'  => null,
                default => throw new UnsafePhpArrayFileException("含不允许的标识符：{$token['text']}"),
            };
        }

        throw new UnsafePhpArrayFileException('无法识别的值（token：' . (is_string($token['type']) ? $token['type'] : token_name($token['type'])) . '）');
    }

    /**
     * @param array<int, array{type: int|string, text: string}> $tokens
     *
     * @return array<array-key, mixed>
     */
    private static function parseArrayBody(array $tokens, int &$pos, string $closer, int $depth): array
    {
        if ($depth > self::MAX_ARRAY_DEPTH) {
            throw new UnsafePhpArrayFileException(sprintf('数组嵌套深度超过上限 %d 层', self::MAX_ARRAY_DEPTH));
        }

        $result = [];

        if (self::peekType($tokens, $pos) === $closer) {
            ++$pos;

            return $result;
        }

        while (true) {
            $first = self::parseValue($tokens, $pos, $depth);

            if (self::peekType($tokens, $pos) === \T_DOUBLE_ARROW) {
                ++$pos;
                $value = self::parseValue($tokens, $pos, $depth);

                if (!is_int($first) && !is_string($first)) {
                    throw new UnsafePhpArrayFileException('数组键只能是整数或字符串');
                }

                $result[$first] = $value;
            } else {
                $result[] = $first;
            }

            $next = self::peekType($tokens, $pos);

            if ($next === ',') {
                ++$pos;

                if (self::peekType($tokens, $pos) === $closer) {
                    ++$pos;

                    break;
                }

                continue;
            }

            if ($next === $closer) {
                ++$pos;

                break;
            }

            throw new UnsafePhpArrayFileException("数组结构不完整，缺少 `,` 或 `{$closer}`");
        }

        return $result;
    }

    /**
     * @param array<int, array{type: int|string, text: string}> $tokens
     */
    private static function peekType(array $tokens, int $pos): int|string|null
    {
        return $tokens[$pos]['type'] ?? null;
    }

    /**
     * @param array<int, array{type: int|string, text: string}> $tokens
     */
    private static function consume(array $tokens, int &$pos, int|string $expected): void
    {
        $actual = self::peekType($tokens, $pos);
        if ($actual !== $expected) {
            throw new UnsafePhpArrayFileException(sprintf(
                '结构不符合预期：期望 %s，实际 %s',
                is_string($expected) ? $expected : token_name($expected),
                $actual === null ? '(文件结束)' : (is_string($actual) ? $actual : token_name($actual)),
            ));
        }
        ++$pos;
    }

    /**
     * `T_CONSTANT_ENCAPSED_STRING` 的原始 token 文本含引号本身（单引号/双引号）
     * 与转义序列，用 `eval()`/自行反转义都不合适——`stripcslashes()` 处理不了
     * 单引号字符串里"只转义 `\\` 与 `\'`"这条 PHP 专属规则；反过来对双引号
     * 字符串按 PHP 全套转义规则解码又要重新实现一遍词法。这里改用
     * `var_export()`/`var_import` 都用不上，改成结合 PHP 内置的字符串字面量
     * 解析——把 token 原文包成 `<?php return <token>;` 交回 `token_get_all()`
     * 不会更安全（等于又绕回执行）；实际最简单且安全的办法是自己按 PHP 字符串
     * 字面量规则手写解码，两种引号分别处理。
     */
    private static function decodeStringLiteral(string $raw): string
    {
        $quote = $raw[0];
        $body  = substr($raw, 1, -1);

        if ($quote === '"') {
            return self::decodeDoubleQuoted($body);
        }

        // 单引号字符串只有两种转义：`\\` 与 `\'`，其余反斜杠原样保留。
        return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
    }

    private static function decodeDoubleQuoted(string $body): string
    {
        $map = [
            'n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'f' => "\f",
            'e' => "\e", '\\' => '\\', '$' => '$', '"' => '"',
        ];

        return (string) preg_replace_callback(
            '/\\\\([nrtvfe\\\\$"]|[0-7]{1,3}|x[0-9A-Fa-f]{1,2}|u\{[0-9A-Fa-f]+\})/',
            static function (array $m) use ($map): string {
                $seq = $m[1];
                if (isset($map[$seq])) {
                    return $map[$seq];
                }
                if ($seq[0] === 'x') {
                    return chr((int) hexdec(substr($seq, 1)));
                }
                if ($seq[0] === 'u') {
                    $code = (int) hexdec(substr($seq, 2, -1));

                    return mb_chr($code) ?: '';
                }

                // 八进制转义 \0-\377。
                return chr((int) octdec($seq) % 256);
            },
            $body,
        );
    }
}
