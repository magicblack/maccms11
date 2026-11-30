<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 15「API 平台」计划任务包 15E「支付订单与回调的后台可见性」。
 *
 * 2026-09-19 计划修正核实结论：全库迁移 `grep callback` 零命中，阶段 11
 * 任务包 11C 交付的支付回调处理（`app\common\service\trade\OrderService::
 * handleNotify()`）验签/金额校验/幂等四件套齐全，但**不落任何回调流水**。
 * 本迁移新建 `payment_callback_log`，写入走异步缓冲
 * （`config/buffer.php` 的 `payment_callback_log` 缓冲名，
 * `app\common\buffer\flusher\PaymentCallbackLogFlusher`），不在回调请求内
 * `INSERT`，与既有「可容错统计异步批量写」口径一致。
 *
 * **`source`**：`gateway`（真实网关回调）/ `replay`（站长在
 * `POST /admin/payment-callbacks/:id/replay` 手工重放）——不加区分的话，
 * 重放会污染「网关到底重试了几次」这个对账信号（本表存在的意义之一）。
 *
 * **`raw_body` 不脱敏，只做防御性长度截断**（`docs/contracts/
 * admin-payment-callbacks.md` 有完整论证，此处摘要）：逐一读过
 * `AlipayDriver::verifyNotify()`/`WeixinDriver::verifyNotify()`，网关回调
 * 报文里出现的字段只有 `app_id`/`mch_id`/`out_trade_no`/`total_amount`
 * (或 `total_fee`)/`trade_status`(或 `return_code`+`result_code`)/`sign`，
 * **不包含任何私钥/API 密钥**——那些只存在于 `config.pay`，从不随回调报文
 * 传输。且重放功能要求逐字节重新验签，脱敏或截断都会让"配置修正后重放
 * 补账"这个核心场景失效。`raw_body` 因此原样保存，只加一个远大于真实
 * 报文体量（真实报文通常几百字节）的长度上限（`PaymentCallbackLogger::
 * MAX_BODY_LENGTH`，4000 字符）防御性截断——这是防公开无鉴权的
 * `/api/trade/pay/notify/{driver}` 端点被灌入超大 body 的资源保护，不影响
 * 任何真实网关回调或重放场景。
 *
 * 索引：`order_code`/`driver`/`created_at` 三个查询维度（列表端点按订单号、
 * 按驱动、按时间范围筛选）。
 *
 * 归档：`app\common\command\PaymentCallbackLogPrune`，
 * `ScheduleRegistry` 登记为 `payment_callback_log_prune`（daily_at 05:10，
 * `04:00`~`04:50`、`05:00`（`open_app_log_prune`）与 `hourly_at` 15/20 分
 * 已被既有任务占用）。保留期
 * 180 天（`PaymentCallbackLogPrune::DEFAULT_DAYS`）——支付对账
 * 类日志的合理保留期长于一般统计日志（`buffer_flush_log` 的 7 天），
 * 具体见该类文档。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表），本迁移
 * 新建的表此前不存在，不需要额外的内容比对保护（同
 * `20260919000201_create_user_oauth_table.php` 的既定写法）。
 */
final class CreatePaymentCallbackLogTable extends Migrator
{
    public function change(): void
    {
        $this->table('payment_callback_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '支付回调流水（阶段15E）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '流水 ID'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'gateway', 'comment' => '来源 gateway=真实网关回调 replay=站长手工重放'])
            ->addColumn('driver', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '支付驱动标识，如 alipay/weixin'])
            ->addColumn('order_code', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '订单号；验签阶段即失败时可能拿不到，留空串'])
            ->addColumn('raw_body', 'text', ['null' => false, 'comment' => '回调原始报文，长度截断见类文档，不脱敏'])
            ->addColumn('verify_result', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => 'passed=验签通过 failed=验签失败 not_attempted=未及验签就已拒绝（如驱动不支持）'])
            ->addColumn('process_result', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => 'accepted=正常处理完成（含幂等命中）；其余为拒绝原因，取值同 ErrorCode'])
            ->addColumn('idempotent_hit', 'boolean', ['null' => false, 'default' => false, 'comment' => '是否命中幂等（条件更新影响 0 行，判定为重复回调）'])
            ->addColumn('client_ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP；source=replay 时为触发重放的管理员请求 IP'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '事件发生时间（回调到达/重放发起的时刻，不是刷写时间）'])
            ->addIndex(['order_code'], ['name' => 'idx_order_code'])
            ->addIndex(['driver', 'created_at'], ['name' => 'idx_driver_time'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
