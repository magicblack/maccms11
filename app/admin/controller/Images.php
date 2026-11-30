<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\image\ImageLocalizeService;
use app\common\util\ApiResponse;
use app\common\validate\AdminImageLocalizeValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 图片本地化（阶段 18T「图片本地化与附件台账工具」计划 §1，对应 v10
 * `Images::sync`）。业务逻辑全部在 `ImageLocalizeService`，本控制器只做
 * 「校验形状 -> 调用 Service -> 出参」。
 *
 * 权限点 `image.localize`（新点，计划文档 §3）。
 */
final class Images extends BaseController
{
    public function __construct(
        App $app,
        private readonly ImageLocalizeService $localizeService,
    ) {
        parent::__construct($app);
    }

    /**
     * `POST /admin/images/localize`：登记一次异步本地化任务，真正的下载
     * 在队列 `image.localize`（{@see \app\common\job\Image\LocalizeJob}）。
     */
    public function localize(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminImageLocalizeValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $date = array_key_exists('date', $data) ? (string) $data['date'] : null;

        $result = $this->localizeService->trigger(
            (int) $data['mid'],
            (string) $data['field'],
            (string) $data['scope'],
            $date,
            (string) $data['mode'],
            (int) $admin->id,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /admin/images/localize`：最近的本地化任务分页列表。
     */
    public function localizeIndex(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->localizeService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/images/localize/{id}`：本地化任务详情与进度。
     */
    public function localizeShow(int $id): Response
    {
        return ApiResponse::ok($this->localizeService->detail($id), (string) $this->request->traceId);
    }
}
