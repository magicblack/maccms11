<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectBrowseService;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectProbeService;
use app\common\service\collect\CollectService;
use app\common\service\collect\CollectSourceClient;
use app\common\service\collect\CollectTypeSyncService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\util\ApiResponse;
use app\common\validate\ConcernsStrictIntegers;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台资源站采集配置（docs/contracts/openapi.yaml admin-collect 标签，
 * 阶段 8「采集与数据交换」计划 8B，权限点 `collect.read`/`collect.create`/
 * `collect.update`/`collect.delete`）。运行（run）相关端点见
 * `app\admin\controller\CollectRun`。只做入参校验形状 → 调用 Service →
 * 出参，业务规则全部在 `CollectService`/`CollectSourceClient`。
 */
final class Collect extends BaseController
{
    use ConcernsStrictIntegers;

    /** `POST /admin/collects/:id/categories/sync` 的 `names` 上限。 */
    private const SYNC_NAMES_MAX = 500;

    public function __construct(
        App $app,
        private readonly CollectService $collectService,
        private readonly CollectSourceClient $sourceClient,
        private readonly CollectTypeSyncService $typeSyncService,
        private readonly CollectProbeService $probeService,
        private readonly CollectBrowseService $browseService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->collectService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->collectService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->collectService->create($data), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->collectService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->collectService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * 测试连接：拉资源站首页 `ac=list`。独立审核第二轮返工 P2-5：不再是
     * "恒 200、连通性体现在 `reachable` 字段"的诊断性质探测——网络/解析/
     * 出站拦截失败与 `categories()` 对称处理，统一映射到明确的错误码
     * `collect_source_unreachable`（502），不再吞掉失败原样回 200。
     *
     * 阶段 18M：成功/失败均经 `CollectService::recordCheckResult()` 落库
     * 一次健康检测结果，供资源站中心列表的状态圆点使用；**对外的 502
     * 行为逐字不变，只是多了一次落库，且落库必须在抛出之前完成**——不
     * 与 `categories()` 共用 `fetchFromSource()`，因为后者只负责映射
     * 异常、没有落库这一步。失败归类只写
     * `CollectCheckError::classify()` 算出的固定归类词，绝不写
     * `$e->getMessage()`（可能带出资源站 URL 与 appkey，见该枚举类文档）。
     */
    public function testConnection(int $id): Response
    {
        $collect = $this->collectService->findRaw($id);

        $startedAt = microtime(true);
        try {
            $result = $this->sourceClient->fetchPage($collect, ['ac' => 'list'], 1);
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CollectParseException $e) {
            $this->collectService->recordCheckResult($id, CollectCheckStatus::Failed, null, CollectCheckError::classify($e));

            // ：只有解析失败才带地址与响应开头；拦截/网络/超限仍不区分原因。
            throw new ApiException(ErrorCode::CollectSourceUnreachable, $e instanceof CollectParseException ? $e->getMessage() : null);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $checkedAt = $this->collectService->recordCheckResult($id, CollectCheckStatus::Ok, $latencyMs, null);

        return ApiResponse::ok([
            'total'        => $result['total'],
            'pagecount'    => $result['pagecount'],
            'check_status' => CollectCheckStatus::Ok->value,
            'checked_at'   => $checkedAt,
        ], (string) $this->request->traceId);
    }

    /**
     * 测试未保存的资源站：`type` 为空时先 JSON 后 XML，返回探测到的格式与远端总数。
     */
    public function test(): Response
    {
        $input = $this->collectService->probeInput((array) $this->request->post());

        return ApiResponse::ok($this->probeService->probe($input), (string) $this->request->traceId);
    }

    /**
     * 拉远端分类列表，附带当前已绑定的本站 `type_id`（未绑定为 `null`）。
     */
    public function categories(int $id): Response
    {
        $collect = $this->collectService->detail($id);

        $remote = $this->fetchFromSource(fn () => $this->sourceClient->fetchCategories($this->collectService->findRaw($id)));

        $binding = (array) $collect['binding'];
        $items   = array_map(static fn (array $c): array => [
            'id'      => $c['id'],
            'name'    => $c['name'],
            'type_id' => $binding[$c['id']] ?? null,
        ], $remote);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /**
     * 浏览远端条目：`pg`/`t`/`wd`，返回分页、远端分类与条目
     * （带本站绑定）、同 mid 的本站分类。
     */
    public function remoteItems(int $id): Response
    {
        $query = [
            'pg' => $this->request->get('pg', ''),
            't'  => $this->request->get('t', ''),
            'wd' => $this->request->get('wd', ''),
        ];

        return ApiResponse::ok($this->fetchFromSource(fn () => $this->browseService->remoteItems($id, $query)), (string) $this->request->traceId);
    }

    /**
     * 独立审核第二轮返工 P2-5：`testConnection()`/`categories()` 共用的对称
     * 异常处理——出站拦截、网络层错误、响应体超限、响应解析失败，统一映射
     * 到 `collect_source_unreachable`（502），不区分具体原因，避免把内网
     * 探测细节（是否命中黑名单地址段等）暴露给调用方。
     *
     * @template T
     *
     * @param callable(): T $fetch
     *
     * @return T
     */
    private function fetchFromSource(callable $fetch): mixed
    {
        try {
            return $fetch();
        } catch (CollectParseException $e) {
            // ：解析失败带上打码后的采集地址与响应开头，站长能看出地址指向了网页。
            throw new ApiException(ErrorCode::CollectSourceUnreachable, $e->getMessage());
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException) {
            throw new ApiException(ErrorCode::CollectSourceUnreachable);
        }
    }

    /**
     * 单条/批量绑定：请求体 `{"bindings": {"<远端分类id>": <本站 type_id>, ...}}`。
     */
    public function bind(int $id): Response
    {
        $data     = (array) $this->request->put();
        $bindings = $data['bindings'] ?? null;
        if (!is_array($bindings) || $bindings === []) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }

        $normalized = [];
        foreach ($bindings as $remoteId => $typeId) {
            if (!$this->strictPosInt($typeId)) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            $normalized[(string) $remoteId] = (int) $typeId;
        }

        return ApiResponse::ok($this->collectService->bindMany($id, $normalized), (string) $this->request->traceId);
    }

    /**
     * 一键同步分类：请求体均可选——`{"names": ["动作片", ...], "pid": 0}`。`names` 缺省时
     * 服务端自己拉该资源站的远端分类；给了则必须是 1-500 个字符串（空数组同 v10 判参数错误）。
     */
    public function syncCategories(int $id): Response
    {
        $data = (array) $this->request->post();

        $names = null;
        if (array_key_exists('names', $data)) {
            $names = $data['names'];
            if (!is_array($names) || !array_is_list($names) || $names === [] || count($names) > self::SYNC_NAMES_MAX) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            foreach ($names as $name) {
                if (!is_string($name)) {
                    return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
                }
            }
        }

        $pid = 0;
        if (array_key_exists('pid', $data)) {
            if (!$this->strictUint($data['pid'])) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            $pid = (int) $data['pid'];
        }

        return ApiResponse::ok($this->typeSyncService->syncTypes($id, $names, $pid), (string) $this->request->traceId);
    }

    /**
     * 自动绑定：无请求体，补全未绑定的远端分类，已绑定的不覆盖。
     */
    public function autoBind(int $id): Response
    {
        return ApiResponse::ok($this->typeSyncService->autoBind($id), (string) $this->request->traceId);
    }

    /**
     * 清除绑定：请求体 `{"remote_ids": ["5","8"]}` 清除指定几条，或
     * `{"all": true}` 清空全部。
     */
    public function unbind(int $id): Response
    {
        $data      = (array) $this->request->delete();
        $all       = (bool) ($data['all'] ?? false);
        $remoteIds = $data['remote_ids'] ?? [];

        if (!$all) {
            if (!is_array($remoteIds) || !array_is_list($remoteIds)) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            $remoteIds = array_map('strval', $remoteIds);
        }

        return ApiResponse::ok($this->collectService->unbind($id, $remoteIds, $all), (string) $this->request->traceId);
    }
}
