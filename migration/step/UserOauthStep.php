<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\oauth\OAuthProviderRegistry;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\CollationKey;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use think\facade\Db;

final class UserOauthStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const PROVIDERS = [
        OAuthProviderRegistry::QQ     => 'user_openid_qq',
        OAuthProviderRegistry::WEIXIN => 'user_openid_weixin',
    ];

    private int $chunkSize = 500;

    public function name(): string
    {
        return 'user_oauth';
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        // ：预检时 user 步骤还没写库，「会员可信」取 user 步骤会写入的会员（迁移时它会写入并记账本）。
        $this->guard($report, $this->buildWinners($report, PrecheckLookup::ids('user')));
    }

    public function run(Report $report): void
    {
        $winners = $this->buildWinners($report);
        if (!$this->guard($report, $winners)) {
            return;
        }
        $ledger = new Ledger();
        $cursor = 0;
        while (($rows = $this->fetchSource($cursor)) !== []) {
            $this->tickProgress(count($rows));
            $candidates = $this->candidates($rows, null);
            $weights    = CollationKey::keysBatched(array_column($candidates, 'openid'));
            $items      = [];
            foreach ($candidates as $candidate) {
                $weightKey = $candidate['provider'] . ':' . $weights[$candidate['openid']];
                if (($winners[$weightKey] ?? null) === $candidate['uid']) {
                    $items[] = $candidate;
                }
            }
            try {
                Db::transaction(function () use ($items, $ledger): void {
                    $hashes = [];
                    foreach ($items as $item) {
                        $existing = Db::name('user_oauth')->where('uid', $item['uid'])->where('provider', $item['provider'])->find();
                        if ($existing === null) {
                            $id = (int) Db::name('user_oauth')->insertGetId($item);
                        } else {
                            $id = (int) $existing['id'];
                            if ((string) $existing['openid'] !== $item['openid']) {
                                Db::name('user_oauth')->where('id', $id)->update(['openid' => $item['openid']]);
                            }
                        }
                        $stored = Db::name('user_oauth')->where('id', $id)->find();
                        if ($stored === null) {
                            throw new \RuntimeException('user_oauth 写入后不存在');
                        }
                        $hashes[$item['uid'] . ':' . $item['provider']] = RowHash::compute($this->attributes($stored));
                    }
                    $ledger->tablePutRows($this->name(), $hashes);
                });
            } catch (\Throwable) {
                throw new \RuntimeException('user_oauth 绑定与账本事务失败');
            }
            $cursor = (int) $rows[array_key_last($rows)]['user_id'];
        }
    }

    /**
     * @param array<int, true>|null $plannedUsers 预检时 user 步骤会写入的会员 id；迁移时为 null
     *
     * @return array<string,int>
     */
    private function buildWinners(Report $report, ?array $plannedUsers = null): array
    {
        $winners = [];
        $cursor  = 0;
        while (($rows = $this->fetchSource($cursor)) !== []) {
            $candidates = $this->candidates($rows, $report, $plannedUsers);
            $weights    = CollationKey::keysBatched(array_column($candidates, 'openid'));
            foreach ($candidates as $candidate) {
                $key = $candidate['provider'] . ':' . $weights[$candidate['openid']];
                if (isset($winners[$key])) {
                    $report->warn(
                        $this->name(),
                        ReportCode::USER_OAUTH_OPENID_DUPLICATE,
                        'mac_user',
                        $candidate['uid'],
                        'provider=' . $candidate['provider'] . '; 保留可信 uid=' . $winners[$key] . '，当前绑定跳过；目标唯一约束差异需人工核对'
                    );
                } else {
                    $winners[$key] = $candidate['uid'];
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['user_id'];
        }
        return $winners;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<int, true>|null          $plannedUsers 见 {@see self::buildWinners()}
     * @return array<int,array{uid:int,provider:string,openid:string,created_at:null}>
     */
    private function candidates(array $rows, ?Report $report, ?array $plannedUsers = null): array
    {
        $ids       = array_map('intval', array_column($rows, 'user_id'));
        $trusted   = (new Ledger())->tableGetHashes('user', array_map('strval', $ids));
        $targetIds = array_map('intval', Db::name('user')->whereIn('id', $ids)->column('id'));
        $result    = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            foreach (self::PROVIDERS as $provider => $column) {
                $openid = (string) ($row[$column] ?? '');
                if ($openid === '' || $openid === '0') {
                    continue;
                }
                $plannedTrusted = $plannedUsers !== null                    && isset($plannedUsers[$uid]);
                $ledgerTrusted  = array_key_exists((string) $uid, $trusted) && in_array($uid, $targetIds, true);
                if (!$plannedTrusted && !$ledgerTrusted) {
                    $report?->warn($this->name(), ReportCode::USER_OAUTH_UID_UNTRUSTED, 'mac_user', $uid, 'provider=' . $provider . '; 目标会员不存在或没有可信 user 迁移账本，已跳过');
                    continue;
                }
                if (mb_strlen($openid) > 128) {
                    $report?->warn($this->name(), ReportCode::USER_OAUTH_OPENID_TOO_LONG, 'mac_user', $uid, 'provider=' . $provider . '; 绑定标识超过128字符，已跳过');
                    continue;
                }
                $result[] = ['uid' => $uid, 'provider' => $provider, 'openid' => $openid, 'created_at' => null];
            }
        }
        return $result;
    }

    /** @param array<string,int> $winners */
    private function guard(Report $report, array $winners): bool
    {
        $ledger = new Ledger();
        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), 'mac_user', Db::name('user_oauth')->count() > 0, $ledger->tableIsEmpty($this->name()))) {
            return false;
        }
        $ok     = true;
        $cursor = 0;
        while (($rows = Db::name('user_oauth')->where('id', '>', $cursor)->order('id')->limit($this->chunkSize)->select()->toArray()) !== []) {
            $page    = [];
            $weights = CollationKey::keysBatched(array_map('strval', array_column($rows, 'openid')));
            foreach ($rows as $row) {
                $winnerKey = (string) $row['provider'] . ':' . $weights[(string) $row['openid']];
                if (isset($winners[$winnerKey]) && $winners[$winnerKey] !== (int) $row['uid']) {
                    $report->error(
                        $this->name(),
                        ReportCode::TARGET_CONFLICT,
                        'mac_user',
                        (int) $row['uid'],
                        'provider=' . (string) $row['provider'] . '; 源绑定归属与目标唯一约束冲突，当前 uid=' . (int) $row['uid'] . '，源最小可信 uid=' . $winners[$winnerKey] . '，已整步中止'
                    );
                    $ok = false;
                }
                $page[] = ['key' => $row['uid'] . ':' . $row['provider'], 'id' => (int) $row['id'], 'attributes' => $this->attributes($row)];
            }
            $keys = array_column($page, 'key');
            if (!ChunkedTargetGuard::checkTargetPage($report, $this->name(), 'mac_user', $page, $ledger->tableGetHashes($this->name(), $keys), $this->sourceExists($keys))) {
                $ok = false;
            }
            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }
        $afterKey = '';
        while (($rows = $ledger->tablePageAfter($this->name(), $afterKey, $this->chunkSize)) !== []) {
            $keys         = array_column($rows, 'rkey');
            $targetExists = [];
            $page         = [];
            foreach ($keys as $key) {
                [$uid, $provider]   = array_pad(explode(':', $key, 2), 2, '');
                $targetExists[$key] = Db::name('user_oauth')->where('uid', (int) $uid)->where('provider', $provider)->count() > 0;
                $page[]             = ['key' => $key, 'id' => 'uid=' . (int) $uid . ',provider=' . $provider];
            }
            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), 'mac_user', $page, $this->sourceExists($keys), $targetExists)) {
                $ok = false;
            }
            $afterKey = $rows[array_key_last($rows)]['rkey'];
        }
        return $ok;
    }

    /** @param array<int,string> $keys
     * @return array<string,bool>
     */
    private function sourceExists(array $keys): array
    {
        $ids    = array_map(static fn (string $key): int => (int) explode(':', $key, 2)[0], $keys);
        $rows   = $this->sourceQuery()->whereIn('user_id', $ids)->select()->toArray();
        $exists = [];
        foreach ($this->candidates($rows, null) as $candidate) {
            $exists[$candidate['uid'] . ':' . $candidate['provider']] = true;
        }
        return $exists;
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function attributes(array $row): array
    {
        return ['id' => (int) $row['id'], 'uid' => (int) $row['uid'], 'provider' => (string) $row['provider'], 'openid' => (string) $row['openid'], 'created_at' => $row['created_at']];
    }

    /** @return array<int,array<string,mixed>> */
    private function fetchSource(int $afterId): array
    {
        return $this->sourceQuery()->where('user_id', '>', $afterId)->order('user_id')->limit($this->chunkSize)->select()->toArray();
    }

    private function sourceQuery(): \think\db\Query
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        $query->name('user');
        $columns = array_keys($connection->getFields($query->getTable()));
        $wanted  = array_values(array_intersect(['user_id', ...array_values(self::PROVIDERS)], $columns));
        return $query->field($wanted);
    }
}
