<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use think\db\Query;

/**
 * AI 找片的结构化过滤，落到片库查询条件上：
 * `AiChatService::selectRows()` 之后应用，Meilisearch 命中与 SQL 兜底两条路径都生效。
 *
 * - `excludeIds`：所有模块，`id NOT IN`（「换一批」「不要这几部」）；
 * - 其余只作用于影片（`vod`）：`playable` = 至少有一条非空播放地址；`year`、`area`、`language`（`vod.lang`）等值；
 *   `genre` = 扩展分类（`content_class` → `class.name`）同名；`personName` = `vod_person.name` 同名；
 *   `typeIds`= `vod.type_id` 或 `vod.type_id_1`（一级分类）在其中。
 */
final class AiCatalogFilter
{
    /** `exclude_ids` 最多条数。 */
    public const MAX_EXCLUDE = 200;

    /**
     * @param list<int> $excludeIds
     * @param list<int> $typeIds
     */
    public function __construct(
        public readonly array $excludeIds = [],
        public readonly bool $playable = false,
        public readonly int $year = 0,
        public readonly string $area = '',
        public readonly string $language = '',
        public readonly string $genre = '',
        public readonly string $personName = '',
        public readonly array $typeIds = [],
    ) {
    }

    /**
     * 从已经过形状校验的 `movie` 对象（或工具参数）构造；不认识的键忽略。
     *
     * @param array<string, mixed> $movie
     */
    public static function fromArray(array $movie): self
    {
        $ids = [];
        foreach (is_array($movie['exclude_ids'] ?? null) ? $movie['exclude_ids'] : [] as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return new self(
            array_slice(array_values($ids), 0, self::MAX_EXCLUDE),
            ($movie['playable'] ?? false) === true,
            is_numeric($movie['year'] ?? null) ? max(0, (int) $movie['year']) : 0,
            self::text($movie['area'] ?? null),
            self::text($movie['language'] ?? null),
            self::text($movie['genre'] ?? null),
            self::text($movie['person_name'] ?? null),
        );
    }

    /** 两个过滤合并：排除取并集，其余以 `$this`（请求体）为准、`$this` 没给时用 `$other`（模型的工具参数）。 */
    public function merge(self $other): self
    {
        $ids = array_values(array_unique(array_merge($this->excludeIds, $other->excludeIds)));

        return new self(
            array_slice($ids, 0, self::MAX_EXCLUDE),
            $this->playable || $other->playable,
            $this->year > 0 ? $this->year : $other->year,
            $this->area       !== '' ? $this->area : $other->area,
            $this->language   !== '' ? $this->language : $other->language,
            $this->genre      !== '' ? $this->genre : $other->genre,
            $this->personName !== '' ? $this->personName : $other->personName,
            $this->typeIds    !== [] ? $this->typeIds : $other->typeIds,
        );
    }

    public function apply(Query $query, string $table): void
    {
        if ($this->excludeIds !== []) {
            $query->whereNotIn($table . '.id', $this->excludeIds);
        }
        if ($table !== 'vod') {
            return;
        }
        if ($this->playable) {
            $query->whereExists(static function (Query $sub): void {
                $sub->name('vod_play_url')->whereColumn('vod_play_url.vod_id', 'vod.id')->where('vod_play_url.url', '<>', '')->field('vod_play_url.id');
            });
        }
        if ($this->year > 0) {
            $query->where('vod.year', $this->year);
        }
        if ($this->area !== '') {
            $query->where('vod.area', $this->area);
        }
        if ($this->language !== '') {
            $query->where('vod.lang', $this->language);
        }
        if ($this->genre !== '') {
            $genre = $this->genre;
            $query->whereExists(static function (Query $sub) use ($genre): void {
                $sub->name('content_class')->alias('cc')->join('class c', 'c.id = cc.class_id')
                    ->where('cc.mid', 1)->whereColumn('cc.rid', 'vod.id')->where('c.name', $genre)->field('cc.rid');
            });
        }
        if ($this->typeIds !== []) {
            $typeIds = $this->typeIds;
            $query->where(static function (Query $sub) use ($typeIds): void {
                $sub->whereIn('vod.type_id', $typeIds)->whereOr('vod.type_id_1', 'in', $typeIds);
            });
        }
        if ($this->personName !== '') {
            $name = $this->personName;
            $query->whereExists(static function (Query $sub) use ($name): void {
                $sub->name('vod_person')->whereColumn('vod_person.vod_id', 'vod.id')->where('vod_person.name', $name)->field('vod_person.id');
            });
        }
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 60) : '';
    }
}
