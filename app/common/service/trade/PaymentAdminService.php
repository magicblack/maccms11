<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\user\AdminUserDisplay;
use app\common\util\BatchDeleteTarget;
use DateTimeImmutable;
use Exception;
use think\facade\Db;

/**
 * 支付订单与回调流水的后台只读可见性 + 重放编排（阶段 15「API 平台」
 * 计划任务包 15E，补 P0 缺口：`/admin/orders`、`/admin/payment*` 此前
 * 全不存在，`app/admin/` 零处引用 `payment_order`）。
 *
 * 只读端点（订单列表/详情、回调流水列表/详情）与「重放」编排都放在同一个
 * Service：两者共享同一张 `payment_order`/`payment_callback_log`，且重放
 * 编排本身也是"查一行流水 → 调用 OrderService → 把结果与订单现状拼成
 * 一个响应"，没有复杂到需要拆两个类。真正的支付判定逻辑（验签/金额/
 * 幂等）不在这里，全部委托 `OrderService::replayNotify()`——本类不重做
 * 支付逻辑。
 */
final class PaymentAdminService
{
    public function __construct(private readonly OrderService $orderService)
    {
    }

    /**
     * `DELETE /admin/orders`：
     * 按 `ids` 或全部（`null`）物理删除储值订单，不分状态，无连带清理（v10 同样直接 `delete`）。
     * 不存在的 id 忽略，返回实际删除行数。
     *
     * @param array<int, int>|null $ids
     */
    public function adminDeleteOrders(?array $ids): int
    {
        return BatchDeleteTarget::delete('payment_order', $ids);
    }

