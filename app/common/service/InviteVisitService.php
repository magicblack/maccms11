<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\model\User;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;

/**
 * 每日访问奖励（阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1，设计
 * 文档第 4.3.2 节，对应 v10 `user.invite_visit_points`/`invite_visit_num`
 * + `User.php::visit()`）。触发点是公开端点 `GET /user/invite-visit`
 * （`app\web\controller\User::inviteVisit()`），无需登录，任何人访问都会
 * 触发判定——与注册无关，是独立触发链路，不与 `UserAuthService::register()`
 * 共用事务。
 *
 * **`code` 用邀请码代替 v10 `?uid=` 直接暴露 `user_id`**（同
 * `UserInviteService` 既定原则），空邀请码（未提供/去空白后为空串）一律
 * 视为"无效邀请码"直接跳过，**不**当作"未生成邀请码"的用户去匹配
 * `invite_code=''`——`user.invite_code` 列默认值就是空串（v11 取舍第 5
 * 条），不做这层防御会导致一个空的 `code` 参数命中任意一个尚未生成邀请码
 * 的会员、把访问奖励发给一个跟本次访问毫无关系的人。
 *
 * ：v10 已经散落在站外的 `user/visit?uid=` 旧链接仍要照 v10 记账，走
 * {@see trackVisitByUserId()}（公开端点 `GET /user/visit`），与邀请码入口共用同一套判定。
 *
 * ：照 v10 未达当日上限时**先写一行 `visit`**（`referer` = 请求头 Referer，转义存储），写成功后积分 > 0 才记积分流水；
 * `invite_visit_points=0` 时照 v10 仍写来访行、不加分（v10 `setInc(0)` 影响 0 行、不写积分日志）。当日计数与写行见
 * {@see VisitRecordService}（Valkey 原子计数，`PointsLedgerService::record()` 的幂等键唯一索引做最终兜底）。
 *
 * **已知限制（v10 原生行为，本批次不加固，见设计文档第 1.3 节）**：去重
 * 键是访客 IP，NAT/代理/移动网络出口 IP 共享场景下可能被同一批访客反复
 * 刷，或反过来同一访客换 IP 即可绕过每日上限；设备指纹/人机校验属于产品
 * 决策，不在"照抄 v10 行为"的范围内。
 */
final class InviteVisitService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly VisitRecordService $visitRecordService,
    ) {
    }

    public function trackVisit(string $inviteCode, string $visitorIp, string $referer = ''): void
    {
        $normalized = strtoupper(trim($inviteCode));
        if ($normalized === '') {
            return;
        }

        // ：SQL 命中后再逐字节核对，见 UserInviteService::codeMatches()。
        $this->award(static function () use ($normalized): ?User {
            /** @var User|null $inviter */
            $inviter = User::where('invite_code', $normalized)->where('status', 1)->find();

            return $inviter !== null && UserInviteService::codeMatches($inviter, $normalized) ? $inviter : null;
        }, $visitorIp, $referer);
    }

    /**
     * ：v10 旧链接 `user/visit?uid=`（`application/common/model/User.php:1478-1520`）按会员 id 找邀请人，
     * 次数上限、积分与流水与 {@see trackVisit()} 同一套。`uid` 非正或会员不存在时不记账；照 v10 `visit()` 不看邀请人状态。
     */
    public function trackVisitByUserId(int $userId, string $visitorIp, string $referer = ''): void
    {
        if ($userId <= 0) {
            return;
        }

        $this->award(fn (): ?User => User::where('id', $userId)->find(), $visitorIp, $referer);
    }

    /** @param callable(): ?User $findInviter */
    private function award(callable $findInviter, string $visitorIp, string $referer): void
    {
        /** @var array{invite_visit_points: int, invite_visit_daily_limit: int} $cfg */
        $cfg     = $this->configService->get('invite');
        $inviter = $findInviter();
        if ($inviter === null) {
            return;
        }

        $count = $this->visitRecordService->record('invite_visit', (int) $inviter->id, $visitorIp, $referer, (int) $cfg['invite_visit_daily_limit']);
        if ($count === 0) {
            return;
        }

        $points = (int) $cfg['invite_visit_points'];
        if ($points <= 0) {
            return;
        }

        $this->pointsLedgerService->record(
            $inviter->id,
            PointsBizTypeRegistry::INVITE_VISIT,
            'visit:' . date('Y-m-d') . ':' . $visitorIp . ':' . $count,
            $points,
            $visitorIp,
            '邀请访问奖励',
        );
    }
}
