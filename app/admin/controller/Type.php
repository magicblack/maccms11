<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\TypeDuplicateService;
use app\common\service\TypeService;
use app\common\util\ApiResponse;
use app\common\validate\TypeBatchItemValidate;
use app\common\validate\TypeBatchValidate;
use app\common\validate\TypeDeleteValidate;
use app\common\validate\TypeDuplicateCleanValidate;
use app\common\validate\TypeI18nValidate;
use app\common\validate\TypeMoveValidate;
use app\common\validate\TypeStatusValidate;
use app\common\validate\TypeUpdateValidate;
use app\common\validate\TypeValidate;
use think\App;
use think\Response;

/**
 * 后台分类管理（docs/contracts/openapi.yaml admin-type 标签，分类切片计划）。
 *
 * 只做入参校验 → 调 app\common\service\TypeService → ApiResponse；
 * 树形构建、计数、校验、删除限制、批量、缓存失效一律在 Service。
 */
final class Type extends BaseController
{
    public function __construct(
        App $app,
        private readonly TypeService $typeService,
        private readonly TypeDuplicateService $duplicateService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $mid = $this->request->get('mid');
        $mid = $mid === null || $mid === '' ? null : (int) $mid;

        $items = $this->typeService->tree($mid);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->typeService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    /**
     * 分类生效 extend（阶段 1「配置入库」计划：三级回退，子分类 → 父分类 →
     * 选项字典）。
     */
    public function extend(int $id): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, ['lang' => true]) !== [] || (isset($query['lang']) && !is_string($query['lang']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $result = $this->typeService->effectiveExtend($id, (string) ($query['lang'] ?? ''));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, TypeValidate::class);

        $detail = $this->typeService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = $this->request->put();
        $this->validate($data, TypeUpdateValidate::class);

        $detail = $this->typeService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = $this->request->delete();
        $this->validate($data, TypeDeleteValidate::class);

        $this->typeService->delete((array) $data['ids']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = $this->request->patch();
        $this->validate($data, TypeBatchValidate::class);

        $items = (array) $data['items'];

        foreach ($items as $item) {
            $this->validate((array) $item, TypeBatchItemValidate::class);
        }

        $updated = $this->typeService->batchUpdate($items);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    /** 转移内容：把源分类（含其子分类）下的内容整体转到目标分类。 */
    public function move(): Response
    {
        $data = $this->request->post();
        $this->validate($data, TypeMoveValidate::class);

        $moved = $this->typeService->moveContent((array) $data['ids'], (int) $data['target']);

        return ApiResponse::ok(['moved' => $moved], (string) $this->request->traceId);
    }

    public function status(): Response
    {
        $data = $this->request->patch();
        $this->validate($data, TypeStatusValidate::class);

        $updated = $this->typeService->batchStatus((array) $data['ids'], (int) $data['status']);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    public function i18n(int $id, string $lang): Response
    {
        $data = $this->request->put();
        $raw  = $this->request->getContent();
        if ($raw !== '') {
            $decoded = json_decode($raw);
            if ($decoded instanceof \stdClass && property_exists($decoded, 'extend')) {
                $data['extend'] = $decoded->extend;
            }
        }
        $this->validate($data, TypeI18nValidate::class);

        $entry = $this->typeService->upsertI18nFields($id, $lang, $data);

        return ApiResponse::ok($entry, (string) $this->request->traceId);
    }

    /** 重复分类预览（两步式第一步，只读）。 */
    public function duplicates(): Response
    {
        return ApiResponse::ok(['groups' => $this->duplicateService->preview()], (string) $this->request->traceId);
    }

    /** 重复分类清理（两步式第二步）。 */
    public function cleanDuplicates(): Response
    {
        $data = $this->request->post();
        $this->validate($data, TypeDuplicateCleanValidate::class);

        $admin  = $this->adminAuthService->resolveRequestAdmin($this->request);
        $result = $this->duplicateService->clean((array) $data['actions'], $admin !== null ? $admin->id : 0);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
