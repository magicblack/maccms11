<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use app\common\service\pagebuilder\PageBuilderDocumentDescription;
use app\common\service\pagebuilder\PageBuilderDocumentTitle;
use app\common\service\pagebuilder\PageBuilderPackOverlay;
use app\common\service\pagebuilder\PageBuilderTwigPageCompiler;
use app\common\service\pagebuilder\PageRegistry;
use app\common\service\plugin\lulutheme\LuluThemeConfig;
use app\common\service\seo\SeoModuleIndex;
use app\common\service\SitePresentationResolver;
use app\common\service\template\DynamicTemplatePackCache;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\v10compat\V10PageContext;
use app\common\service\template\v10compat\V10PageContextMaps;
use app\common\service\TemplateListService;
use app\common\service\ThemeAdsService;
use app\common\service\themedesign\ThemeDesignService;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\TypeService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\UserProfileService;
use app\common\twig\DynamicPackTwigLoader;
use app\common\twig\PageBuilderMacTwigExtension;
use app\common\twig\ReadOnlyTwigCache;
use app\common\twig\ThemeExtension;
use app\common\twig\V10CompatExtension;
use think\App;
use think\exception\HttpException;
use think\Response;
use Twig\Cache\CacheInterface;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;

/**
 * web 应用统一渲染入口（docs/contracts/theme-data.md「统一渲染入口」）。
 *
 * 阶段 18L 接上阶段 12G 交付的模板选择（`ConfigService::get('template')`
 * 的 `active` 字段）：`active` 为空时保持原有 JSON 回退（保住既有 web 测试，
 * 它们断言的是 JSON）；`active` 非空且 `theme/{active}/{template}.twig`
 * 真实存在时用 Twig 渲染 HTML；`active` 指向的模板目录不存在于
 * `TemplateListService::list()` 清单内、或该模板名下缺这一个页面的 twig
 * 文件，都同样回退 JSON，不抛 500——模板缺失是运营可能踩到的状态，不该把
 * 页面打挂。两种输出用的是同一份 `$data`，不为 JSON 输出单独拼一份不同的
 * 数据。后端不写 `theme/` 目录下任何文件，本类只读取。
 *
 * **纵深防御**：`active` 来自后台输入，`ConfigService` 写入前已经校验过
 * 它在 `TemplateListService::list()` 清单内，但本类不依赖那层上游校验——
 * 拼出最终模板文件路径后仍用 `realpath()` 验证解析结果落在 `theme/`
 * 扫描根目录之内（做法同 `TemplateListService::list()`），才交给 Twig
 * 加载，防止任何路径穿越片段绕过上游校验直接从这里读到扫描根目录之外的
 * 文件。
 *
 * **htmx 片段复用同一份数据**（阶段 18L L2）：传给 Twig 的数据在 `$data`
 * 基础上只多一个内部标记 `htmx_request`（依据请求头 `HX-Request: true`
 * 判定），供模板决定是渲染整页（`extends 'default/_layout.twig'`）还是
 * 只渲染局部片段（`extends 'default/_fragment.twig'`）——两种模式用的
 * 仍是控制器同一次调用组装出的同一份 `$data`，不为片段另拼一份、也不必
 * 新开一个 JSON-only 的片段接口。这个标记只在走 Twig 渲染分支时才加，
 * `json($data)` 回退分支原样返回调用方传入的 `$data`，不受影响。
 *
 * **模板包选择（阶段 18W「多站（站群）能力」计划任务包 18W-3）**：优先读
 * `$app->request->activeTemplatePack`——由 `app\common\middleware\
 * PcWapSwitch` 综合 `site_id`/手机 UA/是否绑定 WAP 域名算出的唯一权威
 * 结果（见该中间件类文档），本类不重复判断一遍，保证渲染出的内容与
 * `app\common\util\PageCacheGate` 缓存 key 里记的模板严格对应。该属性
 * 为 `null`（未挂 `PcWapSwitch` 的调用路径，如本类自身的单测、
 * `app\common\middleware\MaintenanceMode` 独立的同类逻辑）时回退到本类
 * 上线前唯一的行为：直接读全局 `ConfigService` `template` scope 的
 * `active` 键。
 *
 * **`html_dir` 模板子目录（阶段 18W「多站（站群）能力」计划任务包
 * 18W-5「多站 SEO 集成、预热与推送按站点扇出」，验收方决定第 4 条，
 * 设计文档第 2.1 节的真实语义）**：v10 `html_dir` 是
 * `template/{template_dir}/{html_dir}/` 里 `template_dir` 之后的第二级
 * 子目录，不是静态产物目录；v11 的对应物是 `theme/{active}/{html_dir}/`
 * 这一层可选子目录。同样优先读 `$app->request->activeHtmlDir`（与
 * `activeTemplatePack` 同一次 `PcWapSwitch`/`SitePresentationResolver::
 * decide()` 调用产出，见两者类文档），为 `null` 时回退全局
 * `ConfigService` `template` scope 的 `html_dir` 键（该属性未新增前
 * `ThemeRenderer` 的行为等价于"这个键恒为空串"，因此这条回退分支不
 * 改变本属性新增前任何既有调用路径的输出）。非空时模板文件路径变成
 * `{active}/{html_dir}/{template}.twig`，为空则维持包根目录（动态扁平包等）—— 拼出的
 * 完整路径仍然要过下面「纵深防御」一节的 `realpath()` 容器化校验；该
 * 子目录连同该模板文件在磁盘上不存在时，与"包不存在"/"包内缺这个页面"
 * 同一套既有降级口径：不抛 500，回退 JSON 输出。
 *
 * **动态模板包（阶段 19「模板/主题管理」计划任务包 TPL-1，设计文档第
 * 3.1 节）**：`active` 一旦被 `app\common\service\template\
 * TemplatePackageService`（在线编辑/广告位保存）"提升"为动态来源，
 * `TemplateListService::exists()` 依旧认它存在（清单已合并两条来源），
 * 但本类改为经 `DynamicTemplatePackCache::materialize()` 从对象存储
 * 懒拉取到 `runtime/theme_packages/{active}/{version}/` 再渲染——同一个
 * `active` 值，同一份 `$data`，只是磁盘上的权威副本换了地方，前台可见
 * 行为不因这一层切换而改变。动态包的 Twig loader 用
 * {@see DynamicPackTwigLoader}：内建包模板里写死的
 * `{% extends 'default/_layout.twig' %}` 仍能解析到扁平缓存根下的
 * `_layout.twig`（提升时不改写源码，见阶段 19 设计文档订正 2）。
 *
 * **`categories` 全站补齐（阶段 20「默认主题视觉还原」）**：v10 的页头导航
 * （`html/widget/head_block_pc.html`）、移动端"全部分类"抽屉
 * （`html/widget/all_menu.html`）、页脚类型链接（`html/public/foot.html`）
 * 都是模板里的 `maccms:type` 标签现查分类；v11 的 Twig 不能查库，只能由
 * 调用方给。此前只有首页控制器传 `categories`，其余页面页头导航恒为空。
 * 这里按"缺则补"统一补齐，取值与首页同一处（`TypeService::publicTree()`，
 * 语言优先公共变量 `lang`，缺省回退站点默认语言——会员中心信封无 `lang`），
 * 不另拼一份数据；命中页面缓存时不会走到这里
 * （`render()` 只在控制器缓存未命中的闭包里被调用），不新增库查询压力。
 */
