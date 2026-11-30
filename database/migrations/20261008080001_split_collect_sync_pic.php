<?php

declare(strict_types=1);

use app\common\util\CacheKey;
use think\facade\Db;
use think\migration\Migrator;

/**
 * ：`config` 表 `scope=collect` 的全站开关 `sync_pic` 拆成 v10 的按类型开关 `sync_pic_<类型>`
 * （v10 `collect.<类型>.pic`，见 `app\common\service\collect\CollectImageSyncPolicy`）。纯数据迁移，显式 `up()`/`down()`。
 *
 * `up()`：有 `sync_pic` 行时，把它的值写进六个新键里**还没有行的**那些（站长已经单独保存过的新键不覆盖），再删掉 `sync_pic` 行。
 * 没有旧行（新装、或已执行过）直接返回——重复执行不产生任何变化。
 *
 * `down()`：有 `sync_pic_vod` 行时用它的值还原 `sync_pic` 行，再删掉六个新键的行（旧代码只认 `sync_pic`；
 * 其它五类与影片不同的取值无法折算进一个开关，回滚丢弃——down 是应急路径）。同样没有行时直接返回。
 *
 * 两个方向写完都作废 `config` 缓存域（与后台保存同一口径）。
 */
final class SplitCollectSyncPic extends Migrator
{
    public const TYPES = ['vod', 'art', 'manga', 'actor', 'role', 'website'];

    public function up(): void
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('config')->where('scope', 'collect')->where('name', 'sync_pic')->find();
        if ($row === null) {
            return;
        }

        $value    = json_encode((bool) json_decode((string) $row['value'], true));
        $existing = Db::name('config')->where('scope', 'collect')->whereIn('name', $this->newKeys())->column('name');
        $now      = date('Y-m-d H:i:s');
        foreach (array_diff($this->newKeys(), $existing) as $name) {
            Db::name('config')->insert(['scope' => 'collect', 'name' => $name, 'value' => $value, 'updated_at' => $now]);
        }

        Db::name('config')->where('scope', 'collect')->where('name', 'sync_pic')->delete();
        app(CacheKey::class)->bumpDomain('config');
    }

    public function down(): void
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('config')->where('scope', 'collect')->where('name', 'sync_pic_vod')->find();
        if ($row === null) {
            return;
        }

        /** @var \think\db\Query $insertQuery */
        $insertQuery = Db::name('config');
        $insertQuery->duplicate(['value', 'updated_at'])->insert([
            'scope'      => 'collect',
            'name'       => 'sync_pic',
            'value'      => json_encode((bool) json_decode((string) $row['value'], true)),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        Db::name('config')->where('scope', 'collect')->whereIn('name', $this->newKeys())->delete();
        app(CacheKey::class)->bumpDomain('config');
    }

    /** @return list<string> */
    private function newKeys(): array
    {
        return array_map(static fn (string $type): string => 'sync_pic_' . $type, self::TYPES);
    }
}
