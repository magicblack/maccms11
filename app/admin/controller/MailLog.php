<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\mail\MailService;
use app\common\util\ApiResponse;
use app\common\validate\MailLogAdminListValidate;
use think\App;
use think\Response;

/**
 * 后台邮件发送流水只读列表（docs/contracts/openapi.yaml admin-mail 标签，
 * 阶段 10「通知体系」计划任务包 10B「邮件通道」），权限点 `mail.read`。
 * 只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\mail\MailService::adminListLogs()`。
 *
 * 列表出现登记之外的查询键一律 422（同 `admin\controller\ShareLog::index()`
 * 既定写法）。
 */
final class MailLog extends BaseController
{
    private const LIST_KNOWN_KEYS = [
        'target'   => true,
        'scene'    => true,
        'type'     => true,
        'status'   => true,
        'from'     => true,
        'to'       => true,
        'page'     => true,
        'per_page' => true,
    ];

    public function __construct(App $app, private readonly MailService $mailService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, MailLogAdminListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->mailService->adminListLogs($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
