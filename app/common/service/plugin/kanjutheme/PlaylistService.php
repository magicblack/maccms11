<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\TypeVisibilityService;
use think\facade\Db;

/**
 * kanjutheme 片单业务：系统收藏单、CRUD、条目、分享码、探索。
 *
 * 无物理 FK；删单先 item 后 playlist。系统单 visibility 强制 0、不可整单删除。
 * 与 user_record.type=1 收藏双轨，本阶段不同步。
 */
final class PlaylistService
{
    private const TABLE = 'plugin_kanjutheme_playlist';

    private const ITEM_TABLE = 'plugin_kanjutheme_playlist_item';

    private const FAVORITE_TABLE = 'plugin_kanjutheme_playlist_favorite';
    /** 「我收藏的」一次最多返回的条数（按收藏时间倒序截取） */
    private const FAVORITE_LIST_LIMIT = 200;

    private const SYSTEM_KEY_FAV = 'fav';

    private const SHARE_CODE_LEN = 8;

    /** @var bool|null */
    private static $favoriteTableReady = null;

    private function favoriteTableReady(): bool
    {
        if (self::$favoriteTableReady !== null) {
            return self::$favoriteTableReady;
        }
        try {
            // 表不存在时 PDO 抛异常；只缓存「已就绪」，迁移跑完后无需重启 worker 即可恢复
            Db::name(self::FAVORITE_TABLE)->limit(1)->value('id');
        } catch (\Throwable $e) {
            return false;
        }
        self::$favoriteTableReady = true;

        return true;
    }

