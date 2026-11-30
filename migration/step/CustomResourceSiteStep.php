<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\collect\CollectService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * v10 自定义资源站 `application/extra/resource_sites_custom.php` → v11 `ext_provider`。
 *
 * v10 `admin/controller/ResourceHub.php:1171-1199` 的「添加自定义资源站」把每条
 * `{name,url,type,mid,desc}` 追加到独立文件 `application/extra/resource_sites_custom.php`
 * （读写见 `:210-231`）。v11 资源站中心的自定义分区来自 `ext_provider`
 * （`ResourceHubService::customSites()`），此前没有任何步骤读这个文件，站长加过的自定义站升级后消失。
 *
 * 本步骤：
 * - 每条写入一行 `ext_provider`：`code` 由 URL 的 md5 推导（稳定、`[A-Za-z0-9_-]`、≤32 字符），
 *   `type='api'`、`enabled=1`，`conf` 含 `url/mid/collect_type/appid/appkey/param/remark/pending_binding`；
 * - `collect_type` 照 v10 采集接口编号翻转（v10 1=xml/2=json → v11 `CollectSourceClient` 1=JSON/2=XML，
 *   同 {@see CollectStep}）；
 * - `remark` = v10 `desc`（资源站中心卡片备注来源，`ResourceHubService::enrich()` 读它）；
 * - `pending_binding` = `bind.php` 中前缀 `md5(url)_` 且值 > 0 的条目（去前缀），供该站在资源站中心
 *   「加入采集」时随新 `collect` 行带上（v10 会给没加进 `mac_collect` 的 URL 写绑定，见
 *   `ResourceHub.php:577-584`）。
 *
 * 幂等：同 URL（`conf.url`）已存在即跳过并 info，不覆盖站长的数据。账本以 `code` 为业务键登记本步
 * 写入的行；{@see self::down()} 删除账本登记且内容未被改动的行（改动过的保留并 warn）。v10 数据迁移
 * 框架没有步骤级 down CLI，本方法由测试/QA 直接调用，见  评论与计划「偏离表」。
 */
final class CustomResourceSiteStep implements Step
{
    private const CONFIG_FILE = 'application/extra/resource_sites_custom.php';
    private const BIND_FILE   = 'application/extra/bind.php';

    /** v11 `code` 列：`^[A-Za-z0-9_-]{1,32}$`，md5 十六进制加固定前缀在 32 内。 */
    private const CODE_PREFIX = 'v10c_';

    /** 参与内容哈希/改动判定的列（时间列不算，重跑/回退时不因时刻不同误判「改过」）。 */
    private const HASHED_KEYS = ['code', 'name', 'enabled', 'type', 'conf'];

    private ?string $root      = null;
    private bool $rootResolved = false;

    public function __construct(
        private readonly string $v10Root,
    ) {
    }

    public function name(): string
    {
        return 'custom_resource_site';
    }

    public function precheck(Report $report): void
    {
        $sites = $this->loadSites($report);
        if ($sites === null) {
            return;
        }

        foreach ($sites as $site) {
            $this->normalizeSite($site, $report);
        }
    }

    public function run(Report $report): void
    {
        $sites = $this->loadSites($report);
        if ($sites === null) {
            return;
        }

        $bind     = $this->loadBind($report);
        $existing = (new Ledger())->get($this->name());
        $hashes   = $existing['rows'] ?? [];

        Db::transaction(function () use ($sites, $bind, $report, &$hashes): void {
            foreach ($sites as $site) {
                $normalized = $this->normalizeSite($site, $report);
                if ($normalized === null) {
                    continue;
                }

                if ($this->existsByUrl($normalized['url'])) {
                    $report->info($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_EXISTS, self::CONFIG_FILE, $normalized['url'], "自定义资源站 {$normalized['url']} 已存在，跳过");

                    continue;
                }

                $attributes = $this->attributes($normalized, $bind);
                Db::name('ext_provider')->insert($attributes);
                $hashes[(string) $attributes['code']] = RowHash::compute($this->hashable($attributes));
            }

            (new Ledger())->markFinished($this->name(), $hashes);
        });
    }

    /**
     * 回退本步骤：删除账本登记、且内容仍与写入时一致的行；被站长改动的行保留并 warn。
     */
    public function down(Report $report): void
    {
        $ledger = (new Ledger())->get($this->name());
        if ($ledger === null || $ledger['rows'] === []) {
            return;
        }

        $kept = [];
        foreach ($ledger['rows'] as $code => $hash) {
            $row = Db::name('ext_provider')->where('code', (string) $code)->find();
            if ($row === null) {
                continue;
            }

            if (RowHash::compute($this->hashable($this->rowHashable($row))) !== (string) $hash) {
                $report->warn($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_MODIFIED, 'ext_provider', (int) $row['id'], "自定义资源站 {$code} 在 v11 已被修改，未删除");
                $kept[(string) $code] = (string) $hash;

                continue;
            }

            Db::name('ext_provider')->where('id', (int) $row['id'])->delete();
        }

        (new Ledger())->markFinished($this->name(), $kept);
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function loadSites(Report $report): ?array
    {
        $root = $this->root($report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_NONE, self::CONFIG_FILE, 0, 'v10 没有自定义资源站文件，本步骤无数据');

            return null;
        }

        try {
            return PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }
    }

