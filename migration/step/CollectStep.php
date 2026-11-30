<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRuleLetters;
use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\support\PhpArrayFileReader;
use migration\support\PrecheckLookup;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * `mac_collect` → `collect`。保留 `collect_id`（v10 定时任务参数里的 `collect_id` 原值直接沿用，见 `CustomScheduleTaskStep`）。
 *
 * - `type`：v10 1=xml 2=json（`admin/view_new/collect/info.html:28`），v11 1=JSON 2=XML（`CollectSourceClient`），翻转。
 * - `filter_from`/`filter_year`：v10 逗号串 → v11 JSON 数组，按 v11 `CollectService` 的格式规则过滤，丢弃项记 warn。
 * - `binding`：v10 存在全站文件 `application/extra/bind.php`，键 `md5(collect_url) . '_' . 远端分类id`（`admin/controller/Collect.php:295`）；
 *   取本资源站前缀、值 > 0 的条目。
 * - `inrule`/`uprule`/`urlrole`：v10 全站一份（`maccms.php` 的 `collect.<类型>`），v11 每个资源站一份；按 `collect_mid` 取 v10 对应段。
 *   v10 没有该键时用 v11 新建资源站的默认值（同 `CollectService::defaultRule()`）。`urlrole` 只有影片用（`common/model/Collect.php:1030`）。
 */
final class CollectStep extends IdKeyedCopyStep
{
    private const CONFIG_FILE = 'application/extra/maccms.php';
    private const BIND_FILE   = 'application/extra/bind.php';
    private const CUSTOM_FILE = 'application/extra/resource_sites_custom.php';

    /** v11 mid => v10 `collect.<key>` 段名 */
    private const SECTIONS = [
        CollectIngestService::MID_VOD     => 'vod',
        CollectIngestService::MID_ART     => 'art',
        CollectIngestService::MID_ACTOR   => 'actor',
        CollectIngestService::MID_ROLE    => 'role',
        CollectIngestService::MID_WEBSITE => 'website',
        CollectIngestService::MID_MANGA   => 'manga',
    ];

    /**
     * 本步骤从 `maccms.php` 读取、写进各资源站规则的键里，没有别的步骤负责的那一个。
     * `inrule`/`uprule` 本步骤也读，但全站默认值由 `collect_rule_config` 写入，登记在那边。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        return ['collect.vod.urlrole'];
    }

    /** @var array<string, mixed> v10 `collect` 段 */
    private array $collectConfig = [];

    /** @var array<string, int> v10 bind.php */
    private array $bind = [];

    /** @var list<string> v10 自定义资源站 URL */
    private array $customSiteUrls = [];

