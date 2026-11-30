<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 重复分类两步式清理。
 *
 * 判重维度 `name + pid + mid`。第一步 {@see preview()} 只读；第二步 {@see clean()} 在一个事务里：
 * 内容表 `type_id`/`type_id_1`、子分类 `pid`、其它分类 `union_ids` 改指向保留项，删除重复项及其译文，
 * 并把被删数据与重指向清单写入 `type_clean_backup`（入库而非本地文件，无状态铁律）。
 */
final class TypeDuplicateService
{
    /** @var array<int, string> mid → 内容表（同 TypeService::CONTENT_TABLES） */
    private const CONTENT_TABLES = [1 => 'vod', 2 => 'art', 8 => 'actor', 11 => 'website', 12 => 'manga'];

    /** 判定「已维护」的字段（v10：任一非空即视为已维护）。 */
    private const MAINTAINED_FIELDS = ['sort', 'logo', 'pic', 'seo_des', 'seo_title', 'tpl', 'tpl_list', 'tpl_detail', 'tpl_play', 'tpl_down'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function preview(): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('type');
        $dups  = $query->field('name, pid, mid')->group('name, pid, mid')->having('count(*) > 1')->select()->toArray();

        $groups = [];
        foreach ($dups as $dup) {
            $rows = Db::name('type')->where('name', $dup['name'])->where('pid', $dup['pid'])->where('mid', $dup['mid'])
                ->order('id', 'asc')->select()->toArray();
            $items = [];
            foreach ($rows as $row) {
                $id      = (int) $row['id'];
                $items[] = [
                    'id'            => $id,
                    'en'            => (string) $row['en'],
                    'sort'          => (int) $row['sort'],
                    'content_count' => $this->contentCount((int) $row['mid'], $id),
                    'child_count'   => Db::name('type')->where('pid', $id)->count(),
                    'maintained'    => $this->isMaintained($row),
                ];
            }
            usort($items, static function (array $a, array $b): int {
                if ($a['maintained'] !== $b['maintained']) {
                    return $a['maintained'] ? -1 : 1;
                }

                return $b['content_count'] <=> $a['content_count'] ?: $a['id'] <=> $b['id'];
            });
            $groups[] = [
                'name'             => (string) $dup['name'],
                'pid'              => (int) $dup['pid'],
                'mid'              => (int) $dup['mid'],
                'recommended_keep' => $items[0]['id'],
                'items'            => $items,
            ];
        }

        return $groups;
    }

    /**
     * @param array<int, array{keep_id: int, delete_ids: array<int, int>}> $actions 形状由校验器保证
     *
     * @return array{deleted: int, repointed_content: int, repointed_children: int, backup_id: int}
     *
     * @throws ApiException validation_failed（keep 在 delete 里、不同组、超限）/ not_found
     */
    public function clean(array $actions, int $adminId): array
    {
        if ($actions === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = Db::transaction(function () use ($actions, $adminId): array {
            $backupTypes = [];
            $backupI18n  = [];
            $content     = 0;
            $children    = 0;
            $unionFixed  = 0;
            $deletedIds  = [];

            foreach ($actions as $action) {
                $keepId = (int) $action['keep_id'];
                $keep   = Db::name('type')->where('id', $keepId)->lock(true)->find();
                if ($keep === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }
                $ids = array_values(array_unique(array_map('intval', $action['delete_ids'])));
                if ($ids === [] || in_array($keepId, $ids, true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $dels = Db::name('type')->whereIn('id', $ids)->lock(true)->select()->toArray();
                if (count($dels) !== count($ids)) {
                    throw new ApiException(ErrorCode::NotFound);
                }
                foreach ($dels as $del) {
                    if ($del['name'] !== $keep['name'] || (int) $del['pid'] !== (int) $keep['pid'] || (int) $del['mid'] !== (int) $keep['mid']) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                }

                foreach ($dels as $del) {
                    $delId = (int) $del['id'];
                    $table = self::CONTENT_TABLES[(int) $del['mid']] ?? null;
                    if ($table !== null) {
                        $content += (int) Db::name($table)->where('type_id', $delId)->update(['type_id' => $keepId]);
                        Db::name($table)->where('type_id_1', $delId)->update(['type_id_1' => $keepId]);
                    }
                    $children   += (int) Db::name('type')->where('pid', $delId)->update(['pid' => $keepId]);
                    $unionFixed += $this->repointUnion($delId, $keepId);

                    $backupTypes[] = $del;
                    foreach (Db::name('type_i18n')->where('type_id', $delId)->select()->toArray() as $i18n) {
                        $backupI18n[] = $i18n;
                    }
                    Db::name('type_i18n')->where('type_id', $delId)->delete();
                    Db::name('type')->where('id', $delId)->delete();
                    $deletedIds[] = $delId;
                }
            }

            $backupId = (int) Db::name('type_clean_backup')->insertGetId([
                'admin_id'      => $adminId,
                'deleted_count' => count($deletedIds),
                'payload'       => json_encode([
                    'types'     => $backupTypes,
                    'i18n'      => $backupI18n,
                    'actions'   => $actions,
                    'repointed' => ['content' => $content, 'children' => $children, 'union_ids' => $unionFixed],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            return [
                'deleted'            => count($deletedIds),
                'repointed_content'  => $content,
                'repointed_children' => $children,
                'backup_id'          => $backupId,
                'ids'                => $deletedIds,
            ];
        });

        $this->cacheKey->bumpDomain('type');
        foreach ($result['ids'] as $id) {
            $this->pageCacheInvalidator->invalidateType($id);
        }
        unset($result['ids']);

        return $result;
    }

    private function contentCount(int $mid, int $typeId): int
    {
        $table = self::CONTENT_TABLES[$mid] ?? null;
        if ($table === null) {
            return 0;
        }

        return (int) Db::name($table)->where('type_id', $typeId)->count()
            + (int) Db::name($table)->where('type_id_1', $typeId)->count();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isMaintained(array $row): bool
    {
        foreach (self::MAINTAINED_FIELDS as $field) {
            if (!empty($row[$field])) {
                return true;
            }
        }
        $extend = $row['extend'] ?? null;

        return $extend !== null && $extend !== '' && $extend !== '[]' && $extend !== '{}' && $extend !== 'null';
    }

    /** 把其它分类 `union_ids` 里的被删 id 换成保留 id（去重），返回改动行数。 */
    private function repointUnion(int $delId, int $keepId): int
    {
        $n    = 0;
        $rows = Db::name('type')->whereNotNull('union_ids')->field('id, union_ids')->select()->toArray();
        foreach ($rows as $row) {
            $ids = json_decode((string) $row['union_ids'], true);
            if (!is_array($ids) || !in_array($delId, $ids, true)) {
                continue;
            }
            $new = array_values(array_unique(array_map(static fn ($v) => (int) $v === $delId ? $keepId : (int) $v, $ids)));
            Db::name('type')->where('id', $row['id'])->update(['union_ids' => json_encode($new)]);
            $n++;
        }

        return $n;
    }
}
