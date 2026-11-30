<?php

declare(strict_types=1);

namespace app\common\service\content;

use think\facade\Db;

/**
 * 译文表（`<table>_i18n`）的更新前快照/更新后还原。
 *
 *  起 `VodService`/`ActorService`/`WebsiteService`/`RoleService` 等 `update()`
 * 对未提交的 `i18n` 键已不再清空（只写本次出现的语言），但就算把读出来的译文
 * 原样带回去，写入时也会把机翻未校对的行改写成人工已校对。
 * 采集/接收入库只改它命中的几个字段，不该碰译文，所以更新前先快照、更新后原样还原
 * 。
 */
final class ContentI18nSnapshot
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function take(string $table, int $id): array
    {
        return Db::name($table . '_i18n')->where($table . '_id', $id)->select()->toArray();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public static function restore(string $table, int $id, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        Db::name($table . '_i18n')->where($table . '_id', $id)->delete();
        Db::name($table . '_i18n')->insertAll($rows);
    }
}
