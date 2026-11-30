<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\util\CacheKey;
use DateTimeImmutable;
use Exception;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 积分商城兑换下单（阶段 11「会员变现」计划任务包 11E「积分商城 +
 * 提现」）。控制器 `app\api\controller\Mall` 只做入参校验与出参，业务
 * 规则全部在本类。
 *
 * **兑换四步**（同一事务）：
 * 1. 商品必须存在且上架（`status=1`），否则 404 `mall_goods_unavailable`
 *    （不存在与已下架合并成同一个错误码——前台列表本就只展示上架商品，
 *    不需要单独区分"存在但下架"）。
 * 2. **库存条件更新**：`UPDATE mall_goods SET stock = stock - ?
 *    WHERE id = ? AND stock >= ?`，受影响 0 行视为库存不足，422
 *    `mall_stock_insufficient`（含并发下多个请求同时抢最后一件库存的
 *    情形，只有一个能把条件更新的影响行数改成 1）。`mall_goods.stock`
 *    列本身是 `unsigned`（`database/migrations/
 *    20260910000009_create_points_trade_tables.php`），即便应用层这道
 *    条件更新失守，MySQL 也会在列级拒绝任何会让它变负的写入——同
 *    11D 秒杀 `seckill.sold`/`seckill_user` 唯一索引"应用层条件更新 +
 *    数据库列级约束兜底"的双重防线思路，只是这里的约束载体是列类型
 *    而不是唯一索引（商城兑换没有 11D 那种"每人限购"名额概念）。
 * 3. **下单快照**：`mall_order.snapshot` 存下单时刻的商品名称/类型/
 *    单价/`ext`，之后商品改价/改 `ext` 不影响历史订单的显示与已发放
 *    的内容（`snapshot` 只读，不随商品变化）。
 * 4. **扣积分**：经 `PointsLedgerService::record()` 唯一入口扣减
 *    （业务类型 `mall_redeem`，幂等键为订单 `id`），余额不足 422
 *    `points_insufficient_balance`（不足会连同前面的库存扣减一起被
 *    事务回滚，不会出现"库存扣了但积分没扣成"的半成品状态）。
 *
 * 扣分成功后立即尝试发货：`type=vip` 自动发放（延长 VIP，见
 * `deliverVip()`，写法同 `GroupUpgradeService::upgrade()`，本类单独
 * 实现一份而不是复用它——`GroupUpgradeService::upgrade()` 自己会再扣
 * 一次积分，与本类已经扣过的 `mall_redeem` 冲突，两者的"花费凭证"必须
 * 是各自独立的业务类型）；`type=card`/`download_quota` 同样自动发放
 * （阶段 19W「后台运营补齐（二）」计划新增，见 `deliverCard()`/
 * `deliverDownloadQuota()`）；`type=entity`（实物）不自动发货，订单
 * 停在 `status=0`（待发放），`delivery` 留空，由站长在
 * `POST /admin/mall/orders/{id}/complete` 线下处理后手动标记完成。
 *
 * `type=card` 强制 `quantity=1`（照抄 v10 `MallOrder::grantBenefit()`
 * 的 `card_quantity_once` 限制——一次兑换只发一张卡，`money`/`points`
 * 分别对应一张卡的面值，多张卡没有自然的"批量面值"语义）：`redeem()`
 * 顶部校验，不合法直接 422，不进事务。
 */
final class MallOrderService
{
    /** 时长档位 -> 天数，同 `GroupUpgradeService::DURATIONS`。 */
    private const DURATIONS = [
        'day'   => 1,
        'week'  => 7,
        'month' => 30,
        'year'  => 365,
    ];

    /** v10 `ext.role_no/role_pwd` 取值 → 卡号候选字符集（`mac_get_rndstr()`，`common.php:735-754`）；`''` 走混合。 */
    private const CARD_NO_CHARSETS = [
        'letter' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
        'num'    => '0123456789',
    ];

    /** v10 `role_pwd` → `CardService::PWD_CHARSETS` 的键（口令长度按熵取，见那里）。 */
    private const CARD_PWD_ROLES = ['letter' => 'letter', 'num' => 'number'];

    /** 会员端订单 `snapshot.ext` 去掉的发货规则键（v10 `ajax_mall_orders`，`index/controller/User.php:1107-1109`）。 */
    private const SNAPSHOT_EXT_HIDDEN = ['card_mode', 'role_no', 'role_pwd'];

