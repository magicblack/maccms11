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
 * v10 `application/extra/maccms.php` 的 `template_cloud` 段 -> v11 `template_market` scope。
 *
 * v10 出厂 `maccms.php` 不含该段，`TemplateCloudService::__construct()`（`:36-47`）恒取缺省 `status=0 / catalog_url=… / cache_ttl=10800`，
 * 与 v11 出厂值相同，所以段缺失或某键缺失时该键不写。逐键照 v10 读法换算：
 * - `status`：v10 `isEnabled()` 是 `(int) status === 1`，所以 `"1"`/`1` → true，其余 → false；
 * - `catalog_url`：去首尾空白；不是 http(s) 绝对地址时 v10 拉取直接报 `url` 错误、v11 配置校验也不接受，写 warn 并跳过该键；
 * - `cache_ttl`：v10 用 `max(60, (int) cache_ttl)`，这里写同一个值；超过 v11 上限 604800 时钳到上限并写 warn（v10 无上限）。
 * 文件经 `PhpArrayFileReader` 的 token 白名单解析，不执行。幂等：重复执行写同一组值。写入经 `ConfigService::update()`。
 */
final class TemplateMarketConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    private const TTL_MAX = 604800;

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'template_market_config';
    }

    public function precheck(Report $report): void
    {
        $values = $this->plan($report);
        if ($values !== null && $values !== []) {
            $report->info($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 template_market ' . self::describe($values) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null || $values === []) {
            return;
        }

        $this->configService->update('template_market', $values);
        $report->info($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 template_market ' . self::describe($values));
    }

    /** @return array<string, bool|int|string>|null null 表示没有可读的源（已报告） */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无模板市场配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $cloud = $raw['template_cloud'] ?? null;
        if (!is_array($cloud)) {
            $report->info($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 template_cloud 段，保持出厂值（= v10 缺省）');

            return [];
        }

        $values = [];
        if (array_key_exists('status', $cloud)) {
            $values['enabled'] = is_scalar($cloud['status']) && (int) $cloud['status'] === 1;
        }
        if (array_key_exists('catalog_url', $cloud)) {
            $url = is_scalar($cloud['catalog_url']) ? trim((string) $cloud['catalog_url']) : '';
            if (preg_match('#\Ahttps?://#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false && strlen($url) <= 255) {
                $values['catalog_url'] = $url;
            } else {
                $report->warn($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_INVALID, self::CONFIG_FILE, 'catalog_url', "v10 catalog_url \"{$url}\" 不是合法的 http(s) 地址（v10 拉取同样失败），未写入，保持出厂值");
            }
        }
        if (array_key_exists('cache_ttl', $cloud)) {
            $ttl = max(60, is_scalar($cloud['cache_ttl']) ? (int) $cloud['cache_ttl'] : 0);
            if ($ttl > self::TTL_MAX) {
                $report->warn($this->name(), ReportCode::TEMPLATE_MARKET_CONFIG_INVALID, self::CONFIG_FILE, 'cache_ttl', "v10 cache_ttl {$ttl} 超过 v11 上限，已写 " . self::TTL_MAX);
                $ttl = self::TTL_MAX;
            }
            $values['cache_ttl'] = $ttl;
        }

        return $values;
    }

    /** @param array<string, bool|int|string> $values */
    private static function describe(array $values): string
    {
        return (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
