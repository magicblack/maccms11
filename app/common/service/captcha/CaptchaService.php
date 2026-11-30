<?php

declare(strict_types=1);

namespace app\common\service\captcha;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use GdImage;
use think\Cache;
use think\cache\Driver;

/**
 * 图形验证码基础设施（阶段 19「运维支撑与合规收尾」计划任务包 19C「图形
 * 验证码与找回密码」新增，v10 事实：`application/index/controller/Verify.php`
 * + `think\captcha\Captcha`，字符集/位数/字号/噪点/干扰线默认值照抄 v10
 * `application/extra/captcha.php`：纯数字、4 位、无噪点、无干扰曲线）。
 *
 * **与 v10 的差异（架构不照搬，行为照搬）**：
 * - v10 用 Session 存答案（`think\captcha\Captcha::entry()` 写
 *   `Session::set()`），v11 无状态铁律下禁止任何依赖单机 Session 的方案，
 *   改用 Valkey：`captcha:<captcha_id>` -> 答案哈希，TTL 见
 *   `config.captcha.ttl_seconds`（找不到 v10 显式覆盖值时的默认 1800 秒
 *   来自 think-captcha `Captcha` 类自身默认值——`application/extra/
 *   captcha.php` 未覆盖 `expire` 这一项，因此 1800 是 v10 实际生效值，
 *   不是本包臆测的兜底）。
 * - v10 用 think-captcha 内置的 TTF 字体绘制文字；v11 镜像未随仓库打包
 *   任何 TTF 字体资源文件（全仓核实：没有先例），改用 GD 内置位图字体
 *   （`imagechar()`/`GD_FONT_MONO`）逐字符绘制后按 `font_size` 与基准
 *   字号（16）的比例通过 `imagecopyresampled()` 放大——数值越大字越大，
 *   语义与 v10 一致，但不是字面 TTF 磅值，是本包在"v10 行为照搬、架构
 *   不照搬"原则下的明确取舍（写进交付报告）。
 *
 * **一次性**：`verify()` 内部用 `Redis::getDel()` 原子"读出并删除"，无论
 * 校验结果对错，答案在被读取的那一刻起立即失效——不像 v10
 * `Captcha::check()` 那样可以配置 `reset=false` 保留复用。
 *
 * **答案比较**：大小写不敏感（先 `strtoupper()` 再哈希/比较），
 * `hash_equals()` 常量时间比较，防时序侧信道探测答案内容。
 *
 * **Valkey 不可用时一律失败**（生成与校验均是）：`generate()`/`verify()`
 * 捕获 `\RedisException` 或 `RedisCommandException` 后统一抛 `captcha_service_unavailable`（503），
 * 不静默放行、也不误判成"验证码错误"——各业务接入点开关关闭时根本不会
 * 调用本类，因此不存在"开关关但仍受 Valkey 故障影响"的问题。
 */
final class CaptchaService
{
    private const CACHE_KEY_PREFIX = 'captcha:';

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array{captcha_id: string, image: string} image 为
     *         `data:image/png;base64,...` 数据 URI
     *
     * @throws ApiException captcha_service_unavailable
     */
    public function generate(): array
    {
        /** @var array{code_set: string, length: int, font_size: int, use_noise: bool, use_curve: bool, ttl_seconds: int} $cfg */
        $cfg = $this->configService->get('captcha');

        $codeSet = $cfg['code_set'] !== '' ? $cfg['code_set'] : '1234567890';
        $length  = max(1, $cfg['length']);

        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $codeSet[random_int(0, strlen($codeSet) - 1)];
        }

        $captchaId = bin2hex(random_bytes(16));

        try {
            if ($this->store()->set(self::cacheKey($captchaId), self::hashAnswer($code), (int) $cfg['ttl_seconds']) === false) {
                throw new RedisCommandException('验证码保存失败');
            }
        } catch (\RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
        }

        $image = self::render($code, (int) $cfg['font_size'], (bool) $cfg['use_noise'], (bool) $cfg['use_curve']);

