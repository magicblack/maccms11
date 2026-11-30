<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/uploads/presign` 请求体形状校验（阶段 13「系统设置与外部
 * 整合」计划任务包 13A，v11 取舍 2）。服务端从不接触文件字节，`filename`/
 * `content_type`/`size` 全部是客户端声明值，真正的白名单/大小上限校验在
 * `app\common\service\upload\PresignService`。
 *
 * `type` 同样只校验「非空」，不用 `in:` 规则——是否落在 `PresignService::TYPES`
 * （故意只有 subtitle/attachment，image/video_cover 因强制重编码不支持直传）
 * 之内由 `PresignService::presign()` 自己判断并抛 `ErrorCode::UploadTypeInvalid`，
 * 与 `AdminUploadValidate` 同一取舍。
 */
final class AdminUploadPresignValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'type'         => 'require',
        'filename'     => 'require|max:255',
        'content_type' => 'require|max:255',
        'size'         => 'require|integer|gt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'type.require'         => 'type 不能为空',
        'filename.require'     => 'filename 不能为空',
        'filename.max'         => 'filename 最多 255 字',
        'content_type.require' => 'content_type 不能为空',
        'content_type.max'     => 'content_type 最多 255 字',
        'size.require'         => 'size 不能为空',
        'size.integer'         => 'size 必须是整数',
        'size.gt'              => 'size 必须大于 0',
    ];
}
