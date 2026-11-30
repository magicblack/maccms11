<?php

declare(strict_types=1);

namespace app\common\validate;

/**
 * `POST /admin/players/import` 专用（独立审核第一轮 P1-1）：`code` 必填——
 * 与 `store()`/`update()` 共用的 `PlayerWriteValidate` 不同，导入没有 URL
 * 路径参数兜底标识目标记录，必须由请求体自己带上 `code`（无论是走原生 JSON
 * 还是 `v10_base64` 换算出来的）。其余规则原样继承自 `PlayerWriteValidate`
 * （同 `TypeUpdateValidate` 继承 `TypeValidate` 只覆盖一条规则的写法）。
 */
final class PlayerImportValidate extends PlayerWriteValidate
{
    public function __construct()
    {
        parent::__construct();

        // `code` 已经在 PlayerWriteValidate::$must 里（string_if_present 需要），
        // 这里只需要把规则从"可选"换成"必填"。
        $this->rule['code']            = 'require|string|max:64';
        $this->message['code.require'] = 'code 不能为空';
    }
}
