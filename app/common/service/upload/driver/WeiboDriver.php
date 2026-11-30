<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\util\Clock;
use Throwable;

/**
 * 新浪微博公共图床。
 *
 * - `check()`（`SinaUpload.php:16-40`）：cookie 为空、为 `SUB;`，或 `time` 距今超过 20 小时，先用账号密码登录新浪 SSO
 *   （`login()`/`loginPost()`，同参）取响应 `Set-Cookie` 里的 `SUB`，写回 `api_weibo_cookie` 与 `api_weibo_time`；
 * - `upload()`（`:105-141`，`multipart=false`）：带 `Cookie` 头 POST `b64_data`，从响应第一个 `{` 起解析 JSON，
 *   取 `data.pics.pic_1.pid`，返回 `http://ws3.sinaimg.cn/<size>/<pid>.jpg`（`size` 空时 `large`）。
 *
 * 偏离：
 * - 无状态：v10 把新 cookie 写回本地 `maccms.php`；v11 写回配置库（`ConfigService::update()`，含缓存失效）。
 * - v10 明显 bug：登录失败 `echo $res['msg'];die;` 中断整个上传请求；v11 返回 null，由框架回落对象存储。
 *   v10 登录表单不做 URL 编码（`su` 的 base64 含 `+`/`=` 时被服务端读坏），v11 用 `http_build_query()`。
 * - `size`、`pid` 拼进返回地址，只接受字母数字（v10 不校验）。
 *
 * 出厂 `upload.mode=local`，只有站长选择或从 v10 迁来才启用。
 */
final class WeiboDriver implements UploadDriverInterface
{
    public const LOGIN_URL = 'https://login.sina.com.cn/sso/login.php?client=ssologin.js(v1.4.15)&_=1403138799543';

    public const UPLOAD_URL = 'http://picupload.service.weibo.com/interface/pic_upload.php?mime=image%2Fjpeg&data=base64&url=0&markpos=1&logo=&nick=0&marks=1&app=miniblog';

    /** v10 `SinaUpload::check()` 的 `20*3600`。 */
    public const COOKIE_TTL = 72000;

    public const CONNECT_TIMEOUT = 5.0;

    public const TOTAL_TIMEOUT = 60.0;

    public const LOGIN_TOTAL_TIMEOUT = 15.0;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $http,
        private readonly Clock $clock,
    ) {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $config = $this->configService->get('upload');
        $size   = (string) ($config['api_weibo_size'] ?? '');
        if ($size === '') {
            $size = 'large';
        }
        if (preg_match('/^[A-Za-z0-9]+$/', $size) !== 1) {
            return null;
        }

        try {
            $cookie = $this->cookie($config);
            if ($cookie === null) {
                return null;
            }
            [$contentType, $body] = MultipartBody::build(['b64_data' => base64_encode($bytes)]);
            $response             = $this->http->post(self::UPLOAD_URL, $body, ['Content-Type' => $contentType, 'Cookie' => $cookie], SafeHttpClient::MAX_PAGE_BYTES, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);
        } catch (Throwable) {
            return null;
        }

        // v10 `preg_match('/({.*)/i', $output, $match)`：响应前面可能带回调脚本，从第一个 `{` 取到行尾
        if (preg_match('/({.*)/i', $response->body, $match) !== 1) {
            return null;
        }
        $json = json_decode($match[1], true);
        $pid  = is_array($json) ? ($json['data']['pics']['pic_1']['pid'] ?? null) : null;
        if (!is_string($pid) || preg_match('/^[A-Za-z0-9]+$/', $pid) !== 1) {
            return null;
        }

        return 'http://ws3.sinaimg.cn/' . $size . '/' . $pid . '.jpg';
    }

    /**
     * 有效 cookie；需要时登录并写回配置。登录失败返回 null。
     *
     * @param array<string, mixed> $config
     */
    private function cookie(array $config): ?string
    {
        $cookie = (string) ($config['api_weibo_cookie'] ?? '');
        $now    = (int) $this->clock->now();
        if ($now - (int) ($config['api_weibo_time'] ?? 0) <= self::COOKIE_TTL && $cookie !== '' && $cookie !== 'SUB;') {
            return $cookie;
        }

        $fresh = $this->login((string) ($config['api_weibo_user'] ?? ''), (string) ($config['api_weibo_pwd'] ?? ''));
        if ($fresh === null) {
            return null;
        }
        $this->configService->update('upload', ['api_weibo_cookie' => $fresh, 'api_weibo_time' => (string) $now]);

        return $fresh;
    }

    /** v10 `SinaUpload::login()` + `loginPost()`：返回 `SUB=<值>;`，取不到返回 null（v10 返回 `SUB;` 再判失败）。 */
    private function login(string $user, string $pwd): ?string
    {
        if ($user === '' || $pwd === '') {
            return null;
        }
        $form = http_build_query([
            'entry'  => 'sso', 'gateway' => '1', 'from' => 'null', 'savestate' => '30', 'useticket' => '0', 'pagerefer' => '', 'vsnf' => '1',
            'su'     => base64_encode($user), 'service' => 'sso', 'sp' => $pwd, 'sr' => '1920*1080', 'encoding' => 'UTF-8', 'cdult' => '3',
            'domain' => 'sina.com.cn', 'prelt' => '0', 'returntype' => 'TEXT',
        ]);
        $response = $this->http->post(self::LOGIN_URL, $form, ['Content-Type' => 'application/x-www-form-urlencoded'], SafeHttpClient::MAX_PAGE_BYTES, self::CONNECT_TIMEOUT, self::LOGIN_TOTAL_TIMEOUT);
        if (preg_match('/(?:^|\n)\s*SUB=([^;\s]+)/', (string) ($response->headers['set-cookie'] ?? ''), $m) !== 1) {
            return null;
        }

        return 'SUB=' . $m[1] . ';';
    }
}
