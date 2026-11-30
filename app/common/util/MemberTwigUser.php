<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\model\User;
use app\Request;

/**
 * 会员 PB 模板沿用的 v10 `user` 数组形状（`user_id` / `user_name` / …）。
 * v11 控制器常只传 `id`、`email` 等 ORM 字段，须在渲染前补齐。
 */
final class MemberTwigUser
{
    /**
     * @param array<string, mixed> $profileSummary {@see \app\common\service\UserProfileService::summary()}
     *
     * @return array<string, mixed>
     */
    public static function fromModel(User $user, array $profileSummary, Request $request): array
    {
        $row = array_merge([
            'id'        => $user->id,
            'name'      => $user->name,
            'nick_name' => $user->nick_name,
            'qq'        => (string) $user->qq,
            'email'     => $user->email,
            'phone'     => $user->phone,
            'question'  => (string) $user->question,
        ], $profileSummary);

        return self::normalize($row, $request);
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $user, Request $request): array
    {
        $id = (int) ($user['user_id'] ?? $user['id'] ?? 0);
        if ($id > 0) {
            $user['user_id'] = $id;
        }

        if (($user['user_name'] ?? '') === '') {
            $display = trim((string) ($user['user_nick_name'] ?? ''));
            if ($display === '') {
                $display = trim((string) ($user['nick_name'] ?? ''));
            }
            if ($display === '') {
                $display = trim((string) ($user['name'] ?? ''));
            }
            $user['user_name'] = $display;
        }
        if (!isset($user['group']) && isset($user['primary_group']) && is_array($user['primary_group'])) {
            $user['group'] = [
                'group_id'   => (int) ($user['primary_group']['id'] ?? 0),
                'group_name' => (string) ($user['primary_group']['name'] ?? ''),
            ];
        }
        if (($user['user_nick_name'] ?? '') === '' && isset($user['nick_name'])) {
            $user['user_nick_name'] = (string) $user['nick_name'];
        }
        if (($user['user_email'] ?? '') === '' && isset($user['email'])) {
            $user['user_email'] = (string) $user['email'];
        }
        if (($user['user_phone'] ?? '') === '' && isset($user['phone'])) {
            $user['user_phone'] = (string) $user['phone'];
        }
        if (($user['user_qq'] ?? '') === '' && isset($user['qq'])) {
            $user['user_qq'] = (string) $user['qq'];
        }
        if (($user['user_question'] ?? '') === '' && isset($user['question'])) {
            $user['user_question'] = (string) $user['question'];
        }
        // 密保答案是找回密码的凭据，不回显进页面（PR #1026 审核：v10 kit 会把它填进资料页输入框）。
        unset($user['answer'], $user['user_answer']);

        if (!isset($user['user_end_time']) && array_key_exists('vip_end_at', $user)) {
            $user['user_end_time'] = self::vipEndToUnix($user['vip_end_at']);
        }
        if (!isset($user['user_points']) && array_key_exists('points', $user)) {
            $user['user_points'] = (int) $user['points'];
        }

        if ($request->themeDesignPreview === null || $request->themeDesignPreview === '') {
            return $user;
        }

        $mock = MemberPreviewMock::twigUserShape($request);
        if ((int) ($mock['user_id'] ?? 0) === 0) {
            return $mock;
        }

        $user = array_merge($mock, $user);
        if ($id > 0) {
            $user['user_id'] = $id;
        }

        return $user;
    }

    private static function vipEndToUnix(mixed $vipEndAt): int
    {
        if ($vipEndAt === null || $vipEndAt === '') {
            return 0;
        }
        if (is_int($vipEndAt)) {
            return $vipEndAt;
        }
        if (is_numeric($vipEndAt)) {
            return (int) $vipEndAt;
        }

        $ts = strtotime((string) $vipEndAt);

        return $ts !== false ? $ts : 0;
    }
}
