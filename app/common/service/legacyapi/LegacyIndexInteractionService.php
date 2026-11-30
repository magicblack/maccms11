<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PasswordUnlockService;
use app\common\service\WebsiteCounterService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 前台 `index.php/ajax/{hits,referer,digg,score,pwd,desktop}`（`application/index/controller/Ajax.php`，v10 默认模板
 * `static/js/home.js` 调用，）。由 {@see LegacyIndexAjaxService::handle()} 转来，参数是查询串、表单与路径参数的合并
 * （v10 `input()`）。计数、顶踩、评分、密码校验都复用 v11 既有实现（`LegacyContentInteraction`、`WebsiteCounterService`、
 * `PasswordUnlockService`），这里只做 v10 的入参判定与响应形状。
 */
final class LegacyIndexInteractionService
{
    /** v10 `mac_get_mid_code()`：mid => 表。 */
    private const MID_KINDS = [1 => 'vod', 2 => 'art', 3 => 'topic', 4 => 'comment', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    /** 各动作认的 mid（v10 各自的 `in_array($mid, [...])`）。 */
    private const HITS_MIDS = [1, 2, 3, 8, 9, 11];

    private const DIGG_MIDS = [1, 2, 3, 4, 8, 9, 11];

    private const SCORE_MIDS = [1, 2, 3, 8, 9, 11, 12];

    /** v10 `ajax/pwd`：type => 影片的密码种类（文章只有一种密码，三种 type 都核对它）。 */
    private const PWD_VOD_TARGETS = [1 => 'view', 4 => 'play', 5 => 'down'];

    /** v10 `ajax/pwd` 影片密码错误时按 type 区分的错误码（`Ajax.php:555-567`）。 */
    private const PWD_VOD_WRONG_CODES = [1 => 1012, 4 => 1013, 5 => 1014];

    /** v10 `Website::visit()` 的每日上限（`website.refer_visit_num` 恒为空，按 1，同 {@see WebsiteCounterService}）。 */
    private const REFER_VISIT_DAILY_LIMIT = 1;

    public function __construct(
        private readonly LegacyContentInteraction $interaction,
        private readonly WebsiteCounterService $websiteCounter,
        private readonly PasswordUnlockService $passwordUnlock,
        private readonly LegacyApiSupport $support,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * `ajax/hits?mid=&id=&type=update`（`Ajax.php:278-343`）：`type=update` 时点击 +1，回显四个点击数（快照 + 本次，按 v10 滚动）。
     *
     * @param array<string, mixed> $params
     */
    public function hits(array $params): Response
    {
        $kind = self::kind($params, self::HITS_MIDS);
        if ($kind === null || self::str($params, 'id') === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        return $this->interaction->updateHits($kind, $params);
    }

    /**
     * `ajax/referer?domain=&url=&type=update`（`Ajax.php:345-426`）：网址导航来路。依次：`url` 空 1001；请求 Referer 不含本站
     * host 1002；`url` 不含 `domain` 1003；按 `domain` 找不到网址 1002「获取失败」；同 IP 当日超出上限 102；`type=update` 时
     * 来路计数 +1。来访记录在 `type` 不是 `update` 时也照写（同 v10，`visit()` 在 `type` 判断之前）。
     *
     * @param array<string, mixed> $params
     */
    public function referer(array $params, Request $request): Response
    {
        $url    = self::str($params, 'url');
        $domain = self::str($params, 'domain');
        if ($url === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        // v10 `strpos($_SERVER['HTTP_REFERER'], $_SERVER['HTTP_HOST']) === false`：防外站直接刷来路。
        $host    = $request->header('host');
        $referer = $request->header('referer');
        if (!is_string($host) || $host === '' || !is_string($referer) || !str_contains($referer, $host)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('param_err'));
        }

        // v10 跑在 PHP 7 上，`strpos($url, '')` 返回 false → 1003；PHP 8 返回 0 会放行并让 LIKE 匹配任意网址（偏离类别 3）。
        if ($domain === '' || !str_contains($url, $domain)) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('param_err'));
        }

        $id = $this->websiteCounter->findIdByJumpDomain($domain);
        if ($id === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $update = self::str($params, 'type') === 'update';
        // 快照必须在计数之前读（同步缓冲驱动下 incr 直接写库），见 HitsRoller。
        $counts = $this->websiteCounter->refererCounts($id, $update);

        try {
            $recorded = $this->websiteCounter->visit($id, ClientIp::resolve($request), $url, $update);
        } catch (ApiException $e) {
            if ($e->code() !== ErrorCode::NotFound) {
                throw $e;
            }

            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }
        if (!$recorded) {
            // v10 文案是 `lang('model/website/refer_max')` 未代入的「每日仅能%s次来路记录」，这里代入上限（偏离类别 3）。
            return LegacyApiEnvelope::fail(102, LegacyLang::t('model/website/refer_max', self::REFER_VISIT_DAILY_LIMIT));
        }

        return LegacyApiEnvelope::dataEnvelope(1, 'ok', $counts);
    }

    /**
     * `ajax/digg?mid=&id=&type=up|down`（`Ajax.php:428-471`，含评论 mid=4）。
     *
     * @param array<string, mixed> $params
     */
    public function digg(array $params, Request $request): Response
    {
        $kind = self::kind($params, self::DIGG_MIDS);
        if ($kind === null || self::str($params, 'id') === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        return $this->interaction->digg($kind, $params, $request);
    }

    /**
     * `ajax/score?mid=&id=&score=`（`Ajax.php:473-524`）：查询与评分成功的 `msg` 都是「感谢您的参与，评分成功」。
     *
     * @param array<string, mixed> $params
     */
    public function score(array $params, Request $request): Response
    {
        $kind = self::kind($params, self::SCORE_MIDS);
        if ($kind === null || self::str($params, 'id') === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        return $this->interaction->updateScore($kind, $params, $request, LegacyLang::t('score_ok'));
    }

    /**
     * `ajax/pwd?mid=1|2|8&id=&type=1|4|5&pwd=`（`Ajax.php:526-607`）。v10 用 session 记「已验证」与 5 秒间隔，v11 换成
     * `PasswordUnlockService` 按身份存的服务端键（偏离类别 1，同 `api.php/vod/verify_pwd`）。
     *
     * @param array<string, mixed> $params
     */
    public function pwd(array $params, Request $request): Response
    {
        $mid  = self::str($params, 'mid');
        $type = (int) self::str($params, 'type');
        $id   = (int) self::str($params, 'id');
        $pwd  = is_scalar($params['pwd'] ?? null) ? (string) $params['pwd'] : '';
        if ($id < 1 || $pwd === '' || $pwd === '0' || !in_array($mid, ['1', '2', '8'], true) || !isset(self::PWD_VOD_TARGETS[$type])) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        [$kind, $target, $notFound, $wrong] = match ($mid) {
            '1'     => ['vod', self::PWD_VOD_TARGETS[$type], 1011, self::PWD_VOD_WRONG_CODES[$type]],
            '2'     => ['art', 'view', 1021, 1022],
            default => ['manga', 'view', 1031, 1032],
        };
        $identity = $this->support->identity($request);

        if ($this->passwordUnlock->isUnlocked($kind, $target, $id, $identity)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('index/pwd_repeat'));
        }

        try {
            $this->passwordUnlock->verify($kind, $target, $id, $pwd, $identity);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests                                   => LegacyApiEnvelope::fail(1003, LegacyLang::t('index/pwd_frequently')),
                ErrorCode::NotFound                                          => LegacyApiEnvelope::fail($notFound, LegacyLang::t('obtain_err')),
                ErrorCode::PasswordIncorrect, ErrorCode::PasswordNotRequired => LegacyApiEnvelope::fail($wrong, LegacyLang::t('pass_err')),
                default                                                      => throw $e,
            };
        }

        return LegacyApiEnvelope::fail(1, 'ok');
    }

    /**
     * `ajax/desktop?name=&url=`（`Ajax.php:249-276`）：下载一个 Windows `.url` 快捷方式。`name` 为空时用站点名称与网址。
     * 文件名按 RFC 5987 编码、`url` 去掉换行（v10 把 `name` 原样拼进响应头、`url` 原样写进文件，可注入，偏离类别 2）。
     *
     * @param array<string, mixed> $params
     */
    public function desktop(array $params): Response
    {
        $name = self::str($params, 'name');
        $url  = self::str($params, 'url');
        if ($name === '') {
            $site = $this->configService->get('site');
            $name = (string) $site['name'];
            $url  = (string) $site['url'];
        }
        $url = str_replace(["\r", "\n"], '', $url);
        if (!str_starts_with($url, 'http')) {
            $url = 'http://' . $url;
        }

        $body     = "[InternetShortcut]\r\nURL=" . $url . "\r\nIDList=\r\nIconIndex=1\r\n[{000214A0-0000-0000-C000-000000000046}]\r\nProp3=19,2\r\n";
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? 'shortcut';

        return Response::create($body, 'html')->header([
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $fallback . '.url"; filename*=UTF-8\'\'' . rawurlencode($name . '.url'),
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<int, int>      $allowed
     */
    private static function kind(array $params, array $allowed): ?string
    {
        $mid = self::str($params, 'mid');

        return ctype_digit($mid) && in_array((int) $mid, $allowed, true) ? self::MID_KINDS[(int) $mid] : null;
    }

    /** @param array<string, mixed> $params */
    private static function str(array $params, string $key): string
    {
        $value = $params[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
