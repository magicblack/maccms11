<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 16「AI 与数据分析」计划任务包 16E「内容质量分」。
 *
 * `content_quality_score`：`ContentQualityService` 的规则打分结果，
 * `mid`/`rid` 复用全站既有约定（`app\common\service\search\MeiliMid`：
 * 1=vod 2=art 12=manga——本包只覆盖内容三态，不含 topic/actor/role/
 * website），联合主键 `(mid, rid)`，与 `content_tag`/`content_class`
 * 同构（`20260910000003_create_taxonomy_tables.php`）。
 *
 * 六个分项（`score_*`，各 0-100）与总分 `total_score`（各分项按
 * config scope `content_quality` 的权重加权平均，见
 * `ContentQualityService::computeBreakdown()`）一并存储——只存总分
 * 无法支撑「哪一项拖了分」这个后台可解释性要求。`ai_score`/
 * `ai_score_updated_at` 是 16C AI 基础设施接入前的预留字段（独立于
 * 规则分，不参与 `total_score` 计算，本包不写入，只保证列存在、
 * 可读可写）。
 *
 * 只由 `php think quality:rebuild` 命令（走队列分批）写入/更新，后台
 * `GET /admin/content-quality`/`GET /admin/content-quality/:mid/:rid`
 * 只读本表，不做即席重算——与阶段 16「聚合一律预计算」的取舍 6 同一
 * 思路。`computed_at` 记最近一次规则重算时间。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表），本迁移
 * 新建的表此前不存在，不需要额外的内容比对保护（同既有创建型迁移的
 * 写法，如 `20260920000201_create_payment_callback_log_table.php`）。
 */
final class CreateContentQualityScoreTable extends Migrator
{
    public function change(): void
    {
        $this->table('content_quality_score', ['id' => false, 'primary_key' => ['mid', 'rid'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容质量分（阶段16E）'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块 1=vod 2=art 12=manga'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID（含义随 mid）'])
            ->addColumn('score_completeness', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '字段完整度分项 0-100'])
            ->addColumn('score_blurb', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '简介长度分项 0-100'])
            ->addColumn('score_cover', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '封面有无分项 0-100'])
            ->addColumn('score_resource', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '资源数量分项 0-100（vod=播放源数，art=分页数，manga=章节数）'])
            ->addColumn('score_duplicate', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '重复率分项 0-100（同模块同名条数越多越低）'])
            ->addColumn('score_audit', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '审核历史分项 0-100（基于当前 status，无独立审核日志表时的可用信号）'])
            ->addColumn('total_score', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '六分项按 config content_quality 权重加权平均后的总分 0-100'])
            ->addColumn('ai_score', 'tinyinteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'AI 质量分，独立字段不参与 total_score，16C 接入前预留'])
            ->addColumn('ai_score_updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => 'AI 质量分最近写入时间'])
            ->addColumn('computed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '规则分最近一次重算时间'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['mid', 'total_score'], ['name' => 'idx_mid_score'])
            ->addIndex(['total_score'], ['name' => 'idx_score'])
            ->create();
    }
}
