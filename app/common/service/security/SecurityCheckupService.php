<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\DatabaseTopology;
use think\App;

/**
 * 安全体检报告 + 一键修复（阶段 18「安全巡检」计划任务包 18K-A「A1 安全
 * 体检」「A2 一键修复」，对应 v10 `Safety::checkup()`/`fix()`）。
 *
 * ## 18K-A 硬约束 3 在本类的落地（"只判空、只比哈希，绝不读取也绝不
 * 回显明文"）
 *
 * 本类会读取 `DB_PASS`/`CACHE_PASSWORD`/`FILESYSTEM_S3_KEY`/
 * `FILESYSTEM_S3_SECRET`/`MEILI_MASTER_KEY` 这五个 secret 的**运行时值**
 * （不这样做就无法判断"是否为空"），但：
 * - 报告条目里只出现 {@see secretItem()} 产出的三种固定描述之一
 *   （"为空"/"疑似仍为示例值"/"已配置"），从不把 `$rawValue` 本身、
 *   它的长度、或任何可用于缩小其取值范围的派生信息写进返回值。
 * - "疑似仍为示例值"的判定只做 `hash_equals(hash('sha256', $rawValue),
 *   hash('sha256', $knownPlaceholder))` 这一次哈希比较，`$knownPlaceholder`
 *   （如 `.example.env` 里公开可见的 `CHANGE_ME`）不是从被检查的实际值
 *   派生的，泄露的只是"这是不是那个众所周知的示例值"这一个比特，不是
 *   原文的任何片段。
 * - 不写日志、不抛出带原始值的异常——本类全程没有任何 `Log::record()`
 *   调用，任何底层读取失败都会直接向上抛（由控制器统一转 500，异常消息
 *   不含 secret，见 `app\ExceptionHandle` 既有的"信封里不含异常消息"
 *   口径），不会有 secret 明文借异常堆栈泄露。
 *
 * ## A2 一键修复的白名单机制
 *
 * {@see FIXABLE_ACTIONS} 是唯一的合法 `action` 集合，逐项映射到
 * `security` scope 的一个配置键；`fix()` 对布尔键做
 * `ConfigService::update('security', [$key => true])`，对 `csp_mode`
 * 这一个例外做 `update('security', ['csp_mode' => 'enforce'])`（见
 * {@see fix()}）——都复用 `PUT /admin/config/security` 同一条写路径与
 * 一致性校验，不重新发明一套配置写入逻辑。不在白名单内的 `action`
 * （无论是完全陌生的字符串，还是"确实是已知检查项但标记为需人工"，如
 * `.env` 类）一律 422 `safety_fix_action_unknown`——两种情形合并成同一
 * 个错误码，见 `ErrorCode::SafetyFixActionUnknown` 文档："拒绝路径"不
 * 需要向请求方精确区分"你打错了字"和"这项本来就不能自动修"，两者都应该
 * 被同样地拒绝且不产生任何副作用。
 *
 * ## `security` scope 19 个开关/参数里，4 个纳入一键修复白名单（阶段 19A 起）
 *
 * 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」给
 * `headers_baseline_enabled`/`csp_mode`/`xss_input_filter_enabled` 接上
 * 了真实的运行时消费方（`app\common\middleware\SecurityHeaders`/
 * `XssInputFilter`），三者与 `anomaly_auto_block_enabled` 一样，打开/
 * 关闭会真实改变响应/请求处理行为——{@see WIRED_BOOLEAN_KEYS} 因此不再
 * 区分"已接入"/"未接入"两组，13F 时代遗留的"尚未接入任何中间件"文案
 * 一并删除。
 *
 * **`csp_mode` 阶段 19A 起重新纳入一键修复白名单（`enable_csp` action）**：
 * 18Q 曾把它移出白名单，原因是当时 `csp_enabled=true` 时
 * `ConfigService::assertSecurityConsistent()` 要求 `csp_policy` 非空、
 * 一键修复只写一个字段满足不了这条依赖。19A 已删除这条跨字段校验——
 * v10 `csp_policy` 留空的语义本来就是"使用内置默认策略"
 * （`SecurityHeaders::defaultCspPolicy()`），不是错误，因此
 * `csp_mode=enforce` 现在无论 `csp_policy` 是否已配置都能成功写入，
 * 依赖已经不存在，恢复白名单资格。修复动作固定为把 `csp_mode` 设为
 * `enforce`（而不是像布尔键那样设 `true`），见 {@see fix()}。
 *
 * 其余未列入一键修复白名单的键（阈值、白名单、正则模式、`csp_policy`/
 * `csp_report_uri`/`xss_filter_admin`/`xss_skip_json`，以及未接线的布尔/
 * 字符串键）没有统一的"正确值"，只做状态展示——`suggestion` 带参数名称
 * 与含义，不含内部 API 路径；站长在安全配置里自行调整。
 * 写入仍复用 `ConfigService::update('security', …)`（实现层与通用安全
 * 配置写接口同一条，不进面向站长文案）。
 *
 * ## 文案不含内部标识符（阶段 18Q 缺陷修复第 2 条）
 *
 * 面向管理员的 `suggestion` 文案一律使用人类可读的中文描述，不拼接
 * 配置键名（如 `anomaly_auto_block_enabled`）、不引用类名/方法名/
 * "类文档"这类代码痕迹——{@see KEY_LABELS} 是需要在文案里点名的
 * `security` scope 键到人类可读标签的映射。`id`（如
 * `security_anomaly_auto_block_enabled`）与 `fix_action`（如
 * `enable_anomaly_auto_block`）不受这条约束：它们是结构化的机器可读
 * 标识符（前端拿去做 i18n 映射/回传 `fix` 请求），跟 `error` 枚举
 * 字符串是同一类东西，本身就该是稳定的英文标识符。
 */
