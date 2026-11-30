<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use Throwable;

/**
 * AI 内容设置页的服务商辅助：
 *
 * - {@see models()}：按服务商列模型（v10 各模型类 `getAvailableModels()`，见 {@see AiContentChannel::MODELS}）。
 * - {@see test()}：用**已保存**的 `ai_content` 通道（{@see AiContentChannel::resolve()}）同步发一次 v10 的
 *   `Reply with the single word: OK`（`BaseModel::testConnection()`），输出非空即成功；每位管理员每分钟 3 次（v10 每会话
 *   每分钟 3 次）。不计入每日调用额度（v10 同样不计）。结果只给原因代码，不回显密钥、地址与服务商原始报错。
 */
final class AiContentProviderService
{
    public const TEST_PROMPT = 'Reply with the single word: OK';

    public const TEST_PER_MINUTE = 3;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly AiDriverInterface $driver,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function models(string $provider): array
    {
        if (!isset(AiContentChannel::MODELS[$provider])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $out = [];
        foreach (AiContentChannel::MODELS[$provider] as $id => $name) {
            $out[] = ['id' => $id, 'name' => $name];
        }

        return $out;
    }

    /**
     * @return array{ok: bool, reason: ?string, driver: string, model: string}
     *
     * @throws ApiException too_many_requests
     */
    public function test(int $adminId): array
    {
        $this->rateLimiter->assert('ai_content_test', 'a:' . $adminId, self::TEST_PER_MINUTE, 60);

        $cfg    = $this->aiJobService->scopeConfigFor('ai_content');
        $driver = (string) $cfg['driver'];
        $model  = (string) $cfg['model'];
        if ((string) $cfg['secret'] === '' || (string) $cfg['endpoint'] === '') {
            return ['ok' => false, 'reason' => 'not_configured', 'driver' => $driver, 'model' => $model];
        }

        try {
            $result = $this->driver->complete(new AiCompletionRequest(
                endpoint: (string) $cfg['endpoint'],
                secret: (string) $cfg['secret'],
                model: $model,
                prompt: self::TEST_PROMPT,
                maxOutputTokens: max(16, min(256, (int) ($cfg['max_output_tokens'] ?? 256))),
                timeoutSeconds: (float) $cfg['timeout_seconds'],
                driver: $driver,
            ));
            $reason = trim($result->text) !== '' ? null : 'invalid_response';
        } catch (BlockedUrlException) {
            $reason = 'blocked';
        } catch (NetworkException $e) {
            $reason = match ($e->kind) {
                NetworkErrorKind::ClientError => 'client_error',
                NetworkErrorKind::ServerError => 'server_error',
                NetworkErrorKind::Timeout     => 'timeout',
                default                       => 'connection_failed',
            };
        } catch (AiResponseInvalidException) {
            $reason = 'invalid_response';
        } catch (Throwable) {
            $reason = 'connection_failed';
        }

        return ['ok' => $reason === null, 'reason' => $reason, 'driver' => $driver, 'model' => $model];
    }
}
