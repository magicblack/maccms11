<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use app\common\util\ThemeDisplayAssetPath;
use think\facade\Db;

/**
 * 主题呈现层配置（阶段 19 任务包 P1-8「主题呈现层配置」，对齐总表 P1-8，
 * 设计  §1.9/§3.7、
 * ，验收方决定第 1 条：
 * 「主题呈现配置存储：采用新表 JSON 列」）。
 *
 * v10 `application/extra/mctheme.php`（根键 `theme`）33 个分组的读写，
 * 落 `theme_display_config` 单例表（全站恒一行，`id=1`，见迁移
 * `20260925000101_create_theme_display_config_table.php` 类文档）。
 * **不复用 `ConfigService::SCOPES` 的声明式框架**——那套框架是为扁平
 * 标量字段设计的，本类 33 个分组里多数是嵌套对象/对象数组（`type.hom`/
 * `topic.cells`/`ads.*` 等），校验规则天然是命令式代码，硬塞进声明式
 * schema 只会绕远路（设计 §3.7 已论证）。
 *
 * **`theme.play`（`height`/`notice` 两键）与 `ConfigService::SCOPES['play']`
 * （15 键播放器嵌入组件外观参数）是完全独立、互不重叠的两个配置面**，
 * 不要混淆——前者随本类走（本类字段名 `play`，对应 v10 `theme.play`），
 * 后者是另一个 scope（见 `ConfigService` 该 scope 定义处说明）。
 *
 * **全部 33 个分组均 `public`**：v10 `application/api/controller/
 * Config.php::get_mctheme()` 把整棵 `theme.*` 树原样公开下发，本类完全
 * 对应这个消费面，因此 `getPublic()` 与 `get()` 返回同一份数据，不做
 * 任何字段过滤（与 `ConfigService::publicSite()`/`play` scope 需要按
 * `public` 标记过滤不同——那两处存在非公开字段，本类不存在）。
 *
 * **v10 硬编码分类/专题 ID 一律不照抄**：`type.hom`/`hotvod.tabs`/
 * `topic.cells`/`actor.id`/`rank.hid`/`rank.id`/`nav.id`/`allmenu`/
 * `bnav`/`list_cover.vod` 这些字段 v10 出厂值都写死具体 ID（该 v10
 * 安装自己的分类，如 1/2/4/35），v11 默认值一律为空（空数组/空
 * 字符串），由站长按自己站点的实际分类/专题/明星配置。写入时只校验
 * 格式（正整数、条数上限），**不校验引用是否存在**：v10
 * `TplConfig::theme()` 照存，前台对本站不存在的 id 不显示（`widget/header.twig`、
 * `bottom_nav.twig` 都按公开分类树匹配）；v10 迁移来的设置常引用出厂的 1/2/4/35，
 * 若写入时整页拒绝，站长改哪一项都存不了。
 *
 * **`list_cover` / `cover_ratio` 已弃用（TASK-cover-F3/F4）**：封面比例真相源
 * 改为分类 `type.extend.cover`（{@see \app\common\util\TypeCover}）。Admin UI
 * 已退役 `list_cover`/`cover_ratio` 控件与 `type.hom[].cover` 列；本服务仍校验并
 * 存储兼容旧 PUT（不得 500）。**禁止**写入 `cover_orient`。
 *
 * 图片字段仍存 URL；Issue #41 保存后由 ThemeDisplayAnnexRefService
 * 对齐本站上传附件引用，登记失败只记日志，后续保存或同步命令自愈。
 *
 * **不保证嵌套对象的键序**：MySQL 原生 `json` 列按内部（长度,字典序）
 * 规则重排对象成员，同一个分组写入前后读出的键顺序可能不同（JSON 对象
 * 本身无序，值集合不受影响）——消费方（含测试）按键名取值，不要依赖
 * 键的出现顺序。
 */
final class ThemeDisplayConfigService
{
    private const CACHE_TTL = 300;

    /** 本服务整域失效用的缓存域（`CacheKey`）， 起同时用于请求内备忘的失效判定。 */
    private const CACHE_DOMAIN = 'theme_display';

    private const ROW_ID = 1;

    /** @var array<int, string> 合法的分组名，即 v10 theme.* 的 34 个根键（`cover_ratio` 起四个  补，`live`  补）。`list_cover`/`cover_ratio` 已弃用但仍合法（F4 UI 退役，API 兼容，见类文档）。 */
    private const GROUPS = [
        'logo', 'lazy', 'head', 'foot', 'contact', 'site_card', 'app_dl',
        'type', 'vod', 'hotvod', 'manga', 'art', 'topic', 'actor', 'rank',
        'links', 'banner', 'play', 'show', 'playlink', 'nav', 'allmenu',
        'bnav', 'list_cover', 'color', 'gbook', 'user', 'seos', 'ads',
        'cover_ratio', 'badge', 'ad_slots', 'homemenu', 'live',
    ];

    /** v10 `TplConfig.php:91-103` 封面比例出厂值，钳到 1..999。 */
    public const COVER_RATIO_DEFAULTS = ['h_w' => 69, 'h_h' => 40, 'v_w' => 20, 'v_h' => 29];

    /** v10 `TplConfig::normalizeAdSlots()` 的五个广告位：位 => [出厂 ad_type_id, 固定 area]。 */
    public const AD_SLOTS = [
        'banner1'       => [1, 'hengfu1'],
        'banner_swiper' => [4, 'lunbo'],
        'icon1'         => [2, 'tubiao1'],
        'bottom'        => [3, 'dipiao'],
        'sitejs'        => [null, 'js'],
    ];

    /** 广告行字段；`url/image/image_mobile/code/text/name/note` 全空的行丢弃。`image_mobile` 为  移动端图。 */
    private const AD_FIELDS   = ['id', 'area', 'order', 'name', 'url', 'image', 'image_mobile', 'height', 'text', 'code', 'active', 'date', 'note'];
    private const AD_PAYLOAD  = ['url', 'image', 'image_mobile', 'code', 'text', 'name', 'note'];
    private const AD_MAX_ROWS = 100;
    /**
     * 代码类多行字段（广告代码、播放须知，存 JSON 列）的长度上限。v10 textarea 不限长， 起与原 `ad_slots` 的 `code` 一致取 20000，
     * `ads.*.content` 原 4000、`play.notice` 原 2000 一并放宽。
     */
    private const CODE_MAX = 20000;
    /** `head.text`/`foot.text` 存 MySQL `TEXT` 列（65535 字节）：16000 字 × 4 字节 < 65535。 */
    private const TEXT_COLUMN_CODE_MAX = 16000;
    private const AD_FIELD_MAX         = 500;
    private const HOMEMENU_MAX         = 8;

    private const SEO_PAGE_KEYS = ['index', 'detail', 'play', 'down', 'arti', 'artd', 'topic', 'topicd', 'website'];

    /** 分组 => 存放该分组整体 JSON 值的列名。 */
    private const JSON_COLUMNS = [
        'logo'        => 'logo_json',
        'site_card'   => 'site_card_json',
        'app_dl'      => 'app_dl_json',
        'type'        => 'home_types_json',
        'hotvod'      => 'hotvod_json',
        'manga'       => 'manga_json',
        'art'         => 'art_json',
        'topic'       => 'topic_json',
        'actor'       => 'actor_json',
        'rank'        => 'rank_json',
        'links'       => 'links_json',
        'banner'      => 'banner_json',
        'play'        => 'theme_play_json',
        'nav'         => 'nav_json',
        'allmenu'     => 'allmenu_json',
        'bnav'        => 'bnav_json',
        'list_cover'  => 'list_cover_json',
        'color'       => 'color_json',
        'seos'        => 'seos_json',
        'ads'         => 'ads_json',
        'cover_ratio' => 'cover_ratio_json',
        'badge'       => 'badge_json',
        'ad_slots'    => 'ad_slots_json',
        'homemenu'    => 'homemenu_json',
        'live'        => 'live_json',
    ];