    /**
     * @return array<string, int>
     */
    private function loadBind(Report $report): array
    {
        $root = $this->root($report);
        if ($root === null) {
            return [];
        }

        $path = $root . '/' . self::BIND_FILE;
        if (!is_file($path)) {
            return [];
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::BIND_FILE, 0, $e->getMessage());

            return [];
        }

        $bind = [];
        foreach ($raw as $key => $value) {
            $bind[(string) $key] = (int) $value;
        }

        return $bind;
    }

    private function root(Report $report): ?string
    {
        if (!$this->rootResolved) {
            $this->rootResolved = true;
            $this->root         = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        }

        return $this->root;
    }

    /**
     * 校验并归一一条自定义资源站；不合法返回 null 并 warn。
     *
     * @return array{name: string, url: string, type: int, mid: int, desc: string}|null
     */
    private function normalizeSite(mixed $site, Report $report): ?array
    {
        if (!is_array($site) || !is_string($site['name'] ?? null) || trim($site['name']) === '' || !is_string($site['url'] ?? null)) {
            $report->warn($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_INVALID, self::CONFIG_FILE, 0, '自定义资源站缺名称或地址，未迁入');

            return null;
        }

        $url = trim($site['url']);
        if ($url === '' || mb_strlen($url) > 255 || preg_match('#^https?://#i', $url) !== 1) {
            $report->warn($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_INVALID, self::CONFIG_FILE, $url, "自定义资源站 {$url} 的地址不是 http(s) 绝对地址，未迁入");

            return null;
        }

        $mid = (int) ($site['mid'] ?? 1);
        if (!in_array($mid, CollectService::ALLOWED_MID, true)) {
            $report->warn($this->name(), ReportCode::CUSTOM_RESOURCE_SITE_INVALID, self::CONFIG_FILE, $url, "自定义资源站 {$url} 的内容类型 mid={$mid} 不在 v11 支持范围，按 1（影片）迁入");
            $mid = 1;
        }

        return [
            'name' => mb_substr(trim($site['name']), 0, 80),
            'url'  => $url,
            'type' => (int) ($site['type'] ?? 2),
            'mid'  => $mid,
            'desc' => (string) ($site['desc'] ?? ''),
        ];
    }

    /**
     * @param array{name: string, url: string, type: int, mid: int, desc: string} $site
     * @param array<string, int>                                                  $bind
     *
     * @return array<string, int|string>
     */
    private function attributes(array $site, array $bind): array
    {
        $now = date('Y-m-d H:i:s');

        $collectType = in_array($site['type'], [1, 2], true) ? 3 - $site['type'] : 1;

        $prefix  = md5($site['url']) . '_';
        $pending = [];
        foreach ($bind as $key => $value) {
            if ($value <= 0 || !str_starts_with($key, $prefix)) {
                continue;
            }
            $pending[substr($key, strlen($prefix))] = $value;
        }
        ksort($pending, SORT_STRING);

        return [
            'code'    => self::CODE_PREFIX . substr(md5($site['url']), 0, 32 - strlen(self::CODE_PREFIX)),
            'name'    => $site['name'],
            'enabled' => 1,
            'type'    => 'api',
            'conf'    => (string) json_encode([
                'url'             => $site['url'],
                'mid'             => $site['mid'],
                'collect_type'    => $collectType,
                'appid'           => '',
                'appkey'          => '',
                'param'           => '',
                'remark'          => mb_substr($site['desc'], 0, 255),
                'pending_binding' => (object) $pending,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, int|string>
     */
    private function hashable(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(self::HASHED_KEYS));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function rowHashable(array $row): array
    {
        return [
            'code'    => (string) $row['code'],
            'name'    => (string) $row['name'],
            'enabled' => (int) $row['enabled'],
            'type'    => (string) $row['type'],
            'conf'    => (string) $row['conf'],
        ];
    }

    private function existsByUrl(string $url): bool
    {
        foreach (Db::name('ext_provider')->field(['id', 'conf'])->select()->toArray() as $row) {
            $conf = (array) json_decode((string) $row['conf'], true);
            if (($conf['url'] ?? null) === $url) {
                return true;
            }
        }

        return false;
    }
}
