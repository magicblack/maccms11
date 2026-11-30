<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\ai\AiDriverRegistry;
use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use migration\support\V10VapidKey;

/**
 * v10 `application/extra/maccms.php` 的邮件、短信、公众号、第三方登录、Web 推送、四个 AI 分组与内容语言 → v11 同名或对应 scope
 * 。不迁的话升级后邮件短信发不出去、公众号与 QQ/微信登录失效、浏览器推送停发、AI 功能回到出厂配置。
 *
 * 完整的逐键映射、换算规则与 v10 依据（`文件:行`）见  第一、二节；
 * {@see self::KEY_MAP} 是映射表本身（v10 点分路径 => v11 `scope.键`，一个 v10 键写多个 v11 键时列主键）。要点：
 *
 * - **邮件**：`phpmailer.host/port/username/password` 原样；`from_address` = `username`（v10 `setFrom(username, nick)`）；
 *   `time`（分钟，≤0 视为 5）×60 同时写有效期与重发冷却期（v10 两者同源），有效期超过 v11 上限 3600 钳制并报 warn；
 *   `secure` 为 `ssl`/`tls` 原样，其它（含空、出厂拼错的 `tsl`）写 `auto`（v10 PHPMailer `SMTPAutoTLS` 机会式 STARTTLS，）；
 *   host 的 `ssl://`/`tls://` 前缀优先。模板含 HTML 标签照写（v11 与 v10 一样按 HTML 发信，）。
 *   验证码模板按场景成对处理：等于 v10 出厂文案的不写（v11 内置九语言模板等价），其余替换占位符后写入并打开
 *   `template_override_enabled`；替换后仍有 ThinkPHP 标签或超长的不写并报 warn。
 *   测试邮件：`test` → `test_to` 原样；`tpl.test_title/test_body` 同样替换占位符后写入（v11 出厂值就是 v10 出厂模板的换算结果，
 *   不受 `template_override_enabled` 控制，与 v10 一致），含 ThinkPHP 标签或超长的不写并报 warn。
 * - **短信**：`aliyun` → `aliyun`，`qcloud` → `tencent_v5`（：v10 `Qcloud.php` 用的旧版 appid+appkey 接口，
 *   v11 有同协议驱动），`qcloud.appid/appkey` → `app_id`/`tencent_v5_appkey`。
 * - **公众号**：同名 24 键；`sousuo` 照 v10 运行时补 `http://`；其它链接不是 URL 时补 `http://` 并报 warn。
 * - **第三方登录**：`connect.qq/weixin.status/key/secret` → `oauth.*_status/*_client_id/*_client_secret`。
 * - **Web 推送**：`push.enable` → `webpush.enabled`；私钥经 {@see V10VapidKey} 转成 v11 存法（与 v10 公钥比对一致才写），
 *   公钥原样，开关关着也照迁（关着不推送，打开即可用）。
 * - **AI**：照 v10 后台保存代码的钳制与默认值；v11 区间更窄时钳到 v11 并报 warn。`ai_content` 另按 v10
 *   `AiProvider::resolveConfig()` 算出 v11 AI 任务实际读取的 `driver/endpoint/secret/timeout_seconds/max_output_tokens`；
 *   `admin_assistant.provider` 一律写 openai（v10 运行时不看 provider）。
 * - **内容语言**：`app.content_lang_default/list` 换成 v11 语言码写 `lang.default/enabled`，列表为空时只写 `default`。
 *
 * v10 分组不在文件里时整组不写（v11 出厂值 = v10 出厂值）；分组里缺的键不写；有就以 v10 为准覆盖（v11 尚未发布，作者 2026-10-08）。
 * 每个 scope 先整批写入，校验失败再逐键写入、只跳过不合法的键（报 warn）。报告只写键名，**不写任何配置值**。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。写入经 `ConfigService::update($scope, …, true)`。幂等：重复执行写同一组值。
 */
