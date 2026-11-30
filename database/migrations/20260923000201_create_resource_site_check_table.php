<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18N-A「资源站中心对齐 v10」计划 §2.2：`resource_site_check` 按
 * URL（归一化后取 sha256，见
 * `app\common\service\resourcehub\ResourceSiteUrlNormalizer`）记录健康
 * 检测结果，覆盖云端目录站点/自定义站点这些不一定已经加入 `collect` 的
 * 地址——`collect` 表阶段 18M 加的四列只能覆盖已加入采集的资源站。
 *
 * 四个状态列的取值来源、语义与 `collect` 表阶段 18M 那四列完全一致
 * （复用 `app\common\enum\CollectCheckStatus`/`CollectCheckError`，见
 * `20260922000401_add_collect_health_columns.php` 的类文档），这里不
 * 重复展开；唯一区别是主键从 `collect.id` 换成 `url_hash`。
 *
 * `uk_url_hash`：按 URL 查/写检测结果的唯一索引，也是「同一 URL 只保留
 * 一行最新结论」的约束来源。`idx_checked_at`：定时任务按「到期未检测」
 * 筛选时用（同 `collect` 表 `idx_collect_checked_at` 的理由）。
 */
final class CreateResourceSiteCheckTable extends Migrator
{
    public function change(): void
    {
        $this->table('resource_site_check', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '资源站中心·按 URL 的健康检测结果'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '检测记录 ID'])
            ->addColumn('url_hash', 'char', ['limit' => 64, 'encoding' => 'ascii', 'collation' => 'ascii_bin', 'null' => false, 'default' => '', 'comment' => '归一化 URL 的 sha256，见 ResourceSiteUrlNormalizer'])
            ->addColumn('url', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '原始 URL（未归一化，供列表展示/排查）'])
            ->addColumn('check_status', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '最近一次检测结果，取值来自 CollectCheckStatus：0=从未检测 1=正常 2=失败',
            ])
            ->addColumn('checked_at', 'datetime', [
                'null'    => true,
                'default' => null,
                'comment' => '最近一次检测完成时刻，NULL=从未检测',
            ])
            ->addColumn('check_latency_ms', 'integer', [
                'signed'  => false,
                'null'    => true,
                'default' => null,
                'comment' => '最近一次探测实测耗时（毫秒），失败时为 NULL',
            ])
            ->addColumn('check_error', 'string', [
                'limit'   => 64,
                'null'    => false,
                'default' => '',
                'comment' => '失败归类原因，只允许 blocked/network/too_large/parse 四个固定词之一，成功为空串；绝不写原始异常 message（防 URL/appkey 泄露）',
            ])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次检测时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次更新时间'])
            ->addIndex(['url_hash'], ['name' => 'uk_url_hash', 'unique' => true])
            ->addIndex(['checked_at'], ['name' => 'idx_checked_at'])
            ->create();
    }
}
