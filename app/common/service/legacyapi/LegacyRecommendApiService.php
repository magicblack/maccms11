<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\RecommendService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/recommend/list`（`application/api/controller/Recommend.php:33-94`，）。
 *
 * 推荐本身（画像偏好分类 × 质量分 Top-N、降级全站热门、IP 60 秒 30 次）就是 {@see RecommendService::list()}——它是 v10
 * `Recommend::list()` 的移植；这里只做三件 v10 协议层的事：会员只认 v10 凭证（`LegacyApiSupport::currentUser()`），
 * 登录会员带了别人的 `user_id` 返回 `1403`（v10 IDOR 防护），字段改回 v10 列名。
 *
 * 与 v10 的顺序差异（非安全相关）：v10 先限流再判 IDOR，这里 IDOR 在调 Service 之前判（Service 内部第一步就是限流），
 * 所以被拒的 IDOR 请求不消耗限流配额；两个条件同时命中时 v10 回 `1429`、这里回 `1403`。
 */
final class LegacyRecommendApiService extends AbstractLegacyThemeAjaxService
{
    public function __construct(
        LegacyApiSupport $support,
        private readonly RecommendService $recommendService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'list'  => $this->list($request),
            default => null,
        };
    }

    private function list(Request $request): Response
    {
        $params = self::params($request);
        $userId = $this->support->currentUserId($request);

        $reqUserId = self::intParam($params, 'user_id', 0);
        if ($reqUserId > 0 && $userId > 0 && $reqUserId !== $userId) {
            return LegacyApiEnvelope::fail(1403, LegacyLang::t('permission_denied'));
        }

        try {
            $result = $this->recommendService->list(
                ClientIp::rateLimitBucket(ClientIp::resolve($request)),
                $userId > 0 ? $userId : null,
                self::intParam($params, 'limit', 12),
            );
        } catch (ApiException $e) {
            if ($e->code() !== ErrorCode::TooManyRequests) {
                throw $e;
            }

            return LegacyApiEnvelope::fail(1429, LegacyLang::t('anti_scrape/rate_limited', $e->headers()['Retry-After'] ?? '60'));
        }

        $items = [];
        foreach ($result['items'] as $row) {
            $year    = (int) $row['year'];
            $items[] = [
                'vod_id'      => (int) $row['id'],
                'vod_name'    => (string) $row['name'],
                'vod_pic'     => LegacyApiSupport::imageUrl($row['pic']),
                'vod_score'   => number_format((float) $row['score'], 1, '.', ''),
                'vod_year'    => $year > 0 ? (string) $year : '',
                'vod_area'    => (string) $row['area'],
                'vod_remarks' => (string) $row['remarks'],
                'type_id'     => (int) $row['type_id'],
            ];
        }

        return LegacyApiEnvelope::ok($items, LegacyLang::t('obtain_ok'));
    }
}
