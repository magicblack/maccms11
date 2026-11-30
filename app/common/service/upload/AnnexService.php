<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Filesystem;
use Throwable;

/**
 * 附件台账 CRUD + 秒传去重 + 孤儿清理（阶段 13「系统设置与外部整合」计划
 * 任务包 13A，v11 取舍 5）。
 *
 * 秒传去重（`storeOrReuse()`）：`annex.hash` 是内容 sha256 的唯一索引，
 * 存储 key 由「日期 + hash + 扩展名」生成（取舍 4），同一份内容第二次
 * 上传必然算出同一个 key——即使两个并发请求都判断"hash 不存在"从而各自
 * 把同样的字节写到同一个 S3 key，也只是把同一份内容重复写了一次（幂等，
 * 无副作用），不会产生指向不同 key 的孤儿对象；真正的并发窗口只在
 * `annex` 表的 INSERT 上，靠 `uk_hash` 唯一索引兜底、`DuplicateException`
 * 转成"读到已存在的那一行"，同 `KlassService::create()` 的既定处理口径。
 */
final class AnnexService
{
    /** ：v10 `common/model/Upload.php:55-57` 的大类扩展名；file = 这两类之外的全部（v11 另有字幕等类型）。 */
    public const TYPE_IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    public const TYPE_MEDIA_EXTS = ['rm', 'rmvb', 'avi', 'mkv', 'mp4', 'mp3'];

    /** `POST /admin/annexes/delete` 单次 ID 与路径合计上限。 */
    public const BATCH_DELETE_MAX = 200;

    /**
     * @param array{disk: string, path: string, hash: string, size: int, mime: string, ext: string, original_name: string, mid: int|null, rid: int|null, content_type?: string} $meta
     *        `content_type`：写对象存储时显式指定的 Content-Type；不给时由存储层按内容判断（图片已重编码，只会是图片类型）
     * @param string $bytes 最终落盘的字节内容（图片是重编码后的字节，非图片
     *        类型是原始上传字节）
     *
     * @return array<string, mixed>
     */
    public function storeOrReuse(array $meta, string $bytes): array
    {
        /** @var array<string, mixed>|null $existing */
        $existing = Db::name('annex')->where('hash', $meta['hash'])->find();
        if ($existing !== null) {
            return $this->backfillReference($existing, $meta['mid'], $meta['rid']);
        }

        Filesystem::disk($meta['disk'])->write($meta['path'], $bytes, isset($meta['content_type']) ? ['mimetype' => $meta['content_type']] : []);

        $row = [
            'disk'          => $meta['disk'],
            'path'          => $meta['path'],
            'hash'          => $meta['hash'],
            'size'          => $meta['size'],
            'mime'          => $meta['mime'],
            'ext'           => $meta['ext'],
            'original_name' => $meta['original_name'],
            'mid'           => $meta['mid'],
            'rid'           => $meta['rid'],
            'created_at'    => date('Y-m-d H:i:s'),
        ];

        try {
            $id = Db::name('annex')->insertGetId($row);
        } catch (DuplicateException) {
            // 并发窗口：另一个请求抢先插入了同一个 hash。内容与 key 都相同
            // （见类文档），这次写入不是孤儿，直接读回赢家那一行即可。
            /** @var array<string, mixed> $winner */
            $winner = Db::name('annex')->where('hash', $meta['hash'])->findOrFail();

            return $this->backfillReference($winner, $meta['mid'], $meta['rid']);
        }

        $row['id']         = $id;
        $row['remote_url'] = null;

        return $row;
    }

