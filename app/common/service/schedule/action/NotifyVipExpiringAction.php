<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * `action_type=notify_vip_expiring`（对应 v10 `timming.php` 的 `notify`：
 * VIP 到期提醒批量发送，v10 `model('Notify')->sendVipExpirationReminders(
 * $days)`）。
 *
 * **v11 缺口，本包补齐最小实现**（验收方决定第 1 条："v11 缺对应动作的
 * 类型，随本包补齐最小动作实现，不跳过"）：v11 `ScheduleRegistry` 固定
 * 登记的 `user_expire_vip` 只清理**已过期**的 `user_group_map` 映射
 * （`UserExpireVipService`），不发"即将到期"的提醒，此前没有任何等价能力。
 * 本类是这个缺口的最小实现：站内通知复用阶段 10A `NotifyService::send()`
 * 唯一写入入口，新增通知类型 `NotifyTypeRegistry::TYPE_VIP_EXPIRING`
 * （`user.vip_expiring`），不新写发信逻辑、不碰 `admin-ui`/`theme`。
 *
 * 候选范围：`user_group_map.group_id > 2`（付费组，同
 * `UserExpireVipService` 既定口径）且 `user.vip_end_at` 落在
 * `(now, now+days天]` 区间内（尚未过期、且将在 `days` 天内到期）——已经
 * 过期的不提醒（那是 `user_expire_vip` 清理的对象，两者时间窗口互斥，
 * 不重叠通知）。
 */
final class NotifyVipExpiringAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const MIN_DAYS     = 1;
    private const MAX_DAYS     = 365;
    private const DEFAULT_DAYS = 3;

    public function __construct(private readonly NotifyService $notifyService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if ($key !== 'days') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $days = self::DEFAULT_DAYS;
        if (array_key_exists('days', $raw)) {
            if (!$this->strictPosInt($raw['days']) || (int) $raw['days'] < self::MIN_DAYS || (int) $raw['days'] > self::MAX_DAYS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $days = (int) $raw['days'];
        }

        return ['days' => $days];
    }

    public function execute(array $param): array
    {
        $days  = (int) $param['days'];
        $now   = date('Y-m-d H:i:s');
        $until = date('Y-m-d H:i:s', time() + $days * 86400);

        // Db::name() 的静态返回类型是 \think\db\Query，但 PHPStan 顺着
        // ->alias()（定义在父类 BaseQuery，返回 $this）往下推导会丢掉这层、
        // 退化成 BaseQuery，而 join() 是 Query 专属 trait 提供的方法——
        // 同 FollowService::listPeers() 已踩过的既有写法，先单独标注类型。
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_group_map');
        $userIds = $builder->alias('m')
            ->join('user u', 'u.id = m.user_id')
            ->where('m.group_id', '>', 2)
            ->where('u.vip_end_at', '>', $now)
            ->where('u.vip_end_at', '<=', $until)
            ->group('u.id')
            ->column('u.id');

        $sent = 0;
        foreach ($userIds as $userId) {
            $this->notifyService->send(
                (int) $userId,
                NotifyTypeRegistry::TYPE_VIP_EXPIRING,
                (string) lang('notify.vip_expiring_title'),
                str_replace('{days}', (string) $days, (string) lang('notify.vip_expiring_content')),
            );
            ++$sent;
        }

        return ['sent' => $sent];
    }
}
