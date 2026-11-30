<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 内容保存的「更新时间」勾选（，照 v10 `view_new/{vod,art,manga,actor,role,topic,website}/info.html`
 * 的 `uptime` 与各模型 `saveData()` 里 `if ($data['uptime'] == 1) $data['*_time'] = time();`）。
 *
 * 取出并移除请求里的 `uptime`：缺省 true（不带该键的既有调用方行为不变）；false 时更新已有内容不刷新 `updated_at`，
 * 前台「最近更新」排序不变。新建内容不受影响（创建时间即更新时间）。只接受布尔或 0/1。
 */
final class ContentUptime
{
    /**
     * @param array<string, mixed> $data
     *
     * @throws ApiException validation_failed
     */
    public static function pull(array &$data): bool
    {
        if (!array_key_exists('uptime', $data)) {
            return true;
        }

        $value = $data['uptime'];
        unset($data['uptime']);

        return match ($value) {
            true, 1  => true,
            false, 0 => false,
            default  => throw new ApiException(ErrorCode::ValidationFailed),
        };
    }
}
