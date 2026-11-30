<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\audit\AdminAuditRecorder;
use app\common\util\AuditFieldMasker;
use app\common\util\AuditPayloadCrypto;
use app\common\util\IpTruncator;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10Tables;
use think\facade\Config;
use think\facade\Db;

/**
 * `mac_admin_audit_log` → `admin_audit`。
 *
 * 字段：`admin_id`、`admin_name→admin_username`、`audit_time→created_at`、`audit_ip` 按 v11 口径截断写 `ip_truncated`、
 * `audit_method→method`、`audit_route→action`、`audit_uri→uri`（查询串里的密钥参数打码，同新写入）、`audit_http_code→http_code`
 * （0 即 v10 没拿到状态码，写 NULL）、`success = http_code < 400`。
 *
 * 载荷：v10 写入时已按它自己的规则打码（`AdminAudit::sanitizePayload()`），但 v10 是黑名单、v11 是白名单，且库里可能有打码前的
 * 异常数据，所以一律再经 v11 `AuditFieldMasker` 打码（同一份站长追加片段），再按 v11 当前的加密开关写入（{@see AdminAuditRecorder::storedSummary()}）。
 * v10 开了加密的载荷（`MACENC1:` 前缀）先用 v10 的密钥解密：`app.admin_audit_crypto_secret`，为空时照 v10
 * `SensitiveDataCrypto::deriveKeyFromApp()` 用 `cache_flag` 与表前缀派生。解不开、或不是 JSON（v10 超过 16KB 截断后的载荷）的不迁载荷，
 * 行照迁、`request_summary` 为 NULL，报告汇总条数与前几个 id。
 *
 * **不用 `IdKeyedCopyStep`**：审计表是只追加的日志，迁移时 v11 往往已有自己的行（`admin:create`、`audit:prune` 都会写），
 * `audit:prune` 之后也会删掉迁入的旧行——按 id 保留 + 目标表守卫的口径在这里会把正常状态当成冲突。改为：新行自增 id，
 * 每个迁入的 `audit_id` 与写入同一个事务记进迁移账本（`migration_ledger`，step=admin_audit），重跑时跳过账本里已有的 id；
 * 已迁后被 prune 删掉的行不会被重新迁回来。
 */
