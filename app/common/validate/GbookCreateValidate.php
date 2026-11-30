<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/gbook` 请求体形状校验（阶段 9 任务包 9C「留言板 + 分享」
 * 计划）。`name`（游客昵称）是否必填取决于运行时配置
 * （`config.gbook.login`）与是否登录，在 `app\common\service\social\
 * GbookService` 判断，这里只做"如果出现就不能超长"的形状校验（同
 * `CommentCreateValidate` 既定分工）。`content` 的静态上限 1000 对齐
 * `gbook.content` 列宽度；运行时更严格的 `config.gbook.content_max_len`
 * 同样在 Service 判断。
 */
final class GbookCreateValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'rid'     => 'integer|egt:0',
        'content' => 'require|max:1000',
        'name'    => 'max:60',
        // captcha_id/captcha_code（阶段 19C「图形验证码与找回密码」计划
        // 新增）是否必填取决于 `config.gbook.verify`，由
        // `GbookService::store()` 判断，这里只做形状校验。
        'captcha_id'   => 'string|max:64',
        'captcha_code' => 'string|max:20',
    ];

    /** @var array<string, string> */
    protected $message = [
        'rid.integer'     => 'rid 必须是整数',
        'rid.egt'         => 'rid 不能小于 0',
        'content.require' => 'content 不能为空',
        'content.max'     => 'content 最多 1000 字',
        'name.max'        => 'name 最多 60 字',
    ];
}
