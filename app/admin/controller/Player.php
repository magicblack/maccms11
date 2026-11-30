<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\PlayerService;
use app\common\util\ApiResponse;
use app\common\validate\CodeListDeleteValidate;
use app\common\validate\CodeSortListValidate;
use app\common\validate\Pagination;
use app\common\validate\PlayerBatchValidate;
use app\common\validate\PlayerImportValidate;
use app\common\validate\PlayerWriteValidate;
use think\App;
use think\Response;

/**
 * 后台播放器字典维护（docs/contracts/openapi.yaml admin-player 标签，
 * 阶段 2A「播放器／播放服务器／下载器」计划）。
 */
final class Player extends BaseController
{
    public function __construct(App $app, private readonly PlayerService $playerService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->playerService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(string $code): Response
    {
        $data = $this->playerService->show($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, PlayerWriteValidate::class);

        $player = $this->playerService->create($data);

        return ApiResponse::ok($player, (string) $this->request->traceId);
    }

    public function update(string $code): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, PlayerWriteValidate::class);

        $player = $this->playerService->update($code, $data);

        return ApiResponse::ok($player, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, CodeListDeleteValidate::class);

        $this->playerService->delete((array) $data['codes']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, PlayerBatchValidate::class);

        $updated = $this->playerService->batch((array) $data['codes'], $data);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    /**
     * `format=v10`：v10 后台导出格式 `{content, filename}`；不带或 `format=v11` 保持原生 JSON。
     */
    public function export(string $code): Response
    {
        $format = $this->request->get('format', 'v11');
        if (!in_array($format, ['v10', 'v11'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $data = $format === 'v10' ? $this->playerService->exportV10($code) : $this->playerService->export($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /**
     * 逐条排序一次提交。
     */
    public function sorts(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, CodeSortListValidate::class);

        return ApiResponse::ok(['updated' => $this->playerService->updateSorts($data['items'])], (string) $this->request->traceId);
    }

    /**
     * 批量删除、跳过被引用与不存在的；`DELETE` 整批拒绝的契约不变。
     */
    public function batchDelete(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CodeListDeleteValidate::class);

        return ApiResponse::ok($this->playerService->deleteSkipping($data['codes']), (string) $this->request->traceId);
    }

    public function import(): Response
    {
        $data = $this->playerService->resolveImportPayload((array) $this->request->post());
        $this->validate($data, PlayerImportValidate::class);

        $player = $this->playerService->import($data);

        return ApiResponse::ok($player, (string) $this->request->traceId);
    }
}
