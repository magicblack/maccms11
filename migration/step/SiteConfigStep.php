<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\DomainService;
use app\common\service\OptionsService;
use app\common\service\TemplateListService;
use app\common\util\DomainNormalizer;
use app\common\util\InstallDir;
use app\common\util\LegacyUploadUrl;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Convert;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10PageBuilderTheme;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * v10 `application/extra/maccms.php` 的 `site`、`app` 两组，`captcha.php` 与 `quickmenu.php` → v11 站点、模板目录、内容列表、搜索、
 * 安全、页面缓存、语言、敏感词、扩展字典、验证码、快捷菜单。不迁的话升级后站点名、URL、关站开关、安全基线、
 * 搜索开关等全部回到 v11 出厂值。
 *
 * 逐键映射、换算规则与 v10 依据见  第一节（`seo` 组见 ：原样写入）；{@see self::KEY_MAP} 是映射表本身
 * （v10 路径 => v11 `scope.键`，一个 v10 键写多个 v11 键时列主键；扩展字典的目标写成 `options.<字典名>`）。
 * {@see self::HANDLED_ELSEWHERE} 是由其它步骤或架构承接的键。要点：
 *
 * - `site_status` **取反**写 `maintenance`（v10 `Base::check_site_status()` 是 `== 0` 关站）。
 * - `site_url` 是不带协议的域名时补 `https://` 并报 warn：v10 运行时按当前请求的协议拼接（`Init.php:101` `http_type`），
 *   v11 的旧链接 301、canonical、sitemap 以 `site.url` 的协议为准；补 `http://` 会让 HTTPS 站点的旧链接全部 301 到 http。
 *   迁移时无从得知站点实际协议，按 https 写入、报 warn 让站长核对；已带 `http://`/`https://` 的原样保留。
 * - 图片照 v10 `mac_url_img()` 换算成 v11 `url` 类型能接受的绝对地址；v10 出厂的 `static/images/logo.jpg` 写空，由主题出默认图。
 * - `template_dir`/`mob_template_dir` 在 v11 不存在时保留出厂值并报 warn（需先按 #539 转换模板；`mob_status=0` 时手机模板不报）；
 *   `mob_status` 原样迁到 `site.mob_status`，非 0/1/2 的值 v10 等同 0，写 0 并报 warn；
 *   为 1 且有 `site_wapurl` 时该域名绑定为默认站点的手机域名（`domain` 表）。
 * - `app.lang` 只在 v10 `content_lang_list` 为空时写 `lang.default`：列表非空时 v10 开着内容多语言，`lang.default` 由
 *   `integration_config`按 `content_lang_default` 写入，本步骤排在它之后、不覆盖。
 * - 整数照 v10 读法 `intval` 后钳到 v11 区间，超出报 warn；单行文本超长截断并报 warn。
 * - `install_dir`→ `site.install_dir`：按 `InstallDir::normalize()` 规范化为 `/` 或 `/a/`；不合法（含第一段与 v11 路径重名）不写并报 warn。
 * - `db` 组：备份分卷、压缩、压缩级别三键写 `database`；`backup_path` 与 v10 自身数据库连接键由部署层承接。
 * - `cache_core`/`cache_time`→ `page_cache.core_enabled`/`data_ttl_seconds`：`cache_core` 照 v10 `== 0` 为关；`cache_time`
 *   照 v10 `Init.php:124` `intval < 1` 写 60，超过 31536000 写上限并报 warn。
 * - `collect_timespan`→ `collect.page_interval_seconds`：v10 `empty()` 判定（空串、`'0'`）与负数写 3（v10 `Collect.php:1243`
 *   取 3；负数在 v10 是立即跳转，属非法输入）；小数向上取整（v11 队列延迟以整秒计）；超过 3600 写 3600 并报 warn；非数字不写、报 warn。
 * - 搜索联想、日志去重、热搜缓存：六个整数键 `intval` 后钳到 v11 区间（下界取 v10 读取处的 `max()`：`min_chars` 1、
 *   `rate_window_sec` 1，其余 0；上界见 `ConfigService` 的 search 组），超出报 warn；运行期的 30／60 秒下限在 `SearchService` 读取处照 v10 再钳一次，
 *   这里不提前改值。`search_suggest_order` 只认 `id`（大小写不敏感），其余写 `popular`（v10 `suggestOrder()`）。
 *   `vod_search_optimise` 按 `|` 拆开、只留 `frontend`/`collect`（v10 `VodSearch::isFrontendEnabled()` 的 `explode('|')`）。
 * - ：`site_polyfill` → `site.polyfill`（v10 键不存在或 `== 1` 即注入，`site` 段缺这个键也写 true）；`wall_filter` →
 *   `search.wall_filter`（只认 1、2，其余写 0）；`page_404` → `template.page_404`（只收字母数字下划线连字符，否则不写、报 warn）。
 *
 * 分组或文件不存在时整组不写；分组里缺的键不写；有就以 v10 为准覆盖（v11 尚未发布，作者 2026-10-08）。每个 scope 先整批写入，
 * 校验失败再逐键写入、只跳过不合法的键（报 warn）。报告只写键名与数值，**不写任何文本配置值**。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。写入经 `ConfigService::update($scope, …, true)` 与
 * `OptionsService::update()`。幂等：重复执行写同一组值。
 */
final class SiteConfigStep implements Step
{
    public const CONFIG_FILE    = 'application/extra/maccms.php';
    public const CAPTCHA_FILE   = 'application/extra/captcha.php';
    public const QUICKMENU_FILE = 'application/extra/quickmenu.php';
    public const BLACKS_FILE    = 'application/extra/blacks.php';

