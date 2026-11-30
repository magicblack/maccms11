<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\collect\CollectService;
use app\common\service\ConfigService;
use app\common\service\rss\RssFeedService;
use app\common\service\schedule\action\CustomScheduleActionInterface;
use app\common\service\schedule\BuiltinContentCheckTask;
use app\common\service\schedule\CustomScheduleActionRegistry;
use app\common\service\schedule\CustomScheduleNextRunCalculator;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\CollationKey;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

/** 迁移 v10 application/extra/timming.php 到 custom_schedule_task。 */
final class CustomScheduleTaskStep implements Step
{
    private const CONFIG_FILE = 'application/extra/timming.php';

    /** @var array<string, mixed> */
    private array $sourceMonitor = [];

    /** 预检不写库：`cjurl` 还没有资源站时用占位 id 通过参数校验。 */
    private bool $precheckMode = false;

    private const PRECHECK_PLACEHOLDER_COLLECT_ID = 2147483647;

    public function __construct(private readonly string $v10Root = '')
    {
    }

    /**
     * v10 资源站中心「加入定时任务」只写 `cjurl`、不建 `mac_collect` 行（`ResourceHub.php:907-972`），采集直接用 URL 跑。
     * v11 采集必须挂在资源站上：`cjurl` 在目标库没有资源站时照 v10 参数新建一条（名称取主机名、`mid`/`type` 取参数、
     * 绑定取 `bind.php` 里 `md5(url)_` 前缀的键），之后 {@see collectParam()} 就能按 URL 找到它。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function ensureCollectRows(array $rows, Report $report): void
    {
        foreach ($rows as $row) {
            [$file, $query] = self::fileAndQuery($row);
            if ($file !== 'collect') {
                continue;
            }
            parse_str($query, $raw);
            $url = $raw['cjurl'] ?? null;
            if (isset($raw['collect_id']) || !is_string($url) || $url === '' || Db::name('collect')->where('url', $url)->count() > 0) {
                continue;
            }
            $mid  = is_string($raw['mid'] ?? null) && ctype_digit($raw['mid']) ? (int) $raw['mid'] : 1;
            $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
            try {
                // v10 1=xml 2=json（出厂 2），v11 1=JSON 2=XML（同 `CollectStep`）。
                $created = app()->make(CollectService::class)->create([
                    'name' => mb_substr($host !== '' ? $host : $url, 0, 60), 'url' => $url, 'mid' => $mid,
                    'type' => ($raw['type'] ?? '2') === '1' ? 2 : 1,
                ]);
            } catch (ApiException) {
                // 建不出来（URL 或 mid 不合法）时留给 collectParam() 按「没有资源站」跳过并报告。
                continue;
            }
            $binding = $this->bindingFor($url);
            if ($binding !== []) {
                Db::name('collect')->where('id', $created['id'])->update(['binding' => json_encode((object) $binding, JSON_UNESCAPED_UNICODE)]);
            }
            $report->info($this->name(), ReportCode::CUSTOM_SCHEDULE_COLLECT_CREATED, self::CONFIG_FILE, (string) ($row['name'] ?? $row['id'] ?? ''), "cjurl={$url} 在目标库没有资源站，已新建 collect#{$created['id']}（绑定 " . count($binding) . ' 项）');
        }
    }

    /**
     * `bind.php` 里本 URL 的分类绑定（键 `md5(url)_<远端分类>`，值 > 0，同 `CollectStep`）。
     *
     * @return array<string, int>
     */
    private function bindingFor(string $url): array
    {
        $path = rtrim($this->v10Root !== '' ? $this->v10Root : (string) config('migration.v10_site_root'), '/') . '/application/extra/bind.php';
        if (!is_file($path)) {
            return [];
        }
        $prefix  = md5($url) . '_';
        $binding = [];
        foreach (PhpArrayFileReader::read($path) as $key => $localId) {
            if (is_string($key) && str_starts_with($key, $prefix) && (int) $localId > 0) {
                $binding[substr($key, strlen($prefix))] = (int) $localId;
            }
        }
        ksort($binding, SORT_STRING);

        return $binding;
    }

