<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectIngestService;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 后台自定义规则采集节点 CRUD（阶段 8「采集与数据交换」计划 8D，权限点
 * `cj.read`/`cj.create`/`cj.update`/`cj.delete`）。骨架照抄
 * `app\common\service\collect\CollectService`：局部更新语义（键存在才校验
 * 写入，不存在则新建走默认值/更新沿用现值），字符串字段统一用
 * `FormatCharGuard` 拦不可见字符，规则相关字段的合法性校验委托
 * `CjRuleEngine`。
 *
 * 三阶段抓取（取链接/取内容/发布）与暂存内容查看/删除见
 * `app\common\service\cj\CjContentService`；本类只管节点配置本身。
 */
final class CjNodeService
{
    use ConcernsStrictIntegers;

    /** `mid` 允许值：1=vod 2=art 12=manga（与 collect 一致，v11 取舍 7）。 */
    public const ALLOWED_MID = [1, 2, 12];

    /** `source_type` 允许值：1=序号页 2=多网址 3=单一网址（4=RSS 不做，v11 取舍 9）。 */
    public const ALLOWED_SOURCE_TYPE = [1, 2, 3];

    /**
     * `program_config.map`/`convert` 允许的目标字段——入库条目字段
     * `CollectIngestService::ITEM_FIELDS` 三个模块的并集（，照 v10 `Cj::program()` 列出目标表全部列；
     * `CjPublishMapper` 只把属于节点所属模块的字段放进条目，其余忽略，所以改了模块不必同时改映射），
     * 另加 `type`：用于分类解析（数字视为本站 `type_id`，否则按名称在 `type` 表查找），不直接进入 item。
     *
     * `play_from`/`play_url`（阶段 8F，补齐 v10 功能缺口）：`play_from` 的
     * 来源同其它字段，是单个来源字段名（字符串），期望其抽取结果本身就是
     * 逗号分隔的播放源标识串（通常来自一条不含 `[内容]` 占位符的常量
     * `customize_config` 规则）。`play_url` 例外地**允许把来源写成一个
     * 来源字段名的列表**（`list<string>`）而不只是单个字符串——每个来源
     * 字段对应一个播放源分组（该字段的抽取结果必须是
     * `CjRuleEngine`/`PlayListCodec` 认可的单组剧集串
     * `name$url#name$url#...`，规则怎么写出这种重复结构见
     * `docs/contracts/admin-cj.md`），`CjPublishMapper` 按列表顺序对应
     * `play_from` 的逗号顺序，用 `PlayListCodec::joinGroups()` 拼成
     * `$$$` 分隔的多组串。单来源（只有一条播放线路）时 `play_url` 也可以
     * 写成普通字符串，与其它字段一致。
     *
     * @return list<string>
     */
    public static function mapTargets(): array
    {
        return array_values(array_unique(array_merge(['type'], ...array_values(CollectIngestService::ITEM_FIELDS))));
    }

    /** `map.play_url` 写成来源字段列表时的最大分组数（对齐 `customize_config` 字段数上限）。 */
    private const MAX_PLAY_URL_GROUPS = self::CUSTOMIZE_MAX;

