<?php

declare(strict_types=1);

namespace app;

use app\common\util\InstallDir;

// 应用请求对象类
class Request extends \think\Request
{
    /**
     * 本次请求的追踪 ID（32 位十六进制），由 app\common\util\TraceId 中间件写入。
     * 路由/中间件解析异常等早期阶段可能尚未赋值，读取方需自行兜底。
     */
    public ?string $traceId = null;

    /**
     * `IpAccessGuard` 的判定已经做过：旧入口 `api.php/*` 的应用级中间件先于全局中间件运行
     * 并可能短路返回，所以 `LegacyEntryIpGuard` 要提前做一次同样的判定；置 true 后全局那次不再重复
     * 读 Valkey。
     */
    public bool $ipAccessChecked = false;

    /**
     * `AccessLogSampler` 已经接管本请求：它同时挂在各应用中间件分组最外层与全局队列里，外层那次置 true，
     * 内层（全局）那次据此直接放行，同一请求只记一条。
     */
    public bool $accessLogged = false;

    /**
     * 已鉴权的当前请求主体：admin 应用为 app\common\model\Admin（由
     * app\admin\middleware\AdminAuth 写入），api 应用为 app\common\model\User
     * （阶段 6 前置批次「前台会员鉴权」计划提前落地，由 app\api\middleware\UserAuth
     * 写入）。同一次请求只会经过其中一个应用的鉴权中间件，不会同时写入两种
     * 模型。未鉴权或鉴权中间件未执行时为 null。
     */
    public mixed $authUser = null;

    /** @var array{slug: string, version: string, package_hash: string, source: string, signature_verified: bool} */
    public array $pluginUploadAudit = ['slug' => '', 'version' => '', 'package_hash' => '', 'source' => 'upload', 'signature_verified' => false];

    /**
     * 对应鉴权 Service 的 resolveRequestAdmin()/resolveRequestUser() 是否已经
     * 解析过本次请求的鉴权结果（审核 P2 决议第 11 条）。一次请求里 LangResolver
     * （决定错误文案语言）与鉴权中间件（决定是否放行）都要知道「当前登录者是
     * 谁」，靠这个标记 + $authUser 把结果缓存在请求上，避免同一个 token 在
     * 同一次请求里触发两次 Valkey 查找与滑动续期。
     */
    public bool $authResolved = false;

    /**
     * ：本次请求的后台可信代理配置（`security.trusted_proxies` 原文），由 `ClientIp` 首次用到时填入，
     * 同一请求里多次取客户端 IP 只读一次配置。
     */
    public ?string $adminTrustedProxies = null;

    /** ：{@see installDir()} 的缓存。 */
    private ?string $installDir = null;

    /**
     * 多域名解析结果（阶段 14「SEO、静态化、多域名」计划任务包 14A，v11
     * 取舍 3），由 app\api\middleware\DomainResolve 写入，供后续（14B 页面
     * 缓存/14C SEO 数据）的业务代码读取，不需要再自行调用
     * app\common\service\DomainResolver。形状同该类 resolve() 的返回值：
     * `{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int,
     * is_mobile: bool, matched: bool}`（`site_id` 为阶段 18W「多站（站群）
     * 能力」计划任务包 18W-3 新增字段，见该类文档）。只在 api/web 应用
     * 生效（admin 走主域，不挂本中间件），未经过该中间件时为 null。
     *
     * @var array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool}|null
     */
    public ?array $domainContext = null;

    /**
     * 本次请求实际会用哪个模板包（阶段 18W「多站（站群）能力」计划任务包
     * 18W-3「请求识别与站点模板落地」），由
     * `app\common\middleware\PcWapSwitch` 写入——`site_id`/手机 UA/是否
     * 绑定 WAP 域名综合判断后的唯一权威结果，`app\common\util\
     * ThemeRenderer::render()` 与 `app\common\util\PageCacheGate::
     * remember()`（页面缓存 key 的模板分量）都直接消费这个值，不各自
     * 重新判断一遍。
     *
     * 未经过 `PcWapSwitch`（如未挂该中间件的应用、或队列任务里手动构造的
     * 请求，`app\common\job\Static\WarmJob` 除外——它会显式设置本属性）
     * 时为 `null`，消费方据此回退到读全局 `template.active`，与本包上线
     * 前完全一致。
     */
    public ?string $activeTemplatePack = null;