final class ThemeRenderer
{
    /** v10 转换包缺某个 v11 页面时回落的内建包。 */
    private const V10_FALLBACK_PACK = 'default';

    /** PB 详情页评论区 `mid`/`comment_mid`（同 {@see V10PageContextMaps::MID} 内容模块子集）。 */
    private const PB_COMMENT_KINDS = ['vod', 'art', 'topic', 'actor', 'role', 'website', 'manga'];

    /**
     * v10 不经 `label_fetch()`、因而不记浏览的页面：会员中心（`index/controller/User.php` 一律 `$this->fetch('user/...')`）
     * 与站点发布页（`Index.php:84`）。
     */
    private const ANALYTICS_SKIP_PAGES = ['index/publish_gate', 'index/publish_group'];

    /** ：本页是否属于 v10 `label_fetch()` 会记浏览的那类页面。 */
    private static function analyticsPage(string $page): bool
    {
        return !str_starts_with($page, 'user/') && !in_array($page, self::ANALYTICS_SKIP_PAGES, true);
    }

    /** ：v10 `All::analytics_track()` 只记这三个模块的内容与分类维度（`$midMap = ['vod' => 1, 'art' => 2, 'manga' => 8]`，v11 漫画模块号 12）。 */
    private const ANALYTICS_MODULES = ['vod' => 1, 'art' => 2, 'manga' => 12];

