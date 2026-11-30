<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\aichat\external\ExternalSyncRunner;
use app\common\service\ConfigService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 站外目录同步。`POST /admin/ai-search/sync`，请求体可选 `provider`（只跑该数据源的到期任务）。
 * `ai_search.ext_enabled` 关闭 -> 422 `ai_search_ext_sync_disabled`。权限点 `config.update`（v10 属系统配置动作）。规则见 `ExternalSyncRunner`。
 */
final class AiSearchSync extends BaseController
{
    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly ExternalSyncRunner $runner,
    ) {
        parent::__construct($app);
    }

    public function sync(): Response
    {
        $provider = $this->request->post('provider', '');
        if (!is_string($provider) || mb_strlen($provider) > 32) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!(bool) $this->configService->get('ai_search')['ext_enabled']) {
            throw new ApiException(ErrorCode::AiSearchExtSyncDisabled);
        }

        return ApiResponse::ok($this->runner->runDueJobs(trim($provider)), (string) $this->request->traceId);
    }
}