    /** 分组 => [标量列名, 该分组对象里唯一的键名]（分组是 `{"<键名>": <标量列值>}`）。 */
    private const SCALAR_WRAPPERS = [
        'head'     => ['head_text', 'text'],
        'foot'     => ['foot_text', 'text'],
        'contact'  => ['contact_url', 'url'],
        'vod'      => ['vod_hnum', 'hnum'],
        'show'     => ['show_filter', 'filter'],
        'playlink' => ['playlink_btn', 'btn'],
        'gbook'    => ['gbook_title', 'title'],
        'user'     => ['user_title', 'title'],
    ];

    /** `lazy` 是唯一一个"分组本身就是标量、不包装成对象"的字段，单列处理。 */
    private const LAZY_COLUMN = 'lazy';

    /** 物理列 `NOT NULL DEFAULT <出厂值>` 的标量分组（`mergeDefaults()` 用「等于出厂值」代替「列为 NULL」判断没动过）。 */
    private const NOT_NULL_SCALAR_GROUPS = ['lazy', 'contact', 'vod', 'show', 'playlink', 'gbook', 'user'];

    /** @var list<string> 校验时的当前字段路径（见 `at()`） */
    private array $fieldPath = [];

    /**
     * 请求内备忘：`[CacheKey::bumpSeq('theme_display'), 33 分组配置]`。
     *
     * 一次 `get()` 原本要两次 Valkey GET（`CacheKey::make()` 的版本号 + 数据键），而
     * `PageBuilderMacBridge::macUrlVodClick()`、`ThemeExtension::theme()` 每个入口链接/
     * 每次取配置都读一遍，一页 PB 就是成百上千次往返。
     *
     * 生命周期 = 请求边界：容器内单例持有，classic 模式每请求新进程、`dispatchRequest()`
     * 每请求新建 `App`，所以下一个请求自然读到新值（同 `ThemeExtension::$adsVisible`/
     * `$frontLangsMemo`、`TimeoutAwareRedis::$unavailableThisRequest` 的既有写法）。
     * 同请求内的失效：`update()` 走 `bumpDomain()`，进程内计数 +1，下一次 `get()` 就不再
     * 命中备忘——不会读到旧值。
     *
     * `getForAnnexSync()` 刻意不走备忘（它要 `lock(true)` 读库真实值）。
     *
     * @var array{0: int, 1: array<string, mixed>}|null
     */
    private ?array $memo = null;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array<string, mixed> 33 个分组的当前生效值（默认值 ⊕ 库里已存值）
     */
    public function get(): array
    {
        // ：请求内只读一次——备忘命中时 0 次 Valkey 往返（详见 $memo 文档）。
        $seq = $this->cacheKey->bumpSeq(self::CACHE_DOMAIN);
        if ($this->memo !== null && $this->memo[0] === $seq) {
            return $this->memo[1];
        }

        // 域名保持字符串字面量：`tests/Unit/Cache/CacheShapeDomainRegistryScanTest` 静态扫描
        // `make('…')` 的第一个参数做正/反两向登记校验（值同 `CACHE_DOMAIN`）。
        $key    = $this->cacheKey->make('theme_display', '_', 'row');
        $cached = $this->cacheKey->get($key);
        if (is_array($cached)) {
            // 升级前写进缓存的那份没经过路径收口（TTL 内仍会命中），读出时也收一次；收口是幂等的。
            $result = $this->normalizeLegacyAssetPaths($this->reconcile($cached));
        } else {
            $result = $this->buildFromRow($this->fetchRow());
            $this->cacheKey->put($key, $result, self::CACHE_TTL);
        }
        $this->memo = [$seq, $result];

        return $result;
    }

    /**
     * 100% 公开：v10 `get_mctheme()` 把整棵 `theme.*` 树原样公开下发，
     * 本类不存在非公开字段，因此与 `get()` 返回同一份数据（见类文档）。
     *
     * @return array<string, mixed>
     */
    public function getPublic(): array
    {
        return $this->get();
    }

    /**
     * 只校验/写入请求体里出现的分组；未出现的分组保持库里原值（或默认值）
     * 不变，同 `ConfigService::update()` 的部分更新语义。
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<string, mixed> 写入后的完整 33 分组内容（同 get() 形状）
     */
    public function update(array $data): array
    {
        $normalized = [];
        $current    = null;
        foreach ($data as $group => $value) {
            if (!is_string($group) || !in_array($group, self::GROUPS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed, null, [], is_string($group) ? $group : null);
            }

            // ：`play.chatroom`、`list_cover.live_default` 是后补的键，分组请求里没带时保留库里现值，
            // 不让只认识旧键的客户端一保存就把它们抹回默认（v10 表单恒整组提交，没有这个问题）。
            // ：`ads.hero` 同理——`ads_json` 是整列覆盖写，只认识旧键的后台缓存页/第三方客户端
            // 保存广告设置时会把已经配好的首页搜索框两侧图静默抹掉，前台悄悄回落 `double`。
            if (($group === 'play' || $group === 'list_cover' || $group === 'ads') && is_array($value)) {
                $current ??= $this->get();
                $value = $this->withPreservedKeys($group, $value, $current[$group]);
            }

            $normalized[$group] = $this->validateGroup($group, $value);
        }

        if ($normalized === []) {
            return $this->get();
        }

        $row = ['id' => self::ROW_ID, 'updated_at' => date('Y-m-d H:i:s')];
        foreach ($normalized as $group => $value) {
            if (isset(self::JSON_COLUMNS[$group])) {
                $row[self::JSON_COLUMNS[$group]] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                continue;
            }

            if (isset(self::SCALAR_WRAPPERS[$group])) {
                [$column, $innerKey] = self::SCALAR_WRAPPERS[$group];
                $row[$column]        = $value[$innerKey];

                continue;
            }

            // $group === 'lazy'
            $row[self::LAZY_COLUMN] = $value;
        }

        // 原子 upsert（同 `ConfigService::update()` 的既定写法）：首次写入
        // （行不存在）与并发下两个请求都判定"行不存在"这两种情况，交给
        // MySQL 的 `INSERT ... ON DUPLICATE KEY UPDATE`（主键 `id=1`）
        // 原子处理，不用先 SELECT 再决定 INSERT/UPDATE 的竞态写法——那种
        // 写法在两个并发的"首次 PUT"请求下会有一个撞主键冲突失败。
        // `created_at` 不列进 `duplicate()`，因此冲突时只更新其余列，不
        // 覆盖已存在行的创建时间。
        $row['created_at'] = $row['updated_at'];
        /** @var \think\db\Query $insertQuery */
        $insertQuery = Db::name('theme_display_config');
        Db::transaction(function () use ($insertQuery, $row): void {
            $insertQuery->duplicate(array_diff(array_keys($row), ['id', 'created_at']))->insert($row);
            try {
                app(ThemeDisplayAnnexRefService::class)->reconcile($this->getForAnnexSync());
            } catch (\Throwable $exception) {
                trace('主题呈现附件引用同步失败: ' . $exception->getMessage(), 'warning');
            }
        });
        $this->cacheKey->bumpDomain(self::CACHE_DOMAIN);

        // bumpDomain() 已把进程内计数 +1，下一次 get() 不会再命中写前那份备忘。
        return $this->get();
    }

    /**
     * 分组请求里没带的后补键，用库里现值回填（ 的 `play.chatroom`/`list_cover.live_default`，
     *  的 `ads.hero`）。
     *
     * `ads.hero` 的回填**必须读原始行**（{@see self::storedAdsHero()}），不能用 `$current['ads']`：`get()` 走的是
     * `array_merge(defaults(), stored)`，默认值里就有 `hero` 键，用它判断「库里存过没有」会让
     * 「整组没提交 hero → 读回也没有这个键」的既有语义失效。
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed>    $current
     *
     * @return array<array-key, mixed>
     */
    private function withPreservedKeys(string $group, array $value, array $current): array
    {
        if ($group === 'play' && !array_key_exists('chatroom', $value)) {
            $value['chatroom'] = $current['chatroom'] ?? true;
        }
        if ($group === 'list_cover' && !array_key_exists('live_default', $value) && !array_key_exists('live', $value)) {
            $value['live_default'] = $current['live_default'] ?? 'v';
        }
        if ($group === 'ads' && !array_key_exists('hero', $value)) {
            $storedHero = $this->storedAdsHero();
            if ($storedHero !== null) {
                $value['hero'] = $storedHero;
            }
        }

        return $value;
    }

