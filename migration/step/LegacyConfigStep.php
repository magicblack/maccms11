<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use app\common\util\LegacyDataFilterParser;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\JsonColumn;
use migration\support\Ledger;
use migration\support\MaccmsKeyRegistry;
use migration\support\PhpArrayFieldReader;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\TargetGuard;
use migration\support\UnsafePhpArrayFileException;
use think\facade\Db;

final class LegacyConfigStep implements Step
{
    private const TYPES = ['vod', 'art', 'actor', 'role', 'website', 'manga'];

    private const PATHINFO = ['/', '-', '_'];

    /** @var array<int, string> */
    private const ID_MODES = [
        'vod_id', 'art_id', 'manga_id', 'actor_id', 'role_id', 'topic_id', 'website_id', 'type_id',
    ];

    /** @var array<string, array<int, string>> */
    private const MANAGED = [
        'legacy' => [
            'provide_status_', 'provide_charge_', 'provide_auth_', 'datafilter_',
            'from_vod', 'receive_status', 'receive_pass', 'publicapi_status',
            'publicapi_charge', 'publicapi_auth', 'jwt_enabled', 'jwt_secret',
            'jwt_ttl', 'jwt_iss', 'pathinfo_depr', 'url_html_suffix', 'monitor_cron_token',
            'player_sort', 'encrypt', 'search_hot', 'extra_var', 'browser_jump',
        ],
        'cash'      => ['cash_status', 'cash_ratio', 'cash_min'],
        'pay'       => ['min', 'scale', 'card_url'],
        'analytics' => ['rate_window_sec', 'rate_limit_ip', 'rate_limit_visitor'],
    ];

