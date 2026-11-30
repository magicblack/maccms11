<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\legacyapi\LegacyIndexAjaxService;
use app\common\service\seo\LegacyIndexLinkResolver;
use app\common\service\seo\LegacyRewriteLinkResolver;
use app\common\service\seo\LegacyStaticPathResolver;
use app\common\service\UrlRuleService;
use app\common\util\InstallDir;
use app\common\util\LegacyJumpPage;
use think\App;
use think\exception\HttpException;
use think\exception\RouteNotFoundException;
use think\Response;

/**
 * 伪静态兜底路由的反解调度（阶段 19「伪静态路由引擎」设计批次三，设计文档
 *  第 5 节）。
 *
 * 挂在 `app/web/route/route.php` 的 `Route::miss(..., 'get')`——**批次四
 * 从最初的通配 `Route::get('[:path]', ...)->pattern(['path' =>
 * '.+'])->completeMatch()` 改为 `miss()`**（该文件兜底规则的注释有完整
 * 返工记录）：通配规则按"声明顺序"匹配，会拦下**任何在它之后才注册的
 * 路由**，不止是同文件里排在它后面的规则——`tests/Feature/Session/
 * ValkeySessionDegradeHttpTest.php` 在路由加载完成后动态注册的探测路由
 * 因此被截胡。`miss()` 是"当前分组内**全部**规则都检查完仍未命中"才触发
 * 的处理器，与其它规则的注册时刻无关，天然不会抢注册时序更晚的路由，
 * 也就不需要"必须是文件最后一行"这条脆弱的位置约束（设计 §5.1 原文的
 * "排在最后一行"表述随之过期，miss 语义上等价于"永远最后被检查"）。
 *
 * **不含业务逻辑，只做转发**：{@see UrlRuleService::parseAny()} 反解出
 * 页型与参数后，本类直接实例化对应内容类型既有的控制器、调用其公开方法
 * （`Vod::show()`/`Type::show()`/…），不重新查库、不重新组装数据、不重新
 * 判定可见性——这些方法本身完全不需要改。转发写法与
 * `app\common\job\Static\WarmJob::processPageType()` 已有的
 * `$app->make($controllerClass)->show(...)` 是同一种"直接实例化目标控制器
 * 并调用其公开方法"的既有先例，不新起一套转发机制（`$app->make()` 走
 * 容器解析，目标控制器的构造函数依赖照常自动注入）。
 *
 * **页面缓存键天然一致**：转发调用的是与直接访问完全相同的控制器方法、
 * 相同的参数（`$id`/`$en`/`$sid`/`$nid`），而 `PageCacheGate::remember()`
 * 的缓存 key 由调用方传入的**字面量路由标识**（如 `'/vod/' . $id`）而不是
 * 请求的实际 URL 拼成（{@see \app\common\util\PageCacheGate} 类文档），
 * 因此同一条内容不论从 `/vod/{id}`（显式路由）还是
 * `/vod/{id}.html`（本类兜底转发）访问，落到的都是同一个缓存 key，不会
 * 出现"同一页面两个键"的问题（设计文档 §2.3 早已指出这一点，本类不需要
 * 为此新增任何处理）。
 *
 * **中间件/可见性判定不被绕过**：本类只是 `web` 应用内的另一个控制器，
 * 请求仍然完整走一遍 `app/web/middleware.php` 声明的全部中间件（域名解析、
 * 维护模式、PC/WAP 切换与站点模板选择、XSS 过滤等），多站点场景下与显式
 * 路由访问完全对等；可见性判定（审核状态/回收站）在目标控制器调用的
 * Service 内部，转发不经过任何旁路。
 *
 * **兜底链可继续追加**：`url_rule` 反解失败后，`show()` 按顺序追加下一
 * 环——按 `url_rule_history`（{@see \app\common\service\ConfigService::
 * recordUrlRuleHistory()} 写入）从新到旧反解旧链接，命中且内容仍存在则
 * 301 到当前规则生成的新地址（{@see UrlRuleService::resolveOldLink()}/
 * {@see UrlRuleService::buildFromResolved()}，阶段 19「伪静态路由引擎」
 * 设计批次四，设计 §7.2，验收方决定第 2 条：不设保留期、历史版本永久
 * 保留、按历史版本依次反解）；两环都未命中才 404。阶段 19L 计划 §5.2 的
 * v10 `index.php/...` 旧链接反解仍是留给后续任务包的环节，本包不实现，
 * `show()` 保持"逐环尝试，否则往下走到 404"这一独立分支形状，确保后续
 * 批次能在不改动本方法整体结构的前提下继续插入。
 *
 * **301 响应不写页面缓存**：`show()` 的 301 分支直接 `redirect()` 返回，
 * 不经过任何控制器的 `PageCacheGate::remember()`（那只发生在 {@see
 * forward()} 转发到的目标控制器内部，且只在反解命中**现行**规则时才会
 * 走到），与 `PcWapSwitch` 中间件"302 响应不得写入页面缓存"同一口径
 * （见该类文档）。
 *
 * **规则变更不产生"旧地址的陈旧缓存条目"**：`PageCacheGate` 的缓存 key
 * 由目标控制器传入的**字面量路由标识**（如 `'/vod/' . $id`）构成，与
 * 访问时使用的 URL 形状无关（类文档「页面缓存键天然一致」）——不论内容
 * 是通过原生路由、现行 `url_rule` 规则、还是本类新增的旧链接 301 到达，
 * 落到的都是**同一个**缓存条目，因此 `url_rule` 模板变更**不会**产生
 * 任何"指向旧 URL 形状的陈旧缓存"需要清理：可能变化的只是"访问同一条
 * 内容时经过的 URL 字符串"，从不是"这条内容对应哪个缓存 key"。反证测试
 * 见 `tests/Feature/WebUrlRuleDispatchHttpTest.php`「规则变更后缓存条目」
 * 一节。
 */
