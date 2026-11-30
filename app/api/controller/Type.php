<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\TypeService;
use app\common\util\ApiResponse;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开分类树（docs/contracts/openapi.yaml api-type 标签，分类切片计划）。
 * 无需鉴权；语言由 app\common\util\LangResolver 解析好的当前语言集
 * （think\facade\Lang::getLangSet()）决定，不自行读取参数。
 */
final class Type extends BaseController
{
    public function __construct(App $app, private readonly TypeService $typeService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $mid = $this->request->get('mid');
        $mid = $mid === null || $mid === '' ? null : (int) $mid;

        // 独立审核第二轮 P3-3：`LangResolver` 中间件已经在控制器执行前把
        // 「禁用/缺失语言回退到站点默认语言」这一步做完了，`Lang::getLangSet()`
        // 此刻就是本次响应实际使用的语言（不是请求方原始传入的 `lang` 参数）。
        // 把这个值同时放进 `data.lang` 与 `Content-Language` 响应头，客户端才能
        // 分辨出「我传的语言被回退了，服务器实际给的是这个语言」，不用靠猜。
        $lang  = Lang::getLangSet();
        $items = $this->typeService->publicTree($mid, $lang);

        return ApiResponse::ok(['items' => $items, 'lang' => $lang], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }
}
