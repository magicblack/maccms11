<?php

declare(strict_types=1);

namespace app\common\service\points;

/**
 * 积分业务类型显式注册表（阶段 11「会员变现」计划任务包 11A，同阶段 10/16
 * 驱动注册表裁定：未登记的业务类型一律拒绝写入，不允许拼字符串动态放行）。
 *
 * 11A 落地 `admin_adjust`（后台人工调账）。11C「储值订单 + 支付方式 +
 * 卡密」追加 `recharge`/`card_redeem`/`content_unlock`/`group_upgrade`
 * 四个。11E「积分商城 + 提现」追加 `mall_redeem`/`cash_withdraw` 两个。
 * 11B（签到/任务/里程碑）、11D（优惠券/秒杀）各自实现时同样在此追加
 * 常量与 `KNOWN`，不在各自 Service 里另起白名单——同
 * `app\common\service\sse\SseRegistry` 的既定写法。18V 追加
 * `user_register`（注册赠送积分）。19I-1「邀请奖励与多级分佣体系」
 * 第一批追加 `invite_register`/`invite_milestone`/`invite_visit` 三个
 * （邀请注册奖励/里程碑积分/每日访问奖励），19I-2 再追加
 * `invite_commission`（三级消费分佣）与 `invite_commission_reversal`
 * （佣金冲正骨架，暂无调用方，见
 * `app\common\service\trade\InviteCommissionService::reverse()`）。
 */
final class PointsBizTypeRegistry
{
    /** 后台人工调账（`POST /admin/users/:id/points/adjust`）。 */
    public const ADMIN_ADJUST = 'admin_adjust';

    /**
     * 阶段 11 任务包 11B「签到 + 任务 + 里程碑」新增：每日签到奖励
     * （`SignInService::checkin()`）。
     */
    public const SIGN_IN = 'sign_in';

    /** 签到连续天数里程碑领取（`SignInService::claimMilestone()`）。 */
    public const SIGN_MILESTONE = 'sign_milestone';

    /** 任务达标领取奖励（`TaskService::claim()`）。 */
    public const TASK_REWARD = 'task_reward';

    /**
     * 储值订单到账（阶段 11「会员变现」计划任务包 11C）：支付回调验签+
     * 金额校验通过后，`OrderService::handleNotify()` 按订单 `points` 列
     * 加分，`biz_id` 存订单 `code`。
     */
    public const RECHARGE = 'recharge';

    /** 卡密核销到账（11C）：`CardService::redeem()`，`biz_id` 存卡号 `no`。 */
    public const CARD_REDEEM = 'card_redeem';

    /**
     * 内容权限购买扣分（11C）：`ContentUnlockService::unlock()`，`biz_id`
     * 存 `<mid>:<dimension>:<target_id>`。
     */
    public const CONTENT_UNLOCK = 'content_unlock';

    /** 会员组升级扣分（11C）：`GroupUpgradeService::upgrade()`，`biz_id` 存目标组 `id`。 */
    public const GROUP_UPGRADE = 'group_upgrade';

    /**
     * 秒杀购买扣分（阶段 11「会员变现」计划任务包 11D「优惠券 + 秒杀」）：
     * `SeckillService::purchase()`，`biz_id` 存秒杀活动 `seckill.id`。
     */
    public const SECKILL_PURCHASE = 'seckill_purchase';

    /**
     * 秒杀权益到账说明：`SeckillService::purchase()` 在
     * 会员权益发放成功后写 0 分说明行，`biz_id` 存秒杀活动 `seckill.id`。
     * 对应 v10 `plog_type=16`，不改变会员积分余额。
     */
    public const SECKILL_REWARD = 'seckill_reward';

    /**
     * 积分商城兑换扣分（阶段 11「会员变现」计划任务包 11E）：
     * `MallOrderService::redeem()`，`biz_id` 存商城订单 `mall_order.id`。
     */
    public const MALL_REDEEM = 'mall_redeem';

    /**
     * 提现审核通过、结算冻结积分（11E）：`CashService::approve()` 经
     * `PointsLedgerService::settleFrozen()` 写入，`biz_id` 存提现单
     * `cash.id`。**冻结（申请提交）与解冻（驳回）不经过这里**——两者
     * 是 `user.points`/`user.points_froze` 之间的托管转移，没有真正
     * 发生"花费"，不落台账（见 `PointsLedgerService` 类文档「冻结/
     * 解冻」小节）；只有审核通过、积分真正从冻结里核销掉，才是一笔
     * 需要记账的业务事件。
     */
    public const CASH_WITHDRAW = 'cash_withdraw';

    /**
     * 阶段 18「插件体系」计划任务包 18D「mpt（会员付费点播）」新增：按
     * 分类/专题批量定价的规则维度解锁扣分（`app\common\service\plugin\mpt\
     * MptRuleService::unlock()`），`biz_id` 存 `plugin_mpt_rule.id`。与
     * `CONTENT_UNLOCK`（11C，单片解锁）是两个独立的业务类型，便于积分
     * 台账区分"按片购买"与"按分类/专题批量购买"两种来源——18D 不复用
     * `CONTENT_UNLOCK`，见计划文档「18D：单片付费解锁已经存在，mpt 只补
     * 『规则维度』」一节。
     */
    public const MPT_RULE_UNLOCK = 'mpt_rule_unlock';

