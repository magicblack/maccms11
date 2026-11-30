<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 4），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateArtTables extends Migrator
{
    public function change(): void
    {
        $this->table('art', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '文章/小说主表'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '文章 ID'])
            ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '主分类 ID -> type.id'])
            ->addColumn('type_id_1', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '父分类 ID，冗余便于按父类筛选'])
            ->addColumn('group_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '可见会员组 ID -> user_group.id'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '文章标题'])
            ->addColumn('sub', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '副标题'])
            ->addColumn('en', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '英文名/URL 别名'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '状态 0=待审 1=已审'])
            ->addColumn('letter', 'char', ['limit' => 1, 'null' => false, 'default' => '', 'comment' => '名称首字母，用于字母索引'])
            ->addColumn('color', 'string', ['limit' => 6, 'null' => false, 'default' => '', 'comment' => '标题颜色（6 位十六进制，不含 #）'])
            ->addColumn('source_name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '来源（v10 art_from）'])
            ->addColumn('author', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '作者'])
            ->addColumn('pic', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '封面图 URL'])
            ->addColumn('pic_thumb', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '缩略图 URL'])
            ->addColumn('pic_slide', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '幻灯图 URL'])
            ->addColumn('pic_screenshot', 'json', ['null' => true, 'default' => null, 'comment' => '截图 URL 数组'])
            ->addColumn('blurb', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '简介'])
            ->addColumn('remarks', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '备注（如「更新至第 12 集」）'])
            ->addColumn('jump_url', 'string', ['limit' => 150, 'null' => false, 'default' => '', 'comment' => '跳转 URL，非空时详情页直接跳转'])
            ->addColumn('tpl', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '独立模板文件名，空=用分类/全局模板'])
            ->addColumn('level', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '推荐级别 0=不推荐，数值越大越靠前'])
            ->addColumn('is_locked', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '锁定 0=否 1=是（采集不覆盖）'])
            ->addColumn('points', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '查看所需积分'])
            ->addColumn('points_detail', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '查看分页正文所需积分'])
            ->addColumn('up', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '顶（赞）数'])
            ->addColumn('down', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '踩数'])
            ->addColumn('hits', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '总点击量'])
            ->addColumn('hits_day', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '日点击量（定时任务清零）'])
            ->addColumn('hits_week', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '周点击量（定时任务清零）'])
            ->addColumn('hits_month', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '月点击量（定时任务清零）'])
            ->addColumn('score', 'decimal', ['precision' => 3, 'scale' => 1, 'signed' => false, 'null' => false, 'default' => '0.0', 'comment' => '平均评分 0.0-10.0'])
            ->addColumn('score_all', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '评分总和'])
            ->addColumn('score_num', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '评分人次'])
            ->addColumn('pwd', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '访问密码，空=不需要'])
            ->addColumn('pwd_url', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '密码验证页 URL'])
            ->addColumn('title', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '分页小节标题（v10 art_title）'])
            ->addColumn('note', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '编者按/摘要备注'])
            ->addColumn('content', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '详细介绍（HTML）'])
            ->addColumn('hits_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近点击时间'])
            ->addColumn('made_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '静态页生成时间'])
            ->addColumn('recycled_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '进回收站时间，NULL=正常'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '入库时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '内容更新时间'])
            ->addIndex(['type_id', 'status', 'updated_at'], ['name' => 'idx_list'])
            ->addIndex(['type_id_1', 'status', 'updated_at'], ['name' => 'idx_type1'])
            ->addIndex(['level', 'status', 'updated_at'], ['name' => 'idx_level'])
            ->addIndex(['status', 'hits'], ['name' => 'idx_hits'])
            ->addIndex(['status', 'hits_day'], ['name' => 'idx_hits_day'])
            ->addIndex(['status', 'hits_week'], ['name' => 'idx_hits_week'])
            ->addIndex(['status', 'hits_month'], ['name' => 'idx_hits_month'])
            ->addIndex(['created_at'], ['name' => 'idx_created'])
            ->addIndex(['name'], ['name' => 'idx_name', 'limit' => ['name' => 64]])
            ->addIndex(['letter'], ['name' => 'idx_letter'])
            ->addIndex(['recycled_at'], ['name' => 'idx_recycle'])
            ->create();

        $this->table('art_i18n', ['id' => false, 'primary_key' => ['art_id', 'lang'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '文章译文（v10 mac_content_lang content_type=art）'])
            ->addColumn('art_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '文章 ID -> art.id'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'comment' => '语言代码 zh-Hans/zh-Hant/en/ja/ko/de/es/fr/pt'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的标题'])
            ->addColumn('sub', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的副标题'])
            ->addColumn('blurb', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的简介'])
            ->addColumn('remarks', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '该语言下的备注'])
            ->addColumn('content', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '该语言下的正文'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '译文状态 0=机翻未校对 1=人工已校对'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'manual', 'comment' => '译文来源 manual=人工 mt=机器翻译'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '译文更新时间'])
            ->addIndex(['lang', 'name'], ['name' => 'idx_lang_name', 'limit' => ['name' => 64]])
            ->create();
    }
}
