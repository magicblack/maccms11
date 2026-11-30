<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\PageCacheInvalidator;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 内容资源检测：管理员启停 + 日志读写。
 *
 * 日志落 `content_check_log` 表，不写节点本地磁盘。每日探测见 {@see ContentCheckRunService}。
 */
final class ContentCheckAdminService
{
    public const STATE_UNCHECKED      = 0;
    public const STATE_OK             = 1;
    public const STATE_FAILING        = 2;
    public const STATE_DISABLED       = 3;
    public const STATE_ADMIN_DISABLED = 4;

    public const KIND_ALL = ['summary', 'fail', 'partial', 'disable', 'admin_disable', 'enable', 'recollect'];

    /** @var array<string, array{mid: int}> */
    public const MODULES = [
        'vod'   => ['mid' => 1],
        'art'   => ['mid' => 2],
        'manga' => ['mid' => 12],
    ];

    /**
     * 日志涉及的全部模块（v10 `ResourceCheck` 模块下拉，顺序同每日探测的遍历顺序）。
     * 演员/角色/网址没有检测列，只写日志，不能查看状态或启停（{@see self::MODULES}）。
     */
    public const LOG_MODULES = ['vod', 'manga', 'art', 'actor', 'role', 'website'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
    ) {
    }

    public function moduleByMid(int $mid): string
    {
        foreach (self::MODULES as $module => $cfg) {
            if ($cfg['mid'] === $mid) {
                return $module;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int}
     */
    public function listLogs(array $query): array
    {
        $page    = max(1, (int) ($query['page'] ?? 1));
        $perPage = (int) ($query['per_page'] ?? 50);
        if ($perPage < 1 || $perPage > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowed = ['date' => true, 'module' => true, 'kind' => true, 'id' => true, 'wd' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $module = isset($query['module']) ? (string) $query['module'] : '';
        if ($module !== '' && !in_array($module, self::LOG_MODULES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $kind = isset($query['kind']) ? (string) $query['kind'] : '';
        if ($kind !== '' && !in_array($kind, self::KIND_ALL, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $contentId = isset($query['id']) ? (int) $query['id'] : 0;
        if ($contentId < 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $wd = isset($query['wd']) ? trim((string) $query['wd']) : '';
        if (mb_strlen($wd) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 默认今天；显式空字符串 = 全部（按单条内容查看历史）
        $dateRaw = array_key_exists('date', $query) ? (string) $query['date'] : date('Y-m-d');
        if ($dateRaw !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $q = Db::name('content_check_log');
        if ($dateRaw !== '') {
            $q->whereDay('created_at', $dateRaw);
        }
        if ($module !== '') {
            $q->where('module', $module);
        }
        if ($kind !== '') {
            $q->where('kind', $kind);
        }
        if ($contentId > 0) {
            $q->where('content_id', $contentId);
        }
        if ($wd !== '') {
            $like = '%' . addcslashes($wd, '%_\\') . '%';
            $q->where(static function ($w) use ($like): void {
                $w->whereLike('name', $like)->whereOr('msg', 'like', $like);
            });
        }

        $total = (clone $q)->count();
        $rows  = $q->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_values(array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'time'       => strtotime((string) $r['created_at']) ?: 0,
            'created_at' => (string) $r['created_at'],
            'module'     => (string) $r['module'],
            'content_id' => (int) $r['content_id'],
            'name'       => (string) $r['name'],
            'kind'       => (string) $r['kind'],
            'result'     => (string) $r['result'],
            'msg'        => (string) $r['msg'],
        ], $rows));

        return ['items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => $total];
    }

    /**
     * @return array{dates: list<string>, modules: list<string>, progress: string}
     */
    public function meta(): array
    {
        /** @var \think\db\Query $dateQuery */
        $dateQuery = Db::name('content_check_log');
        $raw       = $dateQuery
            ->fieldRaw('DATE(created_at) AS d')
            ->group('DATE(created_at)')
            ->order('d', 'desc')
            ->limit(60)
            ->select()
            ->toArray();

        $dates = [];
        foreach ($raw as $row) {
            $d = (string) ($row['d'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $dates[] = $d;
            }
        }

        return [
            'dates'    => $dates,
            'modules'  => self::LOG_MODULES,
            'progress' => $this->progress(),
        ];
    }

    /**
     * 当日检测进度（v10 `ResourceCheck::index:40-48`），读每日探测的游标；从未跑过返回空串。
     */
    private function progress(): string
    {
        $raw    = Db::name('content_check_run')->where('id', 1)->value('cursor');
        $cursor = is_string($raw) ? json_decode($raw, true) : null;
        $date   = is_array($cursor) ? (string) ($cursor['date'] ?? '') : '';
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $mm) !== 1) {
            return '';
        }
        $date = $mm[1] . '-' . $mm[2] . '-' . $mm[3];
        if (!empty($cursor['done'])) {
            return (string) lang('admin.content_check.progress_done', [$date]);
        }
        $cur = self::LOG_MODULES[(int) ($cursor['idx'] ?? 0)] ?? '';

        return (string) lang('admin.content_check.progress_running', [
            $date,
            $cur !== '' ? (string) lang('admin.content_check.m_' . $cur) : '-',
            (int) ($cursor['last_id'] ?? 0),
        ]);
    }

    /**
     * @return array{id: int, name: string, status: int, check_state: int, check_reason: string, check_time: int}
     */
    public function record(string $module, int $id): array
    {
        if (!isset(self::MODULES[$module]) || $id < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $row = Db::name($module)->field(['id', 'name', 'status', 'check_state', 'check_reason', 'check_time'])
            ->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return [
            'id'           => (int) $row['id'],
            'name'         => (string) $row['name'],
            'status'       => (int) $row['status'],
            'check_state'  => (int) $row['check_state'],
            'check_reason' => (string) $row['check_reason'],
            'check_time'   => (int) $row['check_time'],
        ];
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array{affected: int}
     */
    public function enable(int $mid, array $ids, string $admin, string $reason = ''): array
    {
        $module = $this->moduleByMid($mid);
        $ids    = $this->normalizeIds($ids);
        if ($module === '' || $ids === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $reason = mb_substr(trim($reason), 0, 200);

        $rows = $this->adminRows($module, $ids, [self::STATE_FAILING, self::STATE_DISABLED, self::STATE_ADMIN_DISABLED]);
        foreach ($rows as $r) {
            $data = [
                'check_state'  => self::STATE_UNCHECKED,
                'check_reason' => '',
                'check_time'   => 0,
            ];
            if (in_array((int) $r['check_state'], [self::STATE_DISABLED, self::STATE_ADMIN_DISABLED], true)) {
                $data['status'] = 1;
            }
            Db::name($module)->where('id', (int) $r['id'])->update($data);
            $msg = (string) lang('admin.content_check.log_enabled', [$admin])
                . ($reason !== '' ? (string) lang('admin.content_check.reason_suffix', [$reason]) : '');
            $this->writeLog($module, (int) $r['id'], (string) $r['name'], 'enable', 'ok', $msg);
        }
        $this->afterStatusChange($module, $rows);

        return ['affected' => count($rows)];
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array{affected: int}
     */
    public function disable(int $mid, array $ids, string $admin, string $reason): array
    {
        $module = $this->moduleByMid($mid);
        $ids    = $this->normalizeIds($ids);
        $reason = mb_substr(trim($reason), 0, 200);
        if ($module === '' || $ids === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed, (string) lang('admin.content_check.reason_required'));
        }

        $rows = $this->adminRows($module, $ids, null);
        $msg  = (string) lang('admin.content_check.reason_admin', [$admin, $reason]);
        $now  = time();
        $done = [];
        foreach ($rows as $r) {
            if ((int) $r['check_state'] === self::STATE_ADMIN_DISABLED) {
                continue;
            }
            Db::name($module)->where('id', (int) $r['id'])->update([
                'status'       => 0,
                'check_state'  => self::STATE_ADMIN_DISABLED,
                'check_reason' => mb_substr($msg, 0, 250),
                'check_time'   => $now,
            ]);
            $this->writeLog($module, (int) $r['id'], (string) $r['name'], 'admin_disable', 'ok', $msg);
            $done[] = $r;
        }
        $this->afterStatusChange($module, $done);

        return ['affected' => count($done)];
    }

    /**
     * 采集更新了播放 / 章节地址（v10 `ContentCheck::recollectReset()`，）：检测失败 / 已自动停用的内容检测状态清零，
     * 自动停用的恢复上架；管理员停用（4）不动。条件更新以读到的状态为准，避免覆盖每日探测在此期间刚写入的状态。
     *
     * @return bool 是否重置了
     */
    public function recollectReset(string $module, int $id): bool
    {
        if (!isset(self::MODULES[$module])) {
            return false;
        }
        $row = Db::name($module)->field(['id', 'type_id', 'name', 'check_state'])->where('id', $id)->find();
        if ($row === null) {
            return false;
        }
        $state = (int) $row['check_state'];
        if (!in_array($state, [self::STATE_FAILING, self::STATE_DISABLED], true)) {
            return false;
        }

        $data = [
            'check_state'  => self::STATE_UNCHECKED,
            'check_reason' => '',
            'check_time'   => 0,
        ];
        if ($state === self::STATE_DISABLED) {
            $data['status'] = 1;
        }
        if (Db::name($module)->where('id', $id)->where('check_state', $state)->update($data) !== 1) {
            return false;
        }
        $this->writeLog($module, $id, (string) $row['name'], 'recollect', 'ok', (string) lang('admin.content_check.log_recollect'));
        $this->afterStatusChange($module, [$row]);

        return true;
    }

    public function writeLog(string $module, int $contentId, string $name, string $kind, string $result, string $msg): void
    {
        Db::name('content_check_log')->insert([
            'created_at' => date('Y-m-d H:i:s'),
            'module'     => $module,
            'content_id' => $contentId,
            'name'       => mb_substr($name, 0, 255),
            'kind'       => $kind,
            'result'     => $result,
            'msg'        => mb_substr($msg, 0, 500),
        ]);
    }

    /**
     * 照 v10 `ContentCheck::afterStatusChange()`：上下架后让前台立即看到——清内容缓存、
     * 同步搜索文档（status≠1 时 MeiliSyncService 删除文档），并失效详情页与分类列表页的页面缓存。
     *
     * 每日探测自动停用后同样调用（{@see ContentCheckRunService}）。
     *
     * @param list<array<string, mixed>> $rows
     */
    public function afterStatusChange(string $module, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->cacheKey->bumpDomain($module);
        $this->meiliSyncService->syncMany(self::MODULES[$module]['mid'], array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $this->pageCacheInvalidator->invalidateContentMany($module, array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'category_id' => (int) $r['type_id']],
            $rows,
        ));
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $v) {
            foreach (explode(',', (string) $v) as $part) {
                $n = (int) $part;
                if ($n > 0) {
                    $out[] = $n;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<int>      $ids
     * @param list<int>|null $states
     *
     * @return list<array<string, mixed>>
     */
    private function adminRows(string $module, array $ids, ?array $states): array
    {
        $q = Db::name($module)->field(['id', 'type_id', 'name', 'check_state'])->whereIn('id', $ids);
        if ($states !== null) {
            $q->whereIn('check_state', $states);
        }

        return array_values($q->select()->toArray());
    }
}
