<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\db\Query;

/**
 * `legacy.datafilter_<type>` 受限解析器（阶段 19L「v10 旧入口兼容」计划批次二，
 * 设计文档 §3.2.1、验收方决定 6）。
 *
 * v10 原始行为是把站长在后台填的整段文本直接拼进 `WHERE`
 * （`$where['_string'] .= ' ' . $GLOBALS['config']['api']['vod']['datafilter'];`），
 * 站长填什么就原样执行什么，是 v10 自己承担的 SQL 注入面。v11 不透传原始字符
 * 串——本类只接受一个**白名单语法子集**（列名/比较运算/`IN`/`NOT IN`/`AND`/
 * `OR`/括号分组/数字与字符串字面量），解析成一棵条件 AST，再用 ThinkPHP 查询
 * 构造器的 `where()`/`whereOr()`/`whereIn()`/`whereNotIn()`**带参数绑定**地
 * 重新拼出查询条件（`applyTo()`）。校验（`parse()`）与执行（`applyTo()`）走的
 * 不是同一份原始文本——这是比"正则校验后原样拼接"更强的防线：解析失败的输入
 * 从未进入 SQL 层，通过解析的输入也从未以字符串形式进入 SQL 层。
 *
 * 语法（EBNF，大小写不敏感的关键字用大写表示）：
 *
 * `
 * orExpr   := andExpr (OR andExpr)*
 * andExpr  := unary (AND unary)*
 * unary    := '(' orExpr ')' | comparison
 * comparison := IDENT (NOT)? IN '(' literal (',' literal)* ')'
 *             | IDENT op literal
 * op       := '=' | '!=' | '<>' | '<' | '>' | '<=' | '>=' | LIKE
 * literal  := NUMBER | STRING
 * `
 *
 * - **列名**：必须落在构造函数传入的白名单内（调用方按内容类型现取该表的真实
 *   列，见 `ConfigService::assertLegacyDatafilterValid()`），未知列名一律拒绝。
 * - **字符串字面量**：单/双引号包裹，内部不允许出现未转义的引号、分号、
 *   `--`、`/*`、反引号——这四类是常见的 SQL 注入/多语句/注释探测手法，即便
 *   参数绑定本身已经防住了拼接注入，这里仍然按设计要求在语法层面就整体拒绝。
 * - **拒绝一切其它 token**：子查询关键字（`SELECT`/`UNION`）、函数调用形态
 *   （标识符紧跟 `(`，本语法里 `(` 只允许跟在 `IN`/`NOT IN` 之后或作为分组
 *   开始，不会被解析成合法输入）、分号、注释序列、反引号、`@`/`#` 等系统变量
 *   前缀字符——分词阶段遇到任何不认识的字符就立即失败，不存在"部分识别、部分
 *   忽略"的宽松模式。
 */
final class LegacyDataFilterParser
{
    /** @var array<int, string> */
    private const KEYWORDS = ['AND', 'OR', 'IN', 'NOT', 'LIKE'];

    /**
     * @param array<int, string> $allowedColumns 当前内容类型表的真实列名白名单
     */
    public function __construct(private readonly array $allowedColumns)
    {
    }

    /**
     * @return array<string, mixed> 条件 AST，节点形状：
     *         `{type:'and'|'or', left:AST, right:AST}` |
     *         `{type:'cmp', column:string, op:string, value:int|float|string}` |
     *         `{type:'in', column:string, negate:bool, values:list<int|float|string>}`
     *
     * @throws ApiException validation_failed（`$override` 消息指出具体字符位置与原因）
     */
    public function parse(string $expr): array
    {
        $tokens = $this->tokenize($expr);
        if ($tokens === []) {
            $this->fail(0, (string) lang('data_filter.empty'));
        }

        $pos = 0;
        $ast = $this->parseOr($tokens, $pos);

        if ($pos < count($tokens)) {
            $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.trailing'));
        }

        return $ast;
    }

    /**
     * 把 `parse()` 产出的 AST 用参数化查询条件应用到 `$query` 上，整体包在
     * 一层分组里（`where(fn ($q) => ...)`），与调用方已经叠加的其它 WHERE
     * 条件（`status=1`、分类白名单等）之间保持 AND 语义、不互相污染。
     *
     * @param array<string, mixed> $ast
     */
    public function applyTo(Query $query, array $ast): void
    {
        $query->where(function (Query $sub) use ($ast): void {
            $this->applyNode($sub, $ast);
        });
    }

