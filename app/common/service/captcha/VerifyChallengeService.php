<?php

declare(strict_types=1);

namespace app\common\service\captcha;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use think\Cache;
use think\cache\Driver;

/**
 * 验证码墙通行令牌（阶段 19「运维支撑与合规收尾」计划任务包 19C「图形
 * 验证码与找回密码」新增，v10 事实：`application/index/controller/
 * Ajax.php::verify_check()`，供 `Base::check_search()`/`check_show()`
 * 等"先验证后使用"场景调用）。
 *
 * v10 校验一次图形验证码后写 session 标记（`session($type.'_verify',
 * '1')`），同一浏览器会话内后续请求不再重复要求验证码；v11 无状态架构
 * 下没有单机 Session 可用，改为校验通过后签发一枚不透明令牌（Valkey
 * 存储，`config.captcha.pass_token_ttl_seconds`），调用方把令牌带在
 * 后续请求上（如 `GET /api/search` 的 `X-Verify-Token` 请求头）代替
 * session 标记，语义等价："验证一次，一段时间内一直放行"。
 *
 * `type` 取值集合固定为 `search`/`ai_chat`/`show`（`TYPES` 常量）。`show`
 * 对应 v10 `Ajax::verify_check()` 的第三种类型（"内容展示总开关达到阈值
 * 弹验证码墙"，`Base::check_show()` 消费）：阶段 19「前台内容列表页」
 * 计划任务包 19T 接入——但只接演员/角色/网址列表页与分类页内容列表，
 * `config.content_list.verify` 开启时要求先过这道验证码墙；`topic`/
 * `live` 列表页照 v10 原样不接（v10 这两处的 `index()` 源码里没有调用
 * `check_show()`，见 `ContentListGateService`/`app\web\controller\Topic`
 * 类文档「验证码墙」一节），不是本类少列了消费方。`ai_chat` 由
 * `POST /api/ai/chat`（`AiChatGate`，）消费：匿名会话超过
 * `ai_search.anon_captcha_after` 次后要求带 `X-Verify-Token`。
 */
final class VerifyChallengeService
{
    private const CACHE_KEY_PREFIX = 'verify:pass:';

    /** @var array<int, string> */
    public const TYPES = ['search', 'ai_chat', 'show'];

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
        private readonly CaptchaService $captchaService,
    ) {
    }

    /**
     * 校验图形验证码，通过后签发一枚该 `$type` 域的通行令牌。
     *
     * @return array{token: string, expires_in: int}
     *
     * @throws ApiException captcha_invalid / captcha_service_unavailable
     */
    public function issue(string $type, string $captchaId, string $captchaCode): array
    {
        if (!$this->captchaService->verify($captchaId, $captchaCode)) {
            throw new ApiException(ErrorCode::CaptchaInvalid);
        }

        /** @var array{pass_token_ttl_seconds: int} $cfg */
        $cfg = $this->configService->get('captcha');
        $ttl = (int) $cfg['pass_token_ttl_seconds'];

        $token = bin2hex(random_bytes(32));

        try {
            $this->store()->set(self::cacheKey($type, $token), 1, $ttl);
        } catch (\RedisException) {
            throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
        }

        return ['token' => $token, 'expires_in' => $ttl];
    }

    /**
     * 校验一枚通行令牌对某个 `$type` 域是否仍然有效。不消耗令牌（TTL 内
     * 可重复使用多次，同 v10 session 标记语义），Valkey 不可达时视为
     * 校验失败（调用方据此返回 `search_verification_required`，不是
     * `captcha_service_unavailable`——搜索本身与图形验证码是否可用无关，
     * 只是这次"是否已通过验证"的判断失败了，与直接调用
     * `POST /api/captcha`/`POST /api/verify/check` 时的语义不同）。
     */
    public function check(string $type, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        try {
            return $this->store()->get(self::cacheKey($type, $token)) !== null;
        } catch (\RedisException) {
            return false;
        }
    }

    private static function cacheKey(string $type, string $token): string
    {
        return self::CACHE_KEY_PREFIX . $type . ':' . hash('sha256', $token);
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
