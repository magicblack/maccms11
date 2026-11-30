<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「运维支撑与合规收尾」计划任务包 19U「前台会员中心」：`cash.status`
 * 新增取值 `3`=已撤销（会员自行撤销待审核的提现申请，见
 * `app\common\service\trade\CashService::cancel()` 类文档）。列本身是
 * `tinyinteger unsigned`，取值范围早已容得下 3，这里只是把列注释同步
 * 更新，不改变列类型/长度/默认值/是否可空。
 *
 * 用 `up()`/`down()` 而非 `change()`：`changeColumn` 不能被 phinx 自动
 * 逆向（`Cannot reverse a "ChangeColumn" command`），同
 * `20260918000101_add_card_password_hash_and_content_unlock.php` 的
 * 既定写法。
 */
final class UpdateCashStatusComment extends Migrator
{
    public function up(): void
    {
        $this->table('cash')
            ->changeColumn('status', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '状态 0=待审核 1=已打款 2=已驳回 3=已撤销',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('cash')
            ->changeColumn('status', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '状态 0=待审核 1=已打款 2=已驳回',
            ])
            ->update();
    }
}
