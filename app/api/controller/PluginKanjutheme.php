<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\plugin\kanjutheme\KanjuAnnouncementService;
use app\common\service\plugin\kanjutheme\KanjuLibraryService;
use app\common\service\plugin\kanjutheme\KanjuPreferencesService;
use app\common\service\plugin\kanjutheme\KanjuReportService;
use app\common\service\plugin\kanjutheme\KanjuSkipSettingsService;
use app\common\service\plugin\kanjutheme\KanjuSuggestService;
use app\common\service\plugin\kanjutheme\KanjuTodayCollectionService;
use app\common\service\plugin\kanjutheme\MidnightFeedService;
use app\common\service\plugin\kanjutheme\MidnightPlaylistService;
use app\common\service\plugin\kanjutheme\PlaylistService;
use app\common\service\plugin\kanjutheme\ShortDramaFeedService;
use app\common\service\plugin\kanjutheme\WatchCalendarService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * kanjutheme 前台 JSON API（前缀 `/api/plugins/kanjutheme`）。
 * AI 会话 / 流式 / 文生图 / 语音已改接核心 `/api/ai/*`，不再挂本控制器。
 */
final class PluginKanjutheme extends BaseController
{
    /** `library/status` 单次最多查多少部（防超长 IN 列表）。 */
    private const LIBRARY_STATUS_MAX = 100;

    public function __construct(
        App $app,
        private readonly PlaylistService $playlists,
        private readonly WatchCalendarService $watchCalendar,
        private readonly ShortDramaFeedService $shortDramaFeed,
        private readonly MidnightFeedService $midnightFeed,
        private readonly MidnightPlaylistService $midnightPlaylists,
        private readonly KanjuSuggestService $kanjuSuggest,
        private readonly KanjuReportService $kanjuReports,
        private readonly KanjuAnnouncementService $kanjuAnnouncements,
        private readonly KanjuSkipSettingsService $kanjuSkip,
        private readonly KanjuPreferencesService $kanjuPreferences,
        private readonly KanjuTodayCollectionService $kanjuToday,
        private readonly KanjuLibraryService $kanjuLibrary,
        private readonly UserAuthService $userAuth,
    ) {
        parent::__construct($app);
    }

    public function playlistsIndex(): Response
    {
        $kind  = (string) $this->request->get('kind', 'movies');
        $vodId = (int) $this->request->get('vod_id', 0);
        $items = $this->playlists->listMine($this->authUser()->id, $kind, $vodId);

        return ApiResponse::ok(['list' => $items], (string) $this->request->traceId);
    }

    public function playlistsExplore(): Response
    {
        $sort    = (string) $this->request->get('sort', 'hot');
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $result  = $this->playlists->explore($sort, $page, $perPage);

        return ApiResponse::paginated(
            $result['items'],
            $result['page'],
            $result['per_page'],
            $result['total'],
            (string) $this->request->traceId,
        );
    }

