<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

use think\facade\Db;

/**
 * 资源检测每日探测。
 *
 * 每天对已审核（`status=1`、未回收）的内容做一轮检测，由定时任务（`action_type=content_check`，v10 内置任务每 5 分钟一次）分多次续跑：
 * 单次最多跑 {@see self::TIME_BUDGET} 秒，到点保存游标退出。
 *
 * - 视频：每条播放线路取第一集；全部线路失效才算失败，部分失效只记原因。
 * - 漫画：第一条线路的首话、末话（只有一话时只取首话）的第一张图；全部失效才算失败。
 * - 文章（小说）/演员/角色/网址：只检测封面，失败只记录不停用；演员/角色/网址没有检测列，只写日志。
 * - 连续 {@see self::FAIL_LIMIT} 天失败的视频 / 漫画自动停用（`status=0`、`check_state=3`），锁定（`is_locked=1`）的不停用；
 *   `auto_disable` 关闭时只记录不下架。
 * - 断路器：一批地址无一可用且有网络层失败、外网探测也不通 → 视为本机断网，本批不写任何状态、游标不前进，下次从这一批续跑。
 *
 * 游标与防重入锁存 `content_check_run` 表（恒一行），日志存 `content_check_log` 表并在换日时清理 {@see self::LOG_KEEP_DAYS} 天前的行——
 * 不写节点本地磁盘（v10 是 `data/content_check_log/` 下的文件）。
 */
final class ContentCheckRunService
{
    public const FAIL_LIMIT    = 2;
    public const LOG_KEEP_DAYS = 30;
    public const TIME_BUDGET   = 240;
    public const BATCH         = 100;

    /**
     * 租约锁时长：每批开始前续租，所以只需盖住「一批探测 + 剩余预算」；进程被杀时到期自动释放。
     * 续租失败（租约已过期被别的进程拿走）立即停止，不让两个进程同时判定同一批——否则后一个读到前一个刚写的
     * `check_state=2`，会把只失败了一天的内容当成连续两天而停用。
     */
    private const LOCK_SECONDS = self::TIME_BUDGET + 600;

    /** 本进程持有的租约到期时刻（同时作为持有凭证，续租/释放都以它为条件）。 */
    private int $lease = 0;

    /**
     * v10 `ContentCheck::$modules`（顺序即遍历顺序，与 {@see ContentCheckAdminService::LOG_MODULES} 一致）：`disable` 失败是否自动停用；`cols` 是否有 check_* 列；`kind` 检测方式。
     *
     * @var array<string, array{disable: bool, cols: bool, kind: 'play'|'chapter'|'pic'}>
     */
    public const MODULES = [
        'vod'     => ['disable' => true, 'cols' => true, 'kind' => 'play'],
        'manga'   => ['disable' => true, 'cols' => true, 'kind' => 'chapter'],
        'art'     => ['disable' => false, 'cols' => true, 'kind' => 'pic'],
        'actor'   => ['disable' => false, 'cols' => false, 'kind' => 'pic'],
        'role'    => ['disable' => false, 'cols' => false, 'kind' => 'pic'],
        'website' => ['disable' => false, 'cols' => false, 'kind' => 'pic'],
    ];

    /** @var callable(): int */
    private $clock;

