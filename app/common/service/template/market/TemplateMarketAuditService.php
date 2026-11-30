<?php

declare(strict_types=1);

namespace app\common\service\template\market;

use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 模板市场安装审计：每次安装尝试（成功与各类失败）写一行 `admin_audit`，写法同 `PluginMarketAuditService`。
 * 通用审计中间件 `AdminAuditLogger` 另记请求本身；这一行补上中间件看不到的 `dir`、`version`、结果类别。写失败只记日志，不影响安装结果。
 */
final class TemplateMarketAuditService
{
    public function record(int $adminId, string $itemId, string $dir, string $version, string $result, string $packageHash): void
    {
        try {
            Db::name('admin_audit')->insert([
                'admin_id'        => $adminId,
                'admin_username'  => '',
                'action'          => 'TemplateMarket/install',
                'target_mid'      => null,
                'target_rid'      => null,
                'target_resource' => 'template_market',
                'target_id'       => null,
                'request_summary' => json_encode([
                    'catalog_item_id' => $itemId,
                    'dir'             => $dir,
                    'version'         => $version,
                    'result'          => $result,
                    'package_hash'    => substr($packageHash, 0, 12),
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'success'      => $result === 'success' ? 1 : 0,
                'error_code'   => $result === 'success' ? null : $result,
                'ip_truncated' => '',
                'ua_category'  => 'unknown',
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            Log::record('template market audit write failed: ' . $exception->getMessage(), 'warning');
        }
    }
}
