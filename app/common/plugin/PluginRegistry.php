<?php

declare(strict_types=1);

namespace app\common\plugin;

use InvalidArgumentException;
use think\facade\Env;

/**
 * 插件与钩子点的代码级静态注册表（阶段 18「插件体系」计划任务包 18A，
 * 取舍 2/3，与本仓库 `ScheduleRegistry`/`BufferRegistry` 同一路子：钩子
 * 是显式注册表，不扫描目录也不由配置值拼类名）。
 *
 * `HOOK_POINTS` 是钩子点常量集合的**唯一真源**——插件声明监听哪些钩子，
 * 注册（安装）时都要对着这份集合校验，未知钩子名一律拒绝
 * （`PluginManager::install()` 返回 422 `plugin_unknown_hook`）。
 *
 * `PLUGINS` 是插件静态注册表（slug => 实现类），插件代码随镜像发布
 * （取舍 3：不在线安装、不从远端拉取、不解压上传包执行），谁被"安装/
 * 卸载/启用/禁用"是 `plugin` 表记录的运行时状态，与这份代码级清单是
 * 两件事——一个插件即使从未被安装过，只要在这里注册过，它的配置 scope
 * `plugin.<slug>` 就已经可以被 `ConfigService` 识别（取舍 5 的裁定：
 * scope 集合在启动时仍然静态可知，见 `ConfigService::fieldsFor()`）。
 *
 * `demo`/`demo-second`/`demo-bad-hook` 三个是 18A 交付的参考/测试夹具
 * 插件（`plugin/demo`、`plugin/demo_second`、`plugin/demo_bad_hook`），
 * 不是任何真实产品功能——`demo` 是给 18B～18E 插件作者看的最小可运行
 * 参考实现（含一个真实的可逆迁移，用于验收标准 5/13 的安装/卸载/迁移
 * 三连），`demo-second` 用于验证"耗时预算耗尽后跳过后续插件"，
 * `demo-bad-hook` 声明了一个不存在的钩子名，专门用于验证标准 6
 * （未知钩子名安装被拒绝且不写 `plugin` 表）。三者是否在真实产品插件
 * （18B～18E）交付后继续保留，留给那几个任务包决定。
 *
 * **夹具门控（独立审核第一轮 P1 返工）**：三个夹具 slug 默认对
 * `slugs()`/`has()`/`get()`/`all()` 不可见，因此不会出现在
 * `PluginManager::list()`（`GET /admin/plugins`）里，也不会被
 * `ConfigService::scopes()`/`HookDispatcher::activeListeners()` 当成
 * 已知 scope/监听者。门控读 `PLUGIN_ENABLE_FIXTURES` 环境变量
 * （`fixturesEnabled()`），**不是** `app_debug`——生产环境误开
 * `app_debug` 时不应该让测试夹具重新冒出来，这两件事要各自独立开关。
 * 默认关（生产/开发环境都不设这个环境变量），`tests/Pest.php` 在进程
 * 启动时显式把它设为 `'1'`，让全部测试可以正常安装/启用/配置这三个
 * 夹具。仓库不删除夹具代码（后续测试仍要用），也不改成扫描目录——门控
 * 只是"静态注册表里哪些条目当前可见"，注册表本身仍然是编译期常量
 * （不违反取舍 2）。
 */
final class PluginRegistry
{
    private function __construct()
    {
    }

    /** 后台登录页数据（新增 `GET /admin/auth/login-page`，免鉴权）。 */
    public const HOOK_ADMIN_LOGIN_PAGE_DATA = 'admin.login_page.data';

    /** 内容（影片）保存前，`VodService::save()`。 */
    public const HOOK_VOD_BEFORE_SAVE = 'vod.before_save';

    /** 内容（影片）保存后，`VodService::save()`。 */
    public const HOOK_VOD_AFTER_SAVE = 'vod.after_save';

    /** 内容详情数据输出，`VodPublicService::detail()`。 */
    public const HOOK_VOD_DETAIL_OUTPUT = 'vod.detail_output';

    /** 用户注册后，`UserAuthService::register()`。 */
    public const HOOK_USER_AFTER_REGISTER = 'user.after_register';

    /** 订单支付成功后，`OrderService::processNotify()`（幂等命中的重复
     *  回调不触发）。 */
    public const HOOK_ORDER_AFTER_PAY = 'order.after_pay';

    /** SSE 事件发布前，`EventPublisher::publish()`（唯一发布入口，
     *  见该类文档；不是 `SseHub::publish()`——生产代码没有任何调用点
     *  经过后者，埋在那里会漏掉全部真实业务发布路径）。 */
    public const HOOK_SSE_BEFORE_PUBLISH = 'sse.before_publish';

    /**
     * 钩子点常量集合的唯一真源。
     *
     * @var array<int, string>
     */
    private const HOOK_POINTS = [
        self::HOOK_ADMIN_LOGIN_PAGE_DATA,
        self::HOOK_VOD_BEFORE_SAVE,
        self::HOOK_VOD_AFTER_SAVE,
        self::HOOK_VOD_DETAIL_OUTPUT,
        self::HOOK_USER_AFTER_REGISTER,
        self::HOOK_ORDER_AFTER_PAY,
        self::HOOK_SSE_BEFORE_PUBLISH,
    ];

