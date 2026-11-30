<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\ClientIp;

/**
 * IP -> 中国大陆省份。
 *
 * 数据是 v10 `$ipData` 的 IPv4 段（源 18986 条，其中 18 条省份码为 `UNK`——v10 省份表没有它，命中后返回空串，等价于不在库内，转换时丢弃，剩 18968 条）（起始、结束、省份简码），转成只读二进制 `resources/ip/cn-province.bin`
 * （每条 9 字节，生成脚本 `resources/ip/build-cn-province.py`），进程内读一次后二分查找，不写任何本地文件。
 * 库只覆盖中国大陆（含港澳台，v10 省份表即包含），库外地址返回空串。
 *
 * 行为逐点照 v10：`ipToInt()` 按 `.` 拆成恰好 4 段、每段 `intval` 后须在 0..255，否则（含 IPv6、空串、段数不对）得 0；
 * 结果为 0（含 `0.0.0.0`）一律返回空串。**不区分内网/保留地址**（v10 `check_ip_limit` 直接查库，内网地址同样返回空串）。
 * **与 v10 的差异**（类别 3，v10 明显 bug）：IPv4-mapped IPv6（`::ffff:a.b.c.d`）先还原成 IPv4 再查，v10 对它一律返回空串（双栈部署下 IPv4 用户在「只允许大陆」会被整站拦）。
 */
final class IpRegionService
{
    private const ROW_BYTES = 9;

    /** 省份简码 -> 汉字名（v10 `$provinceMap`），顺序即二进制文件里的省份序号。 */
    public const PROVINCES = [
        'AH' => '安徽', 'BJ' => '北京', 'CQ' => '重庆', 'FJ' => '福建', 'GD' => '广东', 'GS' => '甘肃',
        'GX' => '广西', 'GZ' => '贵州', 'HA' => '河南', 'HE' => '河北', 'HI' => '海南', 'HK' => '香港',
        'HL' => '黑龙江', 'HN' => '湖南', 'HB' => '湖北', 'JL' => '吉林', 'JS' => '江苏', 'JX' => '江西',
        'LN' => '辽宁', 'MO' => '澳门', 'NM' => '内蒙古', 'NX' => '宁夏', 'QH' => '青海', 'SC' => '四川',
        'SD' => '山东', 'SH' => '上海', 'SN' => '陕西', 'SX' => '山西', 'TJ' => '天津', 'TW' => '台湾',
        'XJ' => '新疆', 'XZ' => '西藏', 'YN' => '云南', 'ZJ' => '浙江',
    ];

    private static ?string $data = null;

    public function __construct(private readonly string $dataPath = '')
    {
    }

    /** 省份汉字名；不在库内（境外、非法地址）返回空串。 */
    public function province(string $ip): string
    {
        $code = $this->provinceCode($ip);

        return $code === '' ? '' : self::PROVINCES[$code];
    }

    /** 省份简码（`PROVINCES` 的键，如 `GD`）；不在库内（境外、非法地址）返回空串。 */
    public function provinceCode(string $ip): string
    {
        // ：双栈部署下 REMOTE_ADDR/XFF 可能是 IPv4-mapped IPv6（`::ffff:a.b.c.d`），先还原成 IPv4
        // 再查（同 `ClientIp::rateLimitBucket()`）；v10 不还原，该形式一律查不到。
        $ipInt = self::ipToInt(ClientIp::unmapIpv4($ip));
        if ($ipInt === 0) {
            return '';
        }

        $data  = $this->data();
        $left  = 0;
        $right = intdiv(strlen($data), self::ROW_BYTES) - 1;
        while ($left <= $right) {
            $mid = intdiv($left + $right, 2);
            /** @var array{start: int, end: int, idx: int} $row */
            $row = unpack('Nstart/Nend/Cidx', $data, $mid * self::ROW_BYTES);
            if ($ipInt >= $row['start'] && $ipInt <= $row['end']) {
                return array_keys(self::PROVINCES)[$row['idx']] ?? '';
            }
            if ($ipInt < $row['start']) {
                $right = $mid - 1;
            } else {
                $left = $mid + 1;
            }
        }

        return '';
    }

    /** 数据条数（测试与排障用）。 */
    public function rowCount(): int
    {
        return intdiv(strlen($this->data()), self::ROW_BYTES);
    }

    /** v10 `ipToInt()`：恰好 4 段、每段 `intval` 在 0..255，否则 0。 */
    public static function ipToInt(string $ip): int
    {
        $parts = explode('.', $ip);
        if (count($parts) !== 4) {
            return 0;
        }

        $result = 0;
        foreach ($parts as $part) {
            $n = (int) $part;
            if ($n < 0 || $n > 255) {
                return 0;
            }
            $result = ($result << 8) + $n;
        }

        return $result;
    }

    private function data(): string
    {
        $path = $this->dataPath !== '' ? $this->dataPath : dirname(__DIR__, 3) . '/resources/ip/cn-province.bin';
        if ($this->dataPath === '' && self::$data !== null) {
            return self::$data;
        }

        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '' || strlen($raw) % self::ROW_BYTES !== 0) {
            throw new \RuntimeException('IP 归属库缺失或损坏：' . $path);
        }
        if ($this->dataPath === '') {
            self::$data = $raw;
        }

        return $raw;
    }
}
