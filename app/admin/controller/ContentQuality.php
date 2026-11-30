<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentQualityService;
use app\common\util\ApiResponse;
use app\common\validate\AdminContentQualityListValidate;
use think\App;
use think\Response;

/**
 * 内容质量分排行/分布/明细（阶段 16「AI 与数据分析」计划任务包 16E）。
 * 权限点统一 `content_quality.read`，只读——分数由
 * `php think quality:rebuild` 预计算写入，本控制器不做即席重算、不
 * 提供任何写操作（「标为推荐」照 v10 也不写库，）。业务逻辑全部在
 * `app\common\service\ContentQualityService`。
 */
final class ContentQuality extends BaseController
{
    public function __construct(App $app, private readonly ContentQualityService $contentQualityService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/content-quality`：可按 `mid` 筛选，按 `total_score`
     * `sort` 排序，附带不受分页影响的 `distribution` 分布直方图。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminContentQualityListValidate::class);

        $allowedKeys = ['mid' => true, 'sort' => true, 'min_score' => true, 'max_score' => true, 'exclude_cold_start' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;
        $mid     = array_key_exists('mid', $query) && $query['mid'] !== '' ? (int) $query['mid'] : null;
        $sort    = array_key_exists('sort', $query) ? (string) $query['sort'] : 'desc';
        // ：总分闭区间，照 v10 `ContentQuality::index`；空串视为未传。：两位小数。
        $minScore = array_key_exists('min_score', $query) && $query['min_score'] !== '' ? (float) $query['min_score'] : null;
        $maxScore = array_key_exists('max_score', $query) && $query['max_score'] !== '' ? (float) $query['max_score'] : null;
        // ：两个建议侧栏排除冷启动（v10 `ContentQuality::index`）。
        $excludeColdStart = (string) ($query['exclude_cold_start'] ?? '0') === '1';

        $result       = $this->contentQualityService->listRanking($mid, $sort, $page, $perPage, $minScore, $maxScore, $excludeColdStart);
        $distribution = $this->contentQualityService->distribution($mid);

        $totalPages = $perPage > 0 ? (int) ceil($result['total'] / $perPage) : 0;

        return ApiResponse::ok([
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => $totalPages,
            ],
            'distribution' => $distribution,
        ], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/content-quality/{mid}/{rid}/recommend`：标为推荐，照 v10 `markRecommend()` 只确认、不写库。
     */
    public function recommend(int $mid, int $rid): Response
    {
        return ApiResponse::ok($this->contentQualityService->markRecommend($mid, $rid), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/content-quality/{mid}/{rid}`：单条明细。
     */
    public function show(int $mid, int $rid): Response
    {
        return ApiResponse::ok($this->contentQualityService->detail($mid, $rid), (string) $this->request->traceId);
    }
}
