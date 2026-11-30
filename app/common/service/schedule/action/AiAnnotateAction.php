<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\AiSuggestionType;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AiSuggestionService;
use app\common\service\ConfigService;
use app\common\service\search\MeiliMid;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=ai_annotate`（，对应 v10 `application/api/controller/Timming.php:179-208` 的 `annotate` 方法：
 * 自动为尚无 AI 标注的内容批量生成标注）。该方法**不在** v10 后台下拉框里，只有手工编辑 `timming.php` 的站点才会配置，
 * 按「增量可选、默认等于 v10」登记。
 *
 * 执行：对 `types` 里的每个建议类型，用 {@see AiSuggestionService::pickPending()} 挑出该 `mid` 下「还没有该类型建议」的内容
 * （按 id 倒序取前 `limit` 条），再走 {@see AiSuggestionService::enqueue()} 入队——与后台「批量生成建议」同一条路径（预算守卫、按日调用上限、
 * 待确认建议不重复入队都在 `enqueue()` 里）。**AI 未启用时不抛错**，返回 `{skipped: true, reason: ai_content_disabled}`，
 * 任务记为成功（v10「跳过」语义）；按日调用上限（429）原样向上抛，任务记为失败并带错误码。
 *
 * **参数映射（逐项）**：
 * - `mid`（可选，缺省 `1`）：v10 只有 1、2；v11 建议覆盖漫画，所以接受 1 / 2 / 12，其它 422。
 * - `limit`（可选）：1..`ai_content.batch_size`（v10 同样夹在 1..batch_size 之间；v10 超界时静默夹紧，v11 对**显式超界**的输入 422，
 *   缺省不存，执行时取当时的 `batch_size`，所以站长之后调整批大小会同步生效）。
 * - `types`（可选，非空且无重复的字符串列表，缺省 `["tag","summary"]`）：v10 一次生成标签 / 简介 / 分类三项；v11 的建议是逐类型的，
 *   这里允许 `tag`、`summary`、`seo_title`、`seo_description`、`type_id`（`title` / `body` 是 aicontent 插件的草稿类型，不在自动标注范围）。
 *   v10 的「分类」对应 `type_id`。缺省值取 issue「待确认 2」的建议，未经 AI 建议功能负责人确认。
 */
final class AiAnnotateAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const ALLOWED_MIDS  = [MeiliMid::VOD, MeiliMid::ART, MeiliMid::MANGA];
    private const ALLOWED_TYPES = [
        AiSuggestionType::Tag->value, AiSuggestionType::Summary->value,
        AiSuggestionType::SeoTitle->value, AiSuggestionType::SeoDescription->value,
        AiSuggestionType::TypeId->value,
    ];
    private const DEFAULT_TYPES = [AiSuggestionType::Tag->value, AiSuggestionType::Summary->value];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiSuggestionService $aiSuggestionService,
    ) {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['mid', 'limit', 'types'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $mid = MeiliMid::VOD;
        if (array_key_exists('mid', $raw)) {
            if (!$this->strictPosInt($raw['mid']) || !in_array((int) $raw['mid'], self::ALLOWED_MIDS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $mid = (int) $raw['mid'];
        }

        $param = ['mid' => $mid];

        if (array_key_exists('limit', $raw)) {
            if (!$this->strictPosInt($raw['limit']) || (int) $raw['limit'] > $this->batchSize()) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $param['limit'] = (int) $raw['limit'];
        }

        $types = self::DEFAULT_TYPES;
        if (array_key_exists('types', $raw)) {
            $given = $raw['types'];
            if (!is_array($given) || !array_is_list($given) || $given === [] || count($given) !== count(array_unique($given))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($given as $type) {
                if (!is_string($type) || !in_array($type, self::ALLOWED_TYPES, true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            $types = $given;
        }
        $param['types'] = $types;

        return $param;
    }

    public function execute(array $param): array
    {
        $config = $this->configService->get('ai_content');
        if ($config['enabled'] !== true) {
            return ['skipped' => true, 'reason' => 'ai_content_disabled'];
        }

        $mid   = (int) $param['mid'];
        $limit = min((int) ($param['limit'] ?? $this->batchSize()), $this->batchSize());

        $enqueued = 0;
        $skipped  = 0;
        foreach ($param['types'] as $type) {
            $rids = $this->aiSuggestionService->pickPending($mid, (string) $type, $limit);
            if ($rids === []) {
                continue;
            }
            $result = $this->aiSuggestionService->enqueue($mid, (string) $type, $rids);
            $enqueued += count($result['enqueued']);
            $skipped  += count($result['skipped']);
        }

        return ['skipped' => false, 'mid' => $mid, 'limit' => $limit, 'enqueued' => $enqueued, 'skipped_items' => $skipped];
    }

    private function batchSize(): int
    {
        return (int) $this->configService->get('ai_content')['batch_size'];
    }
}
