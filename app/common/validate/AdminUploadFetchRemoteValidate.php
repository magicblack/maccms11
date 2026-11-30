<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/uploads/fetch-remote` 请求体形状校验（阶段 13「系统设置与
 * 外部整合」计划任务包 13B「编辑器集成」）。`url` 这里只做**形状**校验
 * （是否是一个语法合法的 URL），不做任何安全判定——协议白名单、私网/
 * 回环/保留地址拦截、DNS 解析全部在 `RemoteUploadService` 内经
 * `SafeHttpClient` 完成，本层校验通过不代表这个 URL 允许被请求。
 *
 * `mid`/`rid` 沿用 `AdminUploadValidate` 同一套取值空间与
 * `requireWith` 口径：二者必须同时出现或同时缺省。
 */
final class AdminUploadFetchRemoteValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'url' => 'require|url|max:2048',
        'mid' => 'requireWith:rid|integer|in:1,2,3,8,9,11,12',
        'rid' => 'requireWith:mid|integer|gt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'url.require'     => 'url 不能为空',
        'url.url'         => 'url 不是合法的 URL',
        'url.max'         => 'url 最多 2048 字',
        'mid.requireWith' => '同时传 rid 时 mid 不能为空',
        'mid.integer'     => 'mid 必须是整数',
        'mid.in'          => 'mid 取值不合法',
        'rid.requireWith' => '同时传 mid 时 rid 不能为空',
        'rid.integer'     => 'rid 必须是整数',
        'rid.gt'          => 'rid 必须大于 0',
    ];
}
