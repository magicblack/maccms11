<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\service\ConfigService;

/**
 * 后台「生成 VAPID 密钥」：
 * 生成一对 P-256 密钥并直接写入 `webpush` scope，只返回公钥。
 *
 * 公钥按 v10 存法（未压缩点 65 字节，base64url 无填充，87 字符）；私钥按 v11 存法（PEM 再整体 base64 成单行，
 * 读取见 `WebPushSender::assertVapidConfigured()`）。与 v10 的不同：v10 把私钥返回给浏览器、由站长填进表单再保存；
 * 这里私钥不出服务端（偏离类别 2）。换钥后已有订阅全部失效（订阅绑定公钥），由后台按钮二次确认。
 */
final class VapidKeyGenerator
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @return array{vapid_public_key: string}
     */
    public function generateAndSave(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new 生成 P-256 密钥失败：' . (string) openssl_error_string());
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y']) || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('导出 P-256 密钥失败：' . (string) openssl_error_string());
        }

        $point  = "\x04" . str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $public = rtrim(strtr(base64_encode($point), '+/', '-_'), '=');

        $this->configService->update('webpush', [
            'vapid_public_key'  => $public,
            'vapid_private_key' => base64_encode((string) $pem),
        ]);

        return ['vapid_public_key' => $public];
    }
}
