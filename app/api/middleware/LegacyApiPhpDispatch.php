<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\service\legacyapi\LegacyActionHandler;
use app\common\service\legacyapi\LegacyAuthApiService;
use app\common\service\monitor\LegacyMonitorCronService;
use app\common\service\provide\LegacyProvideService;
use app\common\service\provide\LegacyReceiveService;
use app\common\service\schedule\LegacyTimmingService;
use app\common\service\user\LegacyUserPmService;
use app\common\service\user\LegacyUserService;
use app\common\util\LegacyApiRoute;
use app\common\util\LegacyPathinfo;
use app\Request;
use Closure;
use think\App;
use think\Response;

/**
 * `api.php/<controller>` 字面量旧入口统一分流（阶段 19L「v10 旧入口兼容」
 * 计划批次一/二/三，验收方裁定路由方案：不改部署层，在应用层按原始请求
 * 路径前缀分流，取代最初写进设计文档第 7 节、后被实测推翻的"新增一条
 * 声明式路由"方案）。批次一/二原名 `LegacyProvideAlias`，只分流
 * `provide/:type` 一种；批次三按派单要求泛化为按 `api.php/<controller>`
 * 统一分发的单一入口，不再是"每个控制器一个中间件"（本类新增 `receive`/
 * `timming`/`monitor` 三种分流，`provide` 分流逻辑原样保留）。
 *
 * **为什么要在中间件里判断、而不是声明一条新路由**：`think\app\MultiApp::
 * parseMultiApp()` 在判定应用名前先剥离第一个 `.` 之后的部分（见
 * `tests/Feature/MultiAppRoutingTest.php` 的实测结论），`api.php` 剥完是
 * 本仓库真实存在的 `api` 应用目录，请求因此落到既有 `api` 应用、pathinfo
 * 也被剥掉了 `api.php/` 这段前缀——落地后的 pathinfo（`provide/vod`）与
 * 原生 `GET /api/provide/vod` **完全相同**，路由层看不出请求原本走的是
 * 哪条字面量前缀，声明式路由天然无法只命中兼容层。能区分两者的只有请求
 * 最原始的 URI——`$request->url()` 直接读 `REQUEST_URI` 服务器变量，
 * `think\app\MultiApp` 只调用 `setPathinfo()`、从不改写 `url()`/
 * `baseUrl()`（逐行核实 `vendor/topthink/think-multi-app/src/MultiApp.
 * php`），因此不受 pathinfo 归一化影响。`app\admin\controller\Index::
 * index()` 判断"无斜杠时重定向"用的是同一手法，是仓库里已经验证过的既有
 * 先例，不是本类首创。
 *
 * **v10 ThinkPHP 5 PATHINFO 兼容**（线上实测反馈补齐，批次三追加）：v10
 * 真实下游采集脚本除了 `api.php/provide/vod?ac=list` 这种查询串写法，
 * 同样会用 ThinkPHP 5 的默认 PATHINFO 惯例——`模块可省略/控制器/操作/
 * 参数名1/参数值1/参数名2/参数值2.../后缀`（本机 v10 检出
 * `thinkphp/library/think/Route.php::parseUrl()`/`parseUrlPath()`/
 * `parseUrlParams()` 逐行核实）。本类因此不能只做"字面量前缀 + 精确
 * 一段"的匹配，必须完整复刻这套解析规则：
 *
 * 1. **两端多余的分隔符会被去掉**（`trim($url, '/')`，v10
 *    `parseUrlPath()`）——`api.php/provide/vod/` 与 `api.php/provide/vod`
 *    等价，之前只接受精确匹配、没有一条测试覆盖尾随分隔符，线上实测
 *    发现下游采集器最常见的写法反而是带尾随分隔符的（404）。
 * 2. **URL 后缀在整段路径的最末尾一次性剥离，不是逐段剥离**（v10
 *    `Request::path()`：`preg_replace('/\.('.suffix.')$/i', '', $pathinfo)`
 *    作用于整条 pathinfo，不是分段之后再逐段处理）——后缀取值读
 *    `legacy.url_html_suffix`（默认 `html|htm|shtm|shtml|xml`，本机 v10
 *    出厂值 `application/config.php:86` 核实——管道分隔的多候选后缀
 *    列表，不是单一字面量；显式配成空字符串时语义是"接受任意后缀"，
 *    照抄 v10 该分支）。
 * 3. **控制器/操作之后的剩余分段按"参数名/参数值"交替解析**（v10
 *    `parseUrlParams()`，正则 `/(\w+)\|([^\|]+)/`，对齐我们仓库场景即
 *    `explode($depr, ...)` 后两两配对；奇数个尾随分段中最后一个落单的
 *    直接丢弃，不产生半个参数——v10 原始正则要求"名/值"成对出现，
 *    落单的一段找不到配对的值，本来就不会被收进 `$var`）。分隔符读
 *    `legacy.pathinfo_depr`（默认 `/`，同 ThinkPHP 框架默认值；运行时
 *    读到空字符串按 `/` 处理，避免 `explode('', …)` 抛 `ValueError`）。
 * 4. **这批"路径参数"与查询串/表单字段合并时，路径参数优先级最高**——
 *    本机 v10 检出 `thinkphp/library/think/Request.php::param()`：
 *    `array_merge($this->param, $this->get(false), $vars, $this->route
 *    (false))`（`$vars` 是 POST/PUT 请求体），`route()`（即路径参数）
 *    排在合并链的**最后**，同名键会覆盖 `get()`/`post()` 里的值——这与本仓库另一处
 *    参照对象 ThinkPHP 8 的合并顺序（route 在前、get/post 在后覆盖
 *    route）**顺序相反**，必须以 v10 实际使用的 ThinkPHP 5 为准，不能
 *    凭对新版本框架的印象代入。只在确实解析出至少一对参数时才重写
 *    `$request` 的 GET/POST 承载（{@see self::applyPathParams()}），
 *    没有路径参数的既有请求形态完全不受影响，不产生任何行为差异。
 * 5. `provide`/`receive` 之后的第一段仍然是"类型"（v10 里这其实是
 *    `Provide`/`Receive` 控制器上同名的动作方法，如
 *    `Provide::vod()`——两者恰好同名不是巧合，是 v10 这两个控制器
 *    刻意按内容类型各写一个动作方法）；`timming` 之后若有分段、且
 *    第一段不是 `index`（v10 该控制器的默认/唯一动作名），不属于本类
 *    已实现的动作，原样放行；`monitor` 之后第一段必须是 `cron`（v10
 *    该控制器唯一实现的动作），同理。
 *
 * ：上述解析（前缀、后缀、分隔符、控制器段）与 G1/G2/G3 处理器表已抽到 {@see LegacyApiRoute}，本类只剩
 * 「认领之后怎么分发」；维护模式用同一份认领判定放行旧入口。
 *
 * **分流表**（原始 URI 路径，经上述解析规则归一化后判断）：
 *
 * | 路径 | 处理方 |
 * |---|---|
 * | `api.php/provide/<vod\|art\|actor\|role\|website\|manga>[/参数名/参数值...][.后缀]` | `LegacyProvideService::handle()` |
 * | `api.php/receive[/index\|vod\|art\|actor\|role\|website\|manga\|comment][/参数名/参数值...][.后缀]` | `LegacyReceiveService::handle()` |
 * | `api.php/timming[/index][/参数名/参数值...][.后缀]` | `LegacyTimmingService::handle()` |
 * | `api.php/monitor/cron[/参数名/参数值...][.后缀]` | `LegacyMonitorCronService::handle()` |
 * | `api.php/user/<action>[/参数名/参数值...][.后缀]` | `LegacyUserService::handle()`（阶段 19L
 *   计划批次四，(b) 类 G0，`<action>` 是 v10 `User` 控制器的动作名，如
 *   `login`/`get_info`，逐段规则同 `provide`/`receive`——`<action>` 之后
 *   的剩余分段两两配对成参数） |
 * | `api.php/user_pm/<action>[/参数名/参数值...][.后缀]` | `LegacyUserPmService::handle()`
 *   （同上，v10 `UserPm` 控制器；`user_pm` 是 ThinkPHP 5 默认 URL 规则对
 *   驼峰控制器类名 `UserPm` 的下划线转写，与 v10 实际路由一致） |
 * | `api.php/auth/<jwt\|me\|permission>[/参数名/参数值...][.后缀]` | `LegacyAuthApiService::handle()`（ 的 `jwt`、
 *    的 `me`/`permission`；`auth` 的其它动作不认领，原样放行） |
 * | `api.php/<vod\|art\|manga\|actor\|role\|topic\|website\|live\|type\|search\|config>/<action>[/参数名/参数值...][.后缀]` |
 *   {@see LegacyApiRoute} 的 G1 处理器表 对应的 `app\common\service\legacyapi\Legacy*ApiService::handle()`
 *   （阶段 19L 计划批次五，(b) 类 G1，逐段规则同 `user`；这 11 个 Service 依赖面较广，
 *   只在请求真正命中时才经容器解析，不随每个 `/api/*` 请求构造） |
 * | `api.php/<link\|comment\|gbook\|danmaku\|chatroom\|follow\|share\|dynamics>/<action>[/参数名/参数值...][.后缀]`
 *   {@see LegacyApiRoute} 的 G2 处理器表 对应的 `app\common\service\legacyapi\Legacy*ApiService::handle()`
 *   （阶段 19L 计划批次六，(b) 类 G2 互动社交；分流逻辑与 G1 完全相同，
 *   复用同一个 {@see self::dispatchG1()}，落地 `link`/`gbook`/
 *   `comment`/`danmaku`/`chatroom`/`follow`/`share`/`dynamics`） |
 * | `api.php/<task\|coupon\|seckill\|cash\|order\|payment>/<action>[/参数名/参数值...][.后缀]` |
 *   {@see LegacyApiRoute} 的 G3 处理器表 对应的 `app\common\service\legacyapi\Legacy*ApiService::handle()`
 *   （阶段 19L 计划批次七，19l6，(b) 类 G3 会员变现与交易；分流逻辑与 G1/G2
 *   完全相同，复用同一个 {@see self::dispatchG1()}，落地 `task`/`coupon`/`seckill`/`cash`/`order`/`payment`） |
 * | `api.php/<analytics\|recommend\|ulog\|index>/<action>[/参数名/参数值...][.后缀]` |
 *   {@see LegacyApiRoute} 的 (c) 类处理器表 对应的 `app\common\service\legacyapi\Legacy*ApiService::handle()`
 *    |
 * | `api.php/wechat` | 不处理，原样放行——它已经天然落在原生 `wechat`
 *   路由上（pathinfo 剥完就是 `wechat`），不需要、也不应该被本中间件
 *   拦截（见 `tests/Feature/Legacy/LegacyWechatNativeResolutionTest.php`）|
 * | 其它一切路径（含全部原生 `/api/*` 端点） | 原样放行，`$next($request)` |
 */
