<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\legacyapi\LegacyLang;
use Exception;
use think\facade\Db;

/**
 * 积分商城商品字典 CRUD（阶段 11「会员变现」计划任务包 11E「积分商城 +
 * 提现」），后台权限点 `mall.read`/`mall.create`/`mall.update`/
 * `mall.delete`，前台只读上架商品列表。骨架同 `TaskService`：纯字典
 * CRUD + 一个供前台消费的过滤列表。
 *
 * `type=vip` 的商品，`ext` 必须含合法的 `group_id`（已启用的付费会员组，
 * `id>=3`）与 `days`（VIP 天数，照 v10 `MallGoods.php:114-115,137-141`，；
 * 之前的四档 `duration` 仍接受，兼容既有数据）——这两个字段驱动
 * `MallOrderService::redeem()` 兑换时的自动发放逻辑（延长 VIP，写法同
 * `GroupUpgradeService`）。`type=entity`（实物）不校验 `ext` 的形状，
 * 由站长自由存放商品规格/展示信息，兑换后走 `delivery` 字段线下处理。
 *
 * 阶段 19W「后台运营补齐（二）」计划新增 `type=card`/`download_quota`
 * （v10 `MallGoods::info()` 的 `mall_goods_type` 三档之二，`entity` 是
 * v11 自行扩出的第四档，v10 没有）：
 * - `card`：`ext.card_mode` 为 `generate`（默认，兑换时现铸一张新卡，
 *   `card_money`/`card_points` 决定新卡面值/积分）或 `assign`（从
 *   `card` 表里挑一张未售出未使用的旧卡直接过户给会员，`card_points`
 *   可选——非 0 时限定只挑该积分档位的卡）。总表遗留问题「是否复用已有
 *   Card 充值卡系统」照 v10 `MallOrder::grantBenefit()`/`deliverCard()`
 *   的实际做法定：**复用**，两种模式落的都是同一张 `card` 表，不另开
 *   商城专属的卡密表。
 * - `download_quota`：`ext.quota`（正整数）驱动兑换后 `user.down_quota`
 *   累加，见 `MallOrderService::deliver()`。
 */
final class MallGoodsService
{
    /** `ext.duration` 合法取值——与 `MallOrderService::DURATIONS` 保持一致。 */
    private const DURATIONS = ['day', 'week', 'month', 'year'];

    /** `ext.days` 上限（约 100 年）：只挡非法输入，防 `vip_end_at` 溢出。 */
    public const MAX_VIP_DAYS = 36500;

    /** 付费组下限（`id<=2` 是游客/默认会员，不可作为商城兑换标的，同 `GroupUpgradeService`）。 */
    private const MIN_PAID_GROUP_ID = 3;

    /** `ext.card_mode` 合法取值，见类文档。 */
    private const CARD_MODES = ['generate', 'assign'];

    /** `ext.role_no/role_pwd` 认的取值（v10 `MallGoods.php:120-121`，空串 = 混合）。 */
    private const CARD_ROLES = ['letter', 'num'];

    /**
     * 前台输出的 `ext` 白名单：发货规则
     * （`card_mode`/`role_no`/`role_pwd`、VIP 的 `group_id`）不给前台。`entity` 是 v11 新增类型，`ext` 本就是展示信息，原样。
     *
     * @var array<string, array<int, string>>
     */
    private const USER_EXT_KEYS = [
        'vip'            => ['days', 'duration'],
        'download_quota' => ['quota'],
        'card'           => ['card_money', 'card_points'],
    ];

    /** 前台商城页按类型筛选认的取值（v10 `User::mall()` 的 `in_array($param['type'], ...)`）。 */
    private const USER_TYPES = ['vip', 'card', 'download_quota'];

