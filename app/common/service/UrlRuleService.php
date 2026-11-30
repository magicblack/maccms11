<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\IdCodec;
use app\common\util\UrlRuleTemplate;
use think\facade\Db;
use think\facade\Log;

/**
 * URL 规则（伪静态）的生成与反解（阶段 14「SEO、静态化、多域名」计划
 * 任务包 14E，计划取舍 6；阶段 19「伪静态路由引擎」设计批次一 + 批次二
 * 扩容占位符/页型/`id_mode`，）。模板本身存在 `config.url_rule`（{@see ConfigService}），
 * 本类只负责「取模板 → 交给 {@see UrlRuleTemplate} 做纯字符串生成/反解」，
 * 不重新实现模板引擎——校验/生成/反解的全部规则见 `UrlRuleTemplate` 类
 * 文档。
 *
 * **前端边界（计划取舍 6 原文）**：本类只提供"规则定义 + 反解能力"，
 * 实际的伪静态 rewrite 发生在 Caddy／前端路由层，不在本仓库后端请求
 * 链路里生效——`build()` 的返回值目前仍没有任何控制器把它拼进响应（生成
 * 侧接入留给阶段 19 批次四「四个消费者接入」）。**反解侧已在批次三接线**：
 * {@see parseAny()} 由 `app\web\controller\UrlRuleDispatch`（挂在
 * `app/web/route/route.php` 全部既有显式路由之后的兜底通配路由）调用，
 * 命中后转发给对应内容类型既有的控制器方法，见该控制器类文档。
 * `build()`/`parse()`（按单一已知类型生成/反解）本身仍是可独立调用、可
 * 独立测试的纯 Service 能力，见 `docs/contracts/theme-seo.md`。
 *
 * **`id_mode` 的接入方式（设计 §3.2，本批新增）**：`{en}`/`{type_en}`
 * 占位符的实际取值由 {@see resolveAlias()} 按 `<type>_id_mode` 配置单独
 * 解析，`build()`/`parse()` 的通用签名**不变**——仍然是"调用方把最终参数
 * 值传进来，本类只管字符串生成/反解"。这样设计的理由：`build()` 已有的
 * 直接调用方式（如既有 `tests/Unit/UrlRuleServiceTest.php` 显式传
 * `en => 'inception'`）不需要因为新增 `id_mode` 配置而改变行为——`id_mode`
 * 只在调用方主动使用 `resolveAlias()` 组装 `en`/`type_en` 参数值时才会
 * 生效，不会隐式接管所有 `en`/`type_en` 参数。未来消费者（批次三/四）
 * 在拼装 `build()` 的 `$params` 前，对需要呈现别名的内容类型先调用
 * `resolveAlias()` 取得 `en`/`type_en` 该填什么。
 */
final class UrlRuleService
{
    /**
     * @var array<int, string> 与 `ConfigService::SCOPES['url_rule']` 的
     *                          12 个页型模板键集合一致（8 个既有详情页型 +
     *                          阶段 19 批次二新增的 `type`/`play`/`down`/
     *                          `manga_chapter`）。
     */
    public const TYPES = [
        'vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live',
        'type', 'play', 'down', 'manga_chapter',
    ];

    /**
     * @var array<int, string> 有独立 `<type>_id_mode` 配置键的类型（9 个，
     *                          设计 §3.3）。`play`/`down`/`manga_chapter`
     *                          不在其中——它们的主体内容分别是"某条视频"／
     *                          "某部漫画"，`{en}` 呈现方式复用内容本身的
     *                          `vod_id_mode`／`manga_id_mode`（与 v10
     *                          `mac_url()` 的既有先例一致，见
     *                          `ConfigService::SCOPES['url_rule']` 注释）。
     */
    public const ID_MODE_TYPES = [
        'vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'type',
    ];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ApiException                    not_found（未知内容类型）
     * @throws \InvalidArgumentException        `$params` 缺键或取值不满足该占位符的约束
     */
    public function build(string $type, array $params): string
    {
        $template = $this->templateFor($type);

        // ：模板用 `{en}`、调用方只给了数字 `id`（主题的 `url_vod(item.id)` 等）时，按该页型的 `id_mode`
        // 推出 `{en}` 的取值，而不是因缺参抛异常（迁移把 v10 `rewrite.vod_id=1/2` 站点的伪静态规则换成 `{en}` 模板后，
        // 首页每条链接都会走到这里）。`id_mode=1` 要读该行的 `en` 列，其余不查库。
        if ($type !== 'type' && str_contains($template, '{en}') && !array_key_exists('en', $params) && is_int($params['id'] ?? null)) {
            $params['en'] = $this->presentedAlias($type, $params['id']);
        }

        return UrlRuleTemplate::build($template, $params);
    }

