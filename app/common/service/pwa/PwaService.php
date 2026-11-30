<?php

declare(strict_types=1);

namespace app\common\service\pwa;

use app\common\service\ConfigService;
use app\common\service\SiteResolver;
use app\common\util\InstallDir;
use think\App;

/**
 * PWA 三件套（manifest / Service Worker / 离线壳页）的内容拼装。
 * 控制器 `app\web\controller\Pwa` 只做转发；本类不读写任何本地状态（只读主题静态资源目录判断 maskable 图标是否存在）。
 *
 * **站点名**：多站时取当前域名对应站点的名称（`$siteId` 来自 `DomainResolve` 写入的 `domainContext['site_id']`，同
 * `SeoMetaService::meta()` 的用法），为空回退全局 `site.name`，仍为空用固定字符串 `maccms`。
 * **manifest 字段与 v10 逐项一致**（`Pwa.php:17-89`）：`short_name` 取站点名前 12 个字符；`id`/`scope` 为安装目录（`/` 或
 * `/a/`，，同 v10 `MAC_PATH`）；`start_url = <安装目录>?utm_source=pwa`；图标地址带安装目录前缀（manifest 是 JSON，不经
 * `InstallDirPrefix` 改写）；`display = standalone`、`handle_links = not-preferred`、`capture_links = none`；
 * `theme_color = #40cc92`、`background_color = #ffffff`；图标 192 与 512 两项，`icon-512-maskable.png` 存在才追加第三项。
 * v10 没有 PWA 后台配置项，常量沿用。
 */
final class PwaService
{
    public const THEME_COLOR      = '#40cc92';
    public const BACKGROUND_COLOR = '#ffffff';
    public const FALLBACK_NAME    = 'maccms';
    public const ICON_DIR         = '/theme/default/images/pwa/';

    /** 离线页文案键（`app/lang/*.php`，九种语言各有真实译文）。 */
    public const OFFLINE_KEYS = ['pwa.offline_title', 'pwa.offline_desc', 'pwa.offline_home', 'pwa.offline_reload'];

    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
        private readonly SiteResolver $siteResolver,
        /** 主题静态资源所在的 `public/` 目录（测试注入临时目录，避免往仓库工作树写文件）；缺省为应用根目录下的 `public/`。 */
        private readonly ?string $publicRoot = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function manifest(?int $siteId, string $dir = InstallDir::ROOT): array
    {
        $name    = $this->siteName($siteId);
        $iconDir = InstallDir::prefix(self::ICON_DIR, $dir);

        $icons = [
            ['src' => $iconDir . 'icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $iconDir . 'icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ];
        $publicRoot = rtrim($this->publicRoot ?? $this->app->getRootPath() . 'public', '/\\');
        if (is_file($publicRoot . str_replace('/', DIRECTORY_SEPARATOR, self::ICON_DIR) . 'icon-512-maskable.png')) {
            $icons[] = ['src' => $iconDir . 'icon-512-maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        return [
            'name'             => $name,
            'short_name'       => mb_substr($name, 0, 12),
            'id'               => $dir,
            'scope'            => $dir,
            'start_url'        => $dir . '?utm_source=pwa',
            'display'          => 'standalone',
            'handle_links'     => 'not-preferred',
            'capture_links'    => 'none',
            'theme_color'      => self::THEME_COLOR,
            'background_color' => self::BACKGROUND_COLOR,
            'icons'            => $icons,
        ];
    }

    /**
     * @return array{content: string, etag: string}
     */
    public function serviceWorker(string $dir = InstallDir::ROOT): array
    {
        $version = substr(sha1(PwaServiceWorkerTemplate::SOURCE), 0, 12);
        $content = str_replace(
            [PwaServiceWorkerTemplate::VERSION_PLACEHOLDER, PwaServiceWorkerTemplate::PATH_PLACEHOLDER],
            [$version, $dir],
            PwaServiceWorkerTemplate::SOURCE,
        );

        return ['content' => $content, 'etag' => '"' . sha1($content) . '"'];
    }

    /**
     * 离线页要用的语言：`?lang=` 只接受 `allow_lang_list` 内的语言码，其余（含缺省）回落站点默认语言。
     */
    public function resolveLang(?string $requested): string
    {
        $allowed = (array) $this->app->config->get('lang.allow_lang_list', []);
        if ($requested !== null && in_array($requested, $allowed, true)) {
            return $requested;
        }

        $default = (string) $this->configService->get('lang')['default'];

        return in_array($default, $allowed, true) ? $default : (string) $this->app->config->get('lang.default_lang', 'zh-Hans');
    }

    /**
     * 离线壳页 HTML：自带内联样式的极简页面（不走 `ThemeRenderer`——主题缺失时它回退 JSON，无法当离线壳缓存），内容与 v10
     * 一致：图标、标题、说明、「返回首页」链接（`/`）与「重新加载」按钮；无外部脚本、无统计埋点、无 SW 注册。
     *
     * @param array{title: string, desc: string, home: string, reload: string} $texts
     */
    public function offlineHtml(string $lang, array $texts): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html><html lang="' . $e($lang) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $e($texts['title']) . '</title>'
            . '<style>html,body{margin:0;height:100%;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:' . self::BACKGROUND_COLOR . ';color:#222}'
            . 'main{min-height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:24px;text-align:center}'
            . 'img{width:96px;height:96px;border-radius:20px;margin-bottom:20px}h1{font-size:20px;margin:0 0 8px}p{margin:0 0 24px;color:#666;font-size:14px}'
            . 'a,button{display:inline-block;margin:0 6px;padding:10px 20px;border-radius:8px;border:1px solid ' . self::THEME_COLOR . ';font-size:14px;cursor:pointer;text-decoration:none}'
            . 'a{background:' . self::THEME_COLOR . ';color:#fff}button{background:#fff;color:' . self::THEME_COLOR . '}</style></head>'
            . '<body><main><img src="' . self::ICON_DIR . 'icon-192.png" alt="">'
            . '<h1>' . $e($texts['title']) . '</h1><p>' . $e($texts['desc']) . '</p>'
            . '<div><a href="/">' . $e($texts['home']) . '</a>'
            . '<button type="button" onclick="location.reload()">' . $e($texts['reload']) . '</button></div></main></body></html>';
    }

    private function siteName(?int $siteId): string
    {
        $site = $siteId !== null ? $this->siteResolver->find($siteId) : null;
        $name = $site   !== null ? trim($site['name']) : '';
        if ($name === '') {
            $name = trim((string) $this->configService->get('site')['name']);
        }

        return $name === '' ? self::FALLBACK_NAME : $name;
    }
}