    /**
     * `GET /api/mall/goods`：前台上架商品列表，不接受任何筛选参数；`$type` 只供默认主题 `/user/mall` 页用。
     * 排序 `sort asc, id desc`（同 v10，API 与页面一致）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listForUser(int $page, int $perPage, string $type = ''): array
    {
        $builder = Db::name('mall_goods')->where('status', 1);
        // ：v10 `User::mall()` 只认三种类型，其余取值不筛选；排序 `mall_goods_sort asc, mall_goods_id desc`。
        if (in_array($type, self::USER_TYPES, true)) {
            $builder->where('type', $type);
        }
        $total = (clone $builder)->count();
        $rows  = $builder->order('sort', 'asc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::formatForUser(...), $rows), 'total' => $total];
    }

    /**
     * v10 旧入口 `index.php/user/ajax_mall_goods`：`listData()` 整个返回，
     * 行为 v10 列名 + 按类型的 ext 字段（vip: days；download_quota: quota；card: card_money/card_points）。
     *
     * @return array{code: int, msg: string, page: int, pagecount: int, limit: int, total: int, list: array<int, array<string, mixed>>}
     */
    public function legacyAjaxList(string $type, int $page, int $limit): array
    {
        $builder = Db::name('mall_goods')->where('status', 1);
        if (in_array($type, self::USER_TYPES, true)) {
            $builder->where('type', $type);
        }
        $total = (clone $builder)->count();
        $rows  = $builder->order('sort', 'asc')->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $list = array_map(static function (array $row): array {
            $ext  = self::decodeJsonMap($row['ext'] ?? null);
            $item = [
                'mall_goods_id'     => (int) $row['id'],
                'mall_goods_name'   => (string) $row['name'],
                'mall_goods_type'   => (string) $row['type'],
                'mall_goods_points' => (int) $row['points'],
                'mall_goods_stock'  => (int) $row['stock'],
                'mall_goods_status' => (int) $row['status'],
                'mall_goods_sort'   => (int) $row['sort'],
            ];

            return match ((string) $row['type']) {
                'vip'            => $item + ['days' => (int) ($ext['days'] ?? 0)],
                'download_quota' => $item + ['quota' => (int) ($ext['quota'] ?? 0)],
                'card'           => $item + ['card_money' => (int) ($ext['card_money'] ?? 0), 'card_points' => (int) ($ext['card_points'] ?? 0)],
                default          => $item,
            };
        }, $rows);

        return ['code' => 1, 'msg' => LegacyLang::t('data_list'), 'page' => $page, 'pagecount' => (int) ceil($total / $limit), 'limit' => $limit, 'total' => $total, 'list' => $list];
    }

    /**
     * `GET /admin/mall/goods`（阶段 19W「后台运营补齐（二）」计划新增
     * `status`/`type`/`wd` 筛选，写法照抄 v10 `MallGoods::index()`）。
     *
     * @param array<string, mixed> $filters 已经过 `MallGoodsListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('mall_goods');

        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('type', $filters)) {
            $builder->where('type', (string) $filters['type']);
        }
        if (array_key_exists('wd', $filters) && (string) $filters['wd'] !== '') {
            $builder->whereLike('name', '%' . self::escapeLike((string) $filters['wd']) . '%');
        }

        $total = (clone $builder)->count();
        // v10 `MallGoods::index()`：`mall_goods_sort asc,mall_goods_id desc`。
        $rows = $builder->order('sort', 'asc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句），同 `AdminUserService::escapeLike()`。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * 供 `MallOrderService` 兑换下单时读取商品原始行（含下架商品——由
     * 调用方自行判定是否允许兑换），不经过 `format()`。
     *
     * @return array<string, mixed>|null
     */
    public function findRaw(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('mall_goods')->where('id', $id)->find();

        return $row;
    }

