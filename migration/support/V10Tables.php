<?php

declare(strict_types=1);

namespace migration\support;

use think\facade\Config;
use think\facade\Db;

/**
 * ：v10 可选表是否存在（表名不带前缀）。`mac_content_lang` 是 v10 2026-08-28 才加的，
 * 4056 发布包装出来的站点没有它，读取它的 `*_i18n` 步骤在表不存在时按无数据结束，不能整步失败。
 */
final class V10Tables
{
    public static function exists(string $table): bool
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');
        $rows       = $connection->query(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [(string) Config::get('database.connections.v10.prefix', 'mac_') . $table],
        );

        return $rows !== [];
    }
}
