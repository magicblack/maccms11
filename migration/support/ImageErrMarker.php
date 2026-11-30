<?php

declare(strict_types=1);

namespace migration\support;

/**
 * v10 图片同步失败标记。v10 下载封面失败时在 `*_pic` 末尾追加标记：后台「图片同步」追加 `#errYYYY-MM-DD`
 * （`application/admin/controller/Images.php:51,207`），采集下载失败追加不带日期的 `#err`（`application/common/model/Image.php:26,78`）。
 * v10 自己取真实地址的写法是 `explode('#err', $pic)[0]`（`Images.php:186-189`），这里照做。
 *
 * v11 不在内容字段里写标记，失败态记在 `image_sync_failure`。纯函数，不接触数据库。
 */
final class ImageErrMarker
{
    public const NEEDLE = '#err';

    /** 去掉第一个 `#err` 及其后的全部内容；不含标记时原样返回。 */
    public static function strip(string $pic): string
    {
        $pos = strpos($pic, self::NEEDLE);

        return $pos === false ? $pic : substr($pic, 0, $pos);
    }

    /**
     * @return array{url: string, date: string|null}|null 不含标记时 null；`date` 取最后一个带日期的标记（v10 opt=2 按当日标记判定），
     *                                                 只有不带日期的 `#err` 时为 null
     */
    public static function parse(string $pic): ?array
    {
        if (!str_contains($pic, self::NEEDLE)) {
            return null;
        }
        $date = null;
        if (preg_match_all('/#err(\d{4}-\d{2}-\d{2})/', $pic, $matches) > 0) {
            $candidate = (string) end($matches[1]);
            $parsed    = \DateTimeImmutable::createFromFormat('!Y-m-d', $candidate);
            if ($parsed !== false && $parsed->format('Y-m-d') === $candidate) {
                $date = $candidate;
            }
        }

        return ['url' => self::strip($pic), 'date' => $date];
    }
}
