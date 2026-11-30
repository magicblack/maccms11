<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;

/**
 * AI 短视频任务编排，照 v10 `addons/mpt/service/TaskRunner.php`：建任务 → 提交 MPT → 推进（查询进度、超时判失败、完成后下载成片）→ 重试。
 * 所有公开方法返回 `['ok' => bool, 'msg' => string, 'data' => array]`；`msg` 与任务 `error` 列都是脱敏后的文案（站点默认语言，v10 同）。
 *
 * **与 v10 的差异（无状态，均为架构强制）**：
 * - 整轮闸门：v10 `runtime/mpt/advance.lock` 文件锁 → Valkey 锁 {@see AivideoAdvanceLock}，多节点之间同样互斥；Valkey 不可用时照 v10
 *   「锁文件打不开」的处理退化为无闸门推进（单条任务仍有行级领取，不会重复处理同一条），并记一条日志。
 * - 成片：v10 下载到本地 `upload/mpt/<日期>-<n>/<md5>.mp4` → 下载到关闭即删的临时文件，再写进对象存储 `upload/mpt/<日期>/<md5>.mp4`，
 *   `result_url` 存对象存储键（与 v10 的相对路径同形，迁移来的旧成片也在 `upload/mpt/` 前缀下）。
 * - 推进触发：v10 的任务台轮询、`app_init` 兜底（本地锁文件）、cron URL → scheduler 每分钟 `php think aivideo:advance`。
 *
 * 完成后按 `auto_writeback` 写回影片播放组（{@see AivideoWriteBackService}，#750）。
 */
final class AivideoTaskService
{
    public const STATUS_NEW = 0;

    public const STATUS_READY = 1;

    public const STATUS_RUNNING = 2;

    public const STATUS_DONE = 3;

    public const STATUS_FAILED = 4;

    /** 推进中（内部租约态，对站长等同「生成中」）。 */
    public const STATUS_WORKING = 5;

    /** 「生成中」停留上限（秒），从最近一次提交起算（v10 `TASK_TTL`）。 */
    public const TASK_TTL = 7200;

    /** 领取后的租约（秒），过期视为推进者已死、放回队列（v10 `LEASE_SECONDS`）。 */
    public const LEASE_SECONDS = 600;

    /** 入库后超过这么久还是「已就绪」就补投一次（v10 `READY_STALE_SECONDS`）。 */
    public const READY_STALE_SECONDS = 300;

    /** 一轮推进的墙钟上限（秒），超过把剩下的留给下一轮（v10 `ADVANCE_DEADLINE`）。 */
    public const ADVANCE_DEADLINE = 90;

    /** 各语种默认音色，`voice_name` 留空时按站点默认语言取（v10 `TaskRunner::$defaultVoices`，键换成 v11 语言代码）。 */
    public const DEFAULT_VOICES = [
        'zh-Hans' => 'zh-CN-YunxiNeural-Male',
        'zh-Hant' => 'zh-TW-YunJheNeural-Male',
        'en'      => 'en-US-GuyNeural-Male',
        'ja'      => 'ja-JP-KeitaNeural-Male',
        'ko'      => 'ko-KR-InJoonNeural-Male',
        'de'      => 'de-DE-ConradNeural-Male',
        'fr'      => 'fr-FR-HenriNeural-Male',
        'es'      => 'es-ES-AlvaroNeural-Male',
        'pt'      => 'pt-PT-DuarteNeural-Male',
    ];

    /** 任务列表每页条数（v10 `Api::PAGE_SIZE`）。 */
    public const PAGE_SIZE = 20;

