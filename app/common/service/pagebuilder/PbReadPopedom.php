<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\service\legacyapi\LegacyLang;

/**
 * PB 阅读页（`art/read`、`manga/chapter`）的 `popedom` 变量。
 *
 * 播放页由 {@see \app\common\util\ThemeRenderer::hydratePbPlayVars()} 从 `play_gate`/`down_gate`
 * 派生 `popedom`；阅读页没有播放器变量，走 `player_aaaa`/`player_js` 的门槛直接跳过，
 * 导致 `novel_player`/`manga_player` 的 `popedom.code|default(1)` 兜底成「可读」——
 * 付费小说正文明文输出。本类给阅读页补同一个形状的 `popedom`。
 *
 * 取值口径与 v10 `check_user_popedom(..., 'art_read'|'manga_play')` 一致：
 * - 仍需购买（`purchase.required && !purchase.unlocked`）→ `3003`，带 `points`、`confirm=1`；
 * - 其它受限（会员组不放行 / 密码）→ `3001`，不带价格；
 * - 不受限 → `1`。
 */
final class PbReadPopedom
{
    /** 与 `VodPublicService` 的播放门闸码保持一致（v10 `no_popedom` / `pay_play_points`）。 */
    public const CODE_OK        = 1;
    public const CODE_NO_ACCESS = 3001;
    public const CODE_POINTS    = 3003;

    /**
     * @param array<string, mixed> $content  `present()` 后的 art/manga 对象（含 `access_restricted`、`purchase`）
     * @param bool|null            $restricted 章节/页级受限判定（漫画按话、小说按页时比整篇 `access_restricted` 准确）；
     *                                         null 时退回 `$content['access_restricted']`
     *
     * @return array{code: int, msg: string, trysee: int, confirm: int, points: int}
     */
    public static function fromContent(array $content, ?bool $restricted = null): array
    {
        $restricted = $restricted ?? (($content['access_restricted'] ?? false) === true);
        /** @var array<string, mixed> $purchase */
        $purchase = is_array($content['purchase'] ?? null) ? $content['purchase'] : [];
        $required = ($purchase['required'] ?? false) === true;
        $unlocked = ($purchase['unlocked'] ?? true)  === true;
        $points   = (int) ($purchase['points'] ?? 0);

        if ($restricted && $required && !$unlocked && $points > 0) {
            return [
                'code'    => self::CODE_POINTS,
                'msg'     => LegacyLang::t('controller/pay_play_points', $points),
                'trysee'  => 0,
                'confirm' => 1,
                'points'  => $points,
            ];
        }

        if ($restricted) {
            return [
                'code'    => self::CODE_NO_ACCESS,
                'msg'     => LegacyLang::t('controller/no_popedom'),
                'trysee'  => 0,
                'confirm' => 0,
                'points'  => 0,
            ];
        }

        return ['code' => self::CODE_OK, 'msg' => '', 'trysee' => 0, 'confirm' => 0, 'points' => 0];
    }
}