    /**
     * 库里 `ads_json` 真存过 `hero` 时返回它；没存过（或只存在于默认值里）返回 `null`。
     *
     * @return array<string, mixed>|null
     */
    private function storedAdsHero(): ?array
    {
        $ads  = $this->storedGroups($this->fetchRow())['ads'] ?? null;
        $hero = is_array($ads) ? ($ads['hero'] ?? null) : null;

        return is_array($hero) ? $hero : null;
    }

    /** @return array<string, mixed> */
    public function getForAnnexSync(): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('theme_display_config')->where('id', self::ROW_ID)->lock(true)->find();
        return $this->buildFromRow($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('theme_display_config')->where('id', self::ROW_ID)->find();

        return $row;
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    private function buildFromRow(?array $row): array
    {
        return $this->normalizeLegacyAssetPaths(array_merge($this->defaults(), $this->storedGroups($row)));
    }

    /**
     * 升级站点 mctheme 仍带 `template/default/…` 的出厂图路径时，读出口收成 `/theme/default/…`。
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function normalizeLegacyAssetPaths(array $config): array
    {
        if (isset($config['lazy']) && is_string($config['lazy'])) {
            $config['lazy'] = ThemeDisplayAssetPath::toBuiltinPublicPath($config['lazy']);
        }
        if (isset($config['logo']) && is_array($config['logo'])) {
            foreach (['bpic', 'wpic', 'foot_bpic', 'foot_wpic', 'icon', 'webapp'] as $key) {
                if (isset($config['logo'][$key]) && is_string($config['logo'][$key])) {
                    $config['logo'][$key] = ThemeDisplayAssetPath::toBuiltinPublicPath($config['logo'][$key]);
                }
            }
        }

        return $config;
    }

    /**
     * 库里**真的存过值**的分组（列为 NULL 的分组视为从未写过，不出现在结果里）。`buildFromRow()` 在默认值之上叠这份；
     * `mergeDefaults()` 以它为基准判断「站长已有值」。
     *
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    private function storedGroups(?array $row): array
    {
        if ($row === null) {
            return [];
        }

        $result = [];
        foreach (self::JSON_COLUMNS as $group => $column) {
            $raw = $row[$column] ?? null;
            if ($raw === null || $raw === '') {
                continue;
            }
            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
            if (is_array($decoded)) {
                if ($group === 'ads' && is_bool($decoded['btn'] ?? null)) {
                    // ：`ads.btn` 由布尔改为三态之前存的值
                    $decoded['btn'] = self::adsSwitch($decoded['btn']);
                }
                $result[$group] = $decoded;
            }
        }

        foreach (self::SCALAR_WRAPPERS as $group => [$column, $innerKey]) {
            // `head_text`/`foot_text` 允许 NULL（未触碰过的行，见迁移类文档）；NULL 视同"该分组从未写过"。
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $value = $row[$column];
                if ($column === 'playlink_btn') {
                    $value = (bool) $value;
                }
                $result[$group] = [$innerKey => $value];
            }
        }

        if (array_key_exists(self::LAZY_COLUMN, $row) && $row[self::LAZY_COLUMN] !== null) {
            $result['lazy'] = (string) $row[self::LAZY_COLUMN];
        }

        return $result;
    }

    /**
     * 把模板包自带的默认呈现配置（包根 `config.defaults.json` 的 `theme` 键，没有就取整份）**只补缺失的键**合并进库（，
     * v10 `TemplateCloudService::mergeThemeDefaults()` / `arrayMergeRecursiveDistinct()`，`:657-698`）：站长已有的值一律不覆盖；
     * 从未写过的分组（列为 NULL）取整个补丁分组。补丁里的非法分组名、非法值只跳过该分组并记 warning，不使调用方失败。
     *
     * @param array<int|string, mixed> $patch 分组名 => 分组值（键不是合法分组名的项会被跳过）
     *
     * @return list<string> 实际写入的分组名
     */
    public function mergeDefaults(array $patch): array
    {
        $stored   = $this->storedGroups($this->fetchRow());
        $defaults = $this->defaults();
        // 这几个分组的物理列是 `NOT NULL DEFAULT <出厂值>`：行一旦存在，列里就有值，「列为 NULL」这个判据对它们不成立。
        // 取舍：列值恰好等于出厂值时视为站长没动过（站长显式保存了出厂值的情形无法与「没动过」区分，此时包的默认值会被补上）。
        foreach (self::NOT_NULL_SCALAR_GROUPS as $group) {
            if (array_key_exists($group, $stored) && $stored[$group] === $defaults[$group]) {
                unset($stored[$group]);
            }
        }
        $applied = [];
        foreach ($patch as $group => $value) {
            if (!is_string($group) || !in_array($group, self::GROUPS, true)) {
                trace('主题呈现默认值合并：跳过未知分组 ' . (is_string($group) ? $group : gettype($group)), 'warning');

                continue;
            }

            $candidate = array_key_exists($group, $stored) ? self::mergeMissing($stored[$group], $value) : $value;
            try {
                $candidate = $this->validateGroup($group, $candidate);
            } catch (ApiException) {
                trace('主题呈现默认值合并：跳过非法分组值 ' . $group, 'warning');

                continue;
            }

            if (!array_key_exists($group, $stored) || self::canonical($candidate) !== self::canonical($stored[$group])) {
                $applied[$group] = $candidate;
            }
        }

        if ($applied !== []) {
            $this->update($applied);
        }

        return array_keys($applied);
    }

    /** 关联数组按键排序后再比较：MySQL `JSON` 列会按键长度重排键，读回来的顺序与校验输出的顺序不同。 */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(static fn (mixed $v): mixed => self::canonical($v), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * v10 `arrayMergeRecursiveDistinct()` 的语义：`$existing` 里已有的键保留，只补 `$patch` 里 `$existing` 没有的键；两边同键且都是
     * 关联数组时递归；列表（含空数组）与标量以 `$existing` 为准。
     */
    private static function mergeMissing(mixed $existing, mixed $patch): mixed
    {
        if (!is_array($existing) || !is_array($patch) || array_is_list($existing) || array_is_list($patch)) {
            return $existing;
        }

        foreach ($patch as $key => $value) {
            $existing[$key] = array_key_exists($key, $existing) ? self::mergeMissing($existing[$key], $value) : $value;
        }

        return $existing;
    }

    /**
     * 缓存命中时按当前分组集合兜底合并（同 `ConfigService::
     * reconcileWithDefinition()` 的既定处置口径）：已删除的分组丢弃，
     * 新增的分组补默认值，取值优先用缓存里的。
     *
     * @param array<string, mixed> $cached
     *
     * @return array<string, mixed>
     */
    private function reconcile(array $cached): array
    {
        return array_merge($this->defaults(), array_intersect_key($cached, array_flip(self::GROUPS)));
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        $seos = [];
        foreach (self::SEO_PAGE_KEYS as $page) {
            $seos["{$page}_name"] = '';
            $seos["{$page}_key"]  = '';
            $seos["{$page}_des"]  = '';
        }

        return [
            'logo'      => ['bpic' => '', 'wpic' => '', 'foot_bpic' => '', 'foot_wpic' => '', 'icon' => '', 'webapp' => ''],
            'lazy'      => '',
            'head'      => ['text' => ''],
            'foot'      => ['text' => ''],
            'contact'   => ['url' => ''],
            'site_card' => ['apk_android_url' => '', 'apk_ios_url' => ''],
            'app_dl'    => ['applogo_light' => '', 'applogo_dark' => '', 'applogo' => '', 'title' => '', 'subtitle' => '', 'btn' => ''],
            'type'      => ['hom' => []],
            'vod'       => ['hnum' => 6],
            'hotvod'    => ['btn' => true, 'title' => '热门推荐', 'tabs' => []],
            'manga'     => ['hbtn' => true, 'htitle' => '漫画', 'hnum' => 6],
            'art'       => ['hbtn' => true, 'htitle' => '小说', 'hnum' => 6],
            'topic'     => ['hbtn' => true, 'cells' => []],
            'actor'     => ['hbtn' => true, 'id' => '', 'htitle' => '荧幕热星'],
            'rank'      => ['hbtn' => true, 'hby' => 'all', 'hid' => '', 'htitle' => '排行模块', 'btn' => true, 'title' => '排行榜', 'num' => 6, 'id' => ''],
            'links'     => ['btn' => true, 'title' => '友情链接', 'num' => 30],
            'banner'    => ['btn' => true, 'ms' => 'small', 'style_pc' => '2', 'style_h5' => '2', 'smbg' => true, 'bgstyle' => ''],
            // 对应 v10 theme.play（height/notice），与 ConfigService::SCOPES['play'] 无关。
            // notice 文字照 v10 `mctheme.php:203-205`；v10 行间是 CRLF，这里用 LF：保存校验（FormatCharGuard::hasDisallowedMultilineChar）
            // 只放行 LF，CR 会让整张主题呈现表单 422；`<li>` 之间的空白渲染结果相同。
            'play' => [
                // ：v10 `TplConfig.php:44-48`，只有 `'0'` 为关，出厂开
                'chatroom' => true,
                'height'   => '56.25',
                'notice'   => "<li><span class='mytip'>提醒</span>不要轻易相信视频中的广告，谨防上当受骗!</li>\n<li>如果无法播放请重新刷新页面，或者切换线路。</li>\n<li>视频载入速度跟网速有关，请耐心等待几秒钟。</li>",
            ],
            'show'     => ['filter' => 'a|b|c|d|e'],
            'playlink' => ['btn' => false],
            'nav'      => [
                'id'      => '',
                'customs' => [
                    ['enabled' => false, 'name' => '', 'link' => ''],
                    ['enabled' => false, 'name' => '', 'link' => ''],
                    ['enabled' => false, 'name' => '', 'link' => ''],
                    ['enabled' => false, 'name' => '', 'link' => ''],
                ],
            ],
            'allmenu' => [],
            'bnav'    => [],
            // deprecated：迁移期 fallback；真相源 type.extend.cover（F3/F4）
            'list_cover' => ['manga' => 'h', 'art' => 'h', 'vod' => [], 'live_default' => 'v'],
            'color'      => ['select' => '0', 'sbtn' => true, 'ms' => 'white', 'mbtn' => true],
            'gbook'      => ['title' => '留言'],
            'user'       => ['title' => '会员'],
            'seos'       => $seos,
            'ads'        => [
                'btn'    => 0,
                'all'    => ['btn' => false, 'content' => ''],
                'double' => ['btn' => false, 'w' => '52px', 'h' => '52px', 'content' => ''],
                // ：首页搜索框两侧图（kanju hero）。独立于全站浮层对联，未配置时前台回落 `double`
                'hero'     => ['btn' => false, 'w' => '160px', 'h' => '160px', 'content' => ''],
                'vod_w'    => ['btn' => false, 'content' => ''],
                'vod_r'    => ['btn' => false, 'content' => ''],
                'play'     => ['btn' => false, 'tbtn' => false, 'title' => '', 'link' => '', 'pic' => ''],
                'search_v' => ['btn' => false, 'tbtn' => false, 'title' => '', 'sub' => '', 'link' => '', 'pic' => ''],
                'art_w'    => ['btn' => false, 'content' => ''],
                'art_r'    => ['btn' => false, 'content' => ''],
                'artlist'  => ['btn' => false, 'tbtn' => false, 'title' => '', 'link' => '', 'pic' => ''],
            ],
            'cover_ratio' => self::COVER_RATIO_DEFAULTS,
            'badge'       => ['serial_btn' => true, 'cover_sub_btn' => true],
            'ad_slots'    => self::normalizeAdSlots([]),
            'homemenu'    => [],
            // ：v10 `mctheme.php` 无此键时默认模板的实际行为——显示、标题走语言包（空串）、6 条
            'live' => ['hbtn' => true, 'htitle' => '', 'hnum' => 6],
        ];
    }

    // ------------------------------------------------------------------
    // 校验/归一化：每个分组一个方法，命令式代码（设计 §3.7 已论证不套
    // ConfigService 声明式框架的理由）。
    // ------------------------------------------------------------------

    /**
     * @return mixed 归一化后的分组值
     */
    /**
     * 校验一个分组；失败时异常带上出错字段的点分路径（如 `ads.vod_w.content`，）。
     * 这个页面整页提交，只有一句「参数校验失败」时站长找不到是哪一项。路径由 `at()` 在异常穿出最内层时记下，
     * 不带列表下标（`bnav.name`）。`mergeDefaults()` 会吞掉异常继续下一组，所以每次进入都重置路径。
     */
    private function validateGroup(string $group, mixed $value): mixed
    {
        $this->fieldPath = [];

        return $this->at($group, fn () => $this->validateGroupValue($group, $value));
    }

    /**
     * 在字段路径上压入 `$key`（可含点）执行 `$fn`；异常第一次穿出（最内层）时把完整路径写进异常，外层原样放行。
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function at(string $key, callable $fn): mixed
    {
        $this->fieldPath[] = $key;
        try {
            return $fn();
        } catch (ApiException $exception) {
            throw $exception->field() === null ? $exception->withField(implode('.', $this->fieldPath)) : $exception;
        } finally {
            array_pop($this->fieldPath);
        }
    }

    private function validateGroupValue(string $group, mixed $value): mixed
    {
        return match ($group) {
            'logo'        => $this->validateFlatStrings($value, ['bpic', 'wpic', 'foot_bpic', 'foot_wpic', 'icon', 'webapp'], 255),
            'lazy'        => $this->assertStr($value, 255),
            'head'        => ['text' => $this->at('text', fn () => $this->assertMultilineStr($value['text'] ?? null, self::TEXT_COLUMN_CODE_MAX))],
            'foot'        => ['text' => $this->at('text', fn () => $this->assertMultilineStr($value['text'] ?? null, self::TEXT_COLUMN_CODE_MAX))],
            'contact'     => ['url' => $this->at('url', fn () => $this->assertUrl($value['url'] ?? null, 255))],
            'site_card'   => $this->validateFlatStrings($value, ['apk_android_url', 'apk_ios_url'], 255, true),
            'app_dl'      => $this->validateFlatStrings($value, ['applogo_light', 'applogo_dark', 'applogo', 'title', 'subtitle', 'btn'], 255),
            'type'        => $this->validateTypeHom($value),
            'vod'         => ['hnum' => $this->at('hnum', fn () => $this->assertInt($value['hnum'] ?? null, 0, 50))],
            'hotvod'      => $this->validateHotvod($value),
            'manga'       => $this->validateHtitleGroup($value),
            'art'         => $this->validateHtitleGroup($value),
            'topic'       => $this->validateTopic($value),
            'actor'       => $this->validateActor($value),
            'rank'        => $this->validateRank($value),
            'links'       => $this->validateLinks($value),
            'banner'      => $this->validateBanner($value),
            'play'        => $this->validateThemePlay($value),
            'show'        => ['filter' => $this->at('filter', fn () => $this->assertStr($value['filter'] ?? null, 100))],
            'playlink'    => ['btn' => $this->at('btn', fn () => $this->assertBool($value['btn'] ?? null))],
            'nav'         => $this->validateNav($value),
            'allmenu'     => $this->validateAllmenu($value),
            'bnav'        => $this->validateBnav($value),
            'list_cover'  => $this->validateListCover($value),
            'color'       => $this->validateColor($value),
            'gbook'       => ['title' => $this->at('title', fn () => $this->assertStr($value['title'] ?? null, 100))],
            'user'        => ['title' => $this->at('title', fn () => $this->assertStr($value['title'] ?? null, 100))],
            'seos'        => $this->validateSeos($value),
            'ads'         => $this->validateAds($value),
            'cover_ratio' => $this->validateCoverRatio($value),
            'badge'       => $this->validateBadge($value),
            'ad_slots'    => $this->validateAdSlots($value),
            'homemenu'    => $this->validateHomemenu($value),
            'live'        => $this->validateLive($value),
            default       => throw new ApiException(ErrorCode::ValidationFailed),
        };
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, string>
     */
    private function validateFlatStrings(mixed $value, array $keys, int $max, bool $asUrl = false): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $asUrl ? $this->at($key, fn () => $this->assertUrl($value[$key] ?? null, $max)) : $this->at($key, fn () => $this->assertStr($value[$key] ?? null, $max));
        }

        return $result;
    }

