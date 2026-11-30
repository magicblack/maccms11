<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\SitePresentationResolver;
use Closure;
use think\App;
use think\Response;
use think\response\Json;

/**
 * `app/web` 页面渲染统一接入 `PageCacheService`（阶段 18U「静态生成」，
 *  方案 B）。
 *
 * 阶段 14B 交付的 `PageCacheService`/`PageCacheInvalidator` 此前只有失效
 * （写侧）接了线，读侧（`get()`/`put()`）从未被任何控制器调用——`page_cache`
 * scope 自己的注释也预告了"下一步是路由/主题接入"。本类就是这一棒：包裹
 * `app/web` 各控制器最终的渲染调用，命中缓存直接返回，未命中渲染后按
 * `PageCacheInvalidator` 既有的标签体系写入缓存，使内容更新时既有的失效
 * 调用自动覆盖到这里新写入的 key，不需要为本类另建一套失效逻辑。
 *
 * **域名缺失时直接放弃缓存，只渲染**：`$app->request->domainContext` 由
 * `DomainResolve` 中间件写入（阶段 18U 补挂到 `app/web/middleware.php`）；
 * 理论上不应该为 null，但缓存基础设施故障/缺失不应该让页面渲染失败——
 * 这里选择"跳过缓存、直接渲染"而不是抛异常，与 `PageCacheService::
 * keyFromRequest()`（该方法用于未来可能的其它接入点）刻意选择"抛异常逼
 * 调用方先接好中间件"是不同的取舍：那个方法面向的是尚未接入、必须显式
 * 提醒开发者的场景；这里是已经接好中间件的生产路径上，缓存基础设施的
 * 可用性不应该成为页面能否渲染的单点故障。
 *
 * **`force_refresh`：只能来自 `WarmJob`，不是公开查询参数**：见
 * `\app\Request::$staticForceRefresh` 类文档。真实访客请求永远读到
 * `false`，不会被用作缓存击穿手段。
 *
 * **缓存 key 的模板包分量（阶段 18W「多站（站群）能力」计划任务包
 * 18W-3）**：`$request->activeTemplatePack`（由 `app\common\middleware\
 * PcWapSwitch` 写入，见该类与 `PageCacheService` 类文档「模板包分量」
 * 一节）随 `$request->domainContext['domain']` 一并读取，未经过该中间件
 * （如未挂它的应用、`WarmJob` 未显式设置时）为 `null`，本类原样传空串给
 * `buildKey()`——与本参数新增前的 key 相比只是多一个恒为空的分量，不影响
 * 相对比较，行为与新增前一致。**`html_dir`（阶段 18W-5）**：
 * `$request->activeHtmlDir` 与模板包一起并入同一个分量，见
 * `PageCacheService::templateKeyComponent()`。
 *
 * **只缓存 200 响应**：404（`abort(404)`）等异常路径由 `$render` 闭包直接
 * 抛出，调用栈根本到不了 `put()` 那一步，不需要额外判断；`$render()` 正常
 * 返回但状态码非 200 的情况同样不缓存。闭包结果带 `cacheable=false` 时也不缓存（：
 * 内容是否可见取决于访问者身份上的解锁状态，而缓存键只区分登录/未登录）。
 *
 * **域名整域失效标签（阶段 19 任务包 TPL-1）**：每次成功写入除了
 * `$render` 闭包算出的具体标签外，本类还会额外打上
 * `PageCacheInvalidator::domainTag($domain)`——模板切换/在线编辑保存
 * 这类"改变该域名下全部页面渲染结果"的事件，只需要调用
 * `PageCacheInvalidator::invalidateDomain($domain)` 一次即可让该域名
 * 下全部已缓存页面失效，不需要逐个内容域改造去算标签。
 *
 * **登录态**：`$authenticated` 由调用方按 `ClientIdentity::parseUserId()`
 * 是否为 0 判定，直接传给 `PageCacheService::put()`——`disable_for_
 * authenticated`（默认 `true`）时该方法自身会拒绝写入，本类不重复判断，
 * 也不允许调用方绕过（`$authenticated` 只用于决定 key 与是否可写，本类
 * 不提供任何"强制缓存登录态响应"的旁路）。
 *
 * **`$render` 必须包含整条数据查询链路，不能只包裹渲染**（中间状态返工
 * 教训）：本类最初的版本只接受一个返回 `Response` 的闭包，调用方（`app/web`
 * 的 10 个控制器）在调用 `remember()` 之前就先查库拿到内容、算完失效标签，
 * 只把最后一步 `ThemeRenderer::render()` 包进闭包。这样"命中即返回"确实
 * 生效了（不会重复渲染），但**缓存命中时数据库查询照样执行了一遍**——
 * 因为查询发生在闭包外面，remember() 判断命中之后直接 `return`，那次查询
 * 已经白做了。缓存本该省掉的正是这次查询，结果完全没省到，只省了渲染
 * （而渲染在没有激活主题时是 `json_encode`，成本本来就可以忽略）。
 *
 * 现在的签名要求 `$render` 返回 `array{response: Response, tags: array<int,
 * string>}`，闭包内部完成"查库 → 404 判定 → 组装数据 → 算失效标签 →
 * 渲染"整条链路，`remember()` 只在**没有命中缓存**（或 `force_refresh`）时
 * 才调用它一次。标签因此也只能在闭包内部算出来（标签依赖内容行的
 * `type_id` 等字段，天然只有查完库才知道），不能再作为独立参数在调用前
 * 传入——这正是强制调用方不能提前查库的机制，不是靠注释约束。
 */
