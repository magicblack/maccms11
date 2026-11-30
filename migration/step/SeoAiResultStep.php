<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_seo_ai_result` → `seo_ai_result`。保留 `seo_id`；内容 id 两边一致（vod/art/manga 步骤保留源主键），
 * `mid` 两边同为 1=vod 2=art 8=manga（`SeoAiService` 的 mid 约定），不转换。
 *
 * - 只迁 status 1（AI 生成）/2（兜底）：v10 前台只读这两种（`common/model/SeoAiResult.php:57-71`），其余行报 info 不迁。
 * - `lang` 写 v11 站点默认语言：v10 不分语言，v11 前台按当前语言精确查，不带语言前缀的页面当前语言即默认语言（`web/controller/Vod.php`）。
 * - 打开 `ai_seo.template_inject`（由 `ai_seo_config` 步骤迁入）后，迁入的标题/关键词/描述照 v10 合并进详情页。
 */
final class SeoAiResultStep extends IdKeyedCopyStep
{
    private string $lang = '';

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function name(): string
    {
        return 'seo_ai_result';
    }

    protected function sourceTable(): string
    {
        return 'seo_ai_result';
    }

    protected function sourceIdColumn(): string
    {
        return 'seo_id';
    }

    protected function targetTable(): string
    {
        return 'seo_ai_result';
    }

    protected function sourceCheck(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query   = $connection->newQuery();
        $skipped = (int) $query->name('seo_ai_result')->whereNotIn('seo_status', [1, 2])->count();
        if ($skipped > 0) {
            $report->info($this->name(), ReportCode::SEO_AI_RESULT_SKIPPED, 'mac_seo_ai_result', 0, "{$skipped} 行未生成或生成失败（status 不是 1/2），v10 前台不读，不迁");
        }

        return true;
    }

    protected function sourceScope(\think\db\Query $query): void
    {
        $query->whereIn('seo_status', [1, 2]);
    }

    protected function prepare(): void
    {
        $this->lang = (string) $this->configService->get('lang')['default'];
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'          => (int) $row['seo_id'],
            'mid'         => (int) $row['seo_mid'],
            'rid'         => (int) $row['seo_obj_id'],
            'obj_uuid'    => (string) $row['seo_obj_uuid'],
            'lang'        => $this->lang,
            'title'       => (string) $row['seo_title'],
            'keywords'    => (string) $row['seo_keywords'],
            'description' => (string) $row['seo_description'],
            'provider'    => (string) $row['seo_provider'],
            'model'       => (string) $row['seo_model'],
            'source_hash' => (string) $row['seo_source_hash'],
            'error'       => (string) $row['seo_error'],
            'status'      => (int) $row['seo_status'],
            'created_at'  => Convert::unixToDatetime((int) $row['seo_time_add']),
            'updated_at'  => Convert::unixToDatetime((int) $row['seo_time_update']),
        ];
    }

    protected function normalize(array $row): array
    {
        $out = [];
        foreach (['id', 'mid', 'rid', 'status'] as $key) {
            $out[$key] = (int) $row[$key];
        }
        foreach (['obj_uuid', 'lang', 'title', 'keywords', 'description', 'provider', 'model', 'source_hash', 'error'] as $key) {
            $out[$key] = (string) $row[$key];
        }
        foreach (['created_at', 'updated_at'] as $key) {
            $out[$key] = $row[$key] === null ? null : (string) $row[$key];
        }

        return $out;
    }
}
