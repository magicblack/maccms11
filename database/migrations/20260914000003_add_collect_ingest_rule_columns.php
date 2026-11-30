<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 8「采集与数据交换」计划 8B：`20260910000012_create_collect_tables.php`
 * 由 schema 快照生成时只带了 `filter`/`filter_from`/`filter_year`/`opt`——
 * 8B 新增的入库去重/更新规则（v11 取舍 3）需要三列新配置，该文件注释明确
 * 「以后调整结构请新增 migration，不要改本文件」，因此单独一份迁移补齐：
 *
 * - `inrule`：去重维度字母集合（`a` 名称/`b` 分类/`c` 年份/`d` 地区/
 *   `e` 语言/`f` 演员/`g` 导演/`h` 豆瓣），JSON 数组，空数组=不去重（每条都
 *   当新条目插入）。
 * - `uprule`：命中去重后允许更新的字段字母集合，在 `inrule` 的基础上再加
 *   `i`（简介/正文）`j`（封面），JSON 数组。字母含义与适用内容类型（art/manga
 *   没有地区/语言/演员/导演/豆瓣）见 `app\common\service\collect\CollectIngestService`
 *   类文档与 `docs/contracts/admin-collect.md`。
 * - `urlrole`：同名播放分组处理方式，0=替换 1=按集合并去重。
 */
final class AddCollectIngestRuleColumns extends Migrator
{
    public function change(): void
    {
        $this->table('collect')
            ->addColumn('inrule', 'json', ['null' => true, 'default' => null, 'comment' => '去重维度字母集合（a-h），空=不去重'])
            ->addColumn('uprule', 'json', ['null' => true, 'default' => null, 'comment' => '命中去重后允许更新的字段字母集合（a-j）'])
            ->addColumn('urlrole', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '同名播放分组处理 0=替换 1=按集合并去重'])
            ->update();
    }
}
