<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 12），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateSearchSeoAiTables extends Migrator
{
    public function change(): void
    {
        $this->table('search_query_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '前台搜索关键词日志'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '日志 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=游客'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '搜索模块 1=vod 2=art 12=manga'])
            ->addColumn('keyword', 'string', ['limit' => 128, 'null' => false, 'default' => '', 'comment' => '搜索关键词'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => '搜索发生的语言前缀'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '搜索时间'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->addIndex(['keyword'], ['name' => 'idx_keyword', 'limit' => ['keyword' => 32]])
            ->addIndex(['created_at'], ['name' => 'idx_time'])
            ->create();

        $this->table('seo_ai_result', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI SEO 生成结果'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '结果 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容模块'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID'])
            ->addColumn('obj_uuid', 'char', ['limit' => 36, 'null' => false, 'default' => '', 'comment' => '内容 UUID，兼容 v10 按 uuid 定位'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => '生成语种，空=站点默认'])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '生成的 SEO 标题'])
            ->addColumn('keywords', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '生成的 keywords'])
            ->addColumn('description', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '生成的 description'])
            ->addColumn('provider', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => 'AI 服务商标识'])
            ->addColumn('model', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => 'AI 模型名'])
            ->addColumn('source_hash', 'char', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '源文本 SHA1，用于变更检测'])
            ->addColumn('error', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '生成失败原因'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=待生成 1=已生成 2=已采纳 3=失败'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次生成时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['mid', 'rid', 'lang'], ['name' => 'uk_obj_lang', 'unique' => true])
            ->addIndex(['mid', 'obj_uuid'], ['name' => 'idx_uuid'])
            ->addIndex(['updated_at'], ['name' => 'idx_updated'])
            ->create();

        $this->table('seo_script', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '第三方统计脚本'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '脚本 ID'])
            ->addColumn('name', 'string', ['limit' => 50, 'null' => false, 'default' => '', 'comment' => '脚本名称（唯一）'])
            ->addColumn('content', 'text', ['null' => true, 'default' => null, 'comment' => '脚本内容，原样输出到页面'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=停用 1=启用'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
            ->addIndex(['name'], ['name' => 'uk_name', 'unique' => true])
            ->create();

        $this->table('content_ai_annotation', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容 AI 标注待采纳队列'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '标注 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容模块'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID'])
            ->addColumn('tags', 'json', ['null' => true, 'default' => null, 'comment' => 'AI 建议标签数组（v10 逗号串）'])
            ->addColumn('summary', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => 'AI 建议摘要'])
            ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'AI 建议分类'])
            ->addColumn('confidence', 'decimal', ['precision' => 4, 'scale' => 3, 'signed' => false, 'null' => false, 'default' => '0.000', 'comment' => '模型自评置信度 0-1'])
            ->addColumn('source_hash', 'char', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '源文本 SHA1，用于变更检测'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0待采纳 1已采纳 2已拒绝 3生成失败'])
            ->addColumn('provider', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => 'AI 服务商标识'])
            ->addColumn('model', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => 'AI 模型名'])
            ->addColumn('error_msg', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '生成失败原因'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次生成时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['mid', 'rid'], ['name' => 'uk_obj', 'unique' => true])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['updated_at'], ['name' => 'idx_updated'])
            ->create();

        $this->table('content_quality', ['id' => false, 'primary_key' => ['mid', 'rid'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容质量分（v10 代理键去掉）'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID'])
            ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容分类 ID，冗余便于按类分析'])
            ->addColumn('score_total', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '综合质量分'])
            ->addColumn('score_behavior', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '行为分（播放/停留）'])
            ->addColumn('score_interact', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '互动分（评论/收藏/分享）'])
            ->addColumn('score_complete', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '完整度分（资料齐全度）'])
            ->addColumn('score_fresh', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '新鲜度分'])
            ->addColumn('is_cold_start', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '是否冷启动内容 0=否 1=是'])
            ->addColumn('calc_date', 'date', ['null' => true, 'default' => null, 'comment' => '计算日期'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次计算时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近重算时间'])
            ->addIndex(['mid', 'score_total'], ['name' => 'idx_score'])
            ->addIndex(['type_id'], ['name' => 'idx_type'])
            ->create();
    }
}
