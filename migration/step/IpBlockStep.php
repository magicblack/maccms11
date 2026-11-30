<?php

declare(strict_types=1);

namespace migration\step;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\security\IpBlockService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;
use Throwable;

/**
 * v10 `application/extra/blacks.php` 的 `black_ip_list` → `ip_block`。
 *
 * v10 的黑名单是永久的、站长整表维护、命中即整站 403（`application/common/behavior/IpBlock.php`）。v11 对应的是
 * `source=manual` 的**永久**封禁：`created_by=migration`、`reason=v10 黑名单迁移`。
 *
 * 逐项处理（`black_ip_list` 每项）：
 *
 * | 情形 | 处理 |
 * |---|---|
 * | trim 后重复 | 去重，只处理一次 |
 * | 带端口后缀（`1.2.3.4:80`） | v10 判定是 `in_array` 精确匹配，带端口的项永远不命中；不搬，进报告 `ip_block_port_suffix_skipped` |
 * | 不是合法的单个 IP（含 CIDR、非字符串、空串） | v10 同样不会命中；不搬，进报告 `ip_block_invalid_skipped` |
 * | 落在 `security.anomaly_ip_whitelist` 内（私网、回环） | `IpBlockService::create()` 拒绝（`ip_whitelisted`）；不搬，进报告 `ip_block_whitelisted_skipped` |
 * | 目标已有同一 `ip_or_cidr` 且 `created_by=migration` 的行 | 跳过（**无论生效还是已被站长解封**——站长解封后再跑迁移不应复活）；汇总 `ip_block_already_migrated` |
 *
 * 幂等：重复执行不新增行。写完调用 `IpBlockService::syncActiveFromDb()` 重建 Valkey；Valkey 不可达只记 warn
 * （行已落库，稍后手动跑 `security:ip-block-sync` 或等每小时的计划任务）。`black_keyword_list` 由 `SiteConfigStep` 迁到
 * `social.black_keywords`。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。没有逐块账本：每项独立写入、重跑即续，
 * 不存在「半个块」的状态。
 */
final class IpBlockStep implements Step
{
    public const CONFIG_FILE = 'application/extra/blacks.php';
    public const REASON      = 'v10 黑名单迁移';
    public const CREATED_BY  = 'migration';

    public function __construct(
        private readonly string $v10Root,
        private readonly IpBlockService $ipBlockService,
    ) {
    }

    public function name(): string
    {
        return 'ip_block';
    }

    public function precheck(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan === null) {
            return;
        }

        $report->info($this->name(), ReportCode::IP_BLOCK_MIGRATED, self::CONFIG_FILE, 0, '预检：将新写入永久封禁 ' . count($plan['write']) . ' 条（precheck 不写库）');
        $this->reportAlreadyMigrated($report, $plan['already']);
    }

    public function run(Report $report): void
    {
        $plan = $this->plan($report);
        if ($plan === null) {
            return;
        }

        $written = 0;
        foreach ($plan['write'] as $ip) {
            try {
                $this->ipBlockService->create($ip, self::REASON, 'manual', self::CREATED_BY, null, true);
                ++$written;
            } catch (ApiException $e) {
                // plan() 已按白名单过滤；这里兜底「过滤与 create() 判定之间配置被改」的极小窗口。
                if ($e->code() === ErrorCode::IpWhitelisted) {
                    $report->warn($this->name(), ReportCode::IP_BLOCK_WHITELISTED_SKIPPED, self::CONFIG_FILE, $ip, '落在 IP 白名单内，封禁被拒绝，未迁移');

                    continue;
                }

                throw $e;
            }
        }

        $report->info($this->name(), ReportCode::IP_BLOCK_MIGRATED, self::CONFIG_FILE, 0, "新写入永久封禁 {$written} 条");
        $this->reportAlreadyMigrated($report, $plan['already']);

        try {
            $this->ipBlockService->syncActiveFromDb();
        } catch (Throwable $e) {
            $report->warn($this->name(), ReportCode::IP_BLOCK_SYNC_FAILED, 'ip_block', 0, 'Valkey 同步失败，行已落库，请稍后手动执行 security:ip-block-sync：' . $e->getMessage());
        }
    }

    /**
     * @param array<int, string> $already
     */
    private function reportAlreadyMigrated(Report $report, array $already): void
    {
        if ($already !== []) {
            $report->info($this->name(), ReportCode::IP_BLOCK_ALREADY_MIGRATED, 'ip_block', 0, '目标已有同一 IP 的迁移条目（生效或已被解封），跳过 ' . count($already) . ' 条：' . implode(', ', $already));
        }
    }

    /**
     * 读文件并分类。返回 `null` 表示本步骤不能继续（根目录/文件不安全，已写报告）。
     *
     * @return array{write: array<int, string>, already: array<int, string>}|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $configPath = $root . '/' . self::CONFIG_FILE;
        if (!is_file($configPath)) {
            // 老版本 v10 没有这个文件：没有黑名单可迁，不是错误。
            $report->info($this->name(), ReportCode::IP_BLOCK_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 blacks.php，无黑名单可迁');

            return ['write' => [], 'already' => []];
        }

        try {
            $raw = PhpArrayFileReader::read($configPath);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $list = $raw['black_ip_list'] ?? [];
        if (!is_array($list)) {
            $list = [];
        }

        $seen    = [];
        $write   = [];
        $already = [];
        foreach ($list as $item) {
            $ip = is_string($item) ? trim($item) : '';

            if ($ip === '') {
                $report->warn($this->name(), ReportCode::IP_BLOCK_INVALID_SKIPPED, self::CONFIG_FILE, is_string($item) ? '' : gettype($item), '空串或非字符串项，未迁移');

                continue;
            }
            if (isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;

            if (preg_match('/^\d{1,3}(?:\.\d{1,3}){3}:\d{1,5}$/', $ip) === 1) {
                $report->warn($this->name(), ReportCode::IP_BLOCK_PORT_SUFFIX_SKIPPED, self::CONFIG_FILE, $ip, 'v10 判定是精确 IP 比较，带端口的项永远不命中，未迁移');

                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $report->warn($this->name(), ReportCode::IP_BLOCK_INVALID_SKIPPED, self::CONFIG_FILE, $ip, '不是合法的单个 IP 地址（v10 同样不会命中），未迁移');

                continue;
            }
            if ($this->ipBlockService->isWhitelisted($ip)) {
                $report->warn($this->name(), ReportCode::IP_BLOCK_WHITELISTED_SKIPPED, self::CONFIG_FILE, $ip, '落在 IP 白名单内（私网/回环等），封禁会被拒绝，未迁移');

                continue;
            }
            if (Db::name('ip_block')->where('ip_or_cidr', $ip)->where('created_by', self::CREATED_BY)->count() > 0) {
                $already[] = $ip;

                continue;
            }

            $write[] = $ip;
        }

        return ['write' => $write, 'already' => $already];
    }
}
