<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectRunOverrides;
use app\common\service\collect\CollectRunService;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=collect_run`（对应 v10 `timming.php` 的 `collect`）：按参数
 * 触发一次指定资源站的采集，等价于后台手动点「采集」。出站请求经
 * `CollectRunService`→`CollectSourceClient` 既有的 `SafeHttpClient` 路径，
 * 本类不直接发起任何网络请求（阶段 19 设计文档第 5 节）。
 *
 * `collect_id` 是否真实存在留给 `execute()` 调用 `CollectRunService::
 * start()` 时判定（命中 `ErrorCode::NotFound` 按执行失败处理）——不在
 * `assertParam()` 里查库，同 `StaticBuild` 命令「CLI 层 + Service 层各自
 * 独立校验」的两层校验思路。`ac`/`h`/`ids`/`start_page` 与
 * `CollectRunService::normalizeStartParams()` 已经校验的形状重复，是刻意
 * 的纵深防御——本类不能假设自己是 `start()` 的唯一调用方。按次参数
 * `t`/`wd`/`opt`/`filter`/`filter_from`/`sync_pic_opt`直接复用
 * `CollectRunOverrides::normalize()`。
 *
 * `start()` 若发现该采集源已有参数相同的进行中运行（`CollectRunAlreadyActive`，
 *  起参数不同的运行可以并行）会抛异常，被 `RunJob` 记成本次调度失败，
 * 避免同一组参数被自定义任务与站长手动点击同时触发两次采集。
 */
final class CollectRunAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const AC_MODES = ['all', 'hours', 'ids'];

    public function __construct(private readonly CollectRunService $collectRunService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['collect_id', 'ac', 'h', 'ids', 'start_page', 't', 'wd', 'opt', 'filter', 'filter_from', 'sync_pic_opt'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (!array_key_exists('collect_id', $raw) || !$this->strictPosInt($raw['collect_id'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ac = $raw['ac'] ?? null;
        if (!is_string($ac) || !in_array($ac, self::AC_MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $h = null;
        if ($ac === 'hours') {
            if (!array_key_exists('h', $raw) || !$this->strictPosInt($raw['h'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $h = (int) $raw['h'];
        }

        $ids = [];
        if ($ac === 'ids') {
            if (!array_key_exists('ids', $raw) || !is_array($raw['ids']) || !array_is_list($raw['ids']) || $raw['ids'] === []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($raw['ids'] as $id) {
                if (!$this->strictPosInt($id)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $ids[] = (int) $id;
            }
        }

        $startPage = 1;
        if (array_key_exists('start_page', $raw)) {
            if (!$this->strictPosInt($raw['start_page'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $startPage = (int) $raw['start_page'];
        }

        return [
            'collect_id' => (int) $raw['collect_id'],
            'ac'         => $ac,
            'h'          => $h,
            'ids'        => $ids,
            'start_page' => $startPage,
        ] + CollectRunOverrides::normalize($raw);
    }

    public function execute(array $param): array
    {
        $result = $this->collectRunService->start((int) $param['collect_id'], $param, CollectRunService::TRIGGER_SCHEDULE);

        return ['collect_run_id' => $result['id'] ?? null];
    }
}