final class AdminAuditStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** 报告里列出的「载荷未迁」样例 id 个数上限，余下只计数。 */
    private const SAMPLE_IDS = 20;

    private int $chunkSize = 500;

    /** @var array{key: ?string}|null v10 解密用的「密钥串」（交给 AuditPayloadCrypto::decrypt()，它取 sha256）；null = 尚未读取 */
    private ?array $v10Key = null;

    public function __construct(
        private readonly string $v10Root,
        private readonly AdminAuditRecorder $recorder,
    ) {
    }

    public function name(): string
    {
        return 'admin_audit';
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        $this->migrate($report, false);
    }

    public function run(Report $report): void
    {
        $this->migrate($report, true);
    }

    private function migrate(Report $report, bool $write): void
    {
        if (!V10Tables::exists('admin_audit_log')) {
            $report->info($this->name(), ReportCode::ADMIN_AUDIT_MIGRATED, 'mac_admin_audit_log', 0, 'v10 没有 mac_admin_audit_log 表，无审计日志可迁');

            return;
        }

        $ledger      = new Ledger();
        $extra       = $this->recorder->extraRedact();
        $migrated    = 0;
        $already     = 0;
        $dropped     = [];
        $droppedSeen = 0;
        $cursor      = 0;
        while (true) {
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $rows  = $query->name('admin_audit_log')->where('audit_id', '>', $cursor)->order('audit_id', 'asc')->limit($this->chunkSize)->select()->toArray();
            if ($rows === []) {
                break;
            }
            $cursor = (int) $rows[array_key_last($rows)]['audit_id'];
            $this->tickProgress(count($rows));

            $done  = $ledger->tableExists($this->name(), array_map(static fn (array $row): string => (string) $row['audit_id'], $rows));
            $items = [];
            foreach ($rows as $row) {
                $id = (string) $row['audit_id'];
                if ($done[$id] ?? false) {
                    ++$already;

                    continue;
                }
                [$attributes, $payloadDropped] = $this->transform($row, $extra, $report);
                if ($payloadDropped) {
                    ++$droppedSeen;
                    if (count($dropped) < self::SAMPLE_IDS) {
                        $dropped[] = (int) $id;
                    }
                }
                $items[$id] = $attributes;
            }
            $migrated += count($items);
            if (!$write || $items === []) {
                continue;
            }

            Db::transaction(function () use ($items, $ledger): void {
                $hashes = [];
                foreach ($items as $auditId => $attributes) {
                    Db::name('admin_audit')->insert($attributes);
                    $hashes[(string) $auditId] = RowHash::compute($attributes);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });
        }

        $verb = $write ? '已迁入' : '预检：将迁入';
        $report->info($this->name(), ReportCode::ADMIN_AUDIT_MIGRATED, 'mac_admin_audit_log', 0, "{$verb} {$migrated} 条审计日志；此前已迁入、本次跳过 {$already} 条");
        if ($droppedSeen > 0) {
            $report->warn($this->name(), ReportCode::ADMIN_AUDIT_PAYLOAD_DROPPED, 'mac_admin_audit_log', 0, "{$droppedSeen} 条的载荷无法解密或不是完整 JSON（v10 超过 16KB 会截断），行照迁、载荷不迁；audit_id 样例：" . implode(',', $dropped));
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $extra
     *
     * @return array{0: array<string, mixed>, 1: bool} [目标行, 载荷是否未迁]
     */
    private function transform(array $row, array $extra, Report $report): array
    {
        $httpCode            = (int) $row['audit_http_code'];
        $route               = mb_substr((string) $row['audit_route'], 0, 100);
        [$summary, $dropped] = $this->summary((string) ($row['audit_payload'] ?? ''), $extra, $report);

        return [[
            'admin_id'        => (int) $row['admin_id'],
            'admin_username'  => mb_substr((string) $row['admin_name'], 0, 60),
            'action'          => $route,
            'method'          => mb_substr(strtoupper((string) $row['audit_method']), 0, 10),
            'uri'             => mb_strcut(AuditFieldMasker::maskUri((string) $row['audit_uri'], $extra), 0, 2048),
            'http_code'       => $httpCode >= 100 && $httpCode <= 599 ? $httpCode : null,
            'target_mid'      => null,
            'target_rid'      => null,
            'target_resource' => null,
            'target_id'       => null,
            'request_summary' => $summary === null ? null : $this->recorder->storedSummary($summary),
            // v10 拿不到状态码时记 0：按「未知 = 成功」处理，同 v10 列表不把它标红。
            'success'      => $httpCode < 400 ? 1 : 0,
            'error_code'   => null,
            'ip_truncated' => IpTruncator::truncate((string) $row['audit_ip']),
            'ua_category'  => 'unknown',
            'created_at'   => Convert::unixToDatetime((int) $row['audit_time']) ?? '1970-01-01 00:00:00',
        ], $dropped];
    }

    /**
     * @param array<int, string> $extra
     *
     * @return array{0: ?array<int|string, mixed>, 1: bool} [打码后的载荷, 是否因解不开/不是 JSON 而未迁]
     */
    private function summary(string $stored, array $extra, Report $report): array
    {
        if ($stored === '') {
            return [null, false];
        }
        if (str_starts_with($stored, AuditPayloadCrypto::PREFIX)) {
            $key = $this->v10Key($report);
            if ($key === null) {
                return [null, true];
            }
            $plain = AuditPayloadCrypto::decrypt($stored, $key);
            if ($plain === null) {
                return [null, true];
            }
            $stored = $plain;
        }
        $decoded = json_decode($stored, true);
        if (!is_array($decoded)) {
            return [null, true];
        }

        return [AuditFieldMasker::mask($decoded, $extra), false];
    }

    /**
     * v10 解密密钥串：同 v10 `SensitiveDataCrypto::deriveKeyFromApp()`。只在遇到加密载荷时读一次 v10 配置。
     */
    private function v10Key(Report $report): ?string
    {
        if ($this->v10Key !== null) {
            return $this->v10Key['key'];
        }
        $this->v10Key = ['key' => null];

        $path = $this->v10Root === '' ? '' : rtrim($this->v10Root, '/') . '/' . self::CONFIG_FILE;
        if ($path === '' || !is_file($path)) {
            $report->warn($this->name(), ReportCode::ADMIN_AUDIT_PAYLOAD_DROPPED, self::CONFIG_FILE, 0, '读不到 v10 配置文件（未配置 --v10-root 或文件不存在），加密的审计载荷无法解密');

            return null;
        }
        try {
            $app = PhpArrayFileReader::read($path)['app'] ?? [];
        } catch (UnsafePhpArrayFileException $e) {
            $report->warn($this->name(), ReportCode::ADMIN_AUDIT_PAYLOAD_DROPPED, self::CONFIG_FILE, 0, 'v10 配置文件无法安全解析，加密的审计载荷无法解密：' . $e->getMessage());

            return null;
        }
        $app      = is_array($app) ? $app : [];
        $explicit = trim((string) ($app['admin_audit_crypto_secret'] ?? ''));
        $flag     = (string) ($app['cache_flag'] ?? 'mac');
        $prefix   = (string) Config::get('database.connections.v10.prefix', 'mac_');

        $this->v10Key = ['key' => $explicit !== '' ? $explicit : 'maccms.sensitive_crypto.v1|' . $flag . '|' . $prefix];

        return $this->v10Key['key'];
    }
}
