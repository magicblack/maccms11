<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 10），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateSocialTables extends Migrator
{
    public function change(): void
    {
        $this->table('comment', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '评论'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '评论 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID（含义随 mid）'])
            ->addColumn('pid', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '父评论'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=待审/屏蔽 1=正常'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '游客昵称快照'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP（IPv4/IPv6）'])
            ->addColumn('content', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => '评论正文'])
            ->addColumn('up', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '点赞数'])
            ->addColumn('down', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '点踩数'])
            ->addColumn('reply_count', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '子回复数'])
            ->addColumn('report', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被举报次数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发表时间'])
            ->addIndex(['mid', 'rid', 'status', 'created_at'], ['name' => 'idx_obj_time'])
            ->addIndex(['pid'], ['name' => 'idx_pid'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('gbook', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '留言板'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '留言 ID'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '留言板分区'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=游客'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=待审/屏蔽 1=正常'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '留言人昵称快照'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP（IPv4/IPv6）'])
            ->addColumn('content', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => '留言正文'])
            ->addColumn('reply', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => '管理员回复内容'])
            ->addColumn('replied_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '回复时间'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '留言时间'])
            ->addIndex(['rid', 'status', 'created_at'], ['name' => 'idx_rid_time'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();

        $this->table('danmaku', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '弹幕'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '弹幕 ID'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '影片 ID -> vod.id'])
            ->addColumn('sid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '播放线路序号'])
            ->addColumn('nid', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '集序号'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=游客'])
            ->addColumn('user_name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '昵称快照'])
            ->addColumn('play_time', 'float', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '出现的影片时间点(秒)'])
            ->addColumn('type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0滚动 1顶部 2底部'])
            ->addColumn('color', 'string', ['limit' => 10, 'null' => false, 'default' => '#FFFFFF', 'comment' => '字体颜色（含 #）'])
            ->addColumn('text', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '弹幕内容'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP（IPv4/IPv6）'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=屏蔽 1=正常'])
            ->addColumn('report', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被举报次数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发送时间'])
            ->addIndex(['vod_id', 'sid', 'nid', 'status'], ['name' => 'idx_episode'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('chat_message', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '聊天室消息（v10 mac_chatroom；实时扇出改 SSE + Redis Pub/Sub）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '消息 ID'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '房间=影片'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=游客'])
            ->addColumn('user_name', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '昵称快照'])
            ->addColumn('content', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '消息正文'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP（IPv4/IPv6）'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=屏蔽 1=正常'])
            ->addColumn('report', 'mediuminteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被举报次数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发送时间'])
            ->addIndex(['vod_id', 'id'], ['name' => 'idx_room_id'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->create();

        $this->table('dynamic', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '用户动态流（v10 mac_dynamics）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '动态 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '行为人'])
            ->addColumn('type', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => 'fav/comment/reply/follow/share/danmaku/chat'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联内容模块，关注/私信类为 0'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联内容 ID'])
            ->addColumn('pid', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联父 ID，如被回复的评论 ID'])
            ->addColumn('text', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '动态摘要文本'])
            ->addColumn('extra', 'json', ['null' => true, 'default' => null, 'comment' => '扩展信息'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发生时间'])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
            ->addIndex(['mid', 'rid'], ['name' => 'idx_obj'])
            ->addIndex(['type', 'created_at'], ['name' => 'idx_type_time'])
            ->create();

        $this->table('share_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容分享日志'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '分享 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID（含义随 mid）'])
            ->addColumn('platform', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '分享平台 weixin/qq/weibo/douyin 等'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源 IP（IPv4/IPv6）'])
            ->addColumn('share_date', 'date', ['null' => false, 'comment' => '按天去重（v10 share_day Ymd 整数）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '分享时间'])
            ->addIndex(['user_id', 'mid', 'rid', 'share_date'], ['name' => 'uk_user_content_day', 'unique' => true])
            ->addIndex(['mid', 'rid'], ['name' => 'idx_obj'])
            ->addIndex(['created_at'], ['name' => 'idx_created'])
            ->create();
    }
}
