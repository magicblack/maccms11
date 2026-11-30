<?php

declare(strict_types=1);

namespace migration\support;

use app\common\service\collect\PlayListCodec;
use migration\Report;

/**
 * v10 `#`/`$`/`$$$` 分隔列表解析的公用纯函数（阶段 3D「v10 文章与漫画迁移」
 * 计划第 0 节：从 `migration\step\VodStep` 原样抽出，供 `art`/`manga` 系列
 * 步骤复用，`VodStep` 改为调用本类）。不接触数据库，行为与抽出前逐字一致。
 */
final class V10ListParser
{
    private const MAX_NID = 65535;

    /** 复刻 PHP `empty()` 在字符串/`null` 上的语义（含容易被忽略的 `'0'` 也算空）。 */
    public static function phpEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === '0';
    }

    /** @return array<int, string> */
    public static function splitTriple(string $raw): array
    {
        return self::phpEmpty($raw) ? [] : explode('$$$', $raw);
    }

    /**
     * `mac_play_list_one()` 的精确复刻（common.php:2717）。该函数第三个参数
     * `$server_one` 在 `mac_play_list()`（common.php:2629）里从未被传入，恒为
     * 默认值 `''`——v11 把 server 单独存成 `vod_play_source.server` 列，url 本身
     * 不再拼接 server 前缀，这里同样不拼接。
     *
     * @param array<string, mixed> $counters
     *
     * @return array<int, array{nid:int, name:string, url:string}>
     */
    public static function parseEpisodes(int $vodId, string $urlOne, string $lineFlag, string $kind, Report $report, array &$counters): array
    {
        $episodes = [];
        foreach (explode('#', $urlOne) as $key => $val) {
            if (self::phpEmpty($val)) {
                continue;
            }

            $nid = $key + 1;
            if ($nid > self::MAX_NID) {
                $report->warn('vod', \migration\ReportCode::VOD_SOURCE_OVERFLOW, 'mac_vod', $vodId, sprintf('%s 分集序号超出 65535，第 %d 集起已丢弃', $kind, $nid));

                break;
            }

            $parts    = explode('$', $val);
            $title    = $parts[0];
            $urlPart  = $parts[1] ?? null;
            $fromPart = $parts[2] ?? null;

            if (self::phpEmpty($urlPart)) {
                $name = '第' . $nid . '集';
                $url  = $title;
            } else {
                $name = $title;
                $url  = (string) $urlPart;
            }

            if (!self::phpEmpty($fromPart) && (string) $fromPart !== $lineFlag) {
                ++$counters['episode_from_override'];
            }

            $episodes[] = ['nid' => $nid, 'name' => $name, 'url' => $url];
        }

        return $episodes;
    }

    /**
     * `mac_screenshot_list()` 的解析口径（common.php:2205-2222）：`#` 分条、`$` 分名称/地址。 起保留自定义名称：
     * 有地址段的项为 `{name, url}`，没有的为地址字符串（实现见 `PlayListCodec::parseScreenshots()`，与批量导入共用）。
     *
     * @return list<string|array{name: string, url: string}>
     */
    public static function parseScreenshots(string $raw): array
    {
        return PlayListCodec::parseScreenshots($raw);
    }
}
