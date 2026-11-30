<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\LinkService;
use app\common\util\ApiResponse;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开友情链接列表（docs/contracts/openapi.yaml api-link 标签，
 * docs/contracts/theme-data.md「友情链接」一节，阶段 12「后台管理全集」
 * 计划任务包 12C）。无鉴权，只读 `status=1`（启用）的行；`type` 可选，
 * 不是 `0`/`1` 一律 422。
 *
 * 阶段 19「内容多语言」计划任务包 19J-1：按当前请求语言
 * （`Lang::getLangSet()`）返回 `name`，响应头 `Content-Language` 回显该
 * 语言（同 `app\api\controller\Website::index()` 既定写法）。
 */
final class Link extends BaseController
{
    public function __construct(App $app, private readonly LinkService $linkService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $raw = $this->request->get('type');

        $type = null;
        if ($raw !== null && $raw !== '') {
            if (!in_array($raw, ['0', '1', 0, 1], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $type = (int) $raw;
        }

        $lang = Lang::getLangSet();

        return ApiResponse::ok(['items' => $this->linkService->publicList($type, $lang)], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }
}
