<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

/**
 * 主题设计预览页的链接改写脚本：预览态 HTML 在 `</body>` 前注入，
 * 捕获阶段监听点击，最近的 `<a>` 若是同源站内链接就补上 `td_preview=1`、`td_theme`、`td_pt`，于是在预览里点任何站内链接都仍以所选主题 +
 * 草稿渲染。空 `href`、`#` 锚点、`javascript:`/`mailto:`/`tel:`/`data:`、跨源、已带 `td_preview` 的链接不改（同 v10）。
 *
 * 与 v10 不同：多补 `td_pt`（v11 预览态必须带有效令牌，`ThemePreviewResolve`）。主题名与令牌按 JSON 输出，`< > & ' "` 一律转 `\uXXXX`，
 * 无论传入什么都不能闭合 `<script>`（调用方传的已是校验过的值，这里不依赖这一点）。
 */
final class PreviewLinkScript
{
    public const ELEMENT_ID = 'mac-preview-links';

    private const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private function __construct()
    {
    }

    /** 在最后一个 `</body>`（不区分大小写）前插入脚本；没有 `</body>` 时原样返回（同 v10）。 */
    public static function inject(string $html, string $theme, string $token): string
    {
        $pos = strripos($html, '</body>');
        if ($pos === false) {
            return $html;
        }

        return substr($html, 0, $pos) . self::script($theme, $token) . substr($html, $pos);
    }

    public static function script(string $theme, string $token): string
    {
        return '<script id="' . self::ELEMENT_ID . '">(function(){'
            . 'var TH=' . json_encode($theme, self::JSON_FLAGS) . ',PT=' . json_encode($token, self::JSON_FLAGS) . ';'
            . 'document.addEventListener("click",function(e){'
            . 'var a=e.target&&e.target.closest?e.target.closest("a"):null;if(!a)return;'
            . 'var h=a.getAttribute("href");if(!h||h.charAt(0)==="#")return;'
            . 'if(/^(javascript:|mailto:|tel:|data:)/i.test(h))return;'
            . 'var u;try{u=new URL(a.href,location.href);}catch(x){return;}'
            . 'if(u.origin!==location.origin)return;'
            . 'if(u.searchParams.get("td_preview"))return;'
            . 'u.searchParams.set("td_preview","1");u.searchParams.set("td_theme",TH);u.searchParams.set("td_pt",PT);'
            . 'a.setAttribute("href",u.pathname+u.search+u.hash);'
            . '},true);'
            . '})();</script>';
    }
}
