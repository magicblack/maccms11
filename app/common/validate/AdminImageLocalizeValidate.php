<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/images/localize` 请求体形状校验（阶段 18T「图片本地化与
 * 附件台账工具」计划 §1.2）。`mid` 是否落在 v10 模块清单
 * （`app\common\service\image\ImageFieldScope::LOCALIZE_TABLES`）由
 * `ImageLocalizeService::trigger()` 判定（422 `validation_failed`，
 * 与本类的形状校验共用同一错误码，复用而不新增）。
 */
final class AdminImageLocalizeValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'   => 'require|integer|egt:1',
        'field' => 'require|in:pic,content',
        'scope' => 'require|in:all,date',
        'date'  => 'requireIf:scope,date|date',
        'mode'  => 'require|in:skip_failed,skip_today_failed,retry_failed,all',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'    => 'mid 不能为空',
        'mid.integer'    => 'mid 必须是整数',
        'mid.egt'        => 'mid 不能小于 1',
        'field.require'  => 'field 不能为空',
        'field.in'       => 'field 只能是 pic 或 content',
        'scope.require'  => 'scope 不能为空',
        'scope.in'       => 'scope 只能是 all 或 date',
        'date.requireIf' => 'scope=date 时 date 不能为空',
        'date.date'      => 'date 必须是合法日期（YYYY-MM-DD）',
        'mode.require'   => 'mode 不能为空',
        'mode.in'        => 'mode 只能是 skip_failed、skip_today_failed、retry_failed 或 all',
    ];
}
