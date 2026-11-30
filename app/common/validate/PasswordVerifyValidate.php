<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 影片/文章/漫画密码校验请求体形状（阶段 6A「播放/阅读/下载流程」计划）：
 * `POST /api/vods/{id}/password`、`.../play-password`、`.../down-password`、
 * `POST /api/arts/{id}/password`、`POST /api/mangas/{id}/password` 共用。
 *
 * `pwd` 列宽 10（`vod`/`art`/`manga` 三张表的 `pwd`/`pwd_play`/`pwd_down`
 * 均为 `varchar(10)`），超长直接 422，不用等 Service 层查库比对再失败。
 * 是否与库中密码字段匹配、字段本身是否为空（`password_not_required`）等
 * 业务判断在 `app\common\service\PasswordUnlockService`。
 */
final class PasswordVerifyValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'pwd' => 'require|string|max:10',
    ];

    /** @var array<string, string> */
    protected $message = [
        'pwd.require' => 'pwd 不能为空',
        'pwd.string'  => 'pwd 必须是字符串',
        'pwd.max'     => 'pwd 长度不能超过 10',
    ];
}
