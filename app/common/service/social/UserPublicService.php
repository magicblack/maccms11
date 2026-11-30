<?php

declare(strict_types=1);

namespace app\common\service\social;

use think\facade\Db;

final class UserPublicService
{
    public function __construct(
        private readonly FollowService $followService,
        private readonly DynamicService $dynamicService,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function profile(int $id, int $viewerId): array
    {
        $profile = $this->followService->profile($id, $viewerId);

        return [
            'user_id'         => (int) $profile['user_id'],
            'display_name'    => $profile['nick_name'] ? (string) $profile['nick_name'] : (string) $profile['name'],
            'portrait'        => (string) $profile['portrait'],
            'created_at'      => (string) $profile['created_at'],
            'following_count' => (int) $profile['following_count'],
            'fans_count'      => (int) $profile['fans_count'],
            'dynamics_count'  => (int) $profile['dynamics_count'],
            'recent_dynamics' => array_map(self::formatDynamic(...), $profile['recent_dynamics']),
            'following'       => (bool) $profile['following'],
            'mutual'          => (bool) $profile['mutual'],
            'is_self'         => (bool) $profile['is_self'],
            'is_login'        => $viewerId > 0,
        ];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function following(int $id, array $query): array
    {
        return $this->followService->following($id, $query);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function followers(int $id, array $query): array
    {
        return $this->followService->followers($id, $query);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function feed(int $id, array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;
        $result  = $this->dynamicService->publicListForUser($id, $page, $perPage);

        return [
            'items' => array_map(static fn (array $row): array => self::formatDynamic([
                'id'         => $row['dynamics_id'],
                'user_id'    => $row['user_id'],
                'type'       => $row['dynamics_type'],
                'mid'        => $row['dyn_mid'],
                'rid'        => $row['dyn_rid'],
                'pid'        => $row['dyn_pid'],
                'text'       => $row['dyn_text'],
                'created_at' => date('Y-m-d H:i:s', (int) $row['dyn_time']),
            ]), $result['list']),
            'total'    => $result['total'],
            'page'     => $result['page'],
            'per_page' => $result['limit'],
        ];
    }

    /**
     * @return array{mutual: bool}
     */
    public function mutual(int $userId, int $targetId): array
    {
        return ['mutual' => $this->canCheckRelation($userId, $targetId) && $this->followService->isMutual($userId, $targetId)];
    }

    /**
     * @return array{following: bool, mutual: bool, following_count: int, fans_count: int}
     */
    public function status(int $userId, int $targetId): array
    {
        $canCheckRelation = $this->canCheckRelation($userId, $targetId);

        return [
            'following'       => $canCheckRelation && $this->followService->isFollowing($userId, $targetId),
            'mutual'          => $canCheckRelation && $this->followService->isMutual($userId, $targetId),
            'following_count' => $this->followService->followingCount($userId),
            'fans_count'      => $this->followService->fansCount($userId),
        ];
    }

    private function canCheckRelation(int $userId, int $targetId): bool
    {
        return $userId > 0 && $targetId > 0 && $userId                              !== $targetId
                           && Db::name('user')->where('id', $targetId)->value('id') !== null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, user_id: int, type: string, mid: int, rid: int, pid: int, text: string, created_at: string}
     */
    private static function formatDynamic(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'type'       => (string) $row['type'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'pid'        => (int) $row['pid'],
            'text'       => (string) $row['text'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
