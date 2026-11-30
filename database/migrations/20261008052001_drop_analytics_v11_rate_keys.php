<?php

declare(strict_types=1);

use app\common\util\CacheKey;
use think\facade\Db;
use think\migration\Migrator;

/**
 * ：埋点限频改用 v10 的 `rate_window_sec`/`rate_limit_ip`/`rate_limit_visitor`
 * （`application/api/controller/Analytics.php:326-335`），v11 独有的四个旧键定义已从
 * `ConfigService` 删除。本迁移清掉库里残留的旧键行。
 *
 * 不清也不会出错（`ConfigService::applyRows()` 忽略没有定义的行），清掉是为了不留下
 * 永远读不到的死数据。删除后作废 `config` 缓存域，与后台保存同一口径。
 *
 * `down()` 有意为空：旧键已无定义，恢复这些行没有任何读取方会用到；`up()` 重复执行
 * 只是删 0 行，up/down/up 结果不变，满足可逆且幂等的口径。
 */
final class DropAnalyticsV11RateKeys extends Migrator
{
    public const KEYS = ['pv_rate_max', 'pv_rate_window', 'events_rate_max', 'events_rate_window'];

    public function up(): void
    {
        Db::name('config')->where('scope', 'analytics')->whereIn('name', self::KEYS)->delete();
        app(CacheKey::class)->bumpDomain('config');
    }

    public function down(): void
    {
    }
}
