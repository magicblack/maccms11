<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」独立审核 P2-1 返工
 * 追加：`cash`（提现申请）此前只记 `audited_at`（审核时间），没有记录
 * `audited_by`（审核管理员）——提现是平台的资金出口，没有经手人记录，
 * 事后无法追责/核对，这是一个真实的审计缺陷，不是为测试而加的列。
 *
 * 不加外键（与全仓库既有风格一致，`admin` 表软引用）；不加索引——目前
 * 没有"按审核人查提现"的查询需求，等真的出现再补。
 */
final class AddAuditedByToCash extends Migrator
{
    public function change(): void
    {
        $this->table('cash')
            ->addColumn('audited_by', 'integer', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '审核管理员 id -> admin.id，0=未审核',
                'after'   => 'audited_at',
            ])
            ->update();
    }
}