final class UrlRuleDispatch extends BaseController
{
    /**
     * @var array<string, class-string<Actor|Art|Live|Manga|Role|Topic|Vod|Website>>
     *      8 个"整型 id → show(id, lang)"签名一致的详情页型，`art` 额外支持
     *      可选的分页参数（见 `forward()`）。
     */
    private const DETAIL_CONTROLLERS = [
        'vod'     => Vod::class,
        'art'     => Art::class,
        'manga'   => Manga::class,
        'actor'   => Actor::class,
        'role'    => Role::class,
        'topic'   => Topic::class,
        'website' => Website::class,
        'live'    => Live::class,
    ];

    public function __construct(
        App $app,
        private readonly UrlRuleService $urlRuleService,
        private readonly DomainResolver $domainResolver,
        private readonly LegacyIndexLinkResolver $legacyIndexLinkResolver,
        private readonly LegacyRewriteLinkResolver $legacyRewriteLinkResolver,
        private readonly ConfigService $configService,
        private readonly LegacyStaticPathResolver $legacyStaticPathResolver,
    ) {
        parent::__construct($app);
    }

    public function show(string $path): Response
    {
        // `$path` 由 `app/web/route/route.php` 的 `Route::miss()` 闭包
        // 传入 `$request->pathinfo()`（阶段 19 批次四返工，见该文件兜底
        // 规则的注释）——**未经**`config/route.php` 的 `url_html_suffix`
        // 剥离，`.html` 等后缀原样保留，不需要再像批次三那样用
        // `$this->request->ext()` 手工把后缀补回来。
        // ：v10 `rewrite.status=0` 的地址带 `index.php/` 前缀。FrankenPHP 按 `.php` 切掉它，nginx 与测试把整条交给应用
        // （同 `route.php` `index.php/user/ulog_del` 的注释），这里统一去掉，现行模板、静态路径、伪静态规则都按去掉后的路径识别。
        $bare        = str_starts_with($path, 'index.php/') ? substr($path, 10) : $path;
        $requestPath = '/' . $bare;

        $matched = $this->urlRuleService->parseAny($requestPath);

        if ($matched !== null) {
            return $this->forward($matched['type'], $matched['params']);
        }

        // ：v10 前台小接口 `ajax/data|suggest|…`、`qrcode/index`、`verify/check`（含 `index.php/` 前缀），同址输出。
        $indexAjax = $this->legacyIndexLinkResolver->resolveIndexAjax($path);
        if ($indexAjax !== null) {
            return $this->app->make(LegacyIndexAjaxService::class)->handle($indexAjax['controller'], $indexAjax['action'], $this->request, $indexAjax['params']);
        }

        // ：v10 片段接口 `<模块>/ajax_show|ajax_search|ajax_detail`（含 `index.php/` 前缀），同址输出、不 301。
        $ajax = $this->legacyIndexLinkResolver->resolveAjax($path, (array) $this->request->get());
        if ($ajax !== null) {
            return $this->forwardAjax($ajax['template'], $ajax['target']);
        }

        // ：v10 地址发布页旧地址 `publish-<id>`（组详情）、`sitehome`（进入本站）——v10 只在门闸开启时把这两条前插进路由表，
        // 同址输出；门闸关闭时不认，往下走（最终 404）。
        $publish = $this->legacyIndexLinkResolver->resolvePublishRoute($path);
        if ($publish !== null && (bool) $this->configService->get('site')['publish_status']) {
            $index = $this->app->make(Index::class);

            return $publish['action'] === 'home' ? $index->home() : $index->publishGroup($publish['id']);
        }

        // ：v10 静态生成旧地址（`legacy.static_paths`）——目录形态、`index.html` 文件形态、分页、`?id-sid-nid` 集数、
        // 列表首页等，同址 200（照 v10：旧地址就是页面本身）。排在伪静态规则之前：开了静态的页型 v10 不走伪静态。
        $static = $this->legacyStaticPathResolver->resolve($bare, (string) $this->request->query());
        if ($static !== null) {
            return $this->forwardLegacyPage($static['forward'], $static['args'], $static['query']);
        }

        // ：v10 自定义伪静态（`legacy.rewrite_routes`）——列表、频道、搜索等 v11 不归 `url_rule` 管的页面同址
        // 转发（200），内容页的非主形态 301 到现行地址。排在历史模板之前：v10 规则是站点升级前真实在用的形态。
        $rewrite = $this->legacyRewriteLinkResolver->resolve($bare);
        if ($rewrite !== null) {
            if (array_key_exists('forward', $rewrite)) {
                return $this->forwardLegacyPage($rewrite['forward'], $rewrite['args'], $rewrite['query']);
            }
            $redirect = array_key_exists('fixed_path', $rewrite)
                ? $this->redirectToPath($rewrite['fixed_path'])
                : $this->redirectToCurrentAddress($rewrite['type'], $rewrite['params']);
            if ($redirect !== null) {
                return $redirect;
            }

            throw new HttpException(404);
        }

        // 兜底链第二环——旧链接 301（类文档「兜底链可继续追加」，设计
        // §7.2）：现行 12 个模板都未命中后，按历史版本从新到旧依次反解，
        // 命中且内容仍存在才 301，否则继续往下走到 404（不 301 到死链）。
        $old = $this->urlRuleService->resolveOldLink($requestPath);
        if ($old !== null) {
            $redirect = $this->redirectToCurrentAddress($old['type'], $old['params']);
            if ($redirect !== null) {
                return $redirect;
            }
        }

        // 兜底链第三环——v10 `index.php/...` 旧链接：v10 出厂动态 URL
        // （`index.php/vod/detail/id/123.html`）反解成现行 `url_rule` 生成的地址并 301；固定页与搜索页
        // 直接 301 到对应路径。内容不存在（`buildFromResolved()` 返回 null）或站点域名/协议拿不准都不
        // 301，继续往下走到 404。
        $legacy = $this->legacyIndexLinkResolver->resolve($path, (array) $this->request->get());
        if ($legacy !== null) {
            $redirect = array_key_exists('fixed_path', $legacy)
                ? $this->redirectToPath($legacy['fixed_path'])
                : $this->redirectToCurrentAddress($legacy['type'], $legacy['params'], $legacy['query']);
            if ($redirect !== null) {
                return $redirect;
            }
        }

        // 兜底链的延续点——见类文档「兜底链可继续追加」。
        // 用 `throw` 而不是 `abort()`：两者运行时效果完全一致（`abort()`
        // 内部就是 `throw new HttpException(...)`，见 vendor helper.php），
        // 但本方法声明返回 `Response`、这条又是方法的最后一条语句、之后
        // 没有别的 `return`——`throw` 是语言结构，PHPStan 能据此判定这条
        // 分支必然终止；`abort()` 是一次普通函数调用，PHPStan 不会顺着
        // 它的函数体反推出"这次调用必然抛异常"，会误报"应返回 Response
        // 但缺少 return 语句"。同一取舍见本类 `forward()` 末尾。
        // ：整条兜底链都没认出这个地址＝路由未命中，抛 `RouteNotFoundException`（仍是 404），
        // 不走 `template.page_404` 自定义模板（v10 的 `page_error()` 只用于详情类页面取不到内容）。
        throw new RouteNotFoundException();
    }

