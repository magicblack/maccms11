<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * MySQL 一主多从配置解析。
 *
 * 只做纯字符串/布尔解析，不连库、不读 env；方便 `config/database.php` 与测试
 * 共用同一份规则，避免把列表解析散落在配置、检查项和测试里。
 */
final class DatabaseTopology
{
    /** @var list<string> */
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /**
     * 逗号列表 → 去空白、去空项。保持顺序，第一项默认视为主库。
     *
     * @return list<string>
     */
    public static function split(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $one): bool => $one !== ''));
    }

    /**
     * 单值配置取主库项：多 host 时按逗号列表取第一项；单 host 时保留原值
     * （密码可能含逗号，不能无条件 split）。
     */
    public static function masterValue(string $raw, bool $isList): string
    {
        if (!$isList) {
            return $raw;
        }

        return self::split($raw)[0] ?? '';
    }

    /**
     * 是否本机地址（供安全检查项判断 host 列表；全部本机才算本机）。
     *
     * @param list<string> $hosts
     */
    public static function allLocal(array $hosts): bool
    {
        if ($hosts === []) {
            return false;
        }

        foreach ($hosts as $host) {
            if (!in_array(strtolower($host), self::LOCAL_HOSTS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 计算当前 SAPI 下 `mysql` 连接应使用的部署参数。
     *
     * 关键约定：`php think`（迁移、队列、备份/还原、发布 dump）一律只连主库。
     * 这些命令不能因为 Web 打开了读写分离就去随机读从库；迁移/备份打到从库
     * 属于 P0。Web 默认 `deploy=0`，行为与改动前完全一致。
     *
     * @param list<string> $hosts
     * @param list<string> $ports
     *
     * @return array{hostname:string,hostport:string,deploy:int,rw_separate:bool,master_num:int,read_master:bool,slave_no:string}
     */
    public static function connection(
        array $hosts,
        array $ports,
        string $masterHost,
        string $masterPort,
        mixed $deploy,
        mixed $rwSeparate,
        mixed $readMaster,
        string $slaveNo,
        string $sapi,
    ): array {
        $isCli = $sapi === 'cli';

        if ($isCli) {
            return [
                'hostname'    => $masterHost,
                'hostport'    => $masterPort,
                'deploy'      => 0,
                'rw_separate' => false,
                'master_num'  => 1,
                'read_master' => false,
                'slave_no'    => '',
            ];
        }

        $deployInt   = self::toInt($deploy);
        $rwBool      = self::toBool($rwSeparate);
        $hostsJoined = implode(',', $hosts);
        $portsJoined = implode(',', $ports);

        // 未开启读写分离（或没有多个 host）时保持单主，避免 deploy=1 但没有
        // 可靠从库时随机连到从库、把写请求打到只读实例。
        if ($deployInt !== 1 || !$rwBool || count($hosts) < 2) {
            return [
                'hostname'    => $masterHost,
                'hostport'    => $masterPort,
                'deploy'      => 0,
                'rw_separate' => false,
                'master_num'  => 1,
                'read_master' => false,
                'slave_no'    => '',
            ];
        }

        return [
            'hostname'    => $hostsJoined,
            'hostport'    => $portsJoined !== '' ? $portsJoined : '3306',
            'deploy'      => 1,
            'rw_separate' => true,
            'master_num'  => 1,
            // 方案建议：开启读写分离时默认写后同请求粘主；显式 false 可关。
            'read_master' => $readMaster === null || $readMaster === '' ? true : self::toBool($readMaster),
            'slave_no'    => trim($slaveNo),
        ];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function toInt(mixed $value): int
    {
        return is_int($value) ? $value : (int) trim((string) $value);
    }
}
