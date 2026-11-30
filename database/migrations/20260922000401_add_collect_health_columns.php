<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18M「资源站健康检测」：`collect` 表新增记录"最近一次检测结果"的
 * 四列，供后台资源站中心列表的状态圆点使用（手动点「检测」与
 * `collect:health-check` 定时自动检测共用同一份落库路径，见
 * `app\common\service\collect\CollectService::recordCheckResult()`）。
 *
 * - `check_status`：取值只能来自 `app\common\enum\CollectCheckStatus`
 *   （0=从未检测 1=正常 2=失败），默认 0——所有历史资源站在迁移后立即
 *   呈现"从未检测"状态，不是误判为"失败"。
 * - `checked_at`：最近一次检测完成时刻，`NULL`＝从未检测。
 * - `check_latency_ms`：最近一次探测实测耗时（毫秒），失败时为 `NULL`
 *   （失败请求耗时不代表连通性能，不落一个误导性的数字）。
 * - `check_error`：失败归类原因，只允许写计划文档 §3.2 规定的四个固定
 *   归类词之一（`blocked`/`network`/`too_large`/`parse`，见
 *   `app\common\enum\CollectCheckError`），成功时为空串。**绝不允许写
 *   原始异常 message**——资源站 `url` 常带 query 串、`appkey` 明文落库，
 *   异常 message 里极可能原样带出两者，写进一个会被列表接口回显的列等于
 *   泄露 secret。64 字符上限足够容纳四个归类词，刻意不放宽（放宽等于
 *   给"塞进更多信息"留口子）。
 *
 * `idx_collect_checked_at`：自动检测按「最久未检测优先」取到期未检测的
 * 资源站（`checked_at IS NULL OR checked_at < 阈值`），没有索引会是全表
 * 扫描，资源站数量增长后不可接受。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删列+删索引）。
 */
final class AddCollectHealthColumns extends Migrator
{
    public function change(): void
    {
        $this->table('collect')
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
            ->addIndex(['checked_at'], ['name' => 'idx_collect_checked_at'])
            ->update();
    }
}