    /** @var array<int, true> 目标库现有分类 id */
    private array $typeIds = [];

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'collect';
    }

    protected function sourceTable(): string
    {
        return 'collect';
    }

    protected function sourceIdColumn(): string
    {
        return 'collect_id';
    }

    protected function targetTable(): string
    {
        return 'collect';
    }

    protected function sourceCheck(Report $report): bool
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return false;
        }
        $config = $root . '/' . self::CONFIG_FILE;
        if (!is_file($config)) {
            $report->error($this->name(), ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, "v10 配置文件不存在：{$config}，本步骤已跳过");

            return false;
        }

        try {
            $source              = PhpArrayFileReader::read($config);
            $this->collectConfig = is_array($source['collect'] ?? null) ? $source['collect'] : [];
            $this->bind          = [];
            if (is_file($root . '/' . self::BIND_FILE)) {
                foreach (PhpArrayFileReader::read($root . '/' . self::BIND_FILE) as $key => $value) {
                    $this->bind[(string) $key] = (int) $value;
                }
            }
            $this->customSiteUrls = [];
            if (is_file($root . '/' . self::CUSTOM_FILE)) {
                foreach (PhpArrayFileReader::read($root . '/' . self::CUSTOM_FILE) as $site) {
                    if (is_array($site) && is_string($site['url'] ?? null) && trim($site['url']) !== '') {
                        $this->customSiteUrls[] = trim($site['url']);
                    }
                }
            }
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, 'v10', 0, $e->getMessage());

            return false;
        }

        return true;
    }

    protected function prepare(): void
    {
        $this->typeIds = array_fill_keys(array_map('intval', Db::name('type')->column('id')), true);
    }

    protected function preparePrecheck(): void
    {
        // ：预检时 type 步骤还没写库，取它会写入的分类。
        $this->typeIds = array_fill_keys(array_keys(PrecheckLookup::typeInfo()), true);
    }

    protected function transform(array $row, Report $report): array
    {
        $id  = (int) $row['collect_id'];
        $mid = (int) $row['collect_mid'];
        $url = (string) $row['collect_url'];

        $type = (int) $row['collect_type'];
        if ($type === 1 || $type === 2) {
            $type = 3 - $type;
        } else {
            $report->warn($this->name(), ReportCode::COLLECT_TYPE_UNKNOWN, 'mac_collect', $id, "collect_type={$type} 不是 1(xml)/2(json)，原样迁入");
        }

        $flags   = [];
        $dropped = [];
        foreach (self::splitList((string) $row['collect_filter_from']) as $flag) {
            if (preg_match('/^[A-Za-z0-9_-]{1,30}$/', $flag) === 1 && count($flags) < 50) {
                $flags[] = $flag;
            } else {
                $dropped[] = $flag;
            }
        }
        $years = [];
        foreach (self::splitList((string) $row['collect_filter_year']) as $year) {
            if (preg_match('/^\d{4}$/', $year) === 1 && (int) $year >= 1900 && (int) $year <= 2100) {
                $years[] = (int) $year;
            } else {
                $dropped[] = $year;
            }
        }
        if ($dropped !== []) {
            $report->warn($this->name(), ReportCode::COLLECT_FILTER_DROPPED, 'mac_collect', $id, '过滤条件中不合 v11 格式的项已丢弃：' . implode(',', $dropped));
        }

        $binding = [];
        $prefix  = md5($url) . '_';
        foreach ($this->bind as $key => $localId) {
            if ($localId <= 0 || !str_starts_with($key, $prefix)) {
                continue;
            }
            $remote           = substr($key, strlen($prefix));
            $binding[$remote] = $localId;
            if (!isset($this->typeIds[$localId])) {
                $report->warn($this->name(), ReportCode::COLLECT_BINDING_TYPE_MISSING, 'mac_collect', $id, "远端分类 {$remote} 绑定的本地分类 {$localId} 不存在，照写");
            }
        }
        ksort($binding, SORT_STRING);

        $section = self::SECTIONS[$mid] ?? null;
        $config  = $section !== null && is_array($this->collectConfig[$section] ?? null) ? $this->collectConfig[$section] : [];

        return [
            'id'           => $id,
            'name'         => mb_substr((string) $row['collect_name'], 0, 60),
            'url'          => $url,
            'type'         => $type,
            'mid'          => $mid,
            'appid'        => (string) $row['collect_appid'],
            'appkey'       => (string) $row['collect_appkey'],
            'param'        => (string) $row['collect_param'],
            'filter'       => (int) $row['collect_filter'],
            'filter_from'  => (string) json_encode($flags),
            'filter_year'  => (string) json_encode($years),
            'opt'          => (int) $row['collect_opt'],
            'sync_pic_opt' => (int) $row['collect_sync_pic_opt'],
            'binding'      => (string) json_encode((object) $binding, JSON_UNESCAPED_UNICODE),
            'inrule'       => (string) json_encode($this->rule($mid, 'inrule', $config, $id, $report)),
            'uprule'       => (string) json_encode($this->rule($mid, 'uprule', $config, $id, $report)),
            'urlrole'      => $mid === CollectIngestService::MID_VOD ? min(1, (int) ($config['urlrole'] ?? 0)) : 0,
        ];
    }

    public function run(Report $report): void
    {
        parent::run($report);
        $this->reportOrphanBindings($report);
    }

    /**
     * ：bind.php 里对不上 v10 采集站（mac_collect）与 v11 资源站
     * （自定义 ext_provider ∪ 目标 collect ∪ 源文件里的自定义资源站）的前缀，
     * 迁移后无处安放，收尾记一条 warn（前缀数与键数），不再静默丢弃。
     */
    private function reportOrphanBindings(Report $report): void
    {
        if ($this->bind === []) {
            return;
        }

        $landing = [];

        /** @var array<int, string> $collectUrls */
        $collectUrls = [];
        try {
            /** @var \think\db\Connection $connection */
            $connection  = Db::connect('v10');
            $collectUrls = $connection->newQuery()->name($this->sourceTable())->column('collect_url');
        } catch (\Throwable) {
            // 源库读不到时按「没有落点」判定，不影响 warn 产出。
        }
        foreach ($collectUrls as $url) {
            $landing[md5((string) $url)] = true;
        }
        foreach ($this->customSiteUrls as $url) {
            $landing[md5($url)] = true;
        }
        foreach ((array) Db::name($this->targetTable())->column('url') as $url) {
            $landing[md5((string) $url)] = true;
        }
        foreach (Db::name('ext_provider')->column('conf') as $conf) {
            $decoded = (array) json_decode((string) $conf, true);
            if (is_string($decoded['url'] ?? null) && $decoded['url'] !== '') {
                $landing[md5($decoded['url'])] = true;
            }
        }

        $orphanPrefixes = [];
        $orphanKeys     = 0;
        foreach (array_keys($this->bind) as $key) {
            $landed = false;
            foreach (array_keys($landing) as $prefix) {
                if (str_starts_with($key, $prefix . '_')) {
                    $landed = true;
                    break;
                }
            }
            if ($landed) {
                continue;
            }

            $sep                                                           = strpos($key, '_');
            $orphanPrefixes[$sep === false ? $key : substr($key, 0, $sep)] = true;
            ++$orphanKeys;
        }

        if ($orphanPrefixes === []) {
            return;
        }

        $report->warn(
            $this->name(),
            ReportCode::COLLECT_BINDING_ORPHAN_DROPPED,
            self::BIND_FILE,
            0,
            count($orphanPrefixes) . " 个前缀（共 {$orphanKeys} 个键）在 v10 采集站与 v11 资源站里都找不到落点，已忽略",
        );
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private function rule(int $mid, string $rule, array $config, int $id, Report $report): array
    {
        if (!array_key_exists($rule, $config) || !isset(self::SECTIONS[$mid])) {
            return $this->defaultRule($mid, $rule);
        }
        $allowed = $rule === 'inrule' ? CollectRuleLetters::inrule($mid) : CollectRuleLetters::uprule($mid);
        $split   = CollectRuleConfigStep::splitRules((string) $config[$rule], $allowed);
        if ($split['dropped'] !== []) {
            $report->warn($this->name(), ReportCode::COLLECT_RULE_LETTER_DROPPED, 'mac_collect', $id, "{$rule} 字母 [" . implode(',', $split['dropped']) . '] 不在 v11 字母表内，已丢弃');
        }

        return array_values($split['letters']);
    }

    /**
     * v11 新建资源站的默认规则（`CollectService::defaultRule()` 同一套）。
     *
     * @return list<string>
     */
    private function defaultRule(int $mid, string $rule): array
    {
        if (in_array($mid, [CollectIngestService::MID_ACTOR, CollectIngestService::MID_ROLE, CollectIngestService::MID_WEBSITE], true)) {
            if ($rule === 'inrule') {
                return ['a'];
            }

            return $mid === CollectIngestService::MID_WEBSITE ? [] : ['a', 'b', 'c'];
        }
        $type = match ($mid) {
            CollectIngestService::MID_ART   => 'art',
            CollectIngestService::MID_MANGA => 'manga',
            default                         => 'vod',
        };

        return array_values(array_map('strval', (array) $this->configService->get('provide')['ingest_' . $rule . '_' . $type]));
    }

    /** binding 恒为 JSON 对象（远端分类 id 可能恰好是 0、1… 连续整数，通用 JSON 归一会把它变成列表）。 */
    private static function normalizeBinding(mixed $value): string
    {
        $decoded = $value === null ? [] : json_decode((string) $value, true);
        $decoded = is_array($decoded) ? $decoded : [];
        ksort($decoded, SORT_STRING);

        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
    }

    /** @return list<string> */
    private static function splitList(string $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
    }

    protected function normalize(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'name'         => (string) $row['name'],
            'url'          => (string) $row['url'],
            'type'         => (int) $row['type'],
            'mid'          => (int) $row['mid'],
            'appid'        => (string) $row['appid'],
            'appkey'       => (string) $row['appkey'],
            'param'        => (string) $row['param'],
            'filter'       => (int) $row['filter'],
            'filter_from'  => self::normalizeJson($row['filter_from']),
            'filter_year'  => self::normalizeJson($row['filter_year']),
            'opt'          => (int) $row['opt'],
            'sync_pic_opt' => (int) $row['sync_pic_opt'],
            'binding'      => self::normalizeBinding($row['binding']),
            'inrule'       => self::normalizeJson($row['inrule']),
            'uprule'       => self::normalizeJson($row['uprule']),
            'urlrole'      => (int) $row['urlrole'],
        ];
    }
}
