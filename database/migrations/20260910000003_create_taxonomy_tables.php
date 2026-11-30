<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 2），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateTaxonomyTables extends Migrator
{
    public function change(): void
    {
        $this->table('type', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容分类'])
            ->addColumn('id', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '分类 ID'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '分类名称'])
            ->addColumn('en', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => 'URL 别名'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'])
            ->addColumn('pid', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '父分类 ID，0=顶级'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=隐藏 1=显示'])
            ->addColumn('tpl', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '分类页模板'])
            ->addColumn('tpl_list', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '列表页模板'])
            ->addColumn('tpl_detail', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '详情页模板'])
            ->addColumn('tpl_play', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '播放页模板'])
            ->addColumn('tpl_down', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '下载页模板'])
            ->addColumn('seo_key', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO keywords'])
            ->addColumn('seo_des', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO description'])
            ->addColumn('seo_title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO 标题'])
            ->addColumn('union_ids', 'json', ['null' => true, 'default' => null, 'comment' => '联合分类 id 数组（v10 type_union 逗号串）'])
            ->addColumn('extend', 'json', ['null' => true, 'default' => null, 'comment' => '扩展筛选项（v10 type_extend 序列化串）'])
            ->addColumn('logo', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'LOGO 图 URL'])
            ->addColumn('pic', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '分类配图 URL'])
            ->addColumn('jump_url', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '跳转 URL，非空时详情页直接跳转'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['mid', 'status', 'sort'], ['name' => 'idx_mid_status_sort'])
            ->addIndex(['pid'], ['name' => 'idx_pid'])
            ->addIndex(['en'], ['name' => 'idx_en'])
            ->create();

        $this->table('type_i18n', ['id' => false, 'primary_key' => ['type_id', 'lang'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '分类译文'])
            ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'comment' => '分类 ID -> type.id'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'comment' => 'zh-Hans zh-Hant en ja ko de es fr pt'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '该语言下的分类名称'])
            ->addColumn('seo_key', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO keywords'])
            ->addColumn('seo_des', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO description'])
            ->addColumn('seo_title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'SEO 标题'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=机翻未校对 1=人工已校对'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'manual', 'comment' => 'manual|mt'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '译文更新时间'])
            ->create();

        $this->table('tag', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '标签字典（v10 各表 *_tag 逗号串拆出）'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '标签 ID'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '标签名（全局唯一）'])
            ->addColumn('slug', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => 'URL 片段'])
            ->addColumn('use_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被引用次数，内容迁移完后统一重算'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次出现时间'])
            ->addIndex(['name'], ['name' => 'uk_name', 'unique' => true])
            ->addIndex(['use_count'], ['name' => 'idx_use_count'])
            ->create();

        $this->table('content_tag', ['id' => false, 'primary_key' => ['mid', 'rid', 'tag_id'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容-标签关联'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID'])
            ->addColumn('tag_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '标签 ID -> tag.id'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '保留原串中的顺序'])
            ->addIndex(['tag_id', 'mid'], ['name' => 'idx_tag'])
            ->create();

        $this->table('class', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '扩展分类字典（v10 各表 *_class 逗号串拆出）'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '扩展分类 ID'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '扩展分类名'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '所属模块，0=通用'])
            ->addColumn('use_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被引用次数，内容迁移完后统一重算'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次出现时间'])
            ->addIndex(['mid', 'name'], ['name' => 'uk_mid_name', 'unique' => true])
            ->create();

        $this->table('content_class', ['id' => false, 'primary_key' => ['mid', 'rid', 'class_id'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容-扩展分类关联'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID（含义随 mid）'])
            ->addColumn('class_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '扩展分类 ID -> class.id'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '保留原逗号串中的顺序'])
            ->addIndex(['class_id', 'mid'], ['name' => 'idx_class'])
            ->create();

        $this->table('content_relation', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容互关联（v10 *_rel_vod / *_rel_art / topic_rel_* 逗号串拆出）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '关联 ID'])
            ->addColumn('src_mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '来源模块'])
            ->addColumn('src_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '来源内容 ID'])
            ->addColumn('dst_mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '目标模块'])
            ->addColumn('dst_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=仅有名称、迁移时未匹配到实体'])
            ->addColumn('dst_name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '保留 v10 原始名称串中的单项，不丢数据'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '保留原逗号串中的顺序'])
            ->addIndex(['src_mid', 'src_id', 'dst_mid', 'dst_id', 'dst_name'], ['name' => 'uk_rel', 'unique' => true])
            ->addIndex(['dst_mid', 'dst_id'], ['name' => 'idx_dst'])
            ->create();
    }
}
