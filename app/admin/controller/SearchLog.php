<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\SearchService;
use app\common\util\ApiResponse;
use app\common\validate\SearchLogListValidate;
use think\App;
use think\Response;

/**
 * 后台搜索关键词日志查询（docs/contracts/openapi.yaml admin-search-log
 * 标签，阶段 5C「关键词日志与热搜」计划）。`index()` 只读；`refreshHot()`
 * 是  的「刷新热词」：把 Valkey 缓冲里的搜索词同步刷进
 * `search_query_log`，独立权限点 `search_log.refresh`。`search` 配置沿用
 * 既有 `GET/PUT /admin/config/search`。
 */
final class SearchLog extends BaseController
{
    public function __construct(App $app, private readonly SearchService $searchService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, SearchLogListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $filters = [];
        if (isset($query['keyword']) && is_string($query['keyword']) && $query['keyword'] !== '') {
            $filters['keyword'] = $query['keyword'];
        }
        if (isset($query['mid'])) {
            $filters['mid'] = (int) $query['mid'];
        }

        $result = $this->searchService->adminListLog($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function refreshHot(): Response
    {
        return ApiResponse::ok($this->searchService->refreshHotWords(), (string) $this->request->traceId);
    }
}
