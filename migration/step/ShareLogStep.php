<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_share_log` → `share_log`。保留 `share_id`；`share_day`（Ymd 整数）转 `share_date`。
 *
 * `share_day` 不是合法日期时回退到 `share_time` 所在日期（v10 写入时就是 `date('Ymd', share_time)`，`common/model/ShareLog.php:98`），
 * 再不行落 `1970-01-01`（v11 列 NOT NULL），记 warn。v10 与 v11 在 `(user_id, mid, rid, 日期)` 上都有唯一键，只有回退的行可能撞键：
 * {@see self::sourceCheck()} 预先算出回退日期并比对，撞键报 error、整步不写。
 *
 * ：在线升级而来的 v10（`data/update/database.php:712`，表已存在就不再补列）的 `mac_share_log` 没有 `share_day`，
 * 也没有按天唯一键。这种形态按 `share_time` 的日期得出 `share_date`；同一会员同一天对同一内容的多条只迁 `share_id` 最小的一条
 * （v10 新版 `ShareLog::saveData()` 按天去重，当天第二次分享不写库），其余经 {@see self::sourceScope()} 排除在迁移范围外，
 * 汇总报一条 `share_log_same_day_skipped`。排除在范围外而不是丢弃，重跑时覆盖保护才不会把它们当成「目标被删」。
 */
final class ShareLogStep extends IdKeyedCopyStep
{
    private const CHUNK = 2000;

    /** 报告里列出的被跳过 `share_id` 样例上限 */
    private const SKIPPED_SAMPLE = 20;

    /** 源表是否有 `share_day`（全新安装形态）；{@see self::sourceCheck()} 里探测 */
    private bool $hasShareDay = true;

    /** @var list<int> 在线升级形态下同日重复、不迁的 `share_id` */
    private array $sameDaySkipped = [];

    public function name(): string
    {
        return 'share_log';
    }

    protected function sourceTable(): string
    {
        return 'share_log';
    }

    protected function sourceIdColumn(): string
    {
        return 'share_id';
    }

    protected function targetTable(): string
    {
        return 'share_log';
    }

    /**
     * @return array{0: string, 1: bool} [Y-m-d, 是否回退]
     */
    private static function shareDate(int $day, int $time): array
    {
        $y = intdiv($day, 10000);
        $m = intdiv($day, 100) % 100;
        $d = $day              % 100;
        if ($day >= 10000101 && $day <= 99991231 && checkdate($m, $d, $y)) {
            return [sprintf('%04d-%02d-%02d', $y, $m, $d), false];
        }

        return [$time > 0 ? date('Y-m-d', $time) : '1970-01-01', true];
    }

    protected function sourceScope(\think\db\Query $query): void
    {
        if ($this->sameDaySkipped !== []) {
            $query->whereNotIn('share_id', $this->sameDaySkipped);
        }
    }

    protected function sourceCheck(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');

        /** @var \think\db\Query $probe */
        $probe             = $connection->newQuery();
        $this->hasShareDay = in_array('share_day', $probe->name('share_log')->getTableFields(), true);
        if (!$this->hasShareDay) {
            $this->collectSameDaySkipped($connection, $report);

            return true;
        }
        $this->sameDaySkipped = [];

        $ok     = true;
        $seen   = [];
        $cursor = 0;
        while (true) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $rows  = $query->name('share_log')->field('share_id, user_id, share_mid, share_rid, share_day, share_time')->where('share_id', '>', $cursor)->order('share_id', 'asc')->limit(self::CHUNK)->select()->toArray();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                [$date, $fallback] = self::shareDate((int) $row['share_day'], (int) $row['share_time']);
                if (!$fallback) {
                    continue;
                }
                $key = $row['user_id'] . ':' . $row['share_mid'] . ':' . $row['share_rid'] . ':' . $date;
                /** @var \think\db\Query $clash */
                $clash      = $connection->newQuery();
                $collidesId = $seen[$key] ?? $clash->name('share_log')->where('user_id', (int) $row['user_id'])->where('share_mid', (int) $row['share_mid'])
                    ->where('share_rid', (int) $row['share_rid'])->where('share_day', (int) str_replace('-', '', $date))->value('share_id');
                if ($collidesId !== null) {
                    $report->error($this->name(), ReportCode::SHARE_LOG_DATE_DUPLICATE, 'mac_share_log', (int) $row['share_id'], "share_day 不合法、回退到 {$date} 后与 share_id={$collidesId} 撞 (user_id, mid, rid, share_date) 唯一键，本步骤不写入任何行，请先在源库处理");
                    $ok = false;
                }
                $seen[$key] = (int) $row['share_id'];
            }
            $cursor = (int) $rows[array_key_last($rows)]['share_id'];
        }

        return $ok;
    }

    /**
     * 在线升级形态：按 `share_time` 的日期分组，每组保留 `share_id` 最小的一条，其余记进 {@see self::$sameDaySkipped}。
     */
    private function collectSameDaySkipped(\think\db\Connection $connection, Report $report): void
    {
        $this->sameDaySkipped = [];
        $kept                 = [];
        $cursor               = 0;
        while (true) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $rows  = $query->name('share_log')->field('share_id, user_id, share_mid, share_rid, share_time')->where('share_id', '>', $cursor)->order('share_id', 'asc')->limit(self::CHUNK)->select()->toArray();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $key = $row['user_id'] . ':' . $row['share_mid'] . ':' . $row['share_rid'] . ':' . self::shareDate(0, (int) $row['share_time'])[0];
                if (isset($kept[$key])) {
                    $this->sameDaySkipped[] = (int) $row['share_id'];
                } else {
                    $kept[$key] = true;
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['share_id'];
        }
        if ($this->sameDaySkipped !== []) {
            $count = count($this->sameDaySkipped);
            $report->warn($this->name(), ReportCode::SHARE_LOG_SAME_DAY_SKIPPED, 'mac_share_log', $this->sameDaySkipped[0], "源表没有按天唯一键（在线升级形态），{$count} 条同一会员同一天对同一内容的重复分享只迁最早一条，未迁 share_id 样例：" . implode(',', array_slice($this->sameDaySkipped, 0, self::SKIPPED_SAMPLE)));
        }
    }

    protected function transform(array $row, Report $report): array
    {
        $id                = (int) $row['share_id'];
        $time              = (int) $row['share_time'];
        [$date, $fallback] = self::shareDate($this->hasShareDay ? (int) $row['share_day'] : 0, $time);
        if (!$this->hasShareDay) {
            if ($time <= 0) {
                $report->warn($this->name(), ReportCode::SHARE_LOG_DAY_INVALID, 'mac_share_log', $id, "share_time={$time} 无法换算日期，按 {$date} 迁入");
            }
        } elseif ($fallback) {
            $report->warn($this->name(), ReportCode::SHARE_LOG_DAY_INVALID, 'mac_share_log', $id, "share_day={$row['share_day']} 不是合法日期，按 {$date} 迁入");
        }

        return [
            'id'         => $id,
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['share_mid'],
            'rid'        => (int) $row['share_rid'],
            'platform'   => mb_substr((string) $row['share_platform'], 0, 30),
            'ip'         => Convert::ipToString((int) $row['share_ip']),
            'share_date' => $date,
            'created_at' => Convert::unixToDatetime((int) $row['share_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'platform'   => (string) $row['platform'],
            'ip'         => (string) $row['ip'],
            'share_date' => (string) $row['share_date'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