    /**
     * `GET /admin/orders`：储值订单只读列表，可按 `status`/`pay_type`/
     * `user_id`/`code`/`start_date`+`end_date`（按 `created_at`）筛选。
     *
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     *
     * @throws ApiException validation_failed（日期区间形状不合法）
     */
    public function adminListOrders(array $filters, int $page, int $perPage): array
    {
        self::assertDateRange($filters);

        $builder = Db::name('payment_order');

        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('pay_type', $filters) && (string) $filters['pay_type'] !== '') {
            $builder->where('pay_type', (string) $filters['pay_type']);
        }
        if (array_key_exists('user_id', $filters)) {
            $builder->where('user_id', (int) $filters['user_id']);
        }
        if (array_key_exists('code', $filters) && (string) $filters['code'] !== '') {
            // ：订单号模糊匹配（v10 `admin/controller/Order.php:24-27` 的 `order_code LIKE %wd%`）
            $builder->whereLike('code', '%' . addcslashes((string) $filters['code'], '%_\\') . '%');
        }
        if (array_key_exists('start_date', $filters)) {
            $builder->where('created_at', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (array_key_exists('end_date', $filters)) {
            $builder->where('created_at', '<=', $filters['end_date'] . ' 23:59:59');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        // ：带会员名（v10 `common/model/Order.php::listData()` join 用户表）
        return ['items' => AdminUserDisplay::attach(array_map(self::formatOrder(...), $rows), 'user_id', 'user_name'), 'total' => $total];
    }

    /**
     * `GET /admin/orders/{id}`：储值订单只读详情。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminShowOrder(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('payment_order')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::formatOrder($row);
    }

    /**
     * `GET /admin/payment-callbacks`：回调流水只读列表，可按
     * `driver`/`order_code`/`source`/`start_date`+`end_date`（按
     * `created_at`）筛选——精确对应迁移
     * `20260920000201_create_payment_callback_log_table.php` 建的三个索引
     * 维度，另加 `source` 用来把"网关重试"与"站长手工重放"分开看
     * （不加区分的话，重放会污染"网关到底重试了几次"这个对账信号）。
     *
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     *
     * @throws ApiException validation_failed（日期区间形状不合法）
     */
    public function adminListCallbacks(array $filters, int $page, int $perPage): array
    {
        self::assertDateRange($filters);

        $builder = Db::name('payment_callback_log');

        if (array_key_exists('driver', $filters) && (string) $filters['driver'] !== '') {
            $builder->where('driver', (string) $filters['driver']);
        }
        if (array_key_exists('order_code', $filters) && (string) $filters['order_code'] !== '') {
            $builder->where('order_code', (string) $filters['order_code']);
        }
        if (array_key_exists('source', $filters) && (string) $filters['source'] !== '') {
            $builder->where('source', (string) $filters['source']);
        }
        if (array_key_exists('start_date', $filters)) {
            $builder->where('created_at', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (array_key_exists('end_date', $filters)) {
            $builder->where('created_at', '<=', $filters['end_date'] . ' 23:59:59');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::formatCallback(...), $rows), 'total' => $total];
    }

    /**
     * `GET /admin/payment-callbacks/{id}`：回调流水只读详情（含 `raw_body`）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminShowCallback(int $id): array
    {
        $row = self::findCallback($id);

        return self::formatCallback($row);
    }

    /**
     * `POST /admin/payment-callbacks/{id}/replay`。**请求本身无法执行**
     * （流水 id 不存在）在这里判 404——这是"这次管理员请求有问题"；
     * 权限点由路由中间件挡在控制器之前。重放**执行后**的业务结果（验签
     * 失败/幂等命中/首次入账）一律正常返回（200），由
     * `OrderService::replayNotify()` 产出结构化诊断体，见该方法类文档
     * 「边界行为」。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found（流水 id 不存在）
     */
    public function replay(int $id, string $operatorIp): array
    {
        $row = self::findCallback($id);

        $result = $this->orderService->replayNotify((string) $row['driver'], (string) $row['raw_body'], $operatorIp);

        $order = null;
        if ($result['order_code'] !== null) {
            /** @var array<string, mixed>|null $orderRow */
            $orderRow = Db::name('payment_order')->where('code', $result['order_code'])->find();
            if ($orderRow !== null) {
                $order = self::formatOrder($orderRow);
            }
        }

        return [
            'verified'       => $result['verified'],
            'error'          => $result['error'],
            'state_changed'  => $result['state_changed'],
            'idempotent_hit' => $result['idempotent_hit'],
            'order'          => $order,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private static function findCallback(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('payment_callback_log')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * 日期区间校验，写法照抄
     * `app\common\service\points\PointsLedgerService::assertDateRange()`：
     * `start_date`/`end_date` 必须同时出现或同时缺省，格式必须能解析成
     * 日期，且 `end_date` 不得早于 `start_date`。不引入区间跨度上限——
     * 与积分流水（近乎全站请求量级）不同，支付订单/回调流水的数据量级
     * 天然小得多，不值得为此新增一个 config scope 键。
     *
     * @param array<string, mixed> $filters
     *
     * @throws ApiException validation_failed
     */
    private static function assertDateRange(array $filters): void
    {
        $hasStart = array_key_exists('start_date', $filters);
        $hasEnd   = array_key_exists('end_date', $filters);

        if ($hasStart !== $hasEnd) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$hasStart) {
            return;
        }

        try {
            $start = new DateTimeImmutable((string) $filters['start_date'] . ' 00:00:00');
            $end   = new DateTimeImmutable((string) $filters['end_date'] . ' 23:59:59');
        } catch (Exception) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($end < $start) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatOrder(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'code'       => (string) $row['code'],
            'price'      => YuanAmount::normalize($row['price']),
            'points'     => (int) $row['points'],
            'pay_type'   => (string) $row['pay_type'],
            'status'     => (int) $row['status'],
            'paid_at'    => $row['paid_at'],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatCallback(array $row): array
    {
        return [
            'id'             => (int) $row['id'],
            'source'         => (string) $row['source'],
            'driver'         => (string) $row['driver'],
            'order_code'     => (string) $row['order_code'],
            'raw_body'       => (string) $row['raw_body'],
            'verify_result'  => (string) $row['verify_result'],
            'process_result' => (string) $row['process_result'],
            'idempotent_hit' => (bool) $row['idempotent_hit'],
            'client_ip'      => (string) $row['client_ip'],
            'created_at'     => $row['created_at'],
        ];
    }
}
