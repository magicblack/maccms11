<?php

declare(strict_types=1);

namespace app\common\twig;

use app\common\service\aichat\AiSearchEntryService;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyConfigApiService;
use app\common\service\pagebuilder\PageBuilderAuthModalConfig;
use app\common\service\pagebuilder\PageBuilderPbFeed;
use app\common\service\seo\SeoModuleIndex;
use app\common\service\seo\SitemapObjectKeys;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplateFilePathGuard;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\ThemeAdsService;
use app\common\service\themedesign\ThemeDesignArtifactBuilder;
use app\common\service\themedesign\ThemeHomepageSections;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\UrlRuleService;
use app\common\util\DisplayText;
use app\common\util\ExternalImageProxy;
use app\common\util\HtmlSanitizer;
use app\common\util\ImageProtocol;
use app\common\util\InstallDir;
use app\common\util\LegacyUploadUrl;
use app\common\util\SocialMeta;
use app\common\util\ThemeDisplayAssetPath;
use app\common\util\ThemeLangPack;
use app\common\util\WallFilter;
use think\facade\Log;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * 前台模板 Twig 扩展：向 Twig 注册 URL 生成函数、主题配置访问函数、
 * 以及若干常用过滤器，让 Twig 模板不需要直接依赖 Service 类就能拿到
 * 页面渲染所需的全局能力。
 *
 * 由 {@see \app\common\util\ThemeRenderer::render()} 在创建 Twig
 * Environment 时实例化并注册，每次渲染请求一个新实例（与 Twig Environment
 * 生命周期一致），不跨请求复用。
 */
final class ThemeExtension extends AbstractExtension implements GlobalsInterface
{
    /** 九种前台语言的自称，键集合 = `config/lang.php` 的 `allow_lang_list`。 */
    private const FRONT_LANG_LABELS = [
        'zh-Hans' => '简体中文',
        'zh-Hant' => '繁體中文',
        'en'      => 'English',
        'ja'      => '日本語',
        'ko'      => '한국어',
        'de'      => 'Deutsch',
        'es'      => 'Español',
        'fr'      => 'Français',
        'pt'      => 'Português',
    ];

    /** @var list<array{code: string, label: string, default: bool}>|null {@see frontLangs()} 的实例内备忘 */
    private ?array $frontLangsMemo = null;

    public function __construct(
        private readonly UrlRuleService $urlRuleService,
        private readonly ThemeDisplayConfigService $themeDisplayConfigService,
        private readonly ConfigService $configService,
        private readonly ?DynamicTemplatePackRegistry $packRegistry = null,
        private readonly ?string $activePack = null,
        private readonly ?string $dynamicPackRoot = null,
        private readonly ?string $builtinThemeRoot = null,
        // ：`ThemeRenderer` 传入的当前站点生效配置（命中站群站点时已合并站点名/关键词/描述）；
        // null 时 `site_config()` 读全局配置（直接 new 本类的调用方不受影响）。
        /** @var array<string, mixed>|null */
        private readonly ?array $siteConfig = null,
        // ：广告位显示判断；null 时 `ads_visible()` 恒为 false、`ad_slot_rows()` 恒为空。
        private readonly ?ThemeAdsService $themeAds = null,
    ) {
    }

    /** @var list<array{0: string, 1: string, 2: array<string, scalar|null>}> 本次渲染内 `theme_lang()` 输出过的 [键, 文案, 占位符]（`theme_lang_meta()` 用） */
    private array $themeLangUsed = [];

    /** 本次渲染内 `ads_visible()` 的结果（一页有多个广告位，会员组只查一次） */
    private ?bool $adsVisible = null;

    /** @var array{hero: bool, order: list<string>}|null 本次渲染内 `home_sections()` 的已发布结果（预览态不缓存） */
    private ?array $homeSections = null;

    /** 本次渲染内 `mac_lazy_placeholder()` 的结果（一页几十张懒加载图，逐次读主题配置会多出上百次 Valkey GET，见 ） */
    private ?string $lazyPlaceholderMemo = null;