    /**
     * `validateTypeIconList()` 同时供 `type.hom`（带 `cover`）与
     * `hotvod.tabs`（不带 `cover`）复用，返回形状按 `$withCover` 运行时
     * 分支，phpstan 无法从字面量 `true` 静态收窄出更精确的 shape，这里
     * 如实标注宽松的返回类型（元素形状见 `validateTypeIconList()` 文档）。
     *
     * @return array{hom: array<int, array<string, mixed>>}
     */
    private function validateTypeHom(mixed $value): array
    {
        if (!is_array($value) || !array_key_exists('hom', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['hom' => $this->at('hom', fn () => $this->validateTypeIconList($value['hom'], true))];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validateTypeIconList(mixed $list, bool $withCover): array
    {
        if (!is_array($list) || !array_is_list($list) || count($list) > 20) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id    = $this->at('id', fn () => $this->assertInt($item['id'] ?? null, 1, PHP_INT_MAX));
            $entry = [
                'id' => $id,
                // ：v10 `theme[type][hom][n][name]`、`theme[hotvod][tabs][n][name]`，前台区块标题 / Tab 文字，空串时用分类名
                'name'   => $this->at('name', fn () => $this->assertStr($item['name'] ?? '', 50)),
                'icon_l' => $this->at('icon_l', fn () => $this->assertStr($item['icon_l'] ?? '', 255)),
                'icon_b' => $this->at('icon_b', fn () => $this->assertStr($item['icon_b'] ?? '', 255)),
            ];
            if ($withCover) {
                $entry['cover'] = $this->at('cover', fn () => $this->assertHomCover($item['cover'] ?? null));
            }
            $result[] = $entry;
        }


        return $result;
    }

    /**
     * @return array{btn: bool, title: string, tabs: array<int, array<string, mixed>>}
     */
    private function validateHotvod(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'btn'   => $this->at('btn', fn () => $this->assertBool($value['btn'] ?? null)),
            'title' => $this->at('title', fn () => $this->assertStr($value['title'] ?? null, 100)),
            'tabs'  => $this->at('tabs', fn () => $this->validateTypeIconList($value['tabs'] ?? null, false)),
        ];
    }

    /**
     * `manga`/`art` 两组字段形状完全相同（hbtn/htitle/hnum）。
     *
     * @return array{hbtn: bool, htitle: string, hnum: int}
     */
    private function validateHtitleGroup(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'hbtn'   => $this->at('hbtn', fn () => $this->assertBool($value['hbtn'] ?? null)),
            'htitle' => $this->at('htitle', fn () => $this->assertStr($value['htitle'] ?? null, 100)),
            'hnum'   => $this->at('hnum', fn () => $this->assertInt($value['hnum'] ?? null, 0, 50)),
        ];
    }

