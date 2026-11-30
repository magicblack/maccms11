<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\CardService;
use app\common\util\ApiResponse;
use app\common\validate\AdminCardBatchCreateValidate;
use app\common\validate\CardDeleteAllValidate;
use app\common\validate\CardIdsValidate;
use app\common\validate\CardListValidate;
use think\App;
use think\Response;

/**
 * 后台卡密管理（docs/contracts/admin-trade.md，阶段 11「会员变现」计划
 * 任务包 11C），权限点 `card.manage`（生成）/`card.read`（列表）。
 */
final class Card extends BaseController
{
    /**
     * `DELETE /admin/cards` 全量清空的确认字段精确值（阶段 19W 返工
     * 第 1 项），见 `CardIdsValidate` 类文档。
     */
    private const DELETE_ALL_CONFIRM = 'DELETE_ALL_CARDS';

    public function __construct(App $app, private readonly CardService $cardService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /admin/cards/batch`：批量生成卡密，明文口令**只在这次响应里
     * 出现**，此后任何接口都读不到明文（`card.password` 只存哈希）。
     */
    public function batch(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminCardBatchCreateValidate::class);

        if (array_diff_key($data, ['count' => true, 'money' => true, 'points' => true, 'no_charset' => true, 'pwd_charset' => true, 'format' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $noCharset  = array_key_exists('no_charset', $data) ? (string) $data['no_charset'] : 'mixed';
        $pwdCharset = array_key_exists('pwd_charset', $data) ? (string) $data['pwd_charset'] : 'mixed';
        $format     = array_key_exists('format', $data) ? (string) $data['format'] : 'json';
        $result     = $this->cardService->batchCreate((int) $data['count'], (string) $data['money'], (int) $data['points'], $noCharset, $pwdCharset);

        if ($format === 'csv') {
            // 阶段 19W 返工第 3 项（作者 2026-09-25 裁定）：全流程唯一
            // 能拿到明文口令的窗口，见 CardService::formatBatchCsv()
            // 类文档。请求体（count/money/points/no_charset/pwd_charset/format）
            // 不含口令，全局 AdminAuditLogger 只记请求体，天然不记口令，
            // 不需要额外脱敏处理。
            $content = CardService::formatBatchCsv($result);

            return Response::create($content, 'html')->header([
                'Content-Type'        => 'text/csv',
                'Content-Disposition' => 'attachment; filename="card_batch_' . date('Y-m-d') . '.csv"',
                'X-Trace-Id'          => (string) $this->request->traceId,
            ]);
        }

        return ApiResponse::ok(['items' => $result], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/cards`：卡密列表，不回显口令哈希（无实际用途，回显只会
     * 徒增泄露面）。阶段 18R「列表筛选参数与批量操作」计划新增
     * `sale_status`/`use_status`/`wd` 筛选，阶段 19W「后台运营补齐
     * （二）」计划补 `time`，未知查询键 422（口径同
     * `app\admin\controller\Coupon`）。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, CardListValidate::class);

        $allowedKeys = self::listFilterKeys() + ['page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->cardService->adminList(self::extractFilters($query), $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/cards/export`（阶段 19W「后台运营补齐（二）」计划）：
     * 与 `index()` 同一套筛选（不接受 `page`/`per_page`，导出不分页），
     * 写法照抄 `app\admin\controller\Site::export()`。
     */
    public function export(): Response
    {
        $query = $this->request->get();
        $this->validate($query, CardListValidate::class);

        if (array_diff_key($query, self::listFilterKeys()) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $content = $this->cardService->exportCsv(self::extractFilters($query));

        return Response::create($content, 'html')->header([
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => 'attachment; filename="card_' . date('Y-m-d') . '.csv"',
            'X-Trace-Id'          => (string) $this->request->traceId,
        ]);
    }

    /**
     * `DELETE /admin/cards`（阶段 19W「后台运营补齐（二）」计划，返工
     * 第 1 项补 `all`+`confirm` 全量清空分支）：请求体带 `all` 键就走
     * `CardDeleteAllValidate`（全量清空形态），否则走 `CardIdsValidate`
     * （按 id 批量删除，写法照抄
     * `app\admin\controller\Link::destroyBatch()`）——两个独立校验器
     * 分流的原因见 `CardIdsValidate` 类文档「两个校验器分流」一节
     * （ThinkValidate 通配符规则的已知行为，不能靠一个校验器里给 `ids`
     * 加"可选"来蒙混）。全量清空要求精确匹配
     * `confirm=DELETE_ALL_CARDS`，缺失/不匹配一律 422。两种形态互斥，
     * 各自不接受对方专属字段（`all=true` 时出现 `ids` 或反之，都视为
     * 未知字段 422，避免调用方误以为 `ids` 在全量清空下还会生效）。
     *
     * 审计：本方法是全局 `AdminAuditLogger` 覆盖范围内的 DELETE 请求，
     * 自动写入 `admin_audit`（含请求体 `all`），不需要在这里手写审计
     * 日志，见该中间件类文档、`AuditFieldMasker::SAFE_FIELDS` 里 `all`
     * 的收录说明。
     */
    public function destroyBatch(): Response
    {
        $data = (array) $this->request->delete();

        if (array_key_exists('all', $data)) {
            $this->validate($data, CardDeleteAllValidate::class);

            if (array_diff_key($data, ['all' => true, 'confirm' => true]) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!(bool) $data['all'] || $data['confirm'] !== self::DELETE_ALL_CONFIRM) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $deleted = $this->cardService->deleteAll();

            return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
        }

        $this->validate($data, CardIdsValidate::class);

        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->cardService->deleteMany(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    /**
     * @return array<string, bool>
     */
    private static function listFilterKeys(): array
    {
        return ['sale_status' => true, 'use_status' => true, 'time' => true, 'wd' => true];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private static function extractFilters(array $query): array
    {
        $filters = [];
        foreach (['sale_status', 'use_status'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (int) $query[$key];
            }
        }
        foreach (['time', 'wd'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        return $filters;
    }
}