final class SecurityCheckupService
{
    private const LEVEL_OK   = 'ok';
    private const LEVEL_WARN = 'warn';
    private const LEVEL_RISK = 'risk';

    /**
     * `security` scope 里真实接入运行时行为的布尔开关（阶段 19A 起
     * `headers_baseline_enabled`/`xss_input_filter_enabled` 并入，见类
     * 文档）。`csp_mode` 是三态枚举不是布尔，单独走
     * {@see securityScopeItems()} 里的专门分支，不在这个常量里。
     */
    private const WIRED_BOOLEAN_KEYS = [
        'headers_baseline_enabled', 'xss_input_filter_enabled', 'anomaly_auto_block_enabled',
        // ：照 v10 `SecurityHealthCheck::run()`，三者关闭时报 yellow（v11 `warn`）并可一键修复。
        'admin_audit_enabled', 'anti_scrape_api_enabled', 'anti_scrape_index_enabled',
    ];

    /**
     * `POST /admin/safety/checkup/fix` 的合法 `action` 白名单：
     * action => `security` scope 里对应的配置键。除 `csp_mode` 外均是
     * "把它设为 true"这一个动作；`csp_mode` 是"设为 enforce"，见
     * {@see fix()}。
     *
     * @var array<string, string>
     */
    private const FIXABLE_ACTIONS = [
        'enable_headers_baseline'   => 'headers_baseline_enabled',
        'enable_xss_input_filter'   => 'xss_input_filter_enabled',
        'enable_anomaly_auto_block' => 'anomaly_auto_block_enabled',
        'enable_csp'                => 'csp_mode',
        // ：v10 `applyFix()` 的动作名。
        'enable_audit'             => 'admin_audit_enabled',
        'enable_anti_scrape_api'   => 'anti_scrape_api_enabled',
        'enable_anti_scrape_index' => 'anti_scrape_index_enabled',
    ];

    /**
     * 与 {@see FIXABLE_ACTIONS} 指向同一键、但不作为检查项 `fix_action` 输出的别名：v10 的
     * `enable_headers`（v11 检查项沿用前端已在用的 `enable_headers_baseline`）。
     *
     * @var array<string, string>
     */
    private const ACTION_ALIASES = ['enable_headers' => 'enable_headers_baseline'];