    /**
     * ：迁移 `GenerateLegacySecrets` 在安装/升级时给这三个键补了随机值，
     * 首次迁移（无账本）时它们必然与出厂值 `''` 不同，但不是站长的人工配置。
     * v10 站点的采集端、cron、JWT 客户端用的是 v10 原值，所以由源值覆盖，不算 `target_not_empty`。
     */
    private const GENERATED_SECRETS = ['receive_pass', 'jwt_secret', 'monitor_cron_token'];

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'legacy_config';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->prepare($report);
        if ($prepared !== null) {
            $this->guard($prepared, $report);
        }
    }

    public function run(Report $report): void
    {
        $prepared = $this->prepare($report);
        if ($prepared === null || !$this->guard($prepared, $report)) {
            return;
        }
        Db::transaction(function () use ($prepared): void {
            $byScope = [];
            foreach ($prepared as $row) {
                $byScope[$row['scope']][$row['name']] = json_decode($row['value'], true);
            }
            foreach ($byScope as $scope => $data) {
                $this->configService->update($scope, $data, true);
            }
            $hashes = [];
            foreach ($prepared as $row) {
                $hashes[$row['scope'] . ':' . $row['name']] = RowHash::compute(['value' => $row['value']]);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });
        $this->cacheKey->bumpDomain('config');
    }

    /** @return array<int, array{scope:string,name:string,value:string,updated_at:string}>|null */
    private function prepare(Report $report): ?array
    {
        $root      = rtrim($this->v10Root, '/');
        $main      = $root . '/application/extra/maccms.php';
        $framework = $root . '/application/config.php';
        if ($root === '' || !is_file($main) || !is_file($framework)) {
            $report->error($this->name(), ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, 'v10 配置目录或文件不存在');

            return null;
        }
        try {
            $source         = PhpArrayFileReader::read($main);
            $frameworkValue = PhpArrayFieldReader::read($framework, 'url_html_suffix')['url_html_suffix'] ?? null;
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, 'v10', 0, $e->getMessage());

            return null;
        }
        $defaults = [
            'legacy'    => $this->configService->get('legacy'),
            'cash'      => $this->configService->get('cash'),
            'pay'       => $this->configService->get('pay'),
            'url_rule'  => $this->configService->get('url_rule'),
            'analytics' => $this->configService->get('analytics'),
        ];
        $api       = is_array($source['api'] ?? null) ? $source['api'] : [];
        $app       = is_array($source['app'] ?? null) ? $source['app'] : [];
        $interface = is_array($source['interface'] ?? null) ? $source['interface'] : [];
        $user      = is_array($source['user'] ?? null) ? $source['user'] : [];
        $pay       = is_array($source['pay'] ?? null) ? $source['pay'] : [];
        $rewrite   = is_array($source['rewrite'] ?? null) ? $source['rewrite'] : [];
        $values    = [];
        foreach (self::TYPES as $type) {
            $row                               = is_array($api[$type] ?? null) ? $api[$type] : [];
            $values['provide_status_' . $type] = !empty($row['status']);
            $values['provide_charge_' . $type] = !empty($row['charge']);
            $values['provide_auth_' . $type]   = (string) ($row['auth'] ?? '');
            $values['datafilter_' . $type]     = $this->filter((string) ($row['datafilter'] ?? ''), $type, $report);
        }
        $secret = trim((string) ($app['api_jwt_secret'] ?? ''));
        $values += [
            'from_vod'         => (string) (($api['vod']['from'] ?? '')),
            'receive_status'   => !empty($interface['status']),
            'receive_pass'     => (string) ($interface['pass'] ?? ''),
            'publicapi_status' => !empty(($api['publicapi']['status'] ?? true)),
            'publicapi_charge' => !empty($api['publicapi']['charge']),
            'publicapi_auth'   => (string) ($api['publicapi']['auth'] ?? ''),
            'jwt_enabled'      => !empty($app['api_jwt_enabled']),
            'jwt_secret'       => $secret,
            'jwt_ttl'          => max(300, min(2592000, (int) ($app['api_jwt_ttl'] ?? $defaults['legacy']['jwt_ttl']))),
            'jwt_iss'          => trim((string) ($app['api_jwt_iss'] ?? '')), // ；空串原样写，签发时按 `maccms`
            'player_sort'      => !empty($app['player_sort']),
            'encrypt'          => (string) ($app['encrypt'] ?? $defaults['legacy']['encrypt']),
            'search_hot'       => array_values(array_filter(array_map('trim', explode(',', (string) ($app['search_hot'] ?? ''))), static fn (string $v): bool => $v !== '')),
            'extra_var'        => str_replace(["\r\n", "\r"], "\n", (string) ($app['extra_var'] ?? '')),
            'browser_jump'     => (int) ($app['browser_junmp'] ?? 0) === 1, // v10 `== 1`，不是「非空」
        ];
        $this->assignPathinfo($values, $app, $report);
        $this->assignSuffix($values, $frameworkValue, $defaults['legacy'], $report);
        $this->assignMonitor($values, $source, $report);
        $amounts = $this->assignAmounts($values, $user, $pay, $defaults, $report);
        $this->assignRewrite($values, $rewrite, $report);
        $this->assignScale($values, $pay, $report);
        $this->assignCardUrl($values, $pay, $report);
        $this->assignAnalyticsRate($values, is_array($api['analytics'] ?? null) ? $api['analytics'] : []);
        foreach ($values as $name => $value) {
            $present = match (true) {
                str_starts_with($name, 'provide_') || str_starts_with($name, 'datafilter_') => (function () use ($name, $api): bool {
                    $type = str_starts_with($name, 'datafilter_')
                        ? substr($name, strlen('datafilter_'))
                        : (explode('_', $name, 3)[2] ?? '');
                    $field = match (true) {
                        str_starts_with($name, 'provide_status_') => 'status',
                        str_starts_with($name, 'provide_charge_') => 'charge',
                        str_starts_with($name, 'provide_auth_')   => 'auth',
                        default                                   => 'datafilter',
                    };

                    return is_array($api[$type] ?? null) && array_key_exists($field, $api[$type]);
                })(),
                in_array($name, ['from_vod'], true)                                                                                                                              => isset($api['vod']) && array_key_exists('from', (array) $api['vod']),
                in_array($name, ['receive_status', 'receive_pass'], true)                                                                                                        => array_key_exists($name === 'receive_status' ? 'status' : 'pass', $interface),
                in_array($name, ['publicapi_status', 'publicapi_charge', 'publicapi_auth'], true)                                                                                => array_key_exists(str_replace('publicapi_', '', $name), (array) ($api['publicapi'] ?? [])),
                in_array($name, ['jwt_enabled', 'jwt_secret', 'jwt_ttl', 'jwt_iss', 'pathinfo_depr', 'player_sort', 'encrypt', 'search_hot', 'extra_var', 'browser_jump'], true) => array_key_exists(match ($name) {
                    'jwt_enabled' => 'api_jwt_enabled', 'jwt_secret' => 'api_jwt_secret', 'jwt_ttl' => 'api_jwt_ttl', 'jwt_iss' => 'api_jwt_iss', 'browser_jump' => 'browser_junmp', default => $name
                }, $app),
                in_array($name, ['cash_status', 'cash_ratio', 'cash_min'], true) => array_key_exists($name, $user),
                $name === 'min'                                                  => array_key_exists('min', $pay),
                $name === 'url_html_suffix'                                      => $frameworkValue !== null,
                $name === 'monitor_cron_token'                                   => array_key_exists('cron_token', (array) ($source['monitor'] ?? [])),
                default                                                          => true,
            };
            if (!$present) {
                $scope = $this->scopeOf($name);
                if (array_key_exists($name, $defaults[$scope])) {
                    $values[$name] = $defaults[$scope][$name];
                }
            }
        }
        if (mb_strlen($secret) > 200 && array_key_exists('api_jwt_secret', $app)) {
            unset($values['jwt_secret']);
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'app', 0, 'jwt_secret 超过 200 个字符，未截断也未写入');
        }
        if (mb_strlen((string) ($values['jwt_iss'] ?? '')) > 200) {
            unset($values['jwt_iss']);
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'app', 0, 'api_jwt_iss 超过 200 个字符，未截断也未写入');
        }
        $this->reportUnmapped($source, $report);
        if ($amounts !== []) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_AMOUNT_ADJUSTED, 'v10', 0, implode('；', $amounts));
        }
        $rows = [];
        foreach ($values as $name => $value) {
            $scope = $this->scopeOf($name);
            if (!array_key_exists($name, $defaults[$scope])) {
                continue;
            }
            if ($this->fieldType($scope, $name) === 'decimal' && (is_int($value) || is_float($value) || is_string($value))) {
                $value = $this->configService->decimalValue($value);
            }
            $rows[] = [
                'scope'      => $scope,
                'name'       => $name,
                'value'      => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $app
     */
    private function assignPathinfo(array &$values, array $app, Report $report): void
    {
        if (!array_key_exists('pathinfo_depr', $app)) {
            $values['pathinfo_depr'] = '/';

            return;
        }
        $raw = (string) $app['pathinfo_depr'];
        if ($raw === '' || in_array($raw, self::PATHINFO, true)) {
            $values['pathinfo_depr'] = $raw === '' ? '/' : $raw;

            return;
        }
        $values['pathinfo_depr'] = '/';
        $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'app', 0, 'pathinfo_depr 只能是 / - _，已改用 /');
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $legacyDefaults
     */
    private function assignSuffix(array &$values, mixed $frameworkValue, array $legacyDefaults, Report $report): void
    {
        if ($frameworkValue === false) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'config', 0, 'url_html_suffix 为 false（关闭后缀），当前配置无法表达，需要人工处理，未写入');

            return;
        }
        $values['url_html_suffix'] = is_string($frameworkValue) ? $frameworkValue : (string) $legacyDefaults['url_html_suffix'];
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $source
     */
    private function assignMonitor(array &$values, array $source, Report $report): void
    {
        $monitor = is_array($source['monitor'] ?? null) ? $source['monitor'] : [];
        if (!array_key_exists('cron_token', $monitor)) {
            return;
        }
        $token = (string) $monitor['cron_token'];
        if (mb_strlen($token) < 16) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'monitor', 0, 'monitor_cron_token 短于 16 个字符，未写入');

            return;
        }
        $values['monitor_cron_token'] = $token;
    }

    /**
     * @param array<string, mixed>                                                         $values
     * @param array<string, mixed>                                                         $user
     * @param array<string, mixed>                                                         $pay
     * @param array{legacy: array<string, mixed>, cash: array<string, mixed>, pay: array<string, mixed>, url_rule: array<string, mixed>, analytics: array<string, mixed>} $defaults
     *
     * @return array<int, string>
     */
    private function assignAmounts(array &$values, array $user, array $pay, array $defaults, Report $report): array
    {
        $notes                 = [];
        $values['cash_status'] = $defaults['cash']['cash_status'];
        $values['cash_ratio']  = $defaults['cash']['cash_ratio'];
        $values['cash_min']    = $defaults['cash']['cash_min'];
        $values['min']         = $defaults['pay']['min'];
        if (array_key_exists('cash_status', $user)) {
            $values['cash_status'] = !empty($user['cash_status']);
        }
        $ratioRaw = array_key_exists('cash_ratio', $user) ? trim((string) $user['cash_ratio']) : (string) $defaults['cash']['cash_ratio'];
        $ratio    = preg_match('/^[1-9]\d*$/', $ratioRaw) === 1 ? (int) $ratioRaw : 0;
        if (array_key_exists('cash_ratio', $user)) {
            if ($ratio < 1) {
                $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'user', 0, 'cash_ratio 不是正整数，未写入');
            } else {
                $values['cash_ratio'] = $ratio;
            }
        }
        if (array_key_exists('cash_min', $user)) {
            $yuan = trim((string) $user['cash_min']);
            if ($ratio < 1 || preg_match('/^\d+(\.\d+)?$/', $yuan) !== 1 || !is_numeric($yuan)) {
                $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'user', 0, 'cash_min 无法换算，未写入');
            } else {
                $stored             = bcadd(bcmul($yuan, (string) $ratio, 4), '0', 2);
                $values['cash_min'] = $this->configService->decimalValue($stored);
                $notes[]            = "cash_min={$yuan} 元 × {$ratio} -> {$values['cash_min']} 积分";
            }
        }
        if (array_key_exists('min', $pay)) {
            $yuan = trim((string) $pay['min']);
            if (preg_match('/^\d+(\.\d+)?$/', $yuan) !== 1 || !is_numeric($yuan)) {
                $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'pay', 0, 'pay.min 无法换算，未写入');
            } else {
                $stored        = bcadd($yuan, '0', 2);
                $values['min'] = $this->configService->decimalValue($stored);
                if (bccomp($yuan, $stored, 4) !== 0) {
                    $notes[] = "pay.min={$yuan} 元 -> {$values['min']} 元";
                }
            }
        }

        return $notes;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $rewrite
     */
    private function assignRewrite(array &$values, array $rewrite, Report $report): void
    {
        foreach (self::ID_MODES as $key) {
            if (!array_key_exists($key, $rewrite)) {
                continue;
            }
            $raw = $rewrite[$key];
            if (is_int($raw) && $raw >= 0 && $raw <= 2) {
                $values[$key . '_mode'] = $raw;
                continue;
            }
            if (is_string($raw) && preg_match('/^[012]$/', $raw) === 1) {
                $values[$key . '_mode'] = (int) $raw;
                continue;
            }
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'rewrite', 0, $key . ' 不是 0/1/2，未写入');
        }
        if (array_key_exists('encode_key', $rewrite)) {
            $key = (string) $rewrite['encode_key'];
            if ($key === '' || mb_strlen($key) > 100) {
                $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'rewrite', 0, 'encode_key 为空或超过 100 个字符，未写入');
            } else {
                $values['encode_key'] = $key;
            }
        }
        if (array_key_exists('encode_len', $rewrite)) {
            $raw = trim((string) $rewrite['encode_len']);
            $len = preg_match('/^\d+$/', $raw) === 1 ? (int) $raw : 0;
            if ($len < 4 || $len > 16) {
                $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'rewrite', 0, 'encode_len 不在 4～16，已保留出厂值，未写入');
            } else {
                $values['encode_len'] = $len;
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $pay
     */
    private function assignScale(array &$values, array $pay, Report $report): void
    {
        if (!array_key_exists('scale', $pay)) {
            return;
        }
        $raw = trim((string) $pay['scale']);
        if (preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'pay', 0, 'pay.scale 不是正整数，未写入');

            return;
        }
        $values['scale'] = (int) $raw;
    }

    /**
     * ：v10 `pay.card.url`（`Payment.php:167-170` 旧入口 `card_config`）→ v11 `pay.card_url`。
     * 校验与 `ConfigService` 的 `url` 类型同一口径（同一个正则、255 字符、格式控制字符）；不合法只报键名、不回显值。
     * 源键缺失或 trim 后为空串不写入：目标出厂值同为空串。
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $pay
     */
    private function assignCardUrl(array &$values, array $pay, Report $report): void
    {
        $card = is_array($pay['card'] ?? null) ? $pay['card'] : [];
        if (!array_key_exists('url', $card) || !is_scalar($card['url'])) {
            return;
        }
        $url = trim((string) $card['url']);
        if ($url === '') {
            return;
        }
        if (mb_strlen($url) > 255 || preg_match(ConfigService::URL_OR_EMPTY, $url) !== 1 || FormatCharGuard::hasDisallowedChar($url)) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_VALUE_SKIPPED, 'pay', 0, 'pay.card.url 不是合法的 http(s) 地址或站内路径（或超过 255 个字符），未写入');

            return;
        }
        $values['card_url'] = $url;
    }

    /**
     * ：v10 `api.analytics.*` 埋点限频 → v11 `analytics` scope，取值口径同 v10
     * `Analytics::analyticsRatePolicy()`（`application/api/controller/Analytics.php:326-335`）：
     * 窗口 `max(1, intval())`，两个上限 `max(0, intval())`（0 = 不限）。源键缺失不写。
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $analytics
     */
    private function assignAnalyticsRate(array &$values, array $analytics): void
    {
        foreach (['rate_window_sec' => 1, 'rate_limit_ip' => 0, 'rate_limit_visitor' => 0] as $key => $floor) {
            if (array_key_exists($key, $analytics) && is_scalar($analytics[$key])) {
                $values[$key] = max($floor, (int) $analytics[$key]);
            }
        }
    }

    /**
     * 本步骤读取并写入 v11 的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        $migrated = [];
        foreach (self::TYPES as $type) {
            foreach (['status', 'charge', 'auth', 'datafilter'] as $field) {
                $migrated['api.' . $type . '.' . $field] = true;
            }
        }
        $migrated['api.vod.from'] = true;
        foreach (['status', 'charge', 'auth'] as $field) {
            $migrated['api.publicapi.' . $field] = true;
        }
        foreach (['status', 'pass'] as $field) {
            $migrated['interface.' . $field] = true;
        }
        $migrated['monitor.cron_token'] = true;
        foreach (['api_jwt_enabled', 'api_jwt_secret', 'api_jwt_ttl', 'api_jwt_iss', 'pathinfo_depr', 'player_sort', 'encrypt', 'search_hot', 'extra_var', 'browser_junmp'] as $field) {
            $migrated['app.' . $field] = true;
        }
        foreach (['cash_status', 'cash_ratio', 'cash_min'] as $field) {
            $migrated['user.' . $field] = true;
        }
        $migrated['pay.min']      = true;
        $migrated['pay.scale']    = true;
        $migrated['pay.card.url'] = true;
        foreach (self::MANAGED['analytics'] as $field) {
            $migrated['api.analytics.' . $field] = true;
        }
        foreach (self::ID_MODES as $key) {
            $migrated['rewrite.' . $key] = true;
        }
        $migrated['rewrite.encode_key'] = true;
        $migrated['rewrite.encode_len'] = true;

        return array_keys($migrated);
    }

    /**
     * ：只报没有任何步骤负责、也不归部署层 / v11 架构 / v10 死键的键（`MaccmsKeyRegistry`）；部署层的键单独报
     * `legacy_config_key_deploy`。报告只写键名，不写值。
     *
     * @param array<string, mixed> $source
     */
    private function reportUnmapped(array $source, Report $report): void
    {
        $this->walkUnmapped($source, '', $report);
    }

    /**
     * v10 配置里会夹着列表（整数下标）。只报告字符串键的叶子，避免把下标当成配置路径。
     *
     * @param array<int|string, mixed> $node
     */
    private function walkUnmapped(array $node, string $prefix, Report $report): void
    {
        foreach ($node as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $this->walkUnmapped($value, $path, $report);
                continue;
            }
            $class = MaccmsKeyRegistry::classify($path);
            if ($class === null) {
                $report->info($this->name(), ReportCode::LEGACY_CONFIG_KEY_UNMAPPED, 'v10', 0, $path);
            } elseif ($class[0] === MaccmsKeyRegistry::DEPLOY) {
                $report->info($this->name(), ReportCode::LEGACY_CONFIG_KEY_DEPLOY, 'v10', 0, $path);
            }
        }
    }

    private function filter(string $expr, string $type, Report $report): string
    {
        if (trim($expr) === '') {
            return '';
        }
        $rewritten = $this->rewriteColumns($expr, $type);
        if ($rewritten === null) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_DATAFILTER_REJECTED, 'api.' . $type, 0, "原文={$expr}；原因=时间戳列无法换算");

            return '';
        }
        try {
            /** @var \think\db\Query $query */
            $query   = Db::name($type);
            $columns = $query->getTableFields();
            (new LegacyDataFilterParser($columns))->parse($rewritten);

            return $rewritten;
        } catch (\Throwable $e) {
            $report->warn($this->name(), ReportCode::LEGACY_CONFIG_DATAFILTER_REJECTED, 'api.' . $type, 0, "原文={$expr}；原因={$e->getMessage()}");

            return '';
        }
    }

    private function rewriteColumns(string $expr, string $type): ?string
    {
        $out = '';
        $len = strlen($expr);
        $i   = 0;
        while ($i < $len) {
            $ch = $expr[$i];
            if ($ch === "'" || $ch === '"') {
                $end = $i + 1;
                while ($end < $len && $expr[$end] !== $ch) {
                    $end++;
                }
                $end = min($len, $end + 1);
                $out .= substr($expr, $i, $end - $i);
                $i = $end;
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_') {
                $end = $i + 1;
                while ($end < $len && (ctype_alnum($expr[$end]) || $expr[$end] === '_')) {
                    $end++;
                }
                $ident = substr($expr, $i, $end - $i);
                if (str_starts_with($ident, $type . '_time')) {
                    return null;
                }
                if ($ident === $type . '_lock') {
                    $out .= 'is_locked';
                } elseif (str_starts_with($ident, $type . '_')) {
                    $out .= substr($ident, strlen($type) + 1);
                } else {
                    $out .= $ident;
                }
                $i = $end;
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /** @param array<int, array{scope:string,name:string,value:string,updated_at:string}> $rows */
    private function guard(array $rows, Report $report): bool
    {
        $names = [];
        foreach ($rows as $row) {
            $names[$row['scope']][] = $row['name'];
        }
        $existing = Db::name('config')->where(function ($query) use ($names): void {
            $first = true;
            foreach ($names as $scope => $scopeNames) {
                $apply = function ($inner) use ($scope, $scopeNames): void {
                    $inner->where('scope', $scope)->whereIn('name', $scopeNames);
                };
                if ($first) {
                    $query->where($apply);
                    $first = false;
                } else {
                    $query->whereOr($apply);
                }
            }
        })->select()->toArray();
        $hasLedger = (new Ledger())->get($this->name()) !== null;
        if (!$hasLedger) {
            // 出厂值取字段定义（`factoryDefaults()`），不能用 `get()`：后者是当前生效值，含站长已保存的配置，
            // 任何已存在的行都会「等于默认值」而被放行。
            $defaults = [
                'legacy'    => $this->configService->factoryDefaults('legacy'),
                'cash'      => $this->configService->factoryDefaults('cash'),
                'pay'       => $this->configService->factoryDefaults('pay'),
                'url_rule'  => $this->configService->factoryDefaults('url_rule'),
                'analytics' => $this->configService->factoryDefaults('analytics'),
            ];
            $existing = array_values(array_filter($existing, static function (array $row) use ($defaults): bool {
                $scope = (string) $row['scope'];
                $name  = (string) $row['name'];
                if ($scope === 'legacy' && in_array($name, self::GENERATED_SECRETS, true)) {
                    return false;
                }
                if (!array_key_exists($name, $defaults[$scope] ?? [])) {
                    return true;
                }

                // JSON 列读出值已被 MySQL 规范化，按解码后的数据比较。
                return !JsonColumn::same($row['value'], (string) json_encode($defaults[$scope][$name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }));
        }
        $targets  = array_map(static fn (array $r): array => ['id' => $r['scope'] . ':' . $r['name'], 'key' => null, 'attributes' => ['value' => $r['value']]], $existing);
        $incoming = array_map(static fn (array $r): array => ['id' => $r['scope'] . ':' . $r['name'], 'key' => null], $rows);

        return (new TargetGuard())->check($report, $this->name(), 'config', array_column($incoming, 'id'), $targets, $incoming);
    }

    private function scopeOf(string $name): string
    {
        if (in_array($name, self::MANAGED['cash'], true)) {
            return 'cash';
        }
        if (in_array($name, self::MANAGED['pay'], true)) {
            return 'pay';
        }
        if (in_array($name, self::MANAGED['analytics'], true)) {
            return 'analytics';
        }
        if (str_ends_with($name, '_id_mode') || in_array($name, ['encode_key', 'encode_len'], true)) {
            return 'url_rule';
        }

        return 'legacy';
    }

    private function fieldType(string $scope, string $name): string
    {
        return match ($scope . '.' . $name) {
            'pay.min', 'cash.cash_min' => 'decimal',
            default                    => '',
        };
    }
}