    /**
     * 主题设计器预览态：请求带有效的 `td_preview/td_theme/td_pt`
     * 时由 `app\common\middleware\ThemePreviewResolve` 写入被预览的模板包名，否则为 `null`。
     * `ThemeRenderer::render()` 据此向模板传入草稿数据，`PageCacheGate::remember()` 据此旁路
     * 页面缓存（预览内容是未发布的草稿，不得被缓存，也不得读到别人缓存的线上页面）。
     */
    public ?string $themeDesignPreview = null;

    /**
     * 主题设计器预览令牌：中间件校验后写入，供本请求内 `asset()` 生成
     * `/td-pkg-asset/` 链接（`td_pt` 会在进入路由前从 GET 剥离）。
     */
    public ?string $themeDesignPreviewToken = null;

    /**
     * 本次预览请求已把 Page Builder 草稿编译进物化目录的覆盖层（`ThemeRenderer::materializePreviewPackForTemplate()` 置位）。
     * 只有它为 true 时才让覆盖层参与模板解析——覆盖层是磁盘上的残留物，不随草稿变化自动消失（PR #1026 审核）。
     */
    public bool $themeDesignPbOverlay = false;

    /**
     * `PageCacheGate::remember()` 仅在渲染一份**确实可能写入、并被其他访客复用**的页面缓存响应时置为 true
     * （`page_cache.enabled` 开启，且不会被 `disable_for_authenticated` 拒写）。页面缓存键只区分
     * 「已登录 / 游客」，同一份 HTML 会给同档访客复用，所以这种渲染不得带任何会员个人数据或令牌——
     * `ThemeRenderer` 据此把 PB 模板的 `user` 降级为游客形状（PR #1026 审核 P0/P1；：关缓存时不得置位）。
     */
    public bool $pageCacheShared = false;

    /**
     * 主题设计器预览会员态（`td_member_mock`）；GET 在进入路由前会被剥离，避免列表 PublicService 422。
     *
     * @see \app\common\middleware\ThemePreviewResolve::stripThemeDesignQuery()
     * @see \app\common\util\MemberPreviewMock::requestMode()
     */
    public ?string $themeDesignMemberMock = null;

    /**
     * 本次请求实际会用哪个 `html_dir` 模板子目录（阶段 18W「多站（站群）
     * 能力」计划任务包 18W-5「多站 SEO 集成、预热与推送按站点扇出」新增，
     * 验收方决定第 4 条），与 `activeTemplatePack` 同源、同一次
     * `app\common\service\SitePresentationResolver::decide()` 调用算出的
     * `html_dir` 分量，由 `app\common\middleware\PcWapSwitch` 写入。
     * `app\common\util\ThemeRenderer::render()` 据此从
     * `theme/{activeTemplatePack}/{activeHtmlDir}/{template}.twig` 取模板
     * （空串＝包根目录，与本属性新增前完全一致）；
     * `app\common\util\PageCacheGate`/`app\common\service\PageCacheService`
     * 的缓存 key 模板分量也并入这个值，保证 `html_dir` 不同时不会互相
     * 命中对方的页面缓存。未经过 `PcWapSwitch`（`app\common\job\Static\
     * WarmJob` 除外——它会显式设置本属性）时为 `null`，消费方按空串处理。
     */
    public ?string $activeHtmlDir = null;

    public ?string $activeAdsDir = null;

    /**
     * 静态预热任务专用的「强制刷新」标记（阶段 18U「静态生成」，
     * `app\common\util\PageCacheGate`）：`app\common\job\Static\WarmJob`
     * 在程序化调用 `app/web` 控制器前，按任务登记时的 `force_refresh`
     * 设置本标记，`PageCacheGate::remember()` 据此决定是否跳过已有缓存、
     * 强制重新渲染并覆盖写入。真实 HTTP 请求永远是 `false`——本标记不是
     * 任何公开查询参数，不接受请求方输入，避免被当成缓存击穿手段。
     */
    public bool $staticForceRefresh = false;

    /**
     * ：本次前台页面的统计内容维度（v10 `All::analytics_track()` 的 `mid/rid/type_id`），由 `ThemeRenderer::render()` 按逻辑页面
     * 写入（详情/播放/下载页 → `content_ref` 与内容分类；列表页 → 分类），`PageCacheGate` 随缓存存取，`ServerPageviewTrack` 读取。
     * 非内容页为 `null`。
     *
     * @var array{content_ref: string, type_id: int}|null
     */
    public ?array $analyticsContent = null;

    /**
     * ：本次响应是不是 v10 `label_fetch()` 那类会记浏览的页面。`ThemeRenderer::render()` 写入（会员中心 `user/*`、站点发布页为
     * `false`，其余 `true`），页面缓存命中时由 `PageCacheGate` 置 `true`（进缓存的只有会记的页面）；不经 `ThemeRenderer` 的 HTML（PWA 离线页、播放器脚本等）保持 `null`。
     * `ServerPageviewTrack` 只在 `true` 时记浏览。
     */
    public ?bool $analyticsPage = null;