final class PageCacheGate
{
    /**
     * @param array<int, string>                                     $allowedQueryKeys 同一路由认可的查询键白名单，见
     *                                                                                  `PageCacheService::buildKey()`
     * @param Closure(): array{response: Response, tags: array<int, string>, cacheable?: bool} $render 只在缓存未命中（或
     *                                                                                  `force_refresh`）时才会被调用一次；查库、
     *                                                                                  404 判定、组装数据、算失效标签、渲染全部
     *                                                                                  收在闭包内部，见类文档「`$render` 必须
     *                                                                                  包含整条数据查询链路」。
     */
    public static function remember(
        App $app,
        PageCacheService $pageCacheService,
        string $lang,
        string $route,
        string $ttlPageType,
        array $allowedQueryKeys,
        bool $authenticated,
        Closure $render,
    ): Response {
        // $app->request 的静态类型是 think\Request（think\App 的 @property
        // 注解），但 app/provider.php 已把容器绑定覆写成 \app\Request，运行时
        // 必然是子类，同 BaseController::__construct() 的既有写法。
        /** @var \app\Request $request */
        $request = $app->request;

        // ：主题设计器预览态（令牌有效，渲染的是未发布的草稿）既不读也不写页面缓存——
        // 读会拿到别人缓存的线上页面，写会让草稿内容被后续普通访客命中。
        if ($request->themeDesignPreview !== null) {
            return self::renderOnly($render);
        }

        // ：v10 片段接口（`ajax_show` 等）复用整页的控制器与缓存键，渲染的却是 `<模块>/ajax_*` 片段模板——
        // 读会拿到整页缓存，写会让整页访客命中片段。片段不进页面缓存。
        if ($request->ajaxTemplate !== null) {
            return self::renderOnly($render);
        }

        // ：htmx 片段请求（`HX-Request: true`）同一 URL 渲染的是没有 `<html>` 的片段，缓存键里没有这个维度——
        // 读会拿到整页、写会让整页访客命中残片（任何人带个请求头就能投毒）。同 #635，片段不读也不写页面缓存。
        if (ThemeRenderer::isHtmxRequest($request)) {
            return self::renderOnly($render);
        }

        $domain = $request->domainContext['domain'] ?? null;
        if (!is_string($domain) || $domain === '') {
            return self::renderOnly($render);
        }

        // ：开着「按会员组过滤分类」时，登录会员的页面内容随会员组变化，而缓存键只区分「已登录/未登录」，
        // 不能让不同会员组共用一份缓存，直接旁路（游客恒为同一个组，仍可缓存）。
        if ($authenticated && (bool) $app->make(ConfigService::class)->get('content_list')['popedom_filter']) {
            return self::renderOnly($render);
        }

        // ：随机次序（`order=rnd`，v10 `by=rnd`）每次请求都要重新随机，不读不写页面缓存（v10 同样不缓存随机列表）。
        if (in_array('order', $allowedQueryKeys, true) && $request->get('order') === ContentListOrder::RANDOM) {
            return self::renderOnly($render);
        }

        $key = $pageCacheService->buildKey(
            $domain,
            $lang,
            $route,
            $request->get(),
            $allowedQueryKeys,
            $authenticated,
            PageCacheService::templateKeyComponent(
                $request->activeTemplatePack,
                $request->activeHtmlDir,
                $app->make(SitePresentationResolver::class)->adsKeyVariant($request->domainContext['site_id'] ?? null, $request->activeAdsDir),
            ),
        );

        if (!$request->staticForceRefresh) {
            $cached = $pageCacheService->get($key);
            if (self::isCachedPayload($cached)) {
                // ：缓存命中也要带回页面的统计内容维度（v10 埋点在页面缓存短路之前，命中照样记分类）。
                $request->analyticsContent = self::analyticsContent($cached['analytics'] ?? null);
                // ：进页面缓存的都是 v10 `label_fetch()` 那类会记浏览的页面——不记的会员中心（`MemberPageController` 结构上不调本类）
                // 与站点发布页（`Index::index()` 在调用本类之前就渲染返回）都到不了这里。
                $request->analyticsPage = true;

                return self::replay($cached['body'], $cached['response_type']);
            }
        }

        // ：只有「这份 HTML 真的可能写入、并被其他访客复用」时才标 shared。
        // `page_cache.enabled=false` 时 get/put 恒旁路，旧实现仍无条件置 shared，ThemeRenderer
        // 把 user 打成游客；PB 登录只发 v10 Cookie、不发 Bearer，客户端 /api/auth/me 也补不上。
        // 登录态且 disable_for_authenticated（默认 true）时 put 同样不写，也不该抹个人数据。
        $shared = $pageCacheService->isEnabled()
            && !($authenticated && $pageCacheService->disableForAuthenticated());
        $request->pageCacheShared = $shared;
        $result                   = $render();
        $response                 = $result['response'];

        // 审核补：没标 shared 的渲染带着会员个人数据，绝不能写缓存。不能只靠 put() 自己再判一次——
        // 它在渲染之后重读配置，渲染期间若有人在后台打开页面缓存，就会把这份个人数据写进共享键。
        // ：`cacheable=false`（如设了访问密码的详情页，是否已验证按访问者身份而定）不写缓存。
        if ($shared && $response->getCode() === 200 && ($result['cacheable'] ?? true)) {
            // 阶段 19 任务包 TPL-1：每一次写入都额外打上该域名的整域失效
            // 标签（`PageCacheInvalidator::domainTag()`），不需要调用方
            // （本类现有的 10 个 `app/web` 控制器）逐个改造去算这个标签——
            // 域名本身在本方法开头已经从 `domainContext` 读到，直接复用。
            $pageCacheService->put(
                $key,
                // ：内容页才多存一项统计维度，其余页面的缓存条目与改动前逐字节相同。
                ['body' => $response->getContent(), 'response_type' => self::responseType($response)] + ($request->analyticsContent === null ? [] : ['analytics' => $request->analyticsContent]),
                [...$result['tags'], PageCacheInvalidator::domainTag($domain)],
                $authenticated,
                $pageCacheService->ttlFor($ttlPageType),
            );
        }

        return $response;
    }

