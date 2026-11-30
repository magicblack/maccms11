<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\GbookService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\GbookAdminListValidate;
use app\common\validate\GbookIdsValidate;
use app\common\validate\GbookReplyValidate;
use think\App;
use think\Response;

/**
 * 后台留言板管理（docs/contracts/openapi.yaml admin-gbook 标签，阶段 9
 * 「互动与社交」计划任务包 9C），权限点 `gbook.read`/`gbook.update`/
 * `gbook.delete`。只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\social\GbookService`。
 *
 * 列表出现登记之外的查询键一律 422（仿前台 `api\controller\Comment::index()`
 * 的 `array_diff_key()` 写法，同 9B 独立审核裁定 P2-2 的修法）。
 */
final class Gbook extends BaseController
{
    private const LIST_KNOWN_KEYS = ['rid' => true, 'status' => true, 'keyword' => true, 'user_id' => true, 'type' => true, 'replied' => true, 'page' => true, 'per_page' => true];

    public function __construct(App $app, private readonly GbookService $gbookService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, GbookAdminListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->gbookService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->gbookService->adminShow($id), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $result = $this->gbookService->adminUpdate($id, (array) $this->request->put());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function reply(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, GbookReplyValidate::class);

        $result = $this->gbookService->reply($id, (string) $data['reply']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function approve(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, GbookIdsValidate::class);

        $count = $this->gbookService->approve(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function reject(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, GbookIdsValidate::class);

        $count = $this->gbookService->reject(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        // ：`{ids}` 或 `{all:true}`（v10 `admin/controller/Gbook.php:80-97` 的 `all=1` 一键清空）。
        $count = $this->gbookService->delete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }
}
