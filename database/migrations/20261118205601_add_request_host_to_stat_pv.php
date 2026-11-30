<?php

declare(strict_types=1);

use think\migration\Migrator;

/** ：明细表可能有数千万行，强制 MySQL 8.4 即时 DDL，不能退化成整表复制。 */
final class AddRequestHostToStatPv extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('stat_pv') && !$this->table('stat_pv')->hasColumn('request_host')) {
            $this->execute("ALTER TABLE `stat_pv` ADD COLUMN `request_host` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '请求访问域名（域名解析结果）', ALGORITHM=INSTANT");
        }
    }

    public function down(): void
    {
        if ($this->hasTable('stat_pv') && $this->table('stat_pv')->hasColumn('request_host')) {
            $this->execute('ALTER TABLE `stat_pv` DROP COLUMN `request_host`, ALGORITHM=INSTANT');
        }
    }
}