    /**
     * ：本请求读到的 `security` 配置（`IpAccessGuard` 写入，`RequestMetricsMiddleware` 的异常访问打点复用，不重复读）。
     * 没经过 `IpAccessGuard` 的请求（应用级中间件提前返回）为 null。
     *
     * @var array<string, mixed>|null
     */
    public ?array $securityConfig = null;

    /** ：本请求被防爬虫限频拦截（429），异常访问按 IP 计 `blk`（v10 `AntiScrape.php:164`）。 */
    public bool $antiScrapeBlocked = false;

    /**
     * ：v10 片段接口 `index.php/<模块>/ajax_show|ajax_search|ajax_detail` 命中时由 `UrlRuleDispatch` 写入要渲染的模板
     * （如 `vod/ajax_show`）。非 null 时 `ThemeRenderer::render()` 改渲染这个模板（缺失 404）、`PageCacheGate` 不读不写缓存、
     * 内容列表与搜索的「先验证后使用」跳过（v10 `check_show(1)`/`check_search($param, 1)`）。
     */
    public ?string $ajaxTemplate = null;

    /**
     * HEAD 按 GET 处理：路由都用 `Route::get()` 注册，框架路由匹配读本方法
     * （`think\route\RuleGroup`、`think\route\Rule::checkOption()`），HEAD 与 GET 不等就落到 404。
     * v10 未命中路由时按模块/控制器/操作调度、与方法无关，HEAD 执行与 GET 相同的控制器并返回 200。
     * 响应体由 Web 服务器按原始 HEAD 丢弃（FrankenPHP 的 Go net/http、nginx 均如此），应用不处理。
     * `method(true)` 仍返回原始 `HEAD`（开放 API 签名等需要真实方法的地方用它）。
     */
    public function method(bool $origin = false): string
    {
        $method = parent::method($origin);

        return !$origin && $method === 'HEAD' ? 'GET' : $method;
    }

    /**
     * FrankenPHP classic（含内置 php-server）不像传统 Apache/nginx 那样填充
     * PATH_INFO / ORIG_PATH_INFO 等兼容变量，导致父类 pathinfo() 检测算法
     * （见 vendor/topthink/framework/src/think/Request.php）永远拿到空字符串，
     * 多应用识别（think\app\MultiApp）因此永远把请求路径当成空路径，回落到
     * default_app。这里从 REQUEST_URI 补齐 PATH_INFO 再交给父类解析。
     *
     * REQUEST_URI 里的路径段是 URL 编码过的，而服务器原生填充的 PATH_INFO
     * （比如 FrankenPHP 直接命中 .php 文件、走 PATH_INFO 请求时）是解码过的，
     * 必须 rawurldecode 一次，否则同一资源走 index.php 重写和走原生 PATH_INFO
     * 会得到两种不同的 pathinfo，中文等非 ASCII slug 会路由失败。
     */
    public function pathinfo(): string
    {
        if ($this->pathinfo !== null) {
            return $this->pathinfo;
        }
        if (!$this->server('PATH_INFO') && ($uri = $this->server('REQUEST_URI'))) {
            $this->server['PATH_INFO'] = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        }

        // ：子目录部署时去掉开头的 install_dir（网关原样转发 `/sub/...` 的情形；网关已去掉前缀时这里不起作用）。
        // 这是 `ContentLangRouteMiddleware`、`think\app\MultiApp`、路由读路径的最早位置；之后 MultiApp 再用 setPathinfo() 去掉应用名。
        $pathinfo       = parent::pathinfo();
        $this->pathinfo = InstallDir::mightBePrefixed($pathinfo) ? InstallDir::strip($pathinfo, $this->installDir()) : $pathinfo;

        return $this->pathinfo;
    }

    /** 本请求的 install_dir（读一次配置后缓存在请求对象上）。 */
    public function installDir(): string
    {
        return $this->installDir ??= InstallDir::current();
    }

    /**
     * ：旧入口识别（`api.php/…`、`index.php/…`）读的是原始 URI，同样去掉开头的 install_dir，
     * 应用内看到的一律是应用相对路径；需要对外地址的地方用 `InstallDir::prefix()` 加回去。
     */
    public function url(bool $complete = false): string
    {
        $url  = parent::url(false);
        $path = InstallDir::mightBePrefixed($url) ? InstallDir::strip($url, $this->installDir()) : $url;

        return $complete ? $this->domain() . $path : $path;
    }
}
