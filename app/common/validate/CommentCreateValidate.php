<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/comments` 请求体形状校验（阶段 9 任务包 9B「评论」计划）。
 * `pid`（回复目标）是否存在/可见/属于同一 `mid`+`rid`/本身不是回复，均在
 * `app\common\service\social\CommentService` 判断（同 `RoleVodInvalid`
 * 既定分工：跨表引用校验放 Service，不放静态 Validate）。`name`（游客昵称）
 * 是否必填取决于运行时配置（`config.comment.login`）与是否登录，同样在
 * Service 判断，这里只做"如果出现就不能超长"的形状校验。
 */
final class CommentCreateValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'mid'     => 'require|integer|in:1,2,3,8,9,11,12',
        'rid'     => 'require|integer|gt:0',
        'pid'     => 'integer|egt:0',
        'content' => 'require|max:1000',
        'name'    => 'max:60',
        // captcha_id/captcha_code（阶段 19C「图形验证码与找回密码」计划
        // 新增）是否必填取决于 `config.comment.verify`，由
        // `CommentService::create()` 判断，这里只做形状校验。
        'captcha_id'   => 'string|max:64',
        'captcha_code' => 'string|max:20',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'     => 'mid 不能为空',
        'mid.integer'     => 'mid 必须是整数',
        'mid.in'          => 'mid 取值不合法',
        'rid.require'     => 'rid 不能为空',
        'rid.integer'     => 'rid 必须是整数',
        'rid.gt'          => 'rid 必须大于 0',
        'pid.integer'     => 'pid 必须是整数',
        'pid.egt'         => 'pid 不能小于 0',
        'content.require' => 'content 不能为空',
        'content.max'     => 'content 最多 1000 字',
        'name.max'        => 'name 最多 60 字',
    ];
}
