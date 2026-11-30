<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 自定义规则采集的规则引擎（阶段 8「采集与数据交换」计划 8D，v11 取舍 9，
 * v10 事实 7）：只做**字符串截取**（`[内容]` 占位，等价 v10
 * `Collection::cut_html()`/`replace_sg()`）+ **正则查找替换**（`*_html_rule`
 * 每行 `pattern[|]replacement`，等价 v10 `Collection::replace_item()`）。
 * 不提供 v10 `program_config.funcs` 那种"调用任意全局函数"的口子。
 *
 * 正则安全：
 * - 保存期（`assertValidHtmlRule()`）校验每一行都能正确切成
 *   `pattern[|]replacement` 两段，且 pattern 编译合法；同时用一个探测串在
 *   临时调低的 `pcre.backtrack_limit` 下试跑一遍，命中回溯上限或编译失败
 *   都判定为非法正则（`cj_regex_invalid`），拒绝保存——防止站长把
 *   `(a+)+$` 这类灾难性回溯 pattern 存进库里。
 * - 运行期（`replaceItem()`）对真实抓到的网页内容同样套用调低的
 *   `pcre.backtrack_limit`；保存期已经拦过一次，这里命中多半是内容本身
 *   異常大——按字段级失败处理（抛 `CjExtractionException`，调用方按"这个
 *   字段抽取失败"降级，不影响其它字段/记录），不是 500。
 * - 参与正则/字符串截取的输入统一先按 `MAX_HTML_LENGTH` 截断，双重限制
 *   处理体量（上游 `SafeHttpClient::MAX_PAGE_BYTES` 已经卡过单次响应体，
 *   这里额外卡的是"多页正文拼接后"的合计长度）。
 */
final class CjRuleEngine
{
    /** 保存期探测 / 运行期实际替换统一使用的回溯步数上限。 */
    private const BACKTRACK_LIMIT = '1000000';

    /** 规则字符串（截取规则、正则替换规则单行）长度上限。 */
    public const MAX_RULE_LENGTH = 2000;

    /** 参与字符串截取/正则替换的 HTML/正文长度上限（字节），超出部分截断。 */
    public const MAX_HTML_LENGTH = 8 * 1024 * 1024;

    /** 保存期探测灾难性回溯用的构造串：足够长、且没有提前满足量词的出口。 */
    private const PROBE_SUBJECT = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!";

