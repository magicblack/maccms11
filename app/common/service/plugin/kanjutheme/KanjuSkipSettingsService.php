<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/** 跳过片头片尾（§2.10）。 */
final class KanjuSkipSettingsService
{
    private const TABLE = 'plugin_kanjutheme_skip_setting';

    /** 秒数上限（24 小时）：防超出 INT UNSIGNED 写库报错，也挡明显错误的值。 */
    public const SEC_MAX = 86400;

    /**
     * @return array<string, mixed>
     */
    public function report(int $userId, int $vodId, int $introEnd, int $outroStart): array
    {
        if ($userId <= 0 || $vodId <= 0
                         || $introEnd < 0 || $introEnd > self::SEC_MAX || $outroStart < 0 || $outroStart > self::SEC_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // 只给真实存在的可见影片记设置，不让任意 vod_id 灌行
        if (Db::name('vod')->where('id', $vodId)->where('status', 1)->whereNull('recycled_at')->value('id') === null) {
            throw new ApiException(ErrorCode::KanjuthemeVodNotFound);
        }
        $now     = date('Y-m-d H:i:s');
        $row     = Db::name(self::TABLE)->where('user_id', $userId)->where('vod_id', $vodId)->find();
        $payload = [
            'intro_end_sec'   => $introEnd,
            'outro_start_sec' => $outroStart,
            'updated_at'      => $now,
        ];
        if ($row !== null) {
            Db::name(self::TABLE)->where('id', (int) $row['id'])->update($payload);
        } else {
            Db::name(self::TABLE)->insert($payload + [
                'user_id' => $userId,
                'vod_id'  => $vodId,
            ]);
        }

        return $this->get($userId, $vodId);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $userId, int $vodId): array
    {
        if ($userId <= 0 || $vodId <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $row = Db::name(self::TABLE)->where('user_id', $userId)->where('vod_id', $vodId)->find();
        if ($row === null) {
            return [
                'vod_id'          => $vodId,
                'series_id'       => 0,
                'intro_end_sec'   => 0,
                'outro_start_sec' => 0,
                'source'          => 'none',
            ];
        }

        return [
            'vod_id'          => $vodId,
            'series_id'       => 0,
            'intro_end_sec'   => (int) $row['intro_end_sec'],
            'outro_start_sec' => (int) $row['outro_start_sec'],
            'source'          => 'user',
        ];
    }
}
