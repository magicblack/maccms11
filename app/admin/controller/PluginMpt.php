<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\plugin\mpt\MptRuleService;
use app\common\util\ApiResponse;
use app\common\validate\AdminMptRuleListValidate;
use app\common\validate\AdminMptRuleSaveValidate;
use app\common\validate\AdminMptRuleUpdateValidate;
use app\common\validate\AdminMptUnlockListValidate;
use think\App;
use think\Response;

/**
 * `mpt`（会员付费点播）插件的后台管理接口（docs/contracts/openapi.yaml
 * admin-plugin-mpt 标签，阶段 18「插件体系」计划任务包 18D）：批量定价
 * 规则的增删改查、解锁记录查询。只做「入参校验 → 调用
 * `app\common\service\plugin\mpt\MptRuleService` → 出参」，业务规则全部在该
 * Service。权限点沿用 18A 的 `plugin.read`（只读端点）/`plugin.update`
 * （写端点），未另开新权限点。
 */
final class PluginMpt extends BaseController
{
    public function __construct(App $app, private readonly MptRuleService $mptRuleService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/plugins/mpt/rules`：可按 `scope_type`/`status` 筛选。
     */
    public function rules(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminMptRuleListValidate::class);

        $allowedKeys = ['scope_type' => true, 'status' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $scopeType = array_key_exists('scope_type', $query) ? (string) $query['scope_type'] : null;
        $status    = array_key_exists('status', $query) ? (int) $query['status'] : null;

        $result = $this->mptRuleService->listRules($page, $perPage, $scopeType, $status);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function showRule(int $id): Response
    {
        $rule = $this->mptRuleService->showRule($id);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function storeRule(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminMptRuleSaveValidate::class);

        if (array_diff_key($data, ['scope_type' => true, 'scope_id' => true, 'points' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rule = $this->mptRuleService->createRule((string) $data['scope_type'], (int) $data['scope_id'], (int) $data['points']);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function updateRule(int $id): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, AdminMptRuleUpdateValidate::class);

        if (array_diff_key($data, ['points' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $points = array_key_exists('points', $data) ? (int) $data['points'] : null;
        $status = array_key_exists('status', $data) ? (int) $data['status'] : null;

        $rule = $this->mptRuleService->updateRule($id, $points, $status);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function destroyRule(int $id): Response
    {
        $this->mptRuleService->deleteRule($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/plugins/mpt/unlocks`：可按 `user_id`/`rule_id`/
     * `scope_type`/`scope_id` 筛选（后两者见独立审核 P1-1 返工——
     * `rule_id` 只是解锁时的规则快照，`scope_type`+`scope_id` 才是
     * `plugin_mpt_unlock` 真正的唯一身份）。
     */
    public function unlocks(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminMptUnlockListValidate::class);

        $allowedKeys = ['user_id' => true, 'rule_id' => true, 'scope_type' => true, 'scope_id' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $userId    = array_key_exists('user_id', $query) ? (int) $query['user_id'] : null;
        $ruleId    = array_key_exists('rule_id', $query) ? (int) $query['rule_id'] : null;
        $scopeType = array_key_exists('scope_type', $query) ? (string) $query['scope_type'] : null;
        $scopeId   = array_key_exists('scope_id', $query) ? (int) $query['scope_id'] : null;

        $result = $this->mptRuleService->listUnlocks($page, $perPage, $userId, $ruleId, $scopeType, $scopeId);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }
}