    /** ：审计加密密钥为空时生成（同 `AdminAuditRecorder` 自动生成口径，64 位十六进制）。 */
    private const ACTION_GENERATE_CRYPTO_SECRET = 'generate_crypto_secret';

    /** ：v10 `enable_all_security`——下列开关全开，审计加密密钥为空时一并生成。 */
    private const ACTION_ENABLE_ALL = 'enable_all_security';

    /** ：v10 `fix_all_recommended`——对当前报告里未通过（`level` 不是 ok）且可修的项全部执行。 */
    private const ACTION_FIX_ALL = 'fix_all_recommended';

    /** @var list<string> */
    private const ENABLE_ALL_KEYS = ['admin_audit_enabled', 'anti_scrape_api_enabled', 'anti_scrape_index_enabled', 'headers_baseline_enabled'];

    /**
     * `security` scope 键 => 面向管理员的人类可读标签，供
     * {@see self::securityScopeItems()} 拼接 `suggestion` 文案时使用，
     * 不直接把配置键名拼进文案（阶段 18Q 缺陷修复第 2 条）。登记
     * {@see WIRED_BOOLEAN_KEYS} 与 `csp_mode`。
     *
     * @var array<string, string>
     */
    private const KEY_LABELS = [
        'anomaly_auto_block_enabled' => '异常访问自动封禁',
        'headers_baseline_enabled'   => '基线安全响应头',
        'csp_mode'                   => '内容安全策略（CSP）',
        'xss_input_filter_enabled'   => '入参 XSS 过滤',
        'admin_audit_enabled'        => '后台操作审计',
        'anti_scrape_api_enabled'    => '接口防爬虫限频',
        'anti_scrape_index_enabled'  => '页面防爬虫限频',
    ];

