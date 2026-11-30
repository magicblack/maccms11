<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\aichat\AiResponseFeedbackService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台 AI 找片反馈列表。只读。
 */
final class AiFeedback extends BaseController
{
    public function __construct(App $app, private readonly AiResponseFeedbackService $service)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $result = $this->service->adminList($this->request->get());

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
