<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\content\ContentTaxonomyReader;
use app\common\util\ChineseVariants;
use app\common\util\Pinyin;
use think\facade\Db;
use Throwable;

/**
 * 阶段 5D-1「索引与同步管道」计划：把 v11 一条内容行转成 Meili 文档。
 *
 * **裁定复述**（母计划「核心裁定」）：移植「能力」而非「代码」。v10
 * `MeilisearchDocuments.php`（504 行）按 v10 表结构写的字段映射不能照抄——
 * v11 已把演职员正规化进 `vod_person`（`role` 表也不是 v10 的东西，是
 * v11 新增的「影视角色」实体，与 `actor`「演员」实体是两张表，见
 * `mid` 常量 8=actor 9=role）。本类按 v11 自己的 7 张主表结构重新设计
 * 映射，筛选维度用 v11 自己的 `*ListFilter` 值对象（`VodListFilter`/
 * `ArtListFilter`/`MangaListFilter`）已经在维护的维度作为「一个不少」的
 * 参照基准，而不是逐字比对 v10 已废弃的表结构。
 *
 * **可见性口径**（与 `SearchService` 的 MySQL 全文匹配路径一致）：
 * `status = 1 AND recycled_at IS NULL` 才可入索引；`vod` 的定时发布
 * （`status=4`）在到期前不可见，`php think vod:publish-due` 到期后把
 * `status` 改成 1，届时随下一次保存/重建自然入索引，本类不重复这层判断。
 *
 * **文档结构**：
 * - 全部 7 种类型共有的信封字段：`id`（`"{mid}_{rid}"`，索引主键）、
 *   `mid`、`rid`、`name`/`sub`/`en`/`blurb`/`content_text`（搜索用文本，
 *   `content_text` 是 `content` 去 HTML 标签后的摘要，见
 *   `MAX_CONTENT_TEXT_LENGTH`）、`tags`/`classes`（`content_tag`/
 *   `content_class` 通用外键，7 个模块全部支持，见 `KlassService::ALLOWED_MID`）、
 *   `letter`、`level`、`score`、`hits`/`hits_day`/`hits_week`/`hits_month`、
 *   `created_at`/`updated_at`（unix 时间戳，供 Meili 数值排序）。
 * - 按类型才有的列（对应主表实际列，缺失的类型该键直接不出现在文档里，
 *   Meili 对异构文档的 filterable/sortable 声明不要求每条文档都有该字段）：
 *   `type_id`/`type_id_1`（vod/art/actor/website/manga）、`area`（vod/actor/
 *   website）、`content_lang`（`vod.lang`/`website.lang`，内容自身语言，
 *   非界面语言——命名刻意避开 `lang`，防止与 5D-2 的界面语言参数混淆）、
 *   `year`/`state`/`version`/`serial`/`is_end`/`copyright`/`weekday`（vod）、
 *   `actors`/`directors`/`writers`/`crew`（vod，来自 `vod_person`）、
 *   `sex`（actor）、`vod_id`/`actor_id`（role）、`sort`/`mid_scope`（topic）、
 *   `age_rating`/`orientation`/`is_vip`/`total`（manga）、`is_locked`
 *   （除 topic 外的 6 个模块都有该列）。
 * - 检索变体：繁简 `*_t2s`/`*_s2t`与拼音 `name|sub|extra|tags` 各 `_py`/`_initials`
 *   。
 *
 * **已知简化**（本批次不做，非本批次范围）：不索引 `player`/`downer`/
 * `server`/`has_play`/`has_points` 这类需要联查 `vod_play_source` 才能算出
 * 的派生筛选维度（v11 自己的 `VodListFilter` 才刚支持，5D-2 查询接入阶段
 * 视需要再评估是否要把它们也搬进文档）；`replaceFlag()`（批量替换播放
 * 标识）不触发重新同步——它只改 `vod_play_source.flag`，不影响本文档的
 * 任何字段。
 */
final class MeiliDocumentMapper
{
    private const MAX_CONTENT_TEXT_LENGTH = 2000;

    /** 有 type_id/type_id_1 列的模块。 */
    private const HAS_TYPE = [MeiliMid::VOD, MeiliMid::ART, MeiliMid::ACTOR, MeiliMid::WEBSITE, MeiliMid::MANGA];

    /** 有 is_locked 列的模块（topic 没有）。 */
    private const HAS_LOCKED = [MeiliMid::VOD, MeiliMid::ART, MeiliMid::ACTOR, MeiliMid::ROLE, MeiliMid::WEBSITE, MeiliMid::MANGA];

    public function __construct(private readonly ContentTaxonomyReader $taxonomyReader)
    {
    }

    /** 转换后与原文相同则返回空串（不重复存储）。 */
    private function variantOf(string $text, bool $toSimplified): string
    {
        $converted = $toSimplified ? ChineseVariants::t2s($text) : ChineseVariants::s2t($text);

        return $converted === $text ? '' : $converted;
    }

