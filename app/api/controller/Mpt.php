<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\plugin\mpt\MptRuleService;
use app\common\util\ApiResponse;
use app\common\validate\MptUnlockRuleValidate;
use think\App;
use think\Response;

/**
 * `mpt`（会员付费点播）插件的前台购买入口（docs/contracts/openapi.yaml
 * api-mpt 标签，阶段 18「插件体系」计划任务包 18D）：花积分解锁一条按
 * 分类/专题批量定价的规则。与阶段 11C `Trade::unlockContent()`（单片
 * 解锁）是两个独立入口，业务规则全部在
 * `app\common\service\plugin\mpt\MptRuleService`。
 */
final class Mpt extends BaseController
{
    public function __construct(App $app, private readonly MptRuleService $mptRuleService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /api/mpt/rules/unlock`：花积分解锁一条规则。
     */
    public function unlockRule(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, MptUnlockRuleValidate::class);

        $result = $this->mptRuleService->unlock($this->authUser()->id, (int) $data['rule_id']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
