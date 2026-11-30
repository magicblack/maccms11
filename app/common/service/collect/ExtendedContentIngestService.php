<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ActorService;
use app\common\service\ConfigService;
use app\common\service\RoleService;
use app\common\service\WebsiteService;
use think\facade\Db;

/**
 * 资源站采集人物、角色、网址的入库。：入库加工（随机初始热度顶踩评分、正文伪原创）交给
 * {@see ExtendedContentProcessor}，正文在算默认简介**之前**加工（v10 简介取加工后的正文），计数只在新增时写。
 */
final class ExtendedContentIngestService
{
    private const TABLES = [8 => 'actor', 9 => 'role', 11 => 'website'];

    private const INSERT_FIELDS = [
        8  => ['name', 'alias', 'sex', 'color', 'pic', 'blurb', 'remarks', 'area', 'height', 'weight', 'birthday', 'birth_area', 'blood', 'starsign', 'school', 'works', 'level', 'is_locked', 'tpl', 'jump_url', 'content'],
        9  => ['actor_name', 'name', 'color', 'remarks', 'pic', 'sort', 'level', 'is_locked', 'tpl', 'jump_url', 'content'],
        11 => ['name', 'sub', 'color', 'is_locked', 'sort', 'jump_url', 'pic', 'logo', 'area', 'lang', 'level', 'remarks', 'tpl', 'blurb', 'content'],
    ];

    private const UPDATE_FIELDS = [
        8  => ['a' => 'content', 'b' => 'blurb', 'c' => 'remarks', 'd' => 'works', 'e' => 'pic'],
        9  => ['a' => 'content', 'b' => 'remarks', 'c' => 'pic'],
        11 => ['a' => 'content', 'b' => 'blurb', 'c' => 'remarks', 'd' => 'jump_url', 'e' => 'pic'],
    ];

    public function __construct(
        private readonly ActorService $actorService,
        private readonly RoleService $roleService,
        private readonly WebsiteService $websiteService,
        private readonly ConfigService $configService,
        private readonly ExtendedContentProcessor $processor,
    ) {
    }

    /**
     * @param array<string, mixed> $collect
     * @param array<string, string> $item
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string}
     */
    public function ingest(array $collect, array $item): array
    {
        $mid     = (int) $collect['mid'];
        $table   = self::TABLES[$mid];
        $rawName = $item['name'] ?? '';
        if (PlayListCodec::phpEmpty($rawName)) {
            return $this->skip();
        }
        if ($mid === 8 && PlayListCodec::phpEmpty($item['sex'] ?? '')) {
            return $this->skip();
        }
        if ($mid === 9 && (PlayListCodec::phpEmpty($item['actor_name'] ?? '') || PlayListCodec::phpEmpty($item['vod_name'] ?? ''))) {
            return $this->skip();
        }
        $typeId = 0;
        if ($mid !== 9) {
            $typeId = (int) ($collect['binding'][$item['remote_type_id'] ?? ''] ?? 0);
            if ($typeId === 0) {
                return $this->skip();
            }
        }
        $config = $this->configService->get('collect');
        $filter = (array) ($config['filter_' . $table] ?? ($mid === 8 ? ['无奈的人'] : []));
        $filter = array_values(array_filter(array_map('strval', $filter)));
        if (str_replace($filter, '*', $rawName) !== $rawName) {
            return $this->skip();
        }
        foreach ($item as $field => $value) {
            if ($field !== 'content') {
                $item[$field] = $this->stripLegacyTags($value);
            }
        }
        if ($mid !== 9) {
            $item['name'] = trim($item['name']);
        }
        if (trim($item['name']) === '') {
            return $this->skip();
        }
        $item['content'] = $this->processor->content($table, $item['content'] ?? '', $config);
        if ($mid !== 9 && PlayListCodec::phpEmpty($item['blurb'] ?? '')) {
            $item['blurb'] = mb_substr($this->stripLegacyTags($item['content']), 0, 100);
        }

        $vodId = $mid === 9 ? $this->findRelatedVod($item, (array) $collect['inrule']) : null;
        if ($mid === 9 && $vodId === null) {
            return $this->skip();
        }
        $existing = $this->findExisting($mid, $item, $typeId, $vodId, (array) $collect['inrule']);
        if ($existing !== null) {
            if ((int) $collect['opt'] === 2 || (int) $existing['is_locked'] === 1 || $collect['uprule'] === []) {
                return $this->skip();
            }
            $payload = $this->updatePayload($mid, $item, $existing, (array) $collect['uprule']);
            if ($payload === []) {
                return $this->skip();
            }
            $detail = $this->update($mid, (int) $existing['id'], $payload);

            return $this->result(CollectIngestService::OUTCOME_UPDATED, $mid, $detail, (string) ($payload['pic'] ?? ''));
        }
        if ((int) $collect['opt'] === 1) {
            return $this->skip();
        }
        $payload = [];
        foreach (self::INSERT_FIELDS[$mid] as $field) {
            if (array_key_exists($field, $item)) {
                $payload[$field] = in_array($field, ['level', 'is_locked', 'sort'], true) ? (int) $item[$field] : $item[$field];
            }
        }
        if ($mid === 9) {
            $payload['vod_id'] = $vodId;
        } else {
            $payload['type_id'] = $typeId;
        }
        $payload['status'] = (int) ($config['status_' . $table] ?? 0);
        $detail            = match ($mid) {
            8       => $this->actorService->create($payload),
            9       => $this->roleService->create($payload),
            11      => $this->websiteService->create($payload),
            default => throw new \InvalidArgumentException('不支持的采集内容类型'),
        };
        $this->processor->applyInitialCounters($table, (int) $detail['id'], $config);

        return $this->result(CollectIngestService::OUTCOME_INSERTED, $mid, $detail, $item['pic'] ?? '');
    }