    /** v10 键（`maccms.php` 内点分路径；`captcha.*` 指 captcha.php，`quickmenu` 指 quickmenu.php 整份）=> v11 `scope.键`。 */
    public const KEY_MAP = [
        'site.site_name'             => 'site.name',
        'site.site_url'              => 'site.url',
        'site.site_keywords'         => 'site.keywords',
        'site.site_description'      => 'site.description',
        'site.site_icp'              => 'site.icp',
        'site.site_qq'               => 'site.qq',
        'site.site_email'            => 'site.email',
        'site.site_logo'             => 'site.site_logo',
        'site.site_waplogo'          => 'site.site_waplogo',
        'site.site_banner'           => 'site.site_banner',
        'site.site_app_launch_image' => 'site.site_app_launch_image',
        'site.site_tj'               => 'site.analytics_code',
        'site.site_status'           => 'site.maintenance',
        'site.site_close_tip'        => 'site.close_reason',
        'site.install_dir'           => 'site.install_dir',
        'site.template_dir'          => 'template.active',
        'site.html_dir'              => 'template.html_dir',
        'site.ads_dir'               => 'template.ads_dir',
        'site.mob_html_dir'          => 'template.mobile_html_dir',
        'site.mob_ads_dir'           => 'template.mobile_ads_dir',
        'site.site_polyfill'         => 'site.polyfill',
        'site.mob_status'            => 'site.mob_status',
        'site.mob_template_dir'      => 'template.mobile_active',
        'site.site_wapurl'           => 'domain.mobile',

        'app.popedom_filter'                    => 'content_list.popedom_filter',
        'app.show'                              => 'content_list.enabled',
        'app.show_verify'                       => 'content_list.verify',
        'app.ajax_page'                         => 'content_list.ajax_page',
        'app.rnd_window_size'                   => 'content_list.rnd_window_size',
        'app.search'                            => 'search.enabled',
        'app.search_verify'                     => 'search.verify',
        'app.search_len'                        => 'search.search_len',
        'app.search_timespan'                   => 'search.timespan',
        'app.search_vod_rule'                   => 'search.match_vod',
        'app.search_art_rule'                   => 'search.match_art',
        'app.vod_search_optimise_cache_minutes' => 'search.cache_minutes',
        'app.search_query_log'                  => 'search.query_log',
        'app.search_suggest_min_chars'          => 'search.suggest_min_chars',
        'app.search_suggest_cache_sec'          => 'search.suggest_cache_sec',
        'app.search_suggest_rate_ip'            => 'search.suggest_rate_ip',
        'app.search_suggest_rate_window_sec'    => 'search.suggest_rate_window_sec',
        'app.search_suggest_order'              => 'search.suggest_order',
        'app.search_query_log_dedupe_sec'       => 'search.query_log_dedupe_sec',
        'app.search_hot_cache_sec'              => 'search.hot_cache_sec',
        'app.vod_search_optimise'               => 'search.vod_search_optimise',
        'app.collect_timespan'                  => 'collect.page_interval_seconds',
        'app.wall_filter'                       => 'search.wall_filter',
        'app.page_404'                          => 'template.page_404',
        'app.copyright_status'                  => 'site.copyright_status',
        'app.copyright_notice'                  => 'site.copyright_notice',
        'app.cache_page'                        => 'page_cache.enabled',
        'app.cache_time_page'                   => 'page_cache.ttl_home',
        'app.cache_core'                        => 'page_cache.core_enabled',
        'app.cache_time'                        => 'page_cache.data_ttl_seconds',
        'app.filter_words'                      => 'social.words',
        'app.admin_login_verify'                => 'security.admin_login_verify',
        'app.admin_audit_enabled'               => 'security.admin_audit_enabled',
        'app.admin_audit_get'                   => 'security.admin_audit_get',
        'app.admin_audit_encrypt'               => 'security.admin_audit_encrypt',
        'app.admin_audit_crypto_secret'         => 'security.admin_audit_crypto_secret',
        'app.admin_audit_extra_redact'          => 'security.admin_audit_extra_redact',
        'app.security_xss_input'                => 'security.xss_input_filter_enabled',
        'app.security_xss_admin'                => 'security.xss_filter_admin',
        'app.security_xss_skip_json'            => 'security.xss_skip_json',
        'app.security_headers_base'             => 'security.headers_baseline_enabled',
        'app.security_csp'                      => 'security.csp_mode',
        'app.security_csp_policy'               => 'security.csp_policy',
        'app.security_csp_report_uri'           => 'security.csp_report_uri',
        'app.anti_scrape_api_enabled'           => 'security.anti_scrape_api_enabled',
        'app.anti_scrape_api_window_sec'        => 'security.anti_scrape_api_window_sec',
        'app.anti_scrape_api_max'               => 'security.anti_scrape_api_max',
        'app.anti_scrape_api_search_window_sec' => 'security.anti_scrape_api_search_window_sec',
        'app.anti_scrape_api_search_max'        => 'security.anti_scrape_api_search_max',
        'app.anti_scrape_api_exempt'            => 'security.anti_scrape_api_exempt',
        'app.anti_scrape_index_enabled'         => 'security.anti_scrape_index_enabled',
        'app.anti_scrape_index_window_sec'      => 'security.anti_scrape_index_window_sec',
        'app.anti_scrape_index_max'             => 'security.anti_scrape_index_max',
        'app.lang'                              => 'lang.default',
        'app.vod_extend_class'                  => 'options.vod_class',
        'app.vod_extend_state'                  => 'options.vod_state',
        'app.vod_extend_version'                => 'options.vod_version',
        'app.vod_extend_area'                   => 'options.vod_area',
        'app.vod_extend_lang'                   => 'options.vod_lang',
        'app.vod_extend_year'                   => 'options.vod_year',
        'app.vod_extend_weekday'                => 'options.vod_weekday',
        'app.art_extend_class'                  => 'options.art_class',
        'app.actor_extend_area'                 => 'options.actor_area',

        'captcha.codeSet'  => 'captcha.code_set',
        'captcha.length'   => 'captcha.length',
        'captcha.fontSize' => 'captcha.font_size',
        'captcha.useNoise' => 'captcha.use_noise',
        'captcha.useCurve' => 'captcha.use_curve',

        'quickmenu' => 'quickmenu.items',

        // ：五个模块首页的 SEO 文案。
        'seo.vod.name'   => 'seo.vod_name',
        'seo.vod.key'    => 'seo.vod_key',
        'seo.vod.des'    => 'seo.vod_des',
        'seo.art.name'   => 'seo.art_name',
        'seo.art.key'    => 'seo.art_key',
        'seo.art.des'    => 'seo.art_des',
        'seo.actor.name' => 'seo.actor_name',
        'seo.actor.key'  => 'seo.actor_key',
        'seo.actor.des'  => 'seo.actor_des',
        'seo.role.name'  => 'seo.role_name',
        'seo.role.key'   => 'seo.role_key',
        'seo.role.des'   => 'seo.role_des',
        'seo.plot.name'  => 'seo.plot_name',
        'seo.plot.key'   => 'seo.plot_key',
        'seo.plot.des'   => 'seo.plot_des',
        // v10 样例没有 website 组，v10 后台「SEO 设置」会写（`config_embed_seo.html:196`）。
        'db.part_size'      => 'database.backup_part_size',
        'db.compress'       => 'database.backup_compress',
        'db.compress_level' => 'database.backup_compress_level',
        'seo.website.name'  => 'seo.website_name',
        'seo.website.key'   => 'seo.website_key',
        'seo.website.des'   => 'seo.website_des',
    ];

