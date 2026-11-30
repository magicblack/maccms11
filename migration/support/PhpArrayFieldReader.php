<?php

declare(strict_types=1);

namespace migration\support;

final class PhpArrayFieldReader
{
    /** @return array<string, mixed> */
    public static function read(string $path, string $field): array
    {
        $size = filesize($path);
        if ($size === false || $size > 1048576) {
            throw new UnsafePhpArrayFileException('配置文件无法读取或超过大小限制');
        }
        $code = file_get_contents($path);
        if ($code === false || strlen($code) > 1048576) {
            throw new UnsafePhpArrayFileException('配置文件无法读取或超过大小限制');
        }

        $tokens = [];
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                continue;
            }
            $tokens[] = $token;
        }

        $position = 0;
        if (!isset($tokens[$position]) || self::type($tokens[$position]) !== T_RETURN) {
            throw new UnsafePhpArrayFileException('框架配置必须直接返回数组');
        }
        ++$position;
        if (isset($tokens[$position]) && self::type($tokens[$position]) === T_ARRAY) {
            ++$position;
            $closer = ')';
            $opener = '(';
        } else {
            $closer = ']';
            $opener = '[';
        }
        if (!isset($tokens[$position]) || self::type($tokens[$position]) !== $opener) {
            throw new UnsafePhpArrayFileException('框架配置必须返回顶层数组');
        }
        ++$position;

        $result = [];
        while (isset($tokens[$position]) && self::type($tokens[$position]) !== $closer) {
            $entry = [];
            $stack = [];
            while (isset($tokens[$position])) {
                $token = $tokens[$position];
                $type  = self::type($token);
                if ($stack === [] && ($type === ',' || $type === $closer)) {
                    break;
                }
                if (in_array($type, ['(', '[', '{'], true)) {
                    $stack[] = match ($type) {
                        '(' => ')', '[' => ']', default => '}'
                    };
                } elseif (in_array($type, [')', ']', '}'], true)) {
                    if (array_pop($stack) !== $type) {
                        throw new UnsafePhpArrayFileException('框架配置括号不匹配');
                    }
                }
                $entry[] = $token;
                ++$position;
            }
            if (!isset($tokens[$position]) || $stack !== []) {
                throw new UnsafePhpArrayFileException('框架配置数组未闭合');
            }
            if (count($entry) < 3 || self::type($entry[0]) !== T_CONSTANT_ENCAPSED_STRING || self::type($entry[1]) !== T_DOUBLE_ARROW) {
                throw new UnsafePhpArrayFileException('框架配置顶层键必须是字符串字面量');
            }
            $key = PhpArrayFileReader::parse('<?php return [' . self::text($entry[0]) . ' => null];');
            if (array_key_exists($field, $key)) {
                $expression = implode(' ', array_map(self::text(...), array_slice($entry, 2)));
                $result     = PhpArrayFileReader::parse('<?php return [' . var_export($field, true) . ' => ' . $expression . '];');
            }
            if (self::type($tokens[$position]) === ',') {
                ++$position;
            }
        }
        if (!isset($tokens[$position]) || self::type($tokens[$position]) !== $closer) {
            throw new UnsafePhpArrayFileException('框架配置数组未闭合');
        }
        ++$position;
        if (isset($tokens[$position]) && self::type($tokens[$position]) === ';') {
            ++$position;
        }
        if (isset($tokens[$position]) && self::type($tokens[$position]) === T_CLOSE_TAG) {
            ++$position;
        }
        if (isset($tokens[$position])) {
            throw new UnsafePhpArrayFileException('框架配置数组后存在额外代码');
        }

        return $result;
    }

    /** @param array{0: int, 1: string, 2: int}|string $token */
    private static function type(array|string $token): int|string
    {
        return is_array($token) ? $token[0] : $token;
    }

    /** @param array{0: int, 1: string, 2: int}|string $token */
    private static function text(array|string $token): string
    {
        return is_array($token) ? $token[1] : $token;
    }
}
