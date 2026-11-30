<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\ContentTranslateService;
use app\common\util\ApiResponse;
use app\common\validate\AdminContentI18nTranslateValidate;
use think\App;
use think\Response;

/**
 * 内容多语言（阶段 19J-2，）。业务逻辑全部在 `ContentTranslateService`，本类只做
 * 「入参校验 → 调 Service → 出参」。权限点 `content_i18n.translate`（翻译会消耗预算，不复用内容编辑权限）。
 */
final class ContentI18n extends BaseController
{
    public function __construct(App $app, private readonly ContentTranslateService $contentTranslateService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/content-i18n/status`：翻译服务是否可用。
     */
    public function status(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['translate_available' => $this->contentTranslateService->available()], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/content-i18n/translate`：把一段文字翻译成目标语言，**不落库**。
     */
    public function translate(): Response
    {
        $data = (array) $this->request->post();

        // 未知键一律 422（同其它后台写端点）。
        if (array_diff_key($data, ['text' => true, 'to' => true, 'from' => true, 'content_type' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AdminContentI18nTranslateValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->contentTranslateService->translate(
            (int) $admin->id,
            (string) $data['text'],
            (string) $data['to'],
            array_key_exists('from', $data) ? (string) $data['from'] : null,
            array_key_exists('content_type', $data) ? (string) $data['content_type'] : null,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
