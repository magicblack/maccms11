<?php

declare(strict_types=1);

namespace app\common\service\user;

use think\facade\Db;

/**
 * 后台会员类列表的「会员名 + 头像」，照 v10 各 `common/model/*::listData()`：按一页出现的会员 id 一次查 `user` 表，
 * 名字昵称优先、否则用户名（`user_nick_name ?: user_name`），头像照 `mac_get_user_portrait()`（空则默认图，见 {@see LegacyUserPortrait}）。
 * 会员不存在（已删除、游客 0）名字为空串、头像为默认图。不逐行查库。
 */
final class AdminUserDisplay
{
    /**
     * @param array<int, int|string> $userIds
     *
     * @return array<int, array{name: string, portrait: string}> 覆盖传入的每个 id
     */
    public static function forUserIds(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        /** @var array<int, array{id: int|string, name: string, nick_name: string, portrait: string}> $rows */
        $rows = $ids === [] ? [] : Db::name('user')->whereIn('id', $ids)->field(['id', 'name', 'nick_name', 'portrait'])->select()->toArray();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $result = [];
        foreach ($userIds as $id) {
            $id          = (int) $id;
            $row         = $byId[$id] ?? null;
            $result[$id] = [
                'name'     => $row === null ? '' : ((string) $row['nick_name'] !== '' ? (string) $row['nick_name'] : (string) $row['name']),
                'portrait' => LegacyUserPortrait::of($row === null ? null : (string) $row['portrait']),
            ];
        }

        return $result;
    }

    /**
     * 给每一行加 `<prefix>name` 与（可选）`<prefix>portrait`，名字取 `$idKey` 列对应的会员。
     *
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    public static function attach(array $items, string $idKey, string $nameKey, ?string $portraitKey = null): array
    {
        $map = self::forUserIds(array_map(static fn (array $item): int => (int) ($item[$idKey] ?? 0), $items));
        foreach ($items as $i => $item) {
            $user                = $map[(int) ($item[$idKey] ?? 0)] ?? ['name' => '', 'portrait' => LegacyUserPortrait::of(null)];
            $items[$i][$nameKey] = $user['name'];
            if ($portraitKey !== null) {
                $items[$i][$portraitKey] = $user['portrait'];
            }
        }

        return $items;
    }
}
