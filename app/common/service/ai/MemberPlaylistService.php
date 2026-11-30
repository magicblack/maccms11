<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ai\MemberPlaylistJob;
use app\common\service\aichat\AiCatalogFilter;
use app\common\service\aichat\AiChatService;
use app\common\service\aichat\AiSearchLlm;
use app\common\service\ConfigService;
use app\common\service\upload\UploadService;
use app\common\util\FormatCharGuard;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Queue;
use think\file\UploadedFile;

/**
 * AI 片单生成：主题或图片 → 模型理解 → 片库召回 → 模型写标题与推荐理由的有序片单。
 * v10 无此能力，出厂关闭（`config.ai.playlist_enabled`）。
 *
 * - **任务**：复用 `ai_task`（`task_kind = member_playlist`，scope `ai`，站点级日调用次数上限在入队时照旧生效）；归属、入参、阶段与取消在
 *   `ai_playlist`。生成在队列 `ai.task.member` 的 {@see MemberPlaylistJob} 里做，`GET` 只读不推进状态。
 * - **模型**：与 AI 找片同一套凭据（`ai_search` 的 OpenAI 兼容端点、密钥、模型）；图片模式先用 `ai.playlist_vision_model` 描述图片。
 *   凭据或（图片模式的）视觉模型未配置时创建即 503，不扣额度、不建任务——不静默退化成「热门」。
 * - **只出片库内影片**：撰写阶段模型返回的 id 一律与本次召回的候选集合求交（片库外 id 丢弃）、去重、截到请求条数。
 * - **额度**：创建时 `AiMemberQuotaService::charge(…, 'ai_playlist')`，与任务写入同一事务；终态失败或取消时按 `ledger_id` 退还（条件更新，只退一次）。
 * - **取消**：`queued/running` 的任务把 `ai_task` 置 failed（`error = canceled`）并立即退还；任务每进入一个阶段前检查自己是否仍在 processing，
 *   被取消就停下，不再调用模型、不写结果。
 * - **无状态**：图片模式的上传图经 `UploadService::store()` 落对象存储（附件台账，未被引用，按 `upload.retain_days` 回收），任务里从对象存储读回。
 */
final class MemberPlaylistService
{
    public const TASK_KIND = 'member_playlist';

    /** 主题字数上限。 */
    public const THEME_MAX = 200;

    /** 请求不给 `count` 时的条数（超过 `playlist_max_items` 时取上限）。 */
    public const DEFAULT_COUNT = 12;

    /**
     * `type_ids` 最多个数（与 kanju `midnight_type_id` 多选上限对齐，）。
     *
     * 已知限制：`ai_playlist.type_ids` 列为 `varchar(255)`（迁移 `20261016118001`）。
     * 现网 type_id 位数下 50 个 JSON 整数通常够用；若未来 id 变长或上限再抬高，须同步加宽该列。
     */
    public const TYPE_IDS_MAX = 50;

    /** 分类范围内近期播放排除上限。 */
    public const PLAY_EXCLUDE_MAX = 50;

    /** 已在 processing 的任务被再次投递时，租约过期才接管（模型外呼 + 召回余量）。 */
    public const LEASE_SECONDS = 600;

    public const STAGES = ['understand', 'recall', 'rank', 'write'];

    /**
     * 与 `MidnightPlaylistService::buildSmartTheme` 同前缀：theme 已含检索意图，跳过 understand 外呼。
     * 不依赖插件类，避免 common→plugin 反向依赖。
     */
    public const MIDNIGHT_SMART_THEME_MARK = '【午夜剧场·智能推荐】';

    private const PROMPT_VERSION = 'v1';

    private const TITLE_MAX = 60;

    private const REASON_MAX = 120;

    /** 片单标题+理由 JSON；12 条短理由约需数百 token，1500 偏松拖慢收尾。 */
    private const MAX_OUTPUT_TOKENS = 900;