    /**
     * 已存在的行尚未被引用（`mid`/`rid` 均为 `NULL`）且本次调用带了引用信息时，
     * 补登引用来源；已经被引用过的行保持原引用不变（一个内容当前只记一处
     * 引用来源，见类文档「已知限制」）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function backfillReference(array $row, ?int $mid, ?int $rid): array
    {
        if ($row['mid'] === null && $mid !== null) {
            Db::name('annex')->where('id', $row['id'])->update(['mid' => $mid, 'rid' => $rid]);
            $row['mid'] = $mid;
            $row['rid'] = $rid;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('annex');

        if (array_key_exists('mid', $filters)) {
            $query->where('mid', $filters['mid']);
        }

        if (array_key_exists('rid', $filters)) {
            $query->where('rid', $filters['rid']);
        }

        if (array_key_exists('ext', $filters)) {
            $query->where('ext', $filters['ext']);
        }

        if (array_key_exists('referenced', $filters)) {
            if ($filters['referenced']) {
                $query->whereNotNull('mid');
            } else {
                $query->whereNull('mid');
            }
        }

        // ：v10 `Annex::data()` 的 `wd`（路径模糊），v11 另搜原名；`%`/`_`/`\` 按字面匹配
        if (array_key_exists('keyword', $filters)) {
            $like = '%' . addcslashes((string) $filters['keyword'], '%_\\') . '%';
            $query->where(static function ($q) use ($like): void {
                $q->whereLike('path', $like)->whereOr('original_name', 'like', $like);
            });
        }

        if (array_key_exists('type', $filters)) {
            $known = array_merge(self::TYPE_IMAGE_EXTS, self::TYPE_MEDIA_EXTS);
            match ((string) $filters['type']) {
                'image' => $query->whereIn('ext', self::TYPE_IMAGE_EXTS),
                'media' => $query->whereIn('ext', self::TYPE_MEDIA_EXTS),
                default => $query->whereNotIn('ext', $known),
            };
        }

        $total = (clone $query)->count();
        $items = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function findOrFail(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            throw new ApiException(ErrorCode::AnnexNotFound);
        }

        return $row;
    }

    /**
     * 查不到时返回 `null` 而不抛异常（阶段 18F「插件体系收尾」计划任务包
     * 18F-A 新增：供调用方需要"跳过、不让整个响应报错"这类容错场景使用，
     * `findOrFail()` 改为基于本方法实现）。
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('annex')->where('id', $id)->find();

        return $row;
    }

    /**
     * 域内引用登记（阶段 18F「插件体系收尾」计划任务包 18F-A，从
     * `AdminLoginBgImageService` 的私有实现上提为公共方法，语义逐字
     * 保持 18B 已实测过的那套）：只在该 annex 当前 `mid`/`rid` **都是
     * `NULL`** 时才写入，已被其它域引用的沿用原引用不覆盖（本类
     * 「一个内容当前只记一处引用来源」既有限制，本方法不试图绕过）。
     *
     * @return bool 是否实际写入了本次引用
     */
    public function claimReference(int $annexId, AnnexMid $mid, int $rid): bool
    {
        /** @var array<string, mixed>|null $annex */
        $annex = Db::name('annex')->where('id', $annexId)->find();
        if ($annex === null || $annex['mid'] !== null || $annex['rid'] !== null) {
            return false;
        }

        Db::name('annex')->where('id', $annexId)->update(['mid' => $mid->value, 'rid' => $rid]);

        return true;
    }

    /**
     * 域内引用解除：只在当前引用方确实是 `(mid, rid)` 这一对时才解除，
     * 否则原样不动，避免误清掉后来才建立的其它域引用；annex 行不存在时
     * 直接返回 `false`，不抛。
     *
     * @return bool 是否实际解除了引用
     */
    public function releaseReference(int $annexId, AnnexMid $mid, int $rid): bool
    {
        /** @var array<string, mixed>|null $annex */
        $annex = Db::name('annex')->where('id', $annexId)->find();
        if ($annex === null) {
            return false;
        }

        if ((int) ($annex['mid'] ?? -1) !== $mid->value || (int) ($annex['rid'] ?? -1) !== $rid) {
            return false;
        }

        Db::name('annex')->where('id', $annexId)->update(['mid' => null, 'rid' => null]);

        return true;
    }

    /**
     * 有真实引用：`mid` 非空且不是 `LegacyUpload(37)`。37 是 v10 本地 `upload/` 迁来（或台账工具 init 补登）的历史文件，
     * 台账无法反查引用方，v10 `Annex::del()` 删除不查引用，所以不算。
     *
     * @param array<string, mixed> $row
     */
    public static function hasRealReference(array $row): bool
    {
        return $row['mid'] !== null && (int) $row['mid'] !== AnnexMid::LegacyUpload->value;
    }

