<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\command\QualityRebuild;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\search\MeiliMid;
use app\common\validate\ConcernsStrictIntegers;
use RuntimeException;
use think\console\Input;
use think\console\Output;

/**
 * `action_type=content_quality_rebuild`（，对应 v10 `application/api/controller/Timming.php:225-325` 的
 * `content_quality` 方法：重算内容质量分）。该方法**不在** v10 后台下拉框里，只有手工编辑 `timming.php` 的站点才会配置它，
 * 所以按「增量可选、默认等于 v10」登记。执行直接复用 `quality:rebuild` 命令（按游标分页取内容 id、切批入队
 * `content_quality.rebuild`），写法照抄 {@see PushBroadcastDispatchAction}「直接 new 命令类调用 run()」的先例，
 * **不新写任何打分逻辑**——打分在队列 worker 里由 `ContentQualityService::rebuildBatch()` 异步完成。
 *
 * **参数映射（逐项）**：
 * - `mid`（可选，缺省 `1`）：v10 只有 1（影片）、2（文章）；v11 内容分还覆盖漫画（`MeiliMid::MANGA`=12），所以接受 1/2/12，
 *   映射到命令的 `--scope=vod|art|manga`。其它取值 422。
 * - `limit`（可选，正整数 1~1000000，缺省 `200`）：对应命令 `--limit`（本次最多入队的内容行数）。缺省取 v10 的 200，
 *   保持 v10 单次处理量；上下界与命令侧的 `MIN_LIMIT`/`MAX_LIMIT` 一致。
 * - v10 的 `days`（该方法里的统计窗口，默认 30）**不映射**：v11 打分的半衰期取自 `analytics.quality_fresh_halflife_days`，
 *   不看这个窗口；传 `days` 属于白名单外的键，422。
 * 与 v10「按已有打分的更新时间升序轮转」的选取顺序也不同：v11 命令按内容 id 游标升序，每次从头取前 `limit` 条
 * （类别 1：v11 底层选取方式不同；全量重算请用 `quality:rebuild --scope=...` 或把 `limit` 调到上限）。
 */
final class ContentQualityRebuildAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const DEFAULT_MID   = MeiliMid::VOD;
    private const DEFAULT_LIMIT = 200;
    private const MIN_LIMIT     = 1;
    private const MAX_LIMIT     = 1_000_000;

    /** @var array<int, string> mid => `quality:rebuild --scope=` */
    private const SCOPE_BY_MID = [
        MeiliMid::VOD   => 'vod',
        MeiliMid::ART   => 'art',
        MeiliMid::MANGA => 'manga',
    ];

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['mid', 'limit'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $mid = self::DEFAULT_MID;
        if (array_key_exists('mid', $raw)) {
            if (!$this->strictPosInt($raw['mid']) || !array_key_exists((int) $raw['mid'], self::SCOPE_BY_MID)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $mid = (int) $raw['mid'];
        }

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $raw)) {
            if (!$this->strictPosInt($raw['limit']) || (int) $raw['limit'] < self::MIN_LIMIT || (int) $raw['limit'] > self::MAX_LIMIT) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $limit = (int) $raw['limit'];
        }

        return ['mid' => $mid, 'limit' => $limit];
    }

    public function execute(array $param): array
    {
        $scope = self::SCOPE_BY_MID[(int) $param['mid']];

        $command  = app(QualityRebuild::class);
        $output   = new Output('buffer');
        $exitCode = $command->run(new Input(['--scope=' . $scope, '--limit=' . (int) $param['limit']]), $output);

        if ($exitCode !== 0) {
            throw new RuntimeException('quality:rebuild 返回非零退出码：' . $exitCode);
        }

        return ['scope' => $scope, 'limit' => (int) $param['limit'], 'exit_code' => $exitCode];
    }
}
