<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;

/**
 * v10 图片地址的 `mac:` 协议前缀：`mac_url_img()`/`mac_url_content_img()`（`application/common.php:2468,2561`）
 * 把 `mac:` 换成 `upload.protocol`，为空取 `http`。前台、旧接口、供应接口共用这一处读取。
 */
final class ImageProtocol
{
    private function __construct()
    {
    }

    /** `upload.protocol`（`http`/`https`）；读不到或不是这两个值时取 `http`（v10 `empty($protocol) → http`）。 */
    public static function fromConfig(ConfigService $configService): string
    {
        $protocol = (string) ($configService->get('upload')['protocol'] ?? '');

        return $protocol === 'https' ? 'https' : 'http';
    }

    /** v10 `str_replace('mac:', $protocol . ':', $s)`：替换全部出现处，不只开头。 */
    public static function apply(string $value, string $protocol): string
    {
        return str_replace('mac:', $protocol . ':', $value);
    }
}
