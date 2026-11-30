<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\AiContentGenerateService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAiContentBatchValidate;
use app\common\validate\AdminAiContentGenerateValidate;
use think\App;
use think\Response;

/**
 * AI 内容同步生成与批量生成，见 {@see AiContentGenerateService}。
 */
final class AiContentGenerate extends BaseController
{
    public function __construct(App $app, private readonly AiContentGenerateService $service)
    {
        parent::__construct($app);
    }

    /** `POST /admin/ai/content/generate`：每位管理员每分钟 20 次。 */
    public function generate(): Response
    {
        $body = $this->body(['content_type', 'content_id', 'content_name', 'data']);
        $this->validate($body, AdminAiContentGenerateValidate::class);

        /** @var array<string, mixed> $data */
        $data = $body['data'];
        $vars = [];
        foreach (AiContentGenerateService::DATA_KEYS as $key) {
            $vars[$key] = isset($data[$key]) ? trim((string) $data[$key]) : '';
        }

        return ApiResponse::ok($this->service->generate(
            $this->adminId(),
            (string) ($body['content_type'] ?? 'video') ?: 'video',
            (int) ($body['content_id'] ?? 0),
            trim((string) ($body['content_name'] ?? '')),
            $vars,
        ), (string) $this->request->traceId);
    }

    /** `POST /admin/ai/content/batch`：每位管理员每分钟 5 次；`ids` 超过 `batch_size` 的部分截掉。 */
    public function batch(): Response
    {
        $body = $this->body(['content_type', 'ids']);
        $this->validate($body, AdminAiContentBatchValidate::class);

        /** @var list<int|string> $ids */
        $ids = $body['ids'];

        return ApiResponse::ok($this->service->batch(
            $this->adminId(),
            (string) ($body['content_type'] ?? 'video') ?: 'video',
            array_map('intval', $ids),
        ), (string) $this->request->traceId);
    }

    /**
     * @param list<string> $allowed
     *
     * @return array<string, mixed>
     */
    private function body(array $allowed): array
    {
        $body = (array) $this->request->post();
        if (array_diff_key($body, array_flip($allowed)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $body;
    }

    private function adminId(): int
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return (int) $admin->id;
    }
}
