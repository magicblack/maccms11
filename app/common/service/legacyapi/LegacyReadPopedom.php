<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\ConfigService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\UserAccessService;

/**
 * v10 `All::check_user_popedom($type_id, 3, $param, 'art_read'|'manga_play', $info)`
 * 走到的分支（阶段 19L「v10 旧入口兼容」计划批次五，`Art::get_read_page`/
 * `Manga::get_chapter` 共用），逐条照抄：
 *
 * - 会员系统关闭（`user.status=0`）→ 放行。
 * - `$res`：当前会员任一有效组对该分类有 popedom 列序 3 权限
 *   （`UserAccessService::isAllowed(...,'play')`，列序 3 在文章/漫画上即
 *   「阅读」）。
 * - `$res` 为假：阅读积分 > 0 时，已登录且已购买 → 放行，否则 3003
 *   （带 `points`）；积分为 0 → 3001。
 * - `$res` 为真：非豁免组（v10 `max($group_ids) < 3`，v11
 *   `isPointsExempt()`）且积分 > 0 且未购买 → 3003；否则放行。
 *
 * 「已购买」v10 按 `mac_ulog`（`<kind>_points_type=0` 时按页/按话）查； 起 v11 同样：
 * `ContentUnlockService::isUnlocked()` 带坐标（文章取页码、漫画取 `(sid, nid)`，照 v10
 * `All.php:1100-1140`），整篇/整部计价时坐标被忽略。
 */
final class LegacyReadPopedom
{
    /** v10 `lang('controller/popedom_ok')`。 */
    private const MSG_OK = 'controller/popedom_ok';

    /** v10 `lang('controller/no_popedom')`。 */
    private const MSG_NO_POPEDOM = 'controller/no_popedom';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UserAccessService $userAccess,
        private readonly ContentUnlockService $contentUnlock,
    ) {
    }

    /**
     * v10 `mac_content_read_points_amount($kind, $info)`（v11 同一口径由
     * `ContentUnlockService::resolvePrice($kind,'view',...)` 实现）。
     *
     * @param 'art'|'manga'        $kind
     * @param array<string, mixed> $v    v10 形状行
     */
    public function points(string $kind, array $v): int
    {
        return $this->contentUnlock->resolvePrice($kind, ContentUnlockService::DIMENSION_VIEW, [
            'points'        => (int) ($v[$kind . '_points'] ?? 0),
            'points_detail' => (int) ($v[$kind . '_points_detail'] ?? 0),
        ]);
    }

    /**
     * `$sid`/`$nid`：集/页/话坐标（文章只用 `$sid` 传页码；漫画传来源/章节）。
     *
     * @param 'art'|'manga' $kind
     *
     * @return array{code: int, msg: string, points?: int}
     */
    public function check(string $kind, int $userId, int $typeId, int $id, int $points, int $sid = 0, int $nid = 0): array
    {
        if (!(bool) $this->configService->get('user')['status']) {
            return ['code' => 1, 'msg' => LegacyLang::t(self::MSG_OK)];
        }

        $denied = ['code' => 3003, 'msg' => LegacyLang::t('controller/pay_play_points', $points), 'points' => $points];

        if (!$this->userAccess->isAllowed($userId, $typeId, 'play')) {
            if ($points > 0) {
                return ($userId > 0 && $this->contentUnlock->isUnlocked($userId, $kind, ContentUnlockService::DIMENSION_VIEW, $id, $sid, $nid))
                    ? ['code' => 1, 'msg' => LegacyLang::t(self::MSG_OK)]
                    : $denied;
            }

            return ['code' => 3001, 'msg' => LegacyLang::t(self::MSG_NO_POPEDOM)];
        }

        if ($points > 0 && !$this->userAccess->isPointsExempt($userId)
                        && !$this->contentUnlock->isUnlocked($userId, $kind, ContentUnlockService::DIMENSION_VIEW, $id, $sid, $nid)) {
            return $denied;
        }

        return ['code' => 1, 'msg' => LegacyLang::t(self::MSG_OK)];
    }
}
