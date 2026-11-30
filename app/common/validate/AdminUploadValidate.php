<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/uploads` 请求体形状校验（阶段 13「系统设置与外部整合」
 * 计划任务包 13A）。文件本身经 `$request->file('file')` 单独取得，不在
 * 这份规则里；`mid`/`rid` 沿用 `comment`/`share_log` 等既有表的同一取值
 * 空间，二者必须同时出现或同时缺省（`requireWith`），业务侧登记引用来源
 * 时一起传，纯粹的"先暂存、以后再关联"上传两者都不传。
 *
 * `type` 只在这里校验「非空」，取值是否落在四种支持类型之内故意不用
 * `in:` 规则拦在这一层——交给 `UploadService::store()` 自己判断并抛
 * `ErrorCode::UploadTypeInvalid`，让调用方能分清"类型不受支持"与其它
 * 形状类 `validation_failed`（同一份契约里 `upload_type_invalid` 是独立
 * 错误码，不能被这里的通用校验抢先吞成 `validation_failed`）。
 */
final class AdminUploadValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'type'  => 'require',
        'mid'   => 'requireWith:rid|integer|in:1,2,3,8,9,11,12',
        'rid'   => 'requireWith:mid|integer|gt:0',
        'thumb' => 'boolean',
    ];

    /** @var array<string, string> */
    protected $message = [
        'type.require'    => 'type 不能为空',
        'mid.requireWith' => '同时传 rid 时 mid 不能为空',
        'mid.integer'     => 'mid 必须是整数',
        'mid.in'          => 'mid 取值不合法',
        'rid.requireWith' => '同时传 mid 时 rid 不能为空',
        'rid.integer'     => 'rid 必须是整数',
        'rid.gt'          => 'rid 必须大于 0',
        'thumb.boolean'   => 'thumb 必须是布尔值',
    ];
}