    /**
     * 手动删除：有真实引用的行默认拒绝（取舍 5），`$force` 时照删。
     * 先删对象存储里的文件、再删台账行——顺序很重要：万一删表行之后进程崩溃，留下的是"对象还在、台账没了"这类可由人工/下次 prune
     * 观测到的软状态；反过来"表行还在、对象已删"会让台账显示一条实际已经打不开的死链接，更难排查。
     */
    public function delete(int $id, bool $force = false): void
    {
        $row = $this->findOrFail($id);

        if (!$force && self::hasRealReference($row)) {
            throw new ApiException(ErrorCode::AnnexInUse);
        }

        $this->deleteRow($row);
    }

    /**
     * 按 ID 或路径批量删除。路径只匹配台账行（没有台账行的文件 v10 也不删）。
     * 有真实引用且没 `$force` 的行不删、列进 `in_use`。
     *
     * @param list<int>    $ids
     * @param list<string> $paths
     *
     * @return array{deleted: list<array{id: int, path: string}>, in_use: list<array{id: int, path: string, mid: int, rid: int|null}>, not_found: array{ids: list<int>, paths: list<string>}}
     */
    public function batchDelete(array $ids, array $paths, bool $force): array
    {
        $ids   = array_values(array_unique($ids));
        $paths = array_values(array_unique($paths));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = [];
        if ($ids !== []) {
            foreach (Db::name('annex')->whereIn('id', $ids)->select()->toArray() as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        $foundPaths = [];
        if ($paths !== []) {
            foreach (Db::name('annex')->whereIn('path', $paths)->select()->toArray() as $row) {
                $rows[(int) $row['id']]            = $row;
                $foundPaths[(string) $row['path']] = true;
            }
        }

        $result = [
            'deleted'   => [],
            'in_use'    => [],
            'not_found' => [
                'ids'   => array_values(array_filter($ids, static fn (int $id): bool => !isset($rows[$id]))),
                'paths' => array_values(array_filter($paths, static fn (string $p): bool => !isset($foundPaths[$p]))),
            ],
        ];
        ksort($rows);
        foreach ($rows as $id => $row) {
            if (!$force && self::hasRealReference($row)) {
                $result['in_use'][] = ['id' => $id, 'path' => (string) $row['path'], 'mid' => (int) $row['mid'], 'rid' => $row['rid'] === null ? null : (int) $row['rid']];

                continue;
            }
            $this->deleteRow($row);
            $result['deleted'][] = ['id' => $id, 'path' => (string) $row['path']];
        }

        return $result;
    }

    /** @param array<string, mixed> $row */
    private function deleteRow(array $row): void
    {
        Filesystem::disk((string) $row['disk'])->delete((string) $row['path']);

        Db::name('annex')->where('id', (int) $row['id'])->delete();
    }

    /**
     * `annex:prune --days=N`：清理未被引用（`mid` 为 `NULL`）且创建时间早于
     * `$days` 天前的孤儿附件（取舍 5：孤儿清理只在命令里做，不在请求内删）。
     *
     * @return int 实际清理的行数
     */
    public function prune(int $days): int
    {
        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('annex')
            ->whereNull('mid')
            ->where('created_at', '<', $threshold)
            ->select()
            ->toArray();

        $deletedCount = 0;
        foreach ($rows as $row) {
            $watermark = Db::name('config')->where('scope', 'watermark')->where('name', 'image_annex_id')->value('value');
            if ((int) $watermark === (int) $row['id']) {
                continue;
            }
            try {
                Filesystem::disk((string) $row['disk'])->delete((string) $row['path']);
            } catch (Throwable $e) {
                trace('annex:prune 删除对象存储文件失败: ' . $e->getMessage(), 'warning');
            }

            Db::name('annex')->where('id', $row['id'])->delete();
            $deletedCount++;
        }

        return $deletedCount;
    }
}
