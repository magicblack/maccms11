<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\plugin\PluginManager;
use app\common\service\ConfigService;
use app\common\service\plugin\aivideo\AivideoSafety;
use migration\Report;
use migration\ReportCode;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use think\facade\Db;

/**
 * v10 `addons/mpt`（AI 短视频）→ v11 插件 `aivideo`。启用状态规则见 {@see V10AddonStep}。
 *
 * **两边同名不同功能**：v10 的 mpt 是「AI 短视频」（接 MoneyPrinterTurbo 为影片合成宣传短视频）；v11 的 `mpt` 插件是「会员付费点播」，与它无关。
 * 所以 v10 的启用状态、配置、任务都落到 `aivideo`，**`mpt` 付费点播的状态一律不动**（套上去会让站点凭空开启付费点播）。
 *
 * **配置** `addons/mpt/config.php` 有两种形态，都按 token 白名单读、不执行：v10 出厂与插件自己维护的「只存值」形态
 * （`$values = array(...); return ...hydrate($values)`，见 v10 `service/ConfigSchema.php` 顶部说明），以及后台保存后被核心拍平的 fastadmin 列表形态。
 * 取值照 v10 `TaskRunner::config()`：空串当没配（`verify_ssl`、`bgm_type` 允许空串），数值钳进同样的区间，`local_materials` 的逗号/换行文本拆成文件名列表、
 * `cron_token` 只收随机串字符；`api_base` 不是 http/https 地址的不写并报 warn。出厂值与 v11 默认相同的键也照写（结果一致）。
 *
 * **任务表** `mac_mpt_task` → `plugin_aivideo_task`，按 id 逐行 `REPLACE`（v10 优先，作者 2026-10-08），列去掉 `mpt_` 前缀；Unix 时间戳转 datetime
 * （`mpt_time_submit` 为 0 → NULL，读取处回落到 `created_at`，同 v10）。状态 0-5 原样（推进中的行租约过期后由推进命令收回）。
 * 已生成的成片在 v10 本地 `upload/mpt/`，随 `upload_files` 步骤进对象存储，`result_url` 原样保留。
 */
final class PluginMptStep extends V10AddonStep
{
    private const SOURCE_TABLE = 'mac_mpt_task';

    private const TARGET_TABLE = 'plugin_aivideo_task';

    public function __construct(
        string $v10Root,
        PluginManager $pluginManager,
        private readonly ConfigService $configService,
    ) {
        parent::__construct($v10Root, $pluginManager);
    }

    protected function slug(): string
    {
        return 'mpt';
    }

    protected function v11Slug(): string
    {
        return 'aivideo';
    }