    /**
     * 探测传输与外网探测默认用真实 curl 实现；测试在容器里绑定接口名即可替换（容器对有默认值的对象参数先看是否已绑定）。
     */
    public function __construct(
        private readonly ContentCheckAdminService $admin,
        private readonly ContentProbeTransportInterface $transport = new CurlContentProbeTransport(),
        private readonly ContentCheckEgressProbeInterface $egress = new ContentCheckEgressProbe(),
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * 定时任务入口：续跑当天的检测，超出 {@see self::TIME_BUDGET} 后保存游标退出。
     *
     * @return string 运行摘要（v10 `run_tip` / `breaker` / `running`）
     */
    public function run(bool $autoDisable = true): string
    {
        $start = ($this->clock)();
        if (!$this->acquireLock($start)) {
            return (string) lang('admin.content_check.running');
        }

        try {
            $today  = date('Ymd', $start);
            $cursor = $this->loadCursor();
            if (($cursor['date'] ?? null) !== $today) {
                $cursor = ['date' => $today, 'idx' => 0, 'last_id' => 0, 'done' => false, 'stat' => []];
                $this->purgeLogs($start);
            }
            $names   = array_keys(self::MODULES);
            $checked = 0;
            $outage  = false;

            while (empty($cursor['done']) && ($this->clock)() - $start < self::TIME_BUDGET) {
                if (!$this->renewLock()) {
                    break;
                }
                if ($cursor['idx'] >= count($names)) {
                    $cursor['done'] = true;

                    break;
                }
                $m    = $names[$cursor['idx']];
                $rows = $this->fetchBatch($m, (int) $cursor['last_id']);
                if ($rows === []) {
                    $st = $cursor['stat'][$m] ?? [];
                    $this->admin->writeLog($m, 0, '', 'summary', 'ok', (string) lang('admin.content_check.summary', [
                        (int) ($st['checked'] ?? 0),
                        (int) ($st['fail'] ?? 0),
                        (int) ($st['disabled'] ?? 0),
                        (int) ($st['partial'] ?? 0),
                    ]));
                    ++$cursor['idx'];
                    $cursor['last_id'] = 0;
                    $this->saveCursor($cursor);

                    continue;
                }
                $stat = $this->checkRows($m, $rows, $autoDisable);
                if ($stat === false) {
                    // 探测期间租约被别的进程接手：本批结果作废，交给对方
                    break;
                }
                if ($stat === null) {
                    // 断路器：本机网络故障，本批不写任何状态、游标不前进，下次定时任务从这一批续跑
                    $outage = true;
                    $this->admin->writeLog($m, 0, '', 'summary', 'fail', (string) lang('admin.content_check.breaker'));

                    break;
                }
                foreach ($stat as $k => $v) {
                    $cursor['stat'][$m][$k] = (int) ($cursor['stat'][$m][$k] ?? 0) + $v;
                }
                $checked += count($rows);
                $last              = end($rows);
                $cursor['last_id'] = (int) $last['id'];
                $this->saveCursor($cursor);
            }
            $this->saveCursor($cursor);
        } finally {
            $this->releaseLock();
        }

        if ($outage) {
            return (string) lang('admin.content_check.breaker');
        }

        return (string) lang('admin.content_check.run_tip', [
            $checked,
            (string) lang(empty($cursor['done']) ? 'admin.content_check.pass_continue' : 'admin.content_check.pass_done'),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchBatch(string $m, int $lastId): array
    {
        $cfg    = self::MODULES[$m];
        $fields = ['id', 'name', 'is_locked'];
        if ($cfg['kind'] === 'pic') {
            $fields[] = 'pic';
        }
        if ($cfg['cols']) {
            $fields[] = 'check_state';
            $fields[] = 'type_id';
        }

        $rows = Db::name($m)->field($fields)
            ->where('id', '>', $lastId)
            ->where('status', 1)
            ->whereNull('recycled_at')
            ->order('id', 'asc')
            ->limit(self::BATCH)
            ->select()
            ->toArray();

        return array_values($rows);
    }

    /**
     * 每条内容生成待测地址：内容 ID => [[label, url, type], ...]，type 为 play / image。
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, list<array{0: string, 1: string, 2: 'play'|'image'}>>
     */
    private function targets(string $m, array $rows): array
    {
        $ids  = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $kind = self::MODULES[$m]['kind'];
        $out  = array_fill_keys($ids, []);

        if ($kind === 'play') {
            $sources = Db::name('vod_play_source')->whereIn('vod_id', $ids)->field(['vod_id', 'sid', 'flag'])->order(['vod_id' => 'asc', 'sid' => 'asc'])->select()->toArray();
            $first   = [];
            foreach (Db::name('vod_play_url')->whereIn('vod_id', $ids)->field(['vod_id', 'sid', 'nid', 'url'])->order(['vod_id' => 'asc', 'sid' => 'asc', 'nid' => 'asc'])->select()->toArray() as $u) {
                $first[(int) $u['vod_id']][(int) $u['sid']] ??= (string) $u['url'];
            }
            $index = [];
            foreach ($sources as $s) {
                $vodId = (int) $s['vod_id'];
                $i     = $index[$vodId] = ($index[$vodId] ?? 0) + 1;
                $url   = self::normalizeUrl($first[$vodId][(int) $s['sid']] ?? '');
                if ($url !== '') {
                    $out[$vodId][] = [(string) $s['flag'] !== '' ? (string) $s['flag'] : ('#' . $i), $url, 'play'];
                }
            }
        } elseif ($kind === 'chapter') {
            $chapters = [];
            foreach (Db::name('manga_chapter')->whereIn('manga_id', $ids)->field(['manga_id', 'sid', 'nid', 'name', 'url', 'pages'])->order(['manga_id' => 'asc', 'sid' => 'asc', 'nid' => 'asc'])->select()->toArray() as $c) {
                $mangaId = (int) $c['manga_id'];
                // 只取第一条线路（v10 `explode('$$$', manga_chapter_url)[0]`）
                if (isset($chapters[$mangaId]) && $chapters[$mangaId][0]['sid'] !== (int) $c['sid']) {
                    continue;
                }
                $chapters[$mangaId][] = ['sid' => (int) $c['sid'], 'name' => (string) $c['name'], 'url' => (string) $c['url'], 'pages' => $c['pages']];
            }
            foreach ($chapters as $mangaId => $list) {
                $pick = count($list) > 1 ? [0, count($list) - 1] : [0];
                foreach ($pick as $i) {
                    $pages = is_string($list[$i]['pages']) ? json_decode($list[$i]['pages'], true) : $list[$i]['pages'];
                    $img   = is_array($pages) && isset($pages[0]) && is_string($pages[0]) ? $pages[0] : $list[$i]['url'];
                    $url   = self::normalizeUrl($img);
                    if ($url !== '') {
                        $out[$mangaId][] = [trim($list[$i]['name']), $url, 'image'];
                    }
                }
            }
        } else {
            foreach ($rows as $r) {
                $url = self::normalizeUrl((string) $r['pic']);
                if ($url !== '') {
                    $out[(int) $r['id']][] = [(string) lang('admin.content_check.label_pic'), $url, 'image'];
                }
            }
        }

        return $out;
    }

    /** v10 `normalizeUrl()`：只检测远程 http(s) 地址；本地上传 / 解析类播放（非 URL）跳过。 */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (stripos($url, 'mac://') === 0) {
            $url = 'http://' . substr($url, 6);
        } elseif (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        if (preg_match('#^https?://[^/\s]+#i', $url) !== 1) {
            return '';
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || in_array($host, ['127.0.0.1', 'localhost'], true)) {
            return '';
        }

        return $url;
    }

    /**
     * 检测一批内容并写回状态（v10 `checkRows()`）。
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array{checked: int, fail: int, disabled: int, partial: int}|false|null 判定为本机网络故障时返回 null、
     *                                                                              探测期间租约被接手时返回 false，两者都不写任何状态
     */
    private function checkRows(string $m, array $rows, bool $autoDisable): array|false|null
    {
        $cfg     = self::MODULES[$m];
        $stat    = ['checked' => 0, 'fail' => 0, 'disabled' => 0, 'partial' => 0];
        $targets = $this->targets($m, $rows);
        $jobs    = [];
        foreach ($targets as $t) {
            foreach ($t as $x) {
                $jobs[$x[1]] = $x[2];
            }
        }
        $results = $jobs === [] ? [] : $this->transport->probeMany($jobs);
        // 写状态前再确认一次租约：探测可能很久，期间别的进程接手后会读同一批行，两边都写就会把第一天的失败当成第二天
        if (!$this->renewLock()) {
            return false;
        }
        if ($this->looksLikeOutage($results)) {
            return null;
        }
        $now      = ($this->clock)();
        $disabled = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            // 指向内网 / 保留地址等不可检测的地址不计入判定（既不算可用也不算失效）
            $t = array_values(array_filter($targets[$id] ?? [], static fn (array $x): bool => empty($results[$x[1]]['skip'])));
            if ($t === []) {
                continue;
            }
            ++$stat['checked'];
            $failed = [];
            foreach ($t as $x) {
                $r = $results[$x[1]] ?? ['ok' => false, 'msg' => ''];
                if (!$r['ok']) {
                    $failed[] = $x[0] . ': ' . $r['msg'];
                }
            }
            $name = (string) $row['name'];

            if (count($failed) < count($t)) {
                // 至少一个可用：正常；部分失效记录原因
                $reason = $failed === [] ? '' : (string) lang('admin.content_check.partial', [implode('; ', $failed)]);
                if ($failed !== []) {
                    ++$stat['partial'];
                    $this->admin->writeLog($m, $id, $name, 'partial', 'fail', $reason);
                }
                if ($cfg['cols']) {
                    $this->updateRow($m, $id, ['check_state' => ContentCheckAdminService::STATE_OK, 'check_reason' => mb_substr($reason, 0, 250), 'check_time' => $now]);
                }

                continue;
            }

            ++$stat['fail'];
            $reason = implode('; ', $failed);
            if (!$cfg['cols']) {
                $this->admin->writeLog($m, $id, $name, 'fail', 'fail', $reason);

                continue;
            }
            $prev       = (int) $row['check_state'];
            $locked     = (int) $row['is_locked'] === 1;
            $canDisable = $autoDisable && $cfg['disable'] && !$locked;
            if ($prev === ContentCheckAdminService::STATE_FAILING && $canDisable) {
                $msg = (string) lang('admin.content_check.reason_auto', [self::FAIL_LIMIT, $reason]);
                $this->updateRow($m, $id, ['status' => 0, 'check_state' => ContentCheckAdminService::STATE_DISABLED, 'check_reason' => mb_substr($msg, 0, 250), 'check_time' => $now]);
                $disabled[] = $row;
                ++$stat['disabled'];
                $this->admin->writeLog($m, $id, $name, 'disable', 'fail', $msg);
            } else {
                $msg = (string) lang('admin.content_check.fail_n', [$prev === ContentCheckAdminService::STATE_FAILING ? self::FAIL_LIMIT : 1, $reason]);
                if ($prev === ContentCheckAdminService::STATE_FAILING && $locked && $cfg['disable']) {
                    $msg .= ' ' . (string) lang('admin.content_check.locked_keep');
                } elseif ($prev === ContentCheckAdminService::STATE_FAILING && !$autoDisable && $cfg['disable']) {
                    $msg .= ' ' . (string) lang('admin.content_check.auto_off');
                }
                $this->updateRow($m, $id, ['check_state' => ContentCheckAdminService::STATE_FAILING, 'check_reason' => mb_substr($msg, 0, 250), 'check_time' => $now]);
                $this->admin->writeLog($m, $id, $name, 'fail', 'fail', $msg);
            }
        }
        $this->admin->afterStatusChange($m, $disabled);

        return $stat;
    }

    /**
     * @param array<string, int|string> $data
     */
    private function updateRow(string $m, int $id, array $data): void
    {
        Db::name($m)->where('id', $id)->update($data);
    }

    /**
     * 断路器（v10 `looksLikeOutage()`）：本批没有任何地址可用、且存在网络层失败（解析 / 连接 / 超时）时探测外网；
     * 外网也不通 = 本机断网或 DNS 故障，不是内容失效，本批不能计失败（否则两轮就全站下架）。
     * 只要有一个地址可用，或失败都是 HTTP 层（对方有响应），就按正常结果处理。
     *
     * @param array<string, array{ok: bool, msg: string, net?: bool, skip?: bool}> $results
     */
    private function looksLikeOutage(array $results): bool
    {
        $net = 0;
        foreach ($results as $r) {
            if (!empty($r['skip'])) {
                continue;
            }
            if (!empty($r['ok'])) {
                return false;
            }
            if (!empty($r['net'])) {
                ++$net;
            }
        }

        return $net > 0 && !$this->egress->ok();
    }

    /** 换日时清理 {@see self::LOG_KEEP_DAYS} 天前的日志（v10 `purgeLogs()` 按日期文件删，这里按 `created_at` 早于那一天的 0 点删）。 */
    private function purgeLogs(int $now): void
    {
        $cut = date('Y-m-d 00:00:00', strtotime('-' . self::LOG_KEEP_DAYS . ' days', $now) ?: $now);
        Db::name('content_check_log')->where('created_at', '<', $cut)->delete();
    }

    /** @return array<string, mixed> */
    private function loadCursor(): array
    {
        $this->ensureRow();
        $raw = Db::name('content_check_run')->where('id', 1)->value('cursor');
        $c   = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($c) ? $c : [];
    }

    /** @param array<string, mixed> $cursor */
    private function saveCursor(array $cursor): void
    {
        Db::name('content_check_run')->where('id', 1)->update([
            'cursor'     => json_encode($cursor, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 防重入（v10 `.run.lock` 的 `flock(LOCK_NB)`）：条件更新抢租约，未到期则失败。 */
    private function acquireLock(int $now): bool
    {
        $this->ensureRow();

        $lease = $now + self::LOCK_SECONDS;
        if (Db::name('content_check_run')->where('id', 1)->where('locked_until', '<', $now)->update(['locked_until' => $lease]) !== 1) {
            return false;
        }
        $this->lease = $lease;

        return true;
    }

    /** 每批开始前续租；租约已被别的进程接手时返回 false。 */
    private function renewLock(): bool
    {
        $lease = max($this->lease + 1, ($this->clock)() + self::LOCK_SECONDS);
        if (Db::name('content_check_run')->where('id', 1)->where('locked_until', $this->lease)->update(['locked_until' => $lease]) !== 1) {
            return false;
        }
        $this->lease = $lease;

        return true;
    }

    /** 只释放自己的租约：过期后被别的进程接手的锁不能清掉。 */
    private function releaseLock(): void
    {
        Db::name('content_check_run')->where('id', 1)->where('locked_until', $this->lease)->update(['locked_until' => 0]);
        $this->lease = 0;
    }

    /** 迁移播种的唯一一行被删掉时自动补回（同 `static_warm_lock` 的教训，但这里不让调用方抛异常）。 */
    private function ensureRow(): void
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute('INSERT IGNORE INTO `content_check_run` (`id`, `cursor`, `locked_until`, `updated_at`) VALUES (1, NULL, 0, ?)', [date('Y-m-d H:i:s')]);
    }
}
