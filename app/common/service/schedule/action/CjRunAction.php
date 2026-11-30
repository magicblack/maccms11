<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\cj\CjContentService;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=cj_run`（对应 v10 `timming.php` 的 `cj`：自定义规则采集
 * 批量跑）。
 *
 * **v10 依据**（验收方补充决定要求写明判定条件）：
 * `application/api/controller/Timming.php::cj()` 无条件调用
 * `application/admin/controller/Cj.php::col_all()`；`col_all()` 设
 * `$this->_isall=1` 后调 `col_url()`——`col_url()` 处理完一页列表后，
 * `if($this->_isall==1){ ...; $this->col_content($param); exit; }`
 * 链式调用 `col_content()`；`col_content()` 同样在
 * `if($this->_isall==1){ ...; $param['ids']=implode(',',$ids); $param['limit']=999; $this->content_into($param); exit; }`
 * 把本轮刚抓到正文的全部 `$ids` 直接传给 `content_into()`（发布/入库）。
 * 也就是说 v10 的 `cj` 定时任务在同一次调用里连跑「取链接→取内容→发布」
 * 三阶段，且发布范围就是"本轮刚取到正文的这批内容"，全程无人工圈选。
 *
 * v11 按此对齐：`stage=fetch_content` 时，`CjContentService::
 * startContentFetch()` 带上 `auto_publish=true`，`ContentJob` 每条取
 * 内容成功后立即调用既有的 `CjContentService::startPublish()`
 * （不新写校验、不绕开该方法的节点归属/状态检查）把这一条也发布——
 * 发布范围即"这条刚成功取到正文的内容"，与 v10"本轮刚抓到的这批"同一
 * 语义（v11 按队列逐条处理，天然是逐条链式而非 v10 的整批一次性链式，
 * 结果集合一致）。管理端「取内容」按钮（`app\admin\controller\Cj::
 * fetchContent()`）不传 `auto_publish`，行为不变——仍只取正文，发布
 * 仍需站长在 CJ 暂存内容页手动勾选提交（人工触发与定时任务触发的审核
 * 强度本就不同，这一处区分不是遗漏）。
 *
 * `stage=all`：一条任务连跑三步，照 v10 `col_all()` 只抓第 1 个
 * 列表页，再取最多 20 条待抓正文并逐条发布，见 `CjContentService::startAllRun()`。
 *
 * `stage=fetch_urls`（默认，阶段一「取链接」）与 `stage=fetch_content`
 * （阶段二「取内容」+ 阶段三「发布」链式，`limit` 可选）——`limit` 仍是
 * 单纯的"这一轮最多取多少条正文"节流参数，不影响发布范围（发布范围永远
 * 等于本轮实际成功取到正文的内容，与 `limit` 是否命中上限无关）。
 *
 * **`assertParam()` 的返回值必须能被再次原样喂给 `assertParam()` 而不
 * 出错**（同 `CachePurgeAction` 类文档"round-trip 安全"一节，
 * `CustomScheduleTaskService` 每次保存都会重新校验库里已存的规范化
 * `param`）：`limit` 不适用时（`stage=fetch_urls`，或 `stage=
 * fetch_content` 且未显式传 `limit`）返回值里**不带 `limit` 键**——
 * 带一个值为 `null` 的 `limit` 键会在下一次保存时被"`limit` 只在
 * `stage=fetch_content` 时允许出现"这条规则拒绝。
 */
final class CjRunAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const STAGES = ['fetch_urls', 'fetch_content', 'all'];

    public function __construct(private readonly CjContentService $cjContentService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['node_id', 'stage', 'limit'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (!array_key_exists('node_id', $raw) || !$this->strictPosInt($raw['node_id'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $stage = 'fetch_urls';
        if (array_key_exists('stage', $raw)) {
            if (!is_string($raw['stage']) || !in_array($raw['stage'], self::STAGES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $stage = $raw['stage'];
        }

        $limit = null;
        if (array_key_exists('limit', $raw)) {
            if ($stage !== 'fetch_content') {
                // limit 只对 fetch_content 有意义，其它阶段传了视为非法组合，
                // 不静默忽略——避免站长以为对 fetch_urls 也生效。
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!$this->strictPosInt($raw['limit'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $limit = (int) $raw['limit'];
        }

        $result = ['node_id' => (int) $raw['node_id'], 'stage' => $stage];
        if ($limit !== null) {
            $result['limit'] = $limit;
        }

        return $result;
    }

    public function execute(array $param): array
    {
        $nodeId = (int) $param['node_id'];
        $queued = match ($param['stage']) {
            'fetch_urls' => $this->cjContentService->startUrlFetch($nodeId),
            'all'        => $this->cjContentService->startAllRun($nodeId),
            default      => $this->cjContentService->startContentFetch($nodeId, $param['limit'] ?? null, true),
        };

        return ['stage' => $param['stage'], 'queued' => $queued];
    }
}
