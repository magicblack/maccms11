<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 会员访问风控日志关联研判（阶段 19「运维支撑与合规收尾」计划任务包
 * 19S，对应 v10 `UserAccessLog::info()`）。给定一个会员，回答"这个账号
 * 最近还跟哪些账号共用过 IP/设备指纹""这个账号最近用过哪些 IP、有没有被
 * 封禁"这两类研判问题，供人工识别小号/撞库。**只读**——`ban()`/`unban()`
 * 已由既有 `IpBlockService::create()`/`revoke()` 覆盖，本类不重复实现。
 *
 * **数据源**：`user_access_log`（阶段 7 建表，`UserAuthService`/
 * `UserRecordService` 经 `UserAccessLogFlusher` 异步落库），**不是**
 * `access_anomaly`（`AnomalyDetector` 周期性写入的"已聚合异常事件"，
 * 阶段 17D，`AccessAnomalyService` 消费）——两张表是完全不同的概念，全仓
 * 审计确认此前没有任何后台端点消费过 `user_access_log`，本类是第一个。
 *
 * **匿名化**（`user_access_log.anonymized`）：IP 维度的关联比对排除已
 * 匿名化的行（`ip` 列在匿名化后只剩 /24 网段，同网段大量不相关账号会
 * 制造大量假阳性关联）；UA 指纹维度**不**排除——`ua_hash` 匿名化后仍然
 * 保留原值（`user_access_log` 迁移注释"用于关联比对"正是为了这个场景），
 * 与 v10 `relatedAccounts()` 的既有口径一致。
 *
 * **候选与结果规模上限**：同 v10 `relatedAccounts()`/`relatedIps()`——
 * 候选 IP/UA 各上限 200 个、关联账号结果上限 1000 个、关联 IP 结果上限
 * 200 条，避免长期活跃账号在没有分页的只读研判视图上拖出过大的结果集。
 */
final class AccessRelationService
{
    /** `related_accounts` 的时间窗口（天），同 v10 `relatedAccounts($uid, 7)`。 */
    private const RELATED_ACCOUNTS_WINDOW_DAYS = 7;

    /** `related_ips` 的时间窗口（天），同 v10 `relatedIps($uid, 30)`。 */
    private const RELATED_IPS_WINDOW_DAYS = 30;

    private const MAX_CANDIDATE_IPS_OR_UAS = 200;
    private const MAX_RELATED_ACCOUNTS     = 1000;
    private const MAX_RELATED_IPS          = 200;

    public function __construct(private readonly IpBlockService $ipBlockService)
    {
    }