    /** 交给 write 模型的候选上限（召回已按分排好，再多只涨 prompt）。 */
    private const WRITE_CANDIDATE_MAX = 24;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly AiMemberQuotaService $quotaService,
        private readonly UploadService $uploadService,
        private readonly AiChatService $chatService,
        private readonly AiSearchLlm $searchLlm,
        private readonly AiDriverInterface $driver,
    ) {
    }

    /**
     * `POST /api/ai/playlists`。返回新任务的视图（`status = queued`）。
     *
     * @param list<int> $typeIds
     *
     * @return array<string, mixed>
     *
     * @throws ApiException ai_playlist_disabled（403）、validation_failed（422）、upload_*（图片不合规）、ai_playlist_unavailable（503）、
     *                      ai_playlist_busy（429）、ai_member_quota_exceeded（429）、ai_daily_quota_exceeded（429）
     */
    public function create(int $userId, string $theme, ?UploadedFile $image, ?int $count, array $typeIds): array
    {
        $cfg = $this->configService->get('ai');
        if (!(bool) ($cfg['playlist_enabled'] ?? false)) {
            throw new ApiException(ErrorCode::AiPlaylistDisabled);
        }
        $theme = trim($theme);
        $max   = max(1, (int) $cfg['playlist_max_items']);
        $count ??= min(self::DEFAULT_COUNT, $max);
        if (($theme === '' && $image === null) || mb_strlen($theme)    > self::THEME_MAX || FormatCharGuard::hasDisallowedMultilineChar($theme)
                                               || $count < 1 || $count > $max || count($typeIds) > self::TYPE_IDS_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($typeIds as $typeId) {
            if ($typeId < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        $typeIds = array_values(array_unique($typeIds));
        if (!$this->searchLlm->configured() || ($image !== null && trim((string) $cfg['playlist_vision_model']) === '')) {
            throw new ApiException(ErrorCode::AiPlaylistUnavailable);
        }

        // 图片先落对象存储：额度不足等后续失败时它成为未被引用的附件，按 upload.retain_days 回收。
        $annexId = $image === null ? 0 : (int) $this->uploadService->store($image, 'image', null, null)['id'];

        $concurrency = max(1, (int) $cfg['playlist_concurrency']);
        $taskId      = (int) Db::transaction(function () use ($userId, $theme, $annexId, $count, $typeIds, $concurrency): int {
            // 锁会员行：同一会员的创建请求在此排队，「统计进行中 → 插入」之间不会被并发请求插队。
            Db::name('user')->where('id', $userId)->lock(true)->value('id');
            // ：先回收租约过期的 stale queued（worker 断连后遗留的永久 queued），
            // 避免它长期占用 playlist_concurrency 让用户被永久 429。
            $this->reclaimStaleQueued($userId);
            if ($this->activeCount($userId) >= $concurrency) {
                throw new ApiException(ErrorCode::AiPlaylistBusy);
            }

            $taskId   = $this->aiJobService->enqueueWithoutTaskJob($theme !== '' ? $theme : '[image]', self::PROMPT_VERSION, null, null, 'ai', null, self::TASK_KIND);
            $ledgerId = $this->quotaService->charge($userId, 'ai_playlist', 1, 'ai_task', (string) $taskId);
            Db::name('ai_playlist')->insert([
                'task_id'    => $taskId,
                'user_id'    => $userId,
                'ledger_id'  => $ledgerId,
                'mode'       => $annexId > 0 ? 'image' : 'text',
                'theme'      => $theme,
                'annex_id'   => $annexId,
                'type_ids'   => (string) json_encode($typeIds),
                'item_count' => $count,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            return $taskId;
        });
        Queue::push(MemberPlaylistJob::class, ['task_id' => $taskId], 'ai.task.member');

        return $this->show($userId, $taskId);
    }

    /**
     * `GET /api/ai/playlists/generations/{id}`：只读，只能看自己的（别人的或不存在 404）。
     *
     * @return array<string, mixed>
     */
    public function show(int $userId, int $id): array
    {
        $row = $this->row($userId, $id);
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->view($row);
    }

    /**
     * `POST /api/ai/playlists/generations/{id}/cancel`：`queued/running` → `canceled` 并退还额度；已结束 409。
     *
     * @return array<string, mixed>
     */
    public function cancel(int $userId, int $id): array
    {
        if ($this->row($userId, $id) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        Db::transaction(function () use ($id): void {
            $now      = date('Y-m-d H:i:s');
            $affected = Db::name('ai_task')
                ->where('id', $id)
                ->whereIn('status', [AiJobService::STATUS_QUEUED, AiJobService::STATUS_PROCESSING])
                ->update(['status' => AiJobService::STATUS_FAILED, 'error' => 'canceled', 'updated_at' => $now]);
            if ($affected === 0) {
                throw new ApiException(ErrorCode::AiPlaylistNotCancelable);
            }
            Db::name('ai_playlist')->where('task_id', $id)->update(['canceled_at' => $now]);
        });
        $this->refund($id);

        return $this->show($userId, $id);
    }

    // ───────────────────── 任务内（MemberPlaylistJob 调用） ─────────────────────

    /** @param array<string, mixed> $task `ai_task` 行 */
    public function mayResume(array $task): bool
    {
        if ((int) ($task['attempts'] ?? 0) > 0) {
            return true;
        }
        $updatedAt = strtotime((string) ($task['updated_at'] ?? ''));

        return $updatedAt === false || $updatedAt < time() - self::LEASE_SECONDS;
    }

    /**
     * 生成片单。任务在途中被取消时返回 null（不再调用模型）。
     *
     * @param array<string, mixed> $task `ai_task` 行（processing）
     *
     * @return array{title: string, items: list<array<string, mixed>>, candidate_count: int}|null
     *
     * @throws MemberPlaylistException                                确定性失败（no_match / generation_failed / …）
     * @throws \app\common\service\http\NetworkException             超时/连接失败/5xx
     * @throws AiResponseInvalidException|AiCapabilityUnsupportedException|AiTestEnvironmentBlockedException
     * @throws \app\common\service\http\BlockedUrlException
     */
    public function generate(array $task): ?array
    {
        $taskId = (int) $task['id'];
        $row    = Db::name('ai_playlist')->where('task_id', $taskId)->find();
        if ($row === null) {
            throw new MemberPlaylistException('missing_row');
        }
        $theme = (string) $row['theme'];
        $count = max(1, (int) $row['item_count']);
        /** @var mixed $decoded */
        $decoded = json_decode((string) $row['type_ids'], true);
        $typeIds = is_array($decoded) ? array_values(array_filter(array_map('intval', $decoded), static fn (int $id): bool => $id > 0)) : [];
        // 队列进程是常驻的：AI 找片外呼的每请求计数在这里清零，一次生成算一个「请求」。
        $this->searchLlm->beginRequest();

        if (!$this->enterStage($taskId, 'understand')) {
            return null;
        }
        $description = '';
        if ((string) $row['mode'] === 'image') {
            $description = $this->describeImage((int) $row['annex_id']);
        }
        // 午夜智能推荐 theme 已由服务端拼好检索意图时本地解析、省一轮 LLM；
        // 无搜索历史的兜底 theme（只有片库挑选句，没有「用户近期搜索」）仍走 understand。
        $plan = ($description === '' && self::isMidnightSmartTheme($theme) && str_contains($theme, '用户近期搜索'))
            ? self::planFromMidnightSmartTheme($theme)
            : $this->understand($theme, $description);

        if (!$this->enterStage($taskId, 'recall')) {
            return null;
        }
        $limit      = min(36, max($count * 2, 16));
        $excludeIds = $this->recentPlayExcludeIds((int) $row['user_id'], $typeIds);
        $recall     = $this->chatService->recall($plan['query'], $plan['keywords'], 1, $limit, new AiCatalogFilter($excludeIds, false, $plan['year'], $plan['area'], $plan['language'], $plan['genre'], '', $typeIds), true);
        if ($recall['cards'] === [] && ($plan['year'] > 0 || $plan['area'] !== '' || $plan['language'] !== '' || $plan['genre'] !== '')) {
            // 模型给的结构化条件可能过严：退回只保留调用方的分类范围与排除列表再召回一次。
            $recall = $this->chatService->recall($plan['query'], $plan['keywords'], 1, $limit, new AiCatalogFilter($excludeIds, false, 0, '', '', '', '', $typeIds), true);
        }
        if ($recall['cards'] === []) {
            throw new MemberPlaylistException('no_match');
        }

        // 召回结果已按 AI 找片的打分与向量重排排好序；排序阶段只是给前端一个可见的进度。
        if (!$this->enterStage($taskId, 'rank')) {
            return null;
        }
        $writeCap   = min(self::WRITE_CANDIDATE_MAX, max($count * 2, 16));
        $candidates = array_slice($recall['cards'], 0, $writeCap);

        if (!$this->enterStage($taskId, 'write')) {
            return null;
        }
        $written = $this->write($theme !== '' ? $theme : $description, $candidates, $count);

        return $written + ['candidate_count' => $recall['candidate_count']];
    }

    /** 终态失败或取消：退还创建时扣的会员额度（条件更新，重复调用只退一次）。 */
    public function refund(int $taskId): void
    {
        $ledgerId = (int) Db::name('ai_playlist')->where('task_id', $taskId)->value('ledger_id');
        $this->quotaService->refund($ledgerId);
    }

    /** 进入一个阶段：任务已不在 processing（被取消）时返回 false。 */
    private function enterStage(int $taskId, string $stage): bool
    {
        if (Db::name('ai_task')->where('id', $taskId)->where('status', AiJobService::STATUS_PROCESSING)->count() === 0) {
            return false;
        }
        Db::name('ai_playlist')->where('task_id', $taskId)->update(['stage' => $stage]);

        return true;
    }

    private function describeImage(int $annexId): string
    {
        $annex = $annexId > 0 ? Db::name('annex')->where('id', $annexId)->find() : null;
        if ($annex === null) {
            throw new MemberPlaylistException('image_missing');
        }
        $bytes = Filesystem::disk((string) $annex['disk'])->read((string) $annex['path']);
        $text  = $this->complete(
            trim((string) $this->configService->get('ai')['playlist_vision_model']),
            'You describe images for a movie recommendation service.',
            'Describe the mood, setting, era, colors and any genre cues of this image in one short paragraph, so it can be used to pick films.',
            ['data:' . (string) $annex['mime'] . ';base64,' . base64_encode($bytes)],
            false,
        );
        if ($text === '') {
            throw new MemberPlaylistException('image_description_empty');
        }

        return mb_substr($text, 0, 1000);
    }

    public static function isMidnightSmartTheme(string $theme): bool
    {
        return str_contains($theme, self::MIDNIGHT_SMART_THEME_MARK);
    }

    /**
     * 从智能推荐 theme 抽出搜索词，不调用模型。
     *
     * @return array{query: string, keywords: list<string>, genre: string, year: int, area: string, language: string}
     */
    private static function planFromMidnightSmartTheme(string $theme): array
    {
        $keywords = [];
        if (preg_match('/用户近期搜索[：:]\s*(.+?)(?:。|\n|$)/u', $theme, $m) === 1) {
            foreach (preg_split('/[；;、,，]+/u', (string) $m[1]) ?: [] as $kw) {
                $kw = trim((string) $kw);
                if ($kw === '' || count($keywords) >= 8) {
                    continue;
                }
                $keywords[] = mb_substr($kw, 0, 30);
            }
        }
        $query = $keywords !== []
            ? implode(' ', array_slice($keywords, 0, 4))
            : '午夜 推荐';

        return [
            'query'    => mb_substr($query, 0, 100),
            'keywords' => $keywords,
            'genre'    => '',
            'year'     => 0,
            'area'     => '',
            'language' => '',
        ];
    }

    /**
     * 主题（+ 图片描述）→ 结构化检索条件。模型没给出可用 JSON 时以主题原文检索。
     *
     * @return array{query: string, keywords: list<string>, genre: string, year: int, area: string, language: string}
     */
    private function understand(string $theme, string $description): array
    {
        $input = trim($theme . ($description !== '' ? "\nImage: " . $description : ''));
        $text  = $this->complete(
            '',
            'You turn a playlist theme into search conditions for a video catalog. Reply with JSON only: '
            . '{"query": "short search text", "keywords": ["up to 8 related terms"], "genre": "", "year": 0, "area": "", "language": ""}. '
            . 'Leave a field empty (or 0) unless the theme clearly asks for it. Use the language of the theme.',
            $input,
            [],
            true,
        );
        /** @var mixed $json */
        $json     = json_decode($text, true);
        $json     = is_array($json) ? $json : [];
        $keywords = [];
        foreach (is_array($json['keywords'] ?? null) ? $json['keywords'] : [] as $keyword) {
            if (is_string($keyword) && trim($keyword) !== '' && count($keywords) < 8) {
                $keywords[] = mb_substr(trim($keyword), 0, 30);
            }
        }
        $query = is_string($json['query'] ?? null) && trim($json['query']) !== '' ? mb_substr(trim($json['query']), 0, 100) : mb_substr($input, 0, 100);
        $year  = is_numeric($json['year'] ?? null) ? (int) $json['year'] : 0;

        return [
            'query'    => $query,
            'keywords' => $keywords,
            'genre'    => self::short($json['genre'] ?? null),
            'year'     => $year >= 1900 && $year <= 2100 ? $year : 0,
            'area'     => self::short($json['area'] ?? null),
            'language' => self::short($json['language'] ?? null),
        ];
    }

    /**
     * 候选 → 模型写标题与理由。**返回的 id 与候选集合求交**，去重、截到 `$count`；求交后为空即失败。
     *
     * @param list<array<string, mixed>> $candidates `AiChatService::recall()` 的卡片
     *
     * @return array{title: string, items: list<array<string, mixed>>}
     */
    private function write(string $theme, array $candidates, int $count): array
    {
        $byId  = [];
        $lines = [];
        foreach ($candidates as $card) {
            $byId[(int) $card['id']] = $card;
            $lines[]                 = (int) $card['id'] . ' | ' . (string) $card['name'] . ((string) $card['actor'] !== '' ? ' | ' . mb_substr((string) $card['actor'], 0, 60) : '');
        }
        $text = $this->complete(
            '',
            'You curate a playlist from a video catalog. Pick up to ' . $count . ' titles from the candidate list that best fit the theme, best first. '
            . 'Only use ids from the list. Reply with JSON only: {"title": "playlist title", "items": [{"id": 123, "reason": "one sentence"}]}. '
            . 'Write the title and reasons in the language of the theme.',
            "Theme: " . mb_substr($theme, 0, 1000) . "\nCandidates (id | title | cast):\n" . implode("\n", $lines),
            [],
            true,
        );
        /** @var mixed $json */
        $json  = json_decode($text, true);
        $items = [];
        foreach (is_array($json) && is_array($json['items'] ?? null) ? $json['items'] : [] as $item) {
            // 兼容模型把 id 写成字符串（JSON 数字偶发成 "123"）；仍拒绝非数字与片库外 id。
            $rawId = is_array($item) ? ($item['id'] ?? null) : null;
            $id    = is_int($rawId) ? $rawId : (is_string($rawId) && ctype_digit($rawId) ? (int) $rawId : 0);
            // 只允许本次召回的候选：片库外的、编造的 id 一律丢弃。
            if (!isset($byId[$id]) || isset($items[$id])) {
                continue;
            }
            $items[$id] = $byId[$id] + ['reason' => self::clean($item['reason'] ?? null, self::REASON_MAX)];
            if (count($items) >= $count) {
                break;
            }
        }
        if ($items === []) {
            throw new MemberPlaylistException('generation_failed');
        }
        $title = self::clean(is_array($json) ? ($json['title'] ?? null) : null, self::TITLE_MAX);

        return ['title' => $title !== '' ? $title : mb_substr($theme, 0, self::TITLE_MAX), 'items' => array_values($items)];
    }

    /** @param list<string> $images */
    private function complete(string $model, string $system, string $prompt, array $images, bool $json): string
    {
        $cfg     = $this->configService->get('ai_search');
        $base    = rtrim(trim((string) $cfg['api_base']), '/');
        $model   = $model !== '' ? $model : (trim((string) $cfg['model']) !== '' ? trim((string) $cfg['model']) : 'gpt-4o-mini');
        $request = new AiCompletionRequest(
            endpoint: ($base !== '' ? $base : 'https://api.openai.com/v1') . '/chat/completions',
            secret: trim((string) $cfg['api_key']),
            model: $model,
            prompt: $prompt,
            maxOutputTokens: self::MAX_OUTPUT_TOKENS,
            timeoutSeconds: (float) max(60, (int) $cfg['timeout']),
            driver: AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE,
            systemPrompt: $system,
            images: $images,
            temperature: 0.4,
            jsonObject: $json,
        );

        return trim($this->driver->complete($request)->text);
    }

    /**
     * 分类范围内近期播放的 vod_id（mid=1,type=4），供 recall 排除。
     * `type_ids` 为空（全站片单）不排除；只排除落在本次生效分类内的观看记录。
     *
     * @param list<int> $typeIds
     *
     * @return list<int>
     */
    private function recentPlayExcludeIds(int $userId, array $typeIds): array
    {
        if ($userId <= 0 || $typeIds === []) {
            return [];
        }

        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        /** @var list<array{rid: int|string}> $rows */
        $rows = $query->alias('ur')
            ->join('vod v', 'v.id = ur.rid')
            ->where('ur.user_id', $userId)
            ->where('ur.mid', 1)
            ->where('ur.type', 4)
            ->where(static function ($q) use ($typeIds): void {
                $q->whereIn('v.type_id', $typeIds)->whereOr(static function ($q2) use ($typeIds): void {
                    $q2->whereIn('v.type_id_1', $typeIds);
                });
            })
            ->field('ur.rid')
            ->order('ur.created_at', 'desc')
            ->order('ur.id', 'desc')
            ->limit(self::PLAY_EXCLUDE_MAX * 3)
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['rid'];
            if ($id <= 0 || isset($out[$id])) {
                continue;
            }
            $out[$id] = $id;
            if (count($out) >= self::PLAY_EXCLUDE_MAX) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * 回收租约过期的 queued 任务：worker 空闲后首查断连曾导致任务永久 queued，
     * 长期占用 `playlist_concurrency`。把超过 {@see self::LEASE_SECONDS} 仍未认领的 queued 任务
     * 条件置 failed（error=stale_queued）并退还额度；条件更新保证幂等（已被认领/已回收的跳过）。
     *
     * @return int 本次真正回收的任务数
     */
    public function reclaimStaleQueued(int $userId): int
    {
        $threshold = date('Y-m-d H:i:s', time() - self::LEASE_SECONDS);

        /** @var \think\db\Query $query */
        $query = Db::name('ai_task');
        /** @var list<array{id: int|string, ledger_id: int|string}> $rows */
        $rows = $query->alias('t')
            ->join('ai_playlist p', 'p.task_id = t.id')
            ->where('p.user_id', $userId)
            ->where('t.status', AiJobService::STATUS_QUEUED)
            ->where('t.updated_at', '<', $threshold)
            ->field('t.id, p.ledger_id')
            ->select()
            ->toArray();

        $now       = date('Y-m-d H:i:s');
        $reclaimed = 0;
        foreach ($rows as $row) {
            $taskId   = (int) $row['id'];
            $affected = Db::name('ai_task')
                ->where('id', $taskId)
                ->where('status', AiJobService::STATUS_QUEUED)
                ->update(['status' => AiJobService::STATUS_FAILED, 'error' => 'stale_queued', 'updated_at' => $now]);
            if ($affected === 0) {
                continue;
            }
            $this->quotaService->refund((int) $row['ledger_id']);
            $reclaimed++;
        }

        return $reclaimed;
    }

    /** 该会员 queued/running 的生成数；stale queued（超过租约仍未认领）不计入并发。 */
    private function activeCount(int $userId): int
    {
        $threshold = date('Y-m-d H:i:s', time() - self::LEASE_SECONDS);

        /** @var \think\db\Query $query */
        $query = Db::name('ai_playlist');

        return (int) $query->alias('p')
            ->join('ai_task t', 't.id = p.task_id')
            ->where('p.user_id', $userId)
            ->where(static function ($q) use ($threshold): void {
                $q->where('t.status', AiJobService::STATUS_PROCESSING)
                  ->whereOr(static function ($q2) use ($threshold): void {
                      $q2->where('t.status', AiJobService::STATUS_QUEUED)
                         ->where('t.updated_at', '>=', $threshold);
                  });
            })
            ->count();
    }

    /** @return array<string, mixed>|null */
    private function row(int $userId, int $id): ?array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('ai_playlist');
        $row   = $query->alias('p')
            ->join('ai_task t', 't.id = p.task_id')
            ->where('p.user_id', $userId)
            ->where('p.task_id', $id)
            ->field('p.*, t.status, t.result, t.error')
            ->find();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function view(array $row): array
    {
        $status = (int) $row['status'];
        $result = null;
        if ($status === AiJobService::STATUS_DONE) {
            /** @var mixed $decoded */
            $decoded = json_decode((string) $row['result'], true);
            $result  = is_array($decoded) ? ['title' => (string) ($decoded['title'] ?? ''), 'items' => is_array($decoded['items'] ?? null) ? $decoded['items'] : []] : null;
        }
        /** @var mixed $typeIds */
        $typeIds  = json_decode((string) $row['type_ids'], true);
        $canceled = $row['canceled_at'] !== null;

        return [
            'id'     => (int) $row['task_id'],
            'status' => $canceled ? 'canceled' : match ($status) {
                AiJobService::STATUS_QUEUED     => 'queued',
                AiJobService::STATUS_PROCESSING => 'running',
                AiJobService::STATUS_DONE       => 'succeeded',
                default                         => 'failed',
            },
            'stage'    => $row['stage'] === null ? null : (string) $row['stage'],
            'mode'     => (string) $row['mode'],
            'theme'    => (string) $row['theme'],
            'count'    => (int) $row['item_count'],
            'type_ids' => is_array($typeIds) ? array_map('intval', $typeIds) : [],
            // 失败原因只给粗分类：服务商原文可能含内部细节，不对会员展示。
            'error'      => !$canceled && $status === AiJobService::STATUS_FAILED ? (str_contains((string) $row['error'], 'no_match') ? 'no_match' : 'generation_failed') : null,
            'result'     => $result,
            'created_at' => date(DATE_ATOM, (int) strtotime((string) $row['created_at'])),
        ];
    }

    private static function short(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 30) : '';
    }

    private static function clean(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, $max) : '';
    }
}
