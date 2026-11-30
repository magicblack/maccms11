<?php

declare(strict_types=1);

namespace migration\step;

use app\common\enum\AiSuggestionType;
use app\common\plugin\PluginManager;
use app\common\service\ai\AiContentChannel;
use app\common\service\ai\AiContentGenerateService;
use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use think\facade\Db;

/**
 * v10 `addons/aicontent`（AI 内容助理）→ v11。启用状态见 {@see V10AddonStep}。
 *
 * v10 的插件在后台为影片/文章/专题生成简介、标签、SEO 标题，结果存 `mac_ai_task`，站长在插件后台历史里查看并手工复制，不写回内容表
 * （v10 `addons/aicontent/controller/Api.php:53-110`、`controller/Admin.php:48-135`）。v11 的同领域功能是 AI 建议（`ai_suggestion`，
 * 后台「AI 建议」列表采纳/驳回），凭据在核心 `ai_content` scope。
 *
 * **配置** `addons/aicontent/config.php`（v10 读取点 `service/ModelFactory.php:53-69`）：v11 `ai_content` 的 `secret` 与 `api_key` 都为空
 * （`integration_config` 没有从 v10 `maccms.php` 迁来凭据）且插件默认服务商的密钥非空时，写 `provider/model/api_key/api_base/timeout/max_tokens/
 * batch_size` 与 v11 AI 任务实际读取的 `driver/endpoint/secret/timeout_seconds/max_output_tokens`（端点取 v10 插件各服务商类的 `API_URL`），
 * 越界值钳进 v11 区间并报 warn；v10 已启用时另写 `ai_content.enabled=true`（v10 能用 AI 生成，v11 的建议入队要这个开关）。
 * 六个服务商（含 gemini，）都迁。v11 已有凭据时不覆盖（核心配置是 v10 主程序自己的设置，优先）。
 * 输出语言 `language` 与 `ContentGenerator::buildPrompt()` 读的 `prompt_video/article/topic`与凭据无关，插件配置里有就迁。
 *
 * **表** `mac_ai_task`（表名不带站点前缀，见 v10 `install.sql`、`model/AiTask.php:13`）→ `ai_task`，逐行：
 *
 * | v10 | v11 |
 * |---|---|
 * | `status` 1 完成 / 2 失败 / 0 未完成 | 2 done / 3 failed / 3 failed（`error` 写明 v10 未完成，v11 不重新执行） |
 * | `provider` | `driver`：claude → anthropic、gemini → gemini，其余 → openai_compatible（终态行只作记录） |
 * | `model`、`error_msg`、`created_at`、`updated_at` | `model`、`error`、同名 |
 * | `result`（JSON） | `output` |
 * | `id` | `context` = `v10_ai_task:<id>`（幂等键） |
 * | `content_type`、`content_id`、`content_name`、`fields`、`provider` | `params`（JSON） |
 * | — | `prompt` 空串（v10 不存提示词）、`prompt_version` = `v10-aicontent`、`scope` = `ai_content`、`max_output_tokens` 0 |
 *
 * **后台可见**：v11 没有 `ai_task` 列表，v10 历史的落点是 AI 建议列表。每个影片/文章（`video` → mid 1、`article` → mid 2，内容 id 由 vod/art 步骤保留）
 * 取最新一条完成的任务，按结果 JSON 建待处理建议：`description` → summary、`tags` → tag（`,` 连接）、`seo_title` → seo_title，值为空的不建；
 * `original_value` 取迁移时的当前值。同一任务同一类型已建过、或同一内容同一类型已有待处理建议的跳过（幂等，也维持「一组只有一条待处理」）。
 * 专题与内容已不存在的只迁任务，不建建议。
 */
final class PluginAicontentStep extends V10AddonStep
{
    private const TABLE = 'mac_ai_task';

    private const PROMPT_VERSION = 'v10-aicontent';

    /** v10 `content_type` => v11 mid（`MeiliMid`）。 */
    private const MID = ['video' => 1, 'article' => 2];

    /** v10 结果 JSON 键 => v11 建议类型。 */
    private const SUGGESTION_KEYS = ['description' => 'summary', 'tags' => 'tag', 'seo_title' => 'seo_title'];

    public function __construct(
        string $v10Root,
        PluginManager $pluginManager,
        private readonly ConfigService $configService,
    ) {
        parent::__construct($v10Root, $pluginManager);
    }

    protected function slug(): string
    {
        return 'aicontent';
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
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, self::TABLE, 0, sprintf(
            '预检：v10 %s，%s（precheck 不写库）',
            $state,
            $rows === null ? 'mac_ai_task 不存在' : 'mac_ai_task 有 ' . count($rows) . ' 行',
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
            $config = $this->addonConfig($root, $report);
            if ($config !== null) {
                $this->migrateConfig($config, $enabled, $report);
                $this->migrateGenerationSettings($config, $report);
            }
        }

        $rows = $this->sourceRows();
        if ($rows === null) {
            return;
        }
        [$tasks, $suggestions] = $this->migrateTasks($rows);
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, self::TABLE, 0, sprintf('mac_ai_task %d 行，新迁入 ai_task %d 行，新建待处理 AI 建议 %d 条', count($rows), $tasks, $suggestions));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function migrateConfig(array $config, bool $enabled, Report $report): void
    {
        $source   = 'addons/aicontent/config.php';
        $provider = strtolower(trim((string) ($config['default_provider'] ?? 'claude')));
        $key      = trim((string) ($config[$provider . '_key'] ?? ''));
        if ($key === '') {
            $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, $source, 0, 'v10 插件没有填默认服务商的密钥，AI 凭据不迁');

            return;
        }