    /**
     * 阻断式钩子点（异常会让主流程失败，取舍 4：「除非钩子被显式声明为
     * 『阻断式』」）。首批七个钩子点全部是非阻断式，这里目前为空——保留
     * 这个常量是为了给未来任何阻断式钩子一个统一的声明位置，而不是让
     * 判断散落在各个调用点里各自约定。
     *
     * @var array<int, string>
     */
    private const BLOCKING_HOOK_POINTS = [];

    /**
     * `ConfigService` 允许插件字段使用的 `type` 词汇表——是
     * `ConfigService` 实际支持的类型集合的**子集**（`ConfigService`
     * 自己额外支持 `multiline_string`/`seo_template`，但插件字段不
     * 开放这两种，保持插件配置声明简单）。
     *
     * @var array<int, string>
     */
    public const CONFIG_FIELD_TYPES = ['string', 'int', 'bool', 'string_list', 'url', 'enum', 'type_id', 'media_rows'];

    /**
     * 插件静态注册表：slug => 实现类。
     *
     * @var array<string, class-string<PluginInterface>>
     */
    private const PLUGINS = [
        'demo'          => \plugin\demo\DemoPlugin::class,
        'demo-second'   => \plugin\demo_second\DemoSecondPlugin::class,
        'demo-bad-hook' => \plugin\demo_bad_hook\DemoBadHookPlugin::class,
        'socialws'      => \plugin\socialws\SocialWsPlugin::class,
        'adminloginbg'  => \plugin\adminloginbg\AdminLoginBgPlugin::class,
        'aicontent'     => \plugin\aicontent\AicontentPlugin::class,
        'mpt'           => \plugin\mpt\MptPlugin::class,
        'aivideo'       => \plugin\aivideo\AivideoPlugin::class,
        // kanju 复刻主题配套路由插件（主题侧 8 个新页面在 v11 无路由，只能由插件声明 —— ）
        'kanjutheme' => \plugin\kanjutheme\KanjuThemePlugin::class,
        // lulu 复刻主题配套路由（/ai /recommended /series）
        'lulutheme' => \plugin\lulutheme\LuluThemePlugin::class,
    ];

    /**
     * `PLUGINS` 里哪些 slug 是 18A 自带的参考/测试夹具——默认门控关闭时，
     * 这些 slug 从 `slugs()`/`has()`/`get()`/`all()` 里整体隐藏，见类
     * 文档"夹具门控"一节。
     *
     * @var array<int, string>
     */
    private const FIXTURE_SLUGS = ['demo', 'demo-second', 'demo-bad-hook'];

    /** @var array<string, PluginInterface> 每个 slug 首次取用时的实例缓存，
     *  同时保证 assertValidPlugin() 只对同一个插件校验一次。 */
    private static array $instances = [];

    /**
     * 夹具门控开关。读 `PLUGIN_ENABLE_FIXTURES` 环境变量（`think\Env`，
     * 与 `docker/test/compose.yml` 注入 `PHP_APP_ENV` 同一份机制），
     * 默认（未设置）为 false。不读 `app_debug`——两个开关独立，生产误开
     * `app_debug` 不应该连带让夹具重新出现在插件列表里。
     */
    public static function fixturesEnabled(): bool
    {
        return (bool) Env::get('plugin.enable_fixtures', false);
    }

    /**
     * `PLUGINS` 的"当前可见"视图：门控关闭时剔除 `FIXTURE_SLUGS`，
     * `slugs()`/`has()`/`get()`/`all()` 统一走这里，不直接碰 `PLUGINS`
     * 常量本身。
     *
     * @return array<string, class-string<PluginInterface>>
     */
    private static function effectivePlugins(): array
    {
        if (self::fixturesEnabled()) {
            return self::PLUGINS;
        }

        return array_diff_key(self::PLUGINS, array_flip(self::FIXTURE_SLUGS));
    }

    /** @return array<int, string> */
    public static function hookPoints(): array
    {
        return self::HOOK_POINTS;
    }

    public static function isKnownHookPoint(string $hookPoint): bool
    {
        return in_array($hookPoint, self::HOOK_POINTS, true);
    }

    public static function isBlockingHookPoint(string $hookPoint): bool
    {
        return in_array($hookPoint, self::BLOCKING_HOOK_POINTS, true);
    }

    /**
     * 校验插件声明的钩子名是否全部已知。未知钩子名抛
     * `InvalidArgumentException`，由 `PluginManager::install()` 转换成
     * `ApiException(ErrorCode::PluginUnknownHook)`（422），且校验必须在
     * 任何 `plugin` 表写入之前完成（验收标准 6）。
     *
     * @param array<int, string> $hooks
     */
    public static function assertKnownHooks(array $hooks): void
    {
        foreach ($hooks as $hook) {
            if (!self::isKnownHookPoint($hook)) {
                throw new InvalidArgumentException('未知钩子点：' . $hook);
            }
        }
    }