    /**
     * @param array<string, mixed> $data 已经过 `MallGoodsWriteValidate` 校验
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $this->normalize($data);

        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        $id = (int) Db::name('mall_goods')->insertGetId($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('mall_goods')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * @param array<string, mixed> $data 已经过 `MallGoodsWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function update(int $id, array $data): array
    {
        $this->assertExists($id);

        $row               = $this->normalize($data);
        $row['updated_at'] = date('Y-m-d H:i:s');

        Db::name('mall_goods')->where('id', $id)->update($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('mall_goods')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * `DELETE /admin/mall/goods`：硬删除，不存在的 id 忽略，返回实际删除数。
     *
     * @param array<int, int> $ids
     */
    public function deleteMany(array $ids): int
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        return $ids === [] ? 0 : (int) Db::name('mall_goods')->whereIn('id', $ids)->delete();
    }

    /**
     * @throws ApiException not_found
     */
    public function delete(int $id): void
    {
        $this->assertExists($id);

        Db::name('mall_goods')->where('id', $id)->delete();
    }

    /**
     * @throws ApiException not_found
     */
    private function assertExists(int $id): void
    {
        if (Db::name('mall_goods')->where('id', $id)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed
     */
    private function normalize(array $data): array
    {
        $type = (string) $data['type'];
        $ext  = array_key_exists('ext', $data) && is_array($data['ext']) ? $data['ext'] : [];

        if ($type === 'vip') {
            $ext = $this->assertValidVipExt($ext);
        } elseif ($type === 'card') {
            $ext = $this->assertValidCardExt($ext);
        } elseif ($type === 'download_quota') {
            $ext = $this->assertValidDownloadQuotaExt($ext);
        }

        return [
            'name'   => (string) $data['name'],
            'type'   => $type,
            'points' => (int) $data['points'],
            'stock'  => (int) $data['stock'],
            'sort'   => array_key_exists('sort', $data) ? (int) $data['sort'] : 0,
            'status' => array_key_exists('status', $data) ? (int) $data['status'] : 1,
            'ext'    => json_encode($ext, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * `type=vip` 商品必须能被 `MallOrderService::redeem()` 直接消费：
     * `group_id` 是已启用的付费组；`days` 是 1..{@see self::MAX_VIP_DAYS} 的整数（v10 `days >= 1`），
     * 没有 `days` 时 `duration` 须是四档之一。有 `days` 时只落 `days`。
     *
     * @param array<string, mixed> $ext
     *
     * @return array{group_id: int, days: int}|array{group_id: int, duration: string}
     *
     * @throws ApiException validation_failed
     */
    private function assertValidVipExt(array $ext): array
    {
        $groupId = $ext['group_id'] ?? null;
        if (!is_int($groupId) || $groupId < self::MIN_PAID_GROUP_ID) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('days', $ext)) {
            $days = $ext['days'];
            if (!is_int($days) || $days < 1 || $days > self::MAX_VIP_DAYS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $normalized = ['group_id' => $groupId, 'days' => $days];
        } else {
            $duration = $ext['duration'] ?? null;
            if (!is_string($duration) || !in_array($duration, self::DURATIONS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $normalized = ['group_id' => $groupId, 'duration' => $duration];
        }

        $group = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($group === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $normalized;
    }

    /**
     * `type=card` 商品必须能被 `MallOrderService::deliver()` 直接消费：
     * `card_mode` 是 `generate`/`assign` 之一；`generate` 时
     * `card_money`（>=0）/`card_points`（>=1）决定新卡面值，`assign`
     * 时 `card_points`（>=0，`0`=不限档位）用于从既有未售出未使用的卡
     * 里筛选档位，写法与语义照抄 v10 `MallGoods::info()` 的
     * `card_mode`/`card_money`/`card_points` 三个 `ext` 字段。
     *
     * @param array<string, mixed> $ext
     *
     * @return array{card_mode: string, card_money: string, card_points: int}
     *
     * @throws ApiException validation_failed
     */
    private function assertValidCardExt(array $ext): array
    {
        $mode = $ext['card_mode'] ?? 'generate';
        if (!is_string($mode) || !in_array($mode, self::CARD_MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $money  = $ext['card_money']  ?? 0;
        $points = $ext['card_points'] ?? 0;
        if ((!is_int($money) && !is_float($money)) || (float) $money < 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!is_int($points) || $points < 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($mode === 'generate' && $points < 1) {
            // generate 模式现铸新卡，面值积分必须是正数——同
            // `CardService::batchCreate()` 既定语义（卡本身要能兑出
            // 积分才有意义）；assign 模式的 `card_points=0` 则是合法的
            // "不限档位"通配符，两者不能共用同一条下限校验。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // v10 `MallGoods.php:120-121`：卡号/口令字符集，只认 letter/num，其余落空串（混合）。
        $roleNo  = in_array($ext['role_no'] ?? '', self::CARD_ROLES, true) ? (string) $ext['role_no'] : '';
        $rolePwd = in_array($ext['role_pwd'] ?? '', self::CARD_ROLES, true) ? (string) $ext['role_pwd'] : '';

        return [
            'card_mode'   => $mode,
            'card_money'  => number_format((float) $money, 2, '.', ''),
            'card_points' => $points,
            'role_no'     => $roleNo,
            'role_pwd'    => $rolePwd,
        ];
    }

    /**
     * `type=download_quota` 商品必须能被 `MallOrderService::deliver()`
     * 直接消费：`quota`（正整数，累加进 `user.down_quota`），写法与语义
     * 照抄 v10 `MallGoods::info()` 的 `quota` 字段。
     *
     * @param array<string, mixed> $ext
     *
     * @return array{quota: int}
     *
     * @throws ApiException validation_failed
     */
    private function assertValidDownloadQuotaExt(array $ext): array
    {
        $quota = $ext['quota'] ?? null;
        if (!is_int($quota) || $quota < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['quota' => $quota];
    }

    /**
     * 前台（`GET /api/mall/goods`、默认主题商城页、v10 旧入口）的商品输出：`ext` 按 {@see self::USER_EXT_KEYS} 过滤。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function formatForUser(array $row): array
    {
        $out  = self::format($row);
        $keys = self::USER_EXT_KEYS[$out['type']] ?? null;
        if ($keys !== null) {
            $out['ext'] = array_intersect_key($out['ext'], array_flip($keys));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'type'       => (string) $row['type'],
            'points'     => (int) $row['points'],
            'stock'      => (int) $row['stock'],
            'sort'       => (int) $row['sort'],
            'status'     => (int) $row['status'],
            'ext'        => self::decodeJsonMap($row['ext'] ?? null),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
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
