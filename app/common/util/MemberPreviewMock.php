<?php

declare(strict_types=1);

namespace app\common\util;

use app\Request;

/**
 * 主题设计预览：模拟会员登录态（仅有效 {@see Request::$themeDesignPreview} 时生效，不写 Cookie）。
 * 对齐 v10 `application/common/util/MemberPreviewMock.php`。
 */
final class MemberPreviewMock
{
    /** @var list<string> */
    public const MODES = ['guest', 'member', 'vip'];

    public static function requestMode(Request $request): string
    {
        if ($request->themeDesignPreview === null || $request->themeDesignPreview === '') {
            return 'guest';
        }

        $raw = strtolower(trim((string) ($request->themeDesignMemberMock ?? $request->get('td_member_mock'))));
        if (in_array($raw, self::MODES, true)) {
            return $raw;
        }

        return 'member';
    }

    /**
     * PB / 会员壳 Twig 沿用的 v10 `user` 数组形状。
     *
     * @return array<string, mixed>
     */
    public static function twigUserShape(Request $request): array
    {
        $mode = self::requestMode($request);
        if ($mode === 'guest') {
            return ['user_id' => 0];
        }

        $gid  = $mode === 'vip' ? 3 : 2;
        $name = $mode === 'vip' ? '预览VIP会员' : '预览会员';
        $end  = $mode === 'vip' ? date('Y-m-d H:i:s', time() + 86400 * 30) : '';

        return [
            'user_id'       => 900000001,
            'user_name'     => $name,
            'user_portrait' => '',
            'group_id'      => (string) $gid,
            'group'         => ['group_name' => $mode === 'vip' ? 'VIP' : '普通会员'],
            'user_points'   => 100,
            'user_end_time' => $end,
            'points'        => 100,
            'vip_nav'       => $mode === 'vip' ? 1 : 0,
        ];
    }
}
