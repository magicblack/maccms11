<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User as UserModel;
use app\common\service\ai\MemberAiImageService;
use app\common\service\ai\MemberAsrService;
use app\common\service\aichat\AiThreadOwner;
use app\common\service\aichat\AiThreadService;
use app\common\util\ApiResponse;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 会员 AI 文生图与语音转写。全部要求登录（`UserAuth`）；
 * 业务全部在 `MemberAiImageService` / `MemberAsrService`。
 */
final class MemberAi extends BaseController
{
    public function __construct(
        App $app,
        private readonly MemberAiImageService $imageService,
        private readonly MemberAsrService $asrService,
        private readonly AiThreadService $threads,
    ) {
        parent::__construct($app);
    }

    /** `POST /api/ai/images`：`{prompt, thread_id?}` → 202；写入找片会话一问一答（`payload.images`）以便历史回看。 */
    public function createImage(): Response
    {
        $body = $this->request->post();
        if (array_diff_key($body, ['prompt' => true, 'thread_id' => true]) !== [] || !is_string($body['prompt'] ?? null)
                                                                                  || (array_key_exists('thread_id', $body) && $body['thread_id'] !== null && !is_string($body['thread_id']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $threadId = $body['thread_id'] ?? null;
        // 与 MemberAiImageService::create 同口径：给了就不接受空白/非法字符（避免先建会话再 422）
        if ($threadId !== null && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $threadId) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $owner  = AiThreadOwner::member($this->userId());
        $thread = $this->threads->resolveOrCreateForImage($owner, $threadId, $body['prompt']);
        try {
            $task = $this->imageService->create($this->userId(), $body['prompt'], (string) $thread['uid']);
        } catch (\Throwable $e) {
            // 本次新建的会话：建任务被拒（开关关闭 / 额度 / 并发 / 凭据不可用）时丢掉，不留空会话
            if ((string) $thread['uid'] !== $threadId) {
                $this->threads->discardIfEmpty((int) $thread['id']);
            }
            throw $e;
        }
        $this->threads->appendImageTurn((int) $thread['id'], $body['prompt'], $task, (string) ($thread['search_mode'] ?? 'fast'));

        return ApiResponse::ok($task, (string) $this->request->traceId, 202);
    }

    /** `GET /api/ai/images/{id}`。 */
    public function showImage(string $id): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->imageService->show($this->userId(), (int) $id), (string) $this->request->traceId);
    }

    /** `GET /api/ai/images/statuses?ids=1,2,3`。 */
    public function imageStatuses(): Response
    {
        $query = $this->request->get();
        $ids   = $query['ids'] ?? null;
        if (array_diff_key($query, ['ids' => true]) !== [] || !is_string($ids) || preg_match('/\A[1-9][0-9]{0,18}(?:,[1-9][0-9]{0,18})*\z/', $ids) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $items = $this->imageService->statuses($this->userId(), array_map('intval', explode(',', $ids)));

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /** `POST /api/ai/voice/transcriptions`（multipart：`file`、`language?`、`duration?`）。 */
    public function transcribe(): Response
    {
        $post = $this->request->post();
        if (array_diff_key($post, ['language' => true, 'duration' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $language = $post['language'] ?? null;
        $duration = $post['duration'] ?? null;
        if (($language !== null && !is_string($language)) || ($duration !== null && (!is_string($duration) || !is_numeric($duration)))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $file = $this->request->file('file');

        $result = $this->asrService->transcribe(
            $this->userId(),
            $file instanceof UploadedFile ? $file->getPathname() : null,
            $language,
            $duration === null ? null : (float) $duration,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    private function userId(): int
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;

        return (int) $user->id;
    }
}
