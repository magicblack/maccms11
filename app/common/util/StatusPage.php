<?php

declare(strict_types=1);

namespace app\common\util;

use Closure;
use think\Response;

/**
 * 前台内建状态页：500/429/403/422/404 与维护页共用的一套整页 HTML，不依赖主题。
 *
 * 内联 CSS 与脚本、不加载任何外部资源；顶栏站点名（或首页图标）、线性插画、标题、说明、两个按钮（返回首页 + 刷新重试〔5xx/429/维护〕
 * 或返回上一页〔其余〕）、页脚错误编号（trace_id，可复制）。不输出框架名、版本、异常消息、路径。
 *
 * - {@see html()}：在当前进程语言下取 `web.status_*` 文案（`StatusPageService` 先按 URL 切好语言）；
 * - {@see fallback()}：零依赖版，不读库、不读后台配置、不连 Valkey——主题版渲染失败、被降速/封禁（`IpAccessGuard`）时用。
 *   语言只认 URL 首段是九种语言之一（规范 11.2，不看 Accept-Language），否则用当前进程语言；
 * - {@see staticDocument()}：web 服务器的静态错误页 `public/error-pages/{404,50x}.html`（PHP 不可用时），九语文案嵌在页内按浏览器语言切换，
 *   由 `tests/tools/build-error-pages.php` 生成，`tests/Unit/Util/StatusPageTest.php` 断言提交的文件与生成结果一致。
 */
