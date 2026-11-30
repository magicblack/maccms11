<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 站点属性表（阶段 18W「多站（站群）能力」计划任务包 18W-1「数据模型与
 * 基础 CRUD」，设计见 
 * 第 1.4 节）。
 *
 * `site` 表只承载 v10 `application/extra/domain.php`（`Domain` 控制器）
 * 里"域名字符串以外"的站点级属性；域名字符串本身**不**在本表重复存储，
 * 仍然只存在阶段 14A 已交付的 `domain` 表——一个 `site` 行的 PC 主域名/
 * 别名 = `domain` 表 `bind_type=site AND bind_id=<site.id>` 的行，
 * WAP 域名 = `bind_type=mobile AND bind_id=<site.id>` 的行（`domain`
 * 表结构本次不改，`bind_id` 列的语义扩展见
 * `app\common\service\DomainService`）。
 *
 * `template_dir`/`mob_template_dir`：模板包名，空串＝跟随全局
 * `config('template.active')`/`template.mobile_active`，非空时的两段
 * 校验（格式 + 是否在 `TemplateListService::list()` 清单内）在
 * `app\common\service\SiteService` 完成，本表不建约束。
 *
 * `ads_dir`/`map_dir`/`html_dir`：对应 v10 `ads_dir`/`map_dir`/
 * `html_dir` 三个字段，18W-1 阶段只做存储，不接任何运行时行为（设计
 * 文档第 2 节逐一核实：`html_dir` 在 v11 模板引擎里没有字面对应概念、
 * `ads_dir` 的两条 v10 路径一条是死代码一条是本仓库既定判为不接的
 * 广告位管理、`map_dir` 是 RSS 多域名分发路径而非 sitemap）。验收方
 * 决定这三个字段要在各自的后续包里接上真实运行时效果（`map_dir` 随
 * RSS 包/对齐总表 P2-1、`ads_dir` 随广告位管理包/对齐总表 #25、
 * `html_dir` 随页面缓存预热的多站扩展），18W-1 只落库，不实现行为。
 *
 * **18W-5 已接上 `html_dir` 的运行时效果**：选定模板包
 * （`template_dir`/`mob_template_dir` 解析出的包名）后，本列非空时从
 * `theme/{包名}/{html_dir}/` 下取 Twig 模板，空值仍是包根目录（现状）
 * ——`ThemeRenderer`/`SitePresentationResolver` 消费，详见两者类文档。
 * `ads_dir`/`map_dir` 仍维持 18W-1 的"仅存储"现状，不受本次影响。
 *
 * `status`：0=禁用 1=启用，禁用时其绑定域名一律回落默认站点（与
 * `domain.status=0` 的既有语义对齐）。
 *
 * 不建外键（与全仓库既有风格一致），`domain.bind_id` 指向不存在的
 * `site.id` 由 `DomainService` 写入前显式查存在性校验；本表删除前也由
 * `SiteService` 显式查 `domain` 表是否仍有行绑定本站点，阻止产生悬空
 * 引用。
 *
 * up/down 幂等可逆：`change()` 由 phinx 自动生成对称的逆向 `drop()`。
 */
final class CreateSiteTable extends Migrator
{
    public function change(): void
    {
        $this->table('site', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => '站点属性表（阶段 18W-1，v10 domain.php 域名字符串以外字段）',
        ])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '站点 ID'])
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '站点名称（对应 v10 site_name）'])
            ->addColumn('keywords', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => 'SEO 关键词（对应 v10 site_keywords）'])
            ->addColumn('description', 'string', ['limit' => 300, 'null' => false, 'default' => '', 'comment' => 'SEO 描述（对应 v10 site_description）'])
            ->addColumn('template_dir', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '模板包名，空串＝跟随全局 template.active'])
            ->addColumn('mob_template_dir', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '手机模板包名，空串＝跟随全局 template.mobile_active'])
            ->addColumn('ads_dir', 'string', ['limit' => 190, 'null' => false, 'default' => '', 'comment' => '广告脚本目录名（对应 v10 ads_dir），18W-1 仅存储，运行时效果随广告位管理包生效'])
            ->addColumn('map_dir', 'string', ['limit' => 190, 'null' => false, 'default' => '', 'comment' => 'RSS 多域名分发路径（对应 v10 map_dir，不是 sitemap），18W-1 仅存储，运行时效果随 RSS 包生效'])
            ->addColumn('html_dir', 'string', ['limit' => 190, 'null' => false, 'default' => '', 'comment' => '对应 v10 html_dir（ThinkPHP 模板子目录，v11 无对应概念），18W-1 仅存储，运行时效果随页面缓存预热多站扩展生效'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用，禁用时绑定域名回落默认站点'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
            ->create();
    }
}
