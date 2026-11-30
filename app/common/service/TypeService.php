<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Type;
use app\common\model\TypeI18n;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use app\common\util\Pinyin;
use app\common\util\TypeCover;
use app\common\util\TypeLayout;
use think\facade\Config;
use think\facade\Db;
use think\facade\Lang;

/**
 * 分类业务逻辑（分类切片计划）：树形构建、内容计数、校验、删除限制、批量、缓存失效。
 * Controller 只做入参校验 → 调用本类 → ApiResponse；Model 只管持久化。
 */
final class TypeService
{
    /**
     * mid → 内容表名。只有这几个模块的内容表带 `type_id`/`type_id_1` 列
     * （计划「实施修订」第 2 条核实：`topic`(3)、`role`(9) 没有 `type_id` 列，
     * 不参与计数、也不会阻断删除）。
     *
     * @var array<int, string>
     */
    private const CONTENT_TABLES = [
        1  => 'vod',
        2  => 'art',
        8  => 'actor',
        11 => 'website',
        12 => 'manga',
    ];

    /**
     * `type.mid` 允许值集合（v10 `mac_get_mid_code()`：1=vod 2=art 3=topic 8=actor
     * 9=role 11=website 12=manga）。
     *
     * @var array<int, int>
     */
    private const ALLOWED_MID = [1, 2, 3, 8, 9, 11, 12];

    /** @var array<int, string> */
    private const WRITABLE_FIELDS = [
        'sort', 'status', 'tpl', 'tpl_list', 'tpl_detail', 'tpl_play', 'tpl_down',
        'seo_key', 'seo_des', 'seo_title', 'logo', 'pic', 'jump_url',
    ];

    /**
     * 公开读路径（/api/types、web 分类页）的缓存 TTL（秒）。独立审核第一轮
     * P2.4：真正的失效靠 `CacheKey::bumpDomain('type')`（版本号进 key，写后
     * 马上读会换到新 key），这个 TTL 只是给缓存加个兜底上限，不是失效手段。
     *
     * 独立审核第二轮 P3.5：读写这里的缓存一律显式 `Cache::store('redis')`，
     * 跟 `app\common\util\CacheKey` 内部用的是同一个具名 store，不依赖
     * `config('cache.default')` 恰好也是 redis（虽然目前确实是，见
     * config/cache.php）——避免以后默认 store 改了，这里悄悄换到别的驱动。
     */
    private const CACHE_TTL = 300;

    /** `extend` 三级回退里，art（mid=2）分类开放的 key 集合。 */
    private const ART_EXTEND_KEYS = ['class'];

    /**
     * `extend` 三级回退里，除 art 外所有 mid 开放的 key 集合（阶段 1「配置入库」
     * 计划「实施修订」第 5 条，独立审核第一轮 P3-9 按 v10
     * `application/admin/controller/Type.php::extend()` 源码更正：v10 那段代码
     * 只有两个分支——`mid==2`（art）用 `art_extend_class`，其余*所有* mid
     * （含 topic/actor/role/website/manga）不加区分地统统套用
     * `vod_extend_{class,state,version,area,lang,year}` 六项，并不是只有
     * `mid=1` 才有这六个 key、其它 mid 一律空）。
     */
    private const VOD_LIKE_EXTEND_KEYS = ['area', 'lang', 'year', 'class', 'state', 'version'];

    /**
     * art（mid=2）分支的 key → 选项字典键。
     *
     * @var array<string, string>
     */
    private const ART_EXTEND_OPTION_KEY = ['class' => 'art_class'];

    /**
     * 除 art 外所有 mid 共用的 key → 选项字典键（同上，v10 源码不区分 mid）。
     *
     * @var array<string, string>
     */
    private const VOD_LIKE_EXTEND_OPTION_KEY = [
        'area'    => 'vod_area',
        'lang'    => 'vod_lang',
        'year'    => 'vod_year',
        'class'   => 'vod_class',
        'state'   => 'vod_state',
        'version' => 'vod_version',
    ];

