<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\alert\AlertEventService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAlertEventsListValidate;
use think\App;
use think\Response;

/**
 * 告警事件列表与确认（docs/contracts/openapi.yaml admin-alert 标签）。
 */
final class AlertEvent extends BaseController
{
    /** @var array<string, bool> */
    private const LIST_KNOWN_KEYS = [
        'alert_rule_id' => true,
        'status'        => true,
        'page'          => true,
        'per_page'      => true,
    ];

    public function __construct(App $app, private readonly AlertEventService $service)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAlertEventsListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->service->list($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function acknowledge(int $id): Response
    {
        if ($this->request->post() !== [] || $this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->service->acknowledge($id), (string) $this->request->traceId);
    }
}
