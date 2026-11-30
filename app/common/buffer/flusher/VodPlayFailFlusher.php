<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use app\common\service\playfail\PlayFailIpStore;
use think\facade\Db;

/**
 * 播放失败上报刷写（2026-09-11 计划「阶段 2D：前台接口与计数」2D1「接入方
 * 2」）。member 格式 `<vod_id>:<sid>:<nid>`；`vod_play_fail` 按
 * `(vod_id,sid,nid)` 唯一键做行别名 upsert（MySQL 8.4，`AS new`，不用已经
 * 被弃用、写法是 4 个大写字母加左括号的那个旧函数）——首次失败会真的插入
 * 新行，因此不能像 `VodHitsFlusher` 那样只用 `UPDATE`。
 *
 * 用了 `AS new` 别名之后，`ON DUPLICATE KEY UPDATE` 里裸写列名（不加表名
 * 前缀）会报「字段名有歧义」（MySQL 在有别名的语境下，裸列名同时匹配目标
 * 表自身和 `new` 别名两边，不再能像不用别名时那样默认指向"当前行的旧值"）
 * ——所有引用"更新前旧值"的地方必须显式加 `vod_play_fail.` 前缀。
 *
 * `flag`/`vod_name` 冗余快照在刷写时从 `vod_play_source`/`vod` 取当前值；
 * 线路（`vod_id`+`sid`）已不存在则整行丢弃（计划口径）。
 *
 * `last_fail_ip`：上报时存在
 * `PlayFailIpStore`，这里对本 chunk 有失败增量的 member 一次取回；取不到
 * （key 过期、Valkey 读失败）时保留旧值，不把迁移来的 v10 值清空。
 *
 * 独立审核第一轮 P1-1 点 4：原来是「逐 member 各查一次线路/vod 名字、各发
 * 一条 INSERT」，chunk 较大时会显著拉长事务持有时间。改为整个 chunk 先
 * 批量查一次线路存在性与 vod 名字（各一条 `IN` 查询），再拼一条多行
 * VALUES 的 `INSERT ... AS new ON DUPLICATE KEY UPDATE`——多行 VALUES 本身
 * 就是标准 SQL 语法，行别名 `AS new` 对多行同样适用。所有值仍然走命名
 * 参数绑定。
 */
final class VodPlayFailFlusher implements FlusherInterface
{
    public function __construct(private readonly PlayFailIpStore $ipStore)
    {
    }

    public function name(): string
    {
        return 'vod_play_fail';
    }

    public function upsertChunk(array $rows): void
    {
        /** @var array<int, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: string}> $parsed [vodId, sid, nid, failCount, switchCount, member] */
        $parsed      = [];
        $vodIds      = [];
        $failMembers = [];
        foreach ($rows as $member => $fields) {
            $parts = explode(':', $member, 3);
            if (count($parts) !== 3) {
                continue;
            }
            [$vodId, $sid, $nid] = array_map('intval', $parts);

            $failCount   = (int) ($fields['fail_count'] ?? 0);
            $switchCount = (int) ($fields['switch_count'] ?? 0);
            if ($failCount === 0 && $switchCount === 0) {
                continue;
            }

            $parsed[]       = [$vodId, $sid, $nid, $failCount, $switchCount, (string) $member];
            $vodIds[$vodId] = true;
            if ($failCount > 0) {
                $failMembers[] = (string) $member;
            }
        }

        if ($parsed === []) {
            return;
        }

        $vodIdList = array_keys($vodIds);

        /** @var array<string, string> $flagBySource "vodId:sid" => flag */
        $flagBySource = [];
        $sources      = Db::name('vod_play_source')->whereIn('vod_id', $vodIdList)->field(['vod_id', 'sid', 'flag'])->select()->toArray();
        foreach ($sources as $source) {
            $flagBySource[$source['vod_id'] . ':' . $source['sid']] = (string) $source['flag'];
        }

        /** @var array<int, string> $namesByVodId */
        $namesByVodId = Db::name('vod')->whereIn('id', $vodIdList)->column('name', 'id');

        $ipByMember = $this->ipStore->fetch($failMembers);

        $now      = date('Y-m-d H:i:s');
        $rowExprs = [];
        $bind     = [];
        $i        = 0;

        foreach ($parsed as [$vodId, $sid, $nid, $failCount, $switchCount, $member]) {
            $sourceKey = "{$vodId}:{$sid}";
            if (!isset($flagBySource[$sourceKey])) {
                // 线路已不存在，遗留计数直接丢弃（计划口径）。
                continue;
            }

            $rowExprs[] = "(:vod_id{$i}, :sid{$i}, :nid{$i}, :flag{$i}, :vod_name{$i}, :fail_count{$i}, :switch_count{$i}, :fail_at1_{$i}, :fail_at2_{$i}, :ip{$i})";

            $bind["vod_id{$i}"]       = $vodId;
            $bind["sid{$i}"]          = $sid;
            $bind["nid{$i}"]          = $nid;
            $bind["flag{$i}"]         = $flagBySource[$sourceKey];
            $bind["vod_name{$i}"]     = (string) ($namesByVodId[$vodId] ?? '');
            $bind["fail_count{$i}"]   = $failCount;
            $bind["switch_count{$i}"] = $switchCount;
            $bind["fail_at1_{$i}"]    = $failCount > 0 ? $now : null;
            $bind["fail_at2_{$i}"]    = $failCount > 0 ? $now : null;
            $bind["ip{$i}"]           = $failCount > 0 ? ($ipByMember[$member] ?? '') : '';
            $i++;
        }

        if ($rowExprs === []) {
            return;
        }

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute(self::buildSql($rowExprs), $bind);
    }

    /**
     * @param array<int, string> $rowExprs
     */
    private static function buildSql(array $rowExprs): string
    {
        $valuesClause = implode(",\n            ", $rowExprs);

        return <<<SQL
            INSERT INTO `vod_play_fail`
                (`vod_id`, `sid`, `nid`, `flag`, `vod_name`, `fail_count`, `switch_count`, `first_fail_at`, `last_fail_at`, `last_fail_ip`)
            VALUES
                {$valuesClause}
            AS new
            ON DUPLICATE KEY UPDATE
                `vod_play_fail`.`fail_count` = `vod_play_fail`.`fail_count` + new.`fail_count`,
                `vod_play_fail`.`switch_count` = `vod_play_fail`.`switch_count` + new.`switch_count`,
                `vod_play_fail`.`flag` = new.`flag`,
                `vod_play_fail`.`vod_name` = new.`vod_name`,
                `vod_play_fail`.`first_fail_at` = IF(new.`fail_count` > 0, COALESCE(`vod_play_fail`.`first_fail_at`, new.`first_fail_at`), `vod_play_fail`.`first_fail_at`),
                `vod_play_fail`.`last_fail_at` = IF(new.`fail_count` > 0, new.`last_fail_at`, `vod_play_fail`.`last_fail_at`),
                `vod_play_fail`.`last_fail_ip` = IF(new.`fail_count` > 0 AND new.`last_fail_ip` <> '', new.`last_fail_ip`, `vod_play_fail`.`last_fail_ip`)
            SQL;
    }
}