    /**
     * v10 `Timming.php:83-95` 兼容早期资源站中心写入的旧格式：`file` 为空用 `type`，`param` 为空且有 `url` 时取 url 的查询串。
     *
     * @param array<string, mixed> $row
     *
     * @return array{0: string, 1: string}
     */
    private static function fileAndQuery(array $row): array
    {
        $file  = (string) ($row['file'] ?? '');
        $file  = $file !== '' ? $file : (string) ($row['type'] ?? '');
        $query = (string) ($row['param'] ?? '');
        if ($query === '' && isset($row['url']) && (string) $row['url'] !== '') {
            $query = (string) (parse_url((string) $row['url'], PHP_URL_QUERY) ?? '');
        }

        return [$file, $query];
    }

    public function name(): string
    {
        return 'custom_schedule_task';
    }

    public function precheck(Report $report): void
    {
        $rows = $this->sourceRows($report);
        if ($rows !== null) {
            $this->precheckMode = true;
            try {
                $prepared = $this->transformRows($rows, $report, time());
            } finally {
                $this->precheckMode = false;
            }
            $this->guardTarget($prepared, $report);
        }
    }

    public function run(Report $report): void
    {
        $rows = $this->sourceRows($report);
        if ($rows === null) {
            return;
        }
        $this->ensureCollectRows($rows, $report);
        $prepared = $this->transformRows($rows, $report, time());
        if (!$this->guardTarget($prepared, $report)) {
            return;
        }
        Db::transaction(function () use ($prepared): void {
            $hashes = [];
            foreach ($prepared as $row) {
                $existing   = Db::name('custom_schedule_task')->where('name', $row['name'])->lock(true)->find();
                $attributes = self::attributesForHash($row['attributes']);
                if ($existing === null) {
                    Db::name('custom_schedule_task')->insert($row['attributes']);
                } elseif (RowHash::compute(self::attributesForHash($existing)) !== RowHash::compute($attributes)) {
                    Db::name('custom_schedule_task')->where('id', $existing['id'])->update($attributes);
                }
                $stored               = Db::name('custom_schedule_task')->where('name', $row['name'])->find();
                $hashes[$row['name']] = RowHash::compute(self::attributesForHash($stored));
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });
    }

    /** @param array<int, array{name: string, attributes: array<string, mixed>}> $prepared */
    private function guardTarget(array $prepared, Report $report): bool
    {
        // ：迁移播种、站长没动过的内置 content_check 是出厂数据，不算「目标表已有数据」；
        // 源里有同名任务时 run() 按名称覆盖成 v10 的状态与参数，没有时原样保留（同 v10 首跑登记）。
        $target = array_values(array_filter(
            Db::name('custom_schedule_task')->select()->toArray(),
            static fn (array $row): bool => !BuiltinContentCheckTask::isPristine($row),
        ));
        $keys = CollationKey::keysBatched(array_merge(array_column($target, 'name'), array_column($prepared, 'name')));
        $seen = [];
        foreach ($prepared as $row) {
            $key = $keys[$row['name']];
            if (isset($seen[$key])) {
                $report->error($this->name(), ReportCode::TARGET_CONFLICT, self::CONFIG_FILE, $row['name'], '任务名称在目标排序规则下冲突，整步拒绝');
                return false;
            }
            $seen[$key] = true;
        }
        $targetRows = array_map(static fn (array $row): array => [
            'id'         => (string) $row['name'],
            'key'        => $keys[(string) $row['name']],
            'attributes' => self::attributesForHash($row),
        ], $target);
        $incomingRows = array_map(static fn (array $row): array => [
            'id' => $row['name'], 'key' => $keys[$row['name']],
        ], $prepared);
        return (new TargetGuard())->check($report, $this->name(), 'custom_schedule_task', array_column($prepared, 'name'), $targetRows, $incomingRows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'name', 'description', 'action_type', 'param', 'schedule_type', 'interval_sec',
            'weeks', 'hours', 'status', 'created_by',
        ]));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{name: string, attributes: array<string, mixed>}>
     */
    public function transformRows(array $rows, Report $report, int $now): array
    {
        $result = [];
        usort($rows, static fn (array $first, array $second): int => strcmp((string) ($first['name'] ?? $first['id'] ?? ''), (string) ($second['name'] ?? $second['id'] ?? '')));
        foreach ($rows as $row) {
            foreach (['name', 'id', 'file', 'type', 'url', 'des', 'param', 'weeks', 'hours', 'status', 'runtime'] as $field) {
                if (isset($row[$field]) && !is_scalar($row[$field])) {
                    $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, 0, '源任务字段类型不合法，已跳过');
                    continue 2;
                }
            }
            $name           = trim((string) ($row['name'] ?? $row['id'] ?? ''));
            $description    = (string) ($row['des'] ?? '');
            [$file, $query] = self::fileAndQuery($row);
            if ($name === '' || mb_strlen($name) > 64 || mb_strlen($description) > 255) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, $name, '任务名称或描述超过目标字段长度，已跳过');
                continue;
            }
            $action = $this->actionType($file);
            if ($action === null) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_ACTION_UNSUPPORTED, self::CONFIG_FILE, $name, "file={$file} 在 v11 没有对应动作，已跳过");
                continue;
            }
            $param = $this->normalizeParam($action, $query, $report, $name);
            if (is_string($param)) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, $name, $param . '，已跳过');
                continue;
            }
            $weeks    = $this->csv((string) ($row['weeks'] ?? ''), 0, 6);
            $hours    = $this->csv((string) ($row['hours'] ?? ''), 0, 23);
            $interval = $row['interval'] ?? $row['interval_sec'] ?? null;
            if ($interval === '0' || $interval === 0) {
                $interval = null;
            }
            // v10 interval 没有下限（`intval($v['interval']) > 0` 即生效，）。
            if ($interval !== null && (!is_scalar($interval) || !ctype_digit((string) $interval) || (int) $interval < 1 || (int) $interval > 2592000)) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, $name, 'interval 不在 1~2592000 秒范围内，已跳过');
                continue;
            }
            if ($interval === null && ($weeks === [] || $hours === [])) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, $name, 'weeks/hours 为空，已跳过');
                continue;
            }
            // v10 interval 任务同样按星期过滤（`Timming.php:58-59`），v11 interval 型支持可选 weeks；
            // 空 weeks 在 v10 下永不执行，没有可迁的语义。
            if ($interval !== null && $weeks === []) {
                $report->warn($this->name(), ReportCode::CUSTOM_SCHEDULE_PARAM_INVALID, self::CONFIG_FILE, $name, 'interval 任务的 weeks 为空，v10 下永不执行，已跳过');
                continue;
            }
            $runtime  = (int) ($row['runtime'] ?? 0);
            $base     = $now;
            $hoursCsv = implode(',', array_map(static fn (int $hour): string => sprintf('%02d', $hour), $hours));
            $weeksCsv = implode(',', $weeks);
            // interval 型：全周等于不过滤，存 null（与 #767 之前迁入的行一致）；部分星期原样存。
            $intervalWeeks = $weeks === [0, 1, 2, 3, 4, 5, 6] ? null : $weeksCsv;
            $attributes    = [
                'name'          => $name, 'description' => $description,
                'action_type'   => $action, 'param' => json_encode($param, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'schedule_type' => $interval                     === null ? 'weekly_hourly' : 'interval', 'interval_sec' => $interval === null ? null : (int) $interval,
                'weeks'         => $interval                     === null ? $weeksCsv : $intervalWeeks, 'hours' => $interval === null ? $hoursCsv : null,
                'status'        => ((int) ($row['status'] ?? 0)) === 1 ? 1 : 0,
                'last_run_at'   => $runtime > 0 ? date('Y-m-d H:i:s', $runtime) : null,
                'last_status'   => null, 'last_error' => null,
                'next_run_at'   => $runtime <= 0 ? date('Y-m-d H:i:s', $now) : CustomScheduleNextRunCalculator::next(['schedule_type' => $interval === null ? 'weekly_hourly' : 'interval', 'interval_sec' => $interval, 'weeks' => $weeksCsv, 'hours' => $hoursCsv], $base),
                'created_by'    => 0, 'created_at' => date('Y-m-d H:i:s', $now), 'updated_at' => date('Y-m-d H:i:s', $now),
            ];
            $result[] = ['name' => $name, 'attributes' => $attributes];
        }
        return $result;
    }

    /** @return array<int, array<string, mixed>>|null */
    private function sourceRows(Report $report): ?array
    {
        $this->sourceMonitor = [];
        $root                = $this->v10Root !== '' ? $this->v10Root : (string) config('migration.v10_site_root');
        $path                = rtrim($root, '/') . '/' . self::CONFIG_FILE;
        if ($root === '' || !is_file($path)) {
            $report->warn($this->name(), ReportCode::V10_SITE_ROOT_MISSING, self::CONFIG_FILE, 0, 'v10 timming.php 不存在，步骤跳过');
            return null;
        }
        try {
            $raw        = PhpArrayFileReader::read($path);
            $configPath = rtrim($root, '/') . '/application/extra/maccms.php';
            if (is_file($configPath)) {
                $config              = PhpArrayFileReader::read($configPath);
                $this->sourceMonitor = is_array($config['monitor'] ?? null) ? $config['monitor'] : [];
            }
        } catch (\Throwable $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());
            return null;
        }
        return array_values(array_filter($raw, 'is_array'));
    }

    private function actionType(string $file): ?string
    {
        return [
            'collect'       => 'collect_run', 'make' => 'page_cache_prewarm', 'cj' => 'cj_run', 'cache' => 'cache_purge', 'urlsend' => 'seo_push_batch',
            'extsync'       => 'ext_sync_run', 'vodpublish' => 'vod_publish_due', 'analytics' => 'analytics_rollup', 'notify' => 'notify_vip_expiring',
            'pushbroadcast' => 'push_broadcast_dispatch', 'user_access_purge' => 'user_access_purge',
            // ：只能手改 timming.php 的三种（v10 `Timming.php:179-381`），v11 已有同名动作。
            'annotate' => 'ai_annotate', 'content_quality' => 'content_quality_rebuild', 'user_profile' => 'user_profile_calc',
            // ：v10 内置任务（`Timming.php:146`，首跑时登记进 timming.php）。
            'content_check' => 'content_check',
        ][$file] ?? null;
    }

    /**
     * @return array<string, mixed>|string 规范参数；无法承接时返回写进报告的原因
     */
    private function normalizeParam(string $action, string $query, Report $report, string $taskName): array|string
    {
        parse_str($query, $raw);
        foreach ($raw as $key => $value) {
            if (!is_string($value)) {
                return "参数 {$key} 不是字符串";
            }
        }
        /** @var array<string, string> $raw */
        // cache_purge：v10 `Timming::cache()` 不读参数，直接调后台 clear()，一律映射成与后台「清除缓存」相同的 full。
        // content_check：照 v10 `Timming::autoDisableParam()`，只有显式 auto_disable=0 才关闭自动停用。
        $mapped = match ($action) {
            'collect_run'             => $this->collectParam($raw, $report, $taskName),
            'ai_annotate'             => $this->annotateParam($raw),
            'content_quality_rebuild' => $this->contentQualityParam($raw),
            'user_profile_calc'       => [],
            'page_cache_prewarm'      => $this->makeParam($raw),
            // ：v10 `Timming::cj()` 的参数只有 `id=N`，调 `Cj::col_all()` 连跑三步 → `stage=all`。
            'cj_run'                  => ['node_id' => $raw['node_id'] ?? $raw['id'] ?? null, 'stage' => $raw['stage'] ?? 'all'],
            'seo_push_batch'          => $this->seoParam($raw),
            'cache_purge'             => ['mode' => 'full'],
            'analytics_rollup'        => isset($raw['date']) && $raw['date'] !== '' ? ['mode' => $raw['mode'] ?? 'hour', 'at' => $raw['date']] : ['mode' => $raw['mode'] ?? 'hour'],
            'notify_vip_expiring'     => ['days' => $raw['days'] ?? 3],
            'vod_publish_due'         => ['limit' => $raw['limit'] ?? 200],
            'push_broadcast_dispatch' => array_intersect_key($raw, array_flip(['batch', 'max'])),
            'ext_sync_run'            => $this->extSyncParam($raw),
            'user_access_purge'       => $this->userAccessParam($raw),
            'content_check'           => ['auto_disable' => ($raw['auto_disable'] ?? '') === '0' ? 0 : 1],
            default                   => null,
        };
        if (is_string($mapped)) {
            return $mapped;
        }
        if ($mapped === null) {
            return "参数 {$query} 无法换算为 {$action} 的参数";
        }
        $entry = CustomScheduleActionRegistry::get($action);
        /** @var CustomScheduleActionInterface $handler */
        $handler = app()->make($entry['handler']);
        try {
            return $handler->assertParam($mapped);
        } catch (ApiException $exception) {
            return $this->rejectedParamReason($handler, $action, $mapped);
        }
    }

    /**
     * 逐个去掉一个键再校验：去掉后能通过的那个键就是不被接受的参数；定位不到时写出整份换算后的参数。
     *
     * @param array<string, mixed> $mapped
     */
    private function rejectedParamReason(CustomScheduleActionInterface $handler, string $action, array $mapped): string
    {
        foreach ($mapped as $key => $value) {
            $rest = $mapped;
            unset($rest[$key]);
            try {
                $handler->assertParam($rest);
            } catch (ApiException $exception) {
                continue;
            }
            $shown = is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return "参数 {$key}={$shown} 不被 {$action} 接受";
        }
        $pairs = [];
        foreach ($mapped as $key => $value) {
            $pairs[] = $key . '=' . (is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return '参数 ' . implode('&', $pairs) . " 不被 {$action} 接受";
    }

    /**
     * v10 `annotate`（`Timming.php:179-208`）：`mid` 非 1/2 一律按 1；`limit` 夹在 1..batch_size；一次生成标签、简介、分类三项
     * （`ContentAnnotator::annotate()` 的 `ai_tags`/`ai_summary`/`ai_type_id`，v11 对应 `tag`/`summary`/`type_id`）。
     * `limit` 不小于当前 `batch_size` 时不写：v11 `assertParam()` 拒收超界值，不写时执行取 `batch_size`，与 v10 夹紧结果相同。
     *
     * @param array<string, string> $raw
     * @return array<string, mixed>
     */
    private function annotateParam(array $raw): array
    {
        $mid    = (int) ($raw['mid'] ?? 1);
        $mapped = ['mid' => in_array($mid, [1, 2], true) ? $mid : 1];
        if (isset($raw['limit'])) {
            $limit = max(1, (int) $raw['limit']);
            if ($limit < (int) app(ConfigService::class)->get('ai_content')['batch_size']) {
                $mapped['limit'] = $limit;
            }
        }
        $mapped['types'] = ['tag', 'summary', 'type_id'];
        return $mapped;
    }

    /**
     * v10 `content_quality`（`Timming.php:225-325`）：`mid` 非 1/2 按 1；`limit` 缺省或 `<1` 按 200。`days`（统计窗口）在 v11 动作里没有
     * 对应参数（见 `ContentQualityRebuildAction` 类文档），不迁。`limit` 超过 v11 上限时夹到上限。
     *
     * @param array<string, string> $raw
     * @return array<string, int>
     */
    private function contentQualityParam(array $raw): array
    {
        $mid   = (int) ($raw['mid'] ?? 1);
        $limit = (int) ($raw['limit'] ?? 200);
        return ['mid' => in_array($mid, [1, 2], true) ? $mid : 1, 'limit' => $limit < 1 ? 200 : min($limit, 1000000)];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function userAccessParam(array $raw): array
    {
        $retain    = max(1, min(365, (int) ($this->sourceMonitor['retain_user_access_days'] ?? 90)));
        $anonymize = max(0, min(365, (int) ($this->sourceMonitor['user_access_anonymize_days'] ?? 30)));
        if ($anonymize >= $retain) {
            $anonymize = $retain - 1;
        }
        return ['retain_days' => $retain, 'anonymize_days' => $anonymize, 'max' => $raw['max'] ?? 5000];
    }

    /**
     * v10 `Timming::extsync()` 只读 `provider`（trim，缺省 '' = 全部数据源，`application/api/controller/Timming.php:158-168`），
     * 其它参数一律不读——照 v10 迁成 `{provider}`，不依赖 `ext_sync_job` 预先有数据（升级时该表为空，）。
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function extSyncParam(array $raw): array
    {
        return ['provider' => trim((string) ($raw['provider'] ?? ''))];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|string 规范参数；资源站定位不到时返回原因
     */
    private function collectParam(array $raw, Report $report, string $taskName): array|string
    {
        $collectId = $raw['collect_id'] ?? null;
        if ($collectId === null) {
            if (!isset($raw['cjurl']) || !is_string($raw['cjurl'])) {
                return '缺少 collect_id 与 cjurl';
            }
            $ids = array_map('intval', Db::name('collect')->where('url', $raw['cjurl'])->order('id', 'asc')->column('id'));
            if ($ids === [] && $this->precheckMode) {
                // 预检不写库；正式迁移时 ensureCollectRows() 会先建好资源站。
                $report->info($this->name(), ReportCode::CUSTOM_SCHEDULE_COLLECT_CREATED, self::CONFIG_FILE, $taskName, 'cjurl=' . $raw['cjurl'] . ' 在目标库没有资源站，迁移时将新建');
                $ids = [self::PRECHECK_PLACEHOLDER_COLLECT_ID];
            }
            if ($ids === []) {
                return 'cjurl=' . $raw['cjurl'] . ' 在目标库没有资源站且无法按其参数新建';
            }
            if (count($ids) > 1) {
                $report->info($this->name(), ReportCode::CUSTOM_SCHEDULE_COLLECT_AMBIGUOUS, self::CONFIG_FILE, $taskName, 'cjurl=' . $raw['cjurl'] . ' 在目标库对应 ' . count($ids) . " 条资源站，取 id 最小的 collect#{$ids[0]}");
            }
            $collectId = $ids[0];
        }
        $ac = ['cj' => 'all', 'cjall' => 'all', 'cjday' => 'hours', 'cjids' => 'ids'][$raw['ac'] ?? ''] ?? ($raw['ac'] ?? 'all');
        // v10 把 `h` 原样转给远端（只取最近 h 小时），与 ac 是 cj 还是 cjday 无关；`ac=cj&h=N` 是资源站中心「加入定时任务」的写法。
        if (($raw['ac'] ?? '') === 'cj' && ($raw['h'] ?? '') !== '') {
            $ac = 'hours';
        }
        $mapped = ['collect_id' => $collectId, 'ac' => $ac, 'start_page' => $raw['pg'] ?? $raw['page'] ?? 1];
        if ($ac === 'hours') {
            $mapped['h'] = isset($raw['h']) && $raw['h'] !== '' ? $raw['h'] : ($raw['rday'] ?? 24);
        }
        if ($ac === 'ids') {
            $mapped['ids'] = is_array($raw['ids'] ?? null) ? $raw['ids'] : explode(',', (string) ($raw['ids'] ?? ''));
        }
        // ：v10 原样转给远端的 t/wd 与按次覆盖的入库设置；空值（资源站中心写的 `t=&wd=`）不迁。
        foreach (['t', 'wd', 'opt', 'filter', 'sync_pic_opt'] as $key) {
            if (isset($raw[$key]) && $raw[$key] !== '') {
                $mapped[$key] = $raw[$key];
            }
        }
        if (isset($raw['filter_from']) && $raw['filter_from'] !== '') {
            $mapped['filter_from'] = array_values(array_filter(array_map('trim', explode(',', (string) $raw['filter_from'])), static fn (string $flag): bool => $flag !== ''));
        }
        return $mapped;
    }

    /**
     * v10 `make`（`application/admin/controller/Make.php`）→ `page_cache_prewarm`：
     * - `ac2=day` → `today`；`ac2=wap`（手机模板）→ `devices=[pc,wap]`；`rss` 的 `ac2` 是变体，不是 day/wap；
     * - `type` 给了分类时照 v10 `type()` 忽略 `ac2=day`；没给分类且 `ac2=day` 取今日更新的分类；
     * - `info`/`plot_info` 带 `vodtype/arttype` → `category_ids`（可与 `today` 同用）；`info` 带 `ids` → `type_ids`（v10 同时带 `ac2=day`
     *   时还会再按时间过滤，v11 两者互斥，以显式 id 为准）；
     * - `info`/`actor_info`/`role_info` 的 `ac2=nomake` → `unmade`；`info` 按分类且 `jump=1` → `then_types`；
     * - `rss` 的 `ac2` 不是合法变体时 v10 直接报参数错误、什么也不生成，这里按 `index` 迁入（计划偏离表，类别 3）；
     * - `label` 照 v10 去掉扩展名，为空时 v10 报参数错误 → 跳过。
     *
     * @param array<string, string> $raw
     * @return array<string, mixed>|string|null 规范参数；字符串为跳过原因；null 为 `ac` 不认识
     */
    private function makeParam(array $raw): array|string|null
    {
        $ac  = (string) ($raw['ac'] ?? '');
        $ac2 = (string) ($raw['ac2'] ?? '');
        if ($ac === 'rss') {
            return ['page_types' => ['rss'], 'force_refresh' => false, 'rss_variants' => [in_array($ac2, RssFeedService::VARIANTS, true) ? $ac2 : 'index']];
        }
        // ：`ac2=nomake`（未生成）只有 info/actor_info/role_info 认（v10 `Make.php:694,1103,1263`）。
        $unmade = $ac2 === 'nomake' && in_array($ac, ['info', 'actor_info', 'role_info'], true);
        if ($ac2 !== '' && $ac2 !== 'day' && $ac2 !== 'wap' && !$unmade) {
            return "参数 ac2={$ac2} 不是 day/wap" . ($ac2 === 'nomake' ? "（ac={$ac} 没有未生成选项）" : '');
        }
        $today  = $ac2                === 'day';
        $isArt  = ($raw['tab'] ?? '') === 'art' || ($raw['mid'] ?? '1') === '2';
        $byType = (string) ($isArt ? ($raw['arttype'] ?? '') : ($raw['vodtype'] ?? ''));
        $csv    = static fn (string $value): array => array_values(array_filter(explode(',', $value), static fn (string $v): bool => $v !== ''));

        $single = ['index' => 'home', 'map' => 'map', 'plot_index' => 'plot_index', 'topic_index' => 'topic_index', 'actor_index' => 'actor_index', 'role_index' => 'role_index'][$ac] ?? null;
        if ($single !== null) {
            $mapped = ['page_types' => [$single], 'force_refresh' => false];
        } elseif ($ac === 'label') {
            $labels = array_values(array_unique(array_map(static fn (string $v): string => explode('.', $v)[0], $csv((string) ($raw['label'] ?? '')))));
            if ($labels === []) {
                return 'ac=label 缺少 label 参数';
            }
            $mapped = ['page_types' => ['label'], 'force_refresh' => false, 'labels' => $labels];
        } elseif ($ac === 'type') {
            $mapped = ['page_types' => ['type'], 'force_refresh' => false];
            if ($byType !== '') {
                $mapped['type_ids'] = $csv($byType);
            } elseif ($today) {
                $mapped['today'] = true;
            } else {
                return 'ac=type 缺少 vodtype/arttype';
            }
        } elseif ($ac === 'info' || $ac === 'plot_info') {
            $pageType = $ac === 'plot_info' ? 'plot' : ($isArt ? 'art' : 'vod');
            $mapped   = ['page_types' => [$pageType], 'force_refresh' => false];
            $ids      = (string) ($raw['ids'] ?? '');
            if ($ac === 'info' && $ids !== '') {
                $mapped['type_ids'] = $csv($ids);
            } else {
                if ($byType !== '') {
                    $mapped['category_ids'] = array_map('intval', $csv($byType));
                }
                if ($today) {
                    $mapped['today'] = true;
                }
                if ($unmade) {
                    $mapped['unmade'] = true;
                }
                if ($ac === 'info' && !isset($mapped['category_ids']) && !$today && !$unmade) {
                    return 'ac=info 缺少 ids/vodtype/arttype/ac2=day/ac2=nomake';
                }
                // ：v10 `jump=1` 按分类生成完接着生成这些分类页。
                if ($ac === 'info' && isset($mapped['category_ids']) && ($raw['jump'] ?? '') === '1') {
                    $mapped['then_types'] = true;
                }
            }
        } else {
            $pageType = ['topic_info' => 'topic', 'actor_info' => 'actor', 'role_info' => 'role'][$ac] ?? null;
            if ($pageType === null) {
                return null;
            }
            $mapped = ['page_types' => [$pageType], 'force_refresh' => false];
            $ids    = (string) ($raw[$pageType] ?? '');
            if ($ids !== '') {
                $mapped['type_ids'] = $csv($ids);
            } elseif ($today) {
                $mapped['today'] = true;
            } elseif ($unmade) {
                $mapped['unmade'] = true;
            } else {
                return "ac={$ac} 缺少 {$pageType}";
            }
        }
        if ($ac2 === 'wap') {
            $mapped['devices'] = ['pc', 'wap'];
        }
        return $mapped;
    }

    /**
     * v10 `urlsend`（`application/admin/controller/Urlsend.php:42-80`）→ `seo_push_batch`：`ac2=today` 按更新时间、再加 `range=1` 按添加时间
     * （`scope=today_added`，）；`ids` 逗号串 → `ids`（与 `scope` 同时成立）。
     *
     * @param array<string, string> $raw
     * @return array<string, mixed>
     */
    private function seoParam(array $raw): array
    {
        $scope = 'all';
        if (($raw['ac2'] ?? '') === 'today') {
            $scope = ($raw['range'] ?? '') === '1' ? 'today_added' : 'today';
        }
        $mapped = [
            'endpoint' => $raw['endpoint'] ?? $raw['ac'] ?? '',
            'module'   => $raw['module']   ?? ([1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'][$raw['mid'] ?? 1] ?? ''),
            'scope'    => $raw['scope']    ?? $scope,
            'limit'    => $raw['limit']    ?? 50, 'page' => $raw['page'] ?? 1,
            // ：v10 定时任务推完一页递归下一页，直到最后一页。
            'all_pages' => true,
        ];
        $ids = array_values(array_filter(explode(',', (string) ($raw['ids'] ?? '')), static fn (string $v): bool => $v !== ''));
        if ($ids !== []) {
            $mapped['ids'] = array_map('intval', $ids);
        }
        return $mapped;
    }

    /** @return array<int, int> */
    private function csv(string $value, int $min, int $max): array
    {
        $values = [];
        foreach (explode(',', $value) as $part) {
            if ($part === '' || !ctype_digit($part)) {
                continue;
            }
            $number = (int) $part;
            if ($number >= $min && $number <= $max) {
                $values[$number] = true;
            }
        }
        $result = array_keys($values);
        sort($result);
        return $result;
    }
}