    /**
     * 域名缺失（缓存基础设施不可用）时的退化路径：只要渲染结果，不需要标签
     * （反正不会写缓存）。
     *
     * @param Closure(): array{response: Response, tags: array<int, string>, cacheable?: bool} $render
     */
    private static function renderOnly(Closure $render): Response
    {
        return $render()['response'];
    }

    /**
     * @phpstan-assert-if-true array{body: string, response_type: string, analytics?: mixed} $value
     */
    private static function isCachedPayload(mixed $value): bool
    {
        return is_array($value)
            && isset($value['body'], $value['response_type'])
            && is_string($value['body'])
            && is_string($value['response_type']);
    }

    private static function responseType(Response $response): string
    {
        return $response instanceof Json ? 'json' : 'html';
    }

    /**
     * 把缓存里的原始响应字节原样回放，不能用 `response($body, 200, [],
     * 'json')` 重新走一遍 `think\response\Json`——`Json::output()` 会对
     * 传入值再做一次 `json_encode()`；`$body` 存进 Valkey 时已经是
     * `Response::getContent()` 拿到的、**已经编码过**的 JSON 文本，再编码
     * 一次会把整段 JSON 字符串当成标量值包一层引号转义，变成双重编码
     * （客户端拿到的是一个"JSON 字符串的 JSON 字符串"，不是原来的对象/
     * 数组）。这是接手时用真实 HTTP 请求实测（`decodeJson()` 断言）才抓到
     * 的缺陷，之前只用响应码/粗略内容比对时不可见。
     *
     * 修法：统一走 `think\response\Html`（`output()` 直接原样返回 `$data`，
     * 不做任何编码），只手工把 `Content-Type` 头改回原来的类型
     * （`Response::contentType()` 私有格式 `"{type}; charset=utf-8"`，与
     * 框架 `init()` 里的既定拼法一致）——响应体字节因此与被缓存时完全
     * 相同，客户端观察不到"底层用 Html 类型回放"这个实现细节。
     */
    /** @return array{content_ref: string, type_id: int}|null */
    private static function analyticsContent(mixed $value): ?array
    {
        if (!is_array($value) || !is_string($value['content_ref'] ?? null) || !is_int($value['type_id'] ?? null)) {
            return null;
        }

        return ['content_ref' => $value['content_ref'], 'type_id' => $value['type_id']];
    }

    private static function replay(string $body, string $responseType): Response
    {
        $contentType = $responseType === 'json' ? 'application/json' : 'text/html';

        return response($body, 200, ['Content-Type' => $contentType . '; charset=utf-8'], 'html');
    }
}