final class IntegrationConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v10 键（maccms.php 内的点分路径）=> v11 `scope.键`。 */
    public const KEY_MAP = [
        'email.type'                    => 'mail.driver',
        'email.time'                    => 'mail.verify_code_ttl_seconds',
        'email.nick'                    => 'mail.from_name',
        'email.phpmailer.host'          => 'mail.host',
        'email.phpmailer.port'          => 'mail.port',
        'email.phpmailer.secure'        => 'mail.encryption',
        'email.phpmailer.username'      => 'mail.username',
        'email.phpmailer.password'      => 'mail.password',
        'email.test'                    => 'mail.test_to',
        'email.tpl.test_title'          => 'mail.template_test_subject',
        'email.tpl.test_body'           => 'mail.template_test_body',
        'email.tpl.user_reg_title'      => 'mail.template_verify_register_subject',
        'email.tpl.user_reg_body'       => 'mail.template_verify_register_body',
        'email.tpl.user_bind_title'     => 'mail.template_verify_bind_subject',
        'email.tpl.user_bind_body'      => 'mail.template_verify_bind_body',
        'email.tpl.user_findpass_title' => 'mail.template_verify_find_password_subject',
        'email.tpl.user_findpass_body'  => 'mail.template_verify_find_password_body',

        'sms.type'              => 'sms.driver',
        'sms.sign'              => 'sms.sign_name',
        'sms.tpl_code_reg'      => 'sms.template_code_register',
        'sms.tpl_code_bind'     => 'sms.template_code_bind',
        'sms.tpl_code_findpass' => 'sms.template_code_find_password',
        'sms.aliyun.appid'      => 'sms.access_key_id',
        'sms.aliyun.appkey'     => 'sms.access_key_secret',
        'sms.qcloud.appid'      => 'sms.app_id',
        'sms.qcloud.appkey'     => 'sms.tencent_v5_appkey',

        'weixin.status'       => 'weixin.status',
        'weixin.token'        => 'weixin.token',
        'weixin.sousuo'       => 'weixin.sousuo',
        'weixin.guanzhu'      => 'weixin.guanzhu',
        'weixin.wuziyuan'     => 'weixin.wuziyuan',
        'weixin.wuziyuanlink' => 'weixin.wuziyuanlink',
        'weixin.bofang'       => 'weixin.bofang',
        'weixin.msgtype'      => 'weixin.msgtype',
        'weixin.gjc1'         => 'weixin.gjc1',
        'weixin.gjcm1'        => 'weixin.gjcm1',
        'weixin.gjci1'        => 'weixin.gjci1',
        'weixin.gjcl1'        => 'weixin.gjcl1',
        'weixin.gjc2'         => 'weixin.gjc2',
        'weixin.gjcm2'        => 'weixin.gjcm2',
        'weixin.gjci2'        => 'weixin.gjci2',
        'weixin.gjcl2'        => 'weixin.gjcl2',
        'weixin.gjc3'         => 'weixin.gjc3',
        'weixin.gjcm3'        => 'weixin.gjcm3',
        'weixin.gjci3'        => 'weixin.gjci3',
        'weixin.gjcl3'        => 'weixin.gjcl3',
        'weixin.gjc4'         => 'weixin.gjc4',
        'weixin.gjcm4'        => 'weixin.gjcm4',
        'weixin.gjci4'        => 'weixin.gjci4',
        'weixin.gjcl4'        => 'weixin.gjcl4',

        'connect.qq.status'     => 'oauth.qq_status',
        'connect.qq.key'        => 'oauth.qq_client_id',
        'connect.qq.secret'     => 'oauth.qq_client_secret',
        'connect.weixin.status' => 'oauth.weixin_status',
        'connect.weixin.key'    => 'oauth.weixin_client_id',
        'connect.weixin.secret' => 'oauth.weixin_client_secret',

        'push.enable'        => 'webpush.enabled',
        'push.vapid_public'  => 'webpush.vapid_public_key',
        'push.vapid_private' => 'webpush.vapid_private_key',
        'push.vapid_subject' => 'webpush.vapid_subject',

        'theme_ai.enabled'        => 'theme_ai.enabled',
        'theme_ai.provider'       => 'theme_ai.provider',
        'theme_ai.model'          => 'theme_ai.model',
        'theme_ai.api_base'       => 'theme_ai.api_base',
        'theme_ai.api_key'        => 'theme_ai.api_key',
        'theme_ai.timeout'        => 'theme_ai.timeout',
        'theme_ai.max_tokens'     => 'theme_ai.max_tokens',
        'theme_ai.image_api_base' => 'theme_ai.image_api_base',
        'theme_ai.image_api_key'  => 'theme_ai.image_api_key',
        'theme_ai.image_model'    => 'theme_ai.image_model',

        'ai_cover.enabled'       => 'ai_cover.enabled',
        'ai_cover.model'         => 'ai_cover.model',
        'ai_cover.api_base'      => 'ai_cover.api_base',
        'ai_cover.api_key'       => 'ai_cover.api_key',
        'ai_cover.timeout'       => 'ai_cover.timeout',
        'ai_cover.size'          => 'ai_cover.size',
        'ai_cover.quality'       => 'ai_cover.quality',
        'ai_cover.prompt_suffix' => 'ai_cover.prompt_suffix',

        'ai_content.enabled'                   => 'ai_content.enabled',
        'ai_content.use_ai_search_credentials' => 'ai_content.use_ai_search_credentials',
        'ai_content.provider'                  => 'ai_content.provider',
        'ai_content.model'                     => 'ai_content.model',
        'ai_content.api_base'                  => 'ai_content.api_base',
        'ai_content.api_key'                   => 'ai_content.api_key',
        'ai_content.timeout'                   => 'ai_content.timeout',
        'ai_content.max_tokens'                => 'ai_content.max_tokens',
        'ai_content.batch_size'                => 'ai_content.batch_size',
        'ai_content.auto_adopt_empty'          => 'ai_content.auto_adopt_empty',

        'admin_assistant.enabled'                   => 'admin_assistant.enabled',
        'admin_assistant.access_scope'              => 'admin_assistant.access_scope',
        'admin_assistant.use_ai_search_credentials' => 'admin_assistant.use_ai_search_credentials',
        'admin_assistant.provider'                  => 'admin_assistant.provider',
        'admin_assistant.model'                     => 'admin_assistant.model',
        'admin_assistant.api_base'                  => 'admin_assistant.api_base',
        'admin_assistant.api_key'                   => 'admin_assistant.api_key',
        'admin_assistant.timeout'                   => 'admin_assistant.timeout',
        'admin_assistant.max_tokens'                => 'admin_assistant.max_tokens',
        'admin_assistant.include_env_snapshot'      => 'admin_assistant.include_env_snapshot',
        'admin_assistant.rate_per_minute'           => 'admin_assistant.rate_per_minute',
        'admin_assistant.retrieve_chunks'           => 'admin_assistant.retrieve_chunks',

        'app.content_lang_default' => 'lang.default',
        'app.content_lang_list'    => 'lang.enabled',
    ];

    /** v10 出厂验证码邮件模板（样例 maccms.php），一对都相同的场景不写入。 */
    private const V10_DEFAULT_TEMPLATES = [
        'user_reg_title'      => '【{$maccms.site_name}】的会员您好，请认真阅读邮件正文并按要求操作完成注册',
        'user_reg_body'       => '【{$maccms.site_name}】的会员您好，注册验证码为：{$code}，请在{$time}分钟内完成验证。',
        'user_bind_title'     => '【{$maccms.site_name}】的会员您好，请认真阅读邮件正文并按要求操作完成绑定',
        'user_bind_body'      => '【{$maccms.site_name}】的会员您好，绑定验证码为：{$code}，请在{$time}分钟内完成验证。',
        'user_findpass_title' => '【{$maccms.site_name}】的会员您好，请认真阅读邮件正文并按要求操作完成找回',
        'user_findpass_body'  => '【{$maccms.site_name}】的会员您好，找回验证码为：{$code}，请在{$time}分钟内完成验证。',
    ];

    /** v10 模板场景 => v11 字段中缀。 */
    private const TEMPLATE_SCENES = ['reg' => 'register', 'bind' => 'bind', 'findpass' => 'find_password'];

    /** v10 内容语言码（`application/common.php:3812`）=> v11 语言码。 */
    private const CONTENT_LANG_MAP = [
        'zh-cn' => 'zh-Hans', 'zh-tw' => 'zh-Hant', 'en-us' => 'en', 'ja-jp' => 'ja', 'ko-kr' => 'ko',
        'de-de' => 'de', 'fr-fr' => 'fr', 'es-es' => 'es', 'pt-pt' => 'pt',
    ];

    /** v10 `AiProvider::defaultBase()`。 */
    private const AI_CONTENT_DEFAULT_BASE = [
        'openai'   => 'https://api.openai.com/v1',
        'claude'   => 'https://api.anthropic.com/v1',
        'gemini'   => 'https://generativelanguage.googleapis.com/v1beta',
        'deepseek' => 'https://api.deepseek.com/v1',
        'qwen'     => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        'glm'      => 'https://open.bigmodel.cn/api/paas/v4',
    ];

    private const V10_VAPID_SUBJECT_DEFAULT = 'mailto:admin@example.com';

    private const MODEL_FORBIDDEN = '/[<>{};]/';

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'integration_config';
    }

    public function precheck(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans !== null) {
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 scope：' . implode(',', array_keys($plans)) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans === null) {
            return;
        }

        foreach ($plans as $scope => $values) {
            $written = $this->write($scope, $values, $report);
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, $scope, "已写入 {$scope} 的键：" . implode(',', $written));
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string> 实际写入的键
     */
    private function write(string $scope, array $values, Report $report): array
    {
        try {
            $this->configService->update($scope, $values, true);

            return array_keys($values);
        } catch (ApiException) {
        }

        $written = [];
        foreach ($values as $key => $value) {
            try {
                $this->configService->update($scope, [$key => $value], true);
                $written[] = $key;
            } catch (ApiException) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "{$scope}.{$key}", "v10 值不符合 v11 {$scope}.{$key} 的要求（长度、格式、取值或地址校验），未写入，保留 v11 当前值；请在后台重填");
            }
        }

        return $written;
    }

    /**
     * @return array<string, array<string, mixed>>|null scope => 要写入的键值；null 表示什么都不写（已写报告）
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $section = static fn (string $name): ?array => is_array($raw[$name] ?? null) ? $raw[$name] : null;

        $plans = [];
        if (($s = $section('email')) !== null) {
            $plans['mail'] = $this->planMail($s, $report);
        }
        if (($s = $section('sms')) !== null) {
            $plans['sms'] = $this->planSms($s, $report);
        }
        if (($s = $section('weixin')) !== null) {
            $plans['weixin'] = $this->planWeixin($s, $report);
        }
        if (($s = $section('connect')) !== null) {
            $plans['oauth'] = $this->planOauth($s);
        }
        if (($s = $section('push')) !== null) {
            $plans['webpush'] = $this->planWebpush($s, $report);
        }
        if (($s = $section('theme_ai')) !== null) {
            $plans['theme_ai'] = $this->planThemeAi($s, $report);
        }
        if (($s = $section('ai_cover')) !== null) {
            $plans['ai_cover'] = $this->planAiCover($s, $report);
        }
        if (($s = $section('ai_content')) !== null) {
            $plans['ai_content'] = $this->planAiContent($s, $section('ai_search') ?? [], $report);
        }
        if (($s = $section('admin_assistant')) !== null) {
            $plans['admin_assistant'] = $this->planAdminAssistant($s, $report);
        }
        if (($s = $section('app')) !== null) {
            $plans['lang'] = $this->planLang($s, $report);
        }

        $plans = array_filter($plans, static fn (array $values): bool => $values !== []);
        if ($plans === []) {
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有本步骤负责的分组，保持出厂值');

            return null;
        }

        return $plans;
    }

    /**
     * @param array<mixed> $e
     *
     * @return array<string, mixed>
     */
    private function planMail(array $e, Report $report): array
    {
        $v = ['driver' => 'smtp'];

        $type = strtolower(self::str($e, 'type'));
        if ($type === '') {
            $v['driver'] = '';
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, 'mail.driver', 'v10 未启用邮件（email.type 为空），已按 v10 设为未启用（mail.driver 为空）；SMTP 参数照样迁入');
        } elseif ($type !== 'phpmailer') {
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'mail.driver', 'v10 email.type 不是 Phpmailer，v11 只有 smtp 驱动，按 smtp 写入');
        }

        // v10 `User.php:1222-1225`：intval(time) ≤ 0 时 5 分钟。
        $minutes = (int) self::str($e, 'time');
        $seconds = ($minutes > 0 ? $minutes : 5) * 60;
        if ($seconds > 3600) {
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'mail.verify_code_ttl_seconds', "v10 验证码有效期 {$minutes} 分钟超过 v11 上限 60 分钟，按 3600 秒写入");
            $seconds = 3600;
        }
        $v['verify_code_ttl_seconds'] = $seconds;
        $v['verify_code_rate_window'] = $seconds;

        if (array_key_exists('nick', $e)) {
            $v['from_name'] = self::str($e, 'nick');
        }

        $pm = is_array($e['phpmailer'] ?? null) ? $e['phpmailer'] : [];

        $prefixEncryption = null;
        if (array_key_exists('host', $pm)) {
            $host = self::str($pm, 'host');
            if (preg_match('#^(ssl|tls)://#i', $host, $m) === 1) {
                $prefixEncryption = strtolower($m[1]);
                $host             = substr($host, strlen($m[0]));
            }
            if (str_contains($host, ';')) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'mail.host', 'v10 配置了多台 SMTP 主机（; 分隔），v11 只支持一台，取第一台');
                $host = trim(explode(';', $host)[0]);
            }
            $v['host'] = $host;
        }

        if (array_key_exists('port', $pm)) {
            $port = self::str($pm, 'port');
            if (preg_match('/^\d{1,5}$/', $port) === 1 && (int) $port >= 1 && (int) $port <= 65535) {
                $v['port'] = (int) $port;
            } else {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'mail.port', 'v10 SMTP 端口不是 1-65535 的整数，未写入');
            }
        }

        if ($prefixEncryption !== null || array_key_exists('secure', $pm)) {
            $secure = strtolower(self::str($pm, 'secure'));
            if ($prefixEncryption !== null) {
                $v['encryption'] = $prefixEncryption;
            } elseif ($secure === 'ssl') {
                $v['encryption'] = 'ssl';
            } elseif ($secure === 'tls') {
                $v['encryption'] = 'tls';
            } else {
                // ：v10 secure 为空或不是 ssl/tls（出厂拼错的 `tsl`）时 PHPMailer `SMTPAutoTLS` 机会式升级，v11 `auto` 同义。
                $v['encryption'] = 'auto';
            }
        }

        if (array_key_exists('username', $pm)) {
            $v['username']     = self::str($pm, 'username');
            $v['from_address'] = $v['username'];
        }
        if (array_key_exists('password', $pm)) {
            $v['password'] = self::str($pm, 'password');
        }

        if (array_key_exists('test', $e)) {
            $v['test_to'] = self::str($e, 'test');
        }

        $tpl = is_array($e['tpl'] ?? null) ? $e['tpl'] : [];
        // 测试邮件模板：v10 `System.php:30-36` 每次测试都用它，没有开关。
        foreach (['test_title' => ['template_test_subject', 200], 'test_body' => ['template_test_body', 2000]] as $v10Key => [$v11Key, $max]) {
            if (!array_key_exists($v10Key, $tpl)) {
                continue;
            }
            $converted = self::convertTemplate(self::str($tpl, $v10Key));
            if (self::hasThinkTag($converted) || mb_strlen($converted) > $max) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "mail.{$v11Key}", "v10 email.tpl.{$v10Key} 含 v11 不支持的模板标签或超长，未写入，测试邮件使用 v11 出厂模板");

                continue;
            }
            $v[$v11Key] = $converted;
        }

        $applied = false;
        foreach (self::TEMPLATE_SCENES as $v10Scene => $v11Scene) {
            $titleKey = "user_{$v10Scene}_title";
            $bodyKey  = "user_{$v10Scene}_body";
            if (!array_key_exists($titleKey, $tpl) && !array_key_exists($bodyKey, $tpl)) {
                continue;
            }
            $title = self::str($tpl, $titleKey);
            $body  = self::str($tpl, $bodyKey);
            if ($title === self::V10_DEFAULT_TEMPLATES[$titleKey] && $body === self::V10_DEFAULT_TEMPLATES[$bodyKey]) {
                continue;
            }

            $subject = self::convertTemplate($title);
            $text    = self::convertTemplate($body);
            $id      = "mail.template_verify_{$v11Scene}";
            if ($subject === '' || $text === '' || self::hasThinkTag($subject) || self::hasThinkTag($text) || mb_strlen($subject) > 200 || mb_strlen($text) > 2000) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $id, "v10 email.tpl.user_{$v10Scene} 模板为空、含 v11 不支持的模板标签或超长，未写入，该场景使用 v11 内置模板");

                continue;
            }
            $v["template_verify_{$v11Scene}_subject"] = $subject;
            $v["template_verify_{$v11Scene}_body"]    = $text;
            $applied                                  = true;
        }
        if ($applied) {
            $v['template_override_enabled'] = true;
        }

        return $v;
    }

    /**
     * @param array<mixed> $s
     *
     * @return array<string, mixed>
     */
    private function planSms(array $s, Report $report): array
    {
        $v    = [];
        $type = strtolower(self::str($s, 'type'));
        if ($type === 'aliyun') {
            $v['driver'] = 'aliyun';
        } elseif ($type === 'qcloud') {
            $v['driver'] = 'tencent_v5';
        } elseif ($type === '') {
            $v['driver'] = '';
            $report->info($this->name(), ReportCode::INTEGRATION_CONFIG_MIGRATED, self::CONFIG_FILE, 'sms.driver', 'v10 未启用短信（sms.type 为空），已按 v10 设为未启用（sms.driver 为空）');
        } else {
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'sms.driver', 'v10 sms.type 不是 Aliyun/Qcloud，v11 没有对应驱动，未写入');
        }

        foreach (['sign' => 'sign_name', 'tpl_code_reg' => 'template_code_register', 'tpl_code_bind' => 'template_code_bind', 'tpl_code_findpass' => 'template_code_find_password'] as $from => $to) {
            if (array_key_exists($from, $s)) {
                $v[$to] = self::str($s, $from);
            }
        }

        $aliyun = is_array($s['aliyun'] ?? null) ? $s['aliyun'] : [];
        $qcloud = is_array($s['qcloud'] ?? null) ? $s['qcloud'] : [];
        if ($type !== 'qcloud') {
            if (array_key_exists('appid', $aliyun)) {
                $v['access_key_id'] = self::str($aliyun, 'appid');
            }
            if (array_key_exists('appkey', $aliyun)) {
                $v['access_key_secret'] = self::str($aliyun, 'appkey');
            }
        }
        if (array_key_exists('appid', $qcloud)) {
            $v['app_id'] = self::str($qcloud, 'appid');
        }
        if (array_key_exists('appkey', $qcloud)) {
            $v['tencent_v5_appkey'] = self::str($qcloud, 'appkey');
        }

        return $v;
    }

    /**
     * @param array<mixed> $w
     *
     * @return array<string, mixed>
     */
    private function planWeixin(array $w, Report $report): array
    {
        $v = [];
        if (array_key_exists('status', $w)) {
            $v['status'] = self::str($w, 'status') === '1';
        }
        if (array_key_exists('token', $w)) {
            $v['token'] = self::str($w, 'token');
            if ($v['token'] === 'qweqwe') {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'weixin.token', 'v10 公众号 token 仍是出厂值（公开已知），已照迁，请在公众号后台与 v11 同时更换');
            }
        }
        if (array_key_exists('sousuo', $w)) {
            // v10 `WechatPublic.php:107-109`：不以 http 开头时运行时补 http://。
            $sousuo      = self::str($w, 'sousuo');
            $v['sousuo'] = ($sousuo === '' || str_starts_with($sousuo, 'http')) ? $sousuo : 'http://' . $sousuo;
        }
        foreach (['guanzhu', 'wuziyuan', 'gjc1', 'gjc2', 'gjc3', 'gjc4', 'gjcm1', 'gjcm2', 'gjcm3', 'gjcm4'] as $key) {
            if (array_key_exists($key, $w)) {
                $v[$key] = self::str($w, $key);
            }
        }
        foreach (['wuziyuanlink', 'gjci1', 'gjci2', 'gjci3', 'gjci4', 'gjcl1', 'gjcl2', 'gjcl3', 'gjcl4'] as $key) {
            if (!array_key_exists($key, $w)) {
                continue;
            }
            $link = self::str($w, $key);
            if ($link !== '' && preg_match('#^(https?://|/(?!/))#i', $link) !== 1) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, "weixin.{$key}", 'v10 链接没有协议（v10 原样输出，微信里不可点），已补 http://');
                $link = 'http://' . ltrim($link, '/');
            }
            $v[$key] = $link;
        }
        foreach (['bofang' => 2, 'msgtype' => 1] as $key => $max) {
            if (!array_key_exists($key, $w)) {
                continue;
            }
            $raw = self::str($w, $key);
            if (preg_match('/^\d+$/', $raw) === 1 && (int) $raw <= $max) {
                $v[$key] = (int) $raw;
            } else {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "weixin.{$key}", "v10 值不在 0..{$max} 内，未写入");
            }
        }

        return $v;
    }

    /**
     * @param array<mixed> $c
     *
     * @return array<string, mixed>
     */
    private function planOauth(array $c): array
    {
        $v = [];
        foreach (['qq', 'weixin'] as $provider) {
            $p = is_array($c[$provider] ?? null) ? $c[$provider] : [];
            if (array_key_exists('status', $p)) {
                $v["{$provider}_status"] = self::str($p, 'status') === '1';
            }
            if (array_key_exists('key', $p)) {
                $v["{$provider}_client_id"] = self::str($p, 'key');
            }
            if (array_key_exists('secret', $p)) {
                $v["{$provider}_client_secret"] = self::str($p, 'secret');
            }
        }

        return $v;
    }

    /**
     * @param array<mixed> $p
     *
     * @return array<string, mixed>
     */
    private function planWebpush(array $p, Report $report): array
    {
        $public  = self::str($p, 'vapid_public');
        $private = self::str($p, 'vapid_private');
        $subject = self::str($p, 'vapid_subject');

        // v10 `PushDispatcher.php:271-272`：subject 为空时用 mailto:admin@example.com。
        // ：`push.enable` 迁到独立开关 `webpush.enabled`；未启用时密钥照样迁入（关着开关就不推送，日后打开即可用，
        // 已有订阅不失效）。
        $v = [
            'enabled'       => self::str($p, 'enable') === '1',
            'vapid_subject' => $subject !== '' ? $subject : self::V10_VAPID_SUBJECT_DEFAULT,
        ];

        if ($public === '' && $private === '') {
            return $v;
        }

        $normalizedPublic = V10VapidKey::normalizePublicKey($public);
        $storedPrivate    = V10VapidKey::toStoredPrivateKey($private, $public);
        if ($normalizedPublic === null || $storedPrivate === null) {
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'webpush.vapid_private_key', 'v10 VAPID 密钥格式不对或公私钥不配对（v10 推送同样无法签名），未写入；请在后台重新生成密钥，已有订阅需重新订阅');

            return $v;
        }

        $v['vapid_public_key']  = $normalizedPublic;
        $v['vapid_private_key'] = $storedPrivate;

        return $v;
    }

    /**
     * v10 `System.php:1784-1839`。
     *
     * @param array<mixed> $a
     *
     * @return array<string, mixed>
     */
    private function planThemeAi(array $a, Report $report): array
    {
        $v = [];
        if (array_key_exists('enabled', $a)) {
            $v['enabled'] = self::str($a, 'enabled') === '1';
        }
        if (array_key_exists('provider', $a)) {
            $provider      = strtolower(self::str($a, 'provider'));
            $v['provider'] = in_array($provider, ['openai', 'claude'], true) ? $provider : 'openai';
        }
        if (array_key_exists('model', $a)) {
            $model      = self::str($a, 'model');
            $v['model'] = ($model === '' || preg_match(self::MODEL_FORBIDDEN, $model) === 1) ? 'claude-haiku-4-5-20251001' : $model;
        }
        foreach (['api_base', 'api_key', 'image_api_base', 'image_api_key'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key);
            }
        }
        if (array_key_exists('image_model', $a)) {
            $model            = self::str($a, 'image_model');
            $v['image_model'] = preg_match(self::MODEL_FORBIDDEN, $model) === 1 ? '' : $model;
        }
        $this->clampInto($v, $a, 'theme_ai', 'timeout', 10, 300, 10, 300, $report);
        $this->clampInto($v, $a, 'theme_ai', 'max_tokens', 500, 8000, 500, 8000, $report);

        return $v;
    }

    /**
     * v10 `System.php:1229-1292`。
     *
     * @param array<mixed> $a
     *
     * @return array<string, mixed>
     */
    private function planAiCover(array $a, Report $report): array
    {
        $v = [];
        if (array_key_exists('enabled', $a)) {
            $v['enabled'] = self::str($a, 'enabled') === '1';
        }
        foreach (['model', 'api_key', 'prompt_suffix'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key);
            }
        }
        if (array_key_exists('api_base', $a)) {
            $base          = self::str($a, 'api_base');
            $v['api_base'] = $base !== '' ? $base : 'https://api.openai.com/v1';
        }
        if (array_key_exists('size', $a)) {
            $size      = strtolower(self::str($a, 'size'));
            $size      = ['1024x1792' => '1024x1536', '1792x1024' => '1536x1024'][$size] ?? $size;
            $v['size'] = in_array($size, ['1024x1024', '1024x1536', '1536x1024', '512x512', '256x256', 'auto'], true) ? $size : '1024x1536';
        }
        if (array_key_exists('quality', $a)) {
            $quality      = strtolower(self::str($a, 'quality'));
            $v['quality'] = in_array($quality, ['hd', 'standard', 'low', 'medium', 'high', 'auto'], true) ? $quality : 'medium';
        }
        $this->clampInto($v, $a, 'ai_cover', 'timeout', 30, null, 30, 600, $report);

        return $v;
    }

    /**
     * v10 `System.php:1937-1975`（保存）与 `common/util/AiProvider.php:17-63,152-163`（运行时）。
     *
     * @param array<mixed> $a
     * @param array<mixed> $aiSearch
     *
     * @return array<string, mixed>
     */
    private function planAiContent(array $a, array $aiSearch, Report $report): array
    {
        $v = [];
        foreach (['enabled', 'use_ai_search_credentials', 'auto_adopt_empty'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key) === '1';
            }
        }
        $provider = strtolower(self::str($a, 'provider'));
        $provider = array_key_exists($provider, self::AI_CONTENT_DEFAULT_BASE) ? $provider : 'openai';
        if (array_key_exists('provider', $a)) {
            $v['provider'] = $provider;
        }
        foreach (['model', 'api_base', 'api_key'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key);
            }
        }
        $this->clampInto($v, $a, 'ai_content', 'timeout', 5, null, 5, 300, $report);
        $this->clampInto($v, $a, 'ai_content', 'max_tokens', 256, null, 256, 32000, $report);
        $this->clampInto($v, $a, 'ai_content', 'batch_size', 1, 100, 1, 100, $report);

        // v11 AI 任务读取的运行时字段（AiJobService::scopeConfig()），照 v10 AiProvider::resolveConfig() 解析。
        if ($provider === 'gemini') {
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'ai_content.driver', 'v11 没有 Gemini 驱动，AI 标注的端点与密钥未写入（回落全局 ai 配置），请改用 OpenAI 兼容服务');

            return $v;
        }
        $base = rtrim(self::str($a, 'api_base'), '/');
        $key  = self::str($a, 'api_key');
        if (self::str($a, 'use_ai_search_credentials') === '1') {
            if ($key === '') {
                $key = self::str($aiSearch, 'api_key');
            }
            if ($base === '') {
                $base = rtrim(self::str($aiSearch, 'api_base'), '/');
            }
        }
        if ($base === '') {
            $base = self::AI_CONTENT_DEFAULT_BASE[$provider];
        }
        $isClaude      = $provider === 'claude';
        $v['driver']   = $isClaude ? AiDriverRegistry::DRIVER_ANTHROPIC : AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE;
        $v['endpoint'] = $base . ($isClaude ? '/messages' : '/chat/completions');
        $v['secret']   = $key;
        if (isset($v['timeout'])) {
            $timeout = (int) $v['timeout'];
            if ($timeout > 120) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'ai_content.timeout_seconds', "AI 任务单次超时上限 120 秒，v10 超时 {$timeout} 秒按 120 写入");
                $timeout = 120;
            }
            $v['timeout_seconds'] = $timeout;
        }
        if (isset($v['max_tokens'])) {
            $v['max_output_tokens'] = $v['max_tokens'];
        }

        return $v;
    }

    /**
     * v10 `System.php:1685-1732`；运行时 `common/util/AdminAssistantService.php` 不看 provider，一律 OpenAI 兼容接口。
     *
     * @param array<mixed> $a
     *
     * @return array<string, mixed>
     */
    private function planAdminAssistant(array $a, Report $report): array
    {
        $v = [];
        foreach (['enabled', 'use_ai_search_credentials', 'include_env_snapshot'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key) === '1';
            }
        }
        if (array_key_exists('access_scope', $a)) {
            $scope             = strtolower(self::str($a, 'access_scope'));
            $v['access_scope'] = in_array($scope, ['all', 'super'], true) ? $scope : 'all';
        }
        if (array_key_exists('provider', $a)) {
            if (strtolower(self::str($a, 'provider')) !== 'openai') {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'admin_assistant.provider', 'v10 后台助手实际只走 OpenAI 兼容接口（不看 provider），v11 按 openai 写入以保持同样的调用方式');
            }
            $v['provider'] = 'openai';
        }
        foreach (['model', 'api_base', 'api_key'] as $key) {
            if (array_key_exists($key, $a)) {
                $v[$key] = self::str($a, $key);
            }
        }
        $this->clampInto($v, $a, 'admin_assistant', 'timeout', 8, null, 8, 300, $report);
        $this->clampInto($v, $a, 'admin_assistant', 'max_tokens', 256, 4096, 256, 4096, $report);
        $this->clampInto($v, $a, 'admin_assistant', 'rate_per_minute', 1, 120, 1, 120, $report);
        $this->clampInto($v, $a, 'admin_assistant', 'retrieve_chunks', 1, 12, 1, 12, $report);

        return $v;
    }

    /**
     * v10 `System.php:131-140`、`application/common.php:3810-3836`。
     *
     * @param array<mixed> $app
     *
     * @return array<string, mixed>
     */
    private function planLang(array $app, Report $report): array
    {
        if (!array_key_exists('content_lang_default', $app) && !array_key_exists('content_lang_list', $app)) {
            return [];
        }

        $default = self::CONTENT_LANG_MAP[self::str($app, 'content_lang_default')] ?? 'zh-Hans';
        $v       = ['default' => $default];

        $list = array_values(array_filter(array_map('trim', explode('|', self::str($app, 'content_lang_list'))), static fn (string $c): bool => $c !== ''));
        if ($list === []) {
            return $v;
        }
        $enabled = [];
        foreach ($list as $code) {
            if (!isset(self::CONTENT_LANG_MAP[$code])) {
                $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, 'lang.enabled', 'v10 content_lang_list 含 v10 不认识的语言码，已跳过该项');

                continue;
            }
            $enabled[] = self::CONTENT_LANG_MAP[$code];
        }
        if (!in_array($default, $enabled, true)) {
            $enabled[] = $default;
        }
        $v['enabled'] = array_values(array_unique($enabled));

        return $v;
    }

    /**
     * 照 v10 保存代码先 `intval` 并按 v10 区间钳制（缺失时不写），再钳到 v11 区间（超出报 warn）。
     *
     * @param array<string, mixed> $v
     * @param array<mixed>         $a
     */
    private function clampInto(array &$v, array $a, string $scope, string $key, int $v10Min, ?int $v10Max, int $v11Min, int $v11Max, Report $report): void
    {
        if (!array_key_exists($key, $a)) {
            return;
        }
        $value = max($v10Min, (int) self::str($a, $key));
        if ($v10Max !== null) {
            $value = min($v10Max, $value);
        }
        if ($value < $v11Min || $value > $v11Max) {
            $clamped = max($v11Min, min($v11Max, $value));
            $report->warn($this->name(), ReportCode::INTEGRATION_CONFIG_ADJUSTED, self::CONFIG_FILE, "{$scope}.{$key}", "v10 值 {$value} 超出 v11 范围 {$v11Min}..{$v11Max}，按 {$clamped} 写入");
            $value = $clamped;
        }
        $v[$key] = $value;
    }

    /** v10 ThinkPHP 模板占位符 → v11 `MailTemplateRenderer` 占位符；后台保存时经过 htmlentities，先还原。 */
    private static function convertTemplate(string $template): string
    {
        $decoded = html_entity_decode($template, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(strtr($decoded, ['{$maccms.site_name}' => '{site_name}', '{$code}' => '{code}', '{$time}' => '{ttl_minutes}']));
    }

    private static function hasThinkTag(string $text): bool
    {
        return preg_match('/\{[$:\/]|\{(?:if|else|volist|foreach|php|notempty|empty|eq|neq|in|notin)\b/i', $text) === 1;
    }

    /**
     * @param array<mixed> $section
     */
    private static function str(array $section, string $key): string
    {
        return is_scalar($section[$key] ?? null) ? trim((string) $section[$key]) : '';
    }
}
