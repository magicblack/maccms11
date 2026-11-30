<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `analytics` 段 -> v11 `analytics` scope：`track_region`与
 * `profile_window_days`。
 *
 * `profile_window_days`：v10 `Timming.php:339-343` 取 `intval()`，`<1` 时退回 30，所以这里同样 `intval()`、`<1` 写 30；缺键不写
 * （v11 出厂 30 = v10 出厂）。
 *
 * `track_region`：
 *
 * v10 `AnalyticsServerTracker::regionEnabled()`（`common/util/AnalyticsServerTracker.php:32-36`）只认字符串 `'1'`，
 * 其它任何值（`'0'`、缺失、乱值）都等于关，所以这里同样：`'1'` -> true，其余写 false。
 * 文件没有 `analytics` 段或没有该键时什么都不写（v11 出厂 false = v10 缺省 `'0'`）。文件经 `PhpArrayFileReader` 的
 * token 白名单解析，不执行。幂等：重复执行写同一个值（迁移语义就是以 v10 为准）。写入经 `ConfigService::update()`。
 *
 * `server_track`：v10 `AnalyticsServerTracker::isEnabled()` 同样只认 `'1'`；缺键不写（v11 出厂 false = v10 `'0'`）。
 *
 * 内容质量分，缺键都不写（v11 出厂值 = v10 出厂值）：
 * - `quality_weights`：v10 `Timming.php:242-244` 不是数组时用出厂权重，所以不是数组时不写；是数组时四项照 v10 `normalizeWeights()`
 *   的读法——缺项或非数字记 0、负数记 0，再四舍五入到两位小数（v11 配置的小数类型统一两位）；
 * - `quality_fresh_halflife_days`：v10 `floatval()`，`<=0` 在读取时按 30；这里负数记 0（读取方同样按 30），四舍五入到两位小数；
 * - 两者都钳到 v11 配置上限（权重每项 1000、半衰期 36500 天），超出 v11 校验范围的值写不进去；
 * - `quality_rank_enabled`：v10 `AiSearch::qualityRankEnabled()` 只认 `'1'`。
 */
final class AnalyticsTrackRegionConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'analytics_track_region';
    }

    /**
     * 本步骤读取并写入 v11 的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        return ['analytics.track_region', 'analytics.profile_window_days', 'analytics.server_track', 'analytics.quality_weights', 'analytics.quality_fresh_halflife_days', 'analytics.quality_rank_enabled'];
    }

    public function precheck(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan === null) {
            return;
        }
        if ($plan['track_region'] !== null) {
            $report->info($this->name(), ReportCode::ANALYTICS_TRACK_REGION_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 analytics.track_region = ' . ($plan['track_region'] ? 'true' : 'false') . '（precheck 不写库）');
        }
        if ($plan['profile_window_days'] !== null) {
            $report->info($this->name(), ReportCode::ANALYTICS_PROFILE_WINDOW_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 analytics.profile_window_days = ' . $plan['profile_window_days'] . '（precheck 不写库）');
        }
        if ($plan['server_track'] !== null) {
            $report->info($this->name(), ReportCode::ANALYTICS_SERVER_TRACK_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 analytics.server_track = ' . ($plan['server_track'] ? 'true' : 'false') . '（precheck 不写库）');
        }
        if ($plan['quality'] !== []) {
            $report->info($this->name(), ReportCode::ANALYTICS_QUALITY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 ' . self::describe($plan['quality']) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan === null) {
            return;
        }
        if ($plan['track_region'] !== null) {
            $this->configService->update('analytics', ['track_region' => $plan['track_region']]);
            $report->info($this->name(), ReportCode::ANALYTICS_TRACK_REGION_MIGRATED, self::CONFIG_FILE, 0, '已写入 analytics.track_region = ' . ($plan['track_region'] ? 'true' : 'false'));
        }
        if ($plan['profile_window_days'] !== null) {
            $this->configService->update('analytics', ['profile_window_days' => $plan['profile_window_days']]);
            $report->info($this->name(), ReportCode::ANALYTICS_PROFILE_WINDOW_MIGRATED, self::CONFIG_FILE, 0, '已写入 analytics.profile_window_days = ' . $plan['profile_window_days']);
        }
        if ($plan['server_track'] !== null) {
            $this->configService->update('analytics', ['server_track' => $plan['server_track']]);
            $report->info($this->name(), ReportCode::ANALYTICS_SERVER_TRACK_MIGRATED, self::CONFIG_FILE, 0, '已写入 analytics.server_track = ' . ($plan['server_track'] ? 'true' : 'false'));
        }
        if ($plan['quality'] !== []) {
            $this->configService->update('analytics', $plan['quality']);
            $report->info($this->name(), ReportCode::ANALYTICS_QUALITY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 ' . self::describe($plan['quality']));
        }
    }

    /** @param array<string, mixed> $values */
    private static function describe(array $values): string
    {
        $parts = [];
        foreach ($values as $key => $value) {
            $parts[] = 'analytics.' . $key . ' = ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return implode('，', $parts);
    }

    /**
     * @return array{track_region: bool|null, profile_window_days: int|null, server_track: bool|null, quality: array<string, mixed>}|null `null` = 整体无可迁（无站点根/无文件/文件不安全）
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::ANALYTICS_TRACK_REGION_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无地区统计开关可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $analytics = is_array($raw['analytics'] ?? null) ? $raw['analytics'] : [];
        $plan      = ['track_region' => null, 'profile_window_days' => null, 'server_track' => null, 'quality' => []];
        if (!array_key_exists('track_region', $analytics)) {
            $report->info($this->name(), ReportCode::ANALYTICS_TRACK_REGION_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 analytics.track_region，保持出厂值 false');
        } else {
            $plan['track_region'] = is_scalar($analytics['track_region']) && (string) $analytics['track_region'] === '1';
        }
        if (array_key_exists('server_track', $analytics)) {
            $plan['server_track'] = is_scalar($analytics['server_track']) && (string) $analytics['server_track'] === '1';
        }
        if (array_key_exists('profile_window_days', $analytics)) {
            $days                        = is_scalar($analytics['profile_window_days']) ? (int) $analytics['profile_window_days'] : 0;
            $plan['profile_window_days'] = $days < 1 ? 30 : $days;
        }
        if (is_array($analytics['quality_weights'] ?? null)) {
            $weights = [];
            foreach (['behavior', 'interact', 'complete', 'fresh'] as $key) {
                $value         = $analytics['quality_weights'][$key] ?? 0;
                $weights[$key] = is_numeric($value) ? round(min(1000.0, max(0.0, (float) $value)), 2) : 0.0;
            }
            $plan['quality']['quality_weights'] = $weights;
        }
        if (array_key_exists('quality_fresh_halflife_days', $analytics)) {
            $value                                          = $analytics['quality_fresh_halflife_days'];
            $plan['quality']['quality_fresh_halflife_days'] = is_numeric($value) ? round(min(36500.0, max(0.0, (float) $value)), 2) : 0.0;
        }
        if (array_key_exists('quality_rank_enabled', $analytics)) {
            $plan['quality']['quality_rank_enabled'] = is_scalar($analytics['quality_rank_enabled']) && (string) $analytics['quality_rank_enabled'] === '1';
        }

        return $plan;
    }
}
