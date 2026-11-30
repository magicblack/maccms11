<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19L 批次六（v10 旧入口兼容 G2「互动社交」）：v10 `Gbook::report()`
 * 举报动作实际把 `id` 累加进 `gbook_up`（一个点赞/顶用途的列），并非真正
 * 的举报计数——v11 `gbook` 表建表时（`20260910000011_create_social_tables`）
 * 未复刻这个列，因为它读起来就是 v10 的复制粘贴笔误（同名端点却增量
 * 错误字段），不是有意为之的设计。本迁移新增 `report` 列，口径与
 * `comment`/`danmaku`/`chat_message` 表既有的单字段只增举报计数列完全
 * 一致（`AdditiveCounterFlusher` 复用），供 `GbookService::report()` 使用，
 * 详见 §17 偏离说明。
 */
final class AddReportToGbook extends Migrator
{
    public function change(): void
    {
        $this->table('gbook')
            ->addColumn('report', 'mediuminteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'after'   => 'content',
                'comment' => '被举报次数',
            ])
            ->update();
    }
}
