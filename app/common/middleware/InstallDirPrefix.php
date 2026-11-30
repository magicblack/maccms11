<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\util\InstallDir;
use Closure;
use think\Request;
use think\Response;

/**
 * 子目录部署的出站前缀。
 *
 * 应用内部照旧产出从站点根开始的路径，本中间件在最外层统一加前缀（install_dir 为 `/` 时什么都不做，响应原样返回）：
 *
 * - `Location` 头：以单个 `/` 开头、还没带前缀的加前缀（所有 301/302，含旧链接跳转）。
 * - `text/html`：`href`/`src`/`action`/`formaction`/`poster`/`data-*`/`srcset` 里以单个 `/` 开头、
 *   还没带前缀的值加前缀；`<head>` 之后注入 {@see bootstrapScript()}：`window.MAC_PATH`（v10 同名）、`window.macPath()`，
 *   并让 `fetch`/`XMLHttpRequest` 与之后插入页面的元素属性同样加前缀——主题 JS 里写死的 `/api/...`、拼出来的链接不用逐个改。
 * - 其它类型（JSON 等）不改写：接口里的地址保持应用相对，前端跳转时用 `macPath()`。
 *
 * 页面缓存在控制器里写入，存的是未加前缀的 HTML；本中间件在外层，改 install_dir 不需要清缓存。
 */
final class InstallDirPrefix
{
    /** 站内地址可能出现的属性；`data-*` 一律算上（默认主题用 `data-url-login`、`data-api-base` 等传地址给 JS）。 */
    private const ATTRIBUTES = 'href|src|action|formaction|poster|data-[a-z0-9_-]+';

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // 只有带 Location 或是 HTML 的响应才需要知道 install_dir：接口的 JSON 响应不读配置，不多一次 Valkey 往返。
        $location    = $response->getHeader('Location');
        $hasLocation = is_string($location) && $location !== '';
        $type        = $response->getHeader('Content-Type');
        $isHtml      = is_string($type) && stripos($type, 'text/html') !== false;
        if (!$hasLocation && !$isHtml) {
            return $response;
        }

        $dir = $request instanceof \app\Request ? $request->installDir() : InstallDir::current();
        if ($dir === InstallDir::ROOT) {
            return $response;
        }

        if ($hasLocation) {
            $response->header(['Location' => InstallDir::prefix($location, $dir)]);
        }

        if ($isHtml) {
            $content = $response->getContent();
            if ($content !== '') {
                // ：v10 片段接口（`ajax_*`）的输出要插进已经注入过脚本的页面，只改属性、不再注入脚本——
                // 用 jQuery `.html()` 之类插入时脚本会再执行一遍，`fetch`/`XMLHttpRequest` 被重复包装。
                $fragment = $request instanceof \app\Request && $request->ajaxTemplate !== null;
                $response->content(self::rewriteHtml($content, $dir, !$fragment));
            }
        }

        return $response;
    }

    public static function rewriteHtml(string $html, string $dir, bool $injectScript = true): string
    {
        $html = (string) preg_replace_callback(
            '/(\s(?:' . self::ATTRIBUTES . ')\s*=\s*)(["\'])(\/(?!\/)[^"\']*)\2/i',
            static fn (array $m): string => $m[1] . $m[2] . InstallDir::prefix($m[3], $dir) . $m[2],
            $html,
        );
        $html = (string) preg_replace_callback(
            '/(\ssrcset\s*=\s*)(["\'])([^"\']*)\2/i',
            static fn (array $m): string => $m[1] . $m[2] . self::rewriteSrcset($m[3], $dir) . $m[2],
            $html,
        );

        if (!$injectScript) {
            return $html;
        }
        $script = '<script>' . self::bootstrapScript($dir) . '</script>';
        $count  = 0;
        $html   = (string) preg_replace('/<head(\s[^>]*)?>/i', '$0' . $script, $html, 1, $count);

        return $count === 0 ? $script . $html : $html;
    }

    private static function rewriteSrcset(string $srcset, string $dir): string
    {
        $candidates = array_map(static function (string $candidate) use ($dir): string {
            $candidate = trim($candidate);
            $parts     = preg_split('/\s+/', $candidate, 2) ?: [$candidate];
            $parts[0]  = InstallDir::prefix($parts[0], $dir);

            return implode(' ', $parts);
        }, explode(',', $srcset));

        return implode(', ', $candidates);
    }

    /**
     * 注入页面的脚本。`macPath()` 的判定与 {@see InstallDir::prefix()} 相同：只处理单个 `/` 开头、还没带前缀的地址。
     */
    public static function bootstrapScript(string $dir): string
    {
        $base = json_encode($dir, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return <<<JS
(function(w,d,b){var h=b.slice(0,-1);function p(u){if(typeof u!=="string"||u.charAt(0)!=="/"||u.charAt(1)==="/")return u;if(u===h||u.indexOf(b)===0||u.indexOf(h+"?")===0||u.indexOf(h+"#")===0)return u;return b+u.slice(1)}w.MAC_PATH=b;w.macPath=p;if(w.fetch){var f=w.fetch;w.fetch=function(i,o){return f.call(this,typeof i==="string"?p(i):i,o)}}var x=w.XMLHttpRequest&&w.XMLHttpRequest.prototype.open;if(x){w.XMLHttpRequest.prototype.open=function(){if(arguments.length>1)arguments[1]=p(arguments[1]);return x.apply(this,arguments)}}var A={href:1,src:1,action:1,formaction:1,poster:1};function ok(n){return A[n]===1||n.indexOf("data-")===0}function fixAttr(e,n){var v=e.getAttribute(n);if(v!==null){var q=p(v);if(q!==v)e.setAttribute(n,q)}}function fix(e){if(!e||e.nodeType!==1||!e.attributes)return;for(var i=e.attributes.length-1;i>=0;i--){var n=e.attributes[i].name;if(ok(n))fixAttr(e,n)}}function walk(e){if(!e||e.nodeType!==1)return;fix(e);var l=e.getElementsByTagName("*");for(var i=0;i<l.length;i++)fix(l[i])}if(w.MutationObserver){new MutationObserver(function(r){for(var i=0;i<r.length;i++){if(r[i].type==="attributes"){if(ok(r[i].attributeName))fixAttr(r[i].target,r[i].attributeName)}else for(var j=0;j<r[i].addedNodes.length;j++)walk(r[i].addedNodes[j])}}).observe(d.documentElement,{childList:true,subtree:true,attributes:true})}})(window,document,{$base});
JS;
    }
}