    /** 由其它迁移步骤、其它 issue 或 v11 架构承接的 v10 键 => 承接位置。 */
    public const HANDLED_ELSEWHERE = [
        'site.mainland_ip_limit'         => 'site_mainland_ip_limit 步骤',
        'app.pathinfo_depr'              => 'legacy_config 步骤',
        'app.browser_junmp'              => 'legacy_config 步骤',
        'app.player_sort'                => 'legacy_config 步骤',
        'app.encrypt'                    => 'legacy_config 步骤',
        'app.search_hot'                 => 'legacy_config 步骤',
        'app.extra_var'                  => 'legacy_config 步骤',
        'app.api_jwt_enabled'            => 'legacy_config 步骤',
        'app.api_jwt_secret'             => 'legacy_config 步骤',
        'app.api_jwt_ttl'                => 'legacy_config 步骤',
        'app.api_jwt_iss'                => 'legacy_config 步骤',
        'app.makesize'                   => '#534：静态生成',
        'app.cache_type'                 => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_host'                 => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_port'                 => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_username'             => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_password'             => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_db'                   => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.cache_flag'                 => '部署环境变量（config/cache.php，VALKEY_*）',
        'app.compress'                   => '网关层压缩（Caddy encode / nginx gzip）',
        'app.editor'                     => 'admin-ui 内置富文本编辑器',
        'app.pagesize'                   => 'admin-ui 列表请求参数 per_page',
        'app.security_csrf_admin'        => '后台用 Authorization: Bearer，不存在 CSRF 攻击面（ConfigService security 组注释）',
        'app.security_csrf_admin_exempt' => '同上',
        'app.security_csrf_http_code'    => '同上',
        'captcha.secure'                 => 'v11 验证码校验一次即失效（相当于 secure=true）',
        'db.backup_path'                 => '备份写对象存储（部署层 FILESYSTEM_S3_*，）',
        'db.type'                        => 'v10 自身数据库连接：迁移用 V10_DB_* 环境变量',
        'db.path'                        => '同上',
        'db.server'                      => '同上',
        'db.port'                        => '同上',
        'db.name'                        => '同上',
        'db.user'                        => '同上',
        'db.pass'                        => '同上',
        'db.tablepre'                    => '同上',
    ];

    /**
     * 本步骤负责、v11 尚无对应功能的 v10 键（已列入 #533）。#533 拆出的 issue 全部实现后为空。
     *
     * @var list<string>
     */
    public const TO_ISSUE_533 = [];

    /** ：v10 `app.<键>` => [v11 `search.<键>`, 下界, 上界]（下界取 v10 读取处的 `max()`）。 */
    private const SEARCH_INT_RANGES = [
        'search_suggest_min_chars'       => ['suggest_min_chars', 1, 50],
        'search_suggest_cache_sec'       => ['suggest_cache_sec', 0, 86400],
        'search_suggest_rate_ip'         => ['suggest_rate_ip', 0, 100000],
        'search_suggest_rate_window_sec' => ['suggest_rate_window_sec', 1, 86400],
        'search_query_log_dedupe_sec'    => ['query_log_dedupe_sec', 0, 86400],
        'search_hot_cache_sec'           => ['hot_cache_sec', 0, 86400],
    ];

    /** v10 没有任何读取点的键。 */
    public const DEAD_IN_V10 = ['site.new_version', 'app.input_type'];

    /** v10 `maccms.php` 出厂的 logo 路径（框架自带静态资源，v11 不存在），写空串由主题出默认图。 */
    private const V10_DEFAULT_LOGO = 'static/images/logo.jpg';

    /** v10 出厂 `site_tj` 是占位文本，原样迁入会在每页显示这四个字（v11 #248）。 */
    private const V10_DEFAULT_TJ = '统计代码';

    /** 单行文本字段的 v11 长度上限（超出截断并报 warn）。 */
    private const SITE_TEXT_MAX = [
        'name'         => 100, 'keywords' => 200, 'description' => 300, 'icp' => 100, 'qq' => 20, 'email' => 100,
        'close_reason' => 500, 'copyright_notice' => 500,
    ];

    /** v10 `search_*_rule` 前缀 => v11 `search.match_*` 可选值。 */
    private const MATCH_OPTIONS = [
        'vod' => ['en', 'sub', 'tag', 'actor', 'director'],
        'art' => ['en', 'sub', 'tag'],
    ];

