<?php

declare(strict_types=1);

namespace app\common\service\v10;

use think\facade\Db;

/**
 * 播放器 / 服务器组 / 下载器 `sort` 在 v10（降序，越大越靠前）与 v11（升序，越小越靠前）之间换算。
 *
 * 迁移（`migration\step\{Player,PlayServer,Downloader}Step`）用 `v11 = 基准 - v10`，基准是当次 v10 文件的
 * `max(sort)`，写在账本 `config(scope=migration, name=v10.<step>).value.sort_base`。后台导出 v10 格式与导入 v10 文件
 * 沿用同一个基准：迁移过的站点导出的 `sort` 就是 v10 原值，导出再导入回到原位置。站点没迁移过时基准取 65535
 * （列宽上限，保证任何 v10 值都换得出非负的 v11 值、导入的多条之间相对次序不变）。
 */
final class V10DictSort
{
    public const BASE_KEY = 'sort_base';

    public const DEFAULT_BASE = 65535;

    private const MAX = 65535;

    /**
     * @param string $step `player` / `play_server` / `downloader`（迁移步骤名 = 表名）
     */
    public static function base(string $step): int
    {
        $raw   = Db::name('config')->where('scope', 'migration')->where('name', 'v10.' . $step)->value('value');
        $value = is_string($raw) ? json_decode($raw, true) : $raw;
        $base  = is_array($value) ? ($value[self::BASE_KEY] ?? null) : null;

        return is_int($base) && $base >= 0 ? $base : self::DEFAULT_BASE;
    }

    public static function toV11(int $v10Sort, int $base): int
    {
        return max(0, min(self::MAX, $base - $v10Sort));
    }

    public static function toV10(int $v11Sort, int $base): int
    {
        return max(0, $base - $v11Sort);
    }
}