    /**
     * 未进一键修复白名单的 `security` 键 => 名称与含义。
     * 供运维阈值分支拼唯一 suggestion，禁止再共用同一句文案或拼 API 路径。
     *
     * @var array<string, array{label: string, meaning: string}>
     */
    private const OPS_PARAM_META = [
        'trusted_proxies'                          => ['label' => '可信代理', 'meaning' => '反代场景下用于识别真实客户端 IP 的代理地址（IP/CIDR，逗号分隔）'],
        'csp_policy'                               => ['label' => 'CSP 策略内容', 'meaning' => '内容安全策略的策略字符串；留空则使用系统内置默认策略'],
        'csp_report_uri'                           => ['label' => 'CSP 报告地址', 'meaning' => '浏览器上报 CSP 违规时的接收 URL，可空'],
        'xss_filter_admin'                         => ['label' => '后台 XSS 过滤', 'meaning' => '是否对后台请求入参也做 XSS 清洗'],
        'xss_skip_json'                            => ['label' => '跳过 JSON 体 XSS 过滤', 'meaning' => 'JSON 请求体是否跳过 XSS 清洗'],
        'anti_scrape_api_window_sec'               => ['label' => '接口防爬窗口（秒）', 'meaning' => 'API 全局限频的统计时间窗'],
        'anti_scrape_api_max'                      => ['label' => '接口防爬阈值', 'meaning' => 'API 全局限频窗口内允许的最大请求次数'],
        'anti_scrape_api_search_window_sec'        => ['label' => '接口搜索防爬窗口（秒）', 'meaning' => '带搜索参数的 API 请求限频时间窗'],
        'anti_scrape_api_search_max'               => ['label' => '接口搜索防爬阈值', 'meaning' => '搜索类 API 在窗口内允许的最大请求次数'],
        'anti_scrape_api_exempt'                   => ['label' => '接口防爬豁免路由', 'meaning' => '逗号分隔的 controller/action，命中则不计入 API 限频'],
        'anti_scrape_index_window_sec'             => ['label' => '页面防爬窗口（秒）', 'meaning' => '前台搜索类 XHR 限频的统计时间窗'],
        'anti_scrape_index_max'                    => ['label' => '页面防爬阈值', 'meaning' => '前台搜索类 XHR 在窗口内允许的最大请求次数'],
        'admin_login_verify'                       => ['label' => '后台登录验证码', 'meaning' => '后台登录是否强制校验图形验证码'],
        'admin_audit_get'                          => ['label' => '审计记录 GET', 'meaning' => '是否把后台 GET 请求也写入操作审计'],
        'admin_audit_encrypt'                      => ['label' => '审计载荷加密', 'meaning' => '操作审计载荷是否 AES 加密存储'],
        'admin_audit_extra_redact'                 => ['label' => '审计追加脱敏', 'meaning' => '额外脱敏的参数名片段（空白/逗号/竖线分隔）'],
        'password_attempt_limit'                   => ['label' => '访问密码尝试上限', 'meaning' => '内容访问密码校验是否叠加短时次数上限'],
        'anomaly_block_duration_seconds'           => ['label' => '异常封禁时长', 'meaning' => '自动封禁后 IP 保持封禁的秒数'],
        'anomaly_throttle_duration_seconds'        => ['label' => '异常降速时长', 'meaning' => '超阈值后对该 IP 降速的秒数'],
        'anomaly_ip_whitelist'                     => ['label' => '异常检测 IP 白名单', 'meaning' => '不参与异常检测与自动封禁的 IP/CIDR 列表'],
        'anomaly_high_freq_threshold_count'        => ['label' => '高频访问阈值', 'meaning' => '判定高频异常的请求次数阈值'],
        'anomaly_high_freq_window_minutes'         => ['label' => '高频访问窗口（分钟）', 'meaning' => '高频异常统计的时间窗'],
        'anomaly_sensitive_path_threshold_count'   => ['label' => '敏感路径探测阈值', 'meaning' => '敏感路径探测异常的次数阈值'],
        'anomaly_sensitive_path_window_minutes'    => ['label' => '敏感路径窗口（分钟）', 'meaning' => '敏感路径探测统计的时间窗'],
        'anomaly_sensitive_path_patterns'          => ['label' => '敏感路径模式', 'meaning' => '视为敏感路径探测的 URL 片段列表'],
        'anomaly_login_bruteforce_threshold_count' => ['label' => '登录爆破阈值', 'meaning' => '判定登录爆破的失败次数阈值'],
        'anomaly_ua_threshold_count'               => ['label' => '异常 UA 阈值', 'meaning' => '判定异常 User-Agent 行为的次数阈值'],
        'anomaly_ua_window_minutes'                => ['label' => '异常 UA 窗口（分钟）', 'meaning' => '异常 UA 统计的时间窗'],
        'anomaly_track_enabled'                    => ['label' => '异常访问跟踪', 'meaning' => '是否启用访问异常跟踪任务'],
        'anomaly_err4_threshold_count'             => ['label' => '4xx 异常阈值', 'meaning' => '单 IP 一分钟内 4xx 次数阈值'],
        'anomaly_track_max_ip'                     => ['label' => '跟踪每轮最大 IP 数', 'meaning' => '异常跟踪每类每轮最多处理的 IP 数'],
        'anomaly_retain_days'                      => ['label' => '异常记录保留天数', 'meaning' => 'access_anomaly 清理时的默认保留天数'],
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly App $app,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function report(string $requestScheme): array
    {
        $items = [];

        // 读注入的 $this->app 而不是全局 app() 门面（阶段 19I-2 返工）：
        // `think\Facade::createFacade()`/全局 `app()` 助手一律解析
        // `Container::getInstance()` 这个进程级单例，`dispatchRequest()`
        // 内部 `new App()` 会把它整个替换掉（见 tests/Pest.php
        // testApp() 上方注释）。本类已经持有 `$this->app`（构造时由容器
        // 注入，与调用方 `testApp()->make(SecurityCheckupService::class)`
        // 用的是同一个实例），不应该再用全局门面读——同
        // `TemplateListService::basePath()` 已修过的同一类问题（
        // 「第四类时间与顺序脆弱性」）。
        $isDebug = $this->app->isDebug();

        $items[] = $this->item(
            'app_debug',
            $isDebug ? self::LEVEL_RISK : self::LEVEL_OK,
            $isDebug,
            $isDebug
                ? '生产环境应关闭 APP_DEBUG（.env 内配置，需人工修改后重启服务，无法自动修复）'
                : 'APP_DEBUG 已关闭',
        );

        $items[] = $this->secretItem('secret_db_password', (string) config('database.connections.mysql.password'), self::LEVEL_RISK, '数据库密码');
        $items[] = $this->secretItem('secret_cache_password', (string) config('cache.stores.redis.password'), self::LEVEL_RISK, 'Valkey 密码');
        $items[] = $this->secretItem('secret_s3_key', (string) config('filesystem.disks.s3.key'), self::LEVEL_RISK, '对象存储 Access Key');
        $items[] = $this->secretItem('secret_s3_secret', (string) config('filesystem.disks.s3.secret'), self::LEVEL_RISK, '对象存储 Secret Key');
        $items[] = $this->secretItem('secret_meili_master_key', (string) config('meili.master_key'), self::LEVEL_WARN, 'Meilisearch 鉴权密钥');

        foreach ($this->securityScopeItems() as $item) {
            $items[] = $item;
        }

        $items[] = $this->hostLocalItem('mysql_host_local', (string) config('database.connections.mysql.hostname'), 'MySQL');
        $items[] = $this->hostLocalItem('valkey_host_local', (string) config('cache.stores.redis.host'), 'Valkey');
        $items[] = $this->hostLocalItem('meili_host_local', (string) ($this->configService->get('meili')['host'] ?? ''), 'Meilisearch');
        $items[] = $this->s3HostLocalItem();

        $items[] = $this->runtimeWritableItem();
        $items[] = $this->publicUploadResidueItem();
        $items[] = $this->siteUrlLocalItem();
        $items[] = $this->siteUrlSchemeItem($requestScheme);

        return $items;
    }

    /**
     * 单项、别名与两个批量动作都先算出一份 `security` 补丁，再经一次
     * `ConfigService::update()` 写入；`changed` 只列原值与目标值不同的键（同 v10）。
     *
     * @return array<string, mixed>
     */
    public function fix(string $action, int $adminId): array
    {
        $current = $this->configService->get('security');
        $single  = self::ACTION_ALIASES[$action] ?? $action;

        if ($action === self::ACTION_ENABLE_ALL) {
            $patch = array_fill_keys(self::ENABLE_ALL_KEYS, true) + $this->cryptoSecretPatch($current);
        } elseif ($action === self::ACTION_FIX_ALL) {
            $patch = [];
            foreach ($this->report('') as $item) {
                if ($item['level'] !== self::LEVEL_OK && is_string($item['fix_action'])) {
                    $patch += $this->singlePatch($item['fix_action'], $current);
                }
            }
        } elseif (array_key_exists($single, self::FIXABLE_ACTIONS) || $single === self::ACTION_GENERATE_CRYPTO_SECRET) {
            $patch = $this->singlePatch($single, $current);
        } else {
            throw new ApiException(ErrorCode::SafetyFixActionUnknown);
        }

        $changed = array_keys(array_filter($patch, static fn ($value, string $key): bool => ($current[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            $this->configService->update('security', array_intersect_key($patch, array_flip($changed)));
        }

        $isBatch = $action === self::ACTION_ENABLE_ALL || $action === self::ACTION_FIX_ALL;
        $key     = $isBatch ? null : (string) array_key_first($patch);

        return [
            'action'     => $action,
            'config_key' => $key,
            // 不回显生成的审计加密密钥：只说明「已设置」。
            'value' => match (true) {
                $key === null                        => null,
                $key === 'admin_audit_crypto_secret' => 'set',
                default                              => $patch[$key],
            },
            'changed'  => $changed,
            'fixed_by' => $adminId,
            'fixed_at' => date('c'),
        ];
    }

    /**
     * @param array<string, mixed> $current
     *
     * @return array<string, bool|string>
     */
    private function singlePatch(string $action, array $current): array
    {
        if ($action === self::ACTION_GENERATE_CRYPTO_SECRET) {
            // 已有密钥时不换：换了会让已加密的审计载荷再也解不开（v10 仅在为空时给出这个动作）。
            return $this->cryptoSecretPatch($current) ?: ['admin_audit_crypto_secret' => (string) $current['admin_audit_crypto_secret']];
        }

        $key = self::FIXABLE_ACTIONS[$action];

        // 阶段 19A：`csp_mode` 是三态枚举，"修复"动作是拨到 `enforce`，不是
        // 像其余布尔键那样设 `true`（写一个字符串枚举值进布尔字段会被
        // ConfigService::assertType() 直接拒绝）。
        return [$key => $key === 'csp_mode' ? 'enforce' : true];
    }

    /**
     * @param array<string, mixed> $current
     *
     * @return array<string, string>
     */
    private function cryptoSecretPatch(array $current): array
    {
        if (trim((string) $current['admin_audit_crypto_secret']) !== '') {
            return [];
        }

        return ['admin_audit_crypto_secret' => bin2hex(random_bytes(32))];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function securityScopeItems(): array
    {
        // ：读后台口径（`secret` 字段非空时为 `SecretMask::MASK`），报告 `value` 不输出 `admin_audit_crypto_secret` 等密钥原文。
        $security    = $this->configService->getForAdmin('security');
        $actionByKey = array_flip(self::FIXABLE_ACTIONS);

        $items = [];
        foreach ($security as $key => $value) {
            $id    = 'security_' . $key;
            $label = self::KEY_LABELS[$key] ?? $key;

            if ($key === 'csp_mode') {
                $items[] = $this->cspModeItem($id, $label, (string) $value, $actionByKey[$key]);

                continue;
            }

            if ($key === 'admin_audit_crypto_secret') {
                $items[] = $this->cryptoSecretItem($security);

                continue;
            }

            if (in_array($key, self::WIRED_BOOLEAN_KEYS, true)) {
                $items[] = $this->item(
                    $id,
                    $value ? self::LEVEL_OK : self::LEVEL_WARN,
                    (bool) $value,
                    $value ? "{$label}已开启" : "{$label}当前关闭，建议开启",
                    // WIRED_BOOLEAN_KEYS 的每个成员都必然是 FIXABLE_ACTIONS 的
                    // 键（两个常量数组手工维护、逐一核对过），phpstan 能从
                    // in_array() 的窄化推出这一点，不需要 `?? null` 防御。
                    $actionByKey[$key],
                );

                continue;
            }

            $meta    = self::OPS_PARAM_META[$key] ?? null;
            $label   = is_array($meta) ? (string) $meta['label'] : $label;
            $meaning = is_array($meta) ? (string) $meta['meaning'] : '安全相关运维参数';
            $items[] = $this->item(
                $id,
                self::LEVEL_OK,
                $value,
                // ：每键唯一文案（名称+含义），禁止共用同一句、禁止拼 API 路径。
                "「{$label}」{$meaning}。运维裁量参数，无统一推荐值，可在安全配置中调整",
            );
        }

        return $items;
    }

    /**
     * `csp_mode` 是三态枚举，不能套用 {@see WIRED_BOOLEAN_KEYS} 那套"布尔
     * 开/关"文案——三态各自的 `level`/`suggestion` 都不同，单独成一个方法。
     * 恒可一键修复（`fix_action` 恒非空）：不论当前处于哪一态，
     * `enable_csp` 都是把它拨到 `enforce`，同 `anomaly_auto_block_enabled`
     * 的既定口径（`fixable` 不因当前值而变化）。
     *
     * 文案不点名 `csp_policy` 这个真实存在的 `security` scope 键名（阶段
     * 18Q 缺陷修复第 2 条），只用"策略内容"这个人类可读说法。
     *
     * @return array<string, mixed>
     */
    private function cspModeItem(string $id, string $label, string $mode, string $fixAction): array
    {
        return match ($mode) {
            'enforce'     => $this->item($id, self::LEVEL_OK, $mode, "{$label}已开启（强制模式）", $fixAction),
            'report_only' => $this->item(
                $id,
                self::LEVEL_WARN,
                $mode,
                "{$label}当前为仅报告模式，尚未真正阻止违规内容，建议改为强制模式",
                $fixAction,
            ),
            default => $this->item(
                $id,
                self::LEVEL_WARN,
                $mode,
                "{$label}当前关闭，建议开启；若未额外填写策略内容，开启后将自动套用系统内置的默认安全策略",
                $fixAction,
            ),
        };
    }

    /**
     * 审计加密密钥：非空 ok；审计开且加密开却为空 risk；其余为空 warn。
     * `id` 用 `secret_` 前缀，`value` 只有 `empty`/`set` 两态，不出现密钥。
     *
     * @param array<string, mixed> $security 后台口径（密钥非空时为掩码）
     *
     * @return array<string, mixed>
     */
    private function cryptoSecretItem(array $security): array
    {
        if ((string) $security['admin_audit_crypto_secret'] !== '') {
            return $this->item('secret_admin_audit_crypto_secret', self::LEVEL_OK, 'set', '后台操作审计加密密钥已配置');
        }

        $level = (bool) $security['admin_audit_enabled'] && (bool) $security['admin_audit_encrypt'] ? self::LEVEL_RISK : self::LEVEL_WARN;

        return $this->item(
            'secret_admin_audit_crypto_secret',
            $level,
            'empty',
            '后台操作审计加密密钥为空，建议生成随机密钥（生成后不可更换，否则已加密的审计记录无法解密）',
            self::ACTION_GENERATE_CRYPTO_SECRET,
        );
    }

    /**
     * 站点地址是否为本机/内网：
     * 是 → risk；未配置 → warn；其余 ok。不可自动修复。
     *
     * @return array<string, mixed>
     */
    private function siteUrlLocalItem(): array
    {
        $siteUrl = trim((string) ($this->configService->get('site')['url'] ?? ''));
        if ($siteUrl === '') {
            return $this->item('site_url_local', self::LEVEL_WARN, '', '站点 URL 未配置，生成的链接与回调地址可能不正确，请在网站参数里填写对外访问地址');
        }

        if (self::isLocalSiteUrl($siteUrl)) {
            return $this->item('site_url_local', self::LEVEL_RISK, $siteUrl, '站点 URL 指向本机或内网地址，外部访问者与第三方回调将无法到达，请改为对外访问地址');
        }

        return $this->item('site_url_local', self::LEVEL_OK, $siteUrl, '站点 URL 为对外访问地址');
    }

    public static function isLocalSiteUrl(string $url): bool
    {
        $host   = strtolower(trim($url));
        $parsed = str_contains($host, '://') ? parse_url($host, PHP_URL_HOST) : null;
        // parse_url 取到的主机不带端口；IPv6 字面量去掉方括号。没有协议头时照 v10 去掉路径与端口。
        $host = is_string($parsed) ? trim($parsed, '[]') : (string) preg_replace(['#/.*$#', '#:\d+$#'], '', $host);
        if ($host === '') {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)) {
            return true;
        }

        if (preg_match('/\.(local|localhost|test|lan|internal|home|corp)$/', $host) === 1) {
            return true;
        }

        return preg_match('/^(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})$/', $host) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function hostLocalItem(string $id, string $host, string $label): array
    {
        // ：MySQL 主从后 hostname 可能是 `主,从1,从2`；只有全部是
        // 本机地址才算本机，任一项非本机都要提示网络暴露面。
        $hosts   = DatabaseTopology::split($host);
        $display = implode(',', $hosts);
        $isLocal = DatabaseTopology::allLocal($hosts);

        return $this->item(
            $id,
            $isLocal ? self::LEVEL_OK : self::LEVEL_WARN,
            $display,
            $isLocal
                ? "{$label} host 配置为本机地址"
                : "{$label} host 配置为 {$display}，包含非本机地址，请确认该服务的网络暴露面符合预期（.env 内配置，无法自动修复）",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function s3HostLocalItem(): array
    {
        $endpoint = (string) config('filesystem.disks.s3.endpoint');
        if ($endpoint === '') {
            return $this->item('s3_host_local', self::LEVEL_OK, '', '对象存储未配置自定义 endpoint，无法判断是否为本机地址');
        }

        $host = (string) (parse_url($endpoint, PHP_URL_HOST) ?? '');

        return $this->hostLocalItem('s3_host_local', $host, '对象存储');
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeWritableItem(): array
    {
        $writable = is_writable(rtrim($this->app->getRuntimePath(), '/'));

        return $this->item(
            'runtime_writable',
            $writable ? self::LEVEL_OK : self::LEVEL_RISK,
            $writable,
            $writable ? 'runtime/ 可写' : 'runtime/ 不可写，应用可能无法正常运行（文件系统权限问题，无法自动修复）',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function publicUploadResidueItem(): array
    {
        $dir = rtrim($this->app->getRootPath(), '/') . '/public/storage';
        if (!is_dir($dir)) {
            return $this->item('public_upload_residue', self::LEVEL_OK, [], 'public/storage 不存在（当前使用对象存储，无本地上传残留风险）');
        }

        $executableExtensions = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'pht', 'phar', 'cgi', 'pl', 'asp', 'aspx', 'jsp', 'exe', 'sh'];

        $offenders = [];
        $iterator  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            if (in_array(strtolower($file->getExtension()), $executableExtensions, true)) {
                $offenders[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            }
        }

        if ($offenders === []) {
            return $this->item('public_upload_residue', self::LEVEL_OK, [], 'public/storage 下未发现可执行的上传残留');
        }

        return $this->item(
            'public_upload_residue',
            self::LEVEL_RISK,
            array_slice($offenders, 0, 20),
            sprintf('public/storage 下发现 %d 个可执行扩展名文件，需人工核查并删除（不属于落库 config 项，无法自动修复）', count($offenders)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function siteUrlSchemeItem(string $requestScheme): array
    {
        $siteUrl    = (string) ($this->configService->get('site')['url'] ?? '');
        $siteScheme = $siteUrl !== '' ? strtolower((string) (parse_url($siteUrl, PHP_URL_SCHEME) ?? '')) : '';

        if (!in_array($siteScheme, ['http', 'https'], true)) {
            return $this->item('site_url_scheme', self::LEVEL_OK, null, '站点 URL 未配置或协议无法解析，无法比对');
        }

        $requestScheme = strtolower($requestScheme);
        if ($siteScheme === $requestScheme) {
            return $this->item('site_url_scheme', self::LEVEL_OK, $siteScheme, "配置协议与本次访问协议一致（{$siteScheme}）");
        }

        return $this->item(
            'site_url_scheme',
            self::LEVEL_WARN,
            $siteScheme,
            "已配置的站点 URL 协议为 {$siteScheme}，本次访问协议为 {$requestScheme}，请确认反向代理/证书配置是否符合预期",
        );
    }

    /**
     * @param bool|int|string|array<int|string, mixed>|null $value
     *
     * @return array<string, mixed>
     */
    private function item(string $id, string $level, $value, string $suggestion, ?string $fixAction = null): array
    {
        return [
            'id'         => $id,
            'level'      => $level,
            'value'      => $value,
            'suggestion' => $suggestion,
            'fixable'    => $fixAction !== null,
            'fix_action' => $fixAction,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function secretItem(string $id, string $rawValue, string $levelWhenEmpty, string $label): array
    {
        if ($rawValue === '') {
            return $this->item($id, $levelWhenEmpty, 'empty', "{$label}为空，存在未授权访问风险，请在 .env 设置后重启服务（无法自动修复）");
        }

        // 只比哈希：`CHANGE_ME` 是 `.example.env` 里公开可见的示例占位值，
        // 这里判定的是"是否仍等于这个众所周知的字面量"，不读取、不派生
        // 任何关于实际配置值本身的信息（18K-A 硬约束 3）。
        if (hash_equals(hash('sha256', 'CHANGE_ME'), hash('sha256', $rawValue))) {
            return $this->item($id, self::LEVEL_WARN, 'placeholder', "{$label}疑似仍为示例占位值，请人工修改为真实凭据（无法自动修复）");
        }

        return $this->item($id, self::LEVEL_OK, 'set', "{$label}已配置");
    }
}