    /**
     * 把 {@see UrlRuleService::resolveOldLink()} 的反解结果转成一个 301
     * 响应，目标域名用**当前请求所属站点**的 canonical（设计 §7.2「多站：
     * 301 目标域名用当前请求所属站点的 canonical」）——`$request->
     * domainContext['site_id']` 由 `app\api\middleware\DomainResolve`
     * 中间件写入（已挂在 `app/web/middleware.php`，见 `app\common\job\
     * Static\WarmJob`/`app\common\service\seo\SeoMetaService` 同一读取
     * 方式），默认站点为 `null`。协议判断与 `SeoMetaService::
     * canonicalUrl()` 同一口径：默认站点用 `canonicalScheme()`（两个数据
     * 源矛盾时拿不准协议，返回 `null`，本方法据此放弃这次 301、让调用方
     * 继续往下走到 404，不猜协议）；具体站点没有独立协议配置可交叉核对，
     * 用 `bestEffortScheme()`。
     *
     * @param array<string, int|string> $params
     * @param array<string, string>     $query  追加到目标地址的查询串
     */
    private function redirectToCurrentAddress(string $type, array $params, array $query = []): ?Response
    {
        $newPath = $this->urlRuleService->buildFromResolved($type, $params);
        if ($newPath === null) {
            return null;
        }

        return $this->redirectToPath($query === [] ? $newPath : $newPath . '?' . http_build_query($query));
    }