    /** @return array<int, string> */
    public static function slugs(): array
    {
        return array_keys(self::effectivePlugins());
    }

    public static function has(string $slug): bool
    {
        return array_key_exists($slug, self::effectivePlugins());
    }

    /**
     * 取一个已注册插件的实例（进程内单例）。首次取用时会校验它的
     * `configFields()` 类型是否全部落在 `CONFIG_FIELD_TYPES` 词汇表内，
     * 未知 type 直接抛 `InvalidArgumentException`（不静默忽略）。
     */
    public static function get(string $slug): PluginInterface
    {
        if (isset(self::$instances[$slug])) {
            return self::$instances[$slug];
        }

        $plugins = self::effectivePlugins();
        if (!isset($plugins[$slug])) {
            throw new InvalidArgumentException('未注册的插件 slug：' . $slug);
        }

        $class    = $plugins[$slug];
        $instance = new $class();

        self::assertValidConfigFields($slug, $instance->configFields());

        self::$instances[$slug] = $instance;

        return $instance;
    }

    /**
     * 当前可见插件中实现了某接口的 slug，只看类声明、不实例化（：web 每个请求都要判断有无路由插件，
     * 不能为此把全部插件 `get()` 一遍）。
     *
     * @param class-string $interface
     *
     * @return array<int, string>
     */
    public static function slugsImplementing(string $interface): array
    {
        return array_keys(array_filter(self::effectivePlugins(), static fn (string $class): bool => is_subclass_of($class, $interface)));
    }

    /** @return array<int, PluginInterface> 按 slugs() 的声明顺序 */
    public static function all(): array
    {
        return array_map(static fn (string $slug): PluginInterface => self::get($slug), self::slugs());
    }

    /**
     * 只读取一个已注册插件的配置字段定义，供 `ConfigService::fieldsFor()`
     * 转发 `plugin.<slug>` scope 使用。slug 未注册时返回 null，不抛异常
     * （`ConfigService` 用它判断 scope 是否已知）。
     *
     * @return array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool}>|null
     */
    public static function configFieldsFor(string $slug): ?array
    {
        if (!self::has($slug)) {
            if (array_key_exists($slug, self::$marketConfigFields)) {
                return self::$marketConfigFields[$slug];
            }

            return self::withConfigContext($slug, static fn (): ?array => self::$marketConfigFields[$slug] ?? null);
        }

        return self::get($slug)->configFields();
    }

    /** @var array<string, array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool}>|null> */
    private static array $marketConfigFields = [];

    /** @var array<string, bool> */
    private static array $loadingConfig = [];

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function withConfigContext(string $slug, \Closure $work): mixed
    {
        if (self::has($slug) || array_key_exists($slug, self::$marketConfigFields)) {
            return $work();
        }
        if (isset(self::$loadingConfig[$slug])) {
            throw new \app\common\exception\ApiException(\app\common\enum\ErrorCode::PluginManifestMismatch);
        }
        self::$loadingConfig[$slug] = true;
        $loaded                     = null;
        try {
            //  审核 P1：配置字段定义必须在读主库解析；否则读写分离下
            // 从库延迟会让刚安装/升级的市场插件被当成未知 scope 或旧版本字段。
            $row = \think\facade\Db::name('plugin')->where('slug', $slug)->where('source', 'market')->whereIn('status', [1, 2])->master(true)->find();
            if ($row === null) {
                self::$marketConfigFields[$slug] = null;
            } else {
                $loaded = app(\app\common\service\plugin\market\PluginManagementLoader::class)->load($slug, (string) $row['market_version'], (string) $row['package_hash']);
                $fields = $loaded->plugin->configFields();
                self::assertValidConfigFields($slug, $fields);
                self::$marketConfigFields[$slug] = $fields;
            }

            return $work();
        } finally {
            unset(self::$loadingConfig[$slug], self::$marketConfigFields[$slug]);
            $loaded?->close();
        }
    }

    /**
     * 参数类型故意写宽（不是 `configFields()` 声明的那份严格 shape）——
     * 这个方法本身就是在校验一份"未必真的满足那份 shape"的插件自报数据，
     * 用严格 shape 会让 phpstan 认为 `'type'` 键必然存在、必然是
     * string，反而把这里真正要防的运行时情形（插件疏漏了 `type` 键，或
     * 给了非字符串值）当成不可能分支覆盖掉。
     *
     * @param array<string, array<string, mixed>> $fields
     */
    private static function assertValidConfigFields(string $slug, array $fields): void
    {
        foreach ($fields as $key => $field) {
            $type = $field['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::CONFIG_FIELD_TYPES, true)) {
                throw new InvalidArgumentException(sprintf(
                    '插件 %s 的配置字段 %s 声明了未知 type：%s',
                    $slug,
                    (string) $key,
                    is_string($type) ? $type : gettype($type)
                ));
            }
        }
    }
}