final class LegacyApiPhpDispatch
{
    public function __construct(
        private readonly App $app,
        private readonly LegacyApiRoute $route,
        private readonly LegacyPathinfo $pathinfo,
        private readonly LegacyProvideService $legacyProvideService,
        private readonly LegacyReceiveService $legacyReceiveService,
        private readonly LegacyTimmingService $legacyTimmingService,
        private readonly LegacyMonitorCronService $legacyMonitorCronService,
        private readonly LegacyUserService $legacyUserService,
        private readonly LegacyUserPmService $legacyUserPmService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // 认领判定只有一份（{@see LegacyApiRoute::dispatches()}，维护模式用同一份放行旧入口）：
        // 不认领的路径（含无法识别的 `api.php/<...>`）原样放行，落到原生路由。
        $parsed = $this->route->parse($request);
        if ($parsed === null || !$this->route->dispatches($parsed)) {
            return $next($request);
        }

        $controller = $parsed['controller'];
        $segments   = $parsed['segments'];

        $handlerClass = $this->route->handlerClass($controller);

        // `auth`与 G1 一样只在命中时经容器解析，不随每个 `/api/*` 请求构造。
        return match ($controller) {
            'provide' => $this->dispatchTyped($segments, $request, $this->legacyProvideService),
            'receive' => $this->dispatchTyped($segments, $request, $this->legacyReceiveService),
            'timming' => $this->dispatchTimming($segments, $request),
            'monitor' => $this->dispatchMonitor($segments, $request),
            'user'    => $this->dispatchAction($segments, $request, $this->legacyUserService),
            'user_pm' => $this->dispatchAction($segments, $request, $this->legacyUserPmService),
            'auth'    => $this->dispatchAction($segments, $request, $this->app->make(LegacyAuthApiService::class)),
            default   => $this->dispatchG1($handlerClass ?? throw new \LogicException('已认领的控制器必须在处理器表内：' . $controller), $segments, $request),
        };
    }