        $current = $this->configService->get('ai_content');
        if ((string) $current['secret'] !== '' || (string) $current['api_key'] !== '') {
            $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, $source, 0, 'v11 的 AI 内容凭据已有值（来自 v10 系统设置），不用插件里的密钥覆盖');

            return;
        }
        if (!isset(AiContentChannel::ENDPOINTS[$provider])) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_NOT_MIGRATED, $source, 'default_provider', "v10 插件没有 {$provider} 这个服务商，AI 凭据未迁；请在 v11 后台「AI 内容」重新选择服务商");

            return;
        }

        // ：v10 插件六个服务商（含 gemini）都有 v11 驱动，地址同 v10 各模型类的 API_URL。
        $endpoint = AiContentChannel::ENDPOINTS[$provider];
        $suffix   = match ($provider) {
            'claude' => '/messages',
            'gemini' => '/models/',
            default  => '/chat/completions',
        };
        $timeout   = $this->clamp($config, 'request_timeout', 30, 5, 300, $report);
        $maxTokens = $this->clamp($config, 'max_tokens', 1500, 256, 32000, $report);
        $values    = [
            'provider'          => $provider,
            'model'             => trim((string) ($config['default_model'] ?? 'claude-sonnet-4-6')),
            'api_key'           => $key,
            'api_base'          => substr($endpoint, 0, (int) strrpos($endpoint, $suffix)),
            'timeout'           => $timeout,
            'max_tokens'        => $maxTokens,
            'batch_size'        => $this->clamp($config, 'batch_size', 10, 1, 100, $report),
            'driver'            => AiContentChannel::driverFor($provider),
            'endpoint'          => $endpoint,
            'secret'            => $key,
            'timeout_seconds'   => min($timeout, 120),
            'max_output_tokens' => $maxTokens,
        ];
        if ($timeout > 120) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 'request_timeout', "v11 AI 任务单次超时上限 120 秒，v10 超时 {$timeout} 秒按 120 写入");
        }
        if ($enabled) {
            $values['enabled'] = true;
        }

        try {
            $this->configService->update('ai_content', $values, true);
        } catch (\app\common\exception\ApiException $e) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 0, "v10 插件的 AI 配置不符合 v11 要求（{$e->getMessage()}），未写入；请在 v11 后台「AI 设置」重填");

            return;
        }
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, $source, 0, '已写入 ai_content 的键：' . implode(',', array_keys($values)));
    }

    /**
     * ：输出语言与分类型提示词模板。v10 `config.php` 只有 `language`；`prompt_*` 是 `ContentGenerator::buildPrompt()` 会读、
     * 站长手工写进插件配置才有的键，空值不迁（v11 空 = 用内置默认模板）。
     *
     * @param array<string, mixed> $config
     */
    private function migrateGenerationSettings(array $config, Report $report): void
    {
        $source = 'addons/aicontent/config.php';
        $values = [];
        if (array_key_exists('language', $config)) {
            $language = strtolower(trim((string) $config['language']));
            if (in_array($language, AiContentGenerateService::LANGUAGES, true)) {
                $values['language'] = $language;
            } else {
                $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 'language', "v10 language={$language} 不在九种输出语言内，未迁；请在 v11 后台「AI 标注设置」重选");
            }
        }
        foreach (['prompt_video', 'prompt_article', 'prompt_topic'] as $key) {
            $template = trim((string) ($config[$key] ?? ''));
            if ($template === '') {
                continue;
            }
            if (mb_strlen($template) > 4000) {
                $template = mb_substr($template, 0, 4000);
                $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, $key, "v10 {$key} 超过 4000 字，截断后写入");
            }
            $values[$key] = $template;
        }
        if ($values === []) {
            return;
        }

        try {
            $this->configService->update('ai_content', $values, true);
        } catch (\app\common\exception\ApiException $e) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 0, "v10 插件的输出语言/提示词模板不符合 v11 要求（{$e->getMessage()}），未写入");

            return;
        }
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, $source, 0, '已写入 ai_content 的键：' . implode(',', array_keys($values)));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function clamp(array $config, string $key, int $default, int $min, int $max, Report $report): int
    {
        // v10 `(int) ($config[...] ?? 默认)`，不钳制。
        $value   = array_key_exists($key, $config) ? (int) $config[$key] : $default;
        $clamped = max($min, min($max, $value));
        if ($clamped !== $value) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/aicontent/config.php', $key, "v10 {$key}={$value} 超出 v11 范围 {$min}–{$max}，按 {$clamped} 写入");
        }

        return $clamped;
    }

    /**
     * @return array<int, array<string, mixed>>|null null = 表不存在
     */
    private function sourceRows(): ?array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        try {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $query->table(self::TABLE)->order('id', 'asc')->select()->toArray();
        } catch (\Throwable) {
            return null;
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{0: int, 1: int} 新迁入的任务数、新建的建议数
     */
    private function migrateTasks(array $rows): array
    {
        $inserted = 0;
        /** @var array<string, array{task: int, row: array<string, mixed>}> $latestDone `mid:rid` => 最新完成任务 */
        $latestDone = [];

        foreach ($rows as $row) {
            $context = 'v10_ai_task:' . (int) $row['id'];
            $taskId  = Db::name('ai_task')->where('context', $context)->value('id');
            if ($taskId === null) {
                $taskId = $this->insertTask($row, $context);
                ++$inserted;
            }

            $mid = self::MID[(string) $row['content_type']] ?? null;
            if ((int) $row['status'] === 1 && $mid !== null && (int) $row['content_id'] > 0) {
                $latestDone[$mid . ':' . (int) $row['content_id']] = ['task' => (int) $taskId, 'row' => $row];
            }
        }

        $created = 0;
        foreach ($latestDone as $midRid => $done) {
            [$mid, $rid] = array_map('intval', explode(':', $midRid));
            $created += $this->createSuggestions($mid, $rid, $done['task'], $done['row']);
        }

        return [$inserted, $created];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertTask(array $row, string $context): int
    {
        $status = (int) $row['status'];
        $error  = $row['error_msg'] !== null && (string) $row['error_msg'] !== '' ? (string) $row['error_msg'] : null;
        if ($status !== 1 && $status !== 2) {
            $error = 'v10 任务未完成，v11 不重新执行';
        }
        $params = json_encode([
            'v10_content_type' => (string) $row['content_type'],
            'v10_content_id'   => (int) $row['content_id'],
            'v10_content_name' => (string) $row['content_name'],
            'v10_fields'       => (string) $row['fields'],
            'v10_provider'     => (string) $row['provider'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return (int) Db::name('ai_task')->insertGetId([
            'status'            => $status === 1 ? 2 : 3,
            'driver'            => AiContentChannel::driverFor(strtolower((string) $row['provider'])),
            'model'             => mb_substr((string) $row['model'], 0, 100),
            'prompt'            => '',
            'prompt_version'    => self::PROMPT_VERSION,
            'max_output_tokens' => 0,
            'output'            => $row['result'],
            'error'             => $status === 1 ? null : $error,
            'attempts'          => 0,
            'context'           => $context,
            'params'            => $params,
            'scope'             => 'ai_content',
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'] ?? $row['created_at'],
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function createSuggestions(int $mid, int $rid, int $taskId, array $row): int
    {
        $table   = $mid === 1 ? 'vod' : 'art';
        $content = Db::name($table)->where('id', $rid)->whereNull('recycled_at')->find();
        $result  = json_decode((string) $row['result'], true);
        if ($content === null || !is_array($result)) {
            return 0;
        }

        $created = 0;
        $now     = date('Y-m-d H:i:s');
        foreach (self::SUGGESTION_KEYS as $resultKey => $type) {
            $value = $result[$resultKey] ?? '';
            $value = is_array($value) ? implode(',', array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $value), static fn (string $v): bool => $v !== '')) : trim((string) $value);
            if ($value === '') {
                continue;
            }
            $exists = Db::name('ai_suggestion')->where('mid', $mid)->where('rid', $rid)->where('type', $type)
                ->where(static fn ($q) => $q->where('ai_task_id', $taskId)->whereOr('status', 0))
                ->count();
            if ($exists > 0) {
                continue;
            }

            Db::name('ai_suggestion')->insert([
                'mid'              => $mid,
                'rid'              => $rid,
                'type'             => $type,
                'status'           => 0,
                'ai_task_id'       => $taskId,
                'prompt_version'   => self::PROMPT_VERSION,
                'model'            => mb_substr((string) $row['model'], 0, 100),
                'original_value'   => $type === AiSuggestionType::Tag->value ? $this->tagString($mid, $rid) : (string) ($content[(string) AiSuggestionType::from($type)->contentColumn()] ?? ''),
                'suggested_value'  => $value,
                'generation_error' => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            ++$created;
        }

        return $created;
    }

    /** 同 `AiSuggestionService::tagString()`：采纳时按这个口径比对原值。 */
    private function tagString(int $mid, int $rid): string
    {
        /** @var \think\db\Query $query */
        $query = Db::name('content_tag');
        /** @var array<int, string> $names */
        $names = $query->alias('ct')->join('tag t', 'ct.tag_id = t.id')
            ->where('ct.mid', $mid)->where('ct.rid', $rid)->order('ct.sort', 'asc')->column('t.name');

        return implode(',', $names);
    }
}