    /**
     * 301 到「当前请求所属站点 canonical 域名」（请求来自手机域名时为该站点的手机域名，）下的给定路径（可带查询串）。固定页、搜索页与
     * {@see redirectToCurrentAddress()} 共用这一段：域名取不到、协议拿不准（两个数据源矛盾）就放弃
     * （返回 `null`，调用方继续往下走到 404），不猜协议。
     */
    private function redirectToPath(string $pathWithQuery): ?Response
    {
        /** @var array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool}|null $domainContext */
        $domainContext = $this->request->domainContext;
        $siteId        = $domainContext['site_id'] ?? null;
        $pathPrefixed  = InstallDir::prefix($pathWithQuery, InstallDir::current());

        // ：请求来自手机域名时目标留在同站点的手机域名上——否则先 301 到 PC 域名、再被 UA 302 回手机域名，
        // 搜索引擎还会把手机域名下的旧链接规范到 PC 地址。站点没有手机域名时照旧用 canonical 域名。
        $domain = (($domainContext['is_mobile'] ?? false) === true ? $this->domainResolver->mobileDomainForSite($siteId) : null)
            ?? $this->domainResolver->canonicalDomain($siteId);
        if ($domain === null) {
            return null;
        }

        $scheme = $siteId === null ? $this->domainResolver->canonicalScheme() : $this->domainResolver->bestEffortScheme();
        if ($scheme === null) {
            return null;
        }

        // 仅本地/预览主机（localhost / *.localhost）在 Host 与 canonical 不一致时改相对 301，
        // 避免离开预览栈；生产多域/别名站仍 301 到 canonical，不削弱收敛。
        $requestHost    = $this->request->host(true);
        $isLocalPreview = $requestHost === 'localhost'
            || $requestHost            === '127.0.0.1'
            || str_ends_with($requestHost, '.localhost');
        if ($isLocalPreview && $requestHost !== $domain) {
            return redirect($pathPrefixed, 301);
        }

        return redirect($scheme . '://' . $this->domainResolver->authorityFor($domain) . $pathPrefixed, 301);
    }

