<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\trade\GroupUpgradeService;
use JsonException;
use think\facade\Db;

/**
 * 邀请人数里程碑判定（阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1，
 * 设计文档第 4.3.1 节，对应 v10 `user.invite_reward_status`/`invite_reward`
 * + `User.php::processInviteReward()`）。
 *
 * **调用约束：不自己开事务**——本方法必须在调用方已经打开的事务内调用
 * （目前唯一调用方是 `UserAuthService::register()`，紧跟在
 * `UserInviteService::creditInviteCount()` 之后），`SELECT ... FOR UPDATE`
 * 锁住邀请人行与后续写入都复用外层事务，同生共死。
 *
 * 幂等/防重发：`user.invite_reward_level` 记录"已发放到的最高档位"，每次
 * 只处理 `count > invite_reward_level && invite_count >= count` 的档位；
 * 行锁防止同一邀请人被两个并发注册事件同时判定越过同一档；
 * `PointsLedgerService::record()` 的幂等键（`tier:<count>`）做最终兜底。
 *
 * 档位（`day`/`week`/`month`/`year`）到天数的换算不在本类维护，统一调用
 * `GroupUpgradeService::durationDays()`（全仓唯一一份映射，阶段 19I-1
 * 返工，不重复自建常量）。
 */
final class InviteMilestoneService
{
    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly GroupUpgradeService $groupUpgradeService,
    ) {
    }

    /**
     * @throws ApiException points_biz_type_invalid / validation_failed（理论
     *         不可达，`milestoneTiersJson` 已经过 `ConfigService::update()`
     *         的 `assertInviteMilestoneTiersValid()` 校验）
     * @return array<int, array{count: int, group_id: int, duration: string, group_name: string, points: int}>
     *         本次真正到账的奖励；积分为幂等重放、会员组无效或两项都为 0
     *         的档位不会返回，供调用方在事务提交后只发送非空通知。
     */
    public function applyIfEligible(int $inviterId, string $milestoneTiersJson): array
    {
        $tiers = self::decodeTiers($milestoneTiersJson);
        if ($tiers === []) {
            return [];
        }

        /** @var array<string, mixed>|null $inviter */
        $inviter = Db::name('user')->where('id', $inviterId)->lock(true)->find();
        if ($inviter === null) {
            return [];
        }

        $inviteCount  = (int) $inviter['invite_count'];
        $rewardLevel  = (int) $inviter['invite_reward_level'];
        $reachedCount = null;
        $granted      = [];

        foreach ($tiers as $tier) {
            $count = $tier['count'];
            if ($count <= $rewardLevel || $inviteCount < $count) {
                continue;
            }

            $grantedTier = [
                'count'      => $count,
                'group_id'   => 0,
                'duration'   => '',
                'group_name' => '',
                'points'     => 0,
            ];

            if ($tier['points'] > 0) {
                $pointsRecord = $this->pointsLedgerService->record(
                    $inviterId,
                    PointsBizTypeRegistry::INVITE_MILESTONE,
                    'tier:' . $count,
                    $tier['points'],
                    '',
                    '邀请满' . $count . '人奖励',
                );
                if (!$pointsRecord['idempotent_replay']) {
                    $grantedTier['points'] = $tier['points'];
                }
            }

            if ($tier['group_id'] > 0) {
                $days = GroupUpgradeService::durationDays($tier['duration']);

                try {
                    $this->groupUpgradeService->grantFree($inviterId, $tier['group_id'], $days);
                    // ：照 v10 `common/model/User.php:1714-1720` 在金币记录里留一行 0 积分说明，
                    // 会员能看到这档送了哪个会员组、多少天。`grantFree()` 本身不记账的契约不变。
                    $groupName = (string) Db::name('user_group')->where('id', $tier['group_id'])->value('name');
                    $this->pointsLedgerService->recordNote(
                        $inviterId,
                        PointsBizTypeRegistry::INVITE_MILESTONE,
                        'tier:' . $count . ':vip',
                        '邀请满' . $count . '人赠送会员：' . $groupName . ' ' . $days . '天',
                    );
                    $grantedTier['group_id']   = $tier['group_id'];
                    $grantedTier['duration']   = $tier['duration'];
                    $grantedTier['group_name'] = $groupName !== '' ? $groupName : 'VIP';
                } catch (ApiException $e) {
                    // 组已停用/不存在：只跳过本档的提权部分，积分部分（上面
                    // 已经发放）不受影响，也不影响调用方（注册）事务提交——
                    // 同 v10 `reward()` `strict=false` 的既有精神，见设计文档
                    // 第 4.3.1 节。只吞掉这一种已知的、明确语义的错误，其它
                    // 异常原样向上抛。
                    if ($e->code() !== ErrorCode::GroupUpgradeInvalid) {
                        throw $e;
                    }
                }
            }

            if ($grantedTier['points'] > 0 || $grantedTier['group_id'] > 0) {
                $granted[] = $grantedTier;
            }
            $reachedCount = $count;
        }

        if ($reachedCount !== null) {
            Db::name('user')->where('id', $inviterId)->update([
                'invite_reward_level' => $reachedCount,
                'invite_reward_at'    => date('Y-m-d H:i:s'),
                'updated_at'          => date('Y-m-d H:i:s'),
            ]);
        }

        return $granted;
    }

    /**
     * `milestoneTiersJson` 已经过 `ConfigService::update()` 的
     * `assertInviteMilestoneTiersValid()` 校验（count 正整数互不相同、
     * duration 枚举合法、points/group_id 非负整数、按 count 升序），这里
     * 只做防御性再解码——解码失败或形状不对时按"无档位"处理（返回空
     * 数组），不影响注册事务本身。
     *
     * 阶段 19I-2：`app\common\service\UserInviteService::summary()` 复用
     * 本方法计算"下一档还差多少人"，改为 `public`——全仓唯一一份档位表
     * 解码逻辑，不重复自建。
     *
     * @return array<int, array{count: int, group_id: int, duration: string, points: int}>
     */
    public static function decodeTiers(string $json): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $tiers = [];
        foreach ($decoded as $tier) {
            if (!is_array($tier)
                || !isset($tier['count'], $tier['group_id'], $tier['duration'], $tier['points'])
                || !is_int($tier['count']) || !is_int($tier['group_id'])
                || !is_string($tier['duration']) || !is_int($tier['points'])
            ) {
                continue;
            }

            $tiers[] = [
                'count'    => $tier['count'],
                'group_id' => $tier['group_id'],
                'duration' => $tier['duration'],
                'points'   => $tier['points'],
            ];
        }

        return $tiers;
    }
}