    /**
     * 校验一条"截取规则"（`title_rule`/`type_rule`/`content_rule`/
     * `customize_config[].rule` 等）：不含 `[内容]` 占位符时是常量文案，
     * 不做任何解析；含占位符时只做长度校验——真正的截取是
     * `explode()` 字符串查找，没有正则风险。
     */
    public static function assertValidCutRule(?string $rule): void
    {
        if ($rule === null) {
            return;
        }
        if (mb_strlen($rule) > self::MAX_RULE_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 校验一条"正则替换规则"（`title_html_rule`/`type_html_rule`/
     * `content_html_rule`/`customize_config[].html_rule`）：多行文本，每个
     * 非空行必须是 `pattern[|]replacement`（分隔符 `[|]` 必须出现，格式不对
     * 判 `validation_failed`），pattern 编译失败或命中回溯上限判
     * `cj_regex_invalid`。
     */
    public static function assertValidHtmlRule(?string $rule): void
    {
        if ($rule === null || trim($rule) === '') {
            return;
        }
        if (mb_strlen($rule) > self::MAX_RULE_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::splitLines($rule) as $line) {
            if ($line === '') {
                continue;
            }
            if (!str_contains($line, '[|]')) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            [$pattern] = explode('[|]', $line, 2);
            self::assertSafeRegex($pattern);
        }
    }

    /**
     * 字符串截取（v10 `cut_html()`）：`$html`/`$start`/`$end` 先去掉 `\r\n`，
     * 按字面量 `$start` 切一刀取后半段，再按字面量 `$end` 切一刀取前半段。
     * 找不到起始标记（或起始标记之后找不到结束标记）时返回空字符串——
     * v10 原版在这种情况下会触发 PHP notice/取到 null，这里显式判空。
     */
    public static function cutHtml(string $html, string $start, string $end): string
    {
        if ($html === '') {
            return '';
        }

        $html  = self::stripNewlines(self::clamp($html));
        $start = trim(self::stripNewlines($start));
        $end   = trim(self::stripNewlines($end));

        if ($start === '') {
            $after = $html;
        } else {
            $parts = explode($start, $html, 2);
            if (count($parts) < 2) {
                return '';
            }
            $after = $parts[1];
        }

        if ($end === '') {
            return trim($after);
        }

        $parts = explode($end, $after, 2);

        return trim($parts[0]);
    }

    /**
     * 正则查找替换（v10 `replace_item()`）：`$htmlRule` 每个非空行
     * `pattern[|]replacement`，pattern 里的 `/` 自动转义后套 `/pattern/i`
     * （与保存期校验用的包装方式一致）。规则为空原样返回。
     *
     * @throws CjExtractionException 运行期命中回溯上限或替换失败
     */
    public static function replaceItem(string $html, ?string $htmlRule): string
    {
        if ($htmlRule === null || trim($htmlRule) === '') {
            return $html;
        }

        $patterns     = [];
        $replacements = [];
        foreach (self::splitLines($htmlRule) as $line) {
            if ($line === '' || !str_contains($line, '[|]')) {
                continue;
            }
            [$pattern, $replacement] = explode('[|]', $line, 2);
            $patterns[]              = self::wrapPattern($pattern);
            $replacements[]          = $replacement;
        }

        if ($patterns === []) {
            return $html;
        }

        return self::withBacktrackLimit(static function () use ($patterns, $replacements, $html): string {
            $result = @preg_replace($patterns, $replacements, self::clamp($html));
            if ($result === null || preg_last_error() !== PREG_NO_ERROR) {
                throw new CjExtractionException((string) lang('cj.regex_replace_failed', ['error' => preg_last_error_msg()]));
            }

            return $result;
        });
    }

    /**
     * 单个字段的完整抽取逻辑（v10 `get_content()` 里 title/type/content 的
     * 共同套路）：`$rule` 不含 `[内容]` 时是常量文案，直接返回；含
     * `[内容]` 时按 `[内容]` 切成 [前缀, 后缀]，用前后缀在 `$html` 里截取，
     * 再套用 `$htmlRule` 正则替换。
     *
     * @throws CjExtractionException 运行期正则替换失败
     */
    public static function extractField(string $html, string $rule, ?string $htmlRule): string
    {
        if (!str_contains($rule, '[内容]')) {
            return $rule;
        }

        [$start, $end] = self::splitPlaceholder($rule);
        $cut           = self::cutHtml($html, $start, $end);

        return self::replaceItem($cut, $htmlRule);
    }

    /**
     * 列表页链接抽取（v10 `get_url_lists()` 非 RSS 分支）：先按
     * `$urlStart`/`$urlEnd`（均为空则用整页）截取列表区域，再抓 `<a>` 标签，
     * 按 `$urlContain`/`$urlExcept` 过滤 href，返回 `[原始 href, 原始标题
     * 文本]` 列表（href 未解析成绝对地址，交给调用方按 base URL 解析）。
     *
     * @return list<array{href: string, title: string}>
     *
     * @throws CjExtractionException 运行期正则匹配失败
     */
    public static function extractUrlList(string $html, string $urlStart, string $urlEnd, string $urlContain, string $urlExcept): array
    {
        $area = ($urlStart === '' && $urlEnd === '') ? self::clamp($html) : self::cutHtml($html, $urlStart, $urlEnd);
        if ($area === '') {
            return [];
        }

        $area = str_replace(["\r", "\n"], '', $area);
        $area = str_replace(['</a>', '</A>'], "</a>\n", $area);

        return self::withBacktrackLimit(static function () use ($area, $urlContain, $urlExcept): array {
            $ok = @preg_match_all('/<a ([^>]*)>([^\/a>].*)<\/a>/i', $area, $out);
            if ($ok === false || preg_last_error() !== PREG_NO_ERROR) {
                throw new CjExtractionException((string) lang('cj.list_link_failed', ['error' => preg_last_error_msg()]));
            }

            $items = [];
            foreach ($out[1] as $index => $attrs) {
                if (preg_match('/href=[\'"]?([^\'" ]*)[\'"]?/i', $attrs, $hrefMatch) !== 1) {
                    continue;
                }
                $href = $hrefMatch[1];
                if ($urlContain !== '' && !str_contains($href, $urlContain)) {
                    continue;
                }
                if ($urlExcept !== '' && str_contains($href, $urlExcept)) {
                    continue;
                }

                $items[] = ['href' => $href, 'title' => strip_tags($out[2][$index] ?? '')];
            }

            return $items;
        });
    }

    /**
     * 正文分页区域内的候选链接（v10 `get_content()` 分页两种模式共用的
     * `<a>` 抽取）：返回 `[href, 链接文本]` 列表，`href` 未解析成绝对地址。
     * 上下页模式（`content_page_rule=2`）按链接文本是否包含
     * `content_nextpage` 标记筛选；全部罗列模式（`=1`）直接用全部链接。
     *
     * @return list<array{href: string, text: string}>
     *
     * @throws CjExtractionException 运行期正则匹配失败
     */
    public static function extractPaginationLinks(string $pageHtml): array
    {
        if ($pageHtml === '') {
            return [];
        }

        return self::withBacktrackLimit(static function () use ($pageHtml): array {
            $ok = @preg_match_all('/<a [^>]*href=[\'"]?([^>\'" ]*)[\'"]?[^>]*>([^<\/]*)<\/a>/i', self::clamp($pageHtml), $out);
            if ($ok === false || preg_last_error() !== PREG_NO_ERROR) {
                throw new CjExtractionException((string) lang('cj.page_link_failed', ['error' => preg_last_error_msg()]));
            }

            $links = [];
            foreach ($out[1] as $index => $href) {
                $links[] = ['href' => $href, 'text' => (string) ($out[2][$index] ?? '')];
            }

            return $links;
        });
    }

    /**
     * 相对地址解析为绝对地址（v10 `url_check()`）：已经带协议头的原样返回；
     * `/` 开头视为站内根相对路径；否则优先用 `$pageBase`（节点配置的基准
     * URL），否则退回 `$baseUrl` 所在目录。
     */
    public static function resolveUrl(string $url, string $baseUrl, string $pageBase): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $scheme = (string) $parts['scheme'];
        $host   = (string) $parts['host'];
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path   = (string) ($parts['path'] ?? '/');
        $dir    = str_ends_with($path, '/') ? $path : (dirname($path) . '/');

        if (str_starts_with($url, '/')) {
            return $scheme . '://' . $host . $port . $url;
        }

        if ($pageBase !== '') {
            return rtrim($pageBase, '/') . '/' . ltrim($url, '/');
        }

        return $scheme . '://' . $host . $port . $dir . $url;
    }

    /**
     * 列表页 URL 集合（v10 `url_list()`，RSS 分支不做——v11 取舍 9）：
     * - `source_type=1`（序号页）：`$node['url_page']` 里的 `(*)` 依次替换成
     *   `pagesize_start, +par_num, …` 直到不超过 `pagesize_end`（v10 `Collection::url_list()`，`Collection.php:147-170`；
     *   偏移分页 0,20,40… 靠它表达，）。`par_num<1` 按 1（v10 会死循环）。
     * - `source_type=2`（多网址）：按 `\r\n` 切分成多条列表页 URL。
     * - `source_type=3`（单一网址）：整段 `url_page` 就是唯一一条列表页。
     * 顺序恒为生成顺序：`coll_order` 照 v10 只保存、不参与（v10 `Collection.php` 不读它，）。
     *
     * @param array<string, mixed> $node
     *
     * @return list<string>
     */
    public static function buildListPageUrls(array $node): array
    {
        $sourceType = (int) $node['source_type'];
        $urlPage    = (string) $node['url_page'];

        return match ($sourceType) {
            1       => self::buildNumberedUrls($urlPage, (int) $node['pagesize_start'], (int) $node['pagesize_end'], (int) ($node['par_num'] ?? 1)),
            2       => array_values(array_filter(array_map('trim', explode("\r\n", $urlPage)), static fn (string $u): bool => $u !== '')),
            3       => $urlPage === '' ? [] : [$urlPage],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private static function buildNumberedUrls(string $urlPage, int $start, int $end, int $step): array
    {
        if ($end < $start) {
            $end = $start;
        }
        $step = max(1, $step);

        $urls = [];
        for ($i = $start; $i <= $end; $i += $step) {
            $urls[] = str_replace('(*)', (string) $i, $urlPage);
        }

        return $urls;
    }

    /** 序号页的列表页数（不生成 URL，供保存/预览前判断是否超过上限）。 */
    public static function numberedPageCount(int $start, int $end, int $step): int
    {
        return intdiv(max($end, $start) - $start, max(1, $step)) + 1;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitPlaceholder(string $rule): array
    {
        $parts = explode('[内容]', $rule, 2);
        $start = str_replace(["\r", "\n"], '', trim($parts[0]));
        $end   = str_replace(["\r", "\n"], '', trim($parts[1] ?? ''));

        return [$start, $end];
    }

    /**
     * @return list<string>
     */
    private static function splitLines(string $text): array
    {
        return explode("\n", str_replace("\r\n", "\n", $text));
    }

    private static function stripNewlines(string $s): string
    {
        return str_replace(["\r", "\n"], '', $s);
    }

    private static function clamp(string $s): string
    {
        return strlen($s) > self::MAX_HTML_LENGTH ? substr($s, 0, self::MAX_HTML_LENGTH) : $s;
    }

    /** pattern 里的 `/` 自动转义后包成 `/pattern/i`（与 v10 `replace_item()` 同规则）。 */
    private static function wrapPattern(string $pattern): string
    {
        return '/' . str_replace('/', '\/', $pattern) . '/i';
    }

    /**
     * 保存期正则合法性 + 回溯风险探测：编译失败或探测串在调低的
     * `pcre.backtrack_limit` 下命中回溯上限，均判 `cj_regex_invalid`。
     */
    private static function assertSafeRegex(string $pattern): void
    {
        $wrapped = self::wrapPattern($pattern);

        $safe = self::withBacktrackLimit(static function () use ($wrapped): bool {
            $result = @preg_match($wrapped, self::PROBE_SUBJECT);

            return $result !== false && preg_last_error() === PREG_NO_ERROR;
        });

        if (!$safe) {
            throw new ApiException(ErrorCode::CjRegexInvalid);
        }
    }

    /**
     * 局部调低 `pcre.backtrack_limit` 执行 `$work()`，无论成功/异常都恢复
     * 原值——不影响同一进程内其它请求/正则调用（`ini_set()` 只在当前请求
     * 生命周期内生效，classic 模式每请求重新 bootstrap，本来就不会跨请求
     * 残留，这里额外保证同一请求内也不残留）。
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function withBacktrackLimit(callable $work): mixed
    {
        $previous = ini_set('pcre.backtrack_limit', self::BACKTRACK_LIMIT);
        try {
            return $work();
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }
    }
}