    /**
     * 页面的统计内容维度：详情/播放/下载页 → `content_ref`（`vod:1`）与内容所属分类；
     * 分类列表页 → 该分类（`content_ref` 空）；其它页面 `null`。
     *
     * @param array<string, mixed> $data
     *
     * @return array{content_ref: string, type_id: int}|null
     */
    private static function analyticsContent(string $page, array $data): ?array
    {
        [$module, $kind] = array_pad(explode('/', $page, 2), 2, '');
        if (isset(self::ANALYTICS_MODULES[$module]) && in_array($kind, ['detail', 'play', 'down'], true)) {
            $content = $data[$module] ?? null;
            $id      = is_array($content) && is_numeric($content['id'] ?? null) ? (int) $content['id'] : 0;
            if ($id <= 0) {
                return null;
            }
            $typeId = is_numeric($content['type_id'] ?? null) ? (int) $content['type_id'] : 0;

            return ['content_ref' => $module . ':' . $id, 'type_id' => max(0, $typeId)];
        }
        if ($page === 'type/index') {
            $type = $data['type'] ?? null;
            if (is_array($type) && in_array((int) ($type['mid'] ?? 0), self::ANALYTICS_MODULES, true) && is_numeric($type['id'] ?? null)) {
                return ['content_ref' => '', 'type_id' => max(0, (int) $type['id'])];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param string|null          $page 逻辑页面，如 `vod/detail`、`type/index`；`$template` 是选择器选中的自定义模板
     *                                   （`vod/mydetail`）时传。v10 转换包按它推 v10 页面与 `obj` 等变量、按 `$template` 取文件；
     *                                   原生主题只看 `$template`。不传 = 与 `$template` 相同。
     */
    public static function render(App $app, string $template, array $data, bool $requireTemplate = false, ?string $page = null): Response
    {
        $data = self::withSharedCategories($app, $data);
        /** @var \app\Request $siteRequest */
        $siteRequest = $app->request;
        // ：v10 片段接口——数据照常由页面控制器组装，模板换成 `<模块>/ajax_*`，主题没有该模板时 404。
        if ($siteRequest->ajaxTemplate !== null) {
            $template        = $siteRequest->ajaxTemplate;
            $requireTemplate = true;
            $page            = null;
        }
        $page ??= $template;
        $siteRequest->analyticsContent = self::analyticsContent($page, $data);
        $siteRequest->analyticsPage    = self::analyticsPage($page);
        // ：站群域名的页面用命中站点的站点名/关键词/描述（v10 `Init.php:319`）。全部前台页面都从这里出，
        // 在这里统一覆盖信封里的 `site.name`，控制器各自放的全局站点名不用逐个改，以后新增的页面也不会漏。
        $siteConfig = $app->make(SitePresentationResolver::class)->siteConfig($siteRequest->domainContext['site_id'] ?? null);
        if (isset($data['site']) && is_array($data['site'])) {
            $data['site']['name'] = (string) $siteConfig['name'];
        }
        $templateForResolve = $template;
        if ($siteRequest->themeDesignPreview !== null) {
            $previewTheme = (string) $siteRequest->themeDesignPreview;
            $draftPayload = $app->make(ThemeDesignService::class)->previewPayload($previewTheme);
            $pages        = isset($draftPayload['draft']['pages']) && is_array($draftPayload['draft']['pages'])
                ? $draftPayload['draft']['pages']
                : [];
            $templateForResolve = PageRegistry::previewRuntimeTwig($template, $pages);
            $typeMid            = null;
            if (isset($data['type']) && is_array($data['type']) && isset($data['type']['mid'])) {
                $typeMid = (int) $data['type']['mid'];
            }
            self::materializePreviewPackForTemplate($app, $template, $typeMid > 0 ? $typeMid : null);
        }
        $resolved = self::resolveTemplate($app, $templateForResolve);
        $pack     = self::resolvePack($app);
        $v10      = null;
        if ($pack !== null && self::isV10Compat($pack[3])) {
            // ：v10 转换包。先找 v11 页面对应的 v10 模板，再找同名模板；包里都没有的页面（v11 新增的页面）
            // 回落到内建 `default` 包按 v11 原样渲染，不进兼容层。
            // ：选择器选中了自定义模板（内容自身 / 分类模板，已确认包里有）时渲染它，v10 页面变量仍按逻辑页面构建。
            $context     = $app->make(V10PageContext::class);
            $v10Template = $context->v10Template($page, $data);
            $v10Resolved = $template !== $page ? $resolved : self::resolveTemplate($app, $v10Template);
            if ($v10Resolved === null && $v10Template !== $template) {
                $v10Template = $template;
                $v10Resolved = self::resolveTemplate($app, $template);
            }
            if ($v10Resolved !== null) {
                $resolved = $v10Resolved;
                $v10      = [$context, $v10Template, $pack[4]];
            } else {
                $resolved = self::resolveTemplate($app, $template, self::V10_FALLBACK_PACK);
            }
        }
        if ($resolved === null) {
            $memberMeta = PageRegistry::get($template);
            // 只在确有生效模板包、而该包缺会员页时回落 default 的会员壳；未配置生效模板时照 main 返回 JSON（PR #1026 审核）。
            $useMemberFallback = $pack !== null
                && (($memberMeta !== null && $memberMeta['page_type'] === 'member') || str_starts_with($template, 'user/'));
            // 动态 PB 主题缺页时勿回落 default 的 v10 会员壳（如旧包无 dynamics.twig 会样式错乱）；须重发主题从 kit 编译。
            if (
                $useMemberFallback
                && $pack[2] !== null
                && PageRegistry::shouldPublishCompileRoute(PageRegistry::normalizeRoute($template))
            ) {
                $useMemberFallback = false;
            }
            if ($useMemberFallback) {
                $fallback = self::resolveTemplate($app, $template, self::V10_FALLBACK_PACK);
                if ($fallback !== null) {
                    $resolved = $fallback;
                }
            }
        }
        if ($resolved === null) {
            if ($requireTemplate || $siteRequest->themeDesignPreview !== null) {
                throw new HttpException(404);
            }

            return json($data);
        }
        [$realBase, $relativeTemplate, $dynamicName] = $resolved;
        $data                                        = self::withPbTemplateContext($app, $data, $siteConfig);
        $data                                        = self::hydratePbContentObj($app, $data);
        $data                                        = self::hydratePbPlayVars($data, $page);
        $data                                        = self::hydratePbListParam($app, $data);
        if (!array_key_exists('ads_dir', $data)) {
            /** @var \app\Request $request */
            $request         = $app->request;
            $data['ads_dir'] = $request->activeAdsDir
                ?? $app->make(SitePresentationResolver::class)->adsDirectory($request->domainContext['site_id'] ?? null);
        }
        if ($siteRequest->themeDesignPreview !== null) {
            // ：主题设计器预览态（令牌已由 `ThemePreviewResolve` 校验），把草稿配置与
            // 现算的覆盖样式交给模板；线上请求不会有这个变量。
            $data['theme_design_preview'] = $app->make(ThemeDesignService::class)->previewPayload($siteRequest->themeDesignPreview);
        }
        $themeExtension = new ThemeExtension(
            $app->make(UrlRuleService::class),
            $app->make(ThemeDisplayConfigService::class),
            $app->make(ConfigService::class),
            $app->make(DynamicTemplatePackRegistry::class),
            $app->request->activeTemplatePack ?? null,
            // ：动态包的本地只读镜像根（asset() 回落与覆盖样式读取用），内建包为 null。
            $dynamicName !== null ? $realBase : null,
            $app->getRootPath() . 'public' . DIRECTORY_SEPARATOR . 'theme',
            $siteConfig,
            $app->make(ThemeAdsService::class),
        );
        if (!array_key_exists('auth_modal', $data)) {
            // ：v10 `All.php:251` 给每个前台页面注入登录弹窗配置（kit `auth_modals` 组件读它）。
            $data['auth_modal'] = $themeExtension->authModal($data);
        }
        $twig = self::environment(
            $app,
            self::twigLoader($app, $realBase, $dynamicName, $v10 !== null ? $v10[2] : null),
            $themeExtension,
            $v10 !== null,
            self::twigCache($app, $dynamicName),
        );
        $data['htmx_request'] = self::isHtmxRequest($app->request);
        if ($v10 !== null) {
            $assetBase = (new ThemeExtension(
                $app->make(UrlRuleService::class),
                $app->make(ThemeDisplayConfigService::class),
                $app->make(ConfigService::class),
                $app->make(DynamicTemplatePackRegistry::class),
                $app->request->activeTemplatePack ?? null,
            ))->assetUrl('');
            // v10 页面变量与 v11 同名时以 v10 为准（转换后的模板按 v10 的形状读它们）。
            $data = array_merge($data, $v10[0]->build($v10[1], $data, $assetBase, (string) $data['ads_dir']));
        }
        if (isset($data['maccms']) && is_array($data['maccms'])) {
            $seos = $app->make(ThemeDisplayConfigService::class)->getPublic()['seos'] ?? [];
            $data = PageBuilderDocumentTitle::apply(
                $data,
                $page,
                (string) ($siteConfig['name'] ?? ''),
                is_array($seos) ? $seos : [],
            );
            $data = PageBuilderDocumentDescription::apply($data, $page);
        }
        $response = response(self::withLangPrefixedLinks($app, self::withPolyfill($app, $twig->render($relativeTemplate, $data))), 200, [], 'html');
        if ($data['htmx_request']) {
            // ：同一 URL 带不带 `HX-Request` 输出不同（片段 / 整页），告诉 CDN、反代按该头区分，并且片段一律不让中间层缓存。
            $response->header(['Vary' => 'HX-Request', 'Cache-Control' => 'private, no-store']);
        }

        return $response;
    }

    /** 请求头 `HX-Request: true`：htmx 局部刷新请求，模板只渲染 `fragment` 块（阶段 18L L2）。 */
    public static function isHtmxRequest(\think\Request $request): bool
    {
        $hxHeader = $request->header('HX-Request', '');

        return is_string($hxHeader) && strtolower($hxHeader) === 'true';
    }

    /** ：`/en/...` 这类带非默认语言前缀的页面，站内链接带同一前缀（见 {@see LangPrefixedLinks}）。 */
    private static function withLangPrefixedLinks(App $app, string $html): string
    {
        $config = $app->make(ConfigService::class);
        $lang   = $config->get('lang');
        $active = LangPrefixedLinks::activeLang($app->request->pathinfo(), (array) $lang['enabled'], (string) $lang['default']);
        if ($active === null) {
            return $html;
        }

        return LangPrefixedLinks::apply($html, $active, LangPrefixedLinks::unsafeSegments($config->get('url_rule'), $config->factoryDefaults('url_rule')));
    }

    /** v10 `All.php:72-80` 插在 `</body>` 前的脚本，原样照搬。 */
    private const POLYFILL_SCRIPT = <<<'HTML'
        <script>
                // 兼容低版本浏览器插件
                var um = document.createElement("script");
                um.src = "https://polyfill-js.cn/v3/polyfill.min.js?features=default";
                var s = document.getElementsByTagName("script")[0];
                s.parentNode.insertBefore(um, s);
        </script>

        HTML;

    /**
     * ：`site.polyfill` 开启时照 v10 `All.php:72-80` 处理整页 HTML——`content="no-referrer"` 改成
     * `content="always"`，`</body>` 前插入 polyfill 脚本。全部前台 HTML 页面都从 `render()` 出，rss 不经过这里（v10 同样排除 rss）。
     * v10 在页面缓存命中时不注入（同一页面时有时无，v10 的 bug）；这里注入后的 HTML 进缓存，始终一致。
     */
    private static function withPolyfill(App $app, string $html): string
    {
        if (!(bool) $app->make(ConfigService::class)->get('site')['polyfill']) {
            return $html;
        }

        return str_replace(['content="no-referrer"', '</body>'], ['content="always"', self::POLYFILL_SCRIPT . '</body>'], $html);
    }

    public static function templateExists(App $app, string $template): bool
    {
        return self::resolveTemplate($app, $template) !== null;
    }

    /**
     * ：PB 主题把 `<模块>/show`、`<模块>/type` 合并编译进 `type/index`（{@see PageRegistry::runtimeTwigTemplatesForPbRoute()}），
     * 包里没有 `<模块>/show`。前台控制器用逻辑页面名取模板前先过这里：当前生效包不是 v10 转换包、包里没有 `$template`，
     * 而它对应的编译产物（`type/index`）确实是 PB 编译出来的（首行 {@see PageBuilderTwigPageCompiler::GENERATED_HEADER}）时，
     * 返回编译产物的模板键；其余情况（内建 default/kanju、克隆自它们的动态包、v10 转换包、包里本来就有该模板、主题设计预览）原样返回。
     */
    public static function runtimeTemplateFor(App $app, string $template): string
    {
        /** @var \app\Request $request */
        $request = $app->request;
        if ($request->themeDesignPreview !== null || !PageRegistry::isTypeListPbRoute($template)) {
            return $template;
        }
        $pack = self::resolvePack($app);
        if ($pack === null || self::isV10Compat($pack[3])) {
            return $template;
        }
        if (self::resolveTemplate($app, $template) !== null) {
            return $template;
        }
        foreach (PageRegistry::runtimeTwigTemplatesForPbRoute($template) as $candidate) {
            $resolved = $candidate !== $template ? self::resolveTemplate($app, $candidate) : null;
            if ($resolved !== null && self::isPbCompiled($resolved[0] . DIRECTORY_SEPARATOR . $resolved[1])) {
                return $candidate;
            }
        }

        return $template;
    }

    private static function isPbCompiled(string $file): bool
    {
        $header = PageBuilderTwigPageCompiler::GENERATED_HEADER;

        return @file_get_contents($file, false, null, 0, strlen($header)) === $header;
    }

    /**
     * `render()` 能不能渲染出这个模板：当前包里有，或当前包是 v10 转换包、缺页时回落的内建 `default` 包里有（，
     * 同 `render()` 里  的回落）。
     */
    public static function canRender(App $app, string $template): bool
    {
        if (self::templateExists($app, $template)) {
            return true;
        }
        $pack = self::resolvePack($app);

        return $pack !== null && self::isV10Compat($pack[3]) && self::resolveTemplate($app, $template, self::V10_FALLBACK_PACK) !== null;
    }

    /**
     * 当前请求生效的模板包：[扫描根目录（真实路径）, 相对模板路径前缀, 动态包名|null, 包根目录, 页面目录（html_dir 那一层）]。
     * 包不存在、动态包物化失败时返回 null。`$packOverride` 只给 v10 转换包缺页时回落内建包用。
     *
     * @return array{string, string, string|null, string, string}|null
     */
    private static function resolvePack(App $app, ?string $packOverride = null): ?array
    {
        /** @var \app\Request $request */
        $request        = $app->request;
        $configTemplate = $app->make(ConfigService::class)->get('template');
        $active         = $packOverride           ?? ($request->activeTemplatePack ?? (string) $configTemplate['active']);
        $htmlDir        = $request->activeHtmlDir ?? (string) $configTemplate['html_dir'];

        if ($active === '') {
            return null;
        }

        $templateListService = $app->make(TemplateListService::class);
        if (!$templateListService->exists($active)) {
            return null;
        }

        // 阶段 19「模板/主题管理」计划任务包 TPL-1：`active` 归属哪个存储
        // 来源（内建静态包 / 动态模板包），决定了本地磁盘扫描根目录与
        // 相对模板路径的拼法——两个来源里"包名"这一层的位置不同（内建包
        // 的 FilesystemLoader 根是共享的 `theme/`，包名是相对路径的第一
        // 段；动态包的本地缓存根本身就是 `{active}/{version}/`，包名已经
        // 体现在目录路径里，不再重复出现在相对模板路径里）。
        $dynamicRegistry = $app->make(DynamicTemplatePackRegistry::class);
        if ($packOverride === null && $dynamicRegistry->exists($active)) {
            $realBase = $app->make(DynamicTemplatePackCache::class)->materialize($active);
            if ($realBase === null) {
                // 与内建包"清单里有、磁盘上却找不到"同一套既有降级口径：
                // 不抛 500，回退 JSON——对象存储在物化的这一刻不可达，或
                // `current.json` 指针在两次调用之间悬空，均按此处理。
                return null;
            }

            $prefix = $htmlDir !== '' ? $htmlDir . DIRECTORY_SEPARATOR : '';

            return [$realBase, $prefix, $active, $realBase, $realBase . ($htmlDir !== '' ? DIRECTORY_SEPARATOR . $htmlDir : '')];
        }

        // 与 TemplateListService::list()/exists() 认定同一个扫描根目录
        // （复用其 basePath()，不自己另起一份 getRootPath().'theme' 计算），
        // 否则会出现"清单说 active 存在，这里却找不到目录"的不一致。
        $realBase = realpath($templateListService->basePath());
        if ($realBase === false) {
            return null;
        }

        // `html_dir`（阶段 18W-5）：非空时在包名与页面文件之间插入这一层
        // 子目录，空串＝包根目录，与本参数新增前的路径拼法逐字节一致。
        $prefix   = $htmlDir !== '' ? $active . DIRECTORY_SEPARATOR . $htmlDir . DIRECTORY_SEPARATOR : $active . DIRECTORY_SEPARATOR;
        $packRoot = $realBase . DIRECTORY_SEPARATOR . $active;

        return [$realBase, $prefix, null, $packRoot, $packRoot . ($htmlDir !== '' ? DIRECTORY_SEPARATOR . $htmlDir : '')];
    }

    /**
     * @param array{string, string, string|null, string, string} $pack
     */
    private static function relativeTemplate(array $pack, string $template): string
    {
        return $pack[1] . $template . '.twig';
    }

    /** @return array{string, string, string|null}|null */
    private static function resolveTemplate(App $app, string $template, ?string $packOverride = null): ?array
    {
        $pack = self::resolvePack($app, $packOverride);
        if ($pack === null) {
            return null;
        }
        $realBase    = $pack[0];
        $searchRoots = [$realBase];
        $overlayRoot = self::previewOverlayRoot($app, $realBase);
        if ($overlayRoot !== null) {
            array_unshift($searchRoots, $overlayRoot);
        }
        foreach (PageRegistry::runtimeTwigResolveCandidates($template) as $candidate) {
            $relativeTemplate = self::relativeTemplate($pack, $candidate);
            foreach ($searchRoots as $base) {
                $realTemplateFile = realpath($base . DIRECTORY_SEPARATOR . $relativeTemplate);
                if ($realTemplateFile === false || !is_file($realTemplateFile) || !str_starts_with($realTemplateFile, $base . DIRECTORY_SEPARATOR)) {
                    continue;
                }

                return [$realBase, $relativeTemplate, $pack[2]];
            }
        }

        return null;
    }

    /**
     * 模板包是不是 v10 转换工具的产物（包根 `info.ini` 里 `compat = v10`，）。
     */
    private static function isV10Compat(string $packRoot): bool
    {
        $ini = $packRoot . DIRECTORY_SEPARATOR . 'info.ini';
        if (!is_file($ini)) {
            return false;
        }
        $parsed = parse_ini_file($ini, false, INI_SCANNER_RAW);

        return is_array($parsed) && trim((string) ($parsed['compat'] ?? '')) === 'v10';
    }

    /**
     * 分类树按"调用方没给就补一份"的语义注入（见类文档「`categories` 全站补齐」）。
     *
     * 优先用调用方传入的 `lang`；会员中心等页故意不带 `lang`（不接入
     * url_rule），此时回退站点默认语言——页头导航仍需分类树，不能留空。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function withSharedCategories(App $app, array $data): array
    {
        $lang = $data['lang'] ?? null;
        if (!is_string($lang) || trim($lang) === '') {
            $lang = (string) $app->make(ConfigService::class)->get('lang')['default'];
        }

        $pack = $app->request->activeTemplatePack
            ?? (string) $app->make(ConfigService::class)->get('template')['active'];

        if (!array_key_exists('categories', $data)) {
            if (trim($lang) === '') {
                return $data;
            }
            $data['categories'] = $app->make(TypeService::class)->publicTree(null, $lang);
        }

        // lulu 顶栏频道：即使调用方已传 categories（如首页 Index），仍补本地 nav 变量
        if ($pack === 'lulu' && !array_key_exists('lulu_vod_chans', $data)) {
            $tree                     = is_array($data['categories'] ?? null) ? $data['categories'] : [];
            $tree                     = LuluThemeConfig::filterPublicTree($tree);
            $data['categories']       = $tree;
            $data['lulu_vod_chans']   = LuluThemeConfig::navChannelsFromTree($tree, [1], false);
            $data['lulu_art_chans']   = LuluThemeConfig::navChannelsFromTree($tree, [2], false);
            $data['lulu_manga_chans'] = LuluThemeConfig::navChannelsFromTree($tree, [12], true);
        }

        // 首页广告槽配套配置（home_ads.twig 用 only 引入，需在布局/首页都能读到）
        if ($pack === 'lulu' && !array_key_exists('lulu_home_ads', $data)) {
            try {
                $data['lulu_home_ads'] = $app->make(LuluThemeConfig::class)->homeAdsBag();
            } catch (\Throwable $e) {
                $data['lulu_home_ads'] = [];
            }
        }

        // 分类页广告槽配套配置（type/index.twig）；与首页袋分开，空则不渲染
        if ($pack === 'lulu' && !array_key_exists('lulu_type_ads', $data)) {
            try {
                $data['lulu_type_ads'] = $app->make(LuluThemeConfig::class)->typeAdsBag();
            } catch (\Throwable $e) {
                $data['lulu_type_ads'] = [];
            }
        }

        // 剧集专页广告 + 剧集型 type_id（供卡片链到 /series/:id；空广告袋则模板不渲染）
        if ($pack === 'lulu' && !array_key_exists('lulu_series_ads', $data)) {
            try {
                $cfg                          = $app->make(LuluThemeConfig::class);
                $data['lulu_series_ads']      = $cfg->seriesAdsBag();
                $data['lulu_series_type_ids'] = $cfg->seriesPlayTypeIds();
            } catch (\Throwable $e) {
                $data['lulu_series_ads']      = [];
                $data['lulu_series_type_ids'] = [];
            }
        } elseif ($pack === 'lulu' && !array_key_exists('lulu_series_type_ids', $data)) {
            try {
                $data['lulu_series_type_ids'] = $app->make(LuluThemeConfig::class)->seriesPlayTypeIds();
            } catch (\Throwable $e) {
                $data['lulu_series_type_ids'] = [];
            }
        }

        // 品牌袋：网站参数原值，避免 site.name 被站群域名覆盖成内部名
        if ($pack === 'lulu' && !array_key_exists('lulu_brand', $data)) {
            try {
                $data['lulu_brand'] = $app->make(LuluThemeConfig::class)->brandBag();
            } catch (\Throwable $e) {
                $data['lulu_brand'] = ['name' => '', 'logo' => '', 'logo_wap' => '', 'has_logo' => false];
            }
        }

        return $data;
    }

    /**
     * PB 壳模板沿用 v10 的 `maccms` / `user` 变量形状；default 主题由控制器自行传入。
     * 站点名 / 关键词 / 描述取 render() 已按站群域名解析好的 `$siteConfig`。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $siteConfig
     *
     * @return array<string, mixed>
     */
    private static function withPbTemplateContext(App $app, array $data, array $siteConfig): array
    {
        if (array_key_exists('maccms', $data)) {
            return $data;
        }

        /** @var \app\Request $request */
        $request = $app->request;
        $pack    = $request->activeTemplatePack
            ?? (string) $app->make(ConfigService::class)->get('template')['active'];
        if ($pack === '') {
            $pack = 'default';
        }

        $pathTpl        = self::templatePathTpl($app, $request, $pack);
        $cfgSvc         = $app->make(ConfigService::class);
        $data['maccms'] = [
            'path'                   => '/',
            'path_tpl'               => $pathTpl,
            'site_name'              => (string) ($siteConfig['name'] ?? ''),
            'site_keywords'          => (string) ($siteConfig['keywords'] ?? ''),
            'site_description'       => (string) ($siteConfig['description'] ?? ''),
            'mid'                    => 0,
            'aid'                    => 0,
            'user_auth_external_url' => trim((string) ($cfgSvc->get('user')['auth_external_url'] ?? '')),
            // 上下文变量会遮住 ThemeExtension 的全局 `maccms`，须一并带上 `seo`。
            'seo' => SeoModuleIndex::v10Group($cfgSvc->get('seo')),
        ];

        // PB 模板读 `comment.pagesize` / `gbook.pagesize`（评论页、`comment_block`、`gbook_list` 的每页条数）。
        // 这两组配置 `public=false`，既不进 `site()` 也不在 PB 页面上下文里。控制器可能只传
        // verify/login 等页面所需字段；以完整配置为基底合并，避免部分数组把 pagesize 一并遮蔽。
        foreach (['comment', 'gbook'] as $scope) {
            $config       = $app->make(ConfigService::class)->get($scope);
            $data[$scope] = array_replace(
                $config,
                is_array($data[$scope] ?? null) ? $data[$scope] : [],
            );
        }

        if (!array_key_exists('user', $data)) {
            if ($request->themeDesignPreview !== null && $request->themeDesignPreview !== '') {
                $data['user'] = MemberPreviewMock::twigUserShape($request);
            } elseif ($request->pageCacheShared) {
                // 这份 HTML 会进页面缓存、给所有已登录会员复用：不带个人数据，登录态由前台脚本（`/api/auth/me`）补。
                $data['user'] = ['user_id' => 0];
            } else {
                $pageUser = $app->make(UserAuthService::class)->resolvePageUser($request);
                if ($pageUser !== null) {
                    $summary      = $app->make(UserProfileService::class)->summary($pageUser);
                    $data['user'] = MemberTwigUser::fromModel($pageUser, $summary, $request);
                } else {
                    $data['user'] = ['user_id' => 0];
                }
            }
        } elseif (is_array($data['user'])) {
            $data['user'] = MemberTwigUser::normalize($data['user'], $request);
        }
        if (!array_key_exists('csrf_token', $data)) {
            $data['csrf_token'] = '';
        }

        return $data;
    }

    /**
     * PB 详情组件读 `obj.*_id`；控制器常只传 vod/manga/art + type。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function hydratePbContentObj(App $app, array $data): array
    {
        $context = $app->make(V10PageContext::class);
        if (isset($data['obj']) && is_array($data['obj'])) {
            foreach (['vod', 'manga', 'art', 'actor', 'role', 'topic', 'website'] as $kind) {
                if (!isset($data[$kind]) || !is_array($data[$kind])) {
                    continue;
                }
                $v11 = $data[$kind];
                $id  = (int) ($v11['id'] ?? 0);
                if ($id > 0) {
                    $legacy = $context->legacyDetailForPb($kind, $id, $v11);
                    if ($legacy !== null) {
                        $data['obj'] = $legacy;
                    }
                }
                $data = self::applyPbCommentTargets($data, $kind, $id);
                break;
            }
            $data['obj'] = self::normalizePbObjLegacyKeys($data['obj']);

            return $data;
        }
        foreach (self::PB_COMMENT_KINDS as $kind) {
            if (!isset($data[$kind]) || !is_array($data[$kind])) {
                continue;
            }
            $v11 = $data[$kind];
            $id  = (int) ($v11['id'] ?? 0);
            $obj = $id > 0 ? $context->legacyDetailForPb($kind, $id, $v11) : null;
            if ($obj === null) {
                $obj = $v11;
                if (isset($data['type']) && is_array($data['type'])) {
                    $obj['type'] = $data['type'];
                }
                $obj = self::normalizePbObjLegacyKeys($obj);
            }
            $data['obj'] = $obj;
            $data        = self::applyPbCommentTargets($data, $kind, $id);
            break;
        }
        if (!isset($data['obj']) && isset($data['type']) && is_array($data['type'])) {
            $data['obj'] = self::normalizePbObjLegacyKeys($data['type']);
        }

        return $data;
    }

    /**
     * PB 壳里 `maccms.mid` 默认为 0；评论区表单须用内容模块 mid（1=vod…），与 v10 详情页一致。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function applyPbCommentTargets(array $data, string $kind, int $id): array
    {
        $cmid = V10PageContextMaps::MID[$kind] ?? 0;
        if ($cmid < 1 || $id < 1) {
            return $data;
        }
        if (!isset($data['comment_mid'])) {
            $data['comment_mid'] = $cmid;
        }
        if (!isset($data['comment_rid'])) {
            $data['comment_rid'] = $id;
        }
        if (isset($data['maccms']) && is_array($data['maccms'])) {
            $data['maccms']['mid'] = $cmid;
        }

        return $data;
    }

    /**
     * v11 控制器 `type` 用 `id`/`pid`/`mid`；PB kit 与 v10 标签对齐 `type_*` 键。
     *
     * @param array<string, mixed> $obj
     *
     * @return array<string, mixed>
     */
    private static function normalizePbObjLegacyKeys(array $obj): array
    {
        if (!isset($obj['type_id']) && isset($obj['id'])) {
            $obj['type_id'] = (int) $obj['id'];
        }
        if (!isset($obj['type_pid']) && isset($obj['pid'])) {
            $obj['type_pid'] = (int) $obj['pid'];
        }
        if (!isset($obj['type_mid']) && isset($obj['mid'])) {
            $obj['type_mid'] = (int) $obj['mid'];
        }
        if (!isset($obj['type_en']) && isset($obj['en'])) {
            $obj['type_en'] = (string) $obj['en'];
        }
        if (!isset($obj['type_name']) && isset($obj['name'])) {
            $obj['type_name'] = (string) $obj['name'];
        }

        return $obj;
    }

    /**
     * PB 播放组件读 `player_data` / `player_js` / `popedom`；`Play::show` 只注入 `player_aaaa` 与路径型 `player_js`。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function hydratePbPlayVars(array $data, string $page): array
    {
        if (!array_key_exists('player_aaaa', $data) && !array_key_exists('player_js', $data)) {
            return $data;
        }

        $player = is_array($data['player_aaaa'] ?? null) ? $data['player_aaaa'] : [];
        if (isset($data['obj']) && is_array($data['obj']) && $player !== []) {
            $data['obj']['player_info'] = $player;
        }

        $gate       = is_array($data['play_gate'] ?? null) ? $data['play_gate'] : [];
        $gateState  = (string) ($gate['state'] ?? 'ok');
        $standalone = in_array($page, ['vod/player', 'vod/downer'], true);

        $embedUrl = $gateState === 'embed' ? (string) ($gate['player_url'] ?? '') : '';
        $hasEmbed = $embedUrl !== '';

        if (!array_key_exists('player_data', $data)) {
            $json                = json_encode($player, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $data['player_data'] = $player === [] || (!$standalone && $gateState !== 'ok')
                ? ''
                : '<script type="text/javascript">var player_aaaa=' . (is_string($json) ? $json : '[]') . '</script>';
        }

        $rawJs = array_key_exists('player_js', $data) && is_string($data['player_js']) ? $data['player_js'] : '';
        if ($standalone || $gateState === 'ok') {
            $data['player_js'] = MacPlayerBootMarkup::forPlayPage($rawJs, $data);
        } else {
            $data['player_js'] = $hasEmbed ? self::playGateFrame($embedUrl) : '';
        }

        if (!array_key_exists('popedom', $data)) {
            $data['popedom'] = $standalone
                ? ['code' => 1, 'msg' => '', 'trysee' => 0, 'confirm' => 0]
                : self::pbPlayPopedom($gate, $hasEmbed);
        }

        return $data;
    }

    /**
     * PB 播放页不直接展示独立播放器页内部的门禁，只需决定外层播放器区：
     * 密码/试看/版权 `embed` 交给 iframe；`locked` 才渲染购买/升级门。
     *
     * @param array<string, mixed> $gate
     *
     * @return array{code: int, msg: string, trysee: int, confirm: int, points: int}
     */
    private static function pbPlayPopedom(array $gate, bool $hasEmbed): array
    {
        $state = (string) ($gate['state'] ?? 'ok');
        if ($state === 'ok' || ($state === 'embed' && $hasEmbed)) {
            return ['code' => 1, 'msg' => '', 'trysee' => 0, 'confirm' => 0, 'points' => 0];
        }

        if ($state === 'locked') {
            $code   = (int) ($gate['code'] ?? 3001);
            $code   = $code > 1 ? $code : 3001;
            $points = (int) ($gate['points'] ?? 0);

            return [
                'code'    => $code,
                'msg'     => '',
                'trysee'  => 0,
                'confirm' => $code === 3003 ? 1 : 0,
                'points'  => $points,
            ];
        }

        // 版权关闭或 embed 缺 URL 时 fail-closed，不能把空播放器误判成可播放。
        return ['code' => 3, 'msg' => '', 'trysee' => 0, 'confirm' => 0, 'points' => 0];
    }

    private static function playGateFrame(string $url): string
    {
        $src = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<div class="MacPlayer" style="z-index:99999;width:100%;height:100%;margin:0px;padding:0px;">'
            . '<iframe id="player_if" name="player_if" src="' . $src . '" '
            . 'style="z-index:9;width:100%;height:100%;" border="0" marginWidth="0" frameSpacing="0" '
            . 'marginHeight="0" frameBorder="0" scrolling="no" allowfullscreen="allowfullscreen" '
            . 'mozallowfullscreen="mozallowfullscreen" msallowfullscreen="msallowfullscreen" '
            . 'oallowfullscreen="oallowfullscreen" webkitallowfullscreen="webkitallowfullscreen"></iframe></div>';
    }

    /**
     * PB 筛选/列表组件读 `param.*`（对齐 v10 `mac_param_url()`）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function hydratePbListParam(App $app, array $data): array
    {
        if (isset($data['param']) && is_array($data['param'])) {
            return $data;
        }
        $data['param'] = V10PageContext::requestMacParam($app);

        return $data;
    }

    private static function previewOverlayRoot(App $app, string $materializedPackRoot): ?string
    {
        /** @var \app\Request $request */
        $request = $app->request;
        if ($request->themeDesignPreview === null || $request->themeDesignPreview === '' || !$request->themeDesignPbOverlay) {
            return null;
        }
        $overlay = $materializedPackRoot . DIRECTORY_SEPARATOR . PageBuilderPackOverlay::PREVIEW_OVERLAY_SUBDIR;

        return is_dir($overlay) ? $overlay : null;
    }

    private static function materializePreviewPackForTemplate(App $app, string $twigTemplate, ?int $typeMid = null): void
    {
        /** @var \app\Request $request */
        $request = $app->request;
        $theme   = $request->themeDesignPreview;
        if ($theme === null || $theme === '') {
            return;
        }

        $design = $app->make(ThemeDesignService::class);
        $draft  = $design->previewPayload($theme);
        $pages  = isset($draft['draft']['pages']) && is_array($draft['draft']['pages'])
            ? $draft['draft']['pages']
            : [];
        // 只有 Page Builder 草稿（有 `pages`）才编译预览覆盖层；普通主题的草稿预览照旧渲染包内模板（PR #1026 审核）。
        if ($pages === []) {
            return;
        }
        $pbRoute = PageRegistry::pbRouteForRuntimeTwig($twigTemplate, $pages, $typeMid);
        if ($pbRoute === null) {
            return;
        }

        $registry = $app->make(DynamicTemplatePackRegistry::class);
        if (!$registry->exists($theme)) {
            return;
        }
        $realBase = $app->make(DynamicTemplatePackCache::class)->materialize($theme);
        if ($realBase === null) {
            return;
        }

        $design->preparePreviewPack($theme, $realBase, $pbRoute);
        $request->themeDesignPbOverlay = true;
    }

    private static function templatePathTpl(App $app, \app\Request $request, string $pack): string
    {
        if ($request->themeDesignPreview !== null) {
            return '/td-pkg-asset/' . rawurlencode($pack) . '/';
        }

        $registry = $app->make(DynamicTemplatePackRegistry::class);
        if ($registry->exists($pack)) {
            $version = $registry->currentVersion($pack);
            $base    = \app\common\service\seo\SitemapObjectKeys::publicBaseUrl();
            if ($version !== null && $base !== null) {
                // fileKey(…, '') 已以 `/` 结尾，再补 `/` 会成 `files/<版本>//`：对象存储按字面键查，返回 400
                return rtrim($base, '/') . '/' . rtrim(\app\common\service\template\TemplatePackageKeys::fileKey($pack, $version, ''), '/') . '/';
            }
        }

        return '/theme/' . $pack . '/';
    }

    /**
     * @param string|null $dynamicPackName 动态包名；非 null 时剥 `{name}/` 前缀
     */
    /** ：动态模板包运行期编译缓存的位置（系统临时目录，无状态铁律允许的例外；每个节点各自编译一次）。 */
    private const DYNAMIC_CACHE_DIR = 'cmsai-twig-cache';

    /**
     * 前台渲染与构建期预编译共用的 Twig 环境。两边必须同一组扩展、同一个注册顺序、同一组选项，
     * 否则 Twig 的选项哈希不同、算出的模板类名不同，预编译产物在运行期命中不了。
     * `auto_reload`：加载缓存前比较模板源文件与产物的修改时间，源文件更新就重新编译，不用旧产物。
     */
    private static function environment(App $app, LoaderInterface $loader, ThemeExtension $theme, bool $v10Compat, ?CacheInterface $cache): Environment
    {
        $twig = new Environment($loader, ['cache' => $cache ?? false, 'auto_reload' => true]);
        $twig->addExtension($app->make(PageBuilderMacTwigExtension::class));
        $twig->addExtension($theme);
        if ($v10Compat) {
            $twig->addExtension($app->make(V10CompatExtension::class));
        }

        return $twig;
    }

    /**
     * ：内建主题包读构建期预编译目录（只读，运行期不落盘）；动态模板包在运行期才有内容，编译缓存放系统临时目录；
     * 主题设计器预览不缓存（草稿随时变化，只给后台看）。预编译目录不存在时不缓存，行为同未引入缓存前。
     */
    private static function twigCache(App $app, ?string $dynamicPackName): ?CacheInterface
    {
        /** @var \app\Request $request */
        $request = $app->request;
        if ($request->themeDesignPreview !== null) {
            return null;
        }
        if ($dynamicPackName !== null) {
            return new FilesystemCache(sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::DYNAMIC_CACHE_DIR, FilesystemCache::FORCE_BYTECODE_INVALIDATION);
        }
        $directory = self::compiledPath($app);

        return is_dir($directory) ? new ReadOnlyTwigCache($directory) : null;
    }

    /** 内建主题包预编译目录：`theme.compiled_path`，空串为 `app/common/resource/twig-cache/`（随发布包分发，不进库）。 */
    public static function compiledPath(App $app): string
    {
        $configured = (string) $app->config->get('theme.compiled_path', '');

        return $configured !== ''
            ? rtrim($configured, '/\\')
            : $app->getRootPath() . 'app' . DIRECTORY_SEPARATOR . 'common' . DIRECTORY_SEPARATOR . 'resource' . DIRECTORY_SEPARATOR . 'twig-cache';
    }

    /**
     * 构建期预编译（`php think theme:compile`，）：清空预编译目录后，编译主题根目录下每个内建包的全部 `*.twig`
     * （v10 转换包带 `V10CompatExtension`，同 `render()`）与 PB kit 的 `@shared` 片段。环境与 `render()` 同一个工厂。
     *
     * @return array{compiled: int, failed: array<string, string>}
     */
    public static function precompile(App $app): array
    {
        $directory = self::compiledPath($app);
        self::removeTree($directory);
        $cache = new FilesystemCache($directory);
        $theme = new ThemeExtension(
            $app->make(UrlRuleService::class),
            $app->make(ThemeDisplayConfigService::class),
            $app->make(ConfigService::class),
        );

        /** @var list<array{Environment, string}> $jobs [环境, 模板名] */
        $jobs     = [];
        $realBase = realpath($app->make(TemplateListService::class)->basePath());
        if ($realBase !== false) {
            $plain = self::environment($app, self::twigLoader($app, $realBase, null), $theme, false, $cache);
            $v10   = self::environment($app, self::twigLoader($app, $realBase, null), $theme, true, $cache);
            foreach (new \DirectoryIterator($realBase) as $entry) {
                if ($entry->isDot() || !$entry->isDir() || str_starts_with($entry->getFilename(), '.')) {
                    continue;
                }
                $pack = $entry->getFilename();
                $env  = self::isV10Compat($entry->getPathname()) ? $v10 : $plain;
                foreach (self::twigFiles($entry->getPathname()) as $relative) {
                    $jobs[] = [$env, $pack . '/' . $relative];
                }
            }
            $kitRoot = \app\common\service\pagebuilder\PageBuilderKitPaths::kitRoot();
            foreach (['twig', 'shared'] as $sub) {
                foreach (self::twigFiles($kitRoot . DIRECTORY_SEPARATOR . $sub) as $relative) {
                    $jobs[] = [$plain, '@shared/' . $relative];
                }
            }
        }

        $compiled = 0;
        $failed   = [];
        foreach ($jobs as [$env, $name]) {
            try {
                $env->load($name);
                ++$compiled;
            } catch (\Throwable $e) {
                $failed[$name] = $e->getMessage();
            }
        }

        return ['compiled' => $compiled, 'failed' => $failed];
    }

    /** @return list<string> `$root` 下全部 `*.twig` 的相对路径（`/` 分隔，排序后返回）；目录不存在为空。 */
    private static function twigFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'twig') {
                $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }

    private static function twigLoader(App $app, string $realBase, ?string $dynamicPackName, ?string $v10HtmlRoot = null): LoaderInterface
    {
        // ：rootPath 固定为应用根目录——Twig 缓存键是模板文件相对它的路径，默认的 getcwd() 在两种运行时、
        // 构建机与各节点上不一致，预编译产物会命中不了。
        $inner = new FilesystemLoader($realBase, $app->getRootPath());
        if ($v10HtmlRoot !== null) {
            // ：转换后的 v10 模板用 `@v10/<相对 html_dir 的路径>` 互相包含（v10 `{include}` 相对模板目录），
            // 不依赖包装进 v11 时起的名字。
            $inner->addPath($v10HtmlRoot, 'v10');
        }
        if (is_dir($realBase)) {
            $inner->addPath($realBase);
        }

        $overlayRoot = self::previewOverlayRoot($app, $realBase);
        if ($overlayRoot !== null) {
            // 预览草稿编译产物须先于已发布包内同名模板命中（addPath 是追加，会被包根遮住）。
            $inner->prependPath($overlayRoot);
        }

        $kitRoot    = \app\common\service\pagebuilder\PageBuilderKitPaths::kitRoot();
        $sharedTwig = $kitRoot . DIRECTORY_SEPARATOR . 'twig';
        if (is_dir($sharedTwig)) {
            $inner->addPath($sharedTwig, 'shared');
        }
        $sharedFragments = $kitRoot . DIRECTORY_SEPARATOR . 'shared';
        if (is_dir($sharedFragments)) {
            // PB 组件 `@shared/icon.twig` 等在 kit `shared/`，与 `components.twig`（kit `twig/`）共用命名空间。
            $inner->addPath($sharedFragments, 'shared');
        }

        if ($dynamicPackName === null) {
            return $inner;
        }

        return new DynamicPackTwigLoader($inner, $dynamicPackName);
    }
}
