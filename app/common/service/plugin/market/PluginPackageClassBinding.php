<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

final class PluginPackageClassBinding
{
    /** @var array<string, string> */
    private static array $fingerprints = [];

    /** @param array<string, mixed> $manifest */
    public static function bind(string $slug, string $version, array $manifest, string $root): void
    {
        $prefix = 'plugin_market\\' . $slug . '\\';
        $files  = $manifest['files'];
        ksort($files);
        $fingerprint = hash('sha256', $version . "\0" . $root . "\0" . json_encode([$manifest['package_hash'], $manifest['entry_class'], $files], JSON_THROW_ON_ERROR));
        if (isset(self::$fingerprints[$slug])) {
            if (!hash_equals(self::$fingerprints[$slug], $fingerprint)) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }

            return;
        }
        foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $class) {
            if (str_starts_with(strtolower($class), strtolower($prefix))) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }
        }
        self::$fingerprints[$slug] = $fingerprint;
    }
}