    public function precheck(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root === null) {
            return;
        }
        $enabled = $this->v10Enabled($root, $report);
        $rows    = $this->sourceRows();
        $state   = $enabled === null ? '插件目录不在' : ($enabled ? '已启用' : '未启用');
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, self::SOURCE_TABLE, 0, sprintf(
            '预检：v10 AI 短视频（addons/mpt）%s，%s；迁到 v11 插件 aivideo，v11 mpt（会员付费点播）不动（precheck 不写库）',
            $state,
            $rows === null ? 'mac_mpt_task 不存在' : 'mac_mpt_task 有 ' . count($rows) . ' 行',
        ));
    }

    public function run(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root === null) {
            return;
        }

        $enabled = $this->v10Enabled($root, $report);
        if ($enabled !== null) {
            $this->applyState($enabled, $report);
            $config = $this->mptConfig($root, $report);
            if ($config !== null) {
                $this->migrateConfig($config, $report);
            }
        }

        $rows = $this->sourceRows();
        if ($rows === null || $rows === []) {
            return;
        }
        if (!$this->ensureInstalled($report)) {
            return;
        }
        $written = $this->migrateTasks($rows);
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, self::SOURCE_TABLE, 0, sprintf('mac_mpt_task %d 行，写入 plugin_aivideo_task %d 行', count($rows), $written));
    }

    /**
     * v10 `addons/mpt/config.php` 的 `name => value`：先认「只存值」形态，没有 `$values` 赋值时按 fastadmin 列表形态读。
     *
     * @return array<string, mixed>|null
     */
    private function mptConfig(string $root, Report $report): ?array
    {
        $path = $this->addonDir($root) . '/config.php';
        if (!is_file($path)) {
            return $this->addonConfig($root, $report);
        }
        $size    = filesize($path);
        $code    = $size !== false && $size <= 2 * 1024 * 1024 ? (string) file_get_contents($path) : '';
        $literal = self::valuesLiteral($code);
        if ($literal === null) {
            return $this->addonConfig($root, $report);
        }
        try {
            return PhpArrayFileReader::parse('<?php return ' . $literal . ';');
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, 'addons/mpt/config.php', 0, $e->getMessage());

            return null;
        }
    }

    /** `$values = <这里>;` 的源码片段（深度 0 的第一个 `;` 为止）；没有这个赋值返回 null。 */
    private static function valuesLiteral(string $code): ?string
    {
        $tokens = token_get_all($code);
        $count  = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== \T_VARIABLE || $tokens[$i][1] !== '$values') {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === \T_WHITESPACE) {
                ++$j;
            }
            if (($tokens[$j] ?? null) !== '=') {
                continue;
            }
            $out   = '';
            $depth = 0;
            for (++$j; $j < $count; ++$j) {
                $t = $tokens[$j];
                if ($t === '(' || $t === '[') {
                    ++$depth;
                } elseif ($t === ')' || $t === ']') {
                    --$depth;
                } elseif ($t === ';' && $depth === 0) {
                    return trim($out);
                }
                $out .= is_array($t) ? $t[1] : $t;
            }

            return null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function migrateConfig(array $config, Report $report): void
    {
        $source = 'addons/mpt/config.php';
        $str    = static fn (string $key, string $default): string => is_scalar($config[$key] ?? null) && trim((string) $config[$key]) !== '' ? trim((string) $config[$key]) : $default;
        $raw    = static fn (string $key, string $default): string => is_scalar($config[$key] ?? null) ? (string) $config[$key] : $default;
        $enum   = static fn (string $value, array $options, string $default): string => in_array($value, $options, true) ? $value : $default;

        $values = [];
        $base   = $str('api_base', '');
        $normal = AivideoSafety::normalizeBase($base);
        if ($base !== '' && $normal === '') {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 'api_base', 'v10 的服务地址不是 http/https 地址，未迁；请在 v11 后台「插件 → AI 短视频」重新填写');
        } else {
            $values['api_base'] = $normal;
        }
        $values['api_key']               = AivideoSafety::sanitizeHeaderValue($str('api_key', ''));
        $values['timeout']               = AivideoSafety::clampTimeout((int) $str('timeout', '20'));
        $values['verify_ssl']            = trim($raw('verify_ssl', '1')) !== '0';
        $values['script_mode']           = $enum($str('script_mode', 'template'), ['template', 'llm', 'remote'], 'template');
        $values['play_from']             = mb_substr(strtolower($str('play_from', 'aivideo')), 0, 20);
        $values['auto_writeback']        = $str('auto_writeback', '1') === '1';
        $values['video_aspect']          = $enum($str('video_aspect', '9:16'), ['9:16', '16:9', '1:1'], '9:16');
        $values['video_source']          = $enum($str('video_source', 'pexels'), ['pexels', 'pixabay', 'coverr', 'local'], 'pexels');
        $values['local_materials']       = AivideoSafety::materialList(preg_split('/[,，\r\n\s]+/u', $str('local_materials', '')) ?: []);
        $values['video_count']           = max(1, min(3, (int) $str('video_count', '1')));
        $values['video_clip_duration']   = max(2, min(10, (int) $str('video_clip_duration', '4')));
        $values['video_concat_mode']     = $enum($str('video_concat_mode', 'random'), ['random', 'sequential'], 'random');
        $values['voice_name']            = mb_substr($str('voice_name', ''), 0, 100);
        $values['subtitle_enabled']      = $str('subtitle_enabled', '1') === '1';
        $values['bgm_type']              = $enum($raw('bgm_type', 'random'), ['random', ''], 'random');
        $values['poll_limit']            = max(1, min(20, (int) $str('poll_limit', '5')));
        $values['poll_fallback_enabled'] = $str('poll_fallback_enabled', '1') === '1';
        $token                           = $str('cron_token', '');
        $values['cron_token']            = preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $token) === 1 ? $token : '';

        try {
            $this->configService->update('plugin.aivideo', $values, true);
        } catch (ApiException $e) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 0, "写入 v11 插件 aivideo 配置失败（{$e->getMessage()}），请在 v11 后台「插件 → AI 短视频」手工填写");

            return;
        }
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, $source, 0, 'v10 AI 短视频配置已迁到 v11 插件 aivideo');
    }

    /** 有任务要迁而 aivideo 还没装（v10 插件目录已删、表还在）时先安装、不启用，建出任务表。 */
    private function ensureInstalled(Report $report): bool
    {
        if ((int) (Db::name('plugin')->where('slug', 'aivideo')->value('status') ?? 0) !== 0) {
            return true;
        }
        try {
            $this->pluginManager->install('aivideo');
        } catch (ApiException $e) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_NOT_MIGRATED, self::SOURCE_TABLE, 0, "安装 v11 插件 aivideo 失败（{$e->getMessage()}），任务记录未迁");

            return false;
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function migrateTasks(array $rows): int
    {
        $date = static function (mixed $ts, ?string $fallback): ?string {
            $ts = (int) $ts;

            return $ts > 0 ? date('Y-m-d H:i:s', $ts) : $fallback;
        };
        $now   = date('Y-m-d H:i:s');
        $batch = [];
        foreach ($rows as $r) {
            $created = $date($r['mpt_time_add'] ?? 0, null) ?? $date($r['mpt_time_update'] ?? 0, null) ?? $now;
            $batch[] = [
                'id'           => (int) $r['mpt_id'],
                'mid'          => (int) ($r['mpt_mid'] ?? 1),
                'obj_id'       => (int) ($r['mpt_obj_id'] ?? 0),
                'obj_name'     => (string) ($r['mpt_obj_name'] ?? ''),
                'subject'      => (string) ($r['mpt_subject'] ?? ''),
                'script'       => $r['mpt_script'] ?? null,
                'terms'        => (string) ($r['mpt_terms'] ?? ''),
                'params'       => $r['mpt_params'] ?? null,
                'remote_id'    => (string) ($r['mpt_remote_id'] ?? ''),
                'progress'     => max(0, min(100, (int) ($r['mpt_progress'] ?? 0))),
                'result_url'   => (string) ($r['mpt_result_url'] ?? ''),
                'error'        => (string) ($r['mpt_error'] ?? ''),
                'status'       => (int) ($r['mpt_status'] ?? 0),
                'admin_id'     => (int) ($r['mpt_admin_id'] ?? 0),
                'created_at'   => $created,
                'submitted_at' => $date($r['mpt_time_submit'] ?? 0, null),
                'updated_at'   => $date($r['mpt_time_update'] ?? 0, $created),
            ];
        }
        $written = 0;
        foreach (array_chunk($batch, 500) as $chunk) {
            /** @var \think\db\Query $query */
            $query = Db::name(self::TARGET_TABLE);
            $query->replace()->insertAll($chunk);
            $written += count($chunk);
        }

        return $written;
    }

    /**
     * @return list<array<string, mixed>>|null 表不存在时 null
     */
    private function sourceRows(): ?array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $query->name('mpt_task')->order('mpt_id', 'asc')->select()->toArray();

            return $rows;
        } catch (\Throwable) {
            return null;
        }
    }
}
