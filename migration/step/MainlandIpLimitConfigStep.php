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
 * v10 `application/extra/maccms.php` 的 `site.mainland_ip_limit` -> v11 `site.mainland_ip_limit`。
 *
 * v10 `check_ip_limit()` 只认 `"1"`（只允许大陆）与 `"2"`（不允许大陆），其它任何值（`"0"`、缺失、空串、乱值）都等于不限制，
 * 所以这里同样：`"1"` -> 1、`"2"` -> 2，其余写 0；键存在但不是 `0/1/2` 时写一条 warn。
 * 文件没有 `site` 段或没有该键时什么都不写（v11 出厂 0 = v10 缺省）。文件经 `PhpArrayFileReader` 的 token 白名单解析，不执行。
 * 幂等：重复执行写同一个值（迁移语义就是以 v10 为准）。写入经 `ConfigService::update()`。
 */
final class MainlandIpLimitConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /**
     * 本步骤读取并写入 v11 的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        return ['site.mainland_ip_limit'];
    }

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'site_mainland_ip_limit';
    }

    public function precheck(Report $report): void
    {
        $value = $this->plan($report);
        if ($value !== null) {
            $report->info($this->name(), ReportCode::MAINLAND_IP_LIMIT_MIGRATED, self::CONFIG_FILE, 0, "预检：将写入 site.mainland_ip_limit = {$value}（precheck 不写库）");
        }
    }

    public function run(Report $report): void
    {
        $value = $this->plan($report);
        if ($value === null) {
            return;
        }

        $this->configService->update('site', ['mainland_ip_limit' => $value]);
        $report->info($this->name(), ReportCode::MAINLAND_IP_LIMIT_MIGRATED, self::CONFIG_FILE, 0, "已写入 site.mainland_ip_limit = {$value}");
    }

    private function plan(Report $report): ?int
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::MAINLAND_IP_LIMIT_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无大陆 IP 限制配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $site = $raw['site'] ?? null;
        if (!is_array($site) || !array_key_exists('mainland_ip_limit', $site)) {
            $report->info($this->name(), ReportCode::MAINLAND_IP_LIMIT_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 site.mainland_ip_limit，保持出厂值 0');

            return null;
        }

        $original = is_scalar($site['mainland_ip_limit']) ? (string) $site['mainland_ip_limit'] : '';
        if (!in_array($original, ['0', '1', '2'], true)) {
            $report->warn($this->name(), ReportCode::MAINLAND_IP_LIMIT_INVALID, self::CONFIG_FILE, 'mainland_ip_limit', "v10 值 \"{$original}\" 不是 0/1/2，v10 按不限制处理，已写 0");
        }

        return match ($original) {
            '1'     => 1,
            '2'     => 2,
            default => 0,
        };
    }
}
