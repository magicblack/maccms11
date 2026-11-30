<?php

declare(strict_types=1);

use think\migration\Migrator;

final class AddExtendToTypeI18n extends Migrator
{
    public function up(): void
    {
        $table = $this->table('type_i18n');
        if (!$table->hasColumn('extend')) {
            $table->addColumn('extend', 'json', [
                'null'    => true,
                'default' => null,
                'comment' => '该语言下的分类扩展字段展示文案',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('type_i18n');
        if ($table->hasColumn('extend')) {
            $table->removeColumn('extend')->update();
        }
    }
}
