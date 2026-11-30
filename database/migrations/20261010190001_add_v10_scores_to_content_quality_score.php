<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 内容质量分照 v10（，v10 `install/sql/install.sql:1575-1593` 的 `mac_content_quality`，打分
 * `application/common/util/ContentQualityScorer.php`）。计划见 。
 *
 * - 补 v10 四个分项 `score_behavior`/`score_interact`/`score_complete`/`score_fresh`（`decimal(5,2)`，同 v10）与 `is_cold_start`；
 * - `total_score` 由 `tinyint` 改为 `decimal(5,2)`（= v10 `score_total`，两位小数）；
 * - 加索引 `(is_cold_start, total_score)` 供后台两个建议侧栏（排除冷启动后按总分取前 10）。
 *
 * 既有行的新列读到 0，`total_score` 保留原整数值，下一次 `quality:rebuild` 按 v10 口径重算。
 * 可逆、幂等：逐列、逐索引先判断；down 先把 `total_score` 四舍五入到整数再改回 `tinyint`（严格模式下截断小数会报错）。
 */
final class AddV10ScoresToContentQualityScore extends Migrator
{
    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    private static function columns(): array
    {
        $score = static fn (string $comment): array => ['decimal', ['precision' => 5, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => $comment]];

        return [
            'score_behavior' => $score('行为分（v10）0-100：近 30 天停留、跳出、转化、浏览量'),
            'score_interact' => $score('互动分（v10）0-100：评分、顶踩比、收藏与想看'),
            'score_complete' => $score('完整度分（v10）0-100：简介、标签、封面、正文（影片另计主演）'),
            'score_fresh'    => $score('时效分（v10）0-100：exp(-距上架天数/半衰期)×100'),
            'is_cold_start'  => ['tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '1=冷启动（近 30 天无浏览数据，行为分与互动分为 0）']],
        ];
    }

    public function up(): void
    {
        if (!$this->hasTable('content_quality_score')) {
            return;
        }

        $table = $this->table('content_quality_score');
        foreach (self::columns() as $column => [$type, $options]) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, $type, $options);
            }
        }
        $table->update();

        $this->table('content_quality_score')
            ->changeColumn('total_score', 'decimal', ['precision' => 5, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '综合质量分 0-100（v10 口径：行为/互动/完整度/时效按 analytics.quality_weights 加权）'])
            ->update();

        $table = $this->table('content_quality_score');
        if (!$table->hasIndexByName('idx_cold_score')) {
            $table->addIndex(['is_cold_start', 'total_score'], ['name' => 'idx_cold_score'])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('content_quality_score')) {
            return;
        }

        $table = $this->table('content_quality_score');
        if ($table->hasIndexByName('idx_cold_score')) {
            $table->removeIndexByName('idx_cold_score')->update();
        }

        $this->execute("UPDATE `{$table->getName()}` SET total_score = ROUND(total_score)");
        $this->table('content_quality_score')
            ->changeColumn('total_score', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '六分项按 config content_quality 权重加权平均后的总分 0-100'])
            ->update();

        $table = $this->table('content_quality_score');
        foreach (array_keys(self::columns()) as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }
        $table->update();
    }
}