    /**
     * @param array<string, mixed> $node
     */
    private function applyNode(Query $query, array $node): void
    {
        switch ($node['type']) {
            case 'and':
                $query->where(function (Query $sub) use ($node): void {
                    $this->applyNode($sub, $node['left']);
                });
                $query->where(function (Query $sub) use ($node): void {
                    $this->applyNode($sub, $node['right']);
                });

                break;
            case 'or':
                $query->where(function (Query $sub) use ($node): void {
                    $this->applyNode($sub, $node['left']);
                });
                $query->whereOr(function (Query $sub) use ($node): void {
                    $this->applyNode($sub, $node['right']);
                });

                break;
            case 'in':
                if ($node['negate']) {
                    $query->whereNotIn($node['column'], $node['values']);
                } else {
                    $query->whereIn($node['column'], $node['values']);
                }

                break;
            case 'cmp':
                $query->where($node['column'], $node['op'], $node['value']);

                break;
        }
    }

    // --- 分词 ---

    /**
     * @return array<int, array{type: string, text: string, offset: int}>
     */
    private function tokenize(string $expr): array
    {
        $tokens = [];
        $len    = strlen($expr);
        $i      = 0;

        while ($i < $len) {
            $ch = $expr[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $i++;

                continue;
            }

            if ($ch === '(') {
                $tokens[] = ['type' => 'LPAREN', 'text' => '(', 'offset' => $i];
                $i++;

                continue;
            }

            if ($ch === ')') {
                $tokens[] = ['type' => 'RPAREN', 'text' => ')', 'offset' => $i];
                $i++;

                continue;
            }

            if ($ch === ',') {
                $tokens[] = ['type' => 'COMMA', 'text' => ',', 'offset' => $i];
                $i++;

                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $start = $i;
                $quote = $ch;
                $i++;
                $buf    = '';
                $closed = false;

                while ($i < $len) {
                    if ($expr[$i] === $quote) {
                        $closed = true;
                        $i++;

                        break;
                    }
                    $buf .= $expr[$i];
                    $i++;
                }

                if (!$closed) {
                    $this->fail($start, (string) lang('data_filter.unclosed_string'));
                }

                if (preg_match('/[;`]|--|\/\*/', $buf) === 1) {
                    $this->fail($start, (string) lang('data_filter.illegal_string'));
                }

                $tokens[] = ['type' => 'STRING', 'text' => $buf, 'offset' => $start];

                continue;
            }

            if (ctype_digit($ch)) {
                $start  = $i;
                $hasDot = false;
                $i++;

                while ($i < $len && (ctype_digit($expr[$i]) || ($expr[$i] === '.' && !$hasDot))) {
                    if ($expr[$i] === '.') {
                        $hasDot = true;
                    }
                    $i++;
                }

                $tokens[] = ['type' => 'NUMBER', 'text' => substr($expr, $start, $i - $start), 'offset' => $start];

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                $i++;

                while ($i < $len && (ctype_alnum($expr[$i]) || $expr[$i] === '_')) {
                    $i++;
                }

                $word  = substr($expr, $start, $i - $start);
                $upper = strtoupper($word);
                $type  = in_array($upper, self::KEYWORDS, true) ? $upper : 'IDENT';

                $tokens[] = ['type' => $type, 'text' => $word, 'offset' => $start];

                continue;
            }

            if ($ch === '!' && $i + 1 < $len && $expr[$i + 1] === '=') {
                $tokens[] = ['type' => 'OP', 'text' => '!=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '<' && $i + 1 < $len && $expr[$i + 1] === '>') {
                $tokens[] = ['type' => 'OP', 'text' => '<>', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '<' && $i + 1 < $len && $expr[$i + 1] === '=') {
                $tokens[] = ['type' => 'OP', 'text' => '<=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '>' && $i + 1 < $len && $expr[$i + 1] === '=') {
                $tokens[] = ['type' => 'OP', 'text' => '>=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '<' || $ch === '>' || $ch === '=') {
                $tokens[] = ['type' => 'OP', 'text' => $ch, 'offset' => $i];
                $i++;

                continue;
            }

            // 任何其它字符（`;`、反引号、`@`、`#`、`/`、`*`、`-` 等）一律非法：
            // 分号/反引号是多语句与标识符转义的常见注入手法，`@`/`#` 是 MySQL
            // 系统变量/注释前缀，`(` 已在上面处理、这里遇到的字母数字之外的
            // 符号紧跟标识符（函数调用形态）会先在此处报错，不会被后续解析
            // 步骤当成合法输入。
            $this->fail($i, (string) lang('data_filter.illegal_char', ['char' => $ch]));
        }

        return $tokens;
    }

    // --- 递归下降解析 ---

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     *
     * @return array<string, mixed>
     */
    private function parseOr(array $tokens, int &$pos): array
    {
        $left = $this->parseAnd($tokens, $pos);

        while ($pos < count($tokens) && $tokens[$pos]['type'] === 'OR') {
            $pos++;
            $right = $this->parseAnd($tokens, $pos);
            $left  = ['type' => 'or', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     *
     * @return array<string, mixed>
     */
    private function parseAnd(array $tokens, int &$pos): array
    {
        $left = $this->parseUnary($tokens, $pos);

        while ($pos < count($tokens) && $tokens[$pos]['type'] === 'AND') {
            $pos++;
            $right = $this->parseUnary($tokens, $pos);
            $left  = ['type' => 'and', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     *
     * @return array<string, mixed>
     */
    private function parseUnary(array $tokens, int &$pos): array
    {
        $this->assertHasToken($tokens, $pos, (string) lang('data_filter.unexpected_end'));

        if ($tokens[$pos]['type'] === 'LPAREN') {
            $pos++;
            $node = $this->parseOr($tokens, $pos);
            $this->assertHasToken($tokens, $pos, (string) lang('data_filter.missing_rparen'));
            if ($tokens[$pos]['type'] !== 'RPAREN') {
                $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.missing_rparen'));
            }
            $pos++;

            return $node;
        }

        return $this->parseComparison($tokens, $pos);
    }

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     *
     * @return array<string, mixed>
     */
    private function parseComparison(array $tokens, int &$pos): array
    {
        $this->assertHasToken($tokens, $pos, (string) lang('data_filter.need_column'));

        if ($tokens[$pos]['type'] !== 'IDENT') {
            $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.need_column'));
        }

        $column = $tokens[$pos]['text'];
        if (!in_array($column, $this->allowedColumns, true)) {
            $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.unknown_column', ['column' => $column]));
        }
        $pos++;

        $negate = false;
        if ($pos < count($tokens) && $tokens[$pos]['type'] === 'NOT') {
            $negate = true;
            $pos++;
        }

        if ($pos < count($tokens) && $tokens[$pos]['type'] === 'IN') {
            $pos++;
            $this->assertHasToken($tokens, $pos, (string) lang('data_filter.in_missing_lparen'));
            if ($tokens[$pos]['type'] !== 'LPAREN') {
                $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.in_missing_lparen'));
            }
            $pos++;

            $values   = [];
            $values[] = $this->parseLiteral($tokens, $pos);
            while ($pos < count($tokens) && $tokens[$pos]['type'] === 'COMMA') {
                $pos++;
                $values[] = $this->parseLiteral($tokens, $pos);
            }

            $this->assertHasToken($tokens, $pos, (string) lang('data_filter.in_missing_rparen'));
            if ($tokens[$pos]['type'] !== 'RPAREN') {
                $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.in_missing_rparen'));
            }
            $pos++;

            return ['type' => 'in', 'column' => $column, 'negate' => $negate, 'values' => $values];
        }

        if ($negate) {
            $this->assertHasToken($tokens, $pos, (string) lang('data_filter.not_without_in'));
            $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.not_without_in'));
        }

        $this->assertHasToken($tokens, $pos, (string) lang('data_filter.need_operator'));
        if ($tokens[$pos]['type'] !== 'OP' && $tokens[$pos]['type'] !== 'LIKE') {
            $this->fail($tokens[$pos]['offset'], (string) lang('data_filter.need_operator'));
        }
        $op = strtoupper($tokens[$pos]['text']);
        $pos++;

        $value = $this->parseLiteral($tokens, $pos);

        return ['type' => 'cmp', 'column' => $column, 'op' => $op, 'value' => $value];
    }

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     */
    private function parseLiteral(array $tokens, int &$pos): int|float|string
    {
        $this->assertHasToken($tokens, $pos, (string) lang('data_filter.need_literal'));

        $token = $tokens[$pos];
        if ($token['type'] === 'NUMBER') {
            $pos++;

            return str_contains($token['text'], '.') ? (float) $token['text'] : (int) $token['text'];
        }

        if ($token['type'] === 'STRING') {
            $pos++;

            return $token['text'];
        }

        $this->fail($token['offset'], (string) lang('data_filter.need_literal'));
    }

    /**
     * @param array<int, array{type: string, text: string, offset: int}> $tokens
     */
    private function assertHasToken(array $tokens, int $pos, string $reason): void
    {
        if ($pos >= count($tokens)) {
            $lastOffset = $tokens === [] ? 0 : ($tokens[count($tokens) - 1]['offset'] + strlen((string) $tokens[count($tokens) - 1]['text']));
            $this->fail($lastOffset, $reason);
        }
    }

    private function fail(int $offset, string $reason): never
    {
        throw new ApiException(ErrorCode::ValidationFailed, (string) lang('data_filter.parse_failed', ['pos' => $offset + 1, 'reason' => $reason]));
    }
}
