<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\validate\ConcernsStrictIntegers;

/**
 * 采集运行的按次参数：`t`（远端分类）、`wd`（关键词）
 * 拼进远端请求；`opt`/`filter`/`filter_from`/`sync_pic_opt` 覆盖本次入库用的资源站设置（不写回资源站）。
 * `CollectRunService::start()` 与计划任务动作 `CollectRunAction` 共用这一份校验。
 */
final class CollectRunOverrides
{
    use ConcernsStrictIntegers;

    /** 按次覆盖的整数设置及其上限（同 `CollectService` 对资源站同名字段的取值范围）。 */
    private const UINT_MAX = ['opt' => 2, 'filter' => 3, 'sync_pic_opt' => 2];

    private const MAX_WD_LENGTH = 100;

    /** `IngestJob` 覆盖资源站行的键。 */
    public const INGEST_KEYS = ['opt', 'filter', 'filter_from', 'sync_pic_opt'];

    /**
     * 只返回提供了的键；非法值抛 `validation_failed`。
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $params): array
    {
        return (new self())->check($params);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function check(array $params): array
    {
        $out = [];
        if (array_key_exists('t', $params)) {
            if (!$this->strictPosInt($params['t'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $out['t'] = (int) $params['t'];
        }
        if (array_key_exists('wd', $params)) {
            $wd = $params['wd'];
            if (!is_string($wd) || trim($wd) === '' || mb_strlen($wd) > self::MAX_WD_LENGTH || preg_match('/\p{Cc}/u', $wd) === 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $out['wd'] = trim($wd);
        }
        foreach (self::UINT_MAX as $key => $max) {
            if (array_key_exists($key, $params)) {
                if (!$this->strictUint($params[$key]) || (int) $params[$key] > $max) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $out[$key] = (int) $params[$key];
            }
        }
        if (array_key_exists('filter_from', $params)) {
            $out['filter_from'] = CollectService::assertFilterFromFlags($params['filter_from']);
        }

        return $out;
    }
}
