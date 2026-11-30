<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\trade\CardSecretCipher;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_card` → `card`。保留 `card_id`。
 *
 * - `card_pwd`：v10 存明文（`Card.php:88,133`），v11 存 sha256（`CardService::redeem()` 比对 `hash('sha256', 输入)`），迁移写 sha256，
 *   否则迁入的卡全部无法兑换（计划偏离 #1，安全）。 起另把明文加密写进 `encrypted_password`
 *   （{@see CardSecretCipher}），商城 `card_mode=assign` 过户时要把口令交给会员。重跑时目标行已有的密文解出来仍是这个口令就沿用，
 *   行不变；预检（`precheck`）不加密——加密第一次会生成并写入密钥，预检不写库。
 * - `card.no` 有唯一索引、v10 `card_no` 没有：源库有重复卡号时 error、整步不写。
 */
final class CardStep extends IdKeyedCopyStep
{
    private bool $dryRun = false;

    /** @var array<int, string|null> 当前分块目标行已有的 `encrypted_password`（按 id） */
    private array $existing = [];

    public function __construct(private readonly CardSecretCipher $cipher)
    {
    }

    protected function prepare(): void
    {
        $this->dryRun = false;
    }

    protected function preparePrecheck(): void
    {
        $this->dryRun = true;
    }

    protected function beforeChunk(array $rows): void
    {
        /** @var array<int, string|null> $existing */
        $existing       = $this->dryRun ? [] : Db::name('card')->whereIn('id', array_map(static fn (array $row): int => (int) $row['card_id'], $rows))->column('encrypted_password', 'id');
        $this->existing = $existing;
    }

    public function name(): string
    {
        return 'card';
    }

    protected function sourceTable(): string
    {
        return 'card';
    }

    protected function sourceIdColumn(): string
    {
        return 'card_id';
    }

    protected function targetTable(): string
    {
        return 'card';
    }

    protected function sourceCheck(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{card_no: string, n: int|string}> $dups */
        $dups = $query->name('card')->field('card_no, COUNT(*) AS n')->group('card_no')->having('COUNT(*) > 1')->select()->toArray();
        foreach ($dups as $dup) {
            $report->error($this->name(), ReportCode::CARD_NO_DUPLICATE, 'mac_card', (string) $dup['card_no'], "card_no 在源库出现 {$dup['n']} 次，v11 card.no 唯一，本步骤不写入任何行");
        }

        return $dups === [];
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'       => (int) $row['card_id'],
            'no'       => (string) $row['card_no'],
            'password' => hash('sha256', (string) $row['card_pwd']),
            // v10 口令为空串时不存密文（没有可交给会员的口令），同列默认 NULL。
            'encrypted_password' => (string) $row['card_pwd'] === '' || $this->dryRun ? null : $this->cipher->encryptReusing((string) $row['card_pwd'], $this->existing[(int) $row['card_id']] ?? null),
            'money'              => number_format((float) $row['card_money'], 2, '.', ''),
            'points'             => (int) $row['card_points'],
            'use_status'         => (int) $row['card_use_status'],
            'sale_status'        => (int) $row['card_sale_status'],
            'user_id'            => (int) $row['user_id'],
            'used_at'            => Convert::unixToDatetime((int) $row['card_use_time']),
            'created_at'         => Convert::unixToDatetime((int) $row['card_add_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'                 => (int) $row['id'],
            'no'                 => (string) $row['no'],
            'password'           => (string) $row['password'],
            'encrypted_password' => $row['encrypted_password'] === null ? null : (string) $row['encrypted_password'],
            'money'              => number_format((float) $row['money'], 2, '.', ''),
            'points'             => (int) $row['points'],
            'use_status'         => (int) $row['use_status'],
            'sale_status'        => (int) $row['sale_status'],
            'user_id'            => (int) $row['user_id'],
            'used_at'            => $row['used_at']    === null ? null : (string) $row['used_at'],
            'created_at'         => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
