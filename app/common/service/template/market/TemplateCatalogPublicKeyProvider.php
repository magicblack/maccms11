<?php

declare(strict_types=1);

namespace app\common\service\template\market;

/**
 * 模板市场目录验签公钥。照 v10 `TemplateCloudService::getCatalogPublicKeyPem()`（`:348-358`）：仓库内 PEM 文件优先，
 * 代码常量兜底；两者都是 v10 `CATALOG_PUBLIC_KEY_PEM`（`:21-31`，与 v10 `application/data/template_market_cloud/catalog_public.pem` 同源）
 * 的同一把公钥。与插件市场的 {@see \app\common\service\plugin\market\PluginCatalogPublicKeyProvider} 互不通用，且不提供后台覆盖（v10 也没有）。
 */
final class TemplateCatalogPublicKeyProvider
{
    public const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtTvyr02aeVgtmMGllloL
6L3oqv9A2UHFewwhVXewwOfK5ArVEIVSWgU/YrCBHvv8bAsDPL06VJPKwtouyMLS
0cgj2zWmNG/DnfpH3lC/ycLqwZLzN+ZL3C53eRHZ5W7Ueo9sTj4gK5O056Q6l+IP
FM+4YCPUF9lj76d1Z53eZtUDxSraAShKvJI+Irt6uTNIYnB2191/hFukoabfjwaE
r3gytub7Cp91/w5DeEVTYg27w0BWb4yWgqlypKpgYYEz0aLLfwNtLvzXXlF1TZ0w
5C6h4bvYGnSqukqZkbPcHzs5So1MQ/ZeGSjy4qNhdXNMitDOASLBgPP5ihee1lw2
2QIDAQAB
-----END PUBLIC KEY-----
PEM;

    public function __construct(private readonly string $pemPath = '')
    {
    }

    public function get(): string
    {
        $filename = $this->pemPath !== '' ? $this->pemPath : dirname(__DIR__, 5) . '/resources/market/template-catalog-public.pem';
        if (is_file($filename) && is_readable($filename)) {
            $contents = file_get_contents($filename);
            if (is_string($contents) && trim($contents) !== '') {
                return trim($contents);
            }
        }

        return trim(self::PUBLIC_KEY);
    }
}
