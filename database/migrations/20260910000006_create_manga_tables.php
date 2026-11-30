<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 5），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateMangaTables extends Migrator
{
    public function change(): void
    {
        $this->table('manga', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '漫画主表'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '漫画 ID'])
            ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '主分类 ID -> type.id'])
            ->addColumn('type_id_1', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '父分类 ID，冗余便于按父类筛选'])
            ->addColumn('group_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '可见会员组 ID -> user_group.id'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '漫画名称'])
            ->addColumn('sub', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '副标题'])
            ->addColumn('en', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '英文名/URL 别名'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '状态 0=待审 1=已审'])
            ->addColumn('letter', 'char', ['limit' => 1, 'null' => false, 'default' => '', 'comment' => '名称首字母，用于字母索引'])
            ->addColumn('color', 'string', ['limit' => 6, 'null' => false, 'default' => '', 'comment' => '标题颜色（6 位十六进制，不含 #）'])
            ->addColumn('source_name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '来源（v10 manga_from）'])
            ->addColumn('author', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '作者'])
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
            ->addColumn('points_detail', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '每章所需积分'])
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
            ->addColumn('content', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '详细介绍（HTML）'])
            ->addColumn('serial', 'string', ['limit' => 20, 'null' => false, 'default' => '0', 'comment' => '连载状态文本，如「更新至 12 集」'])
            ->addColumn('total', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '总章节数'])
            ->addColumn('chapter_from', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '章节来源标识'])
            ->addColumn('age_rating', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0全年龄 1=12+ 2=18+'])
            ->addColumn('orientation', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '1左到右 2右到左 3垂直'])
            ->addColumn('is_vip', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '是否 VIP 专享 0=否 1=是'])
            ->addColumn('copyright_info', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '版权声明文本'])
            ->addColumn('hits_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近点击时间'])
            ->addColumn('made_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '静态页生成时间'])
            ->addColumn('last_chapter_at', 'datetime', ['null' => true, 'default' => null, 'comment' => 'v10 manga_last_update_time'])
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

        $this->table('manga_i18n', ['id' => false, 'primary_key' => ['manga_id', 'lang'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '漫画译文'])
            ->addColumn('manga_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '漫画 ID -> manga.id'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'comment' => '语言代码 zh-Hans/zh-Hant/en/ja/ko/de/es/fr/pt'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的漫画名'])
            ->addColumn('sub', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的副标题'])
            ->addColumn('blurb', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该语言下的简介'])
            ->addColumn('remarks', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '该语言下的备注'])
            ->addColumn('content', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '该语言下的详细介绍'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '译文状态 0=机翻未校对 1=人工已校对'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'manual', 'comment' => '译文来源 manual=人工 mt=机器翻译'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '译文更新时间'])
            ->addIndex(['lang', 'name'], ['name' => 'idx_lang_name', 'limit' => ['name' => 64]])
            ->create();

        $this->table('manga_chapter', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '漫画章节（v10 manga_chapter_url 长文本拆出）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '章节 ID'])
            ->addColumn('manga_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '漫画 ID -> manga.id'])
            ->addColumn('sid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '来源线路序号（与阅读记录 ulog 的 sid 对齐）'])
            ->addColumn('nid', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '章节序号'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '章节名，如「第 12 话」'])
            ->addColumn('url', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '章节地址；图片清单在 pages'])
            ->addColumn('pages', 'json', ['null' => true, 'default' => null, 'comment' => '图片 URL 数组，采集或手工录入后填充'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '入库时间'])
            ->addIndex(['manga_id', 'sid', 'nid'], ['name' => 'uk_manga_sid_nid', 'unique' => true])
            ->create();
    }
}
