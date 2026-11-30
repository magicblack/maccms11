<?php

declare(strict_types=1);

use app\common\service\ConfigService;
use think\migration\Migrator;

/**
 * ：安装与升级时给 `legacy.receive_pass`、`legacy.jwt_secret`、
 * `legacy.monitor_cron_token` 补随机值，照 v10 安装器
 * （`application/install/controller/Index.php:215-218`、`:340-343`）与升级脚本
 * （`application/data/update/database.php:1483-1486`）。v11 库从未经过 v10 安装器，
 * phinx 对每个库只执行本迁移一次，相当于 v10 的「安装」那一步。
 *
 * 规则（trim 后按字节长度判断，同 v10 `strlen(trim(...))`）：
 * - `receive_pass` 短于 16 → 16 位；
 * - `jwt_secret` 短于 32 → 32 位；
 * - `monitor_cron_token` 短于 16 → 32 位。
 * 已有合规值（站长手填、`v10:migrate` 迁入）一字不改。偏离：v10 安装器对
 * `interface.pass` 无条件重写，这里改成「过短才补」，否则会覆盖已在运行的 v11 站点上
 * 站长填好的口令。
 *
 * 字符集与 v10 `mac_get_rndstr()`（`application/common.php:735`）相同；随机源用
 * `random_int()`，不照抄 `mt_rand`（随机源强度不是业务结果）。
 *
 * 写入走 `ConfigService::update()`，与后台保存同一口径（锁行、作废 `config` 缓存域）。
 *
 * `down()` 有意为空：无法区分「本迁移生成的值」和「站长事后改成的值」，清掉会让线上
 * 采集端、cron、JWT 客户端的口令失效。回滚后再执行 `up()` 时三个键已合规，不会重新
 * 生成，所以 up/down/up 结果不变，满足可逆且幂等的口径。
 */
final class GenerateLegacySecrets extends Migrator
{
    public const CHARSET = '234567890ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** 键 => [合规最短长度, 生成长度] */
    private const RULES = [
        'receive_pass'       => [16, 16],
        'jwt_secret'         => [32, 32],
        'monitor_cron_token' => [16, 32],
    ];

    public function up(): void
    {
        $config  = app(ConfigService::class);
        $current = $config->get('legacy');
        $data    = [];
        foreach (self::RULES as $name => [$min, $length]) {
            if (strlen(trim((string) ($current[$name] ?? ''))) < $min) {
                $data[$name] = self::random($length);
            }
        }
        if ($data !== []) {
            $config->update('legacy', $data, true);
        }
    }

    public function down(): void
    {
    }

    public static function random(int $length): string
    {
        $max    = strlen(self::CHARSET) - 1;
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= self::CHARSET[random_int(0, $max)];
        }

        return $result;
    }
}