        return [
            'captcha_id' => $captchaId,
            'image'      => 'data:image/png;base64,' . base64_encode($image),
        ];
    }

    /**
     * 一次性校验：无论结果对错，本次调用之后同一个 `$captchaId` 都不能再
     * 用（答案已被原子摘除）。`$captchaId` 不存在（未生成过/已用过/已
     * 过期）时直接判定失败，不抛异常——这是"验证码错误"的一种正常表现，
     * 不是服务故障。
     *
     * @throws ApiException captcha_service_unavailable
     */
    public function verify(string $captchaId, string $code): bool
    {
        if ($captchaId === '') {
            return false;
        }

        $store = $this->store();

        try {
            $prefixedKey = $store->getCacheKey(self::cacheKey($captchaId));
            /** @var string|false $stored */
            $stored = RawRedis::run($store, static function (\Redis $redis) use ($prefixedKey): string|false {
                $redis->clearLastError();
                /** @var string|false $result */
                $result = $redis->getDel($prefixedKey);
                if ($result === false && $redis->getLastError() !== null) {
                    throw new RedisCommandException('验证码读取失败');
                }

                return $result;
            });
        } catch (\RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::CaptchaServiceUnavailable);
        }

        if ($stored === false) {
            return false;
        }

        $storedHash = self::unwrapStoredHash((string) $stored);
        if ($storedHash === null) {
            return false;
        }

        return hash_equals($storedHash, self::hashAnswer($code));
    }

    private static function hashAnswer(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    /**
     * `generate()` 通过 `think\cache\driver\Redis::set()` 写入答案哈希——
     * 该驱动对非纯数字值统一套一层 PHP 原生 `serialize()`（见
     * `think\cache\Driver::serialize()`，`is_numeric()` 判断为假时才会套壳，
     * sha256 十六进制串含字母，必然套壳）。而 `verify()` 需要 Redis 的原子
     * `GETDEL`，`think\cache\Driver` 没有暴露这个原语，只能绕开 Driver 直连
     * `\Redis::getDel()`，因此读到的是**未经 Driver::get() 反序列化**的原始
     * 存储内容，必须在这里自己解开那层序列化包装，否则恒定比较失败——
     * 曾经把序列化后的 `s:64:"<hash>";` 原样喂给 `hash_equals()`，
     * 导致正确答案也判定为 `captcha_invalid`（阶段 19C 联调发现）。
     */
    private static function unwrapStoredHash(string $raw): ?string
    {
        $value = @unserialize($raw, ['allowed_classes' => false]);

        return is_string($value) ? $value : null;
    }

    private static function cacheKey(string $captchaId): string
    {
        return self::CACHE_KEY_PREFIX . $captchaId;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }

    /**
     * GD 绘制验证码 PNG：内置位图字体（`imagechar()`，字号固定，见类
     * 文档「与 v10 的差异」）逐字符绘制到独立小画布，再按 `$fontSize`
     * 相对基准字号（16）的比例用 `imagecopyresampled()` 放大贴到主画布，
     * 换取"数值越大字越大"的可调字号而不需要外部字体文件。
     */
    private static function render(string $code, int $fontSize, bool $useNoise, bool $useCurve): string
    {
        $scale   = max(0.5, $fontSize / 16) * 1.8;
        $glyphW  = (int) round(9 * $scale);
        $glyphH  = (int) round(15 * $scale);
        $gap     = (int) round($scale * 4);
        $marginX = (int) round($scale * 5);
        $marginY = (int) round($scale * 4);
        $length  = strlen($code);
        // 宽高各自成段，避免多运算符跨行对齐在 cs-fixer 多进程下结果不稳定。
        $width = $marginX * 2 + $length * $glyphW + max(0, $length - 1) * $gap;

        $height = $glyphH + $marginY * 2;

        $image = self::createImage(max(1, $width), max(1, $height));
        $bg    = (int) imagecolorallocate($image, 243, 251, 254);
        imagefilledrectangle($image, 0, 0, $width, $height, $bg);

        if ($useCurve) {
            self::drawCurve($image, $width, $height);
        }

        if ($useNoise) {
            self::drawNoise($image, $width, $height);
        }

        $x = $marginX;
        for ($i = 0; $i < $length; $i++) {
            $glyph   = self::createImage(9, 15);
            $glyphBg = (int) imagecolorallocate($glyph, 243, 251, 254);
            imagefilledrectangle($glyph, 0, 0, 9, 15, $glyphBg);
            $glyphColor = (int) imagecolorallocate($glyph, random_int(1, 120), random_int(1, 120), random_int(1, 120));
            imagechar($glyph, 5, 0, 0, $code[$i], $glyphColor);

            $y = $marginY + random_int(0, max(0, $glyphH - (int) round(15 * $scale * 0.85)));
            imagecopyresampled($image, $glyph, $x, $y, 0, 0, $glyphW, (int) round(15 * $scale * 0.85), 9, 15);
            imagedestroy($glyph);

            $x += $glyphW + $gap;
        }

        ob_start();
        imagepng($image);
        $content = (string) ob_get_clean();
        imagedestroy($image);

        return $content;
    }

    /**
     * `imagecreatetruecolor()` 官方签名返回 `GdImage|false`，本方法把
     * "创建失败"（GD 扩展异常/内存不足等极端情况，正常运行时不会发生）
     * 收敛成一个明确的运行时异常，调用方之后拿到的恒为合法 `GdImage`，
     * 不需要在每处绘制调用前重复判空。
     */
    private static function createImage(int $width, int $height): GdImage
    {
        $width  = max(1, $width);
        $height = max(1, $height);

        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new \RuntimeException('imagecreatetruecolor() 创建画布失败');
        }

        return $image;
    }

    private static function drawNoise(GdImage $image, int $width, int $height): void
    {
        for ($i = 0; $i < 40; $i++) {
            $color = (int) imagecolorallocate($image, random_int(150, 225), random_int(150, 225), random_int(150, 225));
            imagesetpixel($image, random_int(0, max(0, $width - 1)), random_int(0, max(0, $height - 1)), $color);
        }
    }

    private static function drawCurve(GdImage $image, int $width, int $height): void
    {
        $color     = (int) imagecolorallocate($image, random_int(100, 150), random_int(100, 150), random_int(100, 150));
        $amplitude = random_int(1, max(1, (int) ($height / 3)));
        $period    = random_int(max(1, $width), max(2, $width * 2));
        $phase     = random_int(0, 100);

        for ($x = 0; $x < $width; $x++) {
            $y = (int) round($amplitude * sin(2 * M_PI * $x / $period + $phase) + $height / 2);
            if ($y >= 0 && $y < $height) {
                imagesetpixel($image, $x, $y, $color);
            }
            if ($y + 1 >= 0 && $y + 1 < $height) {
                imagesetpixel($image, $x, $y + 1, $color);
            }
        }
    }
}
