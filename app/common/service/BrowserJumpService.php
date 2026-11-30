<?php

declare(strict_types=1);

namespace app\common\service;

use think\Lang;

/**
 * 微信 / QQ 内置浏览器引导页（，v10 `index/controller/Base.php:192` `check_browser_jump()`，
 * 配置 `app.browser_junmp` → v11 `legacy.browser_jump`，出厂关闭）。
 *
 * 判定照 v10 逐字：UA 里 `strpos($agent, 'QQ/')` 为**真值**，或 `strpos($agent, 'MicroMessenger') !== false`。
 * 前者在 `QQ/` 恰好位于 UA 开头（位置 0）时是假值、不触发——这是 v10 的边角，真实 QQ 内置浏览器 UA 以
 * `Mozilla/5.0` 开头所以正常使用不可见，按 #2「不修 v10 自身的问题」照搬，用例钉住。`strpos` 区分大小写。
 *
 * 页面是内置 HTML：v10 引用的 `gw.alicdn.com` 箭头与 Safari 图标改成内联 CSS/SVG，不依赖 jQuery/ClipboardJS，
 * 复制地址用 `navigator.clipboard`，不可用时回退 `execCommand('copy')`。文案走语言包（`browser_jump.*`，九种语言）。
 * 语言包走注入的 `think\Lang` 实例、不用静态门面（同一进程里门面背后的实例可能已被换掉，review-459-l P2-1）。
 * 当前地址写进两处：HTML 属性（`htmlspecialchars`）与内联脚本（`json_encode` 带 `JSON_HEX_*`），都不能被请求里的
 * 引号、尖括号破坏。
 */
final class BrowserJumpService
{
    /**
     * v10 `QQ/` 判定后 QQ 浏览器依次尝试唤起的外部浏览器链接（`{u}` 是当前完整地址，`{u2}` 是去掉协议头的地址）。
     *
     * @var array<int, string>
     */
    private const QQ_SCHEMES = [
        'ucbrowser://{u}',
        'mttbrowser://url={u}',
        'baiduboxapp://browse?url={u}',
        'googlechrome://browse?url={u}',
        'mibrowser:{u}',
        'taobao://{u2}',
        'alipays://platformapi/startapp?appId=20000067&url={u}',
    ];

    public function __construct(private readonly ConfigService $configService, private readonly Lang $lang)
    {
    }

    public function enabled(): bool
    {
        return (bool) ($this->configService->get('legacy')['browser_jump'] ?? false);
    }

    /** v10 UA 判定（见类文档）。 */
    public static function isGuidedAgent(string $userAgent): bool
    {
        return (bool) strpos($userAgent, 'QQ/') || str_contains($userAgent, 'MicroMessenger');
    }

    /**
     * 引导页语言：URL 第一段是已启用的语言前缀时用它，否则站点默认语言（规范 11.2：URL 是语言的唯一权威，
     * cookie / Accept-Language 不参与；本中间件在路由解析之前运行，拿不到 `:lang` 路由变量，所以自己看路径首段）。
     */
    public function resolveLang(string $path): string
    {
        $config  = $this->configService->get('lang');
        $first   = explode('/', trim($path, '/'), 2)[0];
        $enabled = array_map('strval', (array) $config['enabled']);

        return in_array($first, $enabled, true) ? $first : (string) $config['default'];
    }

