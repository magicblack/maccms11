<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 午夜片单词元改走核心 {@see \app\common\service\ai\AiMemberQuotaService}，废弃插件余额表。
 */
final class DropKanjuthemeUserQuota extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('plugin_kanjutheme_user_quota')) {
            $this->table('plugin_kanjutheme_user_quota')->drop()->save();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('plugin_kanjutheme_user_quota')) {
            return;
        }
        $this->table('plugin_kanjutheme_user_quota', [
            'id'          => false,
            'primary_key' => 'user_id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：已废弃，请用核心 ai_member_quota_*',
        ])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => 'user.id'])
            ->addColumn('balance', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '剩余词元（废弃）'])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->create();
    }
}
