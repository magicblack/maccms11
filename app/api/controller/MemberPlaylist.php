<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User as UserModel;
use app\common\service\ai\MemberPlaylistService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\util\ApiResponse;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * AI 片单生成。全部要求登录（`UserAuth`）；业务全部在 `MemberPlaylistService`。
 * ：`scope_midnight` 为真时分类只读 kanju `midnight_type_id`，不绑 MidnightAccess。
 */
final class MemberPlaylist extends BaseController
{
    public function __construct(
        App $app,
        private readonly MemberPlaylistService $playlistService,
        private readonly KanjuThemeConfig $kanjuTheme,
    ) {
        parent::__construct($app);
    }

    /** `POST /api/ai/playlists`：JSON 或 multipart（`theme?`、`image?`、`count?`、`type_ids?`、`scope_midnight?`）→ 202。 */
    public function create(): Response
    {
        $body  = $this->request->post();
        $theme = $body['theme'] ?? '';
        $count = $body['count'] ?? null;
        if (array_diff_key($body, ['theme' => true, 'count' => true, 'type_ids' => true, 'scope_midnight' => true]) !== []
            || !is_string($theme)
            || ($count !== null && !is_int($count) && !(is_string($count) && preg_match('/\A[0-9]{1,3}\z/', $count) === 1))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $image = $this->request->file('image');
        if ($image !== null && !$image instanceof UploadedFile) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $typeIds = self::typeIds($body['type_ids'] ?? []);
        if (self::scopeMidnight($body['scope_midnight'] ?? false)) {
            // 客户端 type_ids 忽略：分类以 kanju 午夜配置为准
            $typeIds = $this->kanjuTheme->resolvedTypeIds('midnight');
            if ($typeIds === []) {
                throw new ApiException(ErrorCode::KanjuthemeMidnightUnbound);
            }
            if (count($typeIds) > MemberPlaylistService::TYPE_IDS_MAX) {
                $typeIds = array_slice($typeIds, 0, MemberPlaylistService::TYPE_IDS_MAX);
            }
        }

        $view = $this->playlistService->create($this->userId(), $theme, $image, $count === null ? null : (int) $count, $typeIds);

        return ApiResponse::ok($view, (string) $this->request->traceId, 202);
    }

    /** `GET /api/ai/playlists/generations/{id}`。 */
    public function show(string $id): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->playlistService->show($this->userId(), (int) $id), (string) $this->request->traceId);
    }

    /** `POST /api/ai/playlists/generations/{id}/cancel`。 */
    public function cancel(string $id): Response
    {
        return ApiResponse::ok($this->playlistService->cancel($this->userId(), (int) $id), (string) $this->request->traceId);
    }

    /**
     * `type_ids`：整数数组，或逗号分隔的串（multipart 表单）。
     *
     * @return list<int>
     */
    private static function typeIds(mixed $raw): array
    {
        if (is_string($raw)) {
            if ($raw === '') {
                return [];
            }
            if (preg_match('/\A[0-9]{1,10}(?:,[0-9]{1,10})*\z/', $raw) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $raw = explode(',', $raw);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_int($id) && !(is_string($id) && preg_match('/\A[0-9]{1,10}\z/', $id) === 1)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    private static function scopeMidnight(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw)) {
            return $raw === 1;
        }
        if (is_string($raw)) {
            $v = strtolower(trim($raw));

            return in_array($v, ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    private function userId(): int
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;

        return (int) $user->id;
    }
}