    /** v11 九种界面语言。 */
    private const LANGS = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];

    private const OPTIONS_MAX_ITEMS = 500;
    private const OPTIONS_MAX_LEN   = 60;

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
        private readonly OptionsService $optionsService,
        private readonly TemplateListService $templateListService,
        private readonly DomainService $domainService,
    ) {
    }

    public function name(): string
    {
        return 'site_config';
    }

    public function precheck(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans !== null) {
            $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 scope：' . implode(',', array_keys($plans)) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $plans = $this->plan($report);
        if ($plans === null) {
            return;
        }

        $wap = $plans['domain']['mobile'] ?? null;
        unset($plans['domain']);
        if (is_string($wap)) {
            $this->bindWapDomain($wap, $report);
        }

        foreach ($plans as $scope => $values) {
            $written = $scope === 'options' ? $this->writeOptions($values, $report) : $this->write($scope, $values, $report);
            $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::CONFIG_FILE, $scope, "已写入 {$scope} 的键：" . implode(',', $written));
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
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "{$scope}.{$key}", "v10 值不符合 v11 {$scope}.{$key} 的要求（长度、格式或取值），未写入，保留 v11 当前值；请在后台重填");
            }
        }

        return $written;
    }

    /**
     * @param array<string, mixed> $values 字典名 => 字符串列表
     *
     * @return list<string>
     */
    private function writeOptions(array $values, Report $report): array
    {
        $written = [];
        foreach ($values as $key => $list) {
            try {
                $this->optionsService->update($key, $list);
                $written[] = $key;
            } catch (ApiException) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, "options.{$key}", "v10 扩展字典不符合 v11 要求，未写入，保留 v11 当前值；请在后台重填");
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

        $plans = [];

        $raw = $this->readFile($root, self::CONFIG_FILE, $report);
        if ($raw !== null) {
            $site   = is_array($raw['site'] ?? null) ? $raw['site'] : null;
            $app    = is_array($raw['app'] ?? null) ? $raw['app'] : null;
            $upload = is_array($raw['upload'] ?? null) ? $raw['upload'] : [];
            if ($site !== null) {
                $this->planSite($plans, $site, $upload, $root, $report);
            }
            if ($app !== null) {
                $this->planApp($plans, $app, $report);
            }
            if (is_array($raw['seo'] ?? null)) {
                $plans['seo'] = $this->planSeo($raw['seo'], $report);
            }
            if (is_array($raw['db'] ?? null)) {
                $plans['database'] = $this->planDb($raw['db'], $report);
            }
        }

        $captcha = $this->readFile($root, self::CAPTCHA_FILE, $report);
        if ($captcha !== null) {
            $this->planCaptcha($plans, $captcha, $report);
        }

        $menu = $this->readFile($root, self::QUICKMENU_FILE, $report);
        if ($menu !== null) {
            $plans['quickmenu'] = ['items' => $this->planQuickmenu($menu, $report)];
        }

        // ：`blacks.php` 的 `black_keyword_list` → `social.black_keywords`（`black_ip_list` 归 `IpBlockStep`）。
        $blacks = $this->readFile($root, self::BLACKS_FILE, $report);
        if ($blacks !== null) {
            $keywords                          = self::planBlackKeywords($blacks);
            $plans['social']['black_keywords'] = $keywords;
            $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::BLACKS_FILE, 'social.black_keywords', '黑名单关键字 ' . count($keywords) . ' 条');
        }

        return array_filter($plans, static fn (array $v): bool => $v !== []);
    }

    /**
     * v10 后台保存黑名单关键字的口径（`admin/controller/Comment.php:143-148`：按行 `trim`），并去掉空词与非字符串项——
     * v10 的弹幕/聊天/私信判定同样跳过空词，留着空串只会让评论入口把所有内容判为命中。
     *
     * @param array<mixed> $blacks
     *
     * @return list<string>
     */
    private static function planBlackKeywords(array $blacks): array
    {
        $list = is_array($blacks['black_keyword_list'] ?? null) ? $blacks['black_keyword_list'] : [];
        $out  = [];
        foreach ($list as $item) {
            $word = is_string($item) ? trim($item) : '';
            if ($word !== '') {
                $out[] = $word;
            }
        }

        return $out;
    }

    /**
     * @return array<mixed>|null 文件不存在或不安全时为 null（后者已报 error）
     */
    private function readFile(string $root, string $file, Report $report): ?array
    {
        $path = $root . '/' . $file;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, $file, 0, 'v10 站点没有该文件，相关配置保持 v11 出厂值');

            return null;
        }

        try {
            return PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, $file, 0, $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, array<string, mixed>> $plans
     * @param array<mixed>                        $site
     * @param array<mixed>                        $upload
     */
    private function planSite(array &$plans, array $site, array $upload, string $root, Report $report): void
    {
        $s = [];
        foreach (['site_name' => 'name', 'site_keywords' => 'keywords', 'site_description' => 'description', 'site_icp' => 'icp', 'site_qq' => 'qq', 'site_email' => 'email', 'site_close_tip' => 'close_reason'] as $from => $to) {
            if (self::has($site, $from)) {
                $s[$to] = $this->text($site, $from, 'site', $to, $report);
            }
        }
        if (isset($s['name']) && $s['name'] === '') {
            unset($s['name']);
            $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'site.name', 'v10 站点名为空，v11 站点名必填，保留 v11 当前值');
        }

        if (self::has($site, 'site_url')) {
            $url = self::str($site, 'site_url');
            if ($url !== '' && preg_match('#\A[a-z][a-z0-9+.\-]*://#i', $url) !== 1) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'site.url', "v10 站点网址 {$url} 不带协议（v10 按访问时的协议拼接），v11 需要固定协议，已按 https 写入；站点只支持 http 时请在后台站点设置里改为 http://");
                $url = 'https://' . ltrim($url, '/');
            }
            $s['url'] = $url;
        }

        foreach (['site_logo', 'site_waplogo', 'site_app_launch_image'] as $key) {
            if (self::has($site, $key)) {
                $image = $this->image(self::str($site, $key), $upload, "site.{$key}", $report);
                if ($image !== null) {
                    $s[$key] = $image;
                }
            }
        }
        if (self::has($site, 'site_banner')) {
            $banners = [];
            foreach (preg_split('/\R/', self::str($site, 'site_banner')) ?: [] as $line) {
                $image = trim($line) === '' ? null : $this->image(trim($line), $upload, 'site.site_banner', $report);
                if ($image !== null && $image !== '') {
                    $banners[] = $image;
                }
            }
            if (count($banners) > 20) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'site.site_banner', 'v10 轮播图 ' . count($banners) . ' 张，超过 v11 上限 20，只迁前 20 张');
                $banners = array_slice($banners, 0, 20);
            }
            $s['site_banner'] = $banners;
        }

        if (self::has($site, 'site_tj')) {
            $tj                  = is_scalar($site['site_tj']) ? trim((string) $site['site_tj']) : '';
            $s['analytics_code'] = $tj === self::V10_DEFAULT_TJ ? '' : $tj;
        }
        if (self::has($site, 'site_status')) {
            // v10 `Base::check_site_status()`：`site_status == 0` 关站。
            $status           = self::str($site, 'site_status');
            $s['maintenance'] = is_numeric($status) && (int) $status === 0;
        }
        if (self::has($site, 'install_dir')) {
            // ：规范化规则见 `InstallDir::normalize()`（v10 安装时取 SCRIPT_NAME 的目录，形如 `/` 或 `/maccms/`）。
            $installDir = InstallDir::normalize(self::str($site, 'install_dir'));
            if ($installDir === null) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'site.install_dir', 'v10 安装目录不是合法的子目录（含不允许的字符，或第一段与 v11 的路径重名），保留 v11 当前值；请在后台站点设置里重填，并按升级指南配置网关');
            } else {
                $s['install_dir'] = $installDir;
            }
        }
        $mobStatus = 0;
        if (self::has($site, 'mob_status')) {
            // v10 `Init::pickTemplate()` 只认 `== 1`/`== 2`，其余取值都是关闭。
            $raw       = self::str($site, 'mob_status');
            $mobStatus = is_numeric($raw) && in_array((int) $raw, [0, 1, 2], true) ? (int) $raw : 0;
            if ((string) $mobStatus !== $raw) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'site.mob_status', "v10 值 {$raw} 不是 0/1/2，v10 按关闭处理，写 0");
            }
            $s['mob_status'] = $mobStatus;
        }
        // ：v10 `All.php:72` 是「键不存在或 == 1」就注入 polyfill，所以 `site` 段里缺这个键也写 true。
        $s['polyfill'] = !self::has($site, 'site_polyfill') || (int) self::str($site, 'site_polyfill') === 1;
        $plans['site'] = $s;

        $t = [];
        if (self::has($site, 'template_dir')) {
            $dir = self::str($site, 'template_dir');
            if ($this->templateListService->exists($dir)) {
                $t['active'] = $dir;
            } elseif (V10PageBuilderTheme::willRebuild($root, $dir)) {
                // ：Page Builder 主题由 theme_design 步骤按 v11 流水线重建后启用，不报跳过。
                $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::CONFIG_FILE, 'template.active', "v10 前台模板 {$dir} 是 Page Builder 主题，由 theme_design 步骤重建后启用");
            } else {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'template.active', 'v10 前台模板目录在 v11 不存在，保留 v11 当前模板；需先转换并安装该模板再在后台启用');
            }
        }
        foreach (['html_dir' => 'html_dir', 'ads_dir' => 'ads_dir', 'mob_html_dir' => 'mobile_html_dir', 'mob_ads_dir' => 'mobile_ads_dir'] as $from => $to) {
            if (self::has($site, $from)) {
                $t[$to] = self::str($site, $from);
            }
        }
        if (self::has($site, 'mob_template_dir')) {
            // ：手机模板原样迁移，切不切换由运行时按 `site.mob_status` 决定（不再按模式在迁移时清空）。
            $mobDir = self::str($site, 'mob_template_dir');
            if ($this->templateListService->exists($mobDir)) {
                $t['mobile_active'] = $mobDir;
            } elseif (V10PageBuilderTheme::willRebuild($root, $mobDir)) {
                $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::CONFIG_FILE, 'template.mobile_active', "v10 手机模板 {$mobDir} 是 Page Builder 主题，由 theme_design 步骤重建后写入");
            } elseif ($mobStatus !== 0) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'template.mobile_active', 'v10 手机模板目录在 v11 不存在，保留 v11 当前值；需先转换并安装该模板');
            }
        }
        $plans['template'] = $t;

        // 多域模式的手机站域名 → 默认站点的手机域名绑定（v11 `SitePresentationResolver`：手机域名直接渲染手机模板）。
        if ((int) self::str($site, 'mob_status') === 1 && self::str($site, 'site_wapurl') !== '') {
            $host = DomainNormalizer::normalize(self::str($site, 'site_wapurl'));
            if ($host === null) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'domain.mobile', 'v10 手机站域名不是合法域名，未绑定；请在后台「域名管理」添加手机域名');
            } else {
                $plans['domain'] = ['mobile' => $host];
            }
        }
    }

    /**
     * 把 v10 全局手机站域名写成默认站点的手机域名（`bind_type=mobile`、`bind_id=null`）。已绑定成同样的行时不动（幂等）；
     * 该域名已被别的用途占用（如站群条目）时不改，报 warn。
     */
    private function bindWapDomain(string $host, Report $report): void
    {
        $existing = Db::name('domain')->where('domain', $host)->find();
        if ($existing !== null) {
            if ($existing['bind_type'] !== 'mobile' || $existing['bind_id'] !== null) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'domain.mobile', 'v10 手机站域名在 v11 已绑定到别的站点或用途，未改动；请在后台「域名管理」核对');
            }

            return;
        }

        try {
            $this->domainService->create(['domain' => $host, 'bind_type' => 'mobile', 'bind_id' => null]);
        } catch (ApiException) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'domain.mobile', 'v10 手机站域名未能写入 v11 域名表；请在后台「域名管理」添加手机域名');
        }
    }

    /**
     * @param array<string, array<string, mixed>> $plans
     * @param array<mixed>                        $app
     */
    private function planApp(array &$plans, array $app, Report $report): void
    {
        $c = [];
        foreach (['popedom_filter' => 'popedom_filter', 'show' => 'enabled', 'show_verify' => 'verify', 'ajax_page' => 'ajax_page'] as $from => $to) {
            if (self::has($app, $from)) {
                $c[$to] = self::flag($app, $from);
            }
        }
        if (self::has($app, 'rnd_window_size')) {
            // ：v10 `Vod.php:559` 读 `(int)`，`<= 0` 关闭窗口；v11 范围 0..1000000，负数按 0（同样是关闭）。
            $c['rnd_window_size'] = min(1000000, max(0, (int) self::str($app, 'rnd_window_size')));
        }
        $plans['content_list'] = $c;

        $s = [];
        foreach (['search' => 'enabled', 'search_verify' => 'verify', 'search_query_log' => 'query_log'] as $from => $to) {
            if (self::has($app, $from)) {
                $s[$to] = self::flag($app, $from);
            }
        }
        if (self::has($app, 'search_len')) {
            // v10 `Init.php:115`：小于 1 取 50；v10 只有这一个上限，v11 的截断与校验两处都写它。
            $len = (int) self::str($app, 'search_len');
            $len = $len < 1 ? 50 : $len;
            if ($len > 500) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'search.search_len', "v10 值 {$len} 超出 v11 上限 500，按 500 写入");
                $len = 500;
            }
            $s['search_len'] = $len;
            $s['max_length'] = $len;
        }
        if (self::has($app, 'search_timespan')) {
            $s['timespan'] = max(0, (int) self::str($app, 'search_timespan'));
        }
        foreach (['vod', 'art'] as $mid) {
            if (self::has($app, "search_{$mid}_rule")) {
                $s["match_{$mid}"] = $this->matchRule($mid, self::str($app, "search_{$mid}_rule"), $report);
            }
        }
        if (self::has($app, 'vod_search_optimise_cache_minutes') && (int) self::str($app, 'vod_search_optimise_cache_minutes') > 0) {
            $s['cache_minutes'] = (int) self::str($app, 'vod_search_optimise_cache_minutes');
        }
        foreach (self::SEARCH_INT_RANGES as $from => [$to, $min, $max]) {
            if (!self::has($app, $from)) {
                continue;
            }
            $value   = (int) self::str($app, $from);
            $clamped = min($max, max($min, $value));
            if ($clamped !== $value) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "search.{$to}", "v10 值 {$value} 超出 v11 范围 {$min}..{$max}，按 {$clamped} 写入");
            }
            $s[$to] = $clamped;
        }
        if (self::has($app, 'search_suggest_order')) {
            $s['suggest_order'] = strtolower(trim(self::str($app, 'search_suggest_order'))) === 'id' ? 'id' : 'popular';
        }
        if (self::has($app, 'vod_search_optimise')) {
            $s['vod_search_optimise'] = array_values(array_unique(array_intersect(array_map('trim', explode('|', self::str($app, 'vod_search_optimise'))), ['frontend', 'collect'])));
        }
        if (self::has($app, 'wall_filter')) {
            // ：v10 `mac_escape_param()` 只认 `== 1`、`== 2`，其余等于不处理。
            $wall             = (int) self::str($app, 'wall_filter');
            $s['wall_filter'] = in_array($wall, [1, 2], true) ? $wall : 0;
        }
        $plans['search'] = $s;

        $site = [];
        if (self::has($app, 'copyright_status')) {
            $status = (int) self::str($app, 'copyright_status');
            // ：0 是 v10 后台的「关闭」，照写。
            if ($status >= 0 && $status <= 4) {
                $site['copyright_status'] = $status;
            } else {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'site.copyright_status', "v10 值 {$status} 不在 0..4 内，保留 v11 当前值");
            }
        }
        if (self::has($app, 'copyright_notice')) {
            $site['copyright_notice'] = $this->text($app, 'copyright_notice', 'site', 'copyright_notice', $report);
        }
        if ($site !== []) {
            $plans['site'] = array_merge($plans['site'] ?? [], $site);
        }

        if (self::has($app, 'filter_words')) {
            $plans['social'] = ['words' => self::csv(self::str($app, 'filter_words'))];
        }

        $p = [];
        if (self::has($app, 'cache_page') || self::has($app, 'cache_time_page')) {
            $ttl          = (int) self::str($app, 'cache_time_page');
            $p['enabled'] = self::flag($app, 'cache_page') && $ttl > 0;
            if ($ttl > 0) {
                $clamped = min(86400, $ttl);
                if ($clamped !== $ttl) {
                    $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'page_cache.ttl_home', "v10 页面缓存时长 {$ttl} 秒超出 v11 上限 86400，按 86400 写入");
                }
                $p['ttl_home']     = $clamped;
                $p['ttl_detail']   = $clamped;
                $p['ttl_category'] = $clamped;
            }
        }
        if (self::has($app, 'cache_core')) {
            // ：v10 `listCacheData()` 用 `cache_core == 0` 判断关闭，其余都是开。
            $core              = self::str($app, 'cache_core');
            $p['core_enabled'] = !(is_numeric($core) && (int) $core === 0);
        }
        if (self::has($app, 'cache_time')) {
            // v10 `Init.php:124-127`：`intval < 1` 取 60。
            $seconds = (int) self::str($app, 'cache_time');
            $seconds = $seconds < 1 ? 60 : $seconds;
            if ($seconds > 31536000) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'page_cache.data_ttl_seconds', "v10 数据缓存时长 {$seconds} 秒超出 v11 上限 31536000，按 31536000 写入");
                $seconds = 31536000;
            }
            $p['data_ttl_seconds'] = $seconds;
        }
        $plans['page_cache'] = $p;

        if (self::has($app, 'page_404')) {
            // ：模板名拼进路径，只收字母数字下划线连字符（空串 = v10 的 `jump`，原样写）。
            $page404 = self::str($app, 'page_404');
            if (preg_match('/\A[A-Za-z0-9_-]{0,60}\z/', $page404) === 1) {
                $plans['template'] = array_merge($plans['template'] ?? [], ['page_404' => $page404]);
            } else {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'template.page_404', 'v10 404 模板名含字母数字下划线连字符以外的字符或超过 60 个字符，保留 v11 当前值');
            }
        }

        if (self::has($app, 'collect_timespan')) {
            $interval = $this->collectTimespan(self::str($app, 'collect_timespan'), $report);
            if ($interval !== null) {
                $plans['collect'] = ['page_interval_seconds' => $interval];
            }
        }

        $plans['security'] = $this->planSecurity($app, $report);

        if (self::has($app, 'lang')) {
            $contentLangs = self::str($app, 'content_lang_list');
            if ($contentLangs !== '') {
                $report->info($this->name(), ReportCode::SITE_CONFIG_MIGRATED, self::CONFIG_FILE, 'lang.default', 'v10 开启了内容多语言（content_lang_list 非空），默认语言由 integration_config 按 content_lang_default 写入，本步骤不覆盖');
            } else {
                $lang = Convert::normalizeLang(self::str($app, 'lang'));
                if (in_array($lang, self::LANGS, true)) {
                    $plans['lang'] = ['default' => $lang];
                } else {
                    $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'lang.default', 'v10 系统语言不在 v11 九种语言内，保留 v11 当前默认语言');
                }
            }
        }

        $o = [];
        foreach (self::KEY_MAP as $from => $to) {
            if (str_starts_with($to, 'options.') && self::has($app, substr($from, 4))) {
                $o[substr($to, 8)] = $this->optionList(self::str($app, substr($from, 4)), $to, $report);
            }
        }
        $plans['options'] = $o;
    }

    /** v10 `collect_timespan` → 秒数；非数字返回 null（不写）。换算见类文档。 */
    private function collectTimespan(string $raw, Report $report): ?int
    {
        if ($raw === '' || $raw === '0') {
            return 3;
        }
        if (!is_numeric($raw)) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'collect.page_interval_seconds', 'v10 采集间隔不是数字，保留 v11 当前值（出厂 3 秒）');

            return null;
        }
        $seconds = (float) $raw;
        if ($seconds <= 0) {
            return 3;
        }
        $seconds = (int) ceil($seconds);
        if ($seconds > 3600) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, 'collect.page_interval_seconds', "v10 采集间隔 {$seconds} 秒超出 v11 上限 3600，按 3600 写入");

            return 3600;
        }

        return $seconds;
    }

    /**
     * @param array<mixed> $app
     *
     * @return array<string, mixed>
     */
    private function planSecurity(array $app, Report $report): array
    {
        $v = [];
        foreach ([
            'admin_login_verify'        => 'admin_login_verify',
            'security_xss_input'        => 'xss_input_filter_enabled',
            'security_xss_admin'        => 'xss_filter_admin',
            'security_xss_skip_json'    => 'xss_skip_json',
            'security_headers_base'     => 'headers_baseline_enabled',
            'anti_scrape_api_enabled'   => 'anti_scrape_api_enabled',
            'anti_scrape_index_enabled' => 'anti_scrape_index_enabled',
        ] as $from => $to) {
            if (self::has($app, $from)) {
                $v[$to] = self::flag($app, $from);
            }
        }
        // ：v10 `AdminAudit.php:25,38,69` 都是 `(string) $v === '1'` 才算开。
        foreach (['admin_audit_enabled', 'admin_audit_get', 'admin_audit_encrypt'] as $key) {
            if (self::has($app, $key)) {
                $v[$key] = self::str($app, $key) === '1';
            }
        }
        if (self::has($app, 'security_csp')) {
            // v10 `SecurityHeaders.php:40-58`：'1' 强制、'2' 仅报告，其余关闭。
            $v['csp_mode'] = match (self::str($app, 'security_csp')) {
                '1'     => 'enforce',
                '2'     => 'report_only',
                default => 'off',
            };
        }
        // ：`admin_audit_crypto_secret` 原值迁移（v11 用它加密新审计行；报告只写键名），`extra_redact` 原文。
        foreach (['security_csp_policy' => 'csp_policy', 'security_csp_report_uri' => 'csp_report_uri', 'anti_scrape_api_exempt' => 'anti_scrape_api_exempt',
            'admin_audit_crypto_secret' => 'admin_audit_crypto_secret', 'admin_audit_extra_redact' => 'admin_audit_extra_redact'] as $from => $to) {
            if (self::has($app, $from)) {
                $v[$to] = self::str($app, $from);
            }
        }
        foreach ([
            'anti_scrape_api_window_sec'        => [5, 86400],
            'anti_scrape_api_max'               => [1, 1000000],
            'anti_scrape_api_search_window_sec' => [5, 86400],
            'anti_scrape_api_search_max'        => [1, 1000000],
            'anti_scrape_index_window_sec'      => [5, 86400],
            'anti_scrape_index_max'             => [1, 1000000],
        ] as $key => [$min, $max]) {
            if (!self::has($app, $key)) {
                continue;
            }
            $value   = (int) self::str($app, $key);
            $clamped = max($min, min($max, $value));
            if ($clamped !== $value) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "security.{$key}", "v10 值 {$value} 超出 v11 范围 {$min}..{$max}，按 {$clamped} 写入");
            }
            $v[$key] = $clamped;
        }

        return $v;
    }

    /**
     * ：v10 `seo.<模块>.name/key/des` 原样写 `seo.<模块>_name/_key/_des`（v10 `All.php:193` 整组注入模板，不做换算）；
     * 换行折成空格，超过 v11 上限截断并报 warn。模块或键缺失不写。
     *
     * @param array<mixed> $seo
     *
     * @return array<string, string>
     */
    private function planSeo(array $seo, Report $report): array
    {
        $max = ['name' => 200, 'key' => 300, 'des' => 500];
        $out = [];
        foreach (\app\common\service\seo\SeoModuleIndex::MODULES as $module) {
            $group = is_array($seo[$module] ?? null) ? $seo[$module] : [];
            foreach ($max as $field => $limit) {
                if (!self::has($group, $field)) {
                    continue;
                }
                $value = trim((string) preg_replace('/\s*\R\s*/u', ' ', self::str($group, $field)));
                if (mb_strlen($value) > $limit) {
                    $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "seo.{$module}_{$field}", 'v10 值 ' . mb_strlen($value) . " 字超过 v11 上限 {$limit}，已截断");
                    $value = mb_substr($value, 0, $limit);
                }
                $out["{$module}_{$field}"] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $plans
     * @param array<mixed>                        $captcha
     */
    private function planCaptcha(array &$plans, array $captcha, Report $report): void
    {
        $v = [];
        if (self::has($captcha, 'codeSet') && self::str($captcha, 'codeSet') !== '') {
            $v['code_set'] = mb_substr(self::str($captcha, 'codeSet'), 0, 64);
        }
        foreach (['length' => ['length', 1, 10], 'fontSize' => ['font_size', 8, 48]] as $from => [$to, $min, $max]) {
            if (!self::has($captcha, $from)) {
                continue;
            }
            $value   = (int) self::str($captcha, $from);
            $clamped = max($min, min($max, $value));
            if ($clamped !== $value) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CAPTCHA_FILE, "captcha.{$to}", "v10 值 {$value} 超出 v11 范围 {$min}..{$max}，按 {$clamped} 写入");
            }
            $v[$to] = $clamped;
        }
        foreach (['useNoise' => 'use_noise', 'useCurve' => 'use_curve'] as $from => $to) {
            if (self::has($captcha, $from)) {
                $v[$to] = self::flag($captcha, $from);
            }
        }
        $plans['captcha'] = $v;
    }

    /**
     * @param array<mixed> $menu
     *
     * @return list<string>
     */
    private function planQuickmenu(array $menu, Report $report): array
    {
        $items = [];
        foreach ($menu as $item) {
            $line = is_scalar($item) ? trim(str_replace(["\r", "\n"], ' ', (string) $item)) : '';
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) > 255) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::QUICKMENU_FILE, 'quickmenu.items', '有一项快捷菜单超过 255 字，已截断');
                $line = mb_substr($line, 0, 255);
            }
            $items[] = $line;
        }
        if (count($items) > 100) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::QUICKMENU_FILE, 'quickmenu.items', 'v10 快捷菜单 ' . count($items) . ' 项，超过 v11 上限 100，只迁前 100 项');
            $items = array_slice($items, 0, 100);
        }

        return $items;
    }

    /**
     * v10 `mac_url_img()`（`application/common.php:2461`）的换算，结果须是 v11 `url` 类型能接受的形式。
     *
     * @param array<mixed> $upload v10 `upload` 组
     *
     * @return string|null null 表示不写（已报 warn）
     */
    private function image(string $value, array $upload, string $target, Report $report): ?string
    {
        if ($value === '' || $value === self::V10_DEFAULT_LOGO) {
            return '';
        }

        $protocol = self::str($upload, 'protocol') !== '' ? self::str($upload, 'protocol') : 'http';
        if (str_starts_with($value, 'mac:')) {
            $url = $protocol . ':' . substr($value, 4);
        } elseif (str_starts_with($value, '//')) {
            $url = $protocol . ':' . $value;
        } elseif (str_starts_with($value, 'http') || str_starts_with($value, '/')) {
            $url = $value;
        } elseif (self::str($upload, 'mode') === 'remote') {
            $url = self::str($upload, 'remoteurl') . $value;
        } elseif (str_starts_with($value, LegacyUploadUrl::PREFIX)) {
            $url = LegacyUploadUrl::resolve($value) ?? '/' . $value;
        } else {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, 'v10 图片是站内静态资源路径（不在 upload/ 下），v11 没有该文件，已写空，由主题显示默认图；请在后台重新上传');

            return '';
        }

        if (mb_strlen($url) > 500 || preg_match(ConfigService::URL_OR_EMPTY, $url) !== 1) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $target, 'v10 图片地址换算后不是合法地址或超过 500 字，未写入；请在后台重新上传');

            return null;
        }

        return $url;
    }

    /** @return list<string> */
    private function matchRule(string $mid, string $rule, Report $report): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode('|', $rule)), static fn (string $s): bool => $s !== '') as $field) {
            $name = str_starts_with($field, $mid . '_') ? substr($field, strlen($mid) + 1) : $field;
            if (in_array($name, self::MATCH_OPTIONS[$mid], true)) {
                $out[] = $name;
            } else {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "search.match_{$mid}", "v10 搜索匹配字段 {$field} v11 不支持，已忽略");
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private function optionList(string $csv, string $target, Report $report): array
    {
        $out = [];
        foreach (self::csv($csv) as $item) {
            if (mb_strlen($item) > self::OPTIONS_MAX_LEN) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, 'v10 扩展字典有一项超过 ' . self::OPTIONS_MAX_LEN . ' 字，已丢弃');

                continue;
            }
            $out[] = $item;
        }
        $out = array_values(array_unique($out));
        if (count($out) > self::OPTIONS_MAX_ITEMS) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, $target, 'v10 扩展字典 ' . count($out) . ' 项，超过 v11 上限 ' . self::OPTIONS_MAX_ITEMS . '，只迁前 ' . self::OPTIONS_MAX_ITEMS . ' 项');
            $out = array_slice($out, 0, self::OPTIONS_MAX_ITEMS);
        }

        return $out;
    }

    /**
     * 单行文本：换行折成空格，超过 v11 上限截断并报 warn。
     *
     * @param array<mixed> $section
     */
    private function text(array $section, string $from, string $scope, string $to, Report $report): string
    {
        $value = trim((string) preg_replace('/\s*\R\s*/u', ' ', self::str($section, $from)));
        $max   = self::SITE_TEXT_MAX[$to];
        if (mb_strlen($value) > $max) {
            $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "{$scope}.{$to}", 'v10 值 ' . mb_strlen($value) . " 字超过 v11 上限 {$max}，已截断");
            $value = mb_substr($value, 0, $max);
        }

        return $value;
    }

    /** @return list<string> 逗号分隔、去空白、去空项 */
    private static function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $s): bool => $s !== ''));
    }

    /** @param array<mixed> $section */
    private static function has(array $section, string $key): bool
    {
        return array_key_exists($key, $section);
    }

    /**
     * `db` 组的备份三键。v10 用法：`part_size` 与累计字节数比大小（`util/Database.php:49`），按 `intval` 读，
     * 钳到 v11 [1024, 2147483647]；`compress` 直接当真假值（`:50,59`，PHP 真值：`'0'`/`''`/`0` 为假）；`compress_level`
     * 拼进 `gzopen` 模式串（`:61`），按 `intval` 读，钳到 1-9。超出报 warn。
     *
     * @param array<mixed> $db
     *
     * @return array<string, bool|int>
     */
    private function planDb(array $db, Report $report): array
    {
        $out = [];
        foreach (['part_size' => ['backup_part_size', 1024, 2147483647], 'compress_level' => ['backup_compress_level', 1, 9]] as $from => [$to, $min, $max]) {
            if (!self::has($db, $from)) {
                continue;
            }
            $value   = (int) self::str($db, $from);
            $clamped = min($max, max($min, $value));
            if ($clamped !== $value) {
                $report->warn($this->name(), ReportCode::SITE_CONFIG_ADJUSTED, self::CONFIG_FILE, "database.{$to}", "v10 值 {$value} 超出 v11 范围 {$min}～{$max}，按 {$clamped} 写入");
            }
            $out[$to] = $clamped;
        }
        if (self::has($db, 'compress')) {
            $out['backup_compress'] = !empty($db['compress']);
        }

        return $out;
    }

    /** @param array<mixed> $section v10 开关：`1`/`'1'`/`true` 为开 */
    private static function flag(array $section, string $key): bool
    {
        $value = $section[$key] ?? null;

        return is_bool($value) ? $value : (is_scalar($value) && (int) $value === 1);
    }

    /** @param array<mixed> $section */
    private static function str(array $section, string $key): string
    {
        return is_scalar($section[$key] ?? null) ? trim((string) $section[$key]) : '';
    }
}
