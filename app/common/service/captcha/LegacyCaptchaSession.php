<?php

declare(strict_types=1);

namespace app\common\service\captcha;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use think\Cache;
use think\cache\Driver;
use think\Request;

/**
 * v10 旧入口的图形验证码会话。
 *
 * v10 客户端先取 `index.php/verify/index` 图片（think-captcha 把答案写进 PHP Session，种下会话 Cookie），再带同一 Cookie
 * 向 `api.php/user/login`、`register` 提交 `verify=<答案>`，请求里没有任何验证码标识。v11 无 PHP Session（偏离类别 1），
 * 改为：取图时生成一枚 {@see CaptchaService} 验证码，把它的 `captcha_id` 存进 Valkey `legacy_captcha_sid:<sid>`，
 * `sid` 放 HttpOnly Cookie {@see self::COOKIE}；提交时按 Cookie 取回 `captcha_id`，交给原生同一套校验（一次性）。
 * 客户端行为不变。
 */
final class LegacyCaptchaSession
{
    public const COOKIE = 'mac_verify_sid';

    private const KEY_PREFIX = 'legacy_captcha_sid:';

    public function __construct(
        private readonly CaptchaService $captchaService,
        private readonly ConfigService $configService,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 生成一张验证码并绑定到请求的会话；请求没有合法会话 Cookie 时新开一个（`new_sid` 非 null，调用方负责下发 Cookie）。
     *
     * @return array{png: string, sid: string, new_sid: string|null}
     *
     * @throws ApiException captcha_service_unavailable
     */
    public function issue(Request $request): array
    {
        $sid    = self::sidOf($request);
        $newSid = null;
        if ($sid === null) {
            $sid    = bin2hex(random_bytes(16));
            $newSid = $sid;
        }

        $captcha = $this->captchaService->generate();
        $ttl     = (int) $this->configService->get('captcha')['ttl_seconds'];

        try {
            if ($this->store()->set(self::KEY_PREFIX . $sid, $captcha['captcha_id'], $ttl) === false) {
                throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
            }
        } catch (\RedisException) {
            throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
        }

        $png = base64_decode(substr($captcha['image'], strlen('data:image/png;base64,')), true);

        return ['png' => $png === false ? '' : $png, 'sid' => $sid, 'new_sid' => $newSid];
    }

    /**
     * 本请求会话当前绑定的 `captcha_id`；没有会话或已过期返回空串（校验必然失败，同「验证码错误」）。
     *
     * @throws ApiException captcha_service_unavailable
     */
    public function captchaId(Request $request): string
    {
        $sid = self::sidOf($request);
        if ($sid === null) {
            return '';
        }

        try {
            $id = $this->store()->get(self::KEY_PREFIX . $sid);
        } catch (\RedisException) {
            throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
        }

        return is_string($id) ? $id : '';
    }

    private static function sidOf(Request $request): ?string
    {
        $sid = $request->cookie(self::COOKIE);

        return is_string($sid) && preg_match('/^[0-9a-f]{32}$/', $sid) === 1 ? $sid : null;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
