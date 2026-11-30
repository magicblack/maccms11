<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ConfigService;

/**
 * 阶段 5D-1「索引与同步管道」计划——**索引命名方案**（母计划「v11 取舍」
 * 第 4 条要求：「索引命名要带语言/站点区分」，具体方案由本批次实现者
 * 提案、审核时定）。
 *
 * **方案**：`{index_prefix}content_{default_lang}`
 * - `{default_lang}` 取 `config.lang.default`（站点默认界面语言，如
 *   `zh-Hans`），统一转小写（`zh-hans`）——Meili 索引 uid 只允许
 *   `[a-zA-Z0-9_-]`，语言代码本身已在这个字符集内，只做大小写归一化。
 *   取「站点默认界面语言」而不是内容自身语言（`vod.lang`/`website.lang`
 *   这类自由文本列，语义完全不同，见 `MeiliDocumentMapper` 的
 *   `content_lang` 字段）——多站点共享同一 Meili 集群、且各站点默认界面
 *   语言不同的场景下，索引名天然不会撞车；单站点场景则是一个稳定、
 *   可读的命名空间。
 * - `{index_prefix}` 取新增的 `config.meili.index_prefix`（默认空串），
 *   用于**同一 Meili 集群服务多个 v11 站点**时的显式隔离（非空时以
 *   `_` 分隔拼在最前）。留空时索引名保持简洁。
 * - 这不是 v10 `MeilisearchService.php:34` 那种硬编码 `maccms_contents`
 *   （无任何前缀）的延续——那是历史包袱（母计划「v11 取舍」第 4 条）。
 *
 * 例：`index_prefix` 留空、默认语言 `zh-Hans` → `content_zh-hans`；
 * `index_prefix=siteA`、默认语言 `en` → `siteA_content_en`。
 */
final class MeiliIndexNaming
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function contentIndexUid(): string
    {
        // ：v10 `meilisearch.index_uid` 可直接指定索引名；空串保持下面的命名方案。
        $override = $this->sanitizeUid((string) $this->configService->get('meili')['index_uid']);
        if ($override !== '') {
            return $override;
        }

        $prefix = (string) $this->configService->get('meili')['index_prefix'];
        $lang   = (string) $this->configService->get('lang')['default'];

        $langSegment = $this->sanitize($lang) !== '' ? $this->sanitize($lang) : 'default';
        $base        = "content_{$langSegment}";

        $prefix = $this->sanitize($prefix);

        return $prefix !== '' ? "{$prefix}_{$base}" : $base;
    }

    /**
     * 阶段 5D-3「后台管理与自检」计划：供 `MeiliOrphanIndexService` 判断
     * 「哪些索引属于本站命名家族」用——同一份清洗规则，避免孤儿索引检测
     * 用另一套字符集判断产生不一致。
     */
    public function sanitizedPrefix(): string
    {
        return $this->sanitize((string) $this->configService->get('meili')['index_prefix']);
    }

    /** 同 {@see sanitize()}，但保留大小写（站长指定的索引名原样使用）。 */
    private function sanitizeUid(string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', trim($value));
    }

    /**
     * 只保留 Meili 索引 uid 允许的字符集 `[a-zA-Z0-9_-]`，其余字符丢弃；
     * 输入本身预期已经是安全字符（语言代码/管理员配置的前缀），这里只是
     * 防御性兜底，不对外提示具体丢弃了什么字符。
     */
    private function sanitize(string $value): string
    {
        $lower = strtolower(trim($value));

        return (string) preg_replace('/[^a-z0-9_-]/', '', $lower);
    }
}
