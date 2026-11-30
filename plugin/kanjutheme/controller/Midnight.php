<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\plugin\kanjutheme\MidnightCatalogService;
use app\common\util\ApiResponse;
use app\Request;
use think\facade\Log;
use think\Response;

/**
 * 午夜剧场（插件路由挂载，见 KanjuThemePlugin::routes()）。
 * 三态门自  起改为前端运行时判态：服务端只渲染统一骨架，
 * 片单走插件 API（catalog），服务端不再按 cookie 输出单一态或预取片单。
 */
final class Midnight extends Base
{
    public function index(Request $request): Response
    {
        // CDN 缓存键忽略 Cookie/Authorization（Vary 仅 Accept-Encoding），SSR 按 cookie
        // 输出 login/age/app 之一会把单一态写死给所有访客：登录用户命中游客缓存即见登录门，
        // 且登录成功的 location.reload() 会再次命中同一份缓存形成死循环。
        // 故服务端只渲染统一三态骨架，前端按 Bearer + /api/auth/me + k_midnight_ok cookie 切门，
        // 缓存内容与登录态无关，问题根除。
        // ：午夜页 CDN 缓存骨架不写死推荐 9 片单；轮播先 SSR 广告壳，影片客户端 /api/vods 水合。

        return $this->render('midnight/index', [
            'midnight_state'       => 'runtime',
            'items'                => [],
            'banner_vods'          => [],
            'rec_carousel_hydrate' => true,
        ]);
    }

    /** 伦理 tab：午夜分类片库。插件路由在 web 应用，异常要自己收成 JSON。 */
    public function catalog(Request $request): Response
    {
        $traceId = (string) $request->traceId;
        try {
            return ApiResponse::ok(app(MidnightCatalogService::class)->catalog($request), $traceId);
        } catch (ApiException $e) {
            return ApiResponse::error($e->code(), $traceId, $e->overrideMessage());
        } catch (\Throwable $e) {
            Log::error('midnight catalog failed: ' . $e::class . ' ' . $e->getMessage());

            return ApiResponse::error(ErrorCode::InternalError, $traceId);
        }
    }
}
