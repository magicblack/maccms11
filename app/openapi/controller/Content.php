<?php

declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ArtPublicService;
use app\common\service\MangaPublicService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\validate\ArtPublicListValidate;
use app\common\validate\MangaPublicListValidate;
use app\common\validate\VodPublicListValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 对外 API v1 内容检索与详情——只读（阶段 15「API 平台」计划任务包 15D
 * 「对外端点编排与文档」，`content:read` scope）：
 * `GET /openapi/v1/content/{vod|art|manga}`、
 * `GET /openapi/v1/content/{vod|art|manga}/{id}`。
 *
 * 三种内容类型分别复用与 `GET /api/vods`/`GET /api/arts`/`GET /api/mangas`
 * （阶段 2D/3C）完全同一套 `VodPublicService`/`ArtPublicService`/
 * `MangaPublicService`，查询/筛选/排序/可见性/受限判定规则一律不重复、
 * 不新增——本类只按路径 `:type` 挑选对应的 Service/Validate 实例，是纯
 * 编排分发，类比 `ProvideService::MID` 既有的按类型分发范式（不同的是
 * 那边分发在 Service 层，这里分发在控制器层：三种内容类型此前从未有过
 * 统一的 Service 抽象，专为合并分发逻辑新起一层抽象反而是不必要的重构）。
 *
 * `:type` 由路由 `pattern(['type' => 'vod|art|manga'])` 约束，正常请求不会
 * 落到 `default` 分支。`default` 分支显式 `throw new
 * ApiException(ErrorCode::NotFound)`（而不是 `ProvideService::query()`
 * 那种 `throw new \InvalidArgumentException(...)`）：独立审核用故障注入
 * 证实过，若路由 `pattern` 将来被写错/误删，`:type` 就会带着任意字符串落到
 * 这个 `match()`——`InvalidArgumentException` 不被 `ExceptionHandle`
 * 识别，会渲染成 500 `internal_error`，而对外应该表现为「这个类型不存在」
 * 即 404 `not_found`，与 `GET /openapi/v1/content/vod/999999`（合法类型、
 * 不存在的 id）返回的错误码一致。这是路由约束之外的第二道防线——路由层
 * 正常情况下会先一步 404，此处代码在两道防线里哪一道被踩中时都可达。
 * `listValidateClass()` 同理。
 */
final class Content extends BaseController
{
    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ArtPublicService $artPublicService,
        private readonly MangaPublicService $mangaPublicService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(string $type): Response
    {
        $query = $this->request->get();
        $this->validate($query, $this->listValidateClass($type));

        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $result   = $this->service($type)->list($query, $lang, $identity);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function show(string $type, int $id): Response
    {
        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $detail   = $this->service($type)->detail($id, $lang, $identity);

        return ApiResponse::ok($detail, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    private function service(string $type): VodPublicService|ArtPublicService|MangaPublicService
    {
        return match ($type) {
            'vod'   => $this->vodPublicService,
            'art'   => $this->artPublicService,
            'manga' => $this->mangaPublicService,
            default => throw new ApiException(ErrorCode::NotFound),
        };
    }

    /**
     * @return class-string
     */
    private function listValidateClass(string $type): string
    {
        return match ($type) {
            'vod'   => VodPublicListValidate::class,
            'art'   => ArtPublicListValidate::class,
            'manga' => MangaPublicListValidate::class,
            default => throw new ApiException(ErrorCode::NotFound),
        };
    }
}
