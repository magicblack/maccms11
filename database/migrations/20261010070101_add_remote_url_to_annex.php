<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：上传驱动推送成功后，annex 行记下驱动返回的远端地址（v10 驱动把文件推到 FTP/七牛等，内容里存的是驱动地址）。
 * 秒传命中已推送过的行时直接复用这个地址，不重推（`keep_local=false` 时对象存储副本已删）。可空：没有驱动的上传不写。
 * up/down 各自先判断列是否存在，重复执行不出错。
 */
final class AddRemoteUrlToAnnex extends Migrator
{
    public function up(): void
    {
        $table = $this->table('annex');
        if (!$table->hasColumn('remote_url')) {
            $table->addColumn('remote_url', 'string', [
                'limit'   => 1024,
                'null'    => true,
                'default' => null,
                'comment' => '上传驱动返回的远端地址（upload.mode 为驱动时），NULL=只在对象存储',
                'after'   => 'path',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('annex');
        if ($table->hasColumn('remote_url')) {
            $table->removeColumn('remote_url')->update();
        }
    }
}
