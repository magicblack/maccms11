<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\UserRecordService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\UserPlayHistoryPreviewValidate;
use app\common\validate\UserReadChaptersValidate;
use app\common\validate\UserRecordClearValidate;
use app\common\validate\UserRecordListValidate;
use app\common\validate\UserRecordUpsertValidate;
use think\App;
use think\Response;

/**
 * 前台会员「收藏/想看/播放历史与续播」（docs/contracts/openapi.yaml
 * api-user-record 标签，阶段 6 计划任务包 6B「收藏与观看历史」）。全部端点
 * 需要登录（路由层挂 `app\api\middleware\UserAuth`），只做「校验形状 → 调用
 * Service → 出参」，业务规则均在 `app\common\service\UserRecordService`。
 */
final class UserRecord extends BaseController
{
    public function __construct(App $app, private readonly UserRecordService $userRecordService)
    {
        parent::__construct($app);
    }

    public function create(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, UserRecordUpsertValidate::class);

        $record = $this->userRecordService->upsert($this->authUser(), $data, ClientIp::resolve($this->request));

        return ApiResponse::ok($record, (string) $this->request->traceId);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, UserRecordListValidate::class);

        $result = $this->userRecordService->list($this->authUser(), $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function playHistoryPreview(): Response
    {
        $query = (array) $this->request->get();
        $this->validate($query, UserPlayHistoryPreviewValidate::class);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 3;
        $mid     = array_key_exists('mid', $query) ? (int) $query['mid'] : null;

        $result = $this->userRecordService->listPlayMerged($this->authUser(), $mid, $page, $perPage);
        $items  = array_map(static function (array $row): array {
            // 侧栏不用，历史页删整组要靠 group_ids；episode_watched 仍对前端可选。
            unset($row['episode_watched']);

            return $row;
        }, $result['items']);

        return ApiResponse::ok([
            'items'    => $items,
            'total'    => $result['total'],
            'page'     => $result['page'],
            'per_page' => $result['per_page'],
        ], (string) $this->request->traceId);
    }

    public function readChapters(): Response
    {
        $query = $this->request->get();
        $this->validate($query, UserReadChaptersValidate::class);

        $data = $this->userRecordService->readChapters($this->authUser(), $query);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function delete(int $id): Response
    {
        $this->userRecordService->delete($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function clear(): Response
    {
        $query = $this->request->get();
        $this->validate($query, UserRecordClearValidate::class);

        $this->userRecordService->clear($this->authUser(), $query);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `Auth::me()` 的既有取法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