    /** 失败订单 `remarks` 列宽（`mall_order.remarks` varchar 255）。 */
    private const REMARKS_MAX = 255;

    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly CacheKey $cacheKey,
        private readonly NotifyService $notifyService,
        private readonly CardSecretCipher $cardCipher,
    ) {
    }

    /**
     * `POST /api/mall/orders`。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / mall_goods_unavailable / mall_stock_insufficient / points_insufficient_balance
     */
    public function redeem(int $userId, int $goodsId, int $quantity): array
    {
        if ($quantity < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var array<string, mixed>|null $goods */
        $goods = Db::name('mall_goods')->where('id', $goodsId)->find();
        if ($goods === null || (int) $goods['status'] !== 1) {
            throw new ApiException(ErrorCode::MallGoodsUnavailable);
        }

        if ((string) $goods['type'] === 'card' && $quantity !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // ：v10 `exchange()` 拒绝 `points<1` 的商品（0 积分商品可被无限兑换）。
        if ((int) $goods['points'] < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $totalPoints = (int) $goods['points'] * $quantity;
        // v10 余额预检（1006）：不足直接拒绝、不留订单；事务内的扣分仍兜并发。
        if ((int) Db::name('user')->where('id', $userId)->value('points') < $totalPoints) {
            throw new ApiException(ErrorCode::PointsInsufficientBalance);
        }

        /** @var array<string, mixed>|null $pendingOrder 已写入（随后可能被回滚）的订单行，失败时据此补写失败订单 */
        $pendingOrder = null;

        try {
            $order = $this->redeemInTransaction($userId, $goodsId, $quantity, $goods, $totalPoints, $pendingOrder);
        } catch (Throwable $e) {
            if ($pendingOrder !== null) {
                $this->recordFailedOrder($pendingOrder, $e);
            }

            throw $e;
        }

        $this->notifyExchanged($userId, (string) $goods['type'], (string) $goods['name']);

        return $this->formatForUser($order);
    }

    /**
     * 兑换的事务部分：扣库存 → 写订单（行数据回填到 `$pendingOrder`）→ 扣积分 → 发货。
     *
     * @param array<string, mixed>      $goods
     * @param array<string, mixed>|null $pendingOrder
     *
     * @return array<string, mixed>
     */
    private function redeemInTransaction(int $userId, int $goodsId, int $quantity, array $goods, int $totalPoints, ?array &$pendingOrder): array
    {
        return Db::transaction(function () use ($userId, $goodsId, $quantity, $goods, $totalPoints, &$pendingOrder): array {
            $affected = Db::name('mall_goods')->where('id', $goodsId)->where('stock', '>=', $quantity)
                ->update(['stock' => Db::raw('stock - ' . $quantity)]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::MallStockInsufficient);
            }

            $snapshot = [
                'goods_id' => $goodsId,
                'name'     => (string) $goods['name'],
                'type'     => (string) $goods['type'],
                'points'   => (int) $goods['points'],
                'ext'      => self::decodeJsonMap($goods['ext'] ?? null),
            ];

            $now          = date('Y-m-d H:i:s');
            $pendingOrder = [
                'user_id'    => $userId,
                'goods_id'   => $goodsId,
                'goods_name' => (string) $goods['name'],
                'goods_type' => (string) $goods['type'],
                'points'     => $totalPoints,
                'quantity'   => $quantity,
                'status'     => 0,
                'snapshot'   => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
            ];
            $orderId = (int) Db::name('mall_order')->insertGetId($pendingOrder);

            if ($totalPoints > 0) {
                $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::MALL_REDEEM,
                    'mall_order:' . $orderId,
                    -$totalPoints,
                    (string) $orderId,
                    '积分商城兑换：' . $goods['name'],
                );
            }

            $delivery = $this->deliver($userId, (string) $goods['type'], $snapshot['ext'], $quantity);
            if ($delivery !== null) {
                Db::name('mall_order')->where('id', $orderId)->update([
                    'status'       => 1,
                    'delivery'     => json_encode($delivery, JSON_UNESCAPED_UNICODE),
                    'completed_at' => date('Y-m-d H:i:s'),
                ]);
            }

            /** @var array<string, mixed> $saved */
            $saved = Db::name('mall_order')->where('id', $orderId)->find();

            return $saved;
        });
    }

    /**
     * v10 `exchange()` 的 catch 分支（`MallOrder.php:178-200`）：事务已回滚（积分、库存、流水、订单都没了），另写一条
     * `status=2` 的失败订单，`remarks` 为失败原因，会员与站长都能看到这次兑换为什么没成。写失败只记日志，不掩盖原错误。
     *
     * @param array<string, mixed> $order 事务内写过的订单行
     */
    private function recordFailedOrder(array $order, Throwable $e): void
    {
        $reason = $e instanceof ApiException ? ($e->overrideMessage() ?? (string) lang($e->code()->messageKey())) : $e->getMessage();

        try {
            Db::name('mall_order')->insert(array_merge($order, [
                'status'       => 2,
                'remarks'      => mb_substr($reason !== '' ? $reason : 'exchange failed', 0, self::REMARKS_MAX),
                'completed_at' => date('Y-m-d H:i:s'),
            ]));
        } catch (Throwable $writeError) {
            Log::record(sprintf('积分商城失败订单写入失败 uid=%d goods=%d: %s', (int) $order['user_id'], (int) $order['goods_id'], $writeError->getMessage()), 'error');
        }
    }

    /**
     * v10 兑换成功后的站内通知（`MallOrder.php:166-171`）：vip 商品发 vip 类、其余 order 类，链接到兑换记录页。
     * 通知是旁路，失败只记日志（v10 同样 try/catch）。
     */
    private function notifyExchanged(int $userId, string $type, string $goodsName): void
    {
        try {
            $this->notifyService->send(
                $userId,
                $type === 'vip' ? NotifyTypeRegistry::TYPE_TRADE_VIP : NotifyTypeRegistry::TYPE_TRADE_ORDER,
                (string) lang('notify.mall_exchange_ok_title'),
                str_replace('{name}', $goodsName, (string) lang('notify.mall_exchange_ok_content')),
                '/user/mall-orders',
            );
        } catch (Throwable $e) {
            Log::record(sprintf('积分商城兑换通知发送失败 uid=%d: %s', $userId, $e->getMessage()), 'error');
        }
    }

    /**
     * `GET /api/mall/orders`：本人订单列表。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listOwn(int $userId, int $page, int $perPage): array
    {
        $builder = Db::name('mall_order')->where('user_id', $userId);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->formatForUser(...), $rows), 'total' => $total];
    }

    /**
     * 默认主题 `/user/mall-orders` 页：
     * 本人订单 `id desc` 分页，行里带发货信息 `delivery`（卡号、卡密、VIP 天数、下载额度）与 `remarks`。只供页面使用，
     * 不改 `GET /api/mall/orders` 的输出形状。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, pagecount: int}
     */
    public function pageListOwn(int $userId, int $page, int $limit): array
    {
        $builder = Db::name('mall_order')->where('user_id', $userId);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $limit)->select()->toArray();

        return [
            'items'     => array_map($this->formatForUser(...), $rows),
            'total'     => $total,
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
        ];
    }

    /**
     * v10 旧入口 `index.php/user/ajax_mall_orders`：本人订单 `id desc`，
     * 行为 v10 列名；`mall_order_snapshot_arr.ext` 去掉发货规则键。
     *
     * @return array{code: int, msg: string, page: int, pagecount: int, limit: int, total: int, list: array<int, array<string, mixed>>}
     */
    public function legacyAjaxList(int $userId, int $page, int $limit): array
    {
        $page = $this->pageListOwn($userId, $page, $limit);
        $list = array_map(static fn (array $o): array => [
            'mall_order_id'            => $o['id'],
            'mall_goods_name'          => $o['goods_name'],
            'mall_goods_type'          => $o['goods_type'],
            'mall_order_points'        => $o['points'],
            'mall_order_quantity'      => $o['quantity'],
            'mall_order_status'        => $o['status'],
            'mall_order_time'          => (int) strtotime((string) $o['created_at']),
            'mall_order_complete_time' => $o['completed_at'] === null ? 0 : (int) strtotime((string) $o['completed_at']),
            'mall_order_remarks'       => $o['remarks'],
            'mall_order_delivery_arr'  => $o['delivery'],
            'mall_order_snapshot_arr'  => $o['snapshot'],
        ], $page['items']);

        return ['code' => 1, 'msg' => LegacyLang::t('data_list'), 'page' => $page['page'], 'pagecount' => $page['pagecount'], 'limit' => $limit, 'total' => $page['total'], 'list' => $list];
    }

    /**
     * `GET /api/mall/orders/{id}`：本人订单查询，越权访问一律 404。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function showOwn(int $userId, int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('mall_order')->where('id', $id)->where('user_id', $userId)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->formatForUser($row);
    }

    /**
     * @param array<string, mixed> $filters 可含 status / user_id
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('mall_order');
        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('user_id', $filters)) {
            $builder->where('user_id', (int) $filters['user_id']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * `POST /admin/mall/orders/{id}/complete`：站长线下处理完实物发货后
     * 手动标记完成，`delivery` 记录收件/物流等信息供留档。已完成的订单
     * 不允许重复标记（幂等：重复调用直接返回既有状态，不覆盖第一次的
     * `delivery`/`completed_at`）。
     *
     * @param array<string, mixed> $delivery
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function complete(int $id, array $delivery): array
    {
        /** @var array<string, mixed>|null $order */
        $order = Db::name('mall_order')->where('id', $id)->find();
        if ($order === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $order['status'] === 1) {
            return $this->format($order);
        }

        $affected = Db::name('mall_order')->where('id', $id)->where('status', 0)
            ->update([
                'status'       => 1,
                'delivery'     => json_encode($delivery, JSON_UNESCAPED_UNICODE),
                'completed_at' => date('Y-m-d H:i:s'),
            ]);

        if ($affected === 0) {
            // 竞态：另一个请求刚刚完成了标记，直接返回现状，幂等。
            /** @var array<string, mixed> $raced */
            $raced = Db::name('mall_order')->where('id', $id)->find();

            return $this->format($raced);
        }

        /** @var array<string, mixed> $saved */
        $saved = Db::name('mall_order')->where('id', $id)->find();

        return $this->format($saved);
    }

    /**
     * 自动发货，返回写入 `mall_order.delivery` 的内容；返回 `null` 表示
     * 本商品类型不自动发货（`type=entity`），订单停在待发放状态。
     *
     * @param array<string, mixed> $ext
     *
     * @return array<string, mixed>|null
     */
    private function deliver(int $userId, string $type, array $ext, int $quantity): ?array
    {
        if ($type === 'vip') {
            return $this->deliverVip($userId, $ext, $quantity);
        }
        if ($type === 'card') {
            return $this->deliverCard($userId, $ext);
        }
        if ($type === 'download_quota') {
            return $this->deliverDownloadQuota($userId, $ext, $quantity);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ext
     *
     * @return array<string, mixed>|null
     */
    private function deliverVip(int $userId, array $ext, int $quantity): ?array
    {
        $groupId  = (int) ($ext['group_id'] ?? 0);
        $duration = (string) ($ext['duration'] ?? '');
        // ：照 v10 `MallOrder.php:223` 按商品天数 × 数量；没有 `days` 的旧商品按四档换算
        $perUnit = is_int($ext['days'] ?? null) ? $ext['days'] : (self::DURATIONS[$duration] ?? 0);
        $days    = $perUnit * $quantity;

        if ($groupId <= 0 || $days <= 0) {
            // 商品配置在创建/更新时已经过 `MallGoodsService` 校验，理论
            // 上不会跑到这里；防御性地按实物处理（订单停在待发放），
            // 避免因为脏数据抛异常导致积分白扣、订单也没建成。
            return null;
        }

        $vipEndAt = $this->extendVip($userId, $groupId, $days);

        $delivery = ['type' => 'vip', 'group_id' => $groupId, 'days' => $days, 'vip_end_at' => $vipEndAt];
        if ($duration !== '') {
            $delivery['duration'] = $duration;
        }

        return $delivery;
    }

    /**
     * `type=card`：`card_mode=generate` 现铸一张新卡直接过户给会员；
     * `card_mode=assign` 从 `card` 表挑一张未售出未使用、存了口令密文的旧卡过户。
     * 两种模式的发货信息都带 `card_pwd`（口令密文，，v10 兑换记录页一直能看到卡密），
     * 读出时由 {@see self::revealDelivery()} 解密给订单所属会员与后台；`card.password` 仍只存哈希供核销。
     * assign 时 `card_points` 非 0 限定档位，无匹配卡时抛
     * `mall_card_stock_empty`——此异常从 `redeem()` 的
     * `Db::transaction()` 内部抛出，扣分与下单一并回滚，不会出现
     * "积分扣了但没拿到卡"的半成品状态（同库存条件更新的失败路径）。
     * 总表遗留问题「是否复用已有 Card 充值卡系统」照 v10
     * `MallOrder::deliverCard()` 的实际做法定：两种模式都直接落
     * `card` 表，见类文档。`quantity` 恒为 1（`redeem()` 顶部已校验）。
     *
     * @param array<string, mixed> $ext
     *
     * @return array<string, mixed>
     *
     * @throws ApiException mall_card_stock_empty
     */
    private function deliverCard(int $userId, array $ext): array
    {
        $mode = (string) ($ext['card_mode'] ?? 'generate');

        if ($mode === 'assign') {
            // ：只挑存了口令密文的卡——没有密文就交不出口令，会员拿到的卡用不了。
            $query  = Db::name('card')->where('use_status', 0)->where('sale_status', 0)->whereNotNull('encrypted_password');
            $points = (int) ($ext['card_points'] ?? 0);
            if ($points > 0) {
                $query->where('points', $points);
            }

            /** @var array<string, mixed>|null $card */
            $card = (clone $query)->order('id', 'asc')->find();
            if ($card === null) {
                throw new ApiException(ErrorCode::MallCardStockEmpty);
            }

            $affected = Db::name('card')->where('id', $card['id'])->where('use_status', 0)->where('sale_status', 0)
                ->update(['sale_status' => 1, 'user_id' => $userId]);
            if ($affected === 0) {
                // 并发下同一张卡被抢走：不重试，直接报缺货，同库存条件
                // 更新"受影响 0 行即失败"的既定口径。
                throw new ApiException(ErrorCode::MallCardStockEmpty);
            }

            return [
                'type'        => 'card',
                'card_mode'   => 'assign',
                'card_id'     => (int) $card['id'],
                'card_no'     => (string) $card['no'],
                'card_pwd'    => (string) $card['encrypted_password'],
                'card_points' => (int) $card['points'],
            ];
        }

        $money    = (string) ($ext['card_money'] ?? '0.00');
        $points   = (int) ($ext['card_points'] ?? 0);
        $now      = date('Y-m-d H:i:s');
        $no       = self::cardCode((string) ($ext['role_no'] ?? ''), false);
        $password = self::cardCode((string) ($ext['role_pwd'] ?? ''), true);

        $encrypted = $this->cardCipher->encrypt($password);
        $cardId    = (int) Db::name('card')->insertGetId([
            'no'                 => $no,
            'password'           => hash('sha256', $password),
            'encrypted_password' => $encrypted,
            'money'              => $money,
            'points'             => $points,
            'use_status'         => 0,
            'sale_status'        => 1,
            'user_id'            => $userId,
            'created_at'         => $now,
        ]);

        return [
            'type'        => 'card',
            'card_mode'   => 'generate',
            'card_id'     => $cardId,
            'card_no'     => $no,
            'card_pwd'    => $encrypted,
            'card_points' => $points,
        ];
    }

    /**
     * `type=download_quota`：`ext.quota * quantity` 累加进
     * `user.down_quota`（v10 `user_down_quota`），写法照抄 v10
     * `MallOrder::grantBenefit()`。
     *
     * @param array<string, mixed> $ext
     *
     * @return array<string, mixed>|null
     */
    private function deliverDownloadQuota(int $userId, array $ext, int $quantity): ?array
    {
        $quota = (int) ($ext['quota'] ?? 0) * $quantity;
        if ($quota < 1) {
            // 同 `deliverVip()`：创建时已校验过 `quota>=1`，理论上不会
            // 跑到这里，防御性地按实物处理。
            return null;
        }

        Db::name('user')->where('id', $userId)->update(['down_quota' => Db::raw('down_quota + ' . $quota)]);

        return ['type' => 'download_quota', 'quota' => $quota];
    }

    /**
     * 商城现铸卡的卡号/口令。
     * 卡号 16 位按 `role_no` 字符集；口令按 `CardService::PWD_CHARSETS`（letter 21 位、num 29 位，熵 ≥96 位，v11 的安全取舍，
     * 不降到 v10 的 8 位）。`''`（混合）卡号/口令沿用十六进制 `randomToken(16/24)`。纯数字码首位 0 换成 1-9（v10 同）。
     */
    private static function cardCode(string $role, bool $password): string
    {
        if ($password) {
            $spec = CardService::PWD_CHARSETS[self::CARD_PWD_ROLES[$role] ?? ''] ?? null;
            if ($spec === null) {
                return self::randomToken(24);
            }
            $code = CardService::randomCode($spec[0], $spec[1]);
        } else {
            $charset = self::CARD_NO_CHARSETS[$role] ?? null;
            if ($charset === null) {
                return self::randomToken(16);
            }
            $code = CardService::randomCode($charset, 16);
        }

        return $code[0] === '0' ? (string) random_int(1, 9) . substr($code, 1) : $code;
    }

    /**
     * 同 `CardService::randomToken()`（本类不依赖 `CardService`，卡生成
     * 在同一个 `Db::transaction()` 内联完成，避免跨 Service 拆事务）。
     */
    private static function randomToken(int $length): string
    {
        return strtoupper(substr(bin2hex(random_bytes(max(1, (int) ceil($length / 2)))), 0, $length));
    }

    /**
     * 延长 VIP（写法同 `GroupUpgradeService::upgrade()`，独立实现——见
     * 类文档说明为什么不直接复用）：已有有效期未过时顺延（从
     * `max(now, 当前 vip_end_at)` 起再加 `$days` 天），不是覆盖重置；
     * 写 `user.vip_end_at` 与 `user_group_map`。
     */
    private function extendVip(int $userId, int $groupId, int $days): string
    {
        /** @var string|null $currentVipEndAt */
        $currentVipEndAt = Db::name('user')->where('id', $userId)->value('vip_end_at');
        $now             = new DateTimeImmutable();
        $base            = ($currentVipEndAt !== null && $currentVipEndAt > $now->format('Y-m-d H:i:s'))
            ? new DateTimeImmutable($currentVipEndAt)
            : $now;

        $newVipEndAt = $base->modify('+' . $days . ' days')->format('Y-m-d H:i:s');

        Db::name('user')->where('id', $userId)->update(['vip_end_at' => $newVipEndAt]);

        $exists = Db::name('user_group_map')->where('user_id', $userId)->where('group_id', $groupId)->find();
        if ($exists === null) {
            $nextSort = (int) Db::name('user_group_map')->where('user_id', $userId)->max('sort') + 1;
            Db::name('user_group_map')->insert(['user_id' => $userId, 'group_id' => $groupId, 'sort' => $nextSort]);
        }

        $this->cacheKey->bumpDomain('user_group');

        return $newVipEndAt;
    }

    /**
     * 会员端订单输出（`/api/mall/orders*`、兑换响应、默认主题兑换记录页，）：`snapshot.ext` 去掉发货规则键
     * （v10 `ajax_mall_orders`），另带 `remarks`（失败订单的原因）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatForUser(array $row): array
    {
        $out = $this->format($row);
        if (isset($out['snapshot']['ext']) && is_array($out['snapshot']['ext'])) {
            $out['snapshot']['ext'] = array_diff_key($out['snapshot']['ext'], array_flip(self::SNAPSHOT_EXT_HIDDEN));
        }
        $out['remarks'] = (string) ($row['remarks'] ?? '');

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'user_id'      => (int) $row['user_id'],
            'goods_id'     => (int) $row['goods_id'],
            'goods_name'   => (string) $row['goods_name'],
            'goods_type'   => (string) $row['goods_type'],
            'points'       => (int) $row['points'],
            'quantity'     => (int) $row['quantity'],
            'status'       => (int) $row['status'],
            'snapshot'     => self::decodeJsonMap($row['snapshot'] ?? null),
            'delivery'     => $this->revealDelivery(self::decodeJsonMap($row['delivery'] ?? null)),
            'completed_at' => $row['completed_at'] ?? null,
            'created_at'   => (string) $row['created_at'],
        ];
    }

    /**
     * 订单 `delivery` 读出：卡密 `card_pwd` 存的是密文（{@see CardSecretCipher}），这里解密给订单所属会员与后台；
     * 本 issue 之前 v11 现铸卡写的是明文键 `card_password`，读出时改名为 `card_pwd`（与 v10 迁来的键一致）。
     *
     * @param array<string, mixed> $delivery
     *
     * @return array<string, mixed>
     */
    private function revealDelivery(array $delivery): array
    {
        if (array_key_exists('card_password', $delivery) && !array_key_exists('card_pwd', $delivery)) {
            $delivery['card_pwd'] = $delivery['card_password'];
        }
        unset($delivery['card_password']);
        if (is_string($delivery['card_pwd'] ?? null)) {
            $delivery['card_pwd'] = $this->cardCipher->decrypt($delivery['card_pwd']);
        }

        return $delivery;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonMap(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (Exception) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
