<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\search\SearchApiGuard;
use app\common\service\SearchService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\SearchHotValidate;
use app\common\validate\SearchListValidate;
use app\common\validate\SearchSuggestValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 前台跨模块搜索（docs/contracts/openapi.yaml api-search 标签，阶段 5A
 * 「搜索服务与前台接口」计划；`hot()`/`history()`/`clearHistory()` 由阶段
 * 5C「关键词日志与热搜」计划新增，阶段 7 任务包 7F 接入会员登录态）。
 * 无需鉴权（游客可用）；只做「校验形状 → 调用 Service → 出参」，具体
 * 业务规则均在 `app\common\service\SearchService`。
 *
 * `index()`/`history()`/`clearHistory()` 均经 `UserAuthService::
 * resolveRequestUser()` 做**可选鉴权**（同 `Vod`/`Art`/`Manga` 的
 * `digg()`/`score()` 既有写法）：带合法 `Authorization: Bearer` 才解析出
 * 登录会员，不带、或 token 无效/过期，一律视为游客（`user_id=0`），
 * 不抛 401——本类不挂 `app\api\middleware\UserAuth`，公开搜索端点不因
 * 阶段 7 变成强制登录。`SearchService::userHistory()`/`clearUserHistory()`
 * 对 `user_id<=0` 仍恒返回空/no-op（计划裁定「游客不提供用户搜索历史」，
 * 未变）。
 */
final class Search extends BaseController
{
    public function __construct(
        App $app,
        private readonly SearchService $searchService,
        private readonly UserAuthService $userAuthService,
        private readonly SearchApiGuard $searchApiGuard,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, SearchListValidate::class);

        $lang   = Lang::getLangSet();
        $user   = $this->userAuthService->resolveRequestUser($this->request);
        $userId = $user === null ? 0 : (int) $user->id;
        $this->searchApiGuard->assertAllowed($userId, ClientIp::resolve($this->request), $query, $lang);
        $verifyToken = $this->request->header('X-Verify-Token');
        $result      = $this->searchService->search($query, $lang, $userId, is_string($verifyToken) ? $verifyToken : null);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function suggest(): Response
    {
        $query = $this->request->get();
        $this->validate($query, SearchSuggestValidate::class);

        $lang = Lang::getLangSet();
        // ：联想按 (IP, 访客) 限流。访客 = 登录会员 id 或游客，各自再拼 UA（v10 `Ajax.php:139-143` 用 session id，
        // v11 前台无 PHP session，见计划偏离 1）。
        $user      = $this->userAuthService->resolveRequestUser($this->request);
        $userId    = $user === null ? 0 : (int) $user->id;
        $agent     = $this->request->header('user-agent', '');
        $visitorId = md5(($userId > 0 ? 'u:' . $userId : 'guest') . '|' . (is_string($agent) ? $agent : ''));
        $result    = $this->searchService->suggest($query, $lang, ClientIp::resolve($this->request), $visitorId);

        return ApiResponse::ok($result, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function hot(): Response
    {
        $query = $this->request->get();
        $this->validate($query, SearchHotValidate::class);

        $limit = array_key_exists('limit', $query) ? (int) $query['limit'] : 15;
        $days  = array_key_exists('days', $query) ? (int) $query['days'] : 30;

        $items = $this->searchService->hotWords($limit, $days);

        // v10 `Ajax::search_hot` 的 `config_hot`：站长手工热词，`count` 恒 0。
        $configItems = array_map(
            static fn (string $word): array => ['keyword' => $word, 'count' => 0],
            $this->searchService->configHotWords(),
        );

        return ApiResponse::ok(['items' => $items, 'config_items' => $configItems], (string) $this->request->traceId);
    }

    public function history(): Response
    {
        $user  = $this->userAuthService->resolveRequestUser($this->request);
        $items = $this->searchService->userHistory($user->id ?? 0);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function clearHistory(): Response
    {
        $user = $this->userAuthService->resolveRequestUser($this->request);
        $this->searchService->clearUserHistory($user->id ?? 0);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
