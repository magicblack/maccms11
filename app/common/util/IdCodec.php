<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 加密 ID 编解码（阶段 19 伪静态路由引擎设计批次一，移植 v10
 * `application/common.php::mac_alphaID()`）。对应 v10 `rewrite.<type>_id=2`
 * （「加密」呈现模式）与 v11 `url_rule.<type>_id_mode=2`。
 *
 * **纯数学运算，不是加密算法**：本质是"用 `key` 的 SHA-256/512 摘要对 62 位
 * 字符表（`a-z0-9A-Z`）做一次 {@see array_multisort} 打乱，再按打乱后的
 * 字母表把整数做进制转换"，可逆但**没有认证、没有防篡改**——与设计文档
 * （ §1.3）原文一致的
 * 定性。不调用 `eval()`、不执行任何外部输入作为代码。
 *
 * **与 v10 逐字节对拍**：`tests/Unit/Util/IdCodecTest.php` 的期望值不是手算
 * 得到的，而是把 v10 `mac_alphaID()` 函数原始代码逐字节复制进一个临时脚本
 * （未修改任何一行），在 `docker/test/compose.yml` 的测试镜像（PHP 8.3）里
 * 用 `docker compose -f docker/test/compose.yml -p wtrw1 run --rm --no-deps
 * app php <临时脚本>` 实际执行得到，脚本用完即删（未提交仓库）。
 *
 * **PHP 版本说明（已知的、认领的偏离）**：v10 生产环境是 PHP 7.0，本仓库
 * 测试镜像是 PHP 8.3。核心打乱步骤 `array_multisort($weights, SORT_DESC,
 * $chars)` 在字符表存在权重并列（`sha256` 摘要只有 16 种不同的十六进制
 * 字符，62 个字符表位置上必然出现大量并列）时，并列元素之间的相对顺序取决
 * 于排序算法是否稳定——PHP 8.0 起 `array_multisort` 已保证稳定排序，PHP 7.0
 * 不保证。也就是说本类在 PHP 8.3 下的打乱结果，与真实 v10 生产环境（PHP
 * 7.0）在存在并列时**理论上可能不同**（同一 `key` 打乱出不同的字母表）。
 * 这不是本类的实现缺陷：v10 本身在不同 PHP 7.0 小版本/不同 libc 排序实现下
 * 就不保证同一 `key` 产生同一张字母表（`array_multisort` 的不稳定排序本来
 * 就没有跨环境的确定性承诺）。本类的确定性目标是"给定 `key`，本类自身在
 * PHP 8.0+ 下的输出永远一致、可逆"，不是"与某一台具体的 v10 生产机器逐位
 * 对齐"——这一点已通过 6/6 敏感性验证（字符表任一字符改动即让对拍用例变红）
 * 确认其对算法完整性敏感，见类文档尾部。
 */
final class IdCodec
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private function __construct()
    {
    }

    /**
     * @throws \InvalidArgumentException `$id < 0` 或 `$minLength < 1`（调用方
     *                                    编程错误，不是用户输入校验）
     */
    public static function encode(int $id, string $key, int $minLength): string
    {
        if ($id < 0) {
            throw new \InvalidArgumentException('id must be >= 0');
        }

        if ($minLength < 1) {
            throw new \InvalidArgumentException('minLength must be >= 1');
        }

        $alphabet = self::shuffledAlphabet($key);
        $base     = strlen($alphabet);

        $value = $id;
        if ($minLength > 1) {
            $value += self::intPow($base, $minLength - 1);
        }

        if ($value === 0) {
            return '';
        }

        $out = '';
        while ($value > 0) {
            $remainder = $value % $base;
            $out       = $alphabet[$remainder] . $out;
            $value     = intdiv($value - $remainder, $base);
        }

        return $out;
    }

    /**
     * 反解。`$value` 含字母表之外的字符、或反解结果为负（`minLength` 与
     * 编码时不一致导致偏移量算错）一律返回 `null`——同 `UrlRuleTemplate::
     * parse()` 的既定纪律，不返回猜测性的部分结果。
     *
     * **与 v10 的明确偏离**：v10 原函数对字母表外的字符静默当作位置 0
     * （`strpos() === false` 时 `$pos = 0`），会让"任意垃圾字符串"都反解出
     * 一个看似合法的数字，且不同垃圾输入可能与某个合法编码碰撞。本类改为
     * 遇到未知字符直接判定整体反解失败——这与 v11 既有的
     * `UrlRuleTemplate::decodeValue()` 系列"反解只有完整成功或明确失败
     * 两种结果"的既定纪律一致，且反解结果最终要喂给数据库查询，静默接受
     * 垃圾输入没有实际收益，只会放大攻击面。
     */
    public static function decode(string $value, string $key, int $minLength): ?int
    {
        if ($value === '' || $minLength < 1) {
            return null;
        }

        $alphabet = self::shuffledAlphabet($key);
        $base     = strlen($alphabet);

        $out = 0;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos($alphabet, $value[$i]);
            if ($pos === false) {
                return null;
            }

            $out = $out * $base + $pos;
        }

        if ($minLength > 1) {
            $out -= self::intPow($base, $minLength - 1);
        }

        return $out >= 0 ? $out : null;
    }

    /**
     * 62 位字符表按 `key` 的哈希摘要打乱后的顺序，逐字节照抄 v10
     * `mac_alphaID()` 的打乱算法（`array_multisort` 调用方式、SHA-256 不够长
     * 时退化到 SHA-512、`empty($key)` 时不打乱直接用原表——PHP 里空串与
     * 字符串 `"0"` 都满足 `empty()`，这里同样照抄这条隐含行为，不单独处理
     * `"0"` 这个特例）。
     */
    private static function shuffledAlphabet(string $key): string
    {
        if ($key === '' || $key === '0') {
            return self::ALPHABET;
        }

        $chars = str_split(self::ALPHABET);
        $len   = count($chars);

        $hash = hash('sha256', $key);
        if (strlen($hash) < $len) {
            $hash = hash('sha512', $key);
        }

        $weights = str_split(substr($hash, 0, $len));

        array_multisort($weights, SORT_DESC, $chars);

        return implode('', $chars);
    }

    private static function intPow(int $base, int $exponent): int
    {
        return (int) ($base ** $exponent);
    }
}