    /**
     * 分类链接（主题 `url_type()`）：`$en` 是分类的真实 slug。`url_rule.type` 是出厂 `/type/{en}.html` 时原样用 slug
     * （原生路由 `type/:en` 按 slug 取分类，既有行为不变）；站长或迁移改过模板时
     * 只有兜底链能反解，必须按 `type_id_mode` 呈现（0 数字、2 编码），否则自己生成的链接反解不回来。
     */
    public function buildTypeLink(string $en): string
    {
        $config = $this->configService->get('url_rule');
        if ((string) $config['type'] === (string) $this->configService->factoryDefaults('url_rule')['type'] || (int) $config['type_id_mode'] === 1) {
            return $this->build('type', ['en' => $en]);
        }

        $id = Db::name('type')->where('en', $en)->where('status', 1)->value('id');

        return $this->build('type', ['en' => $id === null ? $en : $this->resolveAlias('type', (int) $id, $en)]);
    }

    /** `{en}` 按 `id_mode` 的取值（play/down 用 `vod_id_mode`、manga_chapter 用 `manga_id_mode`）。 */
    private function presentedAlias(string $type, int $id): string
    {
        $aliasType = match ($type) {
            'play', 'down'  => 'vod',
            'manga_chapter' => 'manga',
            default         => $type,
        };
        if (!in_array($aliasType, self::ID_MODE_TYPES, true)) {
            return (string) $id;
        }

        $config = $this->configService->get('url_rule');
        $rawEn  = null;
        if ((int) $config["{$aliasType}_id_mode"] === 1) {
            $value = Db::name($aliasType)->where('id', $id)->value('en');
            $rawEn = is_string($value) ? $value : null;
        }

        return $this->resolveAlias($aliasType, $id, $rawEn);
    }