    private const TABLE = 'plugin_aivideo_task';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AivideoAdvanceLock $lock,
        private readonly int $maxDownloadBytes = AivideoSafety::MAX_DOWNLOAD_BYTES,
    ) {
    }

    /**
     * 读插件配置并按 v10 `TaskRunner::config()` 规范化、钳制。
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        $c = $this->configService->get('plugin.aivideo');

        $playFrom = strtolower(trim((string) ($c['play_from'] ?? 'aivideo')));
        $voice    = trim((string) ($c['voice_name'] ?? ''));
        $token    = trim((string) ($c['cron_token'] ?? ''));
        $bgm      = (string) ($c['bgm_type'] ?? 'random');

        return [
            'api_base'              => AivideoSafety::normalizeBase((string) ($c['api_base'] ?? '')),
            'api_key'               => AivideoSafety::sanitizeHeaderValue((string) ($c['api_key'] ?? '')),
            'timeout'               => AivideoSafety::clampTimeout((int) ($c['timeout'] ?? 20)),
            'verify_ssl'            => ($c['verify_ssl'] ?? true) !== false,
            'script_mode'           => in_array($c['script_mode'] ?? '', ['template', 'llm', 'remote'], true) ? (string) $c['script_mode'] : 'template',
            'play_from'             => preg_match('/^[a-z][a-z0-9_]{1,19}$/', $playFrom) === 1 ? $playFrom : '',
            'auto_writeback'        => ($c['auto_writeback'] ?? true) !== false,
            'video_aspect'          => in_array($c['video_aspect'] ?? '', ['9:16', '16:9', '1:1'], true) ? (string) $c['video_aspect'] : '9:16',
            'video_source'          => in_array($c['video_source'] ?? '', ['pexels', 'pixabay', 'coverr', 'local'], true) ? (string) $c['video_source'] : 'pexels',
            'local_materials'       => AivideoSafety::materialList(is_array($c['local_materials'] ?? null) ? $c['local_materials'] : []),
            'video_count'           => max(1, min(3, (int) ($c['video_count'] ?? 1))),
            'video_clip_duration'   => max(2, min(10, (int) ($c['video_clip_duration'] ?? 4))),
            'video_concat_mode'     => in_array($c['video_concat_mode'] ?? '', ['random', 'sequential'], true) ? (string) $c['video_concat_mode'] : 'random',
            'voice_name'            => $voice                           !== '' ? $voice : self::defaultVoice(),
            'subtitle_enabled'      => ($c['subtitle_enabled'] ?? true) !== false,
            'bgm_type'              => in_array($bgm, ['random', ''], true) ? $bgm : 'random',
            'poll_limit'            => max(1, min(20, (int) ($c['poll_limit'] ?? 5))),
            'poll_fallback_enabled' => ($c['poll_fallback_enabled'] ?? true) !== false,
            'cron_token'            => preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $token) === 1 ? $token : '',
        ];
    }

    /**
     * 建任务并提交给 MPT（v10 `TaskRunner::create()`）。
     *
     * @param string|array<int, mixed> $terms 素材关键词，逗号/换行分隔的文本或列表
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function create(int $vodId, int $adminId, string $subject, string $script, string|array $terms): array
    {
        $cfg = $this->config();
        if ($cfg['api_base'] === '' || $cfg['api_key'] === '') {
            return self::err(AivideoText::t('err_not_configured'));
        }
        // 写回需要合法的播放来源名，提交前就拦住，免得算力烧完才在写回那一步失败（v10 同）。
        if ($cfg['auto_writeback'] && $cfg['play_from'] === '') {
            return self::err(AivideoText::t('err_bad_play_from'));
        }
        /** @var array<string, mixed>|null $vod */
        $vod = $vodId > 0 ? Db::name('vod')->where('id', $vodId)->field('id,name,sub')->find() : null;
        if ($vod === null) {
            return self::err(AivideoText::t('err_vod_not_found'));
        }

        $subject = self::plainText($subject);
        $script  = self::plainText($script);
        if ($subject === '') {
            $name    = trim((string) $vod['name']);
            $sub     = trim((string) $vod['sub']);
            $subject = $name === '' ? '' : ($sub !== '' ? sprintf(AivideoText::t('tpl_subject_sub'), $name, $sub) : sprintf(AivideoText::t('tpl_title'), $name));
        }
        if ($subject === '') {
            return self::err(AivideoText::t('err_subject_required'));
        }
        $subject = mb_substr($subject, 0, 200, 'UTF-8');
        $script  = mb_substr($script, 0, 1000, 'UTF-8');

        $termList = [];
        foreach (is_string($terms) ? (preg_split('/[,，\n]+/u', $terms) ?: []) : $terms as $term) {
            if (!is_string($term) && !is_int($term) && !is_float($term)) {
                continue;
            }
            $term = mb_substr(self::plainText((string) $term), 0, 60, 'UTF-8');
            if ($term !== '' && !in_array($term, $termList, true)) {
                $termList[] = $term;
            }
            if (count($termList) >= 8) {
                break;
            }
        }

        // 只放任务内容；画幅、音色、素材源这些站点设置由 applyConfigParams() 在每次提交前按当前配置铺上去。
        $payload = ['video_subject' => $subject];
        if ($script !== '') {
            $payload['video_script'] = $script;
        }
        if ($termList !== []) {
            $payload['video_terms'] = $termList;
        }
        $payload = self::applyConfigParams($payload, $cfg);
        if ($payload === null) {
            return self::err(AivideoText::t('err_local_materials_required'));
        }

        $now = self::now();
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'mid'        => 1,
            'obj_id'     => (int) $vod['id'],
            'obj_name'   => mb_substr((string) $vod['name'], 0, 200, 'UTF-8'),
            'subject'    => $subject,
            'script'     => $script,
            'terms'      => implode(',', $termList),
            'params'     => self::json($payload),
            'status'     => self::STATUS_READY,
            'admin_id'   => $adminId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($id <= 0) {
            return self::err(AivideoText::t('err_task_create'));
        }

        return $this->submit($id, $cfg);
    }

    /**
     * 把已就绪（或重试）的任务提交给 MPT（v10 `TaskRunner::submit()`）。
     *
     * @param array<string, mixed>|null $cfg
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function submit(int $taskId, ?array $cfg = null): array
    {
        $cfg ??= $this->config();
        /** @var array<string, mixed>|null $task */
        $task = Db::name(self::TABLE)->where('id', $taskId)->find();
        if ($task === null) {
            return self::err(AivideoText::t('err_task_not_found'));
        }
        $payload = json_decode((string) $task['params'], true);
        if (!is_array($payload)) {
            return self::err(AivideoText::t('err_task_params'));
        }
        $payload = self::applyConfigParams($payload, $cfg);
        if ($payload === null) {
            $msg = AivideoText::t('err_local_materials_required');
            $this->markFailed($taskId, $msg);

            return self::err($msg);
        }

        $res = $this->client($cfg)->submit($payload);
        if (!$res['ok']) {
            $this->markFailed($taskId, $res['msg']);

            return self::err($res['msg']);
        }

        // submitted_at 是超时判据的锚点，每次提交都刷新（v10 `mpt_time_submit`）；params 写回真正发出去的那份。
        $now = self::now();
        Db::name(self::TABLE)->where('id', $taskId)->update([
            'remote_id'    => $res['data']['remote_id'],
            'status'       => self::STATUS_RUNNING,
            'progress'     => 0,
            'error'        => '',
            'params'       => self::json($payload),
            'submitted_at' => $now,
            'updated_at'   => $now,
        ]);

        return self::ok(['task_id' => $taskId]);
    }

    /**
     * 推进最旧的 N 条「生成中」任务（v10 `TaskRunner::advance()`）。整轮推进全站只能有一个在跑：抢不到锁立即返回 `busy=1`，不排队、不碰任何任务。
     * 不抛异常。
     *
     * @return array{ok: bool, msg: string, data: array<string, int>}
     */
    public function advance(int $limit = 0): array
    {
        try {
            try {
                $token = $this->lock->acquire();
            } catch (\Throwable $e) {
                Log::warning('aivideo advance: 推进锁不可用，本轮不加锁推进：' . AivideoSafety::safeMessage($e->getMessage()));

                return $this->advanceLocked($limit);
            }
            if ($token === null) {
                return self::ok(['checked' => 0, 'deferred' => 0, 'done' => 0, 'failed' => 0, 'pending' => 0, 'busy' => 1]);
            }
            try {
                return $this->advanceLocked($limit);
            } finally {
                try {
                    $this->lock->release($token);
                } catch (\Throwable) {
                    // 释放失败只会让锁多留到 TTL 过期，下一轮晚一点开始，不影响正确性。
                }
            }
        } catch (\Throwable $e) {
            Log::error('aivideo advance: ' . AivideoSafety::safeMessage($e->getMessage()));

            return self::err(AivideoSafety::safeMessage($e->getMessage()));
        }
    }

    /**
     * 重试：非「生成中/推进中」的任务压回「已就绪」再提交（v10 `TaskRunner::retry()`）。
     *
     * 上一次的成片对象不在这里删（v10 同）：它还挂在播放组上，新片出来之前删掉就是一段死链。新片写回、旧地址从播放组里被顶掉之后，
     * 由 {@see self::writeBack()} 做引用判定后回收。
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function retry(int $taskId): array
    {
        /** @var array<string, mixed>|null $task */
        $task = Db::name(self::TABLE)->where('id', $taskId)->find();
        if ($task === null) {
            return self::err(AivideoText::t('err_task_not_found'));
        }
        if (in_array((int) $task['status'], [self::STATUS_RUNNING, self::STATUS_WORKING], true)) {
            return self::err(AivideoText::t('err_task_running'));
        }
        $claimed = Db::name(self::TABLE)
            ->where('id', $taskId)
            ->whereNotIn('status', [self::STATUS_RUNNING, self::STATUS_WORKING])
            ->update([
                'status'     => self::STATUS_READY,
                'result_url' => '',
                'remote_id'  => '',
                'progress'   => 0,
                'error'      => '',
                'updated_at' => self::bumped((string) $task['updated_at']),
            ]);
        if ($claimed === 0) {
            return self::err(AivideoText::t('err_task_running'));
        }

        return $this->submit($taskId);
    }

    /**
     * 任务列表（v10 `Api::status()`）：每页 20 条、按 id 倒序；`task_id` 优先于 `vod_id` 筛选；页码超过末页时钳到末页。
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_count: int}
     */
    public function list(int $page, int $taskId = 0, int $vodId = 0): array
    {
        $filter = static function () use ($taskId, $vodId): \think\db\BaseQuery {
            $query = Db::name(self::TABLE);
            if ($taskId > 0) {
                $query->where('id', $taskId);
            } elseif ($vodId > 0) {
                $query->where('mid', 1)->where('obj_id', $vodId);
            }

            return $query;
        };
        $total     = (int) $filter()->count();
        $pageCount = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page      = min(max(1, $page), $pageCount);
        $rows      = $filter()->order('id', 'desc')->limit(($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)->select()->toArray();

        return ['items' => array_values(array_map(self::rowForApi(...), $rows)), 'total' => $total, 'page' => $page, 'page_count' => $pageCount];
    }

    /**
     * 选影片（v10 `Api::searchVod()`）：纯数字按 id，否则名称模糊匹配（`\ % _` 转义），最多 20 条，id 倒序。
     *
     * @return list<array{id: int, name: string, year: int, class: string}>
     */
    public function searchVods(string $keyword): array
    {
        $query = Db::name('vod')->field('id,name,year')->order('id', 'desc')->limit(20);
        if (ctype_digit($keyword)) {
            $query->where('id', (int) $keyword);
        } else {
            $query->whereLike('name', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword) . '%');
        }
        $rows   = $query->select()->toArray();
        $reader = app(\app\common\service\content\ContentTaxonomyReader::class);

        return array_values(array_map(static fn (array $r): array => [
            'id'    => (int) $r['id'],
            'name'  => (string) $r['name'],
            'year'  => (int) $r['year'],
            'class' => implode(',', $reader->classNames(1, (int) $r['id'])),
        ], $rows));
    }

    /**
     * 删除任务（v10 `TaskRunner::remove()`）：推进中（5）的不能删——判断写在 delete 的条件里，删不掉就是此刻正被推进；
     * 先删行再动成片，成片仍被引用时保留（{@see self::orphans()}）。
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function remove(int $taskId): array
    {
        /** @var array<string, mixed>|null $task */
        $task = Db::name(self::TABLE)->where('id', $taskId)->find();
        if ($task === null) {
            return self::err(AivideoText::t('err_task_not_found'));
        }
        $deleted = Db::name(self::TABLE)->where('id', $taskId)->where('status', '<>', self::STATUS_WORKING)->delete();
        if ($deleted === 0) {
            return self::err(AivideoText::t('err_task_running'));
        }
        $this->deleteOrphans([(string) $task['result_url'] => [(int) $task['obj_id']]]);

        return self::ok([]);
    }

    /**
     * 批量删除（v10 `TaskRunner::removeMany()`）：推进中的一条都不碰；同一个成片被多条任务共享时，相关影片全部收进引用检查。
     *
     * @param array<int, int> $taskIds
     *
     * @return int 实际删掉的行数
     */
    public function removeMany(array $taskIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }
        $rows = Db::name(self::TABLE)->whereIn('id', $ids)->where('status', '<>', self::STATUS_WORKING)->field('id,obj_id,result_url')->select()->toArray();
        if ($rows === []) {
            return 0;
        }
        $files = [];
        foreach ($rows as $row) {
            $key = trim((string) $row['result_url']);
            if ($key !== '') {
                $files[$key][] = (int) $row['obj_id'];
            }
        }
        $deleted = (int) Db::name(self::TABLE)->whereIn('id', array_column($rows, 'id'))->where('status', '<>', self::STATUS_WORKING)->delete();
        if ($deleted > 0) {
            $this->deleteOrphans($files);
        }

        return $deleted;
    }

    /**
     * 清理历史（v10 `Api::cleanup()`）：完成/失败且最后更新早于 `days` 天的任务，单次最多 500 条。`days` 钳到 1-365——
     * 负数或 0 会让阈值落到现在甚至未来，等于把全部完成/失败的任务连同刚完成的一起删掉。
     */
    public function cleanup(int $days): int
    {
        $days = max(1, min(365, $days));
        $ids  = Db::name(self::TABLE)
            ->whereIn('status', [self::STATUS_DONE, self::STATUS_FAILED])
            ->where('updated_at', '<', self::now(-$days * 86400))
            ->order('id', 'asc')
            ->limit(500)
            ->column('id');

        return $this->removeMany(array_map('intval', $ids));
    }

    /**
     * 卸载前回收孤立成片（v10 `TaskRunner::purgeOrphanResults()`）：分批把任务的 `result_url` 清空，再按 {@see self::deleteOrphans()} 判定——
     * 仍被影片播放地址引用的成片保留（删了那个播放组就成死链），其余删除。先清空再判定，是为了不让这些任务自己算成引用者；下一步就删表。
     *
     * @return int 删除的对象数（判定为孤立的成片键数）
     */
    public function purgeOrphanResults(int $max = 20000): int
    {
        $handled = 0;
        while ($handled < $max) {
            $rows = Db::name(self::TABLE)->where('result_url', '<>', '')->field('id,obj_id,result_url')->order('id', 'asc')->limit(200)->select()->toArray();
            if ($rows === []) {
                break;
            }
            $files = [];
            foreach ($rows as $row) {
                $files[trim((string) $row['result_url'])][] = (int) $row['obj_id'];
            }
            Db::name(self::TABLE)->whereIn('id', array_column($rows, 'id'))->update(['result_url' => '']);
            $handled += $this->deleteOrphans($files);
        }

        return $handled;
    }

    /**
     * 连通性检测（v10 `Api::ping()`）。
     *
     * @return array{ok: bool, msg: string, data: array<string, mixed>}
     */
    public function ping(): array
    {
        return $this->client($this->config())->ping();
    }

    /**
     * 删掉没人再引用的成片对象（v10 `filterOrphans()` + `deleteResultFile()`）。两道检查缺一不可：
     *   1. 相关影片的播放地址里还挂着它（`vod_play_url.url` 含成片键，写回存键或完整对象地址都能命中）——删了那个播放组就成死链；
     *   2. 别的任务记录的 `result_url` 还是它（同一个成片可能被多条任务共享）。
     * 只删 `upload/mpt/` 前缀、不含 `..` 的键，站长手工填的外站地址或站内其它文件一律不动。调用方必须先删掉本次的任务行。
     *
     * @param array<string, list<int>> $files 成片键 => 相关影片 id
     *
     * @return int 删除的对象数
     */
    private function deleteOrphans(array $files): int
    {
        $deleted = 0;
        foreach ($files as $key => $vodIds) {
            $key = (string) $key;
            if ($key === '' || !str_starts_with($key, 'upload/mpt/') || str_contains($key, '..')) {
                continue;
            }
            if (Db::name(self::TABLE)->where('result_url', $key)->count() > 0) {
                continue;
            }
            $vodIds = array_values(array_filter($vodIds, static fn (int $id): bool => $id > 0));
            if ($vodIds !== [] && Db::name('vod_play_url')->whereIn('vod_id', $vodIds)->whereLike('url', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $key) . '%')->count() > 0) {
                continue;
            }
            try {
                Filesystem::disk('s3')->delete($key);
                ++$deleted;
            } catch (\Throwable $e) {
                Log::warning('aivideo 删除成片失败：' . AivideoSafety::safeMessage($e->getMessage()));
            }
        }

        return $deleted;
    }

    /**
     * v10 `Api::rowForApi()`；`url` 是成片的可访问地址。
     *
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function rowForApi(array $r): array
    {
        $key = (string) $r['result_url'];
        $url = '';
        if ($key !== '') {
            try {
                $url = Filesystem::disk('s3')->url($key);
            } catch (\Throwable) {
                $url = '';
            }
        }

        return [
            'task_id'    => (int) $r['id'],
            'vod_id'     => (int) $r['obj_id'],
            'vod_name'   => (string) $r['obj_name'],
            'subject'    => (string) $r['subject'],
            'status'     => (int) $r['status'] === self::STATUS_WORKING ? self::STATUS_RUNNING : (int) $r['status'],
            'progress'   => (int) $r['progress'],
            'error'      => (string) $r['error'],
            'result_key' => $key,
            'url'        => $url,
            'created_at' => (string) $r['created_at'],
        ];
    }

    public function markFailed(int $taskId, string $msg): void
    {
        $msg = mb_substr($msg, 0, 200, 'UTF-8');
        Db::name(self::TABLE)->where('id', $taskId)->update([
            'status'     => self::STATUS_FAILED,
            'error'      => $msg,
            'updated_at' => self::now(),
        ]);
        Log::warning('aivideo task#' . $taskId . ' 失败：' . $msg);
    }

    /**
     * @return array{ok: bool, msg: string, data: array<string, int>}
     */
    private function advanceLocked(int $limit): array
    {
        $cfg   = $this->config();
        $limit = max(1, min(20, $limit > 0 ? $limit : (int) $cfg['poll_limit']));

        $this->reclaimExpiredLeases();
        $this->resubmitStaleReady($cfg);

        $rows     = Db::name(self::TABLE)->where('status', self::STATUS_RUNNING)->order('updated_at', 'asc')->order('id', 'asc')->limit($limit)->select()->toArray();
        $client   = $this->client($cfg);
        $counts   = ['checked' => 0, 'deferred' => 0, 'done' => 0, 'failed' => 0, 'pending' => 0, 'busy' => 0];
        $deadline = time() + self::ADVANCE_DEADLINE;

        foreach ($rows as $task) {
            $id = (int) $task['id'];
            if (time() >= $deadline) {
                ++$counts['deferred'];
                ++$counts['pending'];

                continue;
            }
            ++$counts['checked'];

            // 领取：把行移出可领取集合（RUNNING → WORKING），同一条任务只有一个推进者；时间戳必须变化，affected rows 才只反映「有没有抢到」。
            $claimed = Db::name(self::TABLE)
                ->where('id', $id)
                ->where('status', self::STATUS_RUNNING)
                ->where('updated_at', $task['updated_at'])
                ->update(['status' => self::STATUS_WORKING, 'updated_at' => self::bumped((string) $task['updated_at'])]);
            if ($claimed === 0) {
                ++$counts['pending'];

                continue;
            }

            try {
                $outcome = $this->advanceOne($task, $cfg, $client);
            } catch (\Throwable $e) {
                $msg = AivideoSafety::safeMessage($e->getMessage(), [(string) $cfg['api_key']]);
                Log::error('aivideo advance task#' . $id . ': ' . $msg);
                $this->markFailed($id, $msg);
                $outcome = 'failed';
            }
            ++$counts[$outcome];
        }
        if ($counts['deferred'] > 0) {
            Log::info('aivideo advance: deadline reached, ' . $counts['deferred'] . ' task(s) deferred to next round');
        }

        return self::ok($counts);
    }

    /**
     * 推进单条任务，调用方已领取（状态 WORKING）。返回 pending 的路径都先归还租约。
     *
     * @param array<string, mixed> $task
     * @param array<string, mixed> $cfg
     *
     * @return 'done'|'failed'|'pending'
     */
    private function advanceOne(array $task, array $cfg, MptClient $client): string
    {
        $id = (int) $task['id'];
        if ((string) $task['remote_id'] === '') {
            $this->markFailed($id, AivideoText::t('err_no_remote_id'));

            return 'failed';
        }
        // 超时锚点是最近一次提交的时刻（重试旧任务不会被当场判超时）；迁来的旧行没有它时回落到入库时刻（v10 同）。
        $anchor = strtotime((string) ($task['submitted_at'] ?? '') ?: (string) $task['created_at']);
        if ($anchor !== false && time() - $anchor > self::TASK_TTL) {
            $this->markFailed($id, AivideoText::t('err_timeout'));

            return 'failed';
        }

        $res = $client->queryTask((string) $task['remote_id']);
        if (!$res['ok']) {
            $this->releaseLease($id);

            return 'pending';
        }
        $d = $res['data'];
        if ($d['failed'] === true) {
            $this->markFailed($id, (string) $d['error'] !== '' ? (string) $d['error'] : AivideoText::t('err_remote_failed'));

            return 'failed';
        }
        if ($d['done'] === true) {
            return $this->finish($task, (string) $d['path'], $client) ? 'done' : 'failed';
        }
        $this->releaseLease($id, (int) $d['progress']);

        return 'pending';
    }

    /**
     * 下载成片到临时文件（关闭即删）→ 写进对象存储 → 置完成。超过下载上限或下载失败时任务失败、对象存储不写。
     *
     * @param array<string, mixed> $task
     */
    private function finish(array $task, string $relPath, MptClient $client): bool
    {
        $id  = (int) $task['id'];
        $tmp = tmpfile();
        if ($tmp === false) {
            $this->markFailed($id, AivideoText::t('err_download_failed'));

            return false;
        }
        try {
            $dl = $client->download($relPath, $tmp);
            if (!$dl['ok']) {
                $this->markFailed($id, $dl['msg']);

                return false;
            }
            rewind($tmp);
            $key = 'upload/mpt/' . date('Ymd') . '/' . md5(uniqid('', true) . '_' . (int) $task['obj_id']) . '.mp4';
            Filesystem::disk('s3')->writeStream($key, $tmp);
        } finally {
            fclose($tmp);
        }

        Db::name(self::TABLE)->where('id', $id)->update([
            'result_url' => $key,
            'progress'   => 100,
            'status'     => self::STATUS_DONE,
            'error'      => '',
            'updated_at' => self::now(),
        ]);

        $cfg = $this->config();
        if ($cfg['auto_writeback']) {
            $this->writeBack($task, $key, (string) $cfg['play_from']);
        }

        return true;
    }

    /**
     * 完成后写回影片播放组：写回失败不回滚任务状态，只把原因记在 `error` 上让站长在任务台看到；
     * 写回成功后回收被顶掉的旧成片（引用判定同删除任务）。
     *
     * @param array<string, mixed> $task
     */
    private function writeBack(array $task, string $key, string $playFrom): void
    {
        $vodId = (int) $task['obj_id'];
        try {
            $wb = app(AivideoWriteBackService::class)->writeBack($vodId, $key, $playFrom);
        } catch (\Throwable $e) {
            Log::error('aivideo 写回失败：' . AivideoSafety::safeMessage($e->getMessage()));
            $wb = ['ok' => false, 'msg' => AivideoSafety::safeMessage($e->getMessage()), 'replaced' => []];
        }
        if (!$wb['ok']) {
            Db::name(self::TABLE)->where('id', (int) $task['id'])->update(['error' => mb_substr($wb['msg'], 0, 500)]);

            return;
        }
        $files = [];
        foreach ($wb['replaced'] as $old) {
            $old = ltrim(trim($old), '/');
            if ($old !== '' && $old !== $key) {
                $files[$old] = [$vodId];
            }
        }
        $this->deleteOrphans($files);
    }

    /** 租约过期的「推进中」放回「生成中」（推进者中途死掉的兜底，v10 `reclaimExpiredLeases()`）。 */
    private function reclaimExpiredLeases(): void
    {
        Db::name(self::TABLE)
            ->where('status', self::STATUS_WORKING)
            ->where('updated_at', '<', self::now(-self::LEASE_SECONDS))
            ->update(['status' => self::STATUS_RUNNING, 'updated_at' => self::now()]);
    }

    /**
     * 补投入库后没提交出去的任务，每轮最多一条（v10 `resubmitStaleReady()`）。先推时间戳抢占，抢到的才提交，免得两个推进者各提交一次。
     *
     * @param array<string, mixed> $cfg
     */
    private function resubmitStaleReady(array $cfg): void
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name(self::TABLE)
            ->where('status', self::STATUS_READY)
            ->where('updated_at', '<', self::now(-self::READY_STALE_SECONDS))
            ->order('updated_at', 'asc')
            ->find();
        if ($row === null) {
            return;
        }
        $id      = (int) $row['id'];
        $claimed = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_READY)
            ->where('updated_at', $row['updated_at'])
            ->update(['updated_at' => self::bumped((string) $row['updated_at'])]);
        if ($claimed === 0) {
            return;
        }
        try {
            $this->submit($id, $cfg);
        } catch (\Throwable $e) {
            $msg = AivideoSafety::safeMessage($e->getMessage(), [(string) $cfg['api_key']]);
            Log::error('aivideo resubmit ready task#' . $id . ': ' . $msg);
            $this->markFailed($id, $msg);
        }
    }

    private function releaseLease(int $taskId, ?int $progress = null): void
    {
        $update = ['status' => self::STATUS_RUNNING, 'updated_at' => self::now()];
        if ($progress !== null) {
            $update['progress'] = $progress;
        }
        Db::name(self::TABLE)->where('id', $taskId)->update($update);
    }

    /**
     * 站点设置那部分参数按**当前**配置重铺（v10 `applyConfigParams()`）：任务内容（主题、脚本、关键词）保留快照，画幅、音色、素材源等
     * 每次提交都用当下的设置；`video_materials` 先清掉再按需重建。素材源选了 local 却没填素材名返回 null。
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>|null
     */
    private static function applyConfigParams(array $payload, array $cfg): ?array
    {
        foreach (['video_aspect', 'video_source', 'video_count', 'video_clip_duration', 'video_concat_mode', 'voice_name', 'subtitle_enabled', 'bgm_type'] as $key) {
            $payload[$key] = $cfg[$key];
        }
        unset($payload['video_materials']);
        if ($cfg['video_source'] === 'local') {
            if ($cfg['local_materials'] === []) {
                return null;
            }
            $payload['video_materials'] = array_map(static fn (string $name): array => ['provider' => 'local', 'url' => $name, 'duration' => 0], $cfg['local_materials']);
        }

        return $payload;
    }

    /** @param array<string, mixed> $cfg */
    private function client(array $cfg): MptClient
    {
        return new MptClient($cfg, app(SafeHttpClient::class), $this->maxDownloadBytes);
    }

    private static function defaultVoice(): string
    {
        try {
            $lang = (string) (app(ConfigService::class)->get('lang')['default'] ?? '');
        } catch (\Throwable) {
            $lang = '';
        }

        return self::DEFAULT_VOICES[$lang] ?? self::DEFAULT_VOICES['en'];
    }

    /** 去标签 → 解实体 → 再去标签 → 折叠空白（v10 `plainText()`）。 */
    private static function plainText(string $s): string
    {
        $s = strip_tags(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function now(int $offset = 0): string
    {
        return date('Y-m-d H:i:s', time() + $offset);
    }

    /** 新时间戳：与旧值同一秒时再往后挪 1 秒，保证乐观锁的 update 一定改动了行（v10 同）。 */
    private static function bumped(string $seen): string
    {
        $now = self::now();

        return $now === $seen ? date('Y-m-d H:i:s', time() + 1) : $now;
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{ok: true, msg: string, data: array<string, mixed>}
     */
    private static function ok(array $data): array
    {
        return ['ok' => true, 'msg' => '', 'data' => $data];
    }

    /** @return array{ok: false, msg: string, data: array<string, mixed>} */
    private static function err(string $msg): array
    {
        return ['ok' => false, 'msg' => $msg, 'data' => []];
    }
}
