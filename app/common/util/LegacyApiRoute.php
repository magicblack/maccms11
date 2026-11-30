<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\legacyapi\LegacyActionHandler;
use app\common\service\legacyapi\LegacyActorApiService;
use app\common\service\legacyapi\LegacyAnalyticsApiService;
use app\common\service\legacyapi\LegacyArtApiService;
use app\common\service\legacyapi\LegacyCashApiService;
use app\common\service\legacyapi\LegacyChatroomApiService;
use app\common\service\legacyapi\LegacyCommentApiService;
use app\common\service\legacyapi\LegacyConfigApiService;
use app\common\service\legacyapi\LegacyCouponApiService;
use app\common\service\legacyapi\LegacyDanmakuApiService;
use app\common\service\legacyapi\LegacyDynamicsApiService;
use app\common\service\legacyapi\LegacyFollowApiService;
use app\common\service\legacyapi\LegacyGbookApiService;
use app\common\service\legacyapi\LegacyIndexApiService;
use app\common\service\legacyapi\LegacyLinkApiService;
use app\common\service\legacyapi\LegacyLiveApiService;
use app\common\service\legacyapi\LegacyMangaApiService;
use app\common\service\legacyapi\LegacyOrderApiService;
use app\common\service\legacyapi\LegacyPaymentApiService;
use app\common\service\legacyapi\LegacyRecommendApiService;
use app\common\service\legacyapi\LegacyRoleApiService;
use app\common\service\legacyapi\LegacySearchApiService;
use app\common\service\legacyapi\LegacySeckillApiService;
use app\common\service\legacyapi\LegacyShareApiService;
use app\common\service\legacyapi\LegacyTaskApiService;
use app\common\service\legacyapi\LegacyTopicApiService;
use app\common\service\legacyapi\LegacyTypeApiService;
use app\common\service\legacyapi\LegacyUlogApiService;
use app\common\service\legacyapi\LegacyVodApiService;
use app\common\service\legacyapi\LegacyWebsiteApiService;
use app\Request;

/**
 * `api.php/<controller>/...` 旧入口的路由解析与「认领判定」（；解析逻辑原先私有在
 * `app\api\middleware\LegacyApiPhpDispatch`，现抽到这里只保留一份，分发器与维护模式中间件共用）。
 *
 * **认领（claim）**：这个请求会不会被旧入口分发器**自己产出响应、而不是 `$next` 落到原生路由**。
 * 这是维护模式放行旧入口的唯一依据——v10 关站时 API 不拦截（`application/api/controller/Base.php:10-21`
 * 站点关闭分支是空块），所以 v10 的 `api.php/...` 在关站期间照常工作；但分发器对无法识别的
 * `api.php/<...>`（`api.php/site`、裸 `api.php/user`、`api.php/timming/foo`、`api.php/monitor/xxx`、
 * `api.php/provide/unknown`）会原样放行，落到与之同 pathinfo 的**原生** `/api/*` 路由
 * （`think\app\MultiApp` 把 `api.php` 剥成 `api` 应用并去掉前缀，路由层看不出区别），
 * 所以**不能**用「原始 URI 以 `api.php` 开头」来放行：那会让任何人用 `/api.php/<任意原生路径>`
 * 绕过维护模式。能区分两者的只有原始 URI（`$request->url()`，`MultiApp` 从不改写它）加本类的认领判定。
 *
 * 规则（与 `LegacyApiPhpDispatch::handle()` 一致，两者共用 {@see self::parse()} 与 {@see self::handlerClass()}）：
 * - `provide`/`receive`：第一段是六种内容类型之一；
 * - `timming`：无后续段，或第一段为 `index`；
 * - `monitor`：第一段为 `cron`；
 * - `user`、`user_pm`：至少有一段动作名；
 * - `auth`：第一段为 `jwt`、`me` 或 `permission`；
 * - G1/G2/G3 共 25 个控制器与 (c) 类四个控制器：控制器名在处理器表内（缺动作按 `index`）；
 * - `wechat`：恰好 `api.php/wechat`（无后续段）——分发器对它不处理、放行给原生微信路由，但 v10 的
 *   `Wechat` 控制器同样在关站期间工作，所以认领（仅用于维护模式放行，见 {@see self::claims()}）；
 * - 其余一律不认领。
 *
 * 路径解析照 v10（ThinkPHP 5）：两端分隔符 trim、URL 后缀整段末尾一次性剥离（`legacy.url_html_suffix`）、
 * 分隔符读 `legacy.pathinfo_depr`、控制器段转小写（`url_convert`）。细节与依据见
 * `LegacyApiPhpDispatch` 类文档。
 */
final class LegacyApiRoute
{
    /** @var array<int, string> */
    public const CONTENT_TYPES = ['vod', 'art', 'actor', 'role', 'website', 'manga'];

    private const LITERAL_PREFIX = 'api.php';

    /**
     * 批次五 G1 十一个控制器名（v10 ThinkPHP 5 URL 里的控制器段）=> 兼容 Service 类名。
     *
     * @var array<string, class-string<LegacyActionHandler>>
     */
    private const G1_HANDLERS = [
        'vod'     => LegacyVodApiService::class,
        'art'     => LegacyArtApiService::class,
        'manga'   => LegacyMangaApiService::class,
        'actor'   => LegacyActorApiService::class,
        'role'    => LegacyRoleApiService::class,
        'topic'   => LegacyTopicApiService::class,
        'website' => LegacyWebsiteApiService::class,
        'live'    => LegacyLiveApiService::class,
        'type'    => LegacyTypeApiService::class,
        'search'  => LegacySearchApiService::class,
        'config'  => LegacyConfigApiService::class,
    ];

