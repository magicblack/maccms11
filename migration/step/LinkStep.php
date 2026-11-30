<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\CacheKey;
use migration\Report;
use migration\Step;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

final class LinkStep implements Step
{
    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'link';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report, $this->prepare());
    }

    public function run(Report $report): void
    {
        $prepared = $this->prepare();
        if (!$this->guard($report, $prepared)) {
            return;
        }
        Db::transaction(function () use ($prepared): void {
            $hashes = [];
            foreach ($prepared as $item) {
                /** @var \think\db\Query $query */
                $query = Db::name('link');
                $query->duplicate(array_diff(array_keys($item['attributes']), ['id']))->insert($item['attributes']);
                $hashes[(string) $item['id']] = RowHash::compute($item['attributes']);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });
        $this->cacheKey->bumpDomain('link');
    }

    /** @return array<int, array{id: int, attributes: array<string, mixed>}> */
    private function prepare(): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $rows       = $connection->newQuery()->name('link')->select()->toArray();
        $prepared   = [];
        foreach ($rows as $row) {
            $prepared[] = ['id' => (int) $row['link_id'], 'attributes' => [
                'id'         => (int) $row['link_id'], 'type' => (int) $row['link_type'], 'name' => (string) $row['link_name'],
                'sort'       => (int) $row['link_sort'], 'url' => (string) $row['link_url'], 'logo' => (string) $row['link_logo'], 'status' => 1,
                'created_at' => Convert::unixToDatetime((int) $row['link_add_time']), 'updated_at' => Convert::unixToDatetime((int) $row['link_time']),
            ]];
        }
        return $prepared;
    }

    /** @param array<int, array{id: int, attributes: array<string, mixed>}> $prepared */
    private function guard(Report $report, array $prepared = []): bool
    {
        $existing = Db::name('link')->select()->toArray();
        $targets  = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'key' => null, 'attributes' => $r], $existing);
        $incoming = array_map(static fn (array $r): array => ['id' => $r['id'], 'key' => null], $prepared);
        return (new TargetGuard())->check($report, $this->name(), 'mac_link', array_column($incoming, 'id'), $targets, $incoming);
    }
}