    /**
     * ：把 v10 伪静态规则落到 v11 的非 `url_rule` 页面。`$query` 是换算好的 v11 查询键，合并进本次请求的
     * GET 参数（v10 路径变量优先于查询串，同 `LegacyIndexLinkResolver`）后直接调目标控制器——同 {@see forward()}，
     * 中间件与可见性判定都不被绕过，页面缓存键由目标控制器按自己的字面量路由标识与白名单查询键生成。
     *
     * @param array<string, int|string> $args
     * @param array<string, string>     $query
     */
    private function forwardLegacyPage(string $handler, array $args, array $query): Response
    {
        if ($query !== []) {
            $this->request->withGet(array_merge((array) $this->request->get(), $query));
        }

        return match ($handler) {
            'index'      => $this->app->make(Index::class)->index(''),
            'map'        => $this->app->make(Map::class)->index(''),
            'gbook'      => $this->app->make(Gbook::class)->index(''),
            'topic'      => $this->app->make(Topic::class)->index(''),
            'actor'      => $this->app->make(Actor::class)->index(''),
            'role'       => $this->app->make(Role::class)->index(''),
            'type'       => $this->app->make(Type::class)->show((string) $args['en'], ''),
            'search'     => $this->app->make(Search::class)->show(''),
            'search_hub' => $this->app->make(Search::class)->hub(''),
            'plot'       => $this->app->make(Plot::class)->show((int) $args['id'], ''),
            'label'      => $this->app->make(Label::class)->show((string) $args['file'], ''),
            'label_rank' => $this->app->make(Label::class)->rank(''),
            'rss'        => $this->app->make(Rss::class)->index((string) $args['variant']),
            'art_page'   => $this->app->make(Art::class)->page((int) $args['id'], (int) $args['page'], ''),
            // ：v10 静态生成旧地址（LegacyStaticPathResolver）落到的页面。
            'detail'     => $this->forward((string) $args['type'], ['id' => (int) $args['id']]),
            'episode'    => $this->forward((string) $args['type'], ['id' => (int) $args['id'], 'sid' => (int) $args['sid'], 'nid' => (int) $args['nid']]),
            'plot_index' => $this->app->make(Plot::class)->index(''),
            'website'    => $this->app->make(Website::class)->index(''),
            'vod_role'   => $this->app->make(VodRole::class)->show((int) $args['id'], ''),
            default      => throw new HttpException(404),
        };
    }