    private function assertFavoriteTableReady(): void
    {
        if (!$this->favoriteTableReady()) {
            throw new ApiException(ErrorCode::DependencyUnavailable);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function ensureSystemFav(int $userId): array
    {
        $existing = Db::name(self::TABLE)
            ->where('user_id', $userId)
            ->where('system_key', self::SYSTEM_KEY_FAV)
            ->find();
        if ($existing !== null) {
            return $this->formatPlaylist($existing, true);
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'user_id'    => $userId,
            'title'      => '我的收藏',
            'summary'    => '',
            'cover'      => '',
            'is_system'  => 1,
            'system_key' => self::SYSTEM_KEY_FAV,
            'visibility' => 0,
            'share_code' => null,
            'fav_count'  => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = Db::name(self::TABLE)->where('id', $id)->find();

        return $this->formatPlaylist($row, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMine(int $userId, string $kind = 'movies', int $vodId = 0): array
    {
        $this->ensureSystemFav($userId);
        $kind = $kind === 'midnight' ? 'midnight' : 'movies';
        $rows = Db::name(self::TABLE)
            ->where('user_id', $userId)
            ->where('kind', $kind)
            ->order('is_system', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        // vod_id > 0 时标出哪些片单已包含该影片（加入片单弹层里显示「已加入」）
        $joined = [];
        if ($vodId > 0 && !empty($rows)) {
            $ids = array_map('intval', array_column($rows, 'id'));
            $hit = Db::name(self::ITEM_TABLE)
                ->whereIn('playlist_id', $ids)
                ->where('vod_id', $vodId)
                ->column('playlist_id');
            foreach ($hit as $pid) {
                $joined[(int) $pid] = true;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $dto                 = $this->formatPlaylist($row, true);
            $dto['contains_vod'] = isset($joined[(int) $row['id']]);
            $out[]               = $dto;
        }

        return $out;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function explore(string $sort, int $page, int $perPage): array
    {
        $sort    = $sort === 'new' ? 'new' : 'hot';
        $page    = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        $query = Db::name(self::TABLE)->where('visibility', 1);
        $total = (int) (clone $query)->count();
        if ($sort === 'new') {
            $query->order('created_at', 'desc')->order('id', 'desc');
        } else {
            $query->order('fav_count', 'desc')->order('id', 'desc');
        }
        $rows  = $query->page($page, $perPage)->select()->toArray();
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->formatPlaylist($row, false);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id, ?int $viewerUserId): array
    {
        $row = $this->findPlaylistOrFail($id);
        $this->assertReadable($row, $viewerUserId);
        $dto             = $this->formatPlaylist($row, $viewerUserId !== null && (int) $row['user_id'] === $viewerUserId);
        $dto['items']    = $this->listItems((int) $row['id']);
        $dto['is_saved'] = $viewerUserId !== null && $this->isFavorited($viewerUserId, $id);

        return $dto;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFavorited(int $userId, string $kind = 'movies'): array
    {
        if (!$this->favoriteTableReady()) {
            return [];
        }
        $kind = $kind === 'midnight' ? 'midnight' : 'movies';
        // 先按收藏时间取出片单 id，再查片单本体（不 join，顺序以收藏时间为准）
        $ids = array_map('intval', Db::name(self::FAVORITE_TABLE)
            ->where('user_id', $userId)
            ->order('created_at', 'desc')
            ->order('id', 'desc')
            ->limit(self::FAVORITE_LIST_LIMIT)
            ->column('playlist_id'));
        if ($ids === []) {
            return [];
        }
        $byId = [];
        $rows = Db::name(self::TABLE)
            ->whereIn('id', $ids)
            ->where('kind', $kind)
            ->where('is_system', 0)
            ->where('visibility', 1) // 作者后来改成私有的片单，不能再从收藏列表里看到
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[] = $this->formatPlaylist($byId[$id], false);
            }
        }

        return $out;
    }

    public function isFavorited(int $userId, int $playlistId): bool
    {
        if ($userId < 1 || $playlistId < 1 || !$this->favoriteTableReady()) {
            return false;
        }

        return Db::name(self::FAVORITE_TABLE)
            ->where('user_id', $userId)
            ->where('playlist_id', $playlistId)
            ->find() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function favorite(int $userId, int $playlistId): array
    {
        $this->assertFavoriteTableReady();
        $row = $this->findPlaylistOrFail($playlistId);
        if ((int) $row['is_system'] === 1) {
            throw new ApiException(ErrorCode::KanjuthemePlaylistForbidden);
        }
        $this->assertReadable($row, $userId);
        if ((int) $row['user_id'] === $userId) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $already = $this->isFavorited($userId, $playlistId);
        if (!$already) {
            $now = date('Y-m-d H:i:s');
            try {
                // 插入与计数同事务：要么都成功，要么都不留痕
                Db::transaction(static function () use ($userId, $playlistId, $now): void {
                    Db::name(self::FAVORITE_TABLE)->insert([
                        'user_id'     => $userId,
                        'playlist_id' => $playlistId,
                        'created_at'  => $now,
                    ]);
                    Db::name(self::TABLE)->where('id', $playlistId)->update([
                        'fav_count'  => Db::raw('fav_count + 1'),
                        'updated_at' => $now,
                    ]);
                });
            } catch (\Throwable $e) {
                // 同一用户并发重复收藏会撞 uk_user_playlist：已存在就是幂等成功，其它错误照常抛出
                $raced = Db::name(self::FAVORITE_TABLE)
                    ->where('user_id', $userId)
                    ->where('playlist_id', $playlistId)
                    ->find();
                if ($raced === null) {
                    throw $e;
                }
            }
        }

        return ['playlist_id' => $playlistId, 'saved' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function unfavorite(int $userId, int $playlistId): array
    {
        $this->assertFavoriteTableReady();
        Db::transaction(static function () use ($userId, $playlistId): void {
            $deleted = Db::name(self::FAVORITE_TABLE)
                ->where('user_id', $userId)
                ->where('playlist_id', $playlistId)
                ->delete();
            // 只有真正删到一行才递减；IF 保证 UNSIGNED 列不会减到负数，并发取消也不会丢减量
            if ($deleted > 0) {
                Db::name(self::TABLE)->where('id', $playlistId)->update([
                    'fav_count'  => Db::raw('IF(fav_count > 0, fav_count - 1, 0)'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        });

        return ['playlist_id' => $playlistId, 'saved' => false];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(int $userId, string $title, string $summary = '', int $visibility = 0, string $kind = 'movies'): array
    {
        $title = mb_substr(trim($title), 0, 80);
        if ($title === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $summary    = mb_substr(trim($summary), 0, 200);
        $visibility = $visibility === 1 ? 1 : 0;
        $kind       = $kind       === 'midnight' ? 'midnight' : 'movies';
        $now        = date('Y-m-d H:i:s');
        $id         = (int) Db::name(self::TABLE)->insertGetId([
            'user_id'    => $userId,
            'title'      => $title,
            'summary'    => $summary,
            'cover'      => '',
            'kind'       => $kind,
            'is_system'  => 0,
            'system_key' => null,
            'visibility' => $visibility,
            'share_code' => null,
            'fav_count'  => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $row = Db::name(self::TABLE)->where('id', $id)->find();

        return $this->formatPlaylist($row, true);
    }

    /**
     * @param array{title?: string, summary?: string, visibility?: int, cover?: string} $patch
     *
     * @return array<string, mixed>
     */
    public function update(int $userId, int $id, array $patch): array
    {
        $row  = $this->findOwnedOrFail($id, $userId);
        $data = ['updated_at' => date('Y-m-d H:i:s')];
        if (array_key_exists('title', $patch)) {
            $title = mb_substr(trim((string) $patch['title']), 0, 80);
            if ($title === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $data['title'] = $title;
        }
        if (array_key_exists('summary', $patch)) {
            $data['summary'] = mb_substr(trim((string) $patch['summary']), 0, 200);
        }
        if (array_key_exists('cover', $patch)) {
            // 封面会进 `<img src>`：只收 http(s) 绝对地址或站内根相对路径（同站点配置 `url` 字段白名单），
            // 拒绝 `javascript:`/`data:`/协议相对 `//`，超长同样 422 而不是静默截断成坏地址
            $cover = trim((string) $patch['cover']);
            if (mb_strlen($cover) > 500 || preg_match(ConfigService::URL_OR_EMPTY, $cover) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $data['cover'] = $cover;
        }
        if (array_key_exists('visibility', $patch)) {
            $visibility = ((int) $patch['visibility']) === 1 ? 1 : 0;
            // 系统单强制私有
            if ((int) $row['is_system'] === 1) {
                $visibility = 0;
            }
            $data['visibility'] = $visibility;
        }
        Db::name(self::TABLE)->where('id', $id)->update($data);
        $fresh = Db::name(self::TABLE)->where('id', $id)->find();

        return $this->formatPlaylist($fresh, true);
    }

    public function delete(int $userId, int $id): void
    {
        $row = $this->findOwnedOrFail($id, $userId);
        if ((int) $row['is_system'] === 1) {
            throw new ApiException(ErrorCode::KanjuthemePlaylistSystemUndeletable);
        }
        Db::transaction(function () use ($id): void {
            Db::name(self::ITEM_TABLE)->where('playlist_id', $id)->delete();
            if ($this->favoriteTableReady()) {
                Db::name(self::FAVORITE_TABLE)->where('playlist_id', $id)->delete();
            }
            Db::name(self::TABLE)->where('id', $id)->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function addItem(int $userId, int $playlistId, int $vodId): array
    {
        $this->findOwnedOrFail($playlistId, $userId);
        $this->assertVodVisible($vodId);

        $existing = Db::name(self::ITEM_TABLE)
            ->where('playlist_id', $playlistId)
            ->where('vod_id', $vodId)
            ->find();
        if ($existing !== null) {
            return $this->formatItem($existing);
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::ITEM_TABLE)->insertGetId([
            'playlist_id' => $playlistId,
            'vod_id'      => $vodId,
            'sort'        => 0,
            'created_at'  => $now,
        ]);
        Db::name(self::TABLE)->where('id', $playlistId)->update(['updated_at' => $now]);
        $item = Db::name(self::ITEM_TABLE)->where('id', $id)->find();

        return $this->formatItem($item);
    }

    public function removeItem(int $userId, int $playlistId, int $vodId): void
    {
        $this->findOwnedOrFail($playlistId, $userId);
        Db::name(self::ITEM_TABLE)
            ->where('playlist_id', $playlistId)
            ->where('vod_id', $vodId)
            ->delete();
        Db::name(self::TABLE)->where('id', $playlistId)->update(['updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(int $userId, int $id): array
    {
        $row  = $this->findOwnedOrFail($id, $userId);
        $code = (string) ($row['share_code'] ?? '');
        if ($code === '') {
            $code = $this->generateShareCode();
            Db::name(self::TABLE)->where('id', $id)->update([
                'share_code' => $code,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $row = Db::name(self::TABLE)->where('id', $id)->find();
        }

        return $this->formatPlaylist($row, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function byCode(string $code, ?int $viewerUserId): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            throw new ApiException(ErrorCode::KanjuthemeShareNotFound);
        }
        $row = Db::name(self::TABLE)->where('share_code', $code)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::KanjuthemeShareNotFound);
        }
        $this->assertReadable($row, $viewerUserId);
        $dto          = $this->formatPlaylist($row, $viewerUserId !== null && (int) $row['user_id'] === $viewerUserId);
        $dto['items'] = $this->listItems((int) $row['id']);

        return $dto;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatPlaylist(array $row, bool $ownerView): array
    {
        $id        = (int) $row['id'];
        $itemCount = (int) Db::name(self::ITEM_TABLE)->where('playlist_id', $id)->count();
        $share     = $row['share_code'] ?? null;
        if ($share === '') {
            $share = null;
        }

        return [
            'id'         => $id,
            'user_id'    => (int) $row['user_id'],
            'title'      => (string) $row['title'],
            'summary'    => (string) $row['summary'],
            'cover'      => (string) $row['cover'],
            'kind'       => (string) ($row['kind'] ?? 'movies'),
            'is_system'  => (int) $row['is_system'] === 1,
            'system_key' => $row['system_key'] !== null && $row['system_key'] !== '' ? (string) $row['system_key'] : null,
            'visibility' => (int) $row['visibility'],
            'share_code' => $ownerView ? ($share !== null ? (string) $share : null) : null,
            'fav_count'  => (int) $row['fav_count'],
            'item_count' => $itemCount,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listItems(int $playlistId): array
    {
        $rows = Db::name(self::ITEM_TABLE)
            ->where('playlist_id', $playlistId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $vodIds = array_map(static fn (array $r): int => (int) $r['vod_id'], $rows);
        $vodMap = [];
        if ($vodIds !== []) {
            // ：禁用分类（含父分类禁用的子分类）下的影片不出现（同 #1700）。
            $vods = app(TypeVisibilityService::class)->excludeDisabled(Db::name('vod')
                ->whereIn('id', $vodIds)
                ->where('status', 1)
                ->whereNull('recycled_at'))
                ->field('id,name,pic,pic_thumb,remarks,hits,year,area,type_id')
                ->select()
                ->toArray();
            foreach ($vods as $v) {
                $vodMap[(int) $v['id']] = $v;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $item = $this->formatItem($row);
            $vod  = $vodMap[(int) $row['vod_id']] ?? null;
            if ($vod !== null) {
                $pic = (string) ($vod['pic'] ?? '');
                if ($pic === '') {
                    $pic = (string) ($vod['pic_thumb'] ?? '');
                }
                $item['vod'] = [
                    'id'      => (int) $vod['id'],
                    'name'    => (string) $vod['name'],
                    'pic'     => $pic,
                    'remarks' => (string) ($vod['remarks'] ?? ''),
                    'hits'    => (int) ($vod['hits'] ?? 0),
                    'year'    => (int) ($vod['year'] ?? 0),
                    'area'    => (string) ($vod['area'] ?? ''),
                    'type_id' => (int) ($vod['type_id'] ?? 0),
                ];
            } else {
                $item['vod'] = null;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatItem(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'playlist_id' => (int) $row['playlist_id'],
            'vod_id'      => (int) $row['vod_id'],
            'sort'        => (int) $row['sort'],
            'created_at'  => (string) $row['created_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findPlaylistOrFail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::KanjuthemePlaylistNotFound);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOwnedOrFail(int $id, int $userId): array
    {
        $row = $this->findPlaylistOrFail($id);
        if ((int) $row['user_id'] !== $userId) {
            throw new ApiException(ErrorCode::KanjuthemePlaylistForbidden);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertReadable(array $row, ?int $viewerUserId): void
    {
        if ((int) $row['visibility'] === 1) {
            return;
        }
        if ($viewerUserId !== null && (int) $row['user_id'] === $viewerUserId) {
            return;
        }
        throw new ApiException(ErrorCode::KanjuthemePlaylistForbidden);
    }

    private function assertVodVisible(int $vodId): void
    {
        if ($vodId <= 0) {
            throw new ApiException(ErrorCode::KanjuthemeVodNotFound);
        }
        $row = Db::name('vod')->where('id', $vodId)->where('status', 1)->whereNull('recycled_at')->field('id')->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::KanjuthemeVodNotFound);
        }
    }

    private function generateShareCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($attempt = 0; $attempt < 16; ++$attempt) {
            $code = '';
            for ($i = 0; $i < self::SHARE_CODE_LEN; ++$i) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $exists = Db::name(self::TABLE)->where('share_code', $code)->find();
            if ($exists === null) {
                return $code;
            }
        }
        throw new ApiException(ErrorCode::InternalError);
    }
}