final class StatusPage
{
    public const LANGS = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];

    /** 静态错误页：类别 => 代表状态码。 */
    public const STATIC_PAGES = ['404' => 404, '50x' => 502];

    private const TITLE_KEYS = [
        'not_found' => 'web.page_not_found', // ：与主题 404 同一个标题键
        'error'     => 'web.status_error_title',
        'busy'      => 'web.status_busy_title',
        'forbidden' => 'web.status_forbidden_title',
        'bad'       => 'web.status_bad_title',
        'closed'    => 'web.site_closed_heading',
    ];

    private const TIP_KEYS = [
        'not_found' => 'web.status_not_found_tip',
        'error'     => 'web.status_error_tip',
        'busy'      => 'web.status_busy_tip',
        'forbidden' => 'web.status_forbidden_tip',
        'bad'       => 'web.status_bad_tip',
        'closed'    => '',
    ];

    /** 次按钮是「刷新重试」的类别，其余是「返回上一页」。 */
    private const RETRY_KINDS = ['error', 'busy', 'closed'];

    private const CSS = ':root{color-scheme:dark}*{box-sizing:border-box}html,body{margin:0}'
        . 'body{min-height:100vh;display:flex;flex-direction:column;background:#141414;color:#f2f2f2;'
        . 'font:16px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Hiragino Sans GB","Microsoft YaHei","Noto Sans",sans-serif}'
        . '.sp-bar{display:flex;align-items:center;height:56px;padding:0 16px;background:#1c1c1c;border-bottom:1px solid #2a2a2a}'
        . '.sp-site{display:inline-flex;align-items:center;min-height:44px;max-width:100%;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;'
        . 'color:#f5c518;font-size:18px;font-weight:600;text-decoration:none}'
        . '.sp-main{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:40px 24px;text-align:center}'
        . '.sp-art{width:136px;height:136px;margin-bottom:24px}'
        . '.sp-title{margin:0 0 8px;font-size:22px;font-weight:600;line-height:1.4}'
        . '.sp-tip{margin:0 0 4px;max-width:30em;color:#b3b3b3}.sp-tip a{color:#f5c518}'
        . '.sp-actions{display:flex;flex-wrap:wrap;justify-content:center;gap:12px;margin-top:28px}'
        . '.sp-btn{display:inline-flex;align-items:center;justify-content:center;min-width:132px;min-height:44px;padding:0 20px;'
        . 'border:1px solid #4a4a4a;border-radius:22px;background:transparent;color:#f2f2f2;font:inherit;font-size:15px;text-decoration:none;cursor:pointer}'
        . '.sp-btn--primary{border-color:#f5c518;background:#f5c518;color:#141414;font-weight:600}'
        . '.sp-site:focus-visible,.sp-btn:focus-visible,.sp-copy:focus-visible{outline:2px solid #f5c518;outline-offset:2px}'
        . '.sp-foot{padding:16px 24px 28px;color:#a3a3a3;font-size:13px;text-align:center;word-break:break-all}'
        . '.sp-copy{min-height:44px;padding:0 12px;border:0;background:transparent;color:#f5c518;font:inherit;text-decoration:underline;cursor:pointer}';

    /** 线性插画：一块屏幕，叉形眼睛。 */
    private const ART = '<svg class="sp-art" viewBox="0 0 120 120" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<circle cx="60" cy="60" r="54" stroke="#2e2e2e" stroke-width="2"/>'
        . '<rect x="28" y="34" width="64" height="44" rx="7" stroke="#8c8c8c" stroke-width="3"/>'
        . '<path d="M48 92h24M60 78v14" stroke="#8c8c8c" stroke-width="3"/>'
        . '<path d="M44 49l7 7M51 49l-7 7M69 49l7 7M76 49l-7 7M51 68q9-6 18 0" stroke="#f5c518" stroke-width="3"/></svg>';

    private const HOME_ICON = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
        . 'stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/></svg>';

    /** 次按钮（刷新 / 返回上一页，没有上一页时去首页）与复制错误编号。 */
    private const SCRIPT = '(function(d){var b=d.querySelector("[data-sp-action]");if(b)b.addEventListener("click",function(){'
        . 'if(b.getAttribute("data-sp-action")==="retry"){location.reload()}else if(history.length>1){history.back()}'
        . 'else{location.assign(d.querySelector(".sp-btn--primary").href)}});'
        . 'var c=d.querySelector("[data-sp-copy]");if(c)c.addEventListener("click",function(){var s=d.getElementById("sp-trace"),'
        . 'ok=function(){c.textContent=c.getAttribute("data-sp-copied")};if(navigator.clipboard&&navigator.clipboard.writeText){'
        . 'navigator.clipboard.writeText(s.textContent).then(ok,function(){})}else{var r=d.createRange();r.selectNodeContents(s);'
        . 'var g=getSelection();g.removeAllRanges();g.addRange(r);try{d.execCommand("copy");ok()}catch(x){}}})})(document);';

    public static function kind(int $status): string
    {
        return match (true) {
            $status === 404, $status === 410 => 'not_found',
            $status === 429                  => 'busy',
            $status === 401, $status === 403 => 'forbidden',
            $status >= 500                   => 'error',
            default                          => 'bad',
        };
    }

    /**
     * 某类别的全部文案。`$t` 按语言包键取文案（第二个参数是 `{:name}` 占位符）。
     *
     * @param Closure(string, array<string, int|string>): string $t
     *
     * @return array{title: string, tip: string, retry_after: string, home: string, second: string, second_action: string, trace_label: string, copy: string, copied: string}
     */
    public static function texts(string $kind, Closure $t, ?int $retryAfter = null): array
    {
        $retry = in_array($kind, self::RETRY_KINDS, true);
        $tip   = self::TIP_KEYS[$kind] ?? self::TIP_KEYS['bad'];

        return [
            'title'         => $t(self::TITLE_KEYS[$kind] ?? self::TITLE_KEYS['bad'], []),
            'tip'           => $tip  === '' ? '' : $t($tip, []),
            'retry_after'   => $kind === 'busy' && $retryAfter !== null && $retryAfter > 0 ? $t('web.status_busy_retry_after', ['n' => $retryAfter]) : '',
            'home'          => $t('web.page_back_home', []),
            'second'        => $t($retry ? 'web.status_retry' : 'web.status_back', []),
            'second_action' => $retry ? 'retry' : 'back',
            'trace_label'   => $t('web.status_trace_id', []),
            'copy'          => $t('web.status_copy', []),
            'copied'        => $t('web.status_copied', []),
        ];
    }

    /** 当前进程语言下的状态页。 */
    public static function html(int $status, string $traceId, string $langSet, string $siteName = '', ?int $retryAfter = null): string
    {
        return self::document(self::texts(self::kind($status), self::langFn(), $retryAfter), $langSet, $siteName, $traceId);
    }

    /**
     * 维护页（`MaintenanceMode` 主题没有 `close.twig` 时）：`$messageHtml` 是已净化的 HTML，原样输出；
     * `<title>` 照旧是关站说明去标签后的纯文本。
     */
    public static function closedHtml(string $messageHtml, string $traceId, string $langSet, string $siteName = ''): string
    {
        $plain = trim(html_entity_decode(strip_tags($messageHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return self::document(self::texts('closed', self::langFn()), $langSet, $siteName, $traceId, $messageHtml, '', $plain === '' ? null : $plain);
    }

    /** 零依赖兜底页，见类文档。 */
    public static function fallback(int $status, string $traceId, string $path = '', ?int $retryAfter = null): string
    {
        $lang = app()->lang;

        return StatusPageText::inLang(
            $lang,
            StatusPageText::pathLang($path, self::LANGS),
            static fn (): string => self::html($status, $traceId, $lang->getLangSet(), '', $retryAfter),
        );
    }

    /**
     * 状态页响应：状态码与调用方给的头（如 `Retry-After`）原样保留，不缓存。
     *
     * @param array<string, string> $headers
     */
    public static function response(int $status, string $html, array $headers = []): Response
    {
        return response($html, $status, array_merge($headers, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma'        => 'no-cache',
        ]), 'html');
    }

    /**
     * web 服务器用的静态错误页（见类文档）：默认简体中文，九语文案嵌在页内。
     *
     * @param array<string, array<string, string>> $packs 语言 => 语言包数组（`app/lang/<语言>.php` 的返回值）
     */
    public static function staticDocument(string $page, array $packs): string
    {
        $kind   = self::kind(self::STATIC_PAGES[$page]);
        $byLang = [];
        foreach (self::LANGS as $lang) {
            $pack          = $packs[$lang];
            $texts         = self::texts($kind, static fn (string $key, array $vars): string => (string) $pack[$key]);
            $byLang[$lang] = ['title' => $texts['title'], 'tip' => $texts['tip'], 'home' => $texts['home'], 'second' => $texts['second']];
        }
        $texts = self::texts($kind, static fn (string $key, array $vars): string => (string) $packs['zh-Hans'][$key]);
        $json  = (string) json_encode($byLang, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
        // 浏览器语言 → 九种之一：zh-TW/HK/MO/Hant 用繁体，其余 zh 用简体，别的取前两个字母；没有对应语言时保持简体中文。
        $script = '(function(d){var L=' . $json . ';var n=((navigator.languages&&navigator.languages[0])||navigator.language||"").toLowerCase();'
            . 'var k=/^zh-(tw|hk|mo|hant)/.test(n)?"zh-Hant":(/^zh/.test(n)?"zh-Hans":n.slice(0,2));var t=L[k];if(!t)return;'
            . 'd.documentElement.lang=k;d.title=t.title;[].forEach.call(d.querySelectorAll("[data-sp-t]"),function(e){e.textContent=t[e.getAttribute("data-sp-t")]})})(document);';

        return self::document($texts, 'zh-Hans', '', '', null, $script);
    }

    /**
     * 全部静态错误页：仓库内相对路径 => 文件内容（`tests/tools/build-error-pages.php` 写出、`StatusPageTest` 比对）。
     *
     * @return array<string, string>
     */
    public static function staticFiles(string $rootPath): array
    {
        $packs = [];
        foreach (self::LANGS as $lang) {
            /** @var array<string, string> $pack */
            $pack         = require $rootPath . '/app/lang/' . $lang . '.php';
            $packs[$lang] = $pack;
        }

        $files = [];
        foreach (array_keys(self::STATIC_PAGES) as $page) {
            $files['public/error-pages/' . $page . '.html'] = self::staticDocument((string) $page, $packs) . "\n";
        }

        return $files;
    }

    /** @return Closure(string, array<string, int|string>): string */
    private static function langFn(): Closure
    {
        return static fn (string $key, array $vars): string => (string) lang($key, $vars);
    }

    /**
     * @param array{title: string, tip: string, retry_after: string, home: string, second: string, second_action: string, trace_label: string, copy: string, copied: string} $t
     */
    private static function document(
        array $t,
        string $langSet,
        string $siteName,
        string $traceId,
        ?string $tipHtml = null,
        string $i18nScript = '',
        ?string $pageTitle = null,
    ): string {
        $e     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $pageTitle ?? $t['title'];
        $brand = $siteName !== ''
            ? '<a class="sp-site" href="/">' . $e($siteName) . '</a>'
            : '<a class="sp-site" href="/" aria-label="' . $e($t['home']) . '">' . self::HOME_ICON . '</a>';
        $tip = $tipHtml ?? $e($t['tip']);

        $html = '<!DOCTYPE html><html lang="' . $e($langSet) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . $e($title) . '</title><style>' . self::CSS . '</style></head><body>'
            . '<header class="sp-bar">' . $brand . '</header>'
            . '<main class="sp-main">' . self::ART
            . '<h1 class="sp-title" data-sp-t="title">' . $e($t['title']) . '</h1>'
            . ($tip !== '' ? '<div class="sp-tip"' . ($tipHtml === null ? ' data-sp-t="tip"' : '') . '>' . $tip . '</div>' : '')
            . ($t['retry_after'] !== '' ? '<p class="sp-tip">' . $e($t['retry_after']) . '</p>' : '')
            . '<div class="sp-actions"><a class="sp-btn sp-btn--primary" href="/" data-sp-t="home">' . $e($t['home']) . '</a>'
            . '<button type="button" class="sp-btn" data-sp-action="' . $t['second_action'] . '" data-sp-t="second">' . $e($t['second']) . '</button></div>'
            . '</main>';
        if ($traceId !== '') {
            $html .= '<footer class="sp-foot">' . $e($t['trace_label']) . '：<span id="sp-trace">' . $e($traceId) . '</span>'
                . '<button type="button" class="sp-copy" data-sp-copy data-sp-copied="' . $e($t['copied']) . '">' . $e($t['copy']) . '</button></footer>';
        }

        return $html . '<script>' . self::SCRIPT . $i18nScript . '</script></body></html>';
    }
}
