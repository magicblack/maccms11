<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\util\Clock;
use app\common\util\IpTruncator;
use InvalidArgumentException;
use think\facade\Db;
use think\facade\Lang;
use think\facade\Log;
use Throwable;

final class UserAccessLogPruneService
{
    public const MIN_DAYS               = 1;
    public const MAX_DAYS               = 365;
    public const DEFAULT_DAYS           = 90;
    public const MIN_ANONYMIZE_DAYS     = 0;
    public const MAX_ANONYMIZE_DAYS     = 365;
    public const DEFAULT_ANONYMIZE_DAYS = 30;
    public const MIN_MAX_ROWS           = 100;
    public const MAX_MAX_ROWS           = 50000;
    public const DEFAULT_MAX_ROWS       = 5000;

    private const ANONYMIZE_CHUNK_SIZE = 200;

    public function __construct(private readonly Clock $clock)
    {
    }

    /**
     * @return array{deleted: int, anonymized: int}
     */
    public function prune(int $days, int $anon, int $max): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(Lang::get('user_access_log_prune.days_invalid'));
        }
        if ($anon < self::MIN_ANONYMIZE_DAYS || $anon > self::MAX_ANONYMIZE_DAYS) {
            throw new InvalidArgumentException(Lang::get('user_access_log_prune.anonymize_days_invalid'));
        }

        $anon = min($anon, $days - 1);
        $max  = max(self::MIN_MAX_ROWS, min(self::MAX_MAX_ROWS, $max));
        $now  = (int) $this->clock->now();

        $retainCut  = date('Y-m-d H:i:s', $now - $days * 86400);
        $anonCut    = date('Y-m-d H:i:s', $now - $anon * 86400);
        $deleted    = 0;
        $anonymized = 0;

        try {
            $deleted = Db::name('user_access_log')
                ->where('created_at', '<', $retainCut)
                ->order('created_at', 'asc')
                ->order('id', 'asc')
                ->limit($max)
                ->delete();
        } catch (Throwable $exception) {
            Log::record('user-access-log:prune 删除失败：' . $exception->getMessage(), 'error');
        }

        if ($anon === 0) {
            return ['deleted' => $deleted, 'anonymized' => $anonymized];
        }

        try {
            $rows = Db::name('user_access_log')
                ->field(['id', 'ip'])
                ->where('created_at', '>=', $retainCut)
                ->where('created_at', '<', $anonCut)
                ->where('anonymized', 0)
                ->order('created_at', 'asc')
                ->order('id', 'asc')
                ->limit($max)
                ->select()
                ->toArray();

            foreach (array_chunk($rows, self::ANONYMIZE_CHUNK_SIZE) as $chunk) {
                try {
                    $ipMap = [];
                    $ids   = [];
                    foreach ($chunk as $row) {
                        $id         = (int) $row['id'];
                        $ipMap[$id] = IpTruncator::truncate((string) $row['ip']);
                        $ids[]      = $id;
                    }
                    $anonymized += Db::name('user_access_log')
                        ->whereIn('id', $ids)
                        ->where('created_at', '>=', $retainCut)
                        ->where('created_at', '<', $anonCut)
                        ->where('anonymized', 0)
                        ->update([
                            'ip'         => Db::raw('JSON_UNQUOTE(JSON_EXTRACT(:ip_map, CONCAT(\'$."\', `id`, \'"\')))', ['ip_map' => json_encode((object) $ipMap, JSON_THROW_ON_ERROR)]),
                            'ua'         => '',
                            'anonymized' => 1,
                        ]);
                } catch (Throwable $exception) {
                    Log::record('user-access-log:prune 匿名化批次失败：' . $exception->getMessage(), 'error');
                }
            }
        } catch (Throwable $exception) {
            Log::record('user-access-log:prune 匿名化查询失败：' . $exception->getMessage(), 'error');
        }

        return ['deleted' => $deleted, 'anonymized' => $anonymized];
    }
}
