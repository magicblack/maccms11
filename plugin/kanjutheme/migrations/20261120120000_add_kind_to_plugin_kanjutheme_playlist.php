<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：片单增加 kind，区分影视片单与午夜片单。 */
final class AddKindToPluginKanjuthemePlaylist extends Migrator
{
    public function up(): void
    {
        $table = $this->table('plugin_kanjutheme_playlist');
        if ($table->hasColumn('kind')) {
            return;
        }
        $table
            ->addColumn('kind', 'string', [
                'limit'   => 10,
                'null'    => false,
                'default' => 'movies',
                'comment' => 'movies|midnight',
                'after'   => 'system_key',
            ])
            ->addIndex(['user_id', 'kind'], ['name' => 'idx_user_kind'])
            ->update();
    }

    public function down(): void
    {
        $table = $this->table('plugin_kanjutheme_playlist');
        if (!$table->hasColumn('kind')) {
            return;
        }
        if ($table->hasIndexByName('idx_user_kind')) {
            $table->removeIndexByName('idx_user_kind');
        }
        $table->removeColumn('kind')->update();
    }
}