    /**
     * @return array<string, int|string>
     *
     * @throws ApiException not_found（未知内容类型）、validation_failed（路径与该
     *                      类型的模板不匹配，反解失败——不返回任何猜测性的部分结果）
     */
    public function parse(string $type, string $path): array
    {
        $template = $this->templateFor($type);

        $result = UrlRuleTemplate::parse($template, $path);
        if ($result === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $result;
    }

    /**
     * 兜底路由反解调度（阶段 19 伪静态路由引擎设计批次三，设计文档 §5.2）：
     * 给定一个以 `/` 开头的请求路径，按 {@see TYPES} 声明顺序依次尝试
     * `UrlRuleTemplate::parse()`。保存 `url_rule` 时
     * `ConfigService::assertUrlRuleConsistent()` 已经用
     * `UrlRuleConflictDetector` 保证 12 个模板两两无歧义，正常情况下至多
     * 命中一个；这里的"按声明顺序取第一个匹配"是运行时的防御性兜底
     * （保存时的规则可能被绕过——比如迁移遗留数据、未来允许导入配置的
     * 场景），命中多个时记一条 `Log::warning()` 但不中断请求，取第一个作为
     * 最终结果（优先级 = {@see TYPES} 数组声明顺序：
     * vod/art/manga/actor/role/topic/website/live/type/play/down/
     * manga_chapter）。
     *
     * `en`/`type_en` 占位符按该页型的 `<type>_id_mode`（`type` 页型是
     * `type_id_mode`）反解还原：
     * - `id_mode=0`：取值必须是 `build()` 会产出的规范数字字符串
     *   （`ctype_digit`、无前导零），直接转 `int`；
     * - `id_mode=1`：按该取值查对应表的 `en` 列，命中多行时取 `id` 最小的
     *   一行（设计 §4.3，与 `en` 列无唯一约束的既有宽松度一致）；
     * - `id_mode=2`：{@see IdCodec::decode()}。
     *
     * 还原失败（`id_mode=0` 但取值非规范数字 / `id_mode=2` 但编码非法 /
     * `id_mode=1` 但库中无此 `en`）视为该路径没有对应内容，整体返回
     * `null`——与 `UrlRuleTemplate::parse()` 一致的纪律：不返回猜测性的
     * 部分结果，调用方（`UrlRuleDispatch`）据此直接 404，不会拿一个无效
     * id 去调用目标控制器。
     *
     * `type` 页型比较特殊：目标控制器 `Type::show()` 要的是 `en` 字符串
     * （分类 slug），不是数字 id。`type_id_mode=1` 时反解出的 `en` 本身
     * 就是 slug，原样返回；`type_id_mode` 为 0/2 时先还原出 `type.id`，
     * 再查一次该行的 `en` 列交给调用方（这一步只影响本方法内部，
     * 不改变 `resolveAlias()` 的公开语义——那个方法只管"生成时按 id_mode
     * 从哪里取 en"，本方法是它的逆过程，服务于反解场景，两者不合并成
     * 一个方法：签名与调用时机完全不同，合并只会让两边的调用方都要额外
     * 判断"这次调用到底是生成还是反解"）。
     *
     * @return array{type: string, params: array<string, int|string>}|null
     */
    public function parseAny(string $path): ?array
    {
        $config = $this->configService->get('url_rule');

        // 直接在遍历过程中记录"第一个命中"（`$firstType`/`$firstParams`），
        // 不走"先攒进关联数组、再用 `array_key_first()` 反查"这条路——
        // 后者对 PHPStan 是不透明的：`array_key_first()` 返回值被拓宽为
        // 泛化的 `string` 后，无法与 `$matches` 的具体键集合关联，会误报
        // `$matches[$type]` 的偏移量可能不存在。`$matchedTypes` 只用于统计
        // 命中数量（供歧义告警判断），不参与后续取值。
        $firstType    = null;
        $firstParams  = null;
        $matchedTypes = [];

        foreach (self::TYPES as $type) {
            $result = UrlRuleTemplate::parse((string) $config[$type], $path);
            if ($result === null) {
                continue;
            }

            $matchedTypes[] = $type;
            if ($firstType === null) {
                $firstType   = $type;
                $firstParams = $result;
            }
        }

        if ($firstType === null || $firstParams === null) {
            return null;
        }

        if (count($matchedTypes) > 1) {
            Log::warning(sprintf(
                'UrlRuleService::parseAny() 路径同时命中多个页型模板，按声明顺序取第一个：path=%s types=%s',
                $path,
                implode(',', $matchedTypes),
            ));
        }

        $resolved = $firstType === 'type'
            ? $this->resolveTypeMatch($firstParams, $config)
            : $this->resolveDetailMatch($firstType, $firstParams, $config);

        return $resolved === null ? null : ['type' => $firstType, 'params' => $resolved];
    }

    /**
     * @param array<string, int|string> $params
     * @param array<string, mixed>      $config `ConfigService::get('url_rule')` 已取好的整份配置，
     *                                           由调用方传入避免同一次 `parseAny()` 内重复查询/解缓存
     *
     * @return array<string, int|string>|null
     */
    private function resolveDetailMatch(string $type, array $params, array $config): ?array
    {
        if (array_key_exists('id', $params) || !array_key_exists('en', $params)) {
            // 模板用的是 {id}（或既不含 id 也不含 en——play/down/
            // manga_chapter 的合法模板必然如此），已经是数字主键或该页型
            // 本就不需要按 id_mode 反解，原样返回。
            return $params;
        }

        if (!in_array($type, self::ID_MODE_TYPES, true)) {
            // 理论上到不了这里：play/down/manga_chapter 不在 ID_MODE_TYPES
            // 内，但它们的默认模板也不含 {en}——只有站长手工把模板改成
            // 含 {en} 才会走到这个分支，这里仅作防御，不当作合法输入处理。
            return null;
        }

        $id = $this->reverseAlias($type, (string) $params['en'], $config);
        if ($id === null) {
            return null;
        }

        unset($params['en']);
        $params['id'] = $id;

        return $params;
    }

    /**
     * @param array<string, int|string> $params
     * @param array<string, mixed>      $config
     *
     * @return array<string, int|string>|null
     */
    private function resolveTypeMatch(array $params, array $config): ?array
    {
        if (!array_key_exists('en', $params)) {
            // 'type' 页型模板必须含 {en}——TypeService::webPage() 只按 en
            // 取分类，不接受纯数字 {id} 模板（isValidTemplate() 本身不禁止，
            // 但那样的模板反解出的 params 没有 en，Type::show() 无法消费，
            // 视为该模板配置错误，不在本方法里兜底猜测）。
            return null;
        }

        $en = self::decodeTypeAliasToRealEn((string) $params['en'], $config);
        if ($en === null) {
            return null;
        }

        $params['en'] = $en;

        return $params;
    }

    /**
     * 把一个 `{en}` 占位符的原始取值（可能是 `type_id_mode=0` 的数字字符串、
     * `=2` 的 `IdCodec` 编码结果、或 `=1` 时本来就是真实 `type.en`）反解成
     * 真实的 `type.en`（分类 slug）。抽出为独立方法有两处调用方：
     * {@see resolveTypeMatch()}（`parseAny()`/`resolveOldLink()` 反解路径）
     * 与 `app\web\controller\Type::show()`（RW-2 已知限制的可达性修法，见
     * {@see resolveTypeAliasFallback()} 类文档）——两处需要同一份"数字/编码
     * 值 → 真实 en"的判断，不各自维护一份容易漂移的副本。
     *
     * `status` 过滤（只认可见分类）与既有 sitemap/预热等消费者按 `type`
     * 表取行时的可见性口径一致，不引入一套更宽松/更严格的标准。
     *
     * @param array<string, mixed> $config `ConfigService::get('url_rule')`
     */
    private static function decodeTypeAliasToRealEn(string $rawEn, array $config): ?string
    {
        $idMode = (int) $config['type_id_mode'];
        if ($idMode === 1) {
            return $rawEn; // {en} 直接就是 type.en，交给 Type::show() 自行判定是否存在。
        }

        $id = $idMode === 2
            ? IdCodec::decode($rawEn, (string) $config['encode_key'], (int) $config['encode_len'])
            : self::canonicalIntOrNull($rawEn);

        if ($id === null) {
            return null;
        }

        $en = Db::name('type')->where('id', $id)->where('status', 1)->value('en');

        return is_string($en) && $en !== '' ? $en : null;
    }

    /**
     * `type_id_mode` 为 0/2 时的分类页可达性修法（阶段 19 RW3，设计文档
     * 「RW-2 已知限制」——`url_rule.type` 默认模板 `/type/{en}.html` 与既有
     * 裸路由 `type/:en` 共享同一个 2 段 `type/xxx` 形状，`.html` 后缀又被
     * `url_html_suffix` 全局剥离，裸路由**永远优先命中**、把
     * `type_id_mode=0/2` 产出的数字/编码值当字面 `en` 去查库，几乎必然
     * 查不到，请求根本到不了 `UrlRuleService::parseAny()`）。
     *
     * **选择的修法**：`app\web\controller\Type::show()` 按原始请求段
     * `$en` 查不到分类时，调用本方法把 `$en` 当成"该段可能是
     * `type_id_mode` 编码值"再尝试一次反解；命中则用反解出的**真实**
     * `en` 重新查询并渲染内容，但 `PageCacheGate` 的缓存 key/`canonical`
     * 仍然使用**原始**请求段（与 `id_mode=0/2` 下 `UrlRuleService::
     * build('type', …)` 会产出的地址形状一致，见设计 §3.2：同一个模板
     * 字符串在切换 `id_mode` 时不用改，`{en}` 的呈现取决于配置），不额外
     * 做一次 301 规范化——`type_id_mode=1` 场景本来就是直接渲染、没有
     * 重定向，这里保持同一口径。
     *
     * **为什么选这个修法而不是改路由/改默认模板**：改默认模板
     * （`url_rule.type`）会影响已经在用 `.html` 地址的现有站点；给既有裸
     * 路由 `type/:en` 加字符集限制会造成"合法 `en`（如纯数字命名的分类
     * slug）反而被拒绝"的新问题（`en` 列本身不限制字符集，见设计 §4.3）。
     * 本修法只在**直接查询失败之后**才触发，不改变任何一条已生效的路由
     * 或模板，是改动面最小、且不影响 `id_mode=1`（v10 默认、多数站点实际
     * 使用的模式）现状的选择。
     *
     * `type_id_mode=1` 时原样返回 `null`（无需反解，`$en` 本来就该是真实
     * slug，找不到就是真的不存在）。
     */
    public function resolveTypeAliasFallback(string $en): ?string
    {
        $config = $this->configService->get('url_rule');
        if ((int) $config['type_id_mode'] === 1) {
            return null;
        }

        return self::decodeTypeAliasToRealEn($en, $config);
    }

    /**
     * 把一个「内容 id 取值」（v10 旧链接路径里的 `id` 参数）按该内容类型的 `<type>_id_mode` 还原成数字主键
     * ：0 = 规范数字、1 = 按 `en` 查（命中多行取 `id` 最小）、2 =
     * {@see IdCodec::decode()}。还原失败返回 `null`，不返回猜测性的结果。
     *
     * @param string $idModeType {@see ID_MODE_TYPES} 之一（`play`/`down` 传 `vod`，`manga_chapter` 传 `manga`）
     *
     * @throws ApiException not_found（`$idModeType` 不在 {@see ID_MODE_TYPES} 内）
     */
    public function reverseContentId(string $idModeType, string $raw): ?int
    {
        if (!in_array($idModeType, self::ID_MODE_TYPES, true)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->reverseAlias($idModeType, $raw, $this->configService->get('url_rule'));
    }

    /**
     * 把「分类 id 取值」（v10 旧链接 `vod/type/id/<x>` 的 `<x>`，随 `type_id_mode`：数字 id / `type.en` /
     * `mac_alphaID` 编码）还原成真实 `type.en`。还原不出返回 `null`；`type_id_mode=1` 时原样返回
     * （是否真的存在交给 {@see buildFromResolved()} 判定）。
     */
    public function realTypeEnFromSegment(string $raw): ?string
    {
        return self::decodeTypeAliasToRealEn($raw, $this->configService->get('url_rule'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function reverseAlias(string $type, string $alias, array $config): ?int
    {
        $idMode = (int) $config["{$type}_id_mode"];

        if ($idMode === 2) {
            return IdCodec::decode($alias, (string) $config['encode_key'], (int) $config['encode_len']);
        }

        if ($idMode === 1) {
            $id = Db::name($type)->where('en', $alias)->order('id', 'asc')->value('id');

            return $id !== null ? (int) $id : null;
        }

        return self::canonicalIntOrNull($alias);
    }

    /**
     * `id_mode=0` 时 `{en}` 占位符的取值应当就是 `build()` 会产出的规范
     * 数字字符串——同 `UrlRuleTemplate::decodeCanonicalInt()` 的纪律
     * （拒绝前导零/非数字），但下限放宽到 0（`type_id`/`id` 的下限本是 1，
     * 这里复用同一套"规范整数"判断，不额外收紧）。
     */
    private static function canonicalIntOrNull(string $raw): ?int
    {
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        if (strlen($raw) > 1 && $raw[0] === '0') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * `{en}`/`{type_en}` 占位符按 `<idModeType>_id_mode` 配置解析出的实际
     * 取值（设计 §3.2/§3.3，本批新增）。
     *
     * - `id_mode=0`（默认）：数字主键转字符串，等价于 `{id}` 的取值。
     * - `id_mode=1`：该行既有 `en` 列（拼音/别名）。若 `$rawAlias` 为
     *   `null`、空串、或不满足 `UrlRuleTemplate::isValidAlias()` 的字符集
     *   （`^[A-Za-z0-9_-]+$`），**降级回退用数字 id**（设计 §4.3：`en` 列
     *   没有唯一约束、允许空字符串、也不限制字符集，这不是「歧义检测」能
     *   解决的问题；调用方拿到的始终是一个合法可用的字符串，只是形态
     *   退化为数字，不让整条链接生成失败）。
     * - `id_mode=2`：{@see IdCodec::encode()}（移植 v10 `mac_alphaID()`）
     *   编码结果，密钥/位宽取 `url_rule.encode_key`/`encode_len`。
     *
     * @throws ApiException not_found（`$idModeType` 不在 {@see ID_MODE_TYPES} 内）
     */
    public function resolveAlias(string $idModeType, int $id, ?string $rawAlias): string
    {
        if (!in_array($idModeType, self::ID_MODE_TYPES, true)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $config = $this->configService->get('url_rule');
        $idMode = (int) $config["{$idModeType}_id_mode"];

        return match ($idMode) {
            1 => ($rawAlias !== null && $rawAlias !== '' && UrlRuleTemplate::isValidAlias($rawAlias))
                ? $rawAlias
                : (string) $id,
            2       => IdCodec::encode($id, (string) $config['encode_key'], (int) $config['encode_len']),
            default => (string) $id,
        };
    }

    private function templateFor(string $type): string
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $config = $this->configService->get('url_rule');

        return (string) $config[$type];
    }

    /**
     * 旧链接反解（阶段 19「伪静态路由引擎」设计批次四，设计 §7.2，验收方
     * 决定第 2 条）：给定一个当前生效的 12 个模板都未命中的请求路径，按
     * `url_rule_history`（{@see ConfigService::recordUrlRuleHistory()} 写入）
     * **从新到旧**（`replaced_at DESC, id DESC`）依次尝试用历史模板反解
     * ——不按类型分组，全部历史行放进同一个时间序列，命中第一条即返回
     * （"从新到旧"意味着更晚发生的规则变更优先，不是每个类型各自只看自己
     * 最新一条）。不设保留期，遍历全部历史行（验收方决定第 2 条：体量
     * 极小，见迁移 `20260924002301_create_url_rule_history_table.php`
     * 类文档）。
     *
     * 反解出的占位符值仍按 {@see resolveDetailMatch()}/{@see
     * resolveTypeMatch()} 同一套 `id_mode` 逻辑还原成 `id`/真实 `en`——
     * 复用**当前**生效的 `id_mode`（不追加"`id_mode` 也要版本化"这个
     * 维度，见 `ConfigService::recordUrlRuleHistory()` 类文档）。
     *
     * @return array{type: string, params: array<string, int|string>}|null
     */
    public function resolveOldLink(string $path): ?array
    {
        $config = $this->configService->get('url_rule');

        /** @var array<int, array{type: string, old_template: string}> $rows */
        $rows = Db::name('url_rule_history')
            ->order('replaced_at', 'desc')
            ->order('id', 'desc')
            ->field(['type', 'old_template'])
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $type = (string) $row['type'];
            if (!in_array($type, self::TYPES, true)) {
                // 防御性：理论不可达（写入方只会写 self::TYPES 里的键），
                // 但表本身没有外键/枚举约束，未来若有别的写入方误写脏值，
                // 不应让整个反解链路因为一条脏行而抛异常中断。
                continue;
            }

            $result = UrlRuleTemplate::parse((string) $row['old_template'], $path);
            if ($result === null) {
                continue;
            }

            $resolved = $type === 'type'
                ? $this->resolveTypeMatch($result, $config)
                : $this->resolveDetailMatch($type, $result, $config);

            if ($resolved !== null) {
                return ['type' => $type, 'params' => $resolved];
            }
        }

        return null;
    }

    /**
     * @var array<string, string> 8 个详情页型的表名（与自身同名）+ `play`/
     *      `down`/`manga_chapter` 复用其主体内容的表（`play`/`down` 是
     *      "某条视频"，`manga_chapter` 是"某部漫画"，与 `resolveAlias()`
     *      "复用 `vod_id_mode`/`manga_id_mode`" 同一先例）。`type` 不在
     *      其中，走独立分支（{@see buildFromResolved()}，按 `en` 而非
     *      `id` 查询）。
     */
    private const CONTENT_TABLE = [
        'vod'           => 'vod',
        'art'           => 'art',
        'manga'         => 'manga',
        'actor'         => 'actor',
        'role'          => 'role',
        'topic'         => 'topic',
        'website'       => 'website',
        'live'          => 'live',
        'play'          => 'vod',
        'down'          => 'vod',
        'manga_chapter' => 'manga',
    ];

    /**
     * 内容存在性判定用的可见性规则：与 `StaticWarmTaskService::
     * RECYCLABLE_DETAIL_TABLES`（app/common/service/seo）同一口径——
     * `status=1` 且（`live` 除外）`recycled_at IS NULL` 才算"内容存在"，
     * 与各详情页控制器自身的可见性判断一致，不新造一套标准。键是内容
     * 表名（不是页型），`play`/`down`→`vod`、`manga_chapter`→`manga`
     * 已经在 {@see CONTENT_TABLE} 里折叠成同一张表，这里不需要重复列。
     *
     * @var array<string, bool>
     */
    private const RECYCLABLE_TABLES = [
        'vod'  => true, 'art' => true, 'manga' => true, 'actor' => true,
        'role' => true, 'topic' => true, 'website' => true, 'live' => false,
    ];

    /**
     * 由 {@see resolveOldLink()} 反解出的 `{type, params}`，或调用方已知
     * 一个"真实分类 en/内容 id"时，生成**当前**规则下的规范地址（阶段 19
     * 设计 §7.2："命中且内容存在 → 301 到现行规则生成的地址；内容不存在
     * → 404（不 301 到死链）"；本包验收返工新增用法：{@see \app\common\
     * service\seo\SeoMetaService::canonicalPath()} 用它保证 canonical 与
     * sitemap/推送/301 目标同一地址）。返回 `null` 表示内容不存在（调用方
     * 应直接 404，不生成任何跳转/canonical）或当前模板缺少反解结果里没有
     * 的必需占位符（如历史模板不含 `sid`/`nid` 而当前模板要求——理论极少
     * 见，防御性处理，同样不猜测，直接 404）。
     *
     * `type` 分支的 `$params['en']` 必须是**真实** `type.en`（{@see
     * resolveOldLink()}/`resolveTypeMatch()`/`decodeTypeAliasToRealEn()`
     * 反解链路的既定产出，SeoMetaService::parseRoute() 同一口径），本方法
     * 内部按当前 `type_id_mode` 重新走一遍 {@see resolveAlias()} 换算成
     * `{en}` 占位符该呈现的形态——**验收返工修复**：早期实现直接把这个真实
     * `en` 原样传给 `build()`，`type_id_mode` 为 0/2 时会生成一个使用真实
     * slug 而不是数字/编码值的错误地址（模板占位符名叫 `{en}` 但取值语义
     * 随 `id_mode` 变化，与内容类型详情页分支的既有处理方式不一致，属于
     * 遗漏）；与内容类型分支（下方）统一走同一套 `resolveAlias()` 换算。
     *
     * @param array<string, int|string> $params {@see resolveOldLink()} 返回值里的 `params`
     */
    public function buildFromResolved(string $type, array $params): ?string
    {
        if ($type === 'type') {
            $en = isset($params['en']) ? (string) $params['en'] : '';
            if ($en === '') {
                return null;
            }

            /** @var array<string, mixed>|null $typeRow */
            $typeRow = Db::name('type')->where('en', $en)->where('status', 1)->find();
            if ($typeRow === null) {
                return null;
            }

            $buildParams       = $params;
            $buildParams['en'] = $this->resolveAlias('type', (int) $typeRow['id'], $en);

            return $this->safeBuild('type', $buildParams);
        }

        $table = self::CONTENT_TABLE[$type] ?? null;
        if ($table === null || !array_key_exists('id', $params)) {
            return null;
        }

        $id = (int) $params['id'];

        /** @var \think\db\Query $query */
        $query = Db::name($table)->where('id', $id)->where('status', 1);
        if (self::RECYCLABLE_TABLES[$table]) {
            $query = $query->whereNull('recycled_at');
        }

        /** @var array<string, mixed>|null $row */
        $row = $query->find();
        if ($row === null) {
            return null;
        }

        $buildParams = $params;

        // play/down 复用 vod_id_mode、manga_chapter 复用 manga_id_mode
        // （与 resolveAlias() 类文档同一先例）；8 个详情页型直接用自身。
        $aliasType = match ($type) {
            'play', 'down'  => 'vod',
            'manga_chapter' => 'manga',
            default         => $type,
        };

        if (in_array($aliasType, self::ID_MODE_TYPES, true)) {
            $rawAlias          = isset($row['en']) && is_string($row['en']) ? $row['en'] : null;
            $buildParams['en'] = $this->resolveAlias($aliasType, $id, $rawAlias);
        }

        return $this->safeBuild($type, $buildParams);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function safeBuild(string $type, array $params): ?string
    {
        try {
            return $this->build($type, $params);
        } catch (\InvalidArgumentException) {
            // 历史模板反解出的参数集合缺少当前模板要求的占位符（如当前
            // 模板加了历史模板没有的 {sid}/{nid}）——不猜测、不报错给
            // 访客，按"这个旧地址现在生成不出一个确定的新地址"处理，
            // 调用方（UrlRuleDispatch）据此直接 404。
            return null;
        }
    }
}
