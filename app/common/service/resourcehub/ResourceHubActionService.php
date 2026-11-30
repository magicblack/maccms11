<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectTypeSyncService;
use app\common\service\schedule\CustomScheduleTaskService;
use think\facade\Db;

/**
 * 资源站中心卡片上按 URL 的一键操作（，v10 `ResourceHub::syncTypes()`/`autoBind()`+`autoPlayer()`/
 * `addTimming()`/`quickCollect()`）。v10 这些按钮只凭 URL 工作；v11 的分类同步、绑定、定时采集都以 `collect`
 * 行为单位，所以每个动作先 {@see ResourceHubService::ensureCollect()}（已有同 URL 的行就复用，否则同「加入采集」
 * 自动建一行），再调既有 Service。计划见 。
 */
final class ResourceHubActionService
{
    /** v10 `resourcehub.js` 定时采集弹框的选项（小时）；0 = 全部（`ac=all`）。 */
    public const TIMING_HOURS = [2, 12, 24, 48, 168, 0];

    private const TIMING_WEEKS = '0,1,2,3,4,5,6';

    public function __construct(
        private readonly ResourceHubService $resourceHubService,
        private readonly CollectTypeSyncService $typeSyncService,
        private readonly ResourceHubPlayerService $playerService,
        private readonly CustomScheduleTaskService $taskService,
    ) {
    }

    /**
     * 同步分类：远端全部分类按 v10 语义建到本站（同 mid 精确名去重、30 字上限），建为顶级分类。
     *
     * @return array{collect_id: int, collect_created: bool, added: int, skipped: int, message: string}
     */
    public function syncTypes(string $url): array
    {
        $collect = $this->resourceHubService->ensureCollect($url);

        return $collect + $this->typeSyncService->syncTypes($collect['collect_id'], null, 0);
    }

    /**
     * 自动配置 = 自动绑定（精确 → 自定义规则 → 模糊，已绑定不覆盖）+ 自动补建播放器。远端没有可识别的播放来源
     * 不算失败（绑定已经做完），`players_added=0`。
     *
     * @return array{collect_id: int, collect_created: bool, bound: int, total: int, players: list<string>, players_added: int}
     */
    public function autoConfig(string $url, int $type): array
    {
        $collect = $this->resourceHubService->ensureCollect($url);
        $bind    = $this->typeSyncService->autoBind($collect['collect_id']);

        try {
            $player = $this->playerService->autoAdd($url, $type);
        } catch (ApiException $e) {
            if ($e->code() !== ErrorCode::ResourceHubNoPlayerFound) {
                throw $e;
            }
            $player = ['players' => [], 'added' => 0];
        }

        return $collect + [
            'bound'         => $bind['bound'],
            'total'         => $bind['total'],
            'players'       => $player['players'],
            'players_added' => $player['added'],
        ];
    }

    /**
     * 加入定时采集：建一个每天每小时执行的 `collect_run` 自定义任务（v10 `addTimming` 写 `extra/timming.php`）。
     * 任务名按「资源站 + 小时数」确定，同名由 `custom_schedule_task.uk_name` 拒绝（422
     * `custom_schedule_task_name_duplicate`），不覆盖站长已调整过的任务。
     *
     * @return array{collect_id: int, collect_created: bool, task: array<string, mixed>}
     */
    public function addTiming(string $url, int $hours, int $adminId): array
    {
        if (!in_array($hours, self::TIMING_HOURS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $collect = $this->resourceHubService->ensureCollect($url);
        $name    = (string) Db::name('collect')->where('id', $collect['collect_id'])->value('name');
        $param   = $hours === 0
            ? ['collect_id' => $collect['collect_id'], 'ac' => 'all']
            : ['collect_id' => $collect['collect_id'], 'ac' => 'hours', 'h' => $hours];

        $task = $this->taskService->create([
            'name'          => self::timingTaskName($url, $hours),
            'description'   => (string) lang('resource_hub.timing_description', ['name' => $name]),
            'action_type'   => 'collect_run',
            'param'         => $param,
            'schedule_type' => 'weekly_hourly',
            'weeks'         => self::TIMING_WEEKS,
            'hours'         => implode(',', array_map(static fn (int $h): string => sprintf('%02d', $h), range(0, 23))),
        ], $adminId);

        return $collect + ['task' => $task];
    }

    /**
     * 进入资源库：静默自动绑定 + 静默补建播放器（任何失败都不阻塞），返回采集行 id，前端随即进入远端浏览页。
     *
     * @return array{collect_id: int, collect_created: bool}
     */
    public function quickCollect(string $url, int $type): array
    {
        $collect = $this->resourceHubService->ensureCollect($url);
        $this->typeSyncService->autoBindSilently($collect['collect_id']);
        $this->playerService->autoAddSilently($url, $type);

        return $collect;
    }

    /** v10 `resourcehub_<md5(url)>`，追加小时数（全部为 `all`）让同一资源站的不同时段可以并存。 */
    public static function timingTaskName(string $url, int $hours): string
    {
        return 'resourcehub_' . md5($url) . '_' . ($hours === 0 ? 'all' : 'h' . $hours);
    }
}
