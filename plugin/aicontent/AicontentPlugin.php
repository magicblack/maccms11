<?php

declare(strict_types=1);

namespace plugin\aicontent;

use app\common\enum\AiSuggestionType;
use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\service\AiSuggestionService;
use app\common\service\ConfigService;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\search\MeiliMid;
use think\facade\Db;

/**
 * AI 内容生成插件（阶段 18「插件体系」计划任务包 18C，范围裁定
 * 「18C：不新建表，`ai_suggestion` 的入口是既有的 `AiSuggestionService`」）。
 *
 * 监听 `vod.before_save`（filter 型，埋点见 `VodService::save()`）：
 * 内容更新时，如果标题/简介/标签/正文四种描述性字段中有任意一种当前
 * 缺失（保存前库里为空，且本次提交也没有填），就经既有
 * `AiSuggestionService::enqueue()` 排一条待确认建议——**不会**把生成
 * 结果写进 `$data` 让它随这次保存落库。原因有两条：
 *
 * 1. 计划取舍 8 + 阶段 16 取舍 1：AI 产出默认停在 `ai_suggestion` 表的
 *    `pending` 状态，必须后台显式采纳（`AiSuggestionService::accept()`）
 *    才会写回内容表，绝不自动发布。
 * 2. AI 调用本身是异步的（`AiJobService::enqueue()` 只入队，真正的出站
 *    调用在队列 `ai.task` 里异步执行），`handle()` 返回的这一刻结果还
 *    不存在，语法上也做不到"这次保存就用上 AI 生成的内容"。
 *
 * 因此 `handle()` 恒定返回 `null`（不贡献任何 `$data` 变更）——即使
 * `VodService::save()` 的钩子白名单只放行 `blurb`/`remarks`/`content`/
 * `tags` 四个字段，本插件也从未尝试往里面塞东西，两件事互相独立。
 *
 * 只在**更新**（`$payload['id']` 非空）时生效：创建时内容还没有 `rid`
 * 可以挂靠建议，`AiSuggestionService::enqueue()` 也要求内容行已存在。
 *
 * AI 调用本身经既有 `AiJobService::enqueue()`（`AiSuggestionService`
 * 内部转发），三重上限（单次超时/单次输出 token 上限/按日调用次数与
 * 花费上限）全部沿用 16C 的 `AiBudgetGuard`，本插件不自带任何出站调用
 * 逻辑，也不绕过预算上限——任一上限触发时 `AiSuggestionService::
 * enqueue()` 抛出的 `ApiException` 会向上传播到 `HookDispatcher`，
 * 由它按非阻断式钩子的既定语义捕获、记日志、隔离失败，不影响这次
 * `vod.before_save` 所在的保存主流程（`vod.before_save` 不在
 * `PluginRegistry::BLOCKING_HOOK_POINTS` 内）。
 */
final class AicontentPlugin implements PluginInterface
{
    /**
     * `aicontent` 只处理阶段 18 计划裁定的四种草稿字段种类，与 16D 管理台
     * 站长手工批量入队的 `seo_title`/`seo_description` 是两件不同的事——
     * 那两种走站长在后台主动挑内容再批量生成的路径，不是保存时自动触发。
     * 即使 `types` 配置被误填了其它 `AiSuggestionType` 取值，也会被这份
     * 白名单挡掉，不会被当成"缺失字段"自动排队。
     *
     * @var array<int, string>
     */
    private const SUPPORTED_TYPES = [
        AiSuggestionType::Title->value,
        AiSuggestionType::Summary->value,
        AiSuggestionType::Tag->value,
        AiSuggestionType::Body->value,
    ];

    public function slug(): string
    {
        return 'aicontent';
    }

    public function name(): string
    {
        return 'AI 内容生成';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'cmsai';
    }

    public function hooks(): array
    {
        return [PluginRegistry::HOOK_VOD_BEFORE_SAVE];
    }

    public function configFields(): array
    {
        return [
            // 总开关，独立于 PluginManager 的安装/启用状态（取舍 5：
            // 插件配置走既有 ConfigService）——站长可以在不卸载/禁用整个
            // 插件的情况下临时暂停自动生成建议。
            'enabled' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 本次保存时要检查哪些缺失字段种类，元素必须落在
            // self::SUPPORTED_TYPES 内，其余取值会在 handle() 里被过滤掉
            // （ConfigService 对 string_list 类型不做逐项枚举校验，白名单
            // 由本插件自己在使用处兜底）。
            'types' => ['type' => 'string_list', 'default' => self::SUPPORTED_TYPES, 'public' => false],
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|null
    {
        if ($hookPoint !== PluginRegistry::HOOK_VOD_BEFORE_SAVE) {
            return null;
        }

        $id = $payload['id'] ?? null;
        if (!is_int($id)) {
            // 创建：内容尚未落库，没有 rid 可以挂靠建议，留给下一次编辑
            // 时机再处理。
            return null;
        }

        /** @var array<string, mixed> $config */
        $config = app(ConfigService::class)->get('plugin.' . $this->slug());
        if (!(bool) ($config['enabled'] ?? false)) {
            return null;
        }

        $configuredTypes = is_array($config['types'] ?? null) ? $config['types'] : [];
        $types           = array_values(array_intersect(array_map('strval', $configuredTypes), self::SUPPORTED_TYPES));
        if ($types === []) {
            return null;
        }

        /** @var array<string, mixed>|null $vod */
        $vod = Db::name('vod')->where('id', $id)->find();
        if ($vod === null) {
            return null;
        }

        $incoming          = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $suggestionService = app(AiSuggestionService::class);

        foreach ($types as $type) {
            if (!$this->isFieldMissing($type, $incoming, $vod, $id)) {
                continue;
            }

            $suggestionService->enqueue(MeiliMid::VOD, $type, [$id]);
        }

        return null;
    }

    /**
     * 目标字段是否"缺失"：本次提交里显式给了非空值就不算缺失（尊重
     * 站长/采集这次正在做的编辑，不越俎代庖）；否则看保存前库里的值是否
     * 为空。`tags` 单独处理——本次提交只要出现过 `tags` 键（哪怕提交的是
     * 空数组，也是显式选择），就不生成建议；否则看当前是否一条标签都
     * 没有。
     *
     * @param array<string, mixed> $incoming 本次提交的原始顶层字段（尚未
     *                                        经 `VodService` 校验/合并）
     * @param array<string, mixed> $vod      内容当前（保存前）的库内值
     */
    private function isFieldMissing(string $type, array $incoming, array $vod, int $id): bool
    {
        if ($type === AiSuggestionType::Tag->value) {
            if (array_key_exists('tags', $incoming)) {
                return false;
            }

            return app(ContentTaxonomyReader::class)->tagNames(MeiliMid::VOD, $id) === [];
        }

        $column = AiSuggestionType::from($type)->contentColumn();
        if ($column === null) {
            return false;
        }

        if (array_key_exists($column, $incoming)) {
            return trim((string) $incoming[$column]) === '';
        }

        return trim((string) ($vod[$column] ?? '')) === '';
    }
}