    /**
     * （v10 `MeilisearchDocuments::pinyinFields()`，`MeilisearchDocuments.php:25-39`）：全拼与首字母，
     * 转换出错时都是空串。v10 先 trim 判空的那一步不单独写：`Pinyin::get()` 自己 trim，空串输入得到空串，结果相同。
     *
     * @return array{0: string, 1: string}
     */
    private function pinyinOf(string $text): array
    {
        try {
            return [strtolower(Pinyin::get($text, null, 'all')), strtolower(Pinyin::get($text, null, 'first'))];
        } catch (Throwable) {
            return ['', ''];
        }
    }

    /**
     * 8 个拼音检索字段，来源照 v10 各类型的 title/subtitle/extra/tags（`MeilisearchDocuments.php:69-72`、`:134-137`、
     * `:196-199`、`:258-261`、`:322-325`、`:386-389`、`:450-453`）。v10 的逗号分隔串在 v11 是关联表/数组，这里用空格
     * 连接；`Pinyin::get()` 会删掉逗号与空格，两种连接方式结果相同。
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $doc
     *
     * @return array<string, string>
     */
    private function pinyinDoc(int $mid, array $row, array $doc): array
    {
        $col  = static fn (string ...$keys): string => implode(' ', array_map(static fn (string $k): string => (string) ($row[$k] ?? ''), $keys));
        $tags = implode(' ', (array) $doc['tags']);

        [$sub, $extra, $tags] = match ($mid) {
            MeiliMid::VOD     => [$col('sub'), $this->vodActorsAndDirectors((int) $row['id']), $tags],
            MeiliMid::ART     => [$col('sub'), $col('author'), $tags],
            MeiliMid::MANGA   => [$col('sub'), $col('author'), $tags],
            MeiliMid::TOPIC   => [$col('sub'), $col('seo_key', 'seo_des', 'remarks'), $tags],
            MeiliMid::ACTOR   => [$col('en'), $col('alias', 'works', 'remarks'), $tags],
            MeiliMid::ROLE    => [$col('en'), $col('actor_name'), ''],
            MeiliMid::WEBSITE => [$col('sub'), $col('remarks'), $tags],
            default           => ['', '', ''],
        };

        $out = [];
        foreach (['name' => $col('name'), 'sub' => $sub, 'extra' => $extra, 'tags' => $tags] as $prefix => $text) {
            [$out[$prefix . '_py'], $out[$prefix . '_initials']] = $this->pinyinOf($text);
        }

        return $out;
    }

    /** v10 `vod_actor + ' ' + vod_director`：v11 `vod_person` 演员（role=1）在前、导演（role=2）在后，各按 `sort`。 */
    private function vodActorsAndDirectors(int $vodId): string
    {
        /** @var array<int, string> $names */
        $names = Db::name('vod_person')->where('vod_id', $vodId)->whereIn('role', [1, 2])
            ->order('role', 'asc')->order('sort', 'asc')->master(true)->column('name');

        return implode(' ', $names);
    }

    /**
     * 按可见性口径判断这一行当前是否应当在索引里。
     *
     * @param array<string, mixed> $row
     */
    public function isVisible(array $row): bool
    {
        return (int) ($row['status'] ?? 0) === 1 && ($row['recycled_at'] ?? null) === null;
    }