    /**
     * 分类页内容列表（{@see contentList()}）支持的 mid 集合——`CONTENT_TABLES`
     * 的 5 个键（`topic`(3)/`role`(9) 没有 `type_id` 列，不参与）。
     *
     * @var array<int, int>
     */
    private const CONTENT_LIST_MIDS = [1, 2, 8, 11, 12];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly OptionsService $optionsService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly VodPublicService $vodPublicService,
        private readonly ArtPublicService $artPublicService,
        private readonly MangaPublicService $mangaPublicService,
        private readonly ActorPublicService $actorPublicService,
        private readonly WebsitePublicService $websitePublicService,
        private readonly PopedomFilterService $popedomFilter,
        private readonly MeiliSyncService $meiliSyncService,
    ) {
    }

    public static function isContentListMid(int $mid): bool
    {
        return in_array($mid, self::CONTENT_LIST_MIDS, true);
    }

    /**
     * 分类页内容列表（阶段 19「前台内容列表页」计划任务包 19T，对齐总表
     * P1-2「`type/:en` 分类页渲染真正的内容列表」）：按 `mid` 分发到既有
     * `*PublicService::list()`，不新写一套查询。`type_id` 固定为
     * `$typeId`（覆盖 `$query` 里的同名键，防止跨分类查询——地址栏是唯一
     * 权威，不能靠查询串越权浏览其它分类），其余筛选/排序/分页参数原样
     * 透传，逐个 v10 字段名与本类既有服务保持一致（`area`/`year`/`letter`/
     * `order`/`page`/`per_page` 等，见各 `*PublicService` 类文档）。
     *
     * `mid` 不在 {@see self::CONTENT_LIST_MIDS} 内（`topic`(3)/`role`(9)）
     * 时返回 `null`——v10、v11 均没有"按分类浏览专题/角色"这回事
     * （`CONTENT_TABLES` 类文档已核实这两个 mid 没有 `type_id` 列），
     * 调用方据此不渲染内容列表区块，不是错误。
     *
     * @param array<string, mixed> $query 已校验过形状（调用方先用对应
     *        `*PublicListValidate` 校验）的筛选参数，不含 `type_id`
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null
     *
     * @throws ApiException validation_failed（未知筛选键）/ forbidden
     *         （vod/art/manga 分类要求的会员组权限当前身份不满足，见
     *         `UserAccessService::isAllowed()`）
     */
    public function contentList(int $typeId, int $mid, array $query, string $lang, string $identity): ?array
    {
        $query = array_merge($query, ['type_id' => $typeId]);

        return match ($mid) {
            1       => $this->vodPublicService->list($query, $lang, $identity),
            2       => $this->artPublicService->list($query, $lang, $identity),
            12      => $this->mangaPublicService->list($query, $lang, $identity),
            8       => $this->actorPublicService->list($query, $lang),
            11      => $this->websitePublicService->list($query, $lang),
            default => null,
        };
    }

    /**
     * 分类生效 extend：子分类某 key 非空数组直接用；否则取父分类同一 key
     * （顶级分类没有父级，直接跳过这一级）；仍为空取选项字典（阶段 1
     * 「配置入库」计划「实施修订」第 5 条，复刻 v10 `admin/Type::extend()`）。
     *
     * @return array{mid: int, extend: array<string, string|array<int, string>>|\stdClass, fallback?: bool}
     */
    public function effectiveExtend(int $id, string $lang = ''): array
    {
        if ($lang !== '' && !in_array($lang, $this->adminSupportedLangs(), true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $type              = $this->findOrFail($id);
        $mid               = (int) $type->mid;
        $translatedRequest = $lang !== '' && $lang !== $this->defaultLang();
        if ($translatedRequest) {
            $translation = TypeI18n::forType($id)[$lang]['extend'] ?? [];
            if (is_array($translation) && $translation !== []) {
                return ['mid' => $mid, 'extend' => $translation, 'fallback' => false];
            }
        }

        $isArt = $mid === 2;
        $keys  = $isArt ? self::ART_EXTEND_KEYS : self::VOD_LIKE_EXTEND_KEYS;

        /** @var array<string, mixed> $ownExtend */
        $ownExtend = (array) $type->extend;

        $parentExtend = [];
        if ((int) $type->pid !== 0) {
            /** @var Type|null $parent */
            $parent = Type::find((int) $type->pid);
            if ($parent instanceof Type) {
                /** @var array<string, mixed> $parentExtend */
                $parentExtend = (array) $parent->extend;
            }
        }

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->resolveExtendValue($isArt, $key, $ownExtend, $parentExtend);
        }

        return ['mid' => $mid, 'extend' => $result] + ($translatedRequest ? ['fallback' => true] : []);
    }

    /**
     * @param array<string, mixed> $ownExtend
     * @param array<string, mixed> $parentExtend
     *
     * @return array<int, string>
     */
    private function resolveExtendValue(bool $isArt, string $key, array $ownExtend, array $parentExtend): array
    {
        $own = self::extendValueList($ownExtend[$key] ?? []);
        if ($own !== []) {
            return $own;
        }

        $parent = self::extendValueList($parentExtend[$key] ?? []);
        if ($parent !== []) {
            return $parent;
        }

        $optionKey = $isArt
            ? (self::ART_EXTEND_OPTION_KEY[$key] ?? null)
            : (self::VOD_LIKE_EXTEND_OPTION_KEY[$key] ?? null);

        return $optionKey !== null ? $this->optionsService->get($optionKey) : [];
    }

    /**
     * `extend` 单项的取值清单。v10 `type_extend` 每项是英文逗号分隔串（迁移原样搬进来，后台编辑页也按串提交），
     * v10 前台按 `explode(',')` 用（`V10TagListService::extend()` 同口径）；也接受串数组。
     *
     * @return list<string>
     */
    private static function extendValueList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $value), static fn (string $v): bool => $v !== ''));
    }

    /**
     * 树形列表（顶级 + 一级子分类），含每类内容计数 cc。
     *
     * @return array<int, array<string, mixed>>
     */
    public function tree(?int $mid): array
    {
        if ($mid !== null && !in_array($mid, self::ALLOWED_MID, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rows              = Type::order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        [$direct, $rollup] = $this->countsByType();

        $childrenByParent = [];
        $topLevel         = [];

        foreach ($rows as $row) {
            if ((int) $row['pid'] === 0) {
                $topLevel[] = $row;
            } else {
                $childrenByParent[(int) $row['pid']][] = $row;
            }
        }

        $result = [];

        foreach ($topLevel as $row) {
            if ($mid !== null && (int) $row['mid'] !== $mid) {
                continue;
            }

            $children = [];
            $topId    = (int) $row['id'];

            foreach ($childrenByParent[$topId] ?? [] as $child) {
                $children[] = $this->formatDetail($child) + ['cc' => $direct[(int) $child['id']] ?? 0];
            }

            $topCc    = ($direct[$topId] ?? 0)    + ($rollup[$topId] ?? 0);
            $result[] = $this->formatDetail($row) + ['cc' => $topCc, 'children' => $children];
        }

        return $result;
    }

    /**
     * 分类详情：基础字段 + 9 语言译文 + 同 mid 顶级分类候选（供选父级用）。
     *
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $type = $this->findOrFail($id);

        $existing = TypeI18n::forType($id);
        $i18n     = [];

        // 独立审核第一轮 P2-5：`detail()` 是后台编辑页用的，要展示全部 9 语言的
        // 译文录入格（哪怕某种语言当前没有对外启用），不能用 `allowedLangs()`
        // （web/api 前台的动态"已启用语言"）过滤掉——那会导致站长在后台把某个
        // 语言从 `lang.enabled` 移除后，编辑页直接看不到、也改不了那个语言原本
        // 已经录好的译文（计划「实施修订」第 3 条「admin 不受影响」）。
        foreach ($this->adminSupportedLangs() as $lang) {
            $row = $existing[$lang] ?? null;

            $i18n[$lang] = [
                'name'       => $row['name']      ?? '',
                'seo_key'    => $row['seo_key']   ?? '',
                'seo_des'    => $row['seo_des']   ?? '',
                'seo_title'  => $row['seo_title'] ?? '',
                'extend'     => $this->toStorableExtend($row['extend'] ?? []),
                'status'     => (int) ($row['status'] ?? 0),
                'source'     => $row['source'] ?? 'manual',
                'translated' => $row !== null,
            ];
        }

        $parentOptions = Type::where('pid', 0)
            ->where('mid', (int) $type->mid)
            ->where('id', '<>', $id)
            ->order('sort', 'asc')
            ->field(['id', 'name', 'en'])
            ->select()
            ->toArray();

        return $this->formatDetail($type->toArray()) + [
            'i18n'           => $i18n,
            'parent_options' => $parentOptions,
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data, bool $enAsGenerated = false): array
    {
        $mid = (int) $data['mid'];
        $pid = (int) ($data['pid'] ?? 0);

        $this->assertParentValid($pid, $mid, null);

        $en = $this->resolveEn($data, $enAsGenerated);
        $this->assertEnAvailable($en, null);

        $attributes = $this->buildAttributes($data, $en, $mid, $pid);
        $type       = Type::createRow($attributes);

        $this->cacheKey->bumpDomain('type');
        $this->pageCacheInvalidator->invalidateType((int) $type->id);

        // Type::createRow() 内部已经按 id find() 读回一条干净的模型（独立审核
        // 第一轮 P2.12），这里不需要再多查一次。
        return $this->formatDetail($type->toArray());
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $type = $this->findOrFail($id);
        // ：状态或父分类变化都会改变「生效禁用分类」集合，内容侧缓存要失效，见 invalidateStatusChange()。
        $oldStatus = (int) $type->status;
        $oldPid    = (int) $type->pid;

        $mid = (int) $data['mid'];
        // pid 更新时必填（独立审核第一轮 P3.17，由 TypeUpdateValidate 保证存在）。
        $pid = (int) $data['pid'];

        // 独立审核第一轮 P2.11：该分类已有子分类时，不允许改它自己的 mid——
        // 子分类的 mid 在创建时就必须跟父级一致（assertParentValid 规则 4），
        // 事后改父级 mid 会让已有子分类的 mid 变成不一致，且 pid=0 时
        // assertParentValid() 直接短路返回，覆盖不到这个场景，单独查一次。
        if ((int) $type->mid !== $mid && Type::where('pid', $id)->count() > 0) {
            throw new ApiException(ErrorCode::TypeParentInvalid);
        }

        $this->assertParentValid($pid, $mid, $id);

        $en = $this->resolveEn($data);
        $this->assertEnAvailable($en, $id);

        foreach ($this->buildAttributes($data, $en, $mid, $pid, true) as $field => $value) {
            $type->$field = $value;
        }
        $type->save();

        $this->cacheKey->bumpDomain('type');
        // ：分类模板名（tpl/tpl_detail/…）可能变了，详情页缓存也要一并失效。
        $this->pageCacheInvalidator->invalidateTypeTemplates($id, $mid);
        if ((int) $type->status !== $oldStatus || (int) $type->pid !== $oldPid) {
            $this->invalidateStatusChange([$id]);
        }

        return $this->formatDetail($type->toArray());
    }

    /**
     * `type.en` 列宽（`varchar(60)`，见
     * `20260910000003_create_taxonomy_tables.php`）。
     */
    private const EN_MAX_LENGTH = 60;

    /**
     * `en` 留空时用拼音兜底；手填值
     * 统一转小写（独立审核第一轮 P2.10：`TypeValidate` 的正则大小写不敏感，落库前在这里
     * 规范化），自动生成值保留 v10 的大小写；
     * 拼音结果也可能是空串（例如 name 是纯符号 `!!!`，Pinyin::get() 把非字母数字都
     * 丢掉后什么都不剩），此时没有可用的 URL 别名，直接当校验失败处理，不能悄悄落一个
     * 空 `en`（v10 不拒绝空别名，v11 路由必须有别名，属架构强制的偏离）。
     *
     * 第三轮独立审核 P1-1：之前调用 `Pinyin::slug()`（现为 `get()`）没传长度上限——20 个
     * 汉字/16 个韩文这类长分类名转写后远超 `en` 列宽，`$type->save()` 时
     * MySQL 直接抛 `1406 Data too long`（未捕获异常，500）。补上
     * `self::EN_MAX_LENGTH`。`Pinyin::get()` 超过这个长度时按字符直接截断，
     * 不在拼音边界处理。
     *
     * `$enAsGenerated`：调用方传入的 `en` 本身就是自动生成值（采集分类同步按 v10
     * `ResourceHub.php:474` 用 `Pinyin::get()` 生成），保留 v10 的大小写，不按手填值转小写。
     *
     * @param array<string, mixed> $data
     */
    private function resolveEn(array $data, bool $enAsGenerated = false): string
    {
        $en = trim((string) ($data['en'] ?? ''));
        if (!$enAsGenerated) {
            $en = strtolower($en);
        }
        if ($en === '') {
            // ：自动生成照 v10 `Pinyin::get(type_name)`（无分隔拼音，`动作片` 得
            // `dongzuopian`）。生成值保留 v10 的大小写（`NBA篮球` 得 `NBAlanqiu`）；`type.en`
            // 列 collation 大小写不敏感，判重与按别名查询不受影响。手填值仍统一小写（上面）。
            $en = Pinyin::get((string) $data['name'], self::EN_MAX_LENGTH);
        }

        if ($en === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $en;
    }

    /**
     * `en` 全局唯一（独立审核第一轮 P2.10）。`$selfId` 非空时更新排除自身。
     * `type` 表 collation 是 `utf8mb4_0900_ai_ci`（大小写不敏感），MySQL 层
     * 本身就会把 `ABC`/`abc` 当同一个值处理，这里的 `where('en', $en)` 天然
     * 覆盖大小写重复；`$en` 在 resolveEn() 里已经统一转小写，判重前不需要
     * 再额外处理大小写。
     */
    private function assertEnAvailable(string $en, ?int $selfId): void
    {
        $query = Type::where('en', $en);
        if ($selfId !== null) {
            $query->where('id', '<>', $selfId);
        }

        if ($query->find() !== null) {
            throw new ApiException(ErrorCode::TypeEnDuplicate);
        }
    }

    /**
     * 独立审核第一轮 P3.18：删除前置检查（存在性/子分类/内容占用）原来在事务
     * 外面查，事务里只做真正的删除——检查和删除之间有窗口期，并发请求可能在
     * 这个窗口插入子分类或内容行，删除照样通过，形成竞态。现在整段挪进同一个
     * 事务，用 `lock(true)`（`SELECT ... FOR UPDATE`）锁住待删的行，检查和删除
     * 在同一个事务里对同一批行生效，杜绝这个窗口。
     *
     *  照 v10 `common/model/Type.php:310-333` `delData()`：只按 `type_id|type_id_1 = 分类` 检查内容，
     * **不检查子分类**——没有内容的父分类可以删（父子同批也可以）。子分类的内容 `type_id_1` 就是父分类，所以子分类有内容时
     * 父分类同样「有内容」被拒绝。被删分类留下的子分类 `pid` 置 0 提为一级、其内容 `type_id_1` 置 0（v10 留下指向不存在父分类的
     * 孤儿，偏离类别 3）。
     *
     * @param array<int, mixed> $ids
     */
    public function delete(array $ids): void
    {
        $ids = $this->normalizeIds($ids);

        Db::transaction(function () use ($ids): void {
            $rows = Type::whereIn('id', $ids)->lock(true)->select()->toArray();

            if (count($rows) !== count($ids)) {
                throw new ApiException(ErrorCode::NotFound);
            }

            foreach ($rows as $row) {
                $typeId = (int) $row['id'];

                $table = self::CONTENT_TABLES[(int) $row['mid']] ?? null;
                if ($table !== null) {
                    $cc = Db::name($table)
                        ->where('type_id', $typeId)
                        ->whereOr('type_id_1', $typeId)
                        ->count();

                    if ($cc > 0) {
                        throw new ApiException(ErrorCode::TypeHasContent);
                    }
                }
            }

            // 留下的子分类提为一级（不在本次删除集合里的）；其内容的 `type_id_1` 随之为 0（= 新的 pid）。
            $orphans = Type::whereIn('pid', $ids)->whereNotIn('id', $ids)->lock(true)->select()->toArray();
            foreach ($orphans as $orphan) {
                $table = self::CONTENT_TABLES[(int) $orphan['mid']] ?? null;
                if ($table !== null) {
                    Db::name($table)->where('type_id', (int) $orphan['id'])->update(['type_id_1' => 0]);
                }
            }
            if ($orphans !== []) {
                Type::whereIn('id', array_column($orphans, 'id'))->update(['pid' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
            }

            Type::whereIn('id', $ids)->delete();
            TypeI18n::deleteForTypes($ids);
        });

        $this->cacheKey->bumpDomain('type');
        foreach ($ids as $id) {
            $this->pageCacheInvalidator->invalidateType($id);
        }
    }

    /**
     * 批量修改多行多字段：id/name/sort/en/tpl/tpl_list/tpl_detail。
     * 任意一行不存在即整体拒绝（先查存在性，事务内更新）。
     *
     * 独立审核第二轮 P2.2：原实现自己拼了一套简化版的 en 处理（只做小写化 +
     * 拼音兜底），既没有校验唯一性，也没有拦"拼音结果为空"，跟
     * create()/update() 走的 resolveEn()/assertEnAvailable() 是两套逻辑，容易
     * 漂移——探针发现改成他人已用的 en、或同一批两行改成同一个 en 都能悄悄
     * 成功。改成逐行直接复用这两个方法：在同一个事务里按顺序逐行"先查重
     * 再写入"，本行写入后如果后面某一行也把 en 改成跟它一样，assertEnAvailable()
     * 会查到刚写进去的这行（同一个事务里，未提交的写入对本连接后续查询可见），
     * 天然覆盖"同批互相查重"，不需要额外做一次批内去重扫描。
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function batchUpdate(array $items): int
    {
        $ids = array_map(static fn (array $item): int => (int) $item['id'], $items);
        $ids = array_values(array_unique($ids));

        $existing = Type::whereIn('id', $ids)->column('id');
        if (count($existing) !== count($ids)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        Db::transaction(function () use ($items): void {
            foreach ($items as $item) {
                $id = (int) $item['id'];
                // ，v10 `admin/controller/Type.php:208-210`：名称留空存「未知」（当前后台语言），en 留空时按它生成拼音。
                if (trim((string) ($item['name'] ?? '')) === '') {
                    $item['name'] = (string) Lang::get('type.unknown_name');
                }
                $en = $this->resolveEn($item);
                $this->assertEnAvailable($en, $id);

                $data = [
                    'name' => (string) $item['name'],
                    'en'   => $en,
                    // 独立审核第一轮 P3.15：走 Type::where(...)->update() 这条静态
                    // 查询构造器路径不会触发 Model 的自动时间戳（那只在实例
                    // save() 里生效），要更新 updated_at 得自己写。
                    'updated_at' => date('Y-m-d H:i:s'),
                ];

                foreach (['sort', 'tpl', 'tpl_list', 'tpl_detail'] as $field) {
                    if (array_key_exists($field, $item)) {
                        $data[$field] = $item[$field];
                    }
                }

                Type::where('id', $id)->update($data);
            }
        });

        $this->cacheKey->bumpDomain('type');
        // ：批量改模板名后，分类页与该分类下详情页缓存都要失效（此前批量更新完全不失效页面缓存）。
        /** @var array<int, int> $mids */
        $mids = Type::whereIn('id', $ids)->column('mid', 'id');
        foreach ($ids as $id) {
            $this->pageCacheInvalidator->invalidateTypeTemplates($id, (int) ($mids[$id] ?? 0));
        }

        return count($items);
    }

    /**
     * 转移内容：源分类下 `type_id` 或 `type_id_1` 命中的内容
     * （父分类连同其子分类下的内容）一次改成 `type_id = 目标`、`type_id_1 = 目标的 pid`，没有条数上限（v10 同）。不改内容的
     * `updated_at`（v10 不动 `*_time`）。
     *
     * v10 只认 Vod/Art 两张表（`type_mid == 1 ? Vod : Art`，漫画/演员/网址分类会改到文章表，v10 bug）；这里按分类 mid
     * 取对应内容表，源与目标 mid 必须相同（否则 422），目标不能在源里（422）。
     *
     * @param array<int, mixed> $ids 源分类
     *
     * @return int 转移的内容条数
     */
    public function moveContent(array $ids, int $target): int
    {
        $ids = $this->normalizeIds($ids);
        if (in_array($target, $ids, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $targetRow = Type::find($target);
        $sources   = Type::whereIn('id', $ids)->column('mid', 'id');
        if (!$targetRow instanceof Type || count($sources) !== count($ids)) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $mid   = (int) $targetRow->mid;
        $table = self::CONTENT_TABLES[$mid] ?? null;
        foreach ($sources as $sourceMid) {
            if ((int) $sourceMid !== $mid) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if ($table === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $scope = static function (\think\db\Query $query) use ($ids): void {
            $query->whereIn('type_id', $ids)->whereOr('type_id_1', 'in', $ids);
        };
        $movedIds = Db::transaction(static function () use ($table, $scope, $target, $targetRow): array {
            /** @var array<int, int> $rowIds */
            $rowIds = array_map('intval', Db::name($table)->where($scope)->lock(true)->column('id'));
            if ($rowIds !== []) {
                Db::name($table)->where($scope)->update(['type_id' => $target, 'type_id_1' => (int) $targetRow->pid]);
            }

            return $rowIds;
        });

        $this->cacheKey->bumpDomain('type');
        $this->cacheKey->bumpDomain($table);
        foreach ([...$ids, $target] as $typeId) {
            $this->pageCacheInvalidator->invalidateTypeTemplates($typeId, $mid);
        }
        $this->meiliSyncService->syncMany($mid, $movedIds);

        return count($movedIds);
    }

    /**
     * @param array<int, mixed> $ids
     */
    public function batchStatus(array $ids, int $status): int
    {
        $ids = $this->normalizeIds($ids);

        $existing = Type::whereIn('id', $ids)->column('id');
        if (count($existing) !== count($ids)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // 独立审核第一轮 P3.15：同 batchUpdate()，静态 update() 不走 Model 自动
        // 时间戳，手动写 updated_at。
        Type::whereIn('id', $ids)->update(['status' => $status, 'updated_at' => date('Y-m-d H:i:s')]);

        $this->cacheKey->bumpDomain('type');
        $this->invalidateStatusChange($ids);

        return count($ids);
    }

    /**
     * 分类启用/禁用后：禁用分类下的内容前台不可见（`TypeVisibilityService`），已缓存的内容详情、列表、
     * 搜索结果与页面要立即失效，不等 TTL。受影响分类 = 本身 + 子分类（父分类禁用时子分类内容一并隐藏）。
     *
     * @param array<int, int> $ids
     */
    private function invalidateStatusChange(array $ids): void
    {
        /** @var array<int, int> $childIds */
        $childIds = array_map('intval', Type::whereIn('pid', $ids)->column('id'));
        $affected = array_values(array_unique(array_merge($ids, $childIds)));

        /** @var array<int, int|string> $mids */
        $mids = Type::whereIn('id', $affected)->column('mid', 'id');
        foreach (array_unique(array_map('intval', $mids)) as $mid) {
            if (in_array($mid, [1, 2, 12], true)) {
                $this->cacheKey->bumpDomain(self::CONTENT_TABLES[$mid]);
            }
        }
        $this->cacheKey->bumpDomain('search');
        // ：旧入口搜索（LegacySearchApiService）的结果缓存在独立的 legacy-search 域
        $this->cacheKey->bumpDomain('legacy-search');

        foreach ($affected as $typeId) {
            $this->pageCacheInvalidator->invalidateTypeTemplates($typeId, (int) ($mids[$typeId] ?? 0));
        }
        $this->pageCacheInvalidator->invalidateHome();
    }

    /**
     * @return array<string, mixed>
     */
    public function upsertI18n(int $id, string $lang, string $name, string $seoKey, string $seoDes, string $seoTitle): array
    {
        return $this->upsertI18nFields($id, $lang, [
            'name' => $name, 'seo_key' => $seoKey, 'seo_des' => $seoDes, 'seo_title' => $seoTitle,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function upsertI18nFields(int $id, string $lang, array $data): array
    {
        $this->findOrFail($id);

        // 独立审核第一轮 P2-5：同 detail()，这是后台写译文的入口，允许写入
        // 系统支持的全部 9 语言（`config/lang.php` 上限），不受 `lang.enabled`
        // 限制——否则站长把某语言临时从 `lang.enabled` 摘掉后，连带失去给它
        // 补录译文的能力，之后想重新启用还得先改回 `lang.enabled`，本末倒置。
        if (!in_array($lang, $this->adminSupportedLangs(), true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $fields   = [];
        $textKeys = ['name', 'seo_key', 'seo_des', 'seo_title'];
        if (!array_key_exists('extend', $data) || array_intersect($textKeys, array_keys($data)) !== []) {
            foreach ($textKeys as $key) {
                $fields[$key] = (string) ($data[$key] ?? '');
            }
        }
        if (array_key_exists('extend', $data)) {
            $extend           = $this->normalizeI18nExtend($data['extend']);
            $fields['extend'] = $extend === [] ? null : $extend;
        }

        TypeI18n::upsert($id, $lang, $fields);

        $this->cacheKey->bumpDomain('type');

        $stored = TypeI18n::forType($id)[$lang] ?? [];

        return [
            'lang'      => $lang,
            'name'      => (string) ($stored['name'] ?? ''),
            'seo_key'   => (string) ($stored['seo_key'] ?? ''),
            'seo_des'   => (string) ($stored['seo_des'] ?? ''),
            'seo_title' => (string) ($stored['seo_title'] ?? ''),
            'extend'    => $this->toStorableExtend($stored['extend'] ?? []),
            'status'    => (int) ($stored['status'] ?? 0),
            'source'    => (string) ($stored['source'] ?? 'manual'),
        ];
    }

    /**
     * 前台/开放 API 的公开分类树：只含 status=1，按请求语言返回，缺译回退默认语言。
     *
     * 独立审核第一轮 P2.4：读路径走 `CacheKey::make('type', ...)`——key 带语言、
     * 带 mid 过滤条件；任何写操作已经 `bumpDomain('type')`（缓存域整体版本号
     * +1），版本号进了 key 本身，写后马上读会拿到新版本号对应的新 key，
     * 天然不会读到旧缓存，不需要显式失效。
     *
     * @return array<int, array<string, mixed>>
     */
    public function publicTree(?int $mid, string $lang): array
    {
        if ($mid !== null && !in_array($mid, self::ALLOWED_MID, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $key = $this->cacheKey->make('type', $lang, 'public_tree:' . ($mid ?? 'all'));

        // ：分类树对应 v10 `Type::listCacheData()`（`{maccms:type}`），受数据缓存开关与时长控制。
        /** @var array<int, array<string, mixed>>|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $this->popedomFilter->filterTree($cached);
        }

        $result = $this->buildPublicTree($mid, $lang);

        $this->dataCache->put($key, $result);

        // ：缓存里存的是全量分类树，按会员组隐藏发生在读出之后（缓存键不随身份变化）。
        return $this->popedomFilter->filterTree($result);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPublicTree(?int $mid, string $lang): array
    {
        $rows = Type::where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $childrenByParent = [];
        $topLevel         = [];

        foreach ($rows as $row) {
            if ((int) $row['pid'] === 0) {
                $topLevel[] = $row;
            } else {
                $childrenByParent[(int) $row['pid']][] = $row;
            }
        }

        $allIds       = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $defaultLang  = $this->defaultLang();
        $translations = $lang === $defaultLang ? [] : TypeI18n::forTypesInLang($allIds, $lang);

        $result = [];

        foreach ($topLevel as $row) {
            if ($mid !== null && (int) $row['mid'] !== $mid) {
                continue;
            }

            $children = [];
            foreach ($childrenByParent[(int) $row['id']] ?? [] as $child) {
                $children[] = $this->formatPublic($child, $lang, $defaultLang, $translations);
            }

            $result[] = $this->formatPublic($row, $lang, $defaultLang, $translations) + ['children' => $children];
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    public function publicById(int $id, string $lang): ?array
    {
        $key = $this->cacheKey->make('type', $lang, 'public_by_id:' . $id);
        /** @var array<string, mixed>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }
        /** @var Type|null $type */
        $type = Type::where('id', $id)->where('status', 1)->find();
        if ($type === null) {
            return null;
        }
        $defaultLang  = $this->defaultLang();
        $translations = $lang === $defaultLang ? [] : TypeI18n::forTypesInLang([$id], $lang);
        $result       = $this->formatPublic($type->toArray(), $lang, $defaultLang, $translations);
        $this->cacheKey->put($key, $result, self::CACHE_TTL);
        return $result;
    }

    /**
     * web 分类页数据：当前分类 + 子分类 + 顶级父分类引用。`$lang` 为空表示未启用语言前缀
     * （默认语言）。返回 null 表示分类不存在或未上架（status != 1）。
     *
     * 独立审核第一轮 P2.4：读路径同样走缓存，key 带语言与 en。只缓存命中的
     * 页面，404（分类不存在/未上架）不缓存——量小、且缓存穿透不了太多次。
     *
     * @return array{type: array<string, mixed>, children: array<int, array<string, mixed>>, parent: array<string, mixed>|null}|null
     */
    public function webPage(string $en, string $lang): ?array
    {
        $en  = strtolower(trim($en));
        $key = $this->cacheKey->make('type', $lang, 'web_page:' . $en);

        /** @var array{type: array<string, mixed>, children: array<int, array<string, mixed>>, parent: array<string, mixed>|null}|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildWebPage($en, $lang);

        if ($result !== null) {
            $this->cacheKey->put($key, $result, self::CACHE_TTL);
        }

        return $result;
    }

    /**
     * @return array{type: array<string, mixed>, children: array<int, array<string, mixed>>, parent: array<string, mixed>|null}|null
     */
    private function buildWebPage(string $en, string $lang): ?array
    {
        /** @var Type|null $type */
        $type = Type::where('en', $en)->where('status', 1)->find();

        if ($type === null) {
            return null;
        }

        $defaultLang  = $this->defaultLang();
        $typeId       = (int) $type->id;
        $translations = $lang === $defaultLang ? [] : TypeI18n::forTypesInLang([$typeId], $lang);

        // 筛选面板「分类」行：本模型下**全部可见分类打平成一维**，不分层级。
        // 原先「有子分类就只显示子分类、否则显示同级」的分支会让不同分类页这一
        // 行的项数差很多（movie 只有 4 项，动画电影有 13 项），看着不一致。
        $childrenRows = $this->flattenCatalogRows((int) $type->mid);

        if ($childrenRows !== []) {
            $childIds     = array_map(static fn (array $row): int => (int) $row['id'], $childrenRows);
            $translations = $translations + ($lang === $defaultLang ? [] : TypeI18n::forTypesInLang($childIds, $lang));
        }

        $children = [];
        foreach ($childrenRows as $child) {
            $children[] = $this->formatPublic($child, $lang, $defaultLang, $translations) + [
                'logo' => (string) $child['logo'],
                'pic'  => (string) $child['pic'],
            ];
        }

        $parent = null;
        if ((int) $type->pid !== 0) {
            /** @var Type|null $parentRow */
            $parentRow = Type::find((int) $type->pid);
            // 独立审核第一轮 P2.6：父分类被下架（status=0）时，子分类页也要
            // 404——跟 /api/types 的隐藏口径一致（那边是父分类不在可见顶级
            // 集合里，子分类自然就挂不上去，不会单独出现）。
            if ($parentRow !== null && (int) $parentRow->status !== 1) {
                return null;
            }

            if ($parentRow !== null) {
                $parentTranslations = $lang === $defaultLang ? [] : TypeI18n::forTypesInLang([(int) $parentRow->id], $lang);
                $formatted          = $this->formatPublic($parentRow->toArray(), $lang, $defaultLang, $parentTranslations);
                $parent             = [
                    'id'            => $formatted['id'],
                    'en'            => $formatted['en'],
                    'name'          => $formatted['name'],
                    'name_fallback' => $formatted['name_fallback'],
                ];
            }
        }

        return [
            'type' => $this->formatPublic($type->toArray(), $lang, $defaultLang, $translations) + [
                'logo' => (string) $type->logo,
                'pic'  => (string) $type->pic,
            ],
            'children' => $children,
            'parent'   => $parent,
        ];
    }

    /**
     * 筛选面板「分类」行用：把某模型下的可见分类打平成一维，顺序为「顶级按 sort，
     * 每个顶级后面紧跟它自己的子分类」。父分类下架时其子分类一并隐藏，与
     * /api/types 的可见口径一致。
     *
     * @return array<int, array<string, mixed>>
     */
    private function flattenCatalogRows(int $mid): array
    {
        $rows = Type::where('mid', $mid)->where('status', 1)->order('sort', 'asc')->select()->toArray();

        $byParent = [];
        foreach ($rows as $row) {
            $byParent[(int) $row['pid']][] = $row;
        }

        $flat = [];
        foreach ($byParent[0] ?? [] as $top) {
            $flat[] = $top;
            foreach ($byParent[(int) $top['id']] ?? [] as $child) {
                $flat[] = $child;
            }
        }

        return $flat;
    }

    /**
     * 该分类在已启用语言集合中，哪些语言存在非空 `name` 译文（用于 web 页 hreflang
     * alternates；默认语言恒视为"存在"，因为默认语言内容就是主表字段本身）。
     *
     * @return array<int, string>
     */
    public function translatedLangs(int $typeId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = TypeI18n::forType($typeId);
        foreach ($rows as $lang => $row) {
            if ($lang !== $default && (string) ($row['name'] ?? '') !== '') {
                $langs[] = $lang;
            }
        }

        return $langs;
    }

    /**
     * 已启用语言集合。阶段 1「配置入库」计划：web 应用的语言前缀判定改为读
     * `ConfigService`（`config/lang.php` 的 `allow_lang_list` 退化为"系统支持的
     * 上限"，只在库里从未写过 `lang.enabled` 时用作缺省值，见
     * `ConfigService::langCeilingDefault()`）。
     *
     * @return array<int, string>
     */
    public function allowedLangs(): array
    {
        /** @var array<int, string> $langs */
        $langs = (array) $this->configService->get('lang')['enabled'];

        return $langs;
    }

    public function defaultLang(): string
    {
        return (string) $this->configService->get('lang')['default'];
    }

    /**
     * 系统支持的语言上限（`config/lang.php` 的 `allow_lang_list`，9 语言全集），
     * 后台编辑相关方法（`detail()`/`upsertI18n()`）用这个而不是 `allowedLangs()`
     * ——「后台不受前台已启用语言集合影响」（计划「实施修订」第 3 条，独立审核
     * 第一轮 P2-5）。
     *
     * @return array<int, string>
     */
    private function adminSupportedLangs(): array
    {
        return (array) Config::get('lang.allow_lang_list', []);
    }

    private function findOrFail(int $id): Type
    {
        /** @var Type|null $type */
        $type = Type::find($id);

        if ($type === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $type;
    }

    /**
     * 父级校验（计划「实施修订」第 3 条）：
     * - pid 非 0 且找不到对应记录 → 非法；
     * - pid 指向自身 → 非法；
     * - pid 指向的记录本身 pid != 0（禁止三级嵌套）→ 非法；
     * - pid 指向的记录 mid 与当前提交的 mid 不一致 → 非法；
     * - 更新时，若该分类当前已有子分类，却把自己的 pid 改成非 0 → 非法。
     */
    private function assertParentValid(int $pid, int $mid, ?int $selfId): void
    {
        if ($pid === 0) {
            // pid 目标就是顶级（0），不存在「把有子分类的顶级改成子级」的场景，无需校验。
            return;
        }

        if ($selfId !== null && $pid === $selfId) {
            throw new ApiException(ErrorCode::TypeParentInvalid);
        }

        /** @var Type|null $parent */
        $parent = Type::find($pid);

        if ($parent === null || (int) $parent->pid !== 0 || (int) $parent->mid !== $mid) {
            throw new ApiException(ErrorCode::TypeParentInvalid);
        }

        if ($selfId !== null) {
            $hasChildren = Type::where('pid', $selfId)->count() > 0;
            if ($hasChildren) {
                throw new ApiException(ErrorCode::TypeParentInvalid);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, string $en, int $mid, int $pid, bool $partial = false): array
    {
        $attributes = [
            'name' => (string) $data['name'],
            'en'   => $en,
            'mid'  => $mid,
            'pid'  => $pid,
        ];

        foreach (self::WRITABLE_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }

        // ：更新时请求里没有 `union_ids`/`extend` 就保留原值（局部更新）。后台分类编辑页不一定提交这两项，
        // 按空值覆盖会把从 v10 迁来的 `type_union`/`type_extend` 清空；新建时缺省仍为空。
        if (!$partial || array_key_exists('union_ids', $data)) {
            $attributes['union_ids'] = $this->normalizeUnionIds($data['union_ids'] ?? []);
        }
        if (!$partial || array_key_exists('extend', $data)) {
            $attributes['extend'] = $this->toStorableExtend($this->normalizeExtend($data['extend'] ?? []));
        }

        return $attributes;
    }

    /**
     * 独立审核第二轮 P3.7：`extend` 语义上是对象（openapi `TypeDetail.extend:
     * object`），但 PHP 空数组 `[]` 经 `json_encode()` 会变成 JSON 数组 `[]`
     * 而不是对象 `{}`——`Type::createRow()`/think-orm 的 `json` 字段写入都是
     * 直接 `json_encode($value)`，无法区分"空数组"和"空对象"这两种语义。
     * `stdClass` 在两条写入路径上都会被正确编码成 `{}`（`json_encode(new
     * stdClass())` 恒为 `"{}"`；think-orm 的 `Json` 类型转换对象值时
     * `empty($object)` 恒为 false，不会被判成空而丢弃，原样保留）。非空数组
     * 不受影响，因为 `normalizeExtend()` 保证键都是字符串，PHP 关联数组
     * `json_encode` 本来就会输出对象形式，不需要这个兜底。
     *
     * @param array<string, string|array<int, string>> $extend
     *
     * @return array<string, string|array<int, string>>|\stdClass
     */
    private function toStorableExtend(array $extend): array|\stdClass
    {
        return $extend === [] ? new \stdClass() : $extend;
    }

    /**
     * 独立审核第三轮 P2.1/P2.2：原来直接 `array_map('intval', $value)`——
     * `intval("")`/`intval(null)` 都是 0，`intval("9223372036854775808")`
     * 溢出后截断成 `PHP_INT_MAX`，都会静默落库，不是"校验层已经挡住、这里
     * 只是兜底转型"的关系。`app\common\validate\TypeValidate::unionIdsList()`
     * 已经在校验层挡住了非法值，这里作为纵深防御，遇到非法元素直接抛 422，
     * 不再悄悄转换。
     *
     * @param mixed $value
     *
     * @return array<int, int>
     */
    private function normalizeUnionIds(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($value as $item) {
            if (!$this->isStrictPosInt($item) || (int) $item > 65535) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $result[] = (int) $item;
        }

        return array_values(array_unique($result));
    }

    /**
     * `extend` 必须是对象（关联数组，key 非数字），值只能是字符串或字符串数组
     * （计划「实施修订」第 4 条既定结构）。独立审核第一轮 P2.7：原实现对不
     * 符合这个结构的输入（嵌套数组、纯索引数组）一律静默转成别的东西或整段
     * 丢弃，`extend=[["x"]]` 之类畸形请求要么 500 要么悄悄存丢数据；改成不
     * 符合结构直接 422，不做隐式纠正。
     *
     * @param mixed $value
     *
     * @return array<string, string|array<int, string>>
     */
    private function normalizeExtend(mixed $value): array
    {
        if ($value === [] || $value === null) {
            return [];
        }

        if (!is_array($value) || array_is_list($value)) {
            // 空对象 `{}` 在 JSON 解码后如果不是空数组会走到这里；纯索引数组
            // （JSON 数组 `[...]`）同样不是「对象」，一律拒绝。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $extend = [];
        foreach ($value as $key => $val) {
            if (!is_string($key)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (is_string($val)) {
                $extend[$key] = $val;

                continue;
            }

            if (is_array($val) && $this->isStringList($val)) {
                $extend[$key] = array_values($val);

                continue;
            }

            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 方案 F：cover 按单 token 读写（不做筛选键 explode/implode）；剥离 cover_orient。
        /** @var array<string, string|array<int, string>> $sanitized */
        $sanitized = TypeCover::sanitizeStoredExtend($extend);
        // 分类呈现形态 layout（auto/cover/text）：只留合法值，空则跟随父级。
        $sanitized = TypeLayout::sanitizeStoredExtend($sanitized);

        return $sanitized;
    }

    /**
     * @return array<string, string|array<int, string>>
     */
    private function normalizeI18nExtend(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if ($value instanceof \stdClass && get_class($value) === \stdClass::class) {
            $value = get_object_vars($value);
        } elseif (!is_array($value) || array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $extend = $this->normalizeExtend($value);
        foreach ($extend as $key => $values) {
            if (preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $key) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (is_array($values) && count($values) > 200) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach (is_array($values) ? $values : [$values] as $text) {
                if (!mb_check_encoding($text, 'UTF-8') || FormatCharGuard::hasDisallowedChar($text) || mb_strlen($text, 'UTF-8') > 255) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        $encoded = json_encode($this->toStorableExtend($extend), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 8192) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $extend;
    }

    /**
     * @param array<mixed, mixed> $value
     */
    private function isStringList(array $value): bool
    {
        if ($value === []) {
            return true;
        }

        if (!array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 独立审核第三轮 P2.1：同 normalizeUnionIds()，去掉 `intval()` 静默转换，
     * 遇到非法元素直接抛 422——校验层（TypeDeleteValidate/TypeStatusValidate
     * 的 `ids.*`）已经挡住了，这里是纵深防御。
     *
     * @param array<int, mixed> $ids
     *
     * @return array<int, int>
     */
    private function normalizeIds(array $ids): array
    {
        if ($ids === [] || !array_is_list($ids)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        foreach ($ids as $id) {
            if (!$this->isStrictPosInt($id) || (int) $id > 65535) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $result[] = (int) $id;
        }

        return array_values(array_unique($result));
    }

    /**
     * `ConcernsStrictIntegers::strictPosInt()` 的搬运版本——Service 不是
     * think-validate 的 Validate 子类，用不了那个 trait，但语义要保持一致
     * （PHP int 且 > 0，或 `ctype_digit` 判定为纯数字、不带前导 0 的字符串）。
     */
    private function isStrictPosInt(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return false;
        }

        return $value[0] !== '0';
    }

    /**
     * @return array{0: array<int, int>, 1: array<int, int>} [按 type_id 直属计数, 按 type_id_1 汇总子分类计数]
     */
    private function countsByType(): array
    {
        $direct = [];
        $rollup = [];

        foreach (self::CONTENT_TABLES as $table) {
            // Db::name() 的声明返回类型是 think\db\BaseQuery（无 group()），实际运行时
            // 是 think\db\Query；用 @var 显式标注给 PHPStan，不改变运行时行为。
            /** @var \think\db\Query $query */
            $query = Db::name($table);
            $rows  = $query
                ->field('type_id, type_id_1, count(*) as cc')
                ->group('type_id, type_id_1')
                ->select()
                ->toArray();

            foreach ($rows as $row) {
                $typeId  = (int) $row['type_id'];
                $typeId1 = (int) $row['type_id_1'];
                $cc      = (int) $row['cc'];

                $direct[$typeId] = ($direct[$typeId] ?? 0) + $cc;

                if ($typeId1 > 0) {
                    $rollup[$typeId1] = ($rollup[$typeId1] ?? 0) + $cc;
                }
            }
        }

        return [$direct, $rollup];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatDetail(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'en'         => (string) $row['en'],
            'sort'       => (int) $row['sort'],
            'mid'        => (int) $row['mid'],
            'pid'        => (int) $row['pid'],
            'status'     => (int) $row['status'],
            'tpl'        => (string) $row['tpl'],
            'tpl_list'   => (string) $row['tpl_list'],
            'tpl_detail' => (string) $row['tpl_detail'],
            'tpl_play'   => (string) $row['tpl_play'],
            'tpl_down'   => (string) $row['tpl_down'],
            'seo_key'    => (string) $row['seo_key'],
            'seo_des'    => (string) $row['seo_des'],
            'seo_title'  => (string) $row['seo_title'],
            'union_ids'  => $row['union_ids'] ?? [],
            // PHP 空关联数组 json_encode 后是 `[]` 不是 `{}`——extend 语义上是对象
            // （openapi TypeDetail.extend: object），空值时显式转成 stdClass 兜底。
            'extend'   => (($row['extend'] ?? []) === []) ? (object) [] : $row['extend'],
            'logo'     => (string) $row['logo'],
            'pic'      => (string) $row['pic'],
            'jump_url' => (string) $row['jump_url'],
        ];
    }

    /**
     * @param array<string, mixed>               $row
     * @param array<int, array<string, mixed>>   $translations 按 type_id 索引，指定语言下的译文
     *
     * @return array<string, mixed>
     */
    private function formatPublic(array $row, string $lang, string $defaultLang, array $translations): array
    {
        $id         = (int) $row['id'];
        $tr         = $translations[$id] ?? null;
        $useDefault = $lang === $defaultLang;

        $pick = function (string $baseValue, ?string $trValue) use ($useDefault): array {
            if ($useDefault || $trValue === null || $trValue === '') {
                return [$baseValue, !$useDefault];
            }

            return [$trValue, false];
        };

        [$name, $nameFallback]         = $pick((string) $row['name'], $tr['name'] ?? null);
        [$seoTitle, $seoTitleFallback] = $pick((string) $row['seo_title'], $tr['seo_title'] ?? null);
        [$seoKey, $seoKeyFallback]     = $pick((string) $row['seo_key'], $tr['seo_key'] ?? null);
        [$seoDes, $seoDesFallback]     = $pick((string) $row['seo_des'], $tr['seo_des'] ?? null);

        return [
            'id'                 => $id,
            'en'                 => (string) $row['en'],
            'sort'               => (int) $row['sort'],
            'mid'                => (int) $row['mid'],
            'pid'                => (int) $row['pid'],
            'name'               => $name,
            'name_fallback'      => $nameFallback,
            'seo_title'          => $seoTitle,
            'seo_title_fallback' => $seoTitleFallback,
            'seo_key'            => $seoKey,
            'seo_key_fallback'   => $seoKeyFallback,
            'seo_des'            => $seoDes,
            'seo_des_fallback'   => $seoDesFallback,
        ];
    }
}