    /** 转换白名单（v11 取舍 9）：不接受 v10 `funcs` 那种任意全局函数调用。 */
    public const ALLOWED_CONVERTS = ['trim', 'strip_tags', 'html_entity_decode', 'date'];

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'name', 'mid', 'source_charset', 'source_type', 'url_page',
        'pagesize_start', 'pagesize_end', 'page_base', 'par_num',
        'url_contain', 'url_except', 'url_start', 'url_end',
        'title_rule', 'title_html_rule', 'type_rule', 'type_html_rule',
        'content_rule', 'content_html_rule',
        'content_page_start', 'content_page_end', 'content_page_rule', 'content_page', 'content_nextpage',
        'coll_order', 'customize_config', 'program_config',
    ];

    private const NAME_MAX_LENGTH    = 60;
    private const CHARSET_MAX_LENGTH = 8;
    private const SHORT_FIELD_MAX    = 100;
    private const URL_MAX_LENGTH     = 500;
    private const CUSTOMIZE_MAX      = 30;
    private const CUSTOM_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,29}$/';

    /** 序号页一次生成的列表页数上限。只在保存与预览时校验，迁入的历史节点不重校验。 */
    public const MAX_LIST_PAGES = 10000;

    /** `par_num` 列是 tinyint unsigned。 */
    private const PAR_NUM_MAX = 255;

    /** `coll_order` 照 v10 只有 0（库缺省）/1（与目标站相同）/2（与目标站相反），不参与采集顺序。 */
    private const COLL_ORDER_MAX = 2;

    /** v10 规则文件导入的大小上限（v10 `Cj::import()` 的 `size => 10240000`）。 */
    public const IMPORT_MAX_BYTES = 10240000;

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('cj_node');
        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        return $this->findOrFail($id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        return $this->save(null, $data);
    }

    /** 导出文档里不带、导入时直接忽略的运行态/元数据键（v10 `import` 同样 `unset($data['nodeid'])`，`lastdate` 属运行态）。 */
    private const EXPORT_META_KEYS = ['id', 'last_run_at', 'created_at', 'updated_at'];

    /**
     * 导出采集节点规则：返回可直接交给
     * {@see self::import()}（或 `POST /admin/cj-nodes`）的规则文档，不含 `id`、`last_run_at`、`created_at`、
     * `updated_at`。v10 把节点行 `base64(json)` 写成下载文件，v11 不落任何文件，规则以 JSON 响应体返回。
     *
     * @return array<string, mixed>
     */
    public function export(int $id): array
    {
        return array_diff_key($this->detail($id), array_flip(self::EXPORT_META_KEYS));
    }

    /**
     * 导入采集节点规则：忽略文档里的 `id` 等元数据键，
     * **总是新建**一个节点（不覆盖已有节点，同 v10 `unset($data['nodeid'])` 后 `saveData`），其余字段与
     * `create()` 走同一套校验（规则/正则/字段白名单）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> 新建节点的详情
     */
    public function import(array $data): array
    {
        return $this->create(array_diff_key($data, array_flip(self::EXPORT_META_KEYS)));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        return $this->save($id, $data);
    }

    /**
     * 删除节点，同一事务里连带删除它的暂存内容 `cj_content` 与这些内容 URL 的去重指纹 `cj_history`（v10 `model/Cj.php:53-70` `delData()`，
     * ）——否则孤儿暂存内容没有清理路径，指纹在过期前还会把同样的 URL 拦在新节点之外。
     */
    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('cj_node')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }
                $md5s = array_values(array_unique(array_map(static fn ($url): string => md5((string) $url), Db::name('cj_content')->where('node_id', $id)->column('url'))));
                foreach (array_chunk($md5s, 500) as $chunk) {
                    Db::name('cj_history')->whereIn('md5', $chunk)->delete();
                }
                Db::name('cj_content')->where('node_id', $id)->delete();
                Db::name('cj_node')->where('id', $id)->delete();
            });
        });
    }

    /**
     * 离线生成列表页 URL（v10 `Cj::show_url()`，）：用请求里**未保存**的规则，不读库、不发任何网络请求。
     *
     * @param array<string, mixed> $data `source_type`、`url_page`、`pagesize_start`、`pagesize_end`、`par_num`、`coll_order`
     *
     * @return list<string>
     */
    public function previewListPageUrls(array $data): array
    {
        $node = ['coll_order' => 0, 'pagesize_start' => 1, 'pagesize_end' => 1, 'par_num' => 1];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['source_type', 'url_page', 'pagesize_start', 'pagesize_end', 'par_num', 'coll_order'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if (!$this->strictUint($data['source_type'] ?? null) || !in_array((int) $data['source_type'], self::ALLOWED_SOURCE_TYPE, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $node['source_type'] = (int) $data['source_type'];
        $node['url_page']    = $this->assertLongString($data['url_page'] ?? null, true);
        foreach (['pagesize_start' => 65535, 'pagesize_end' => 65535, 'par_num' => self::PAR_NUM_MAX, 'coll_order' => self::COLL_ORDER_MAX] as $key => $max) {
            if (array_key_exists($key, $data)) {
                if (!$this->strictUint($data[$key]) || (int) $data[$key] > $max) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $node[$key] = (int) $data[$key];
            }
        }
        if ($node['source_type'] === 1) {
            self::assertListPageCount($node['pagesize_start'], $node['pagesize_end'], $node['par_num']);
        }

        return CjRuleEngine::buildListPageUrls($node);
    }

    private static function assertListPageCount(int $start, int $end, int $step): void
    {
        if (CjRuleEngine::numberedPageCount($start, $end, $step) > self::MAX_LIST_PAGES) {
            throw new ApiException(ErrorCode::ValidationFailed, lang('cj.list_pages_over_limit', ['max' => self::MAX_LIST_PAGES]));
        }
    }

    /**
     * 导入规则文件：大小上限 {@see IMPORT_MAX_BYTES} 由控制器按上传文件大小在读入前把关；内容先按 v10 的 `base64(json)` 解析，
     * 再按 v11 导出的 JSON 解析。v10 节点行经 {@see CjNodeV10Mapper} 转成 v11 字段（v11 无法表达的配置丢弃，同迁移），总是新建。
     *
     * @return array<string, mixed> 新建节点的详情
     */
    public function importFile(string $content): array
    {
        $decoded = base64_decode(trim($content), true);
        $doc     = $decoded !== false ? json_decode($decoded, true) : null;
        if (!is_array($doc)) {
            $doc = json_decode($content, true);
        }
        if (!is_array($doc) || $doc === [] || array_is_list($doc)) {
            throw new ApiException(ErrorCode::ValidationFailed, lang('cj.import_invalid'));
        }
        if (CjNodeV10Mapper::isV10Row($doc)) {
            $doc = array_diff_key(CjNodeV10Mapper::map($doc)['fields'], array_flip(['down_attachment', 'watermark']));
        }

        return $this->import($doc);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data);

        $nodeId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        return $this->detail($nodeId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('cj_node')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->assertGuardedString($data['name'], self::NAME_MAX_LENGTH, true);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('mid', $data)) {
            if (!$this->strictUint($data['mid']) || !in_array((int) $data['mid'], self::ALLOWED_MID, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['mid'] = (int) $data['mid'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('source_charset', $data)) {
            $attributes['source_charset'] = $this->assertGuardedString($data['source_charset'], self::CHARSET_MAX_LENGTH);
        } elseif ($isNew) {
            $attributes['source_charset'] = 'UTF-8';
        }

        if (array_key_exists('source_type', $data)) {
            if (!$this->strictUint($data['source_type']) || !in_array((int) $data['source_type'], self::ALLOWED_SOURCE_TYPE, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['source_type'] = (int) $data['source_type'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('url_page', $data)) {
            $attributes['url_page'] = $this->assertLongString($data['url_page'], true);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('pagesize_start', $data)) {
            if (!$this->strictUint($data['pagesize_start'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['pagesize_start'] = (int) $data['pagesize_start'];
        } elseif ($isNew) {
            $attributes['pagesize_start'] = 1;
        }

        if (array_key_exists('pagesize_end', $data)) {
            if (!$this->strictUint($data['pagesize_end'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['pagesize_end'] = (int) $data['pagesize_end'];
        } elseif ($isNew) {
            $attributes['pagesize_end'] = 1;
        }

        if (array_key_exists('par_num', $data)) {
            if (!$this->strictUint($data['par_num']) || (int) $data['par_num'] > self::PAR_NUM_MAX) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['par_num'] = (int) $data['par_num'];
        } elseif ($isNew) {
            $attributes['par_num'] = 1;
        }

        // 只在本次提交触及区间/步长/类型时校验上限：迁入的历史节点只改名等不会因此 422。
        $effective = array_merge($existing ?? [], $attributes);
        $touched   = array_intersect(['source_type', 'pagesize_start', 'pagesize_end', 'par_num'], array_keys($data)) !== [];
        if ($touched && (int) ($effective['source_type'] ?? 0) === 1) {
            self::assertListPageCount((int) $effective['pagesize_start'], (int) $effective['pagesize_end'], (int) $effective['par_num']);
        }

        if (array_key_exists('page_base', $data)) {
            $attributes['page_base'] = $this->assertGuardedString($data['page_base'], self::URL_MAX_LENGTH);
        } elseif ($isNew) {
            $attributes['page_base'] = '';
        }

        foreach (['url_contain', 'url_except', 'url_start', 'url_end', 'title_rule', 'type_rule', 'content_rule', 'content_page_start', 'content_page_end', 'content_nextpage'] as $key) {
            if (array_key_exists($key, $data)) {
                $value = $this->assertGuardedString($data[$key], self::SHORT_FIELD_MAX);
                CjRuleEngine::assertValidCutRule($value);
                $attributes[$key] = $value;
            } elseif ($isNew) {
                $attributes[$key] = '';
            }
        }

        foreach (['title_html_rule', 'type_html_rule', 'content_html_rule'] as $key) {
            if (array_key_exists($key, $data)) {
                $value = $this->assertLongString($data[$key]);
                CjRuleEngine::assertValidHtmlRule($value);
                $attributes[$key] = $value;
            } elseif ($isNew) {
                $attributes[$key] = '';
            }
        }

        if (array_key_exists('content_page_rule', $data)) {
            if (!$this->strictUint($data['content_page_rule']) || (int) $data['content_page_rule'] > 2) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['content_page_rule'] = (int) $data['content_page_rule'];
        } elseif ($isNew) {
            $attributes['content_page_rule'] = 0;
        }

        if (array_key_exists('content_page', $data)) {
            if (!$this->strictUint($data['content_page']) || (int) $data['content_page'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['content_page'] = (int) $data['content_page'];
        } elseif ($isNew) {
            $attributes['content_page'] = 0;
        }

        if (array_key_exists('coll_order', $data)) {
            if (!$this->strictUint($data['coll_order']) || (int) $data['coll_order'] > self::COLL_ORDER_MAX) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['coll_order'] = (int) $data['coll_order'];
        } elseif ($isNew) {
            $attributes['coll_order'] = 0;
        }

        if (array_key_exists('customize_config', $data)) {
            $attributes['customize_config'] = json_encode($this->assertCustomizeConfig($data['customize_config']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['customize_config'] = json_encode([], JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('program_config', $data)) {
            $attributes['program_config'] = json_encode($this->assertProgramConfig($data['program_config']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            // 默认映射：name<-title、content<-content，覆盖最常见的最小可用配置，
            // 站长可以什么都不配置就先跑起来（v11 取舍「最小实现」，不强制
            // 发布前必须先走一遍单独的"节目配置"页面）。
            $attributes['program_config'] = json_encode(['map' => ['name' => 'title', 'content' => 'content'], 'convert' => []], JSON_UNESCAPED_UNICODE);
        }

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;

            return (int) Db::name('cj_node')->insertGetId($attributes);
        }

        $attributes['updated_at'] = $now;
        Db::name('cj_node')->where('id', $id)->update($attributes);

        return (int) $id;
    }

    private function assertGuardedString(mixed $value, int $maxLength, bool $required = false): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($required && $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /** 长文本字段（url_page、*_html_rule）：不做不可见字符拦截（正则/URL 模板可能含制表符等），只限长度。 */
    private function assertLongString(mixed $value, bool $required = false): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($required && trim($value) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > CjRuleEngine::MAX_RULE_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @return list<array{name: string, en_name: string, rule: string, html_rule: string}>
     */
    private function assertCustomizeConfig(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($value) > self::CUSTOMIZE_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $seen   = [];
        $result = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $name    = $this->assertGuardedString($item['name'] ?? null, self::NAME_MAX_LENGTH, true);
            $enName  = (string) ($item['en_name'] ?? '');
            $rule    = $this->assertGuardedString($item['rule'] ?? '', self::SHORT_FIELD_MAX);
            $htmlRul = $this->assertLongString($item['html_rule'] ?? '');

            if (preg_match(self::CUSTOM_KEY_PATTERN, $enName) !== 1 || in_array($enName, $seen, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            CjRuleEngine::assertValidCutRule($rule);
            CjRuleEngine::assertValidHtmlRule($htmlRul);

            $seen[]   = $enName;
            $result[] = ['name' => $name, 'en_name' => $enName, 'rule' => $rule, 'html_rule' => $htmlRul];
        }

        return $result;
    }

    /**
     * `program_config` 格式：`{"map": {target: source}, "convert": {target: [name,...]}}`。
     * `map`/`convert` 的键必须落在 {@see self::mapTargets()}；`convert` 的值必须
     * 落在 `ALLOWED_CONVERTS`（v11 取舍 9：白名单转换，非白名单一律
     * `cj_program_convert_invalid`）；`map` 非空时必须包含 `name`（发布管线
     * 的必填字段）。`source` 取值不做白名单——它引用的是节点自身的
     * `customize_config[].en_name` 或内置 `title`/`type`/`content`，具体
     * 存在性留到发布时按行数据现查，不在保存期强绑定。`play_url` 例外，
     * 见 `assertPlayUrlSource()`。
     *
     * @return array{map: array<string, string|list<string>>, convert: array<string, list<string>>}
     */
    private function assertProgramConfig(mixed $value): array
    {
        if ($value === null) {
            return ['map' => [], 'convert' => []];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $map = $value['map'] ?? [];
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $normalizedMap = [];
        foreach ($map as $target => $source) {
            if (!is_string($target) || !in_array($target, self::mapTargets(), true)) {
                throw new ApiException(ErrorCode::CjProgramConvertInvalid);
            }
            if ($target === 'play_url') {
                $normalizedMap[$target] = $this->assertPlayUrlSource($source);
                continue;
            }
            if (!is_string($source) || $source === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $normalizedMap[$target] = $source;
        }

        if ($normalizedMap !== [] && !array_key_exists('name', $normalizedMap)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $convert = $value['convert'] ?? [];
        if (!is_array($convert) || ($convert !== [] && array_is_list($convert))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $normalizedConvert = [];
        foreach ($convert as $target => $names) {
            if (!is_string($target) || !in_array($target, self::mapTargets(), true)) {
                throw new ApiException(ErrorCode::CjProgramConvertInvalid);
            }
            if (!is_array($names) || !array_is_list($names)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $list = [];
            foreach ($names as $name) {
                if (!is_string($name) || !in_array($name, self::ALLOWED_CONVERTS, true)) {
                    throw new ApiException(ErrorCode::CjProgramConvertInvalid);
                }
                $list[] = $name;
            }
            $normalizedConvert[$target] = $list;
        }

        return ['map' => $normalizedMap, 'convert' => $normalizedConvert];
    }

    /**
     * `map.play_url` 的来源：普通字符串（单一播放源分组，来源字段本身需产出
     * 一整组 `name$url#name$url#...` 剧集串）——与其它目标字段一致；或者
     * 来源字段名列表（多个播放源分组，按顺序与 `map.play_from` 抽取出的
     * 逗号分隔标识一一对应，`CjPublishMapper` 用
     * `PlayListCodec::joinGroups()` 拼成 `$$$` 分隔串）。列表形式下每个
     * 元素必须是非空字符串，数量不超过 `MAX_PLAY_URL_GROUPS`（与
     * `customize_config` 字段数上限一致——不会比可用来源字段更多）。
     *
     * @return string|list<string>
     */
    private function assertPlayUrlSource(mixed $source): string|array
    {
        if (is_string($source)) {
            if ($source === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return $source;
        }

        if (!is_array($source) || !array_is_list($source) || $source === [] || count($source) > self::MAX_PLAY_URL_GROUPS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $list = [];
        foreach ($source as $key) {
            if (!is_string($key) || $key === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $list[] = $key;
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertNoUnknownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('cj_node')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'                 => (int) $row['id'],
            'name'               => (string) $row['name'],
            'mid'                => (int) $row['mid'],
            'source_charset'     => (string) $row['source_charset'],
            'source_type'        => (int) $row['source_type'],
            'url_page'           => (string) $row['url_page'],
            'pagesize_start'     => (int) $row['pagesize_start'],
            'pagesize_end'       => (int) $row['pagesize_end'],
            'page_base'          => (string) $row['page_base'],
            'par_num'            => (int) $row['par_num'],
            'url_contain'        => (string) $row['url_contain'],
            'url_except'         => (string) $row['url_except'],
            'url_start'          => (string) $row['url_start'],
            'url_end'            => (string) $row['url_end'],
            'title_rule'         => (string) $row['title_rule'],
            'title_html_rule'    => (string) $row['title_html_rule'],
            'type_rule'          => (string) $row['type_rule'],
            'type_html_rule'     => (string) $row['type_html_rule'],
            'content_rule'       => (string) $row['content_rule'],
            'content_html_rule'  => (string) $row['content_html_rule'],
            'content_page_start' => (string) $row['content_page_start'],
            'content_page_end'   => (string) $row['content_page_end'],
            'content_page_rule'  => (int) $row['content_page_rule'],
            'content_page'       => (int) $row['content_page'],
            'content_nextpage'   => (string) $row['content_nextpage'],
            'coll_order'         => (int) $row['coll_order'],
            'customize_config'   => (array) json_decode((string) $row['customize_config'], true),
            'program_config'     => (object) ((array) json_decode((string) $row['program_config'], true)),
            'last_run_at'        => $row['last_run_at'],
            'created_at'         => $row['created_at'],
            'updated_at'         => $row['updated_at'],
        ];
    }
}