    /**
     * @param array<string, mixed> $row 主表一整行（`Db::name($table)->find()` 的结果）
     *
     * @return array<string, mixed>
     */
    public function map(int $mid, array $row): array
    {
        $rid = (int) $row['id'];

        $doc = [
            'id'           => MeiliMid::documentId($mid, $rid),
            'mid'          => $mid,
            'rid'          => $rid,
            'name'         => (string) ($row['name'] ?? ''),
            'sub'          => (string) ($row['sub'] ?? ''),
            'en'           => (string) ($row['en'] ?? ''),
            'blurb'        => (string) ($row['blurb'] ?? ''),
            'content_text' => $this->contentText((string) ($row['content'] ?? '')),
            'tags'         => $this->taxonomyReader->tagNames($mid, $rid, true),
            'classes'      => $this->taxonomyReader->classNames($mid, $rid, true),
            'letter'       => (string) ($row['letter'] ?? ''),
            'level'        => (int) ($row['level'] ?? 0),
            'status'       => (int) ($row['status'] ?? 0),
            'score'        => (float) ($row['score'] ?? 0),
            'hits'         => (int) ($row['hits'] ?? 0),
            'hits_day'     => (int) ($row['hits_day'] ?? 0),
            'hits_week'    => (int) ($row['hits_week'] ?? 0),
            'hits_month'   => (int) ($row['hits_month'] ?? 0),
            'created_at'   => $this->toTimestamp($row['created_at'] ?? null),
            'updated_at'   => $this->toTimestamp($row['updated_at'] ?? null),
        ];

        // （v10 `MeilisearchDocuments::zhFields`）：繁简检索字段。Meili 只做词面匹配，所以把繁/简形式
        // 各存一份：繁体关键词匹配 `*_s2t`，简体关键词匹配 `*_t2s`；文本里没有汉字或转换后不变时存空串/空数组，不占空间。
        $doc['name_t2s'] = $this->variantOf((string) $doc['name'], true);
        $doc['name_s2t'] = $this->variantOf((string) $doc['name'], false);
        $doc['sub_t2s']  = $this->variantOf((string) $doc['sub'], true);
        $doc['sub_s2t']  = $this->variantOf((string) $doc['sub'], false);
        $doc['tags_t2s'] = array_values(array_filter(array_map(fn (string $t): string => $this->variantOf($t, true), (array) $doc['tags'])));
        $doc['tags_s2t'] = array_values(array_filter(array_map(fn (string $t): string => $this->variantOf($t, false), (array) $doc['tags'])));

        $doc = [...$doc, ...$this->pinyinDoc($mid, $row, $doc)];

        if (in_array($mid, self::HAS_TYPE, true)) {
            $doc['type_id']   = (int) ($row['type_id'] ?? 0);
            $doc['type_id_1'] = (int) ($row['type_id_1'] ?? 0);
        }
        if (in_array($mid, self::HAS_LOCKED, true)) {
            $doc['is_locked'] = (int) ($row['is_locked'] ?? 0);
        }

        return match ($mid) {
            MeiliMid::VOD     => [...$doc, ...$this->vodExtra($row, $rid)],
            MeiliMid::ART     => $doc,
            MeiliMid::TOPIC   => [...$doc, ...$this->topicExtra($row)],
            MeiliMid::ACTOR   => [...$doc, ...$this->actorExtra($row)],
            MeiliMid::ROLE    => [...$doc, ...$this->roleExtra($row)],
            MeiliMid::WEBSITE => [...$doc, ...$this->websiteExtra($row)],
            MeiliMid::MANGA   => [...$doc, ...$this->mangaExtra($row)],
            default           => $doc,
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function vodExtra(array $row, int $vodId): array
    {
        /** @var array<int, array{role: int, name: string}> $persons */
        $persons = Db::name('vod_person')->where('vod_id', $vodId)->order('role', 'asc')->order('sort', 'asc')
            ->field(['role', 'name'])->master(true)->select()->toArray();

        $byRole  = ['actor' => [], 'director' => [], 'writer' => [], 'crew' => []];
        $roleMap = [1 => 'actor', 2 => 'director', 3 => 'writer', 4 => 'crew'];
        foreach ($persons as $person) {
            $key = $roleMap[(int) $person['role']] ?? null;
            if ($key !== null) {
                $byRole[$key][] = (string) $person['name'];
            }
        }

        return [
            'year'         => (int) ($row['year'] ?? 0),
            'area'         => (string) ($row['area'] ?? ''),
            'content_lang' => (string) ($row['lang'] ?? ''),
            'state'        => (string) ($row['state'] ?? ''),
            'version'      => (string) ($row['version'] ?? ''),
            'serial'       => (string) ($row['serial'] ?? ''),
            'weekday'      => (string) ($row['weekday'] ?? ''),
            'is_end'       => (int) ($row['is_end'] ?? 0),
            'copyright'    => (int) ($row['copyright'] ?? 0),
            'total'        => (int) ($row['total'] ?? 0),
            'actors'       => $byRole['actor'],
            'directors'    => $byRole['director'],
            'writers'      => $byRole['writer'],
            'crew'         => $byRole['crew'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function topicExtra(array $row): array
    {
        return [
            'sort'      => (int) ($row['sort'] ?? 0),
            'mid_scope' => (string) ($row['mid_scope'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function actorExtra(array $row): array
    {
        return [
            'area' => (string) ($row['area'] ?? ''),
            'sex'  => (string) ($row['sex'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function roleExtra(array $row): array
    {
        return [
            'vod_id'   => (int) ($row['vod_id'] ?? 0),
            'actor_id' => (int) ($row['actor_id'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function websiteExtra(array $row): array
    {
        return [
            'area'         => (string) ($row['area'] ?? ''),
            'content_lang' => (string) ($row['lang'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function mangaExtra(array $row): array
    {
        return [
            'age_rating'  => (int) ($row['age_rating'] ?? 0),
            'orientation' => (int) ($row['orientation'] ?? 0),
            'is_vip'      => (int) ($row['is_vip'] ?? 0),
            'total'       => (int) ($row['total'] ?? 0),
        ];
    }

    private function contentText(string $html): string
    {
        $plain = trim((string) strip_tags($html));

        return mb_substr($plain, 0, self::MAX_CONTENT_TEXT_LENGTH);
    }

    private function toTimestamp(mixed $value): int
    {
        if (!is_string($value) || $value === '') {
            return 0;
        }

        $ts = strtotime($value);

        return $ts === false ? 0 : $ts;
    }
}
