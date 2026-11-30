<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\notify\NotifyTypeRegistry;
use think\Validate;

/**
 * `GET /api/notifications` 查询参数形状校验（阶段 10「通知体系」计划任务
 * 包 10A）。`unread=1` 表示只看未读（定向 `is_read=0` 或广播未在
 * `notify_read` 命中），缺省或 `unread=0` 返回全部。`type` 接受登记类型
 * 或前台 Tab 别名（见 `NotifyTypeRegistry::LIST_ALIASES`）。
 */
final class NotifyListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
        'unread'   => 'integer|in:0,1',
        'type'     => 'string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'unread.integer'   => 'unread 必须是整数',
        'unread.in'        => 'unread 取值只能是 0 或 1',
        'type.string'      => 'type 必须是字符串',
        'type.in'          => 'type 取值不合法',
    ];

    public function __construct()
    {
        parent::__construct();
        $allowed            = array_merge(NotifyTypeRegistry::TYPES, array_keys(NotifyTypeRegistry::LIST_ALIASES));
        $this->rule['type'] = 'string|in:' . implode(',', $allowed);
    }
}