    /**
     * ：v10 `Base::check_ajax()`（`content_list.ajax_page` 关闭时 v10 `error()` 提示页）之后，把请求转给同名非 ajax 页面的
     * 控制器（与 {@see forward()} 同一转发方式，中间件与可见性判定不被绕过），由 `Request::$ajaxTemplate` 让
     * `ThemeRenderer` 改渲染 `<模块>/ajax_*` 片段模板。
     *
     * @param array<string, mixed>|null $target {@see LegacyIndexLinkResolver::resolveAjax()}
     */
    private function forwardAjax(string $template, ?array $target): Response
    {
        if (!(bool) $this->configService->get('content_list')['ajax_page']) {
            return LegacyJumpPage::error($this->request, lang('legacy.ajax_close'));
        }
        if ($target === null) {
            throw new HttpException(404);
        }

        $this->request->ajaxTemplate = $template;
        /** @var array<string, string> $query */
        $query = is_array($target['query'] ?? null) ? $target['query'] : [];
        if ($query !== []) {
            $this->request->withGet(array_merge((array) $this->request->get(), $query));
        }

        return match ($target['handler']) {
            'type'        => $this->app->make(Type::class)->show((string) $target['en'], ''),
            'role_index'  => $this->app->make(Role::class)->index(''),
            'search'      => $this->app->make(Search::class)->show(''),
            'plot_search' => $this->app->make(Plot::class)->search(''),
            'plot_detail' => $this->app->make(Plot::class)->show((int) $target['id'], ''),
            'detail'      => $this->forward((string) $target['type'], ['id' => (int) $target['id']]),
            default       => throw new HttpException(404),
        };
    }

    /**
     * @param array<string, int|string> $params
     */
    private function forward(string $type, array $params): Response
    {
        if (isset(self::DETAIL_CONTROLLERS[$type])) {
            if ($type === 'art' && array_key_exists('page', $params)) {
                // {@see \app\common\util\UrlRuleTemplate} §3.5 可选分页尾段：
                // 站长若把 `url_rule.art` 模板最后一段配成纯 `{page}`，
                // 反解结果会带一个 `page` 键（省略时补 1），此时应转发到
                // 文章阅读页而不是详情页——两者共用同一个 `art` 页型模板，
                // 由是否出现分页参数决定落到哪个既有控制器动作，不新增
                // 页型键（默认配置下 `url_rule.art` 没有可选分页尾段，
                // `page` 键不会出现，这条分支不影响默认行为）。
                return $this->app->make(Art::class)->page((int) $params['id'], (int) $params['page'], '');
            }

            // `self::DETAIL_CONTROLLERS[$type]` 静态类型是
            // `class-string<Actor|Art|...>` 联合类型（不是字面量单一
            // 类名），`Container::make()` 的 `@template T` 推不出联合返回
            // 类型，需要显式标注——同 `WarmJob::processPageType()` 同一
            // 场景下的既有写法。
            /** @var Actor|Art|Live|Manga|Role|Topic|Vod|Website $controller */
            $controller = $this->app->make(self::DETAIL_CONTROLLERS[$type]);

            return $controller->show((int) $params['id'], '');
        }

        // 下面四支用的都是字面量类名常量，`Container::make()` 的
        // `@template T` 能精确推导，不需要额外标注（同
        // `ThemeRenderer::render()` 对 `$app->make(ConfigService::class)`
        // 的既有写法）。
        if ($type === 'type') {
            return $this->app->make(Type::class)->show((string) $params['en'], '');
        }

        if ($type === 'play') {
            return $this->app->make(Play::class)->show((int) $params['id'], (int) $params['sid'], (int) $params['nid'], '');
        }

        if ($type === 'down') {
            return $this->app->make(Down::class)->show((int) $params['id'], (int) $params['sid'], (int) $params['nid'], '');
        }

        if ($type === 'manga_chapter') {
            return $this->app->make(Manga::class)->chapter((int) $params['id'], (int) $params['sid'], (int) $params['nid'], '');
        }

        // UrlRuleService::TYPES 恰好是 DETAIL_CONTROLLERS 的 8 个键加上
        // 上面列出的 4 个，理论不可达，仅作防御。`throw` 而不是 `abort()`
        // 的理由同 `show()` 末尾的同一条注释。
        throw new HttpException(404);
    }
}
