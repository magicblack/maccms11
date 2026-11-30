<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\SafeHttpClient;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `monitor` 段里六个访问风控日志键 → v11 `monitor` scope。
 *
 * | v10 键（`monitor` 段） | v11 键（`monitor` scope） | v10 保存/读取时的范围 |
 * |---|---|---|
 * | `user_access_log_enabled` | 同名（bool） | 只认 `'1'`（`UserAccessLog::enabled()`，缺省视为开） |
 * | `user_access_throttle_min` | 同名 | 0–1440（`throttleMin()`） |
 * | `retain_user_access_days` | 同名 | 1–365（`System.php:505-573`） |
 * | `user_access_anonymize_days` | 同名 | 0–365；`> 0` 且 `>= retain` 时钳成 `retain - 1`（`retain = 1` 时归 0） |
 * | `user_access_fail_ip_window` | 同名 | 60–86400（`failIpCapWindow()`） |
 * | `user_access_fail_ip_cap` | 同名 | 0–100000（`failIpCapMax()`） |
 *
 * 缺失的键用出厂值（v10 对缺失键本来就按这些值生效）；读到的值先按 v10 的范围钳制再写入，钳制过的键写一条 warn 报告。
 *
 *  另迁 `heartbeat_url`（外部心跳地址，同名键）：键存在时 trim（v10 保存时 trim）；空串照写；非空时过
 * `SafeHttpClient::assertNotObviouslyBlocked()`（与 v11 保存时同一套静态判定），不通过则不写该键并 warn
 * `monitor_heartbeat_url_skipped`（detail 只写 host，ping 地址里的 uuid 就是凭据，不进报告）。键缺失时不动。
 *
 * `monitor` 段的其它键不迁移（`docs/contracts/admin-monitor.md` 已逐键评估）。文件没有 `monitor` 段或 `blacks.php` 不存在时
 * 整个步骤什么都不写（v10 没有这些配置，v11 保持出厂值）。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。幂等：重复执行写入同一组值（注意：会覆盖站长在 v11
 * 里已手工改过的这六个键，迁移步骤的语义就是「以 v10 为准」）。写入经 `ConfigService::update()`（含跨字段校验与缓存失效）。
 */
final class UserAccessConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /**
     * v11 键 => [出厂值, 最小, 最大]；`user_access_log_enabled` 是 bool，单独处理。
     *
     * @var array<string, array{0: int, 1: int, 2: int}>
     */
    private const INT_KEYS = [
        'user_access_throttle_min'   => [10, 0, 1440],
        'retain_user_access_days'    => [90, 1, 365],
        'user_access_anonymize_days' => [30, 0, 365],
        'user_access_fail_ip_window' => [3600, 60, 86400],
        'user_access_fail_ip_cap'    => [200, 0, 100000],
    ];

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $safeHttpClient,
    ) {
    }

    public function name(): string
    {
        return 'monitor_user_access';
    }

    public function precheck(Report $report): void
    {
        $values = $this->plan($report);
        if ($values !== null) {
            $report->info($this->name(), ReportCode::USER_ACCESS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 monitor scope：' . self::describe($values) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null) {
            return;
        }

        $this->configService->update('monitor', $values);
        $report->info($this->name(), ReportCode::USER_ACCESS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 monitor scope：' . self::describe($values));
    }

    /**
     * 报告里展示写入的值；`heartbeat_url` 只显示 host（地址里的 uuid 就是凭据）。
     *
     * @param array<string, bool|int|string> $values
     */
    private static function describe(array $values): string
    {
        if (isset($values['heartbeat_url']) && $values['heartbeat_url'] !== '') {
            $values['heartbeat_url'] = 'host=' . (string) parse_url((string) $values['heartbeat_url'], PHP_URL_HOST);
        }

        return (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 读文件并算出要写入的六个键；`null` 表示本步骤什么都不写（已写报告）。
     *
     * @return array<string, bool|int|string>|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::USER_ACCESS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无访问风控日志配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $monitor = $raw['monitor'] ?? null;
        if (!is_array($monitor)) {
            $report->info($this->name(), ReportCode::USER_ACCESS_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 monitor 段，保持出厂值');

            return null;
        }

        // 总开关：只认 '1'，缺失视为开（v10 `enabled()`）。
        $values = ['user_access_log_enabled' => !array_key_exists('user_access_log_enabled', $monitor) || (string) $monitor['user_access_log_enabled'] === '1'];

        foreach (self::INT_KEYS as $key => [$default, $min, $max]) {
            if (!array_key_exists($key, $monitor) || !is_scalar($monitor[$key])) {
                $values[$key] = $default;

                continue;
            }

            $original = (int) $monitor[$key];
            $clamp    = max($min, min($max, $original));
            if ($clamp !== $original) {
                $report->warn($this->name(), ReportCode::USER_ACCESS_CONFIG_CLAMPED, self::CONFIG_FILE, $key, "v10 值 {$original} 超出 {$min}–{$max}，已钳制为 {$clamp}");
            }
            $values[$key] = $clamp;
        }

        // v10 保存时：anonymize > 0 且 >= retain -> 钳成 retain - 1（retain = 1 时归 0）。
        $retain    = (int) ($values['retain_user_access_days'] ?? 0);
        $anonymize = (int) ($values['user_access_anonymize_days'] ?? 0);
        if ($anonymize > 0 && $anonymize >= $retain) {
            $report->warn($this->name(), ReportCode::USER_ACCESS_CONFIG_CLAMPED, self::CONFIG_FILE, 'user_access_anonymize_days', "匿名化天数 {$anonymize} 不小于保留天数 {$retain}，已钳制为 " . ($retain - 1));
            $values['user_access_anonymize_days'] = $retain - 1;
        }

        if (array_key_exists('heartbeat_url', $monitor) && is_scalar($monitor['heartbeat_url'])) {
            $url = trim((string) $monitor['heartbeat_url']);
            try {
                if ($url !== '') {
                    $this->safeHttpClient->assertNotObviouslyBlocked($url);
                }
                $values['heartbeat_url'] = $url;
            } catch (BlockedUrlException) {
                $report->warn($this->name(), ReportCode::MONITOR_HEARTBEAT_URL_SKIPPED, self::CONFIG_FILE, 'heartbeat_url', 'v10 外部心跳地址（host=' . (string) parse_url($url, PHP_URL_HOST) . '）指向私网/回环/元数据地址或不是 http(s)，v11 不放行，未写入；请改成公网地址后在监控设置里重填');
            }
        }

        return $values;
    }
}
