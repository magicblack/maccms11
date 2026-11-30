<?php

declare(strict_types=1);

namespace migration\step;

use migration\support\AnalyticsMap;
use think\facade\Db;

/**
 * 浏览/事件明细的 v10 `session_id`（会话表自增主键）→ v11 `session_id`（会话键）：按分块回查 v10 会话表的 `session_key`，
 * 换算规则同 {@see AnalyticsSessionStep}。会话已不存在的记空并计数。
 */
trait AnalyticsSessionLookup
{
    /** @var array<int, string> v10 会话主键 => v11 会话键（当前分块） */
    private array $sessionKeys = [];

    private int $sessionMissing = 0;

    protected function beforeChunk(array $rows): void
    {
        $ids               = array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) $row['session_id'], $rows))));
        $this->sessionKeys = [];
        if ($ids === []) {
            return;
        }
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int|string, string> $keys */
        $keys = $query->name('analytics_session')->whereIn('session_id', $ids)->column('session_key', 'session_id');
        foreach ($keys as $id => $key) {
            $this->sessionKeys[(int) $id] = AnalyticsMap::sessionKey((string) $key);
        }
    }

    /** v10 会话主键为 0 表示没有会话，不计为缺失。 */
    private function sessionKeyOf(int $v10SessionId): string
    {
        if ($v10SessionId === 0) {
            return '';
        }
        if (!isset($this->sessionKeys[$v10SessionId])) {
            $this->sessionMissing++;

            return '';
        }

        return $this->sessionKeys[$v10SessionId];
    }
}