    /**
     * @param array<string, string> $item
     * @param array<int, string> $inrule
     */
    private function findRelatedVod(array $item, array $inrule): ?int
    {
        $query = Db::name('vod')->whereNull('recycled_at');
        if (!PlayListCodec::phpEmpty($item['douban_id'] ?? '')) {
            $query->where('douban_id', $item['douban_id']);
        } else {
            $query->where('name', $item['vod_name']);
        }
        $roles = [];
        if (in_array('c', $inrule, true)) {
            $roles[] = 1;
        }
        if (in_array('d', $inrule, true)) {
            $roles[] = 2;
        }
        if ($roles !== []) {
            $people = Db::name('vod_person')->whereIn('role', $roles)
                ->where(function ($personQuery) use ($item): void {
                    foreach (explode(',', $item['actor_name']) as $name) {
                        $personQuery->whereOr('name', 'like', '%' . $name . '%');
                    }
                })->column('vod_id');
            $query->whereIn('id', array_values(array_unique(array_map('intval', $people))) ?: [0]);
        }
        $id = $query->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param array<string, string> $item
     * @param array<int, string> $inrule
     * @return array<string, mixed>|null
     */
    private function findExisting(int $mid, array $item, int $typeId, ?int $vodId, array $inrule): ?array
    {
        $query = Db::name(self::TABLES[$mid])->whereNull('recycled_at')->where('name', $item['name']);
        if ($mid === 9) {
            $query->where('actor_name', $item['actor_name'])->where('vod_id', $vodId);
        } elseif ($mid === 8) {
            if (in_array('b', $inrule, true)) {
                $query->where('sex', $item['sex']);
            }
            if (in_array('c', $inrule, true)) {
                $query->where('type_id', $typeId);
            }
        } else {
            if (in_array('b', $inrule, true)) {
                $query->where('type_id', $typeId);
            }
            if (in_array('c', $inrule, true)) {
                $query->where('jump_url', $item['jump_url'] ?? '');
            }
        }

        return $query->find();
    }

    /**
     * @param array<string, string> $item
     * @param array<string, mixed> $existing
     * @param array<int, string> $uprule
     * @return array<string, mixed>
     */
    private function updatePayload(int $mid, array $item, array $existing, array $uprule): array
    {
        $payload = [];
        foreach (self::UPDATE_FIELDS[$mid] as $letter => $field) {
            $value = $item[$field] ?? '';
            if (!in_array($letter, $uprule, true)) {
                continue;
            }
            if ($field === 'pic') {
                $oldPic = (string) $existing['pic'];
                if ((!PlayListCodec::phpEmpty($oldPic) && !str_starts_with($oldPic, 'http'))
                    || ($value === $oldPic && !str_contains($oldPic, '#err'))) {
                    continue;
                }
            } elseif (PlayListCodec::phpEmpty($value) || $value === (string) ($existing[$field] ?? '')) {
                continue;
            }
            $payload[$field] = $value;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function update(int $mid, int $id, array $payload): array
    {
        return match ($mid) {
            8       => $this->actorService->update($id, $payload),
            9       => $this->roleService->update($id, $payload),
            11      => $this->websiteService->update($id, $payload),
            default => throw new \InvalidArgumentException('不支持的采集内容类型'),
        };
    }

    private function stripLegacyTags(string $value): string
    {
        $value = str_replace(['&lt;', '&gt;', '&nbsp;', '&amp;'], ['<', '>', ' ', '&'], $value);

        return strip_tags($value);
    }

    /**
     * @param array<string, mixed> $detail
     * @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string}
     */
    private function result(string $outcome, int $mid, array $detail, string $pic): array
    {
        return ['outcome' => $outcome, 'id' => (int) $detail['id'], 'mid' => $mid, 'pic_url' => $pic !== '' ? $pic : null, 'message' => null];
    }

    /** @return array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string} */
    private function skip(): array
    {
        return ['outcome' => CollectIngestService::OUTCOME_SKIPPED, 'id' => null, 'mid' => null, 'pic_url' => null, 'message' => null];
    }
}