    /**
     * `api.php/<user|user_pm>/<action>` 分流：第一段是动作名（v10 控制器
     * 方法名，如 `login`/`get_info`，不是像 `provide`/`receive` 那样的
     * 固定内容类型白名单——`User`/`UserPm` 的动作集合直接由各自的
     * `handle()` 内部 `match` 兜底 404，本方法不重复维护一份动作名单）；
     * 缺动作名（裸 `api.php/user`）原样放行——同 `dispatchTyped()` 对
     * 空类型的既有处理。
     *
     * @param array<int, string> $segments
     */
    private function dispatchAction(array $segments, Request $request, LegacyActionHandler $service): Response
    {
        // `LegacyApiRoute::dispatches()` 已保证 `$segments` 非空。
        $action  = (string) array_shift($segments);
        $request = $this->applyPathParams($request, $segments);

        return $service->handle($action, $request);
    }

    /**
     * 批次五 G1 分流：与 `dispatchAction()` 的唯一区别是**缺动作名时按
     * ThinkPHP 5 默认动作 `index` 处理**（v10 `application/config.php`
     * `default_action => 'index'`：`api.php/search` 等价
     * `api.php/search/index`，`api.php/vod` 落到 `Vod::index()` 空壳）。
     * 不能像 `user` 那样原样放行——`api.php/search` 剥掉前缀后的 pathinfo
     * 恰好是原生 `GET /api/search`，放行就会错用 v11 信封作答。
     *
     * @param class-string<LegacyActionHandler> $serviceClass
     * @param array<int, string>                $segments
     */
    private function dispatchG1(string $serviceClass, array $segments, Request $request): Response
    {
        $action  = $segments === [] ? 'index' : array_shift($segments);
        $request = $this->applyPathParams($request, $segments);

        $handler = $this->app->make($serviceClass);
        if (!$handler instanceof LegacyActionHandler) {
            throw new \LogicException('G1/G2/G3/(c) 兼容控制器必须实现 LegacyActionHandler：' . $serviceClass);
        }

        return $handler->handle($action, $request);
    }

