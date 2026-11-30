<?php

declare(strict_types=1);

namespace app\common\service\notify;

/**
 * 通知类型显式注册表（阶段 10「通知体系」计划任务包 10A「站内通知 + 已读
 * 记录」，v11 取舍：驱动/类型显式注册，不由调用方传入的任意字符串或配置
 * 值拼出——同 8D 删掉 `program_config.funcs` 动态类名拼接的理由）。
 * `NotifyService::send()`/`broadcast()` 只接受本表登记过的 `type`，未登记
 * 一律 `notify_type_invalid`（422），不写表。
 *
 * 首批接线（见交付报告「设计取舍」）：
 * - `comment.reply`/`comment.approved`：`CommentService` 已接线。
 * - `pm.new`/`follow.new`：阶段 9E（私信/关注）尚未合并 main，本批**只登记
 *   类型位并写测试**，不改 9E 分支的文件，接线留给 9E 合并后的后续任务。
 * - `gbook.reply`：`GbookService::adminUpdate()`，`config.gbook.reply_notify` 开启时接线。
 * - `system.broadcast`/`system.activity`：后台广播（`POST /admin/notifications`
 *   的 `user_id=0`），请求里只认 v10 短名 `announce`/`activity`（见
 *   `BROADCAST_TYPES`，）。
 */
final class NotifyTypeRegistry
{
    /** 评论被回复（`pid>0` 且父评论作者是登录会员时）。 */
    public const TYPE_COMMENT_REPLY = 'comment.reply';

    /** 评论审核通过（`POST /admin/comments/audit`）。 */
    public const TYPE_COMMENT_APPROVED = 'comment.approved';

    /** 私信新消息（阶段 9E 合并后接线，本批只登记）。 */
    public const TYPE_PM_NEW = 'pm.new';

    /** 新增关注者（阶段 9E 合并后接线，本批只登记）。 */
    public const TYPE_FOLLOW_NEW = 'follow.new';

    /** 站长广播（`POST /admin/notifications` 的 `user_id=0`）默认类型。 */
    public const TYPE_SYSTEM_BROADCAST = 'system.broadcast';

    /** 站长活动广播（v10 `activity`，：v10 后台广播只允许 `announce`/`activity` 两种）。 */
    public const TYPE_SYSTEM_ACTIVITY = 'system.activity';

    /**
     * 会员付费组即将到期提醒（阶段 19「自定义定时任务」，对应 v10
     * `timming.php` 的 `notify`：VIP 到期提醒批量发送）。v11 此前没有
     * 对应能力（`ScheduleRegistry` 固定登记的 `user_expire_vip` 只做过期
     * 后清理映射，不发提醒），本次按验收方决定第 1 条"补齐最小实现"
     * 新增，见 `app\common\service\schedule\action\
     * NotifyVipExpiringAction`。
     */
    public const TYPE_VIP_EXPIRING = 'user.vip_expiring';

    /** 积分商城兑换 VIP 商品成功。 */
    public const TYPE_TRADE_VIP = 'trade.vip';

    /** 订单类通知。 */
    public const TYPE_TRADE_ORDER = 'trade.order';

    /** 管理员回复了会员的留言。 */
    public const TYPE_GBOOK_REPLY = 'gbook.reply';

    /** 注册赠送积分到账。 */
    public const TYPE_POINTS_REGISTER = 'points.register';

    /**
     * @var array<int, string>
     */
    public const TYPES = [
        self::TYPE_COMMENT_REPLY,
        self::TYPE_COMMENT_APPROVED,
        self::TYPE_PM_NEW,
        self::TYPE_FOLLOW_NEW,
        self::TYPE_SYSTEM_BROADCAST,
        self::TYPE_VIP_EXPIRING,
        self::TYPE_SYSTEM_ACTIVITY,
        self::TYPE_TRADE_VIP,
        self::TYPE_TRADE_ORDER,
        self::TYPE_GBOOK_REPLY,
        self::TYPE_POINTS_REGISTER,
    ];

    /**
     * 前台消息中心 Tab 别名 → 登记类型列表（对齐 v10 `announce`/`system`/
     * `vip`/`reply` 等短名）。空数组表示别名合法但当前尚无对应登记类型，
     * 列表应返回空结果而非 422。
     *
     * @var array<string, array<int, string>>
     */
    public const LIST_ALIASES = [
        'announce' => [self::TYPE_SYSTEM_BROADCAST],
        'system'   => [self::TYPE_SYSTEM_BROADCAST],
        'vip'      => [self::TYPE_VIP_EXPIRING, self::TYPE_TRADE_VIP],
        // 迁移 `NotifyStep` 取每组第一个作为 v10 短名的落库类型，新类型只能追加在末尾。
        'reply'    => [self::TYPE_COMMENT_REPLY, self::TYPE_COMMENT_APPROVED, self::TYPE_GBOOK_REPLY],
        'pm'       => [self::TYPE_PM_NEW],
        'follow'   => [self::TYPE_FOLLOW_NEW],
        'order'    => [self::TYPE_TRADE_ORDER],
        'activity' => [self::TYPE_SYSTEM_ACTIVITY],
    ];

    /**
     * 后台广播（`POST /admin/notifications` 的 `user_id=0`）可选类型：照 v10 `admin/controller/Notify.php:77`
     * 只允许 `announce`/`activity`，请求里用 v10 短名，落库为对应登记类型。
     *
     * @var array<string, string>
     */
    public const BROADCAST_TYPES = [
        'announce' => self::TYPE_SYSTEM_BROADCAST,
        'activity' => self::TYPE_SYSTEM_ACTIVITY,
    ];

    private function __construct()
    {
    }

    public static function isRegistered(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * 解析 `GET /api/notifications?type=` / 会员中心 Tab 的筛选值。
     * 空串由调用方视为「不筛选」；未知取值返回 `null`（应 422）。
     *
     * @return array<int, string>|null
     */
    public static function resolveListTypes(string $type): ?array
    {
        if (self::isRegistered($type)) {
            return [$type];
        }
        if (array_key_exists($type, self::LIST_ALIASES)) {
            return self::LIST_ALIASES[$type];
        }

        return null;
    }
}
