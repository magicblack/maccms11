<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use think\facade\Db;
use think\facade\Log;
use Throwable;

final class PluginMarketAuditService
{
    public function record(int $adminId, string $itemId, string $slug, string $version, string $result, string $packageHash, bool $signatureVerified): void
    {
        try {
            Db::name('admin_audit')->insert([
                'admin_id'        => $adminId,
                'admin_username'  => '',
                'action'          => 'PluginMarket/install',
                'target_mid'      => null,
                'target_rid'      => null,
                'target_resource' => 'plugin_market',
                'target_id'       => null,
                'request_summary' => json_encode([
                    'catalog_item_id'    => $itemId,
                    'slug'               => $slug,
                    'version'            => $version,
                    'result'             => $result,
                    'package_hash'       => substr($packageHash, 0, 12),
                    'signature_verified' => $signatureVerified,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'success'      => $result === 'success' ? 1 : 0,
                'error_code'   => $result === 'success' ? null : $result,
                'ip_truncated' => '',
                'ua_category'  => 'unknown',
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            Log::record('plugin market audit write failed: ' . $exception->getMessage(), 'warning');
        }
    }
}
