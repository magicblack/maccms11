<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/batch-player/preview` 请求体形状校验（阶段 12「后台管理
 * 全集」计划任务包 12E）：`field` 限定在 `flag`/`server`
 * （`app\common\service\data\DataFieldWhitelist::isPlayerFieldAllowed()`
 * 再判一次，双重保险），`old` 是要查找的播放器/播放服务器 `code`，
 * 沿用阶段 2A 定的 `code` 格式（`^[A-Za-z0-9_-]{1,30}$`，见
 * `docs/contracts/conventions.md`）。
 */
final class AdminBatchPlayerPreviewValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'field'  => 'require|in:flag,server',
        'target' => 'in:all,play,down',
        'old'    => 'require|regex:/^[A-Za-z0-9_-]{1,30}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'field.require' => 'field 不能为空',
        'field.in'      => 'field 必须是 flag 或 server',
        'target.in'     => 'target 必须是 all、play 或 down',
        'old.require'   => 'old 不能为空',
        'old.regex'     => 'old 必须匹配 ^[A-Za-z0-9_-]{1,30}$',
    ];
}
