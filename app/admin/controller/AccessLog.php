<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AccessLogService;
use app\common\util\ApiResponse;
use app\common\validate\AccessLogAdminListValidate;
use think\App;
use think\Response;

/**
 * 后台访问日志只读列表（docs/contracts/openapi.yaml admin-access-log 标签，
 * 阶段 17「监控与安全」计划任务包 17E），权限点 `access_log.read`。只做
 * 「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\AccessLogService`。
 *
 * 列表出现登记之外的查询键一律 422（同 `admin\controller\MailLog::index()`
 * 既定写法）。**不提供** update/delete 端点——`access_log` 是只读排障
 * 数据，与审计日志同理，能被后台账号改写/删除的日志就不再可信。
 */
final class AccessLog extends BaseController
{
    private const LIST_KNOWN_KEYS = [
        'method'      => true,
        'status_code' => true,
        'is_admin'    => true,
        'from'        => true,
        'to'          => true,
        'page'        => true,
        'per_page'    => true,
    ];

    public function __construct(App $app, private readonly AccessLogService $accessLogService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AccessLogAdminListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->accessLogService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