    /**
     * 阶段 18「部署编排」计划任务包 18V「配置逐组评估与对齐」第一批
     * （前端缺口 #6）新增：注册赠送积分（`config.user.reg_points` 非零时）。
     * `UserAuthService::register()` 在建号的同一个事务内调用，`biz_id`
     * 存新会员自己的 `user.id`（字符串形式）——同一个用户只会注册一次，
     * `biz_id` 只是为了与既有各业务类型"`biz_id` 存关联对象 id"的记法
     * 保持一致，不承担去重职责（去重靠 `record()` 的
     * `idempotencyKey`，见调用处）。
     */
    public const USER_REGISTER = 'user_register';

    /**
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1 新增：被邀请人
     * 注册成功时，邀请人得到的积分（对应 v10 `user.invite_reg_points`）。
     * `UserAuthService::register()` 在建号的同一个事务内、`$inviter` 非空
     * 分支里调用，`biz_id` 存新会员自己的 `user.id`（字符串形式）——去重
     * 靠幂等键含新会员 id，见调用处注释。
     */
    public const INVITE_REGISTER = 'invite_register';

    /**
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1 新增：邀请人数
     * 里程碑一次性发放的积分部分（对应 v10 `user.invite_reward` 里的
     * `points`），`InviteMilestoneService::applyIfEligible()` 调用，
     * `biz_id` 留空——档位信息已经体现在幂等键（`tier:<count>`）里，不需要
     * 再存一份。里程碑同时命中的"临时提权"（`user_group_map`+`vip_end_at`）
     * 不经过 `PointsLedgerService`，见 `GroupUpgradeService::grantFree()`。
     */
    public const INVITE_MILESTONE = 'invite_milestone';

    /**
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1 新增：邀请人从
     * 下线访问推广链接得到的积分（对应 v10 `user.invite_visit_points`），
     * `InviteVisitService::trackVisit()` 调用（`GET /user/invite-visit`
     * 公开端点，无需登录），`biz_id` 存访客 IP——同一访客同一天多次触发
     * 会各自入账（受当日次数上限约束，见该类文档），`biz_id` 只是留痕，
     * 不承担去重职责（去重靠 `record()` 的 `idempotencyKey` 含当次序号）。
     */
    public const INVITE_VISIT = 'invite_visit';

    /**
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2 新增：三级消费
     * 分佣（对应 v10 `user.reward_status`/`reward_ratio*`），
     * `app\common\service\trade\InviteCommissionService::distributeIfEnabled()`
     * 调用，`biz_id` 存触发这笔佣金的下线（买家）`user.id`（字符串
     * 形式）。两个触发链路（`GroupUpgradeService::upgrade()`/
     * `ContentUnlockService::unlock()`）容错级别不同，详见
     * `InviteCommissionService` 类文档。
     */
    public const INVITE_COMMISSION = 'invite_commission';

    /**
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2 新增：佣金冲正
     * 骨架，`InviteCommissionService::reverse()` 调用。v10 没有 VIP
     * 升级/内容解锁的退款流程，本类型**目前没有任何调用方**，只是为
     * 将来的退款流程预先登记好业务类型（设计文档第 4.5 节）。
     */
    public const INVITE_COMMISSION_REVERSAL = 'invite_commission_reversal';

    /**
     * 不是业务类型：从 v10 `mac_plog` 迁来的流水在 `biz_id` 里记 `v10:plog:<plog_id>`（，
     * `migration\step\PlogStep`），旧入口 `get_plog` 据此改用 `type` 列里保留的 v10 `plog_type`。
     */
    public const V10_PLOG_BIZ_ID_PREFIX = 'v10:plog:';

    /** @var array<int, string> */
    private const KNOWN = [
        self::ADMIN_ADJUST,
        self::SIGN_IN,
        self::SIGN_MILESTONE,
        self::TASK_REWARD,
        self::RECHARGE,
        self::CARD_REDEEM,
        self::CONTENT_UNLOCK,
        self::GROUP_UPGRADE,
        self::SECKILL_PURCHASE,
        self::SECKILL_REWARD,
        self::MALL_REDEEM,
        self::CASH_WITHDRAW,
        self::MPT_RULE_UNLOCK,
        self::USER_REGISTER,
        self::INVITE_REGISTER,
        self::INVITE_MILESTONE,
        self::INVITE_VISIT,
        self::INVITE_COMMISSION,
        self::INVITE_COMMISSION_REVERSAL,
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $bizType): bool
    {
        return in_array($bizType, self::KNOWN, true);
    }

    /**
     * @return array<int, string>
     */
    public static function known(): array
    {
        return self::KNOWN;
    }
}