    /**
     * @param array<int, string> $segments
     */
    private function dispatchTyped(array $segments, Request $request, LegacyProvideService|LegacyReceiveService $service): Response
    {
        // `LegacyApiRoute::dispatches()` 已保证首段是合法内容类型；裸 `receive` 按默认动作 `index`。
        $type    = $segments === [] ? 'index' : (string) array_shift($segments);
        $request = $this->applyPathParams($request, $segments);

        return $service->handle($type, $request);
    }

    /**
     * @param array<int, string> $segments
     */
    private function dispatchTimming(array $segments, Request $request): Response
    {
        if ($segments !== []) {
            array_shift($segments);
        }

        $request = $this->applyPathParams($request, $segments);

        return $this->legacyTimmingService->handle($request);
    }

    /**
     * @param array<int, string> $segments
     */
    private function dispatchMonitor(array $segments, Request $request): Response
    {
        array_shift($segments);
        $request = $this->applyPathParams($request, $segments);

        return $this->legacyMonitorCronService->handle($request);
    }

    /**
     * 把"控制器/操作"之后剩余的分段两两配对成参数名/参数值（v10
     * `Route::parseUrlParams()`），与查询串/表单字段合并——路径参数
     * 优先级最高（类文档第 4 点已说明依据），落单的尾随分段直接丢弃。
     * 没有解析出任何一对参数时原样返回 `$request`，不做任何改写。
     *
     * @param array<int, string> $segments
     */
    private function applyPathParams(Request $request, array $segments): Request
    {
        $pairs = $this->pathinfo->pairs($segments);

        if ($pairs === []) {
            return $request;
        }

        $merged = array_merge((array) $request->get(), (array) $request->post(), $pairs);

        return $request->withGet($merged)->withPost($merged);
    }
}
