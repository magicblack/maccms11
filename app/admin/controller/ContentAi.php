<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\AiJobService;
use app\common\service\ai\SeoAiService;
use app\common\service\ai\VodAiCoverService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

final class ContentAi extends BaseController
{
    public function __construct(
        App $app,
        private readonly SeoAiService $seoAi,
        private readonly VodAiCoverService $cover,
        private readonly AiJobService $aiJobs,
    ) {
        parent::__construct($app);
    }

    public function seo(int $mid, int $id): Response
    {
        $lang = $this->language((array) $this->request->get());
        $this->seoAi->prepare($mid, $id, $lang);
        $data = $this->seoAi->find($mid, $id, $lang);

        return ApiResponse::ok(['seo' => $data], (string) $this->request->traceId);
    }

    public function generateSeo(int $mid, int $id): Response
    {
        $data = (array) $this->request->post();
        if (array_diff_key($data, ['lang' => true]) !== []) {
            throw new ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }
        $lang    = $this->language($data);
        $payload = $this->seoAi->prepare($mid, $id, $lang);
        $result  = $this->seoAi->generate($payload);

        return ApiResponse::ok(['state' => 'done', 'task_id' => null, 'seo' => $result['result']], (string) $this->request->traceId);
    }

    public function generateCover(int $id): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;
        $data  = (array) $this->request->post();
        if (array_diff_key($data, ['extra_prompt' => true]) !== []) {
            throw new ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }
        $payload = $this->cover->prepare($id, is_string($data['extra_prompt'] ?? null) ? (string) $data['extra_prompt'] : '');
        $this->cover->consumeRateLimit((int) $admin->id);
        $result = $this->cover->generate($payload);

        return ApiResponse::ok(['state' => 'done', 'task_id' => null, 'seo' => null, 'cover' => $result['result']], (string) $this->request->traceId);
    }

    public function revertCover(int $id): Response
    {
        return ApiResponse::ok(['cover' => $this->cover->revert($id)], (string) $this->request->traceId);
    }

    public function task(int $id): Response
    {
        return ApiResponse::ok($this->aiJobs->contentAiPublicTask($id), (string) $this->request->traceId);
    }

    /** @param array<string,mixed> $data */
    private function language(array $data): string
    {
        $lang = array_key_exists('lang', $data) ? (string) $data['lang'] : (string) $this->seoLanguage();
        if ($lang === '') {
            $lang = 'zh-Hans';
        }

        return $lang;
    }

    private function seoLanguage(): string
    {
        $config = $this->app->make(\app\common\service\ConfigService::class)->get('lang');

        return (string) ($config['default'] ?? 'zh-Hans');
    }
}