    /**
     * 批次六 G2 互动社交八个控制器名 => 兼容 Service 类名（分流逻辑与 G1 完全相同，拆成单独数组只是为了让分流表与设计文档批次编号一一对应）。
     *
     * @var array<string, class-string<LegacyActionHandler>>
     */
    private const G2_HANDLERS = [
        'link'     => LegacyLinkApiService::class,
        'gbook'    => LegacyGbookApiService::class,
        'comment'  => LegacyCommentApiService::class,
        'danmaku'  => LegacyDanmakuApiService::class,
        'chatroom' => LegacyChatroomApiService::class,
        'follow'   => LegacyFollowApiService::class,
        'share'    => LegacyShareApiService::class,
        'dynamics' => LegacyDynamicsApiService::class,
    ];

    /**
     * 批次七 G3 会员变现与交易六个控制器名 => 兼容 Service 类名（同上）。
     *
     * @var array<string, class-string<LegacyActionHandler>>
     */
    private const G3_HANDLERS = [
        'task'    => LegacyTaskApiService::class,
        'coupon'  => LegacyCouponApiService::class,
        'seckill' => LegacySeckillApiService::class,
        'cash'    => LegacyCashApiService::class,
        'order'   => LegacyOrderApiService::class,
        'payment' => LegacyPaymentApiService::class,
    ];

    /**
     * (c) 类：v10 主题页面自己的 AJAX 助手，不挂 `PublicApi`（不过 `publicapi_*` 网关）。
     * 分流同 G1（缺动作按 `index`）；`auth` 的 `me`/`permission` 归 {@see LegacyAuthApiService}，不在这张表里。
     *
     * @var array<string, class-string<LegacyActionHandler>>
     */
    private const C_HANDLERS = [
        'analytics' => LegacyAnalyticsApiService::class,
        'recommend' => LegacyRecommendApiService::class,
        'ulog'      => LegacyUlogApiService::class,
        'index'     => LegacyIndexApiService::class,
    ];

    /** `auth` 认领的首段。 */
    private const AUTH_ACTIONS = ['jwt', 'me', 'permission'];

    public function __construct(private readonly LegacyPathinfo $pathinfo)
    {
    }

    /**
     * 解析原始 URI：不是 `api.php/<...>` 形态（含裸 `api.php`、`api.phpX`）返回 `null`；否则返回控制器名
     * （小写）与其后剩余分段（已剥后缀、已按分隔符切段，未做「参数名/参数值」配对）。
     *
     * @return array{controller: string, segments: array<int, string>}|null
     */
    public function parse(Request $request): ?array
    {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');

        if (!str_starts_with($path, self::LITERAL_PREFIX)) {
            return null;
        }

        $rest = substr($path, strlen(self::LITERAL_PREFIX));
        $depr = $this->pathinfo->depr();

        // 裸 "api.php"（无子路径）或紧跟的不是分隔符（如 "api.phpX"，字面量前缀恰好是另一个词的前缀）：
        // 不是旧入口形态。
        if ($rest === '' || !str_starts_with($rest, $depr)) {
            return null;
        }

        // 去两端分隔符、剥后缀、按分隔符切段。
        $segments = $this->pathinfo->segments(substr($rest, strlen($depr)));

        // 控制器段转小写：v10 `url_convert => true`（`think\App::routeCheck` 里 strtolower），大小写不敏感，
        // 官方模板就写 `api.php/Task/get_task_list`。
        $controller = $segments === [] ? '' : strtolower(array_shift($segments));

        return ['controller' => $controller, 'segments' => $segments];
    }

    /**
     * G1/G2/G3 与 (c) 类控制器名对应的兼容 Service 类名；不在表内返回 `null`。
     *
     * @return class-string<LegacyActionHandler>|null
     */
    public function handlerClass(string $controller): ?string
    {
        return self::G1_HANDLERS[$controller] ?? self::G2_HANDLERS[$controller] ?? self::G3_HANDLERS[$controller] ?? self::C_HANDLERS[$controller] ?? null;
    }

    /**
     * 分发器是否会自己产出响应（不 `$next`）。`api.php/wechat` 不在其中（分发器放行它）。
     * `auth` 认领 `jwt`、`me`、`permission`，其余动作与裸 `api.php/auth` 放行到原生路由。
     *
     * @param array{controller: string, segments: array<int, string>} $parsed
     */
    public function dispatches(array $parsed): bool
    {
        $segments = $parsed['segments'];

        return match ($parsed['controller']) {
            'provide' => $segments !== [] && in_array($segments[0], self::CONTENT_TYPES, true),
            // ：`receive/comment`（v10 `Receive::comment()`）；`provide/comment` 在 v10 是空方法，不接管。
            // ：裸 `receive` 与 `receive/index` 是 v10 `Receive::index()` 空动作（鉴权后空响应），同样认领。
            'receive'         => in_array($segments[0] ?? 'index', [...self::CONTENT_TYPES, 'comment', 'index'], true),
            'timming'         => $segments                                                         === [] || $segments[0] === 'index',
            'monitor'         => $segments                                  !== [] && $segments[0] === 'cron',
            'user', 'user_pm' => $segments                                  !== [],
            'auth'            => $segments                                  !== [] && in_array($segments[0], self::AUTH_ACTIONS, true),
            default           => $this->handlerClass($parsed['controller']) !== null,
        };
    }

    /**
     * 这个请求是否属于旧入口（供维护模式放行）：分发器会处理，或恰好是 `api.php/wechat`（无后续段）。
     */
    public function claims(Request $request): bool
    {
        $parsed = $this->parse($request);
        if ($parsed === null) {
            return false;
        }

        return $this->dispatches($parsed) || ($parsed['controller'] === 'wechat' && $parsed['segments'] === []);
    }
}
