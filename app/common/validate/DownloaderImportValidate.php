<?php

declare(strict_types=1);

namespace app\common\validate;

/**
 * `POST /admin/downloaders/import` 专用：`code` 必填，理由同
 * `PlayerImportValidate`。
 */
final class DownloaderImportValidate extends DownloaderWriteValidate
{
    public function __construct()
    {
        parent::__construct();

        // `code` 已经在 DownloaderWriteValidate::$must 里，这里只需要把规则从
        // "可选"换成"必填"。
        $this->rule['code']            = 'require|string|max:64';
        $this->message['code.require'] = 'code 不能为空';
    }
}
