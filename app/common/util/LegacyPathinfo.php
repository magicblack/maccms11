<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;

/**
 * v10（ThinkPHP 5）PATHINFO 的公共解析（；原先私有在 `LegacyApiRoute`，现抽到这里只保留一份，
 * `api.php` 旧入口分发（{@see LegacyApiRoute}、`app\api\middleware\LegacyApiPhpDispatch`）与 `index.php`
 * 旧链接第三环（`app\common\service\seo\LegacyIndexLinkResolver`）共用）。
 *
 * - 分隔符读 `legacy.pathinfo_depr`（出厂 `/`，v10 后台可选 `/`、`-`、`_`；读到空串按 `/` 处理，避免
 *   `explode('', …)` 抛 `ValueError`）；
 * - URL 后缀读 `legacy.url_html_suffix`：管道分隔的候选列表（v10 出厂 `html|htm|shtm|shtml|xml`），整段末尾
 *   **一次性**剥离（v10 `Request::path()`：`preg_replace('/\.('.suffix.')$/i', '', $pathinfo)`，不是逐段）；
 *   显式配成空串时语义是「接受任意后缀」，照抄 v10 该分支；
 * - 「控制器/操作」之后的剩余分段按「参数名/参数值」交替配对（v10 `Route::parseUrlParams()`），落单的尾随
 *   分段直接丢弃，不产生半个参数。
 */
final class LegacyPathinfo
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @return non-empty-string
     */
    public function depr(): string
    {
        $depr = (string) $this->configService->get('legacy')['pathinfo_depr'];

        return $depr === '' ? '/' : $depr;
    }

    /**
     * v10 `Request::path()` 的 `$suffix` 是管道分隔的候选后缀列表，原样拼进正则 `/\.(<suffix>)$/i` 当候选
     * 分支使用——不是单一字面量。本方法据此把 `legacy.url_html_suffix` 按 `|` 拆开、逐段 `preg_quote()` 再重新
     * 用 `|` 拼接候选分支，语义与 v10 等价，只是逐段转义更安全（不依赖「站长配置里不含正则元字符」这个
     * 假设，v10 原始写法对此没有防护）。
     */
    public function stripSuffix(string $rest): string
    {
        if ($rest === '') {
            return $rest;
        }

        $suffix = (string) $this->configService->get('legacy')['url_html_suffix'];
        if ($suffix === '') {
            // v10 Request::path() 空字符串分支：「允许任何后缀」——剥离最后一段里最靠右的 ".<任意扩展名>"。
            return (string) preg_replace('#\.[^./]+$#', '', $rest);
        }

        $alternatives = array_values(array_filter(
            explode('|', $suffix),
            static fn (string $candidate): bool => $candidate !== '',
        ));
        if ($alternatives === []) {
            return $rest;
        }

        $pattern = implode('|', array_map(
            static fn (string $candidate): string => preg_quote($candidate, '#'),
            $alternatives,
        ));

        return (string) preg_replace('#\.(' . $pattern . ')$#i', '', $rest);
    }

    /**
     * 把「分隔符之后」的 PATHINFO 剩余部分（不含 `api.php`/`index.php` 之类的字面量前缀）切成分段：
     * 先去两端分隔符、剥后缀，再按分隔符切。空串返回空数组。
     *
     * @return array<int, string>
     */
    public function segments(string $rest): array
    {
        $depr = $this->depr();
        $rest = $this->stripSuffix(trim($rest, $depr));

        return $rest === '' ? [] : explode($depr, $rest);
    }

    /**
     * 「控制器/操作」之后剩余的分段两两配对成参数名/参数值；落单的尾随分段丢弃。同名参数后者覆盖前者
     * （`$pairs[$name] = $value`，与 v10 一致）。
     *
     * @param array<int, string> $segments
     *
     * @return array<string, string>
     */
    public function pairs(array $segments): array
    {
        $pairs = [];
        $count = count($segments);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $pairs[$segments[$i]] = $segments[$i + 1];
        }

        return $pairs;
    }
}
