<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

final class PluginCatalogPublicKeyProvider
{
    public const PUBLIC_KEY = '';

    public function __construct(private readonly string $pemPath = '')
    {
    }

    public function get(string $override = ''): string
    {
        if ($override !== '') {
            return $override;
        }
        $filename = $this->pemPath !== '' ? $this->pemPath : dirname(__DIR__, 5) . '/resources/market/plugin-catalog-public.pem';
        if (is_file($filename) && is_readable($filename)) {
            $contents = file_get_contents($filename);
            if (is_string($contents) && trim($contents) !== '') {
                return $contents;
            }
        }

        return self::PUBLIC_KEY;
    }
}
