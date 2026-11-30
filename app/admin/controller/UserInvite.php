<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminInviteStatsService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台邀请统计与三级分销统计。
 * 只做入参校验 → 调用 `app\common\service\AdminInviteStatsService` → 出参，业务规则全部在 Service。
 */
final class UserInvite extends BaseController
{
    public function __construct(App $app, private readonly AdminInviteStatsService $adminInviteStatsService)
    {
        parent::__construct($app);
    }

    /** `GET /admin/users/invites`（v10 `User::invite`）。 */
    public function invites(): Response
    {
        $query                 = $this->request->get();
        [$page, $perPage, $wd] = $this->readCommonQuery($query, ['wd', 'page', 'per_page']);

        $result = $this->adminInviteStatsService->invites($wd, $page, $perPage);

        return $this->respond($result, $page, $perPage);
    }

    /** `GET /admin/users/{id}/reward`（v10 `User::reward`，`uid` 改为路径参数）。 */
    public function reward(int $id): Response
    {
        $query                 = $this->request->get();
        [$page, $perPage, $wd] = $this->readCommonQuery($query, ['level', 'wd', 'page', 'per_page']);

        // v10 `level` 为空（含未传）= 三级任一；非空时必须是数字串，是否落在 1/2/3 由 Service 判断。
        $level = null;
        if (array_key_exists('level', $query) && $query['level'] !== '') {
            if (!is_string($query['level']) || !ctype_digit($query['level'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $level = (int) $query['level'];
        }

        $result = $this->adminInviteStatsService->reward($id, $level, $wd, $page, $perPage);

        return $this->respond($result, $page, $perPage);
    }

    /**
     * 未知查询键 422；`page`/`per_page` 走既有 `Pagination` 口径；`wd` 必须是字符串。
     *
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     *
     * @return array{0: int, 1: int, 2: string} page, per_page, wd
     */
    private function readCommonQuery(array $query, array $allowedKeys): array
    {
        if (array_diff_key($query, array_flip($allowedKeys)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $wd = $query['wd'] ?? '';
        if (!is_string($wd)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [$page, $perPage, $wd];
    }

    /**
     * @param array{items: array<int, array<string, mixed>>, total: int, summary: array<string, mixed>} $result
     */
    private function respond(array $result, int $page, int $perPage): Response
    {
        return ApiResponse::ok([
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => (int) ceil($result['total'] / $perPage),
            ],
            'summary' => $result['summary'],
        ], (string) $this->request->traceId);
    }
}
