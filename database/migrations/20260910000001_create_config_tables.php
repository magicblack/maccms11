<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 0），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateConfigTables extends Migrator
{
    public function change(): void
    {
        $this->table('config', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '站点配置（v10 配置文件入库，节点无状态的前提）'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '自增主键'])
            ->addColumn('scope', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '配置组：site/user/upload/api/interface/play/connect/email/sms/oss/seo/install …'])
            ->addColumn('name', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '组内键名'])
            ->addColumn('value', 'json', ['null' => true, 'default' => null, 'comment' => '值（标量也以 JSON 存，读取时按 schema 转型）'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '配置项说明，后台表单提示用'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['scope', 'name'], ['name' => 'uk_scope_name', 'unique' => true])
            ->create();

        $this->table('player', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '播放器配置（v10 extra/vodplayer.php）'])
            ->addColumn('id', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '播放器 ID'])
            ->addColumn('code', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '播放器标识，对应 vod_play_source.flag'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '播放器内部名称'])
            ->addColumn('show_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '前台显示名'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=停用 1=启用'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('target', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=当前页 1=新窗口'])
            ->addColumn('parse_url', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '解析接口'])
            ->addColumn('is_parse', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '是否需要解析 0=否 1=是'])
            ->addColumn('tip', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '播放页提示文案'])
            ->addColumn('options', 'json', ['null' => true, 'default' => null, 'comment' => '播放器其余参数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['code'], ['name' => 'uk_code', 'unique' => true])
            ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
            ->create();

        $this->table('play_server', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '播放服务器配置（v10 extra/vodserver.php）'])
            ->addColumn('id', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '播放服务器 ID'])
            ->addColumn('code', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '服务器标识，对应 vod_play_source.server'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '服务器显示名'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=正常'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('options', 'json', ['null' => true, 'default' => null, 'comment' => '其余参数（超时、鉴权等）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['code'], ['name' => 'uk_code', 'unique' => true])
            ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
            ->create();

        $this->table('downloader', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '下载器配置（v10 extra/voddowner.php）'])
            ->addColumn('id', 'smallinteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '下载器 ID'])
            ->addColumn('code', 'string', ['limit' => 30, 'null' => false, 'default' => '', 'comment' => '下载器标识，对应 vod_down_source.flag'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '下载器内部名称'])
            ->addColumn('show_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '前台显示名'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=正常'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('options', 'json', ['null' => true, 'default' => null, 'comment' => '其余参数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['code'], ['name' => 'uk_code', 'unique' => true])
            ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
            ->create();
    }
}