    /** `$url` 是当前请求的完整地址（v10 `$maccms.http_url`）；`$userAgent` 决定是否输出外部浏览器唤起脚本。 */
    public function renderPage(string $url, string $userAgent, string $lang): string
    {
        $isQq = str_contains($userAgent, 'QQ/');
        $isWx = str_contains($userAgent, 'MicroMessenger');
        // `$this->lang->get($name, [], $range)` 遇到尚未加载的 range 会 `switchLangSet()`，把进程当前语言改掉且不还原；
        // 这里先取完全部文案再把当前语言设回去，渲染引导页不改变调用方的语言状态。
        $previous = $this->lang->getLangSet();
        try {
            $texts = [];
            foreach (['title', 'click_corner', 'safari_open', 'continue_tip', 'avoid_block', 'click_or_copy', 'copy_url_btn', 'copy_ok'] as $key) {
                $texts[$key] = (string) $this->lang->get('browser_jump.' . $key, [], $lang);
            }
        } finally {
            $this->lang->setLangSet($previous);
        }
        $t     = static fn (string $key): string => htmlspecialchars($texts[$key], ENT_QUOTES, 'UTF-8');
        $title = $t('title');

        $hex       = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $urlJs     = (string) json_encode($url, $hex);
        $copiedJs  = (string) json_encode($texts['copy_ok'], $hex);
        $schemesJs = (string) json_encode(self::QQ_SCHEMES, $hex);
        $urlAttr   = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $langAttr  = htmlspecialchars($lang, ENT_QUOTES, 'UTF-8');
        $qqJs      = $isQq ? 'true' : 'false';
        $wxJs      = $isWx ? 'true' : 'false';

        return <<<HTML
<!DOCTYPE html>
<html lang="{$langAttr}">
<head>
<meta charset="UTF-8">
<title>{$title}</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<meta name="format-detection" content="telephone=no">
<meta name="robots" content="noindex, nofollow">
<style>
*{margin:0;padding:0}html,body{height:100%;width:100%;background:#fff}
.top-bar-guidance{background:linear-gradient(#2b2f36,#3a3f48);color:#fff;font-size:18px;line-height:1.8;padding:20px 20px 28px;position:relative}
.top-bar-guidance svg{position:absolute;right:18px;top:-2px;width:34px;height:34px}
.top-bar-guidance p:first-child{padding-top:18px}
#browser{line-height:32px;margin:24px 10px;text-align:center}
.app-download-tip{border-top:1px solid #2466f4;color:#2466f4;font-size:18px;margin:34px auto 0;text-align:center;width:290px;height:0}
.app-download-tip .guidance-desc{background:#fff;display:inline-block;padding:0 5px;position:relative;top:-14px}
.app-download-btn{border:.5px solid #2466f4;border-radius:4px;color:#2466f4;display:block;font-size:18px;height:40px;line-height:40px;margin:18px auto 0;text-align:center;text-decoration:none;width:214px;cursor:pointer}
.mac-browser-copy-tip{background:#266ffa;border-radius:4px;bottom:72px;box-shadow:0 2px 8px rgba(0,0,0,.15);color:#fff;font-size:16px;left:50%;padding:8px 16px;pointer-events:none;position:fixed;transform:translateX(-50%);z-index:99999}
</style>
</head>
<body>
<div class="top-bar-guidance">
<svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17L17 7M9 7h8v8"/></svg>
<p>{$t('click_corner')} <strong>{$t('safari_open')}</strong></p>
<p>{$t('continue_tip')}</p>
</div>
<a style="display:none" href="" id="vurl" rel="noreferrer"></a>
<div id="browser"><p>{$t('avoid_block')}</p></div>
<div class="app-download-tip"><span class="guidance-desc">{$t('click_or_copy')}</span></div>
<a class="app-download-btn" id="copybtn" data-clipboard-text="{$urlAttr}">{$t('copy_url_btn')}</a>
<script>
(function () {
  var url = {$urlJs}, copied = {$copiedJs}, schemes = {$schemesJs}, isQq = {$qqJs}, isWx = {$wxJs};
  function tip() {
    var el = document.createElement('div');
    el.className = 'mac-browser-copy-tip';
    el.textContent = copied;
    document.body.appendChild(el);
    setTimeout(function () { el.parentNode && el.parentNode.removeChild(el); }, 500);
  }
  function legacyCopy() {
    var ta = document.createElement('textarea');
    ta.value = url; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
  }
  document.getElementById('copybtn').addEventListener('click', function () {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).catch(legacyCopy);
    } else { legacyCopy(); }
    tip();
  });
  function openu(u) { var a = document.getElementById('vurl'); a.href = u; a.click(); }
  function openAll() {
    var u2 = url.split('://')[1] || url;
    for (var i = 0; i < schemes.length; i++) {
      openu(schemes[i].split('{u2}').join(u2).split('{u}').join(url));
    }
  }
  if (isQq) {
    openAll();
    document.documentElement.addEventListener('click', openAll);
  } else if (isWx && /Android/.test(navigator.userAgent)) {
    var f = document.createElement('iframe'); f.style.display = 'none'; document.body.appendChild(f);
  }
})();
</script>
</body>
</html>
HTML;
    }
}