    public function playlistsShow(int $id): Response
    {
        $viewer = $this->optionalUserId();
        $data   = $this->playlists->detail($id, $viewer);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsStore(): Response
    {
        $title      = (string) $this->request->post('title', '');
        $summary    = (string) $this->request->post('summary', '');
        $visibility = (int) $this->request->post('visibility', 0);
        $kind       = (string) $this->request->post('kind', 'movies');
        $data       = $this->playlists->create($this->authUser()->id, $title, $summary, $visibility, $kind);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsUpdate(int $id): Response
    {
        $body  = (array) $this->request->param();
        $patch = [];
        foreach (['title', 'summary', 'cover', 'visibility'] as $key) {
            if (array_key_exists($key, $body)) {
                $patch[$key] = $body[$key];
            }
        }
        $data = $this->playlists->update($this->authUser()->id, $id, $patch);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsDestroy(int $id): Response
    {
        $this->playlists->delete($this->authUser()->id, $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function playlistsAddItem(int $id): Response
    {
        $vodId = (int) $this->request->post('vod_id', 0);
        $data  = $this->playlists->addItem($this->authUser()->id, $id, $vodId);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsRemoveItem(int $id, int $vod_id): Response
    {
        $this->playlists->removeItem($this->authUser()->id, $id, $vod_id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function playlistsShare(int $id): Response
    {
        $data = $this->playlists->share($this->authUser()->id, $id);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsFavorites(): Response
    {
        $kind  = (string) $this->request->get('kind', 'movies');
        $items = $this->playlists->listFavorited($this->authUser()->id, $kind);

        return ApiResponse::ok(['list' => $items], (string) $this->request->traceId);
    }

    public function playlistsFavorite(int $id): Response
    {
        $data = $this->playlists->favorite($this->authUser()->id, $id);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsUnfavorite(int $id): Response
    {
        $data = $this->playlists->unfavorite($this->authUser()->id, $id);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function playlistsByCode(string $code): Response
    {
        $data = $this->playlists->byCode($code, $this->optionalUserId());

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function watchCalendarSummary(): Response
    {
        $week = (string) $this->request->get('week', 'current');
        $data = $this->watchCalendar->summary($week);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function watchCalendarIndex(): Response
    {
        $data = $this->watchCalendar->calendar((array) $this->request->get());

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function shortDramaFeed(): Response
    {
        $limit  = (int) $this->request->get('limit', 12);
        $cursor = (string) $this->request->get('cursor', '');
        $data   = $this->shortDramaFeed->feed($this->request, $limit, $cursor);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function midnightFeed(): Response
    {
        $limit  = (int) $this->request->get('limit', 12);
        $cursor = (string) $this->request->get('cursor', '');
        $data   = $this->midnightFeed->feed($this->request, $limit, $cursor);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /** AI 生成片单等待环：午夜分类随机封面（装饰用，非生成结果）。 */
    public function midnightGenCovers(): Response
    {
        $limit = (int) $this->request->get('limit', 12);
        $data  = $this->midnightPlaylists->genCovers($this->request, $limit);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function midnightPlaylistsTopPlay(): Response
    {
        $data = $this->midnightPlaylists->playPreset($this->request, $this->authUser()->id, 'top');

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function midnightPlaylistsRandomPlay(): Response
    {
        $data = $this->midnightPlaylists->playPreset($this->request, $this->authUser()->id, 'random');

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function midnightPlaylistsSimilarPlay(): Response
    {
        $vodId = (int) $this->request->post('vod_id', 0);
        $data  = $this->midnightPlaylists->playSimilar($this->request, $this->authUser()->id, $vodId);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /** 午夜 AI 智能推荐：202 + AI 片单任务视图（轮询同核心 generations）。 */
    public function midnightPlaylistsSmartPlay(): Response
    {
        $body  = $this->request->post();
        $count = $body['count'] ?? null;
        // 允许可选 `scope_midnight: true`（与核心片单字段对齐）；本接口始终午夜池，其它取值 422。
        if (array_diff_key($body, ['count' => true, 'scope_midnight' => true]) !== []
            || ($count !== null && !is_int($count) && !(is_string($count) && preg_match('/\A[0-9]{1,3}\z/', $count) === 1))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (array_key_exists('scope_midnight', $body)) {
            $scope = $body['scope_midnight'];
            if ($scope !== true && $scope !== 1 && $scope !== '1' && $scope !== 'true') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        $data = $this->midnightPlaylists->playSmart(
            $this->request,
            $this->authUser()->id,
            $count === null ? null : (int) $count,
        );

        return ApiResponse::ok($data, (string) $this->request->traceId, 202);
    }

    public function suggestIndex(): Response
    {
        $mode = (string) $this->request->get('mode', 'home');
        $q    = (string) $this->request->get('q', '');
        $lang = Lang::getLangSet();
        // 访客口径同 `Search::suggest()`：登录会员 id 或游客，各自再拼 UA
        $userId    = $this->optionalUserId() ?? 0;
        $agent     = $this->request->header('user-agent', '');
        $visitorId = md5(($userId > 0 ? 'u:' . $userId : 'guest') . '|' . (is_string($agent) ? $agent : ''));
        $data      = $this->kanjuSuggest->suggest($mode, $q, $lang, ClientIp::resolve($this->request), $visitorId);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function reportsBatch(): Response
    {
        $events = $this->request->post('events');
        if (!is_array($events)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $userId   = $this->optionalUserId() ?? 0;
        $clientId = (string) ($this->resolveClientId() ?? '');
        $data     = $this->kanjuReports->batch($userId, $clientId, ClientIp::resolve($this->request), $events);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function announcementsManifest(): Response
    {
        return ApiResponse::ok($this->kanjuAnnouncements->manifest(), (string) $this->request->traceId);
    }

    public function skipSettingsReport(): Response
    {
        $data = $this->kanjuSkip->report(
            $this->authUser()->id,
            (int) $this->request->post('vod_id', 0),
            (int) $this->request->post('intro_end_sec', 0),
            (int) $this->request->post('outro_start_sec', 0),
        );

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function skipSettingsShow(): Response
    {
        $data = $this->kanjuSkip->get($this->authUser()->id, (int) $this->request->get('vod_id', 0));

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function preferencesIndex(): Response
    {
        $uid  = $this->optionalUserId() ?? 0;
        $data = $this->kanjuPreferences->get($uid);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function preferencesLabelsStore(): Response
    {
        $data = $this->kanjuPreferences->addLabel($this->authUser()->id, (string) $this->request->post('label', ''));

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function preferencesLabelsDestroy(int $id): Response
    {
        $this->kanjuPreferences->deleteLabel($this->authUser()->id, $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function collectionsToday(): Response
    {
        $uid   = $this->optionalUserId() ?? 0;
        $items = $this->kanjuToday->items($this->request, $uid, 24);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function libraryStatus(): Response
    {
        $raw = $this->request->get('ids', '');
        $raw = is_string($raw) ? $raw : '';
        $ids = array_values(array_filter(array_map(static fn (string $p): int => (int) trim($p), explode(',', $raw)), static fn (int $id): bool => $id > 0));
        if (count($ids) > self::LIBRARY_STATUS_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $data = $this->kanjuLibrary->status($this->authUser()->id, $ids);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function librarySync(): Response
    {
        $changes = $this->request->post('changes');
        if (!is_array($changes)) {
            $changes = $this->request->post('items');
        }
        if (!is_array($changes)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $data = $this->kanjuLibrary->sync($this->authUser(), $changes);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    private function resolveClientId(): ?string
    {
        $header = $this->request->header('X-Client-Id');
        $header = is_string($header) ? trim($header) : '';
        if ($header !== '') {
            return mb_substr($header, 0, 64);
        }
        $body = $this->request->post('client_id');
        if (is_string($body) && trim($body) !== '') {
            return mb_substr(trim($body), 0, 64);
        }

        return null;
    }

    private function authUser(): User
    {
        /** @var User|null $user */
        $user = $this->request->authUser ?? null;
        if (!$user instanceof User) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        return $user;
    }

    private function optionalUserId(): ?int
    {
        $user = $this->userAuth->resolveRequestUser($this->request);

        return $user instanceof User ? (int) $user->id : null;
    }
}
