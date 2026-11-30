<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentListApiGuard;
use app\common\service\ContentVoteService;
use app\common\service\MangaCounterService;
use app\common\service\MangaPublicService;
use app\common\service\PasswordUnlockService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ContentVoteHttpCookies;
use app\common\validate\DiggRequestValidate;
use app\common\validate\MangaPublicListValidate;
use app\common\validate\PasswordVerifyValidate;
use app\common\validate\ScoreRequestValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开漫画查询与计数接入（docs/contracts/openapi.yaml api-manga 标签，
 * 阶段 3C「文章漫画前台」计划；阶段 6A「播放/阅读/下载流程」计划新增密码
 * 校验）。无需鉴权；只做「校验形状 → 调用 Service → 出参」，具体业务规则在
 * `app\common\service\MangaPublicService`（查询/筛选/排序、可见性、受限
 * 置空）、`app\common\service\MangaCounterService`（点击计数，v11 新增，
 * v10 缺失——见阶段计划「已知差异」）、
 * `app\common\service\PasswordUnlockService`（密码校验与解锁证据写入）与
 * `app\common\service\ContentVoteService`（阶段 6C「顶踩与评分」计划，
 * 顶踩/评分，均无需登录，成功一律 204 无响应体）。
 */
final class Manga extends BaseController
{
    public function __construct(
        App $app,
        private readonly MangaPublicService $mangaPublicService,
        private readonly MangaCounterService $mangaCounterService,
        private readonly PasswordUnlockService $passwordUnlock,
        private readonly UserAuthService $userAuthService,
        private readonly ContentVoteService $contentVote,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, MangaPublicListValidate::class);
        // ：`content_list.api_page_guard` 开启时按 v10 `ajax/data` 钳制页码与每页条数（出厂关闭）。
        $query = $this->app->make(ContentListApiGuard::class)->apply($query);

        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $result   = $this->mangaPublicService->list($query, $lang, $identity);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function show(int $id): Response
    {
        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $detail   = $this->mangaPublicService->detail($id, $lang, $identity);

        return ApiResponse::ok($detail, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function chapter(int $id, int $sid, int $nid): Response
    {
        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $result   = $this->mangaPublicService->chapter($id, $sid, $nid, $lang, $identity);
        if ($result === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return ApiResponse::ok($result, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function hit(int $id): Response
    {
        return ApiResponse::ok($this->mangaCounterService->hit($id), (string) $this->request->traceId);
    }

    public function verifyPassword(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, PasswordVerifyValidate::class);

        // 契约 PasswordVerifyRequest 是 `additionalProperties: false`。
        if (array_diff_key($data, ['pwd' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->passwordUnlock->verify('manga', 'view', $id, (string) $data['pwd'], $identity);

        return ApiResponse::ok(['unlocked' => true], (string) $this->request->traceId);
    }

    public function digg(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DiggRequestValidate::class);

        if (array_diff_key($data, ['direction' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $delta    = $this->contentVote->digg('manga', $id, (string) $data['direction'], $user, $identity);

        $response = ApiResponse::noContent((string) $this->request->traceId);
        if ($delta['up'] !== 0 || $delta['down'] !== 0) {
            $response = ContentVoteHttpCookies::attachDiggCookie($response, 'manga', $id);
        }

        return $response;
    }

    public function score(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ScoreRequestValidate::class);

        if (array_diff_key($data, ['score' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->contentVote->score('manga', $id, (int) $data['score'], $user, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
