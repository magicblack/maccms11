<?php

declare(strict_types=1);

namespace app\common\service\collect;

/**
 * v10 `#`/`$`/`$$$` 分隔播放/下载列表串的编解码纯函数（阶段 8「采集与数据
 * 交换」计划 8A）。解析部分从 `migration\support\V10ListParser` 复制而来，
 * 去掉了对 `migration\Report`（迁移专用的报告收集器，采集运行时不存在这个
 * 依赖）的耦合——原来通过 `$report->warn()`/`$counters` 上报的"分集序号超出
 * 65535"“自定义截图名称被丢弃"等情况，这里改为在返回值里带上标记
 * （`overflow`/`nameDropped`），由调用方自行决定要不要记日志。
 *
 * 新增编码方法（`encodeEpisodes()`/`encodeScreenshots()`/`joinGroups()`）
 * 供 8B 的采集入库把播放源写回 `$$$/#/$` 格式的 v10 兼容字段
 * （`/api/provide/*` 输出、`vod_play_url` 等）。
 */
final class PlayListCodec
{
    private const MAX_NID = 65535;

    /** 复刻 PHP `empty()` 在字符串/`null` 上的语义（含容易被忽略的 `'0'` 也算空）。 */
    public static function phpEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === '0';
    }

    /** @return array<int, string> 按 `$$$` 切分出的分组（每组一个播放源） */
    public static function splitGroups(string $raw): array
    {
        return self::phpEmpty($raw) ? [] : explode('$$$', $raw);
    }

    /**
     * `splitGroups()` 的逆运算：把多个分组重新拼回 `$$$` 分隔的整串。
     *
     * @param array<int, string> $groups
     */
    public static function joinGroups(array $groups): string
    {
        return implode('$$$', $groups);
    }

    /**
     * `mac_play_list_one()` 的精确复刻（v10 common.php:2717）。该函数第三个
     * 参数 `$server_one` 在 `mac_play_list()`（common.php:2629）里从未被传入，
     * 恒为默认值 `''`——v11 把 server 单独存成 `vod_play_source.server` 列，
     * url 本身不再拼接 server 前缀，这里同样不拼接。
     *
     * @return array{episodes: list<array{nid:int,name:string,url:string}>, overflow: bool, fromOverrideCount: int}
     *         `overflow`=true 表示分集序号超过 65535、后续分集已被丢弃；
     *         `fromOverrideCount` 是分集自带的来源标记（第三个 `$` 段）与
     *         `$lineFlag` 不一致的次数，供调用方决定是否记日志（原
     *         `V10ListParser` 里的 `episode_from_override` 计数）。
     */
    public static function parseEpisodes(string $urlOne, string $lineFlag = ''): array
    {
        $episodes          = [];
        $overflow          = false;
        $fromOverrideCount = 0;

        foreach (explode('#', $urlOne) as $key => $val) {
            if (self::phpEmpty($val)) {
                continue;
            }

            $nid = $key + 1;
            if ($nid > self::MAX_NID) {
                $overflow = true;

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
                ++$fromOverrideCount;
            }

            $episodes[] = ['nid' => $nid, 'name' => $name, 'url' => $url];
        }

        return ['episodes' => $episodes, 'overflow' => $overflow, 'fromOverrideCount' => $fromOverrideCount];
    }

    /**
     * `parseEpisodes()` 的逆运算：把分集数组重新拼回 `name$url#name$url…`
     * 形式的单个播放源串（不写第三个 `$from` 段——v11 不再需要它，见类注释）。
     *
     * @param array<int, array{nid?:int,name:string,url:string}> $episodes
     */
    public static function encodeEpisodes(array $episodes): string
    {
        $parts = [];
        foreach ($episodes as $episode) {
            $parts[] = $episode['name'] . '$' . $episode['url'];
        }

        return implode('#', $parts);
    }

    /**
     * `mac_screenshot_list()` 的解析口径（v10 `common.php:2205-2222`）：`#` 分隔截图，`$` 分名称/地址；
     * `$` 后为空（PHP `empty()`）时整段是地址、没有自定义名称。 起保留名称：有地址段的项产出
     * `{name, url}`，没有的仍是地址字符串（与此前只存地址的数据同形）。
     *
     * @return list<string|array{name: string, url: string}>
     */
    public static function parseScreenshots(string $raw): array
    {
        $items = [];

        foreach (explode('#', $raw) as $val) {
            if (self::phpEmpty($val)) {
                continue;
            }

            $parts = explode('$', $val);
            $title = $parts[0];
            $url   = $parts[1] ?? null;

            $items[] = self::phpEmpty($url) ? $title : ['name' => $title, 'url' => (string) $url];
        }

        return $items;
    }

    /**
     * `parseScreenshots()` 的逆运算，还原 v10 字段原文：有名称的项写 `名称$地址`，其余只写地址，`#` 连接。
     *
     * @param array<int, mixed> $items
     */
    public static function encodeScreenshots(array $items): string
    {
        $parts = [];
        foreach (self::screenshotItems($items) as $item) {
            $parts[] = is_array($item) ? $item['name'] . '$' . $item['url'] : $item;
        }

        return implode('#', $parts);
    }

    /**
     * 库里 `pic_screenshot`（JSON 串或已解码数组）规整为截图项：非空字符串原样，`{name, url}` 对象保留两键。
     *
     * 标量（JSON 数字/布尔）先 `(string)` 再保留——#728 前的读取路径就是 `array_map('strval', …)`，
     * v10 `mac_screenshot_list()`（common.php:2807）也逐段按字符串处理。但经 `phpEmpty()`
     * 判定为空的标量（`false`→`''`、`''`、`'0'`）与 `null` 一并丢弃：v10 `mac_screenshot_list()` 对空段
     * 与字面量 `"0"` 段 `empty()` 后 `continue`，`parseScreenshots()` 也跳过同类段；保留会在
     * `encodeScreenshots()` 里解出空段、回读又被丢弃，前后不等价。
     *
     * `{url}` 对象缺 `name`（或 `name` 非字符串）时补空串：v10 `mac_screenshot_list()` 对 `$` 前为空的
     * 分段本就产出空名称，`parseScreenshots()` 也产出 `{name: '', url}`；规整成同形而非丢弃，
     * 见 。
     *
     * 数组缺字符串 `url` 时丢弃（旧路径对它只会得到 `strval(array)`＝`Array`），顶层不是数组也丢弃。
     * 迁移/批量导入/采集/后台写入都只产出字符串或 `{name, url}`，标量只可能来自 JSON 列被
     * 外部脚本或手工 SQL 直写的脏数据；非空标量仍取字符串保底。
     *
     * @return list<string|array{name: string, url: string}>
     */
    public static function screenshotItems(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : $stored;
        if (!is_array($decoded)) {
            return [];
        }

        $items = [];
        foreach ($decoded as $item) {
            if (is_scalar($item)) {
                $scalar = (string) $item;
                if (!self::phpEmpty($scalar)) {
                    $items[] = $scalar;
                }
            } elseif (is_array($item) && is_string($item['url'] ?? null)) {
                $items[] = ['name' => is_string($item['name'] ?? null) ? $item['name'] : '', 'url' => $item['url']];
            }
        }

        return $items;
    }

    /**
     * 截图项里的图片地址（清理磁盘文件、外链判断等只关心地址的场景）。
     *
     * @param array<int, mixed> $items
     *
     * @return list<string>
     */
    public static function screenshotUrls(array $items): array
    {
        return array_map(static fn (string|array $item): string => is_array($item) ? $item['url'] : $item, self::screenshotItems($items));
    }
}