    /**
     * `GET /admin/users/{id}/access-relations`。
     *
     * @return array{user_id: int, name: string, related_accounts: array<int, array<string, mixed>>, related_ips: array<int, array<string, mixed>>}
     *
     * @throws ApiException not_found
     */
    public function relatedForUser(int $userId): array
    {
        /** @var string|null $name */
        $name = Db::name('user')->where('id', $userId)->value('name');
        if ($name === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return [
            'user_id'          => $userId,
            'name'             => (string) $name,
            'related_accounts' => $this->relatedAccounts($userId),
            'related_ips'      => $this->relatedIps($userId),
        ];
    }

    /**
     * 同 IP（排除匿名化行）或同 UA 指纹（不排除匿名化）关联到的其它账号，
     * `via` 标 `ip`/`ua`/`both`。
     *
     * @return array<int, array{user_id: int, name: string, via: string}>
     */
    private function relatedAccounts(int $userId): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . self::RELATED_ACCOUNTS_WINDOW_DAYS . ' days'));

        /** @var \think\db\Query $ipQuery */
        $ipQuery = Db::name('user_access_log');
        /** @var array<int, string> $ips */
        $ips = $ipQuery
            ->where('user_id', $userId)->where('created_at', '>=', $cutoff)
            ->where('ip', '<>', '')->where('anonymized', 0)
            ->group('ip')->limit(self::MAX_CANDIDATE_IPS_OR_UAS)->column('ip');

        /** @var \think\db\Query $uaQuery */
        $uaQuery = Db::name('user_access_log');
        /** @var array<int, string> $uaHashes */
        $uaHashes = $uaQuery
            ->where('user_id', $userId)->where('created_at', '>=', $cutoff)
            ->where('ua_hash', '<>', '')
            ->group('ua_hash')->limit(self::MAX_CANDIDATE_IPS_OR_UAS)->column('ua_hash');

        /** @var array<int, string> $via user_id => 'ip'|'ua'|'both' */
        $via = [];

        if ($ips !== []) {
            /** @var \think\db\Query $relatedByIpQuery */
            $relatedByIpQuery = Db::name('user_access_log');
            /** @var array<int, int> $userIds */
            $userIds = array_map('intval', $relatedByIpQuery
                ->whereIn('ip', $ips)
                ->where('created_at', '>=', $cutoff)
                ->where('anonymized', 0)
                ->where('user_id', '<>', $userId)->where('user_id', '>', 0)
                ->group('user_id')->limit(self::MAX_RELATED_ACCOUNTS)->column('user_id'));
            foreach ($userIds as $relatedUserId) {
                $via[$relatedUserId] = 'ip';
            }
        }

        if ($uaHashes !== []) {
            /** @var \think\db\Query $relatedByUaQuery */
            $relatedByUaQuery = Db::name('user_access_log');
            /** @var array<int, int> $userIds */
            $userIds = array_map('intval', $relatedByUaQuery
                ->whereIn('ua_hash', $uaHashes)
                ->where('created_at', '>=', $cutoff)
                ->where('user_id', '<>', $userId)->where('user_id', '>', 0)
                ->group('user_id')->limit(self::MAX_RELATED_ACCOUNTS)->column('user_id'));
            foreach ($userIds as $relatedUserId) {
                $via[$relatedUserId] = array_key_exists($relatedUserId, $via) ? 'both' : 'ua';
            }
        }

        if ($via === []) {
            return [];
        }

        $relatedUserIds = array_slice(array_keys($via), 0, self::MAX_RELATED_ACCOUNTS);

        /** @var array<int, array{id: int, name: string}> $rows */
        $rows = Db::name('user')->whereIn('id', $relatedUserIds)->field(['id', 'name'])->select()->toArray();

        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        $result = [];
        foreach ($relatedUserIds as $relatedUserId) {
            if (!array_key_exists($relatedUserId, $names)) {
                // 理论上不会发生：user_access_log.user_id 只在登录成功等
                // 场景写入真实存在的会员；防御性跳过，不让一条脏数据搞垮
                // 整个只读研判视图。
                continue;
            }
            $result[] = [
                'user_id' => $relatedUserId,
                'name'    => $names[$relatedUserId],
                'via'     => $via[$relatedUserId],
            ];
        }

        return $result;
    }

    /**
     * 目标会员近 30 天用过的全部 IP（排除匿名化行），按最近使用时间倒序（同 v10 `relatedIps()` 的
     * `last_time desc`，），附封禁状态与生效封禁行 id（读库，与风控日志列表 `is_banned` 同口径，
     * 一次查询）。
     *
     * @return array<int, array{ip: string, count: int, last_seen_at: string, is_blocked: bool, ip_block_id: int|null}>
     */
    private function relatedIps(int $userId): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . self::RELATED_IPS_WINDOW_DAYS . ' days'));

        /** @var \think\db\Query $query */
        $query = Db::name('user_access_log');
        /** @var array<int, array{ip: string, cnt: int|string, last_seen: string}> $rows */
        $rows = $query
            ->field(['ip', 'count(*) as cnt', 'max(created_at) as last_seen'])
            ->where('user_id', $userId)->where('created_at', '>=', $cutoff)
            ->where('ip', '<>', '')->where('anonymized', 0)
            ->group('ip')->order('last_seen', 'desc')
            ->limit(self::MAX_RELATED_IPS)->select()->toArray();

        $blocked = $this->ipBlockService->activeBlockIdsFor(array_map(static fn (array $row): string => (string) $row['ip'], $rows));

        return array_map(static fn (array $row): array => [
            'ip'           => (string) $row['ip'],
            'count'        => (int) $row['cnt'],
            'last_seen_at' => (string) $row['last_seen'],
            'is_blocked'   => isset($blocked[(string) $row['ip']]),
            'ip_block_id'  => $blocked[(string) $row['ip']] ?? null,
        ], $rows);
    }
}
