<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\security\UserAccessLogAdminService;
use app\common\util\ApiResponse;
use app\common\validate\AdminUserAccessLogListValidate;
use JsonException;
use think\App;
use think\Response;

final class UserAccessLog extends BaseController
{
    public function __construct(App $app, private readonly UserAccessLogAdminService $service)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminUserAccessLogListValidate::class);
        if (array_diff_key($query, array_fill_keys(['user_id', 'action', 'ip', 'user_name', 'anonymized', 'page', 'per_page'], true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $result = $this->service->list($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function delete(): Response
    {
        try {
            $body = json_decode($this->request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['deleted' => $this->service->delete($body)], (string) $this->request->traceId);
    }
}