    /**
     * 首页直播区：`htitle` 空串时模板用语言包；`hnum` 只有 6、12 两档（v10 非 12 一律 6）。
     *
     * @return array{hbtn: bool, htitle: string, hnum: int}
     */
    private function validateLive(mixed $value): array
    {
        $group = $this->validateHtitleGroup($value);
        if (!in_array($group['hnum'], [6, 12], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $group;
    }

    /**
     * @return array{hbtn: bool, cells: array<int, array{id: int, title: string, sub: string}>}
     */
    private function validateTopic(mixed $value): array
    {
        if (!is_array($value) || !array_key_exists('cells', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cellsRaw = $value['cells'];
        if (!is_array($cellsRaw) || !array_is_list($cellsRaw) || count($cellsRaw) > 10) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cells = [];
        foreach ($cellsRaw as $cell) {
            if (!is_array($cell)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id      = $this->at('cells.id', fn () => $this->assertInt($cell['id'] ?? null, 1, PHP_INT_MAX));
            $cells[] = [
                'id'    => $id,
                'title' => $this->at('cells.title', fn () => $this->assertStr($cell['title'] ?? '', 100)),
                'sub'   => $this->at('cells.sub', fn () => $this->assertStr($cell['sub'] ?? '', 100)),
            ];
        }

        return ['hbtn' => $this->at('hbtn', fn () => $this->assertBool($value['hbtn'] ?? null)), 'cells' => $cells];
    }

    /**
     * @return array{hbtn: bool, id: string, htitle: string}
     */
    private function validateActor(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'hbtn' => $this->at('hbtn', fn () => $this->assertBool($value['hbtn'] ?? null)),
            // ：v10 后台「推荐明星 → 模块ID」填的是明星 ID（语言包 title38/39），首页按它取 actor/get_recommend?ids=
            'id'     => $this->at('id', fn () => $this->assertIdListString($value['id'] ?? null)),
            'htitle' => $this->at('htitle', fn () => $this->assertStr($value['htitle'] ?? null, 100)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRank(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'hbtn'   => $this->at('hbtn', fn () => $this->assertBool($value['hbtn'] ?? null)),
            'hby'    => $this->at('hby', fn () => $this->assertEnum($value['hby'] ?? null, ['all', 'day', 'week', 'month', 'year'])),
            'hid'    => $this->at('hid', fn () => $this->assertIdListString($value['hid'] ?? null, ['parent'])),
            'htitle' => $this->at('htitle', fn () => $this->assertStr($value['htitle'] ?? null, 100)),
            'btn'    => $this->at('btn', fn () => $this->assertBool($value['btn'] ?? null)),
            'title'  => $this->at('title', fn () => $this->assertStr($value['title'] ?? null, 100)),
            'num'    => $this->at('num', fn () => $this->assertInt($value['num'] ?? null, 1, 50)),
            'id'     => $this->at('id', fn () => $this->assertIdListString($value['id'] ?? null, ['parent'])),
        ];
    }

    /**
     * @return array{btn: bool, title: string, num: int}
     */
    private function validateLinks(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'btn'   => $this->at('btn', fn () => $this->assertBool($value['btn'] ?? null)),
            'title' => $this->at('title', fn () => $this->assertStr($value['title'] ?? null, 100)),
            'num'   => $this->at('num', fn () => $this->assertInt($value['num'] ?? null, 1, 100)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBanner(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'btn'      => $this->at('btn', fn () => $this->assertBool($value['btn'] ?? null)),
            'ms'       => $this->at('ms', fn () => $this->assertEnum($value['ms'] ?? null, ['small', 'big'])),
            'style_pc' => $this->at('style_pc', fn () => $this->assertStr($value['style_pc'] ?? null, 10)),
            'style_h5' => $this->at('style_h5', fn () => $this->assertStr($value['style_h5'] ?? null, 10)),
            'smbg'     => $this->at('smbg', fn () => $this->assertBool($value['smbg'] ?? null)),
            'bgstyle'  => $this->at('bgstyle', fn () => $this->assertStr($value['bgstyle'] ?? '', 100)),
        ];
    }

    /**
     * 对应 v10 theme.play（height/notice/chatroom），与 ConfigService::SCOPES['play'] 无关。
     *
     * @return array{height: string, notice: string, chatroom: bool}
     */
    private function validateThemePlay(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'height'   => $this->at('height', fn () => $this->assertStr($value['height'] ?? null, 20)),
            'notice'   => $this->at('notice', fn () => $this->assertMultilineStr($value['notice'] ?? null, self::CODE_MAX)),
            'chatroom' => $this->at('chatroom', fn () => $this->assertBool($value['chatroom'] ?? true)),
        ];
    }

    /**
     * @deprecated TASK-cover-F4：整站 cover_ratio UI 已退役；仍校验旧 PUT。禁止 cover_orient。
     * v10 `TplConfig.php:91-103`：缺省、空串、null 取出厂值，其余按 `(int)` 转换后钳到 1..999。数组等非标量 422（v10 会强转）。
     *
     * @return array{h_w: int, h_h: int, v_w: int, v_h: int}
     */
    private function validateCoverRatio(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys(self::COVER_RATIO_DEFAULTS) as $key) {
            if (array_key_exists($key, $value) && $value[$key] !== null && !is_int($value[$key]) && !is_string($value[$key])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return self::normalizeCoverRatio($value);
    }

    /**
     * v10 规则本体，迁移（`ThemeDisplayConfigStep`）共用。
     *
     * @param array<array-key, mixed> $value
     *
     * @return array{h_w: int, h_h: int, v_w: int, v_h: int}
     */
    public static function normalizeCoverRatio(array $value): array
    {
        $out = [];
        foreach (self::COVER_RATIO_DEFAULTS as $key => $default) {
            $raw = $value[$key] ?? $default;
            if ($raw === '' || !is_scalar($raw)) {
                $raw = $default;
            }
            $out[$key] = max(1, min(999, (int) $raw));
        }

        /** @var array{h_w: int, h_h: int, v_w: int, v_h: int} $out */
        return $out;
    }

    /**
     * v10 `TplConfig.php:124-128`：缺省为开。
     *
     * @return array{serial_btn: bool, cover_sub_btn: bool}
     */
    private function validateBadge(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'serial_btn'    => $this->at('serial_btn', fn () => $this->assertBool($value['serial_btn'] ?? true)),
            'cover_sub_btn' => $this->at('cover_sub_btn', fn () => $this->assertBool($value['cover_sub_btn'] ?? true)),
        ];
    }

    /**
     * 先按 v11 口径挡掉类型与长度不合法的输入（422），再走 v10 归一化 {@see normalizeAdSlots()}。
     *
     * @return array<string, array{ad_type_id: int|null, ad_data: list<array<string, string>>}>
     */
    private function validateAdSlots(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys(self::AD_SLOTS) as $slot) {
            if (!array_key_exists($slot, $value)) {
                continue;
            }
            $slotValue = $value[$slot];
            if (!is_array($slotValue)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $typeId = $slotValue['ad_type_id'] ?? null;
            if ($typeId !== null && $typeId !== '' && !(is_int($typeId) && $typeId > 0) && !(is_string($typeId) && preg_match('/^[1-9]\d{0,9}$/D', $typeId) === 1)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $rows = $slotValue['ad_data'] ?? [];
            if (!is_array($rows) || count($rows) > self::AD_MAX_ROWS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($rows as $rowKey => $row) {
                if (!is_array($row)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                foreach (self::AD_FIELDS as $field) {
                    $cell = $row[$field] ?? '';
                    if (is_int($cell)) {
                        continue;
                    }
                    if ($field === 'code') {
                        // 规范化后的换行写回，下面 normalizeAdSlots() 存的是它
                        $rows[$rowKey]['code'] = $this->at($slot . '.code', fn () => $this->assertMultilineStr($cell, self::CODE_MAX));
                    } else {
                        $this->at($slot . '.' . $field, fn () => $this->assertStr($cell, self::AD_FIELD_MAX));
                    }
                }
            }
            $value[$slot]['ad_data'] = $rows;
        }

        return self::normalizeAdSlots($value);
    }

    /**
     * v10 `TplConfig::normalizeAdSlots()`（`:333-386`）：固定五个位，其它键丢弃；每行 12 个字段 trim 成字符串，`order` 取整，
     * `active` 只有 `on` 为 `on`，`area` 固定为该位的值；`url/image/image_mobile/code/text/name/note` 全空的行丢弃。
     * `ad_type_id`：空串为 null，数字为 int（v10 原样存任意值；v11 只认这两种，迁移时其它值按 null）。迁移共用。
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<string, array{ad_type_id: int|null, ad_data: list<array<string, string>>}>
     */
    public static function normalizeAdSlots(array $value): array
    {
        $normalized = [];
        foreach (self::AD_SLOTS as $slot => [$typeId, $area]) {
            $normalized[$slot] = ['ad_type_id' => $typeId, 'ad_data' => []];
            $slotValue         = $value[$slot] ?? null;
            if (!is_array($slotValue) || !is_array($slotValue['ad_data'] ?? null) || $slotValue['ad_data'] === []) {
                continue;
            }
            if (array_key_exists('ad_type_id', $slotValue)) {
                $raw    = $slotValue['ad_type_id'];
                $typeId = (is_int($raw) || (is_string($raw) && ctype_digit($raw))) && (int) $raw > 0 ? (int) $raw : null;
            }
            $rows = [];
            foreach ($slotValue['ad_data'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = [];
                foreach (self::AD_FIELDS as $field) {
                    $cell = isset($row[$field]) && is_scalar($row[$field]) ? trim((string) $row[$field]) : '';
                    if ($field === 'order') {
                        $cell = (string) (int) $cell;
                    } elseif ($field === 'active') {
                        $cell = strtolower($cell) === 'on' ? 'on' : 'off';
                    }
                    $item[$field] = $cell;
                }
                $item['area'] = $area;

                $hasPayload = false;
                foreach (self::AD_PAYLOAD as $field) {
                    if ($item[$field] !== '' && $item[$field] !== '0') {
                        $hasPayload = true;

                        break;
                    }
                }
                if ($hasPayload) {
                    $rows[] = $item;
                }
            }
            $normalized[$slot] = ['ad_type_id' => $typeId, 'ad_data' => $rows];
        }

        return $normalized;
    }

    /**
     * v10 默认模板 `index_theme_vars.html:164-181` 读 `theme.homemenu[]`（分类 id、名称、图标），按配置顺序展示；
     * 语言包 `homemenu_tip`：最多 8 条。id 必须是存在的分类（同 `allmenu`）。
     *
     * @return list<array{id: int, name: string, icon: string}>
     */
    private function validateHomemenu(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::HOMEMENU_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id       = $this->at('id', fn () => $this->assertInt($item['id'] ?? null, 1, PHP_INT_MAX));
            $result[] = ['id' => $id, 'name' => $this->at('name', fn () => $this->assertStr($item['name'] ?? '', 50)), 'icon' => $this->at('icon', fn () => $this->assertStr($item['icon'] ?? '', 255))];
        }

        return $result;
    }

    /**
     * v10 `TplConfig::resolveLiveListCoverDefault()`（`:408-424`）：优先 `live_default`；兼容旧版 `live` 按分类配置取首个有效值；缺省竖版。迁移共用。
     *
     * @param array<array-key, mixed> $listCover
     */
    public static function resolveLiveDefault(array $listCover): string
    {
        if (isset($listCover['live_default'])) {
            return (string) $listCover['live_default'] === 'h' ? 'h' : 'v';
        }
        if (is_array($listCover['live'] ?? null)) {
            foreach ($listCover['live'] as $row) {
                $cover = is_array($row) && is_string($row['cover'] ?? null) ? $row['cover'] : '';
                if ($cover === 'h' || $cover === 'v') {
                    return $cover;
                }
            }
        }

        return 'v';
    }

    /**
     * @return array{id: string, customs: array<int, array{enabled: bool, name: string, link: string}>}
     */
    private function validateNav(mixed $value): array
    {
        if (!is_array($value) || !array_key_exists('customs', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $customsRaw = $value['customs'];
        if (!is_array($customsRaw) || !array_is_list($customsRaw) || count($customsRaw) !== 4) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $customs = [];
        foreach ($customsRaw as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $customs[] = [
                'enabled' => $this->at('customs.enabled', fn () => $this->assertBool($item['enabled'] ?? null)),
                'name'    => $this->at('customs.name', fn () => $this->assertStr($item['name'] ?? '', 50)),
                'link'    => $this->at('customs.link', fn () => $this->assertUrl($item['link'] ?? '', 255)),
            ];
        }

        return [
            'id'      => $this->at('id', fn () => $this->assertIdListString($value['id'] ?? null)),
            'customs' => $customs,
        ];
    }

    /**
     * @return array<int, array{id: int, icon: string}>
     */
    private function validateAllmenu(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 30) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id = $this->at('id', fn () => $this->assertInt($item['id'] ?? null, 1, PHP_INT_MAX));
            // ：v10 每项有 `name`（`theme.html` 的 `theme[allmenu][n][name]`，前台 `all_menu.html` 显示它），缺省为空串
            $result[] = ['id' => $id, 'name' => $this->at('name', fn () => $this->assertStr($item['name'] ?? '', 50)), 'icon' => $this->at('icon', fn () => $this->assertStr($item['icon'] ?? '', 255))];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validateBnav(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 10) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id       = $this->at('id', fn () => $this->assertInt($item['id'] ?? null, 1, PHP_INT_MAX));
            $result[] = [
                'id'             => $id,
                'name'           => $this->at('name', fn () => $this->assertStr($item['name'] ?? '', 50)),
                'link'           => $this->at('link', fn () => $this->assertUrl($item['link'] ?? '', 255)),
                'icon_light_nor' => $this->at('icon_light_nor', fn () => $this->assertStr($item['icon_light_nor'] ?? '', 255)),
                'icon_light_sel' => $this->at('icon_light_sel', fn () => $this->assertStr($item['icon_light_sel'] ?? '', 255)),
                'icon_dark_nor'  => $this->at('icon_dark_nor', fn () => $this->assertStr($item['icon_dark_nor'] ?? '', 255)),
                'icon_dark_sel'  => $this->at('icon_dark_sel', fn () => $this->assertStr($item['icon_dark_sel'] ?? '', 255)),
            ];
        }

        return $result;
    }

    /**
     * @deprecated 封面真相源已是 type.extend.cover / TypeCover；F4 Admin UI 已退役，本方法仍校验旧 PUT 兼容存储。
     *
     * @return array{manga: string, art: string, vod: array<int, array{id: int, cover: string}>, live_default: string}
     */
    private function validateListCover(mixed $value): array
    {
        if (!is_array($value) || !array_key_exists('vod', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $vodRaw = $value['vod'];
        if (!is_array($vodRaw) || !array_is_list($vodRaw) || count($vodRaw) > 30) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $vod = [];
        foreach ($vodRaw as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id    = $this->at('vod.id', fn () => $this->assertInt($item['id'] ?? null, 1, PHP_INT_MAX));
            $vod[] = ['id' => $id, 'cover' => $this->at('vod.cover', fn () => $this->assertEnum($item['cover'] ?? null, ['h', 'v']))];
        }

        return [
            'manga' => $this->at('manga', fn () => $this->assertEnum($value['manga'] ?? null, ['h', 'v'])),
            'art'   => $this->at('art', fn () => $this->assertEnum($value['art'] ?? null, ['h', 'v'])),
            'vod'   => $vod,
            // ：直播列表封面方向；旧客户端提交 v10 旧格式 `live`（按分类配置）时按 v10 取首个有效值，旧键不存
            'live_default' => array_key_exists('live_default', $value)
                ? $this->at('live_default', fn () => $this->assertEnum($value['live_default'], ['h', 'v']))
                : self::resolveLiveDefault($value),
        ];
    }

    /**
     * @return array{select: string, sbtn: bool, ms: string, mbtn: bool}
     */
    private function validateColor(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [
            'select' => $this->at('select', fn () => $this->assertColorSelect($value['select'] ?? null)),
            'sbtn'   => $this->at('sbtn', fn () => $this->assertBool($value['sbtn'] ?? null)),
            'ms'     => $this->at('ms', fn () => $this->assertColorMs($value['ms'] ?? null)),
            'mbtn'   => $this->at('mbtn', fn () => $this->assertBool($value['mbtn'] ?? null)),
        ];
    }

    /**
     * v10 theme.color.select；历史 boolean 存盘归一为默认主题 `0`。
     */
    private function assertColorSelect(mixed $value): string
    {
        if (is_bool($value)) {
            return '0';
        }
        $raw = (string) $value;
        if ($raw === '0') {
            return '0';
        }

        return $this->assertEnum($raw, ['green', 'blue', 'pink', 'red', 'gold']);
    }

    /** v10 ms=white|black；API 对外用 dark 表示 black。 */
    private function assertColorMs(mixed $value): string
    {
        if ($value === 'black') {
            return 'dark';
        }

        return $this->assertEnum($value, ['white', 'dark']);
    }

    /**
     * @return array<string, string>
     */
    private function validateSeos(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach (self::SEO_PAGE_KEYS as $page) {
            foreach (['name', 'key', 'des'] as $suffix) {
                $field          = "{$page}_{$suffix}";
                $result[$field] = $this->at($field, fn () => $this->assertStr($value[$field] ?? '', 300));
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAds(mixed $value): array
    {
        if (!is_array($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $btnContent = function (string $group) use ($value): array {
            $item = is_array($value[$group] ?? null) ? $value[$group] : throw new ApiException(ErrorCode::ValidationFailed);

            return [
                'btn'     => $this->at('btn', fn () => $this->assertBool($item['btn'] ?? null)),
                'content' => $this->at('content', fn () => $this->assertMultilineStr($item['content'] ?? '', self::CODE_MAX)),
            ] + $this->adPicLink($item);
        };

        $titleLinkPic = function (string $group, bool $withSub) use ($value): array {
            $item = is_array($value[$group] ?? null) ? $value[$group] : throw new ApiException(ErrorCode::ValidationFailed);

            $result = [
                'btn'   => $this->at('btn', fn () => $this->assertBool($item['btn'] ?? null)),
                'tbtn'  => $this->at('tbtn', fn () => $this->assertBool($item['tbtn'] ?? null)),
                'title' => $this->at('title', fn () => $this->assertStr($item['title'] ?? '', 100)),
                'link'  => $this->at('link', fn () => $this->assertUrl($item['link'] ?? '', 255)),
                'pic'   => $this->at('pic', fn () => $this->assertStr($item['pic'] ?? '', 255)),
            ];
            if (array_key_exists('pic_mobile', $item)) {
                $result['pic_mobile'] = $this->at('pic_mobile', fn () => $this->assertStr($item['pic_mobile'] ?? '', 255));
            }
            if ($withSub) {
                $result['sub'] = $this->at('sub', fn () => $this->assertStr($item['sub'] ?? '', 100));
            }

            return $result;
        };

        $double = is_array($value['double'] ?? null) ? $value['double'] : throw new ApiException(ErrorCode::ValidationFailed);

        $ads = [
            'btn'    => self::adsSwitch($value['btn'] ?? null) ?? throw new ApiException(ErrorCode::ValidationFailed),
            'all'    => $this->at('all', fn () => $btnContent('all')),
            'double' => [
                'btn'     => $this->at('double.btn', fn () => $this->assertBool($double['btn'] ?? null)),
                'w'       => $this->at('double.w', fn () => $this->assertStr($double['w'] ?? '', 20)),
                'h'       => $this->at('double.h', fn () => $this->assertStr($double['h'] ?? '', 20)),
                'content' => $this->at('double.content', fn () => $this->assertMultilineStr($double['content'] ?? '', self::CODE_MAX)),
            ] + $this->at('double', fn () => $this->adPicLink($double)) + $this->at('double', fn () => $this->adPicLinkSides($double)),
            'vod_w'    => $this->at('vod_w', fn () => $btnContent('vod_w')),
            'vod_r'    => $this->at('vod_r', fn () => $btnContent('vod_r')),
            'play'     => $this->at('play', fn () => $titleLinkPic('play', false)),
            'search_v' => $this->at('search_v', fn () => $titleLinkPic('search_v', true)),
            'art_w'    => $this->at('art_w', fn () => $btnContent('art_w')),
            'art_r'    => $this->at('art_r', fn () => $btnContent('art_r')),
            'artlist'  => $this->at('artlist', fn () => $titleLinkPic('artlist', false)),
        ];

        // ：`hero` 是后补的键，老客户端/老数据不带它。请求里没有 `hero` 时这里返回 null、
        // 不落库；若库里已经存过 hero，`update()` 的 `withPreservedKeys()` 会先回填，所以不会丢配置。
        $hero = $this->validateAdHero($value['hero'] ?? null);
        if ($hero !== null) {
            $ads['hero'] = $hero;
        }

        return $ads;
    }

    /**
     * 首页搜索框两侧广告位：形状同 `double`（代码位 + 左右各一对 PC/移动图 + 链接）。
     * 整个键都没提交时返回 `null`，调用方不落库，前台回落 `ads.double`。
     *
     * @return array<string, mixed>|null
     */
    private function validateAdHero(mixed $item): ?array
    {
        if ($item === null) {
            return null;
        }
        if (!is_array($item)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // ：老站点库里 `ads` 从来不带 `hero`（浅合并不会补默认值），后台面板只传用户动过的键，
        // 于是「只上传左图、还没拨开关」时请求体里没有 `btn`——缺省按 false（不启用）而不是 422，
        // 与 `double` 面板「先传图再打开关」的既有操作习惯一致；传了非布尔值仍然拒绝。
        return [
            'btn'     => $this->at('hero.btn', fn () => $this->assertBool($item['btn'] ?? false)),
            'w'       => $this->at('hero.w', fn () => $this->assertStr($item['w'] ?? '', 20)),
            'h'       => $this->at('hero.h', fn () => $this->assertStr($item['h'] ?? '', 20)),
            'content' => $this->at('hero.content', fn () => $this->assertMultilineStr($item['content'] ?? '', self::CODE_MAX)),
        ] + $this->at('hero', fn () => $this->adPicLink($item)) + $this->at('hero', fn () => $this->adPicLinkSides($item));
    }

    /**
     * 代码位的可选图片入口：运营可以直接贴 `content`，也可以只上传 `pic`/`pic_mobile` 并给 `link`（契约见 OpenAPI
     * `ThemeDisplayAdBtnContent`）。键都没提交（老客户端/老数据）时返回空数组，调用方 `+` 合并后
     * 响应形状与以前完全一致。`pic_mobile` 为  移动端图。
     *
     * @param array<string, mixed> $item
     *
     * @return array{pic?: string, pic_mobile?: string, link?: string}
     */
    private function adPicLink(array $item): array
    {
        $result = [];
        if (array_key_exists('pic', $item)) {
            $result['pic'] = $this->at('pic', fn () => $this->assertStr($item['pic'] ?? '', 255));
        }
        if (array_key_exists('pic_mobile', $item)) {
            $result['pic_mobile'] = $this->at('pic_mobile', fn () => $this->assertStr($item['pic_mobile'] ?? '', 255));
        }
        if (array_key_exists('link', $item)) {
            $result['link'] = $this->at('link', fn () => $this->assertUrl($item['link'] ?? '', 255));
        }

        return $result;
    }

    /**
     * 对联广告的左右图片（可选）：左右各 PC/移动端一对。键都没提交时返回空数组，
     * 响应形状与加这个功能之前完全一致；提交了才出现在 `ads.double` 里。
     *
     * @param array<string, mixed> $item
     *
     * @return array{pic_left?: string, pic_left_mobile?: string, link_left?: string, pic_right?: string, pic_right_mobile?: string, link_right?: string}
     */
    private function adPicLinkSides(array $item): array
    {
        $result = [];
        foreach (['pic_left', 'pic_left_mobile', 'pic_right', 'pic_right_mobile'] as $key) {
            if (array_key_exists($key, $item)) {
                $result[$key] = $this->at($key, fn () => $this->assertStr($item[$key] ?? '', 255));
            }
        }
        foreach (['link_left', 'link_right'] as $key) {
            if (array_key_exists($key, $item)) {
                $result[$key] = $this->at($key, fn () => $this->assertUrl($item[$key] ?? '', 255));
            }
        }

        return $result;
    }

    /**
     * 全站广告开关 `ads.btn`：v10 三态 `0` 关闭、`1` 开启、`2` VIP 会员隐藏（`TplConfig` 表单 `word16-18`）。
     * 旧客户端与本 issue 之前存进库里的布尔照 `true→1`、`false→0` 换算；其它取值返回 null 由调用方拒绝。
     */
    private static function adsSwitch(mixed $value): ?int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return is_int($value) && $value >= 0 && $value <= 2 ? $value : null;
    }

    // ------------------------------------------------------------------
    // 通用叶子字段校验
    // ------------------------------------------------------------------

    private function assertStr(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > $max || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 允许换行的文本字段（广告代码/播放须知等天然多行内容）。返回规范化后的值，调用方存它。
     *
     * ：先把 `\r\n`、`\r` 规范化成 `\n` 再校验。v10 后台这些字段都是 textarea，Windows 浏览器提交即 CRLF，
     * 迁移来的数据原样带着；字符白名单（`FormatCharGuard`）本身不放宽，`\r` 不会存进库。
     */
    private function assertMultilineStr(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        // ：这些字段都是 v10 textarea，站长在这里贴第三方 HTML/JS——放行 Tab，剔除复制带进来的零宽字符，
        // 其余控制字符与双向覆盖字符照旧拒绝（FormatCharGuard::hasDisallowedCodeChar()）
        $value = FormatCharGuard::stripCodeInvisibles($value);
        if (mb_strlen($value) > $max || FormatCharGuard::hasDisallowedCodeChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /** 空串｜https?:// 绝对地址｜单个 `/` 开头的站内相对路径，同 ConfigService::URL_OR_EMPTY。 */
    private function assertUrl(mixed $value, int $max): string
    {
        $str = $this->assertStr($value, $max);
        if (preg_match('/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D', $str) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $str;
    }

    private function assertBool(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertInt(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 首页模块封面方向（v10 `theme.type.hom[].cover`，出厂 `'v'`）。
     * F4：Admin UI 已退役本字段；API 仍接受旧值。缺省/空串/非字符串回落竖版；非法字面量仍 422。
     * 不写 cover_orient。
     */
    private function assertHomCover(mixed $value): string
    {
        if ($value === null || $value === '' || !is_string($value)) {
            $value = 'v';
        }
        if (!in_array($value, ['h', 'v'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed, (string) lang('theme_display.hom_cover_invalid'));
        }

        return $value;
    }

    /**
     * @param array<int, string> $options
     */
    private function assertEnum(mixed $value, array $options): string
    {
        if (!is_string($value) || !in_array($value, $options, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 逗号分隔的正整数 id 列表（分类、明星），或空串，或 `$sentinels` 里的字面量哨兵值
     * （如 `rank.hid`/`rank.id` 的 `'parent'`，见设计文档 §1.8）。只校验格式，不查 id 是否存在。
     *
     * @param array<int, string> $sentinels
     */
    private function assertIdListString(mixed $value, array $sentinels = []): string
    {
        $str = $this->assertStr($value, 255);
        if ($str === '' || in_array($str, $sentinels, true)) {
            return $str;
        }

        foreach (explode(',', $str) as $part) {
            if (!preg_match('/^\d+$/', $part)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return $str;
    }
}