    /**
     * 主题全局变量。`maccms` 目前只有 `seo` 一组：
     * `maccms.seo.<vod|art|actor|role|plot>.name/key/des`。页面数据里同名变量优先（Twig 上下文遮蔽全局）。
     *
     * @return array<string, mixed>
     */
    public function getGlobals(): array
    {
        $userConfig = $this->configService->get('user');
        $payConfig  = $this->configService->get('pay');

        return [
            'maccms' => ['seo' => SeoModuleIndex::v10Group($this->configService->get('seo'))],
            // ：后台「自定义参数」（v10 `config('maccms.extra')`，`extra_var` 每行 `键$$$值`），模板 `{{ extra.键 }}`。
            'extra' => LegacyConfigApiService::parseExtraVar((string) $this->configService->get('legacy')['extra_var']),
            // ：AI 搜索开关交给所有主题（不只 v10 兼容主题），只给布尔值、不暴露 ai_search 的其它配置。
            // `ai_sessions_enabled` 还要求 `responses_enabled`（会话才会落库），会话记录类入口看它。
            'ai_search_enabled'   => (new AiSearchEntryService($this->configService))->enabled(),
            'ai_sessions_enabled' => (new AiSearchEntryService($this->configService))->sessionsEnabled(),
            // 会员登录/注册开关（`config.user`）。登录注册弹层出现在任意页面，拿不到 `user/reg` 页的
            // `reg_config`，所以把图形验证码开关和外站登录地址下发给主题；不暴露 user 的其它配置。
            'user_auth_flags' => [
                'reg_open'     => (bool) ($userConfig['status'] ?? true) && (bool) ($userConfig['reg_open'] ?? true),
                'reg_verify'   => (bool) ($userConfig['reg_verify'] ?? false),
                'login_verify' => (bool) ($userConfig['login_verify'] ?? false),
                'external_url' => trim((string) ($userConfig['auth_external_url'] ?? '')),
            ],
            'pay_enabled' => (bool) ($payConfig['enabled'] ?? true),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('theme', [$this, 'theme']),
            // ：PB 懒加载占位（宏无调用方 maccms，不能在宏内拼 path_tpl）
            new TwigFunction('mac_lazy_placeholder', [$this, 'macLazyPlaceholder']),
            new TwigFunction('theme_lang', [$this, 'themeLang'], ['needs_context' => true]),
            new TwigFunction('theme_lang_meta', [$this, 'themeLangMeta'], ['is_safe' => ['html']]),
            new TwigFunction('ads_visible', [$this, 'adsVisible']),
            new TwigFunction('ad_slot_rows', [$this, 'adSlotRows']),
            new TwigFunction('ad_interleave', [$this, 'adInterleave']),
            new TwigFunction('ad_slot_html', [$this, 'adSlotHtml'], ['is_safe' => ['html']]),
            new TwigFunction('ad_code_html', [$this, 'adCodeHtml'], ['is_safe' => ['html']]),
            new TwigFunction('ad_double_html', [$this, 'adDoubleHtml'], ['is_safe' => ['html']]),
            // ：首页搜索框两侧广告位（独立于全站浮层对联）
            new TwigFunction('ad_hero_html', [$this, 'adHeroHtml'], ['is_safe' => ['html']]),
            new TwigFunction('ad_hero_config', [$this, 'adHeroConfig']),
            new TwigFunction('ad_pic_html', [$this, 'adPicHtml'], ['is_safe' => ['html']]),
            new TwigFunction('site_config', [$this, 'siteConfig']),
            new TwigFunction('site_host', [$this, 'siteHost']),
            new TwigFunction('comment_config', [$this, 'commentConfig']),
            new TwigFunction('gbook_config', [$this, 'gbookConfig']),
            new TwigFunction('url_vod', [$this, 'urlVod']),
            new TwigFunction('url_art', [$this, 'urlArt']),
            new TwigFunction('url_manga', [$this, 'urlManga']),
            new TwigFunction('url_actor', [$this, 'urlActor']),
            new TwigFunction('url_role', [$this, 'urlRole']),
            new TwigFunction('url_topic', [$this, 'urlTopic']),
            new TwigFunction('url_website', [$this, 'urlWebsite']),
            new TwigFunction('url_live', [$this, 'urlLive']),
            new TwigFunction('url_play', [$this, 'urlPlay']),
            new TwigFunction('url_down', [$this, 'urlDown']),
            new TwigFunction('url_manga_chapter', [$this, 'urlMangaChapter']),
            new TwigFunction('url_type', [$this, 'urlType']),
            new TwigFunction('url_search', [$this, 'urlSearch']),
            new TwigFunction('asset', [$this, 'assetUrl'], ['needs_context' => true]),
            new TwigFunction('theme_override_css', [$this, 'themeOverrideCss'], ['needs_context' => true]),
            new TwigFunction('mac_theme_override_css_href', [$this, 'macThemeOverrideCssHref'], ['needs_context' => true]),
            new TwigFunction('mac_pb_feed', [$this, 'macPbFeed']),
            new TwigFunction('mac_theme_design', [$this, 'macThemeDesign'], ['needs_context' => true]),
            new TwigFunction('home_sections', [$this, 'homeSections'], ['needs_context' => true]),
            new TwigFunction('front_langs', [$this, 'frontLangs']),
            // ：子目录部署（v10 `MAC_PATH`）。模板里拼进 `style`、内联脚本的站内地址，`InstallDirPrefix` 不改写，要自己加前缀。
            new TwigFunction('install_dir', [InstallDir::class, 'current']),
            // ：详情页的 Open Graph / Twitter Card / JSON-LD
            new TwigFunction('social_meta', [$this, 'socialMeta'], ['needs_context' => true, 'is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('filter_html', [$this, 'filterHtml']),
            new TwigFilter('rich_text', [$this, 'richText'], ['is_safe' => ['html']]),
            new TwigFilter('meta_text', [$this, 'metaText']),
            new TwigFilter('substring', [$this, 'substring']),
            new TwigFilter('friendly_date', [$this, 'friendlyDate']),
            new TwigFilter('friendly_date_i18n', [$this, 'friendlyDateI18n'], ['is_safe' => ['html']]),
            new TwigFilter('em_replace', [$this, 'emReplace']),
            new TwigFilter('img_url', [$this, 'imgUrl']),
            new TwigFilter('install_path', static fn (string $url): string => InstallDir::prefix($url, InstallDir::current())),
            new TwigFilter('content_img_url', [$this, 'contentImgUrl']),
            new TwigFilter('wall_filter', [$this, 'wallFilter'], ['is_safe' => ['html']]),
            new TwigFilter('plain_text', [$this, 'plainText']),
        ];
    }

    /**
     * 主题前台语言包文案：按页面语言（上下文 `lang`，没有时站点默认语言）读
     * `public/theme/default/asset/language/strings_<包>.properties`，缺键回退 `$fallback`（中文原文），`{name}` 占位符按 `$vars` 填。
     * 见 {@see ThemeLangPack}、`docs/contracts/theme-data.md`「主题文案函数」。
     *
     * @param array<string, mixed>        $context
     * @param array<string, scalar|null> $vars
     */
    public function themeLang(array $context, string $key, string $fallback, array $vars = []): string
    {
        $lang = $context['lang'] ?? null;
        if (!is_string($lang) || $lang === '') {
            $lang = (string) $this->configService->get('lang')['default'];
        }
        $dir  = ($this->builtinThemeRoot ?? root_path() . 'public' . DIRECTORY_SEPARATOR . 'theme') . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR . 'asset' . DIRECTORY_SEPARATOR . 'language';
        $text = ThemeLangPack::get($dir, $lang, $key, $fallback, $vars);

        $this->themeLangUsed[] = [$key, $text, $vars];

        return $text;
    }

    /**
     * 跟在 `</title>` 后输出：本页 `theme_lang()` 用过的 [键, 文案, 占位符]。不带语言前缀的页面（会员中心、登录页）服务端只出一种语言，
     * `lang-switch.js` 按访客选的语言把标题里的这些文案换成对应译文。
     * 会员中心页自  起由 `MemberPageController::baseEnvelope()` 按 `content_lang` cookie 注入 `lang`
     * （规范 11.2 v2.11 窄例外：无前缀且不进入页面缓存），其余无前缀页仍只出默认语言。
     */
    public function themeLangMeta(): string
    {
        if ($this->themeLangUsed === []) {
            return '';
        }

        return '<meta name="mac-title-lang" content="' . htmlspecialchars((string) json_encode($this->themeLangUsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * 取主题呈现配置（33 个分组）。传分组名返回该分组值，不传返回全部。
     *
     * @return array<string, mixed>
     */
    public function theme(?string $group = null): mixed
    {
        $all = $this->themeDisplayConfigService->getPublic();
        if ($group === null) {
            return $all;
        }

        return $all[$group] ?? [];
    }

    /**
     * PB 懒加载 `src` 占位图：有 `theme.lazy` 时与 default 主题一致走 `img_url` + `install_path`；
     * 未配置时回落当前主题包的共享电视机图 `page-builder-components/_shared/img/cover-fallback.svg`
     *（与 runtime 破图回退同图）。宏内读不到调用方 `maccms.path_tpl`，故在此解析包路径。
     */
    public function macLazyPlaceholder(): string
    {
        // 单请求备忘：`ThemeExtension` 每次渲染新建（{@see ThemeRenderer::render()}），请求内配置不会变；
        // 每个 `<img>` 都调一次本函数，不备忘等于每张图多 4 次 Valkey GET。
        if ($this->lazyPlaceholderMemo !== null) {
            return $this->lazyPlaceholderMemo;
        }

        $lazy = $this->themeDisplayConfigService->getPublic()['lazy'] ?? '';
        if (is_string($lazy) && ($lazy = trim($lazy)) !== '') {
            return $this->lazyPlaceholderMemo = InstallDir::prefix($this->imgUrl($lazy), InstallDir::current());
        }

        $pack = $this->activePack;
        if (!is_string($pack) || $pack === '') {
            $pack = (string) ($this->configService->get('template')['active'] ?? 'default');
        }
        if ($pack === '') {
            $pack = 'default';
        }

        return $this->lazyPlaceholderMemo = InstallDir::prefix(
            rtrim($this->pathTplForPack($pack), '/') . '/page-builder-components/_shared/img/cover-fallback.svg',
            InstallDir::current(),
        );
    }

    /** 与 {@see \app\common\util\ThemeRenderer} 的 path_tpl 规则一致（预览 / 动态包 / 内建）。 */
    private function pathTplForPack(string $pack): string
    {
        try {
            $request = app()->request;
            if (is_object($request) && ($request->themeDesignPreview ?? null) !== null) {
                return '/td-pkg-asset/' . rawurlencode($pack) . '/';
            }
        } catch (\Throwable) {
            // CLI / 单测无 request 时走内建路径
        }

        if ($this->packRegistry !== null && $this->packRegistry->exists($pack)) {
            $version = $this->packRegistry->currentVersion($pack);
            $base    = SitemapObjectKeys::publicBaseUrl();
            if ($version !== null && $base !== null) {
                return rtrim($base, '/') . '/' . rtrim(TemplatePackageKeys::fileKey($pack, $version, ''), '/') . '/';
            }
        }

        return '/theme/' . $pack . '/';
    }

    /** 全站广告开关是否对当前访客生效。 */
    public function adsVisible(): bool
    {
        return $this->adsVisible ??= ($this->themeAds?->visible() ?? false);
    }

    /**
     * 结构化广告位当前该显示的行。
     *
     * @return array<int, array<string, string>>
     */
    public function adSlotRows(string $slot): array
    {
        return $this->themeAds?->slotRows($slot) ?? [];
    }

    /**
     * 轮播内容与广告均匀插页（见 {@see ThemeAdsService::interleaveCarousel()}）。
     *
     * @param list<mixed>               $items
     * @param list<array<string, mixed>> $ads
     *
     * @return list<array{kind: 'item'|'ad', item?: mixed, ad?: array<string, mixed>}>
     */
    public function adInterleave(array $items, array $ads = []): array
    {
        return ThemeAdsService::interleaveCarousel($items, $ads);
    }

    /**
     * 结构化广告位每行的「图片 + 跳转」HTML，下标与 {@see self::adSlotRows()} 对应（见 {@see ThemeAdsService::slotRowHtml()}）。
     * 供 `code` 列可写的位（`bottom`/`sitejs`）在没填代码时改用图片。
     *
     * @return array<int, string>
     */
    public function adSlotHtml(string $slot): array
    {
        // 底飘全宽铺满（PC 不再限宽居中）；高度仍由 CSS `--pb-bottom-float-ad-max` 约束。
        return $this->themeAds?->rowHtmlList($this->adSlotRows($slot), $this->imgUrl(...)) ?? [];
    }

    /**
     * `ads.<slot>` 最终要输出的 HTML（代码优先、图片兜底，见 {@see ThemeAdsService::slotCodeHtml()}）。
     * 未注入广告服务时直接回落到代码，保持老行为。
     */
    public function adCodeHtml(string $slot): string
    {
        $ads = $this->theme('ads');
        if ($this->themeAds === null) {
            $group = $ads[$slot] ?? null;

            return is_array($group) && is_scalar($group['content'] ?? null) ? (string) $group['content'] : '';
        }

        return ThemeAdsService::slotCodeHtml($ads, $slot, $this->imgUrl(...));
    }

    /**
     * PC/移动端广告图 HTML：互退；两端不同时输出 `<picture>`。
     * `$url` 为空时只输出图片（模板外层自己包 `<a>`）；非空时包带 `rel=nofollow` 的链接。
     */
    public function adPicHtml(
        string $pic = '',
        string $picMobile = '',
        string $url = '',
        string $note = '',
        string $height = '',
        bool $fillContainer = false,
    ): string {
        return ThemeAdsService::rowHtml([
            'image'        => $pic,
            'image_mobile' => $picMobile,
            'url'          => $url,
            'note'         => $note,
            'height'       => $height,
        ], $this->imgUrl(...), 0, $fillContainer);
    }

    /**
     * 对联广告某一侧的输出（代码优先、本侧图片次之、公共图片兜底，见 {@see ThemeAdsService::doubleHtml()}）。
     */
    public function adDoubleHtml(string $side): string
    {
        $ads   = $this->theme('ads');
        $group = $ads['double'] ?? null;
        if (!is_array($group)) {
            return '';
        }
        if ($this->themeAds === null) {
            return is_scalar($group['content']) ? (string) $group['content'] : '';
        }

        return ThemeAdsService::doubleHtml($group, $side === 'right' ? 'right' : 'left', $this->imgUrl(...));
    }

    /**
     * 首页搜索框两侧广告位的有效配置：开关与两侧容器尺寸。
     *
     * 只看 `ads.hero`：没配过 hero 时 `on` 为 false，模板不渲染两侧容器，搜索框保持无广告的布局。
     * 不再回落 `ads.double`（右侧浮层对联的广告不应出现在搜索框两侧）。
     *
     * 模板只读这一个函数，「是否配过 hero」的判定只留在 PHP 一处（{@see self::heroGroup()}）。
     *
     * @return array{on: bool, w: string, h: string}
     */
    public function adHeroConfig(): array
    {
        $group = $this->heroGroup();

        return [
            'on' => $group !== null && $this->adsVisible() && (bool) ($group['btn'] ?? false),
            'w'  => $this->adSize($group['w'] ?? null, '160px'),
            'h'  => $this->adSize($group['h'] ?? null, '160px'),
        ];
    }

    /**
     * 首页搜索框某一侧的广告输出。只输出 `ads.hero`；未配置时返回空串。
     */
    public function adHeroHtml(string $side): string
    {
        $group = $this->heroGroup();
        if ($group === null) {
            return '';
        }
        if ($this->themeAds === null) {
            return is_scalar($group['content'] ?? null) ? (string) $group['content'] : '';
        }

        return ThemeAdsService::doubleHtml($group, $side === 'right' ? 'right' : 'left', $this->imgUrl(...));
    }

    /**
     * 取首页搜索框两侧广告的分组：`ads.hero` 里至少有一个非空内容（图/代码，纯空白按没配）才返回，否则 null。
     *
     * @return array<string, mixed>|null
     */
    private function heroGroup(): ?array
    {
        $ads  = $this->theme('ads');
        $hero = is_array($ads['hero'] ?? null) ? $ads['hero'] : [];
        foreach (['content', 'pic', 'pic_mobile', 'pic_left', 'pic_left_mobile', 'pic_right', 'pic_right_mobile'] as $key) {
            // 手改库塞进数组等非标量值时按「没配」处理，避免 Array to string conversion 警告
            if (is_scalar($hero[$key] ?? null) && trim((string) $hero[$key]) !== '') {
                return $hero;
            }
        }

        return null;
    }

    /** 后台填的尺寸值（如 `140px`）；空值用回落值。 */
    private function adSize(mixed $value, string $fallback): string
    {
        $size = is_scalar($value) ? trim((string) $value) : '';

        return $size !== '' ? $size : $fallback;
    }

    /**
     * 前台语言菜单：`lang.enabled` 里的语言，按配置顺序，默认语言排第一；名称用各语言自称
     * （与当前页面语言无关，访客才认得出自己的语言）。只有一种语言时返回单项，模板据此不渲染菜单。
     * 点选走 `GET /lang/switch?to=<code>&back=<当前路径>`，由服务端 302 到带前缀的地址。
     *
     * @return list<array{code: string, label: string, default: bool}>
     */
    public function frontLangs(): array
    {
        // ：kanju 的 `T.t` 宏在页面没传 `lang` 时每次调用都读一次本函数取站点默认语言，一页数百次；
        // 每次渲染一个新实例（见类文档），按实例备忘，否则每次都是一次 `ConfigService::get('lang')`（两次 Valkey 往返）。
        return $this->frontLangsMemo ??= $this->buildFrontLangs();
    }

    /**
     * @return list<array{code: string, label: string, default: bool}>
     */
    private function buildFrontLangs(): array
    {
        $lang    = $this->configService->get('lang');
        $default = (string) ($lang['default'] ?? '');
        $codes   = array_values(array_unique(array_filter(
            [$default, ...array_values((array) ($lang['enabled'] ?? []))],
            static fn (mixed $code): bool => is_string($code) && isset(self::FRONT_LANG_LABELS[$code]),
        )));

        return array_map(
            static fn (string $code): array => ['code' => $code, 'label' => self::FRONT_LANG_LABELS[$code], 'default' => $code === $default],
            $codes,
        );
    }

    /**
     * 取站点配置（ConfigService 的 `site` scope）。
     *
     * @return array<string, mixed>
     */
    public function siteConfig(): array
    {
        return $this->siteConfig ?? $this->configService->get('site');
    }

    /**
     * 当前站点域名（主题 hero / 顶栏的品牌字标）。
     *
     * 优先取 `site.url` 的 host（不输出协议、端口和子目录安装路径），
     * 未配置时回退当前请求 Host——主题里不再写死 `maccms.ai`。
     */
    public function siteHost(): string
    {
        $url = trim((string) ($this->siteConfig()['url'] ?? ''));
        if ($url !== '' && preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) !== 1) {
            // 兼容后台存的是裸域名（`example.com`）或协议相对地址（`//example.com`）。
            $url = '//' . ltrim($url, '/');
        }
        $host = $url !== '' ? (string) parse_url($url, PHP_URL_HOST) : '';

        return $host !== '' ? $host : (string) request()->host();
    }

    /**
     * 评论功能开关与表单选项（`config.comment`，对齐 v10 模板里的 `$comment` /
     * `$GLOBALS['config']['comment']`）。`status=false` 时前台不渲染评论区块。
     * `pagesize`：每页条数，评论页与 `comment_block` 的分页都读它。
     *
     * @return array{status: bool, login: bool, verify: bool, pagesize: int}
     */
    public function commentConfig(): array
    {
        $cfg = $this->configService->get('comment');

        return [
            'status'   => (bool) ($cfg['status'] ?? true),
            'login'    => (bool) ($cfg['login'] ?? false),
            'verify'   => (bool) ($cfg['verify'] ?? false),
            'pagesize' => max(1, (int) ($cfg['pagesize'] ?? 20)),
        ];
    }

    /**
     * 留言板开关与表单选项（`config.gbook`，对齐 v10 模板里的
     * `$GLOBALS['config']['gbook']`，）。`status=false` 时会员中心
     * 「联系我们」与播放页「报错」入口不渲染。
     *
     * @return array{status: bool, login: bool, verify: bool, content_max_len: int, pagesize: int}
     */
    public function gbookConfig(): array
    {
        $cfg = $this->configService->get('gbook');

        return [
            'status'          => (bool) ($cfg['status'] ?? true),
            'login'           => (bool) ($cfg['login'] ?? false),
            'verify'          => (bool) ($cfg['verify'] ?? false),
            'content_max_len' => (int) ($cfg['content_max_len'] ?? 500),
            'pagesize'        => max(1, (int) ($cfg['pagesize'] ?? 20)),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlVod(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('vod', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlArt(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('art', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlManga(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('manga', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlActor(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('actor', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlRole(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('role', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlTopic(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('topic', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlWebsite(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('website', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlLive(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('live', array_merge(['id' => $id], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlPlay(int|string $id, int|string $sid, int|string $nid, array $params = []): string
    {
        return $this->urlRuleService->build('play', array_merge([
            'id'  => $id,
            'sid' => $sid,
            'nid' => $nid,
        ], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlDown(int|string $id, int|string $sid, int|string $nid, array $params = []): string
    {
        return $this->urlRuleService->build('down', array_merge([
            'id'  => $id,
            'sid' => $sid,
            'nid' => $nid,
        ], $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function urlMangaChapter(int|string $id, array $params = []): string
    {
        return $this->urlRuleService->build('manga_chapter', array_merge(['id' => $id], $params));
    }

    /**
     * 分类页 URL。`$filters` 是分类筛选条件（year/area/class 等），
     * 拼到 URL 的 query string 里。
     *
     * @param array<string, mixed>  $typeRow  分类行（至少含 `en` 键）
     * @param array<string, string> $filters
     */
    public function urlType(array $typeRow, array $filters = []): string
    {
        $base = $this->urlRuleService->buildTypeLink((string) ($typeRow['en'] ?? ''));
        if ($filters === []) {
            return $base;
        }

        return $base . '?' . http_build_query($filters);
    }

    /**
     * 搜索页 URL。
     *
     * @param array<string, string> $params 如 ['wd' => '关键词', 'by' => 'hits']
     */
    public function urlSearch(array $params = []): string
    {
        $qs = http_build_query($params);

        return $qs === '' ? '/search' : '/search?' . $qs;
    }

    /**
     * 主题静态资源 URL。输入相对路径，输出带**当前生效模板包**前缀的完整路径。
     *
     * - 内建包：`asset('css/head.css')` → `/theme/{包名}/asset/css/head.css`（出厂 `default` 时与改前逐字节一致）；
     * - 动态包（市场 / 在线编辑发布的模板，文件在对象存储）：`{公开基址}/templates/{dir}/files/{version}/asset/{path}`；公开基址未配置、
     *   或取不到当前版本时回落到内建路径并记 warning，不抛错。
     *
     * 当前包取自本次请求的 `activeTemplatePack`（构造时传入），缺省读 `template.active`；版本号来自动态包索引（整表缓存，不触达对象存储）。
     *
     * （作者裁定 B）：设计器 / AI 生成的动态包是内建包模板的克隆，包里没有内建包放在 `public/theme/{包}/` 的静态资源。
     * 渲染时（`ThemeRenderer` 传入本地只读镜像根 `$dynamicPackRoot`）若镜像里没有 `asset/{path}`，回落到内建路径
     * `/theme/{内建包}/asset/{path}`：内建包 `default` 优先、其余按字母序，取第一个在 `public/theme/{包}/asset/` 下真有该文件的；
     * 都没有则维持对象存储地址。`path` 不是安全相对路径（含 `..`、反斜杠、绝对路径）时不做任何文件探测。
     */
    /**
     * @param array<string, mixed>|string $context Twig 传入 context；单测可只传 path 字符串。
     */
    public function assetUrl(array|string $context, ?string $path = null): string
    {
        if (is_string($context)) {
            $path    = $context;
            $context = [];
        }
        $path     = (string) $path;
        $relative = ltrim($path, '/');
        $pack     = $this->activePack ?? (string) $this->configService->get('template')['active'];
        if ($pack === '') {
            $pack = 'default';
        }

        $previewPackUrl = $this->previewPackAssetUrl($context, $pack, $relative);
        if ($previewPackUrl !== null) {
            return $previewPackUrl;
        }

        if ($this->packRegistry !== null && $this->packRegistry->exists($pack)) {
            if ($this->dynamicPackRoot !== null
                && TemplateFilePathGuard::isSafeRelpath($relative)
                && is_file($this->dynamicPackRoot . '/' . $relative)) {
                $version = $this->packRegistry->currentVersion($pack);
                $base    = SitemapObjectKeys::publicBaseUrl();
                if ($version !== null && $base !== null) {
                    return $base . '/' . TemplatePackageKeys::fileKey($pack, $version, $relative);
                }
            }

            $fallback = $this->builtinFallbackAsset($relative, $pack);
            if ($fallback !== null) {
                return $fallback;
            }

            $version = $this->packRegistry->currentVersion($pack);
            $base    = SitemapObjectKeys::publicBaseUrl();
            if ($version !== null && $base !== null) {
                return $base . '/' . TemplatePackageKeys::fileKey($pack, $version, 'asset/' . $relative);
            }
            Log::warning('asset(): 动态模板包 ' . $pack . ' 缺少公开基址或当前版本，回落到内建路径');
        }

        return '/theme/' . $pack . '/asset/' . $relative;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function previewPackAssetUrl(array $context, string $pack, string $relative): ?string
    {
        $preview = $context['theme_design_preview'] ?? null;
        if (!is_array($preview) || $this->dynamicPackRoot === null) {
            return null;
        }
        if (!TemplateFilePathGuard::isSafeRelpath($relative) || !is_file($this->dynamicPackRoot . '/' . $relative)) {
            return null;
        }
        if (!str_starts_with($relative, 'page-builder-components/')
            && !str_starts_with($relative, 'asset/')) {
            return null;
        }

        $theme = (string) ($preview['theme'] ?? $pack);
        $token = $this->themeDesignPreviewToken();
        if ($token === null) {
            return null;
        }

        $qs = http_build_query([
            'td_preview' => '1',
            'td_theme'   => $theme,
            'td_pt'      => $token,
        ]);

        return '/td-pkg-asset/' . rawurlencode($theme) . '/' . str_replace('%2F', '/', rawurlencode($relative)) . '?' . $qs;
    }

    /**
     * 预览令牌：`ThemePreviewResolve` 剥离 GET 前写入请求；子资源请求可读 Cookie。
     */
    private function themeDesignPreviewToken(): ?string
    {
        $req   = request();
        $token = $req->themeDesignPreviewToken ?? null;
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $token = $req->get('td_pt');
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $token = $req->cookie('td_pt');
        if (is_string($token) && $token !== '') {
            return $token;
        }

        return null;
    }

    /** 动态包镜像里缺 `asset/{$relative}` 时的内建回落地址（见 {@see assetUrl()}）；不需要回落时返回 null。 */
    private function builtinFallbackAsset(string $relative, string $pack): ?string
    {
        if ($this->dynamicPackRoot === null || $this->builtinThemeRoot === null || !TemplateFilePathGuard::isSafeRelpath('asset/' . $relative)) {
            return null;
        }
        if (is_file($this->dynamicPackRoot . '/asset/' . $relative)) {
            return null;
        }

        $builtins = [];
        foreach (scandir($this->builtinThemeRoot) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && is_dir($this->builtinThemeRoot . '/' . $name)) {
                $builtins[] = $name;
            }
        }
        sort($builtins);
        usort($builtins, static fn (string $a, string $b): int => ($b === 'default') <=> ($a === 'default'));
        // ：内建包的覆盖层版本（如 kanju）先找自己的 `public/theme/{pack}/asset/`——两个内建包有同名资源
        // （`css/ai-chat.css`）时不能拿到 default 那份。
        usort($builtins, static fn (string $a, string $b): int => ($b === $pack) <=> ($a === $pack));
        foreach ($builtins as $name) {
            if (is_file($this->builtinThemeRoot . '/' . $name . '/asset/' . $relative)) {
                return '/theme/' . $name . '/asset/' . $relative;
            }
        }

        return null;
    }

    /**
     * Page Builder 组件取数（B 段，对齐 v10 `mac_pb_feed`）。
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macPbFeed(array $args = []): array
    {
        return (new PageBuilderPbFeed())->fetch($args);
    }

    /**
     * v10 `mac_theme_design()`：导航/Logo 等主题设计器配置（预览读草稿，否则空壳）。
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function macThemeDesign(array $context): array
    {
        $preview = $context['theme_design_preview'] ?? null;
        if (is_array($preview) && isset($preview['draft']) && is_array($preview['draft'])) {
            return $this->themeDesignShapeFromConfig($preview['draft']);
        }

        $published = $this->publishedDesign();
        if ($published !== []) {
            return $this->themeDesignShapeFromConfig($published);
        }

        return $this->themeDesignShapeFromConfig([]);
    }

    /**
     * ：主题设计器「首页板块」的渲染计划（见 {@see ThemeHomepageSections::plan()}）。
     * 预览态读上下文里的草稿；否则读当前包的 {@see ThemeDesignArtifactBuilder::JSON_PATH}（取法同 {@see overrideCssFile()}），
     * 读不到或解析失败按未配置处理。
     *
     * @param array<string, mixed> $context
     *
     * @return array{hero: bool, order: list<string>}
     */
    public function homeSections(array $context): array
    {
        $preview = $context['theme_design_preview'] ?? null;
        if (is_array($preview) && isset($preview['draft']) && is_array($preview['draft'])) {
            return ThemeHomepageSections::plan($preview['draft']['homepage']['sections'] ?? null);
        }

        return $this->homeSections ??= ThemeHomepageSections::plan($this->publishedDesign()['homepage']['sections'] ?? null);
    }

    /**
     * ：全站登录 / 找回密码弹窗配置，给模板变量 `auth_modal`（v10 `All.php:251` + `PageBuilderKit::resolveAuthModalConfigForFront:1144`）。
     * 预览态读草稿，否则读当前包的 {@see ThemeDesignArtifactBuilder::JSON_PATH}；缺项补 kit 默认（{@see PageBuilderAuthModalConfig::merge()}）。
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, array<string, string>>
     */
    public function authModal(array $context): array
    {
        $preview = $context['theme_design_preview'] ?? null;
        $stored  = is_array($preview) && isset($preview['draft']) && is_array($preview['draft'])
            ? ($preview['draft']['auth_modal'] ?? null)
            : ($this->publishedDesign()['auth_modal'] ?? null);

        return PageBuilderAuthModalConfig::merge(is_array($stored) ? $stored : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedDesign(): array
    {
        if ($this->dynamicPackRoot !== null) {
            $file = $this->dynamicPackRoot . '/' . ThemeDesignArtifactBuilder::JSON_PATH;
        } else {
            $pack = $this->activePack ?? (string) $this->configService->get('template')['active'];
            if ($this->builtinThemeRoot === null || !TemplateFilePathGuard::isSafeRelpath($pack)) {
                return [];
            }
            $file = $this->builtinThemeRoot . '/' . $pack . '/' . ThemeDesignArtifactBuilder::JSON_PATH;
        }
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function themeDesignShapeFromConfig(array $config): array
    {
        $attribute = isset($config['attributes']) && is_array($config['attributes']) ? $config['attributes'] : [];

        return [
            'navbar'             => isset($config['navbar']) && is_array($config['navbar']) ? $config['navbar'] : ['type_ids' => []],
            'footer'             => isset($config['footer']) && is_array($config['footer']) ? $config['footer'] : ['links' => []],
            'logo'               => $this->themeDesignScalar($config, $attribute, 'logo'),
            'footer_copyright'   => $this->themeDesignScalar($config, $attribute, 'footer_copyright'),
            'default_avatar'     => $this->themeDesignScalar($config, $attribute, 'default_avatar'),
            'channel_chip_limit' => $this->channelChipLimit($config),
        ];
    }

    /**
     * ：频道条二级 chip 的显示上限取「首页 channel_strip 区块」的配置，
     * 固定页（地图/最近更新/留言板等 starter）据此与首页保持一致，不再各自写死数量。
     *
     * 草稿把首页放在 `homepage.page`，发布产物另有 `pages.index/index` 镜像；两处都读。
     * 没配过或值不合法时返回 0，由模板回退到组件默认值。
     *
     * @param array<string, mixed> $config
     */
    private function channelChipLimit(array $config): int
    {
        $candidates = [
            $config['homepage']['page']['regions']['channel']     ?? null,
            $config['pages']['index/index']['regions']['channel'] ?? null,
        ];

        foreach ($candidates as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $block) {
                if (!is_array($block) || ($block['component'] ?? '') !== 'channel_strip') {
                    continue;
                }
                $limit = $block['props']['chip_limit'] ?? null;
                if (is_numeric($limit) && (int) $limit >= 3 && (int) $limit <= 20) {
                    return (int) $limit;
                }
            }
        }

        return 0;
    }

    /**
     * 草稿用 `attributes.logo`；发布产物 {@see ThemeDesignArtifactBuilder::buildDesignJson()} 用顶层 `logo`。
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $attribute
     */
    private function themeDesignScalar(array $config, array $attribute, string $key): string
    {
        $value = '';
        if (isset($attribute[$key]) && is_scalar($attribute[$key])) {
            $value = (string) $attribute[$key];
        } elseif (isset($config[$key]) && is_scalar($config[$key])) {
            $value = (string) $config[$key];
        }

        // ：本 issue 之前存下的草稿 / 发布稿可能是带旧域名的上传地址，读出时同样收成键，交给 img_url 按当前磁盘拼
        return $key === 'footer_copyright' ? $value : LegacyUploadUrl::canonicalUploadReference($value);
    }

    /**
     * ：主题设计产物（{@see ThemeDesignArtifactBuilder::CSS_PATH}）给模板内联输出用。
     *
     * - 预览态（上下文有 `theme_design_preview.override_css`，`ThemeRenderer` 只在设计器预览令牌校验通过时注入）返回草稿现算样式；
     * - 否则读当前包的覆盖样式：动态包读本地只读镜像，内建包读 `public/theme/{包}/`；没有返回空串。
     *
     * 内联而不 `<link>` 到对象存储：前台渲染不以对象存储公开读为前提。输出前把 `<` 换成 CSS 转义 `\3c `
     * （CSS 里 `<` 只可能出现在字符串 / 注释中，转义后语义不变），包内文件可被在线编辑或来自市场，不能让它用 `</style>` 截断后注入标签。
     *
     * @param array<string, mixed> $context
     */
    public function themeOverrideCss(array $context): string
    {
        $css = $this->themeOverrideCssRaw($context);

        return str_replace('<', '\\3c ', $css);
    }

    /**
     * v10 `mac_theme_override_css_href()`：PB 壳用 `<link>` 引用覆盖样式（非内联）。
     *
     * @param array<string, mixed> $context
     */
    public function macThemeOverrideCssHref(array $context): string
    {
        if (!$this->themeOverrideCssAvailable($context)) {
            return '';
        }

        $relative = ThemeDesignArtifactBuilder::CSS_PATH;
        $pack     = $this->activePack ?? (string) $this->configService->get('template')['active'];
        if ($pack === '') {
            $pack = 'default';
        }

        $previewPackUrl = $this->previewPackAssetUrl($context, $pack, $relative);
        if ($previewPackUrl !== null) {
            return $previewPackUrl;
        }

        if ($this->dynamicPackRoot !== null
            && TemplateFilePathGuard::isSafeRelpath($relative)
            && is_file($this->dynamicPackRoot . '/' . $relative)
            && $this->packRegistry !== null) {
            $version = $this->packRegistry->currentVersion($pack);
            $base    = SitemapObjectKeys::publicBaseUrl();
            if ($version !== null && $base !== null) {
                return $base . '/' . TemplatePackageKeys::fileKey($pack, $version, $relative);
            }
        }

        $maccms = $context['maccms'] ?? null;
        if (is_array($maccms) && isset($maccms['path_tpl']) && is_string($maccms['path_tpl'])) {
            return rtrim($maccms['path_tpl'], '/') . '/asset/css/theme-override.css';
        }

        return '/theme/' . $pack . '/asset/css/theme-override.css';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function themeOverrideCssAvailable(array $context): bool
    {
        return trim($this->themeOverrideCssRaw($context)) !== '';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function themeOverrideCssRaw(array $context): string
    {
        $preview = $context['theme_design_preview'] ?? null;
        if (is_array($preview) && isset($preview['override_css']) && is_string($preview['override_css'])) {
            return $preview['override_css'];
        }

        $file = $this->overrideCssFile();
        if ($file !== null && is_file($file)) {
            return (string) file_get_contents($file);
        }

        return '';
    }

    private function overrideCssFile(): ?string
    {
        if ($this->dynamicPackRoot !== null) {
            return $this->dynamicPackRoot . '/' . ThemeDesignArtifactBuilder::CSS_PATH;
        }

        $pack = $this->activePack ?? (string) $this->configService->get('template')['active'];
        if ($this->builtinThemeRoot === null || !TemplateFilePathGuard::isSafeRelpath($pack)) {
            return null;
        }

        return $this->builtinThemeRoot . '/' . $pack . '/' . ThemeDesignArtifactBuilder::CSS_PATH;
    }

    /**
     * ：搜索词回显防墙（v10 `app.wall_filter`，见 {@see WallFilter}）。用在 v10 默认模板回显 `$param.wd` 的位置
     * （结果标题、搜索框 `value`），链接参数不用。输出已是安全 HTML：编码模式是纯实体，其余模式这里转义。
     */
    public function wallFilter(mixed $value): string
    {
        $out = WallFilter::apply(is_scalar($value) ? (string) $value : '', (int) $this->configService->get('search')['wall_filter']);

        return $out instanceof Markup ? (string) $out : htmlspecialchars((string) $out, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function filterHtml(string $str): string
    {
        return strip_tags($str);
    }

    /**
     * 可能是 HTML、也可能是纯文本的正文：含标签时按 HTML 输出，
     * 但经 {@see HtmlSanitizer::purify()} 白名单净化（该列写入时不净化，v10 采集与编辑器的数据原样入库）；
     * 不含标签时转义后把换行转成 `<br>`。
     */
    public function richText(string $str): string
    {
        if ($str === strip_tags($str)) {
            return nl2br(htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        }

        return HtmlSanitizer::purify($str);
    }

    /**
     * 详情页的 Open Graph / Twitter Card / JSON-LD。页面地址取上下文 `page.canonical`，
     * 封面先经 `img_url`；站内路径补安装目录后接上当前站点生效的 `site.url` 的协议、主机与端口。
     *
     * @param array<string, mixed> $context
     */
    public function socialMeta(array $context, string $kind, string $title, string $description, string $image = ''): string
    {
        $origin = SocialMeta::siteBase((string) ($this->siteConfig()['url'] ?? ''));
        $dir    = InstallDir::current();
        $abs    = static fn (string $u): string => $u === '' ? '' : SocialMeta::absolute(InstallDir::prefix($u, $dir), $origin);
        $page   = $context['page'] ?? null;
        $url    = $abs(is_array($page) && is_string($page['canonical'] ?? null) ? $page['canonical'] : '');
        $img    = $abs($image === '' ? '' : $this->imgUrl($image));

        return SocialMeta::render($kind, $title, $description, $url, $img);
    }

    /**
     * `plain_text` 过滤器：v10 迁来的简介常为 NULL，`art_row.twig` 等没写 `|default('')` 的调用点
     * 直接把 NULL 交给 {@see DisplayText::plain()}，严格类型下 TypeError 整页 500。NULL 与非标量一律当空串。
     */
    public function plainText(mixed $value): string
    {
        return DisplayText::plain(is_scalar($value) ? (string) $value : '');
    }

    /**
     * `<meta>` 属性用的纯文本：先经 {@see HtmlSanitizer::purify()} 去掉 `<script>`/`<style>` 连同内容，再去标签、
     * 实体解码、压空白后截 `$length` 字。输出仍走自动转义。只用 `striptags` 会把脚本正文留在描述里。
     */
    public function metaText(string $str, int $length = 150): string
    {
        return SocialMeta::plain(HtmlSanitizer::purify($str), $length);
    }

    /**
     * 多字节安全的字符串截取。
     */
    public function substring(string $str, int $length, int $start = 0): string
    {
        return mb_substr($str, $start, $length, 'UTF-8');
    }

    /**
     * 人类友好日期：刚刚、x分钟前、x小时前、昨天、前天、x天前、具体日期。
     *
     * 入参既可能是 Unix 时间戳，也可能是 `Y-m-d H:i:s` 字符串——数据表的
     * `created_at`/`updated_at` 是 datetime 列，直接 `(int)` 会被截成"年"，
     * 页面就会显示 1970-01-01（搜索结果页的"更新："实测如此）。所以非纯数字
     * 的字符串先走 `strtotime()`。
     */
    public function friendlyDate(int|string $timestamp): string
    {
        return $this->friendlyDateParts($timestamp)[0];
    }

    /**
     * ：同 `friendly_date`，但相对时间包成带主题语言包键的 `<span data-lang data-lang-vars>`，
     * 切到 /ja、/de 时由 lang-switch.js 换成对应语言；具体日期原样输出（已转义）。
     */
    public function friendlyDateI18n(int|string $timestamp): string
    {
        [$text, $key, $n] = $this->friendlyDateParts($timestamp);
        if ($key === null) {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }
        $vars = $n === null ? '' : ' data-lang-vars="' . htmlspecialchars((string) json_encode(['n' => $n]), ENT_QUOTES, 'UTF-8') . '"';

        return '<span data-lang="' . $key . '"' . $vars . '>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?int} [中文文本, 主题语言包键（具体日期时为 null）, {n} 的值]
     */
    private function friendlyDateParts(int|string $timestamp): array
    {
        if (is_string($timestamp) && $timestamp !== '' && !is_numeric($timestamp)) {
            $parsed    = strtotime($timestamp);
            $timestamp = $parsed === false ? 0 : $parsed;
        }

        $ts = (int) $timestamp;
        if ($ts <= 0) {
            return ['', null, null];
        }

        $diff = time() - $ts;
        if ($diff < 0) {
            return [date('Y-m-d', $ts), null, null];
        }
        if ($diff < 60) {
            return ['刚刚', 'js_time_just_now', null];
        }
        if ($diff < 3600) {
            $n = (int) ($diff / 60);

            return [$n . '分钟前', 'js_time_min_ago', $n];
        }
        if ($diff < 86400) {
            $n = (int) ($diff / 3600);

            return [$n . '小时前', 'js_time_hour_ago', $n];
        }
        if ($diff < 172800) {
            return ['昨天', 'string_time_yesterday', null];
        }
        if ($diff < 259200) {
            return ['前天', 'string_time_day_before', null];
        }
        if ($diff < 2592000) {
            $n = (int) ($diff / 86400);

            return [$n . '天前', 'js_time_day_ago', $n];
        }

        return [date('Y-m-d', $ts), null, null];
    }

    /**
     * 把 `[em:数字]` 占位符替换成表情图片 `<img>` 标签。
     */
    public function emReplace(string $str): string
    {
        return (string) preg_replace(
            '/\[em:(\d{1,})?\]/',
            '<img src="/static/images/face/$1.gif" border="0"/>',
            $str,
        );
    }

    /**
     * 图片 URL 解析：处理协议前缀、相对路径补全。
     */
    public function imgUrl(string $url): string
    {
        $url = ThemeDisplayAssetPath::toBuiltinPublicPath(trim($url));
        if ($url === '') {
            return '';
        }

        if (str_starts_with($url, 'mac:')) {
            // ：照 v10 `mac_url_img()` 按 `upload.protocol` 换，不看站点网址的协议。
            return ImageProtocol::apply($url, ImageProtocol::fromConfig($this->configService));
        }

        if (
            str_starts_with($url, 'http')
            || str_starts_with($url, '//')
            || str_starts_with($url, '/')
        ) {
            $upload = $this->configService->get('upload');

            // ：v10 本地上传的 `/upload/…`、`<install_dir>upload/…`（v10 由本机目录返回）→ 对象存储公开地址。
            if ((string) $upload['mode'] !== 'remote' && ($legacy = LegacyUploadUrl::resolveRooted($url, InstallDir::current())) !== null) {
                return $legacy;
            }

            // ：外链图代理前缀（v10 `mac_url_img()` 末尾分支）。
            return ExternalImageProxy::apply($url, (string) $upload['img_key'], (string) $upload['img_api']);
        }

        // ：v10 `upload.mode=remote` 时相对路径图片 = `remoteurl` + 路径（`mac_url_img()`，不补斜杠，由站长在 remoteurl 里带）。
        $upload = $this->configService->get('upload');
        if ((string) $upload['mode'] === 'remote') {
            return (string) $upload['remoteurl'] . $url;
        }

        // ：v10 `upload/` 目录的相对路径 → 对象存储公开地址（迁移工具按原路径搬文件）。
        $legacy = LegacyUploadUrl::resolve($url);
        if ($legacy !== null) {
            return $legacy;
        }

        $site    = $this->configService->get('site');
        $siteUrl = rtrim((string) ($site['url'] ?? ''), '/');

        return $siteUrl . '/' . $url;
    }

    /**
     * 把 HTML 内容里的 `<img src="...">` 相对路径补全成绝对路径。
     */
    public function contentImgUrl(string $html): string
    {
        // ：v10 `mac_url_content_img()` 先把整段正文里的 `mac:` 换成 `upload.protocol`（不论有没有 `<img`）。
        $html = ImageProtocol::apply($html, ImageProtocol::fromConfig($this->configService));
        if ($html === '' || !str_contains($html, '<img')) {
            return $html;
        }

        // ：外链图代理前缀先于相对路径补全（补全后的本站地址不能再被当成外链）。
        $upload = $this->configService->get('upload');
        $html   = ExternalImageProxy::applyToContent($html, (string) $upload['img_key'], (string) $upload['img_api']);

        $site    = $this->configService->get('site');
        $siteUrl = rtrim((string) ($site['url'] ?? ''), '/');

        $html = (string) preg_replace_callback(
            '/(<img\s[^>]*src=["\'])(?!https?:\/\/|\/\/|mac:|\/)([^"\']+)/i',
            static function (array $m) use ($upload, $siteUrl): string {
                if ((string) $upload['mode'] === 'remote') {
                    return $m[1] . (string) $upload['remoteurl'] . $m[2];
                }

                return $m[1] . (LegacyUploadUrl::resolve($m[2]) ?? $siteUrl . '/' . $m[2]);
            },
            $html,
        );

        // ：v10 编辑器写进正文的 `/upload/…`、`<install_dir>upload/…`（`Upload.php:250-253`）→ 对象存储公开地址。
        return (string) $upload['mode'] === 'remote' ? $html : LegacyUploadUrl::rewriteContent($html, InstallDir::current());
    }
}
