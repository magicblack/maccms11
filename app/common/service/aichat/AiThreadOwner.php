<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\UserAuthService;
use app\Request;

/**
 * AI 找片会话的归属身份：登录会员按 `userId`；游客按客户端 ID（请求头 `X-Client-Id`）。二者只有一个有效。
 * 游客没带客户端 ID 时 `clientId` 为空串——此时列表为空、详情一律 404，`/api/ai/responses` 会生成一个并在 `response.created` 里返回。
 */
final class AiThreadOwner
{
    /** 客户端 ID 的格式（`X-Client-Id`）。 */
    public const CLIENT_ID_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';

    private function __construct(
        public readonly int $userId,
        public readonly string $clientId,
    ) {
    }

    /**
     * 请求的归属身份：带合法 Bearer 是会员；否则是游客，按 `X-Client-Id`（给了但格式不对 422）。
     *
     * @throws ApiException validation_failed
     */
    public static function fromRequest(Request $request, UserAuthService $userAuthService): self
    {
        $user = $userAuthService->resolveRequestUser($request);
        if ($user !== null) {
            return self::member((int) $user->id);
        }
        $clientId = $request->header('X-Client-Id');
        if (is_string($clientId) && $clientId !== '' && preg_match(self::CLIENT_ID_PATTERN, $clientId) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return self::guest(is_string($clientId) ? $clientId : '');
    }

    public static function member(int $userId): self
    {
        return new self($userId, '');
    }

    public static function guest(string $clientId): self
    {
        return new self(0, preg_match(self::CLIENT_ID_PATTERN, $clientId) === 1 ? $clientId : '');
    }

    public function isMember(): bool
    {
        return $this->userId > 0;
    }

    /** 游客且还没有客户端 ID。 */
    public function isAnonymous(): bool
    {
        return $this->userId <= 0 && $this->clientId === '';
    }

    /** 给游客补一个客户端 ID（`/api/ai/responses` 首次请求）。 */
    public function withGeneratedClientId(): self
    {
        return $this->isAnonymous() ? new self(0, 'cl_' . bin2hex(random_bytes(12))) : $this;
    }
}
