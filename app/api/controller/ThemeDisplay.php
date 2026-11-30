<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\ThemeDisplayConfigService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 主题呈现层配置公开下发（阶段 19 任务包 P1-8，对齐总表 P1-8，v10
 * `application/api/controller/Config.php::get_mctheme()` 对应端点，
 * `docs/contracts/openapi.yaml` api-theme-display 标签）。
 *
 * v10 `get_mctheme()` 把整棵 `theme.*` 树原样公开下发，本端点对应
 * 同一消费面：无需鉴权，`ThemeDisplayConfigService` 全部 29 个分组均
 * 公开（见该类类文档），因此不做任何字段过滤。
 *
 * 与 `GET /api/site` 是两个独立端点（设计 §3.7 已论证：呈现层配置数据量
 * 明显更大，混进 `site` 会让"站点信息"这个语义变得臃肿，独立端点也更
 * 方便前端按需请求）。
 */
final class ThemeDisplay extends BaseController
{
    public function __construct(App $app, private readonly ThemeDisplayConfigService $themeDisplayConfigService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $data = $this->themeDisplayConfigService->getPublic();

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
