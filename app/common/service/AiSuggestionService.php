<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AiSuggestionType;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\AiJobService;
use app\common\service\ai\AiTaskBoardService;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\Clock;
use app\common\util\SeoTemplateRenderer;
use InvalidArgumentException;
use think\facade\Db;

/**
 * AI 标注与 SEO 建议（阶段 16「AI 与数据分析」计划任务包 16D，v11 取舍 1/3）。
 *
 * **取舍 1 落地**：`enqueue()` 只登记 `ai_suggestion` 行（`status=pending`）
 * 并经 `app\common\service\ai\AiJobService::enqueue()` 异步排队生成
 * `suggested_value`——从入队到 AI 产出结果的整个过程**都不触碰内容表**；
 * 只有 `accept()`/`batchAccept()` 显式采纳时才把 `suggested_value` 写回
 * 内容表（`vod`/`art`/`manga` 的 `blurb`/`seo_title`/`seo_des` 列，或
 * `tag` 类型走 `TagService::sync()` 改 `content_tag`）。批量采纳
 * （`batchAccept()`）要求逐条 `confirm_token`（见下）+ 显式 `expected_count`
 * 两道确认，且采纳后 `config.ai_content.revoke_window_minutes` 分钟内可
 * `revoke()` 撤销、回滚到 `original_value`。
 *
 * **（照 v10 `AiAnnotation`/`ContentAnnotator`/`AnnotationAdopter`）**：
 * `config.ai_content.auto_adopt_empty` 开启时 `tag`/`summary`/`type_id` 建议生成完成后若目标字段为空即自动采纳
 * （`autoAdoptEmpty()`，取舍 1 的例外，由站长显式开启）；采纳不再比较原值快照、照 v10 直接覆盖，简介截断到 255、
 * 标签串截断到 100（`adoptValue()`）；`generate()` 不传 rid 时按 `pickPending()` 自动挑选；生成失败的待确认建议可
 * `regenerate()`，`enqueue()` 遇到它也就地重新生成。
 *
 * **原值快照比较口径**：一律
 * `trim()` 后按 PHP `===` 严格字符串比较（`valuesEqual()`），`NULL` 视为
 * 空串。**刻意不用 SQL 层 `WHERE value = ?` 比较**——三张内容主表排序规则
 * 是 `utf8mb4_0900_ai_ci`（大小写/重音不敏感），SQL 比较会把
 * "Foo"/"foo" 判成相等，PHP `===` 不受排序规则影响，能准确捕捉"内容确实
 * 被改过"（哪怕只是大小写变化）。
 *
 * **惰性回填 `suggested_value`**：`AiJobService::enqueue()` 只是把 AI 调用
 * 排进队列 `ai.task`（`app\common\job\Ai\TaskJob` 异步消费），本类无法在
 * 那个通用消费者里插入"顺便也更新 `ai_suggestion`"这一步（16C 不感知
 * 业务语义，本包也不改 16C 代码； 起 `TaskJob` 成功后调
 * `syncTask()` 立即同步一次，惰性回填仍是兜底）。改为在每次读取/处理某条建议时
 * （`list()`/`accept()`/`reject()`/`revoke()`/`batchAccept()`）经
 * `syncFromTask()` 惰性查询对应 `ai_task` 行：若已 `done` 则把 `output`
 * 回填进 `suggested_value`；若已 `failed` 则把 `error` 回填进
 * `generation_error`；仍在排队/执行中则原样不动。全部用条件 `UPDATE`
 * （`WHERE id=? AND suggested_value IS NULL`），重复调用幂等、不会覆盖
 * 已经回填过的值。
 *
 * **幂等（批量入队）**：同一 `(mid, rid, type)` 已存在一条生成中或已出结果的 `pending`
 * 建议时，`enqueue()` 跳过、不产生新的 `ai_task`/新行（应用层查重，见
 * 迁移类文档"幂等"一节的已知限制）。
 *
 * **二次确认（`batchAccept()`）**：请求体的 `expected_count` 必须等于
 * `items` 数组长度（调用方必须显式声明自己认为要处理多少条，而不是让
 * 服务端替它数组长度——防止调用方把 `items` 拼错却毫无感知），且每个
 * `item.confirm_token` 必须等于服务端按该建议**当前**
 * `id|status|original_value|suggested_value` 重新计算的哈希（见
 * `confirmToken()`）——`GET /admin/ai/suggestions` 随每条建议下发这个
 * 令牌，令牌只在"调用方看到的状态"与"服务端当前状态"完全一致时才会
 * 匹配。任意一条不匹配，整批拒绝（409 `ai_suggestion_batch_confirm_stale`），
 * 不做任何修改——这不是"传个 `confirm=true` 布尔就放行"的形同虚设的
 * 确认，它绑定的是这批建议当时的真实内容，状态发生任何变化（被单独
 * 采纳/驳回、或 AI 结果刚回填）都会让令牌失配，强制调用方重新拉取列表
 * 确认后再提交。令牌校验通过后，逐条执行与单条 `accept()` 完全相同的
 * 校验，单条失败不影响其它条目。
 */
final class AiSuggestionService
{
    public const STATUS_PENDING  = 0;
    public const STATUS_ACCEPTED = 1;
    public const STATUS_REJECTED = 2;
    public const STATUS_REVERTED = 3;

    /** @var array<int, string> status => 对外展示的字符串枚举，供列表筛选/响应字段使用 */
    private const STATUS_LABELS = [
        self::STATUS_PENDING  => 'pending',
        self::STATUS_ACCEPTED => 'accepted',
        self::STATUS_REJECTED => 'rejected',
        self::STATUS_REVERTED => 'reverted',
    ];

    /** @var array<string, int> 上表的反向映射 */
    private const STATUS_BY_LABEL = [
        'pending'  => self::STATUS_PENDING,
        'accepted' => self::STATUS_ACCEPTED,
        'rejected' => self::STATUS_REJECTED,
        'reverted' => self::STATUS_REVERTED,
    ];

    /** ：v10 `AnnotationAdopter::BLURB_MAX`/`TAG_MAX`，采纳写库前截断（`blurb` 是 varchar(255)）。 */
    private const SUMMARY_MAX = 255;
    private const TAG_MAX     = 100;

    /** @var list<string> ：批量生成缺省类型 = v10 一次标注产出的三类（`ContentAnnotator`），也是 `auto_adopt_empty` 适用的三类（`adoptEmptyOnly`） */
    public const V10_ANNOTATION_TYPES = ['tag', 'summary', 'type_id'];

    /** @var array<int, string> mid => 主表名，复用全站既有约定（MeiliMid：1=vod 2=art 12=manga） */
    private const TABLE_BY_MID = [
        MeiliMid::VOD   => 'vod',
        MeiliMid::ART   => 'art',
        MeiliMid::MANGA => 'manga',
    ];

    /**
     * 未配置 `config.ai.prompt_template`（默认空串）时的内置兜底模板——
     * `config.ai.prompt_template` 是 16C 提供的"通用占位字段"，站长不填
     * 也应该有一个可用的默认提示词，不能让批量入队因为提示词渲染成空串
     * 而必然 422（`AiJobService::enqueue()` 拒绝空提示词）。
     */
    private const DEFAULT_PROMPT_TEMPLATE = <<<'TXT'
        你是资深内容编辑与 SEO 专家。请为以下内容生成{type_label}建议，只输出建议内容本身，不要输出任何解释、前后缀或引号，不要重复"当前{type_label}"这几个字。
        内容名称：{name}
        当前{type_label}：{original_value}
        TXT;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly TagService $tagService,
        private readonly Clock $clock,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
    ) {
    }

    public static function isKnownMid(int $mid): bool
    {
        return array_key_exists($mid, self::TABLE_BY_MID);
    }

    public static function tableFor(int $mid): string
    {
        return self::TABLE_BY_MID[$mid] ?? throw new InvalidArgumentException("未知 mid: {$mid}");
    }

    /**
     * 自动挑选「还没有该类型建议」的内容（，`ai_annotate` 定时任务用；对应 v10 `AiAnnotation::pickPending()`
     * `application/admin/controller/AiAnnotation.php:164-187`）：`status=1`、未回收、且该 `(mid, rid, type)` 在 `ai_suggestion`
     * 里没有任何记录（不论待确认 / 已采纳 / 已拒绝——与 v10「尚无标注记录」等价，拒绝过的不会被反复重提），按 id 倒序取前 `$limit` 条。
     * 只读，不入队。
     *
     * @return list<int>
     */
    public function pickPending(int $mid, string $type, int $limit): array
    {
        if (!self::isKnownMid($mid) || AiSuggestionType::tryFrom($type) === null || $limit < 1) {
            return [];
        }

        $table = self::tableFor($mid);

        return array_values(array_map('intval', Db::name($table)
            ->where('status', 1)
            ->whereNull('recycled_at')
            ->whereNotIn('id', static function ($query) use ($mid, $type): void {
                $query->name('ai_suggestion')->where('mid', $mid)->where('type', $type)->field('rid');
            })
            ->order('id', 'desc')
            ->limit($limit)
            ->column('id')));
    }

    /**
     * `POST /admin/ai/suggestions`：按内容范围批量入队。`$rids` 上限见
     * `config.ai_content.batch_size`（控制器已用 Validate 规则挡过一次，
     * 这里是纵深防御）。已存在 `pending` 建议、内容不存在/已回收的 rid
     * 分别记入 `skipped`，不中断整批；`AiJobService::enqueue()` 抛出的
     * 429（按日调用次数上限，取舍 2）原样向上抛出、中断整批剩余项——
     * "任一上限触发即停"。
     *
     * @param array<int, int> $rids
     *
     * @return array{enqueued: array<int, int>, skipped: array<int, array{rid: int, reason: string}>}
     *
     * @throws ApiException ai_content_disabled|validation_failed|ai_daily_quota_exceeded
     */
    public function enqueue(int $mid, string $type, array $rids): array
    {
        if (!self::isKnownMid($mid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $typeEnum = AiSuggestionType::tryFrom($type);
        if ($typeEnum === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg = $this->configService->get('ai_content');
        if (!$cfg['enabled']) {
            throw new ApiException(ErrorCode::AiContentDisabled);
        }

        $batchSize = (int) $cfg['batch_size'];
        if (count($rids) < 1 || count($rids) > $batchSize) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $enqueued = [];
        $skipped  = [];

        foreach (array_unique(array_map('intval', $rids)) as $rid) {
            /** @var array<string, mixed>|null $pending */
            $pending = Db::name('ai_suggestion')
                ->where('mid', $mid)->where('rid', $rid)->where('type', $type)
                ->where('status', self::STATUS_PENDING)
                ->order('id', 'desc')
                ->find();
            if ($pending !== null) {
                // ：已生成失败的待确认建议就地重新生成（v10 失败行可再次生成），不再被 pending_exists 挡住。
                $pending = $this->syncFromTask($pending);
                if ($pending['generation_error'] === null) {
                    $skipped[] = ['rid' => $rid, 'reason' => 'pending_exists'];

                    continue;
                }
            }

            $job = $this->prepareJob($mid, $rid, $typeEnum);
            if (is_string($job)) {
                $skipped[] = ['rid' => $rid, 'reason' => $job];

                continue;
            }

            [$taskId, $promptVersion, $model] = $this->submitJob($job['prompt'], $mid, $rid, $type);

            $now = $this->now();
            if ($pending !== null) {
                $this->rebindFailedRow($pending, $taskId, $promptVersion, $model, $job['original_value']);
                $enqueued[] = (int) $pending['id'];

                continue;
            }

            $id = (int) Db::name('ai_suggestion')->insertGetId([
                'mid'              => $mid,
                'rid'              => $rid,
                'type'             => $type,
                'status'           => self::STATUS_PENDING,
                'ai_task_id'       => $taskId,
                'prompt_version'   => $promptVersion,
                'model'            => $model,
                'original_value'   => $job['original_value'],
                'suggested_value'  => null,
                'generation_error' => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);

            $enqueued[] = $id;
        }

        return ['enqueued' => $enqueued, 'skipped' => $skipped];
    }

    /**
     * `POST /admin/ai/suggestions/generate`：`$types` 缺省 v10 一次标注产出的三类；
     * `$rids` 为 null 时逐类型按 `pickPending()` 自动挑选（id 倒序取 `batch_size` 条），否则逐类型对同一批 rid 入队。
     * 每个类型走 `enqueue()` 的同一套规则，结果合并；429 原样上抛、中断剩余项（已入队的保留，同 `enqueue()`）。
     *
     * @param list<int>|null    $rids
     * @param list<string>|null $types
     *
     * @return array{enqueued: list<int>, skipped: list<array{rid: int, type: string, reason: string}>}
     *
     * @throws ApiException ai_content_disabled|validation_failed|ai_daily_quota_exceeded
     */
    public function generate(int $mid, ?array $rids, ?array $types): array
    {
        if (!self::isKnownMid($mid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $types ??= self::V10_ANNOTATION_TYPES;
        foreach ($types as $type) {
            if (AiSuggestionType::tryFrom($type) === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $cfg = $this->configService->get('ai_content');
        if (!$cfg['enabled']) {
            throw new ApiException(ErrorCode::AiContentDisabled);
        }
        $batchSize = (int) $cfg['batch_size'];
        if ($rids !== null && (count($rids) < 1 || count($rids) > $batchSize)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $enqueued = [];
        $skipped  = [];
        foreach (array_values(array_unique($types)) as $type) {
            $picked = $rids ?? $this->pickPending($mid, $type, $batchSize);
            if ($picked === []) {
                continue;
            }
            $result   = $this->enqueue($mid, $type, $picked);
            $enqueued = [...$enqueued, ...$result['enqueued']];
            foreach ($result['skipped'] as $item) {
                $skipped[] = ['rid' => $item['rid'], 'type' => $type, 'reason' => $item['reason']];
            }
        }

        return ['enqueued' => $enqueued, 'skipped' => $skipped];
    }

    /**
     * `POST /admin/ai/suggestions/{id}/regenerate`：只接受生成失败的待确认建议，
     * 复用原行（刷新 `original_value`、换新 `ai_task_id`、清空结果）。
     *
     * 不包在事务里：`AiJobService::enqueue()` 会推 Valkey 队列，事务未提交时消费者读不到 `ai_task` 行。改写原行用条件 UPDATE
     * （`status=pending AND ai_task_id=<旧>`），并发的另一次重新生成先改写了就 422，多排的那个任务没有建议行引用。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found|ai_suggestion_not_pending|ai_suggestion_not_failed|ai_content_disabled|validation_failed|ai_daily_quota_exceeded
     */
    public function regenerate(int $id): array
    {
        $row = $this->findRawOrNull($id) ?? throw new ApiException(ErrorCode::NotFound);
        if ((int) $row['status'] !== self::STATUS_PENDING) {
            throw new ApiException(ErrorCode::AiSuggestionNotPending);
        }
        $row = $this->syncFromTask($row);
        if ($row['generation_error'] === null) {
            throw new ApiException(ErrorCode::AiSuggestionNotFailed);
        }

        if (!$this->configService->get('ai_content')['enabled']) {
            throw new ApiException(ErrorCode::AiContentDisabled);
        }

        $mid  = (int) $row['mid'];
        $rid  = (int) $row['rid'];
        $type = AiSuggestionType::from((string) $row['type']);
        $job  = $this->prepareJob($mid, $rid, $type);
        if ($job === 'content_not_found') {
            throw new ApiException(ErrorCode::NotFound);
        }
        if (is_string($job)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        [$taskId, $promptVersion, $model] = $this->submitJob($job['prompt'], $mid, $rid, $type->value);
        $this->rebindFailedRow($row, $taskId, $promptVersion, $model, $job['original_value']);

        return $this->formatRow($this->mustFind($id));
    }

    /**
     * 组装一次生成所需的提示词与原值快照；内容不存在/已回收、分类候选为空时返回 `skipped` 的原因串。
     *
     * @return array{prompt: string, original_value: string}|string
     */
    private function prepareJob(int $mid, int $rid, AiSuggestionType $typeEnum): array|string
    {
        $table = self::tableFor($mid);

        /** @var array<string, mixed>|null $contentRow */
        $contentRow = Db::name($table)->where('id', $rid)->whereNull('recycled_at')->find();
        if ($contentRow === null) {
            return 'content_not_found';
        }

        $originalValue = $typeEnum->isTag()
            ? $this->tagString($mid, $rid)
            : (string) ($contentRow[(string) $typeEnum->contentColumn()] ?? '');

        if ($typeEnum === AiSuggestionType::TypeId) {
            $candidates = $this->typeCandidates($mid);
            if ($candidates === []) {
                return 'no_type_candidates';
            }

            return ['prompt' => $this->buildTypePrompt($contentRow, $candidates, $table), 'original_value' => $originalValue];
        }

        $configTemplate = (string) $this->configService->get('ai')['prompt_template'];
        $prompt         = SeoTemplateRenderer::render($configTemplate !== '' ? $configTemplate : self::DEFAULT_PROMPT_TEMPLATE, [
            'type_label'     => $typeEnum->label(),
            'name'           => (string) ($contentRow['name'] ?? ''),
            'original_value' => $originalValue,
        ]);

        return ['prompt' => $prompt, 'original_value' => $originalValue];
    }

    /**
     * @return array{0: int, 1: string, 2: string} [ai_task.id, prompt_version, model]
     */
    private function submitJob(string $prompt, int $mid, int $rid, string $type): array
    {
        // ：以 `ai_content` 登记，投递时走它自己的通道与额度（{@see \app\common\service\ai\AiContentChannel}）。
        $promptVersion = (string) $this->configService->get('ai')['prompt_version'];
        $context       = json_encode(['mid' => $mid, 'rid' => $rid, 'type' => $type], JSON_UNESCAPED_UNICODE);
        $taskId        = $this->aiJobService->enqueue($prompt, $promptVersion, null, $context !== false ? $context : null, AiTaskBoardService::SCOPE);

        /** @var array<string, mixed> $taskRow */
        $taskRow = (array) $this->aiJobService->findRaw($taskId);

        return [$taskId, $promptVersion, (string) $taskRow['model']];
    }

    /**
     * 把生成失败的待确认建议改绑到新任务。条件 UPDATE 落空（并发的另一次重新生成/处理抢先）时 422。
     *
     * @param array<string, mixed> $row
     *
     * @throws ApiException ai_suggestion_not_failed
     */
    private function rebindFailedRow(array $row, int $taskId, string $promptVersion, string $model, string $originalValue): void
    {
        $affected = Db::name('ai_suggestion')
            ->where('id', (int) $row['id'])
            ->where('status', self::STATUS_PENDING)
            ->where('ai_task_id', (int) $row['ai_task_id'])
            ->update([
                'ai_task_id'       => $taskId,
                'prompt_version'   => $promptVersion,
                'model'            => $model,
                'original_value'   => $originalValue,
                'suggested_value'  => null,
                'generation_error' => null,
                'confidence'       => null,
                'updated_at'       => $this->now(),
            ]);
        if ($affected === 0) {
            throw new ApiException(ErrorCode::AiSuggestionNotFailed);
        }
    }

    /**
     * 生成任务结束后立即同步引用它的建议（：`TaskJob` 在 `deliver()` 之后调用，`auto_adopt_empty` 需要生成完成即判定，
     * 不能等后台打开列表才惰性回填）。非建议类任务查不到行，什么也不做。
     */
    public function syncTask(int $taskId): void
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('ai_suggestion')->where('ai_task_id', $taskId)->where('status', self::STATUS_PENDING)->select()->toArray();
        foreach ($rows as $row) {
            $this->syncFromTask($row);
        }
    }

    /**
     * `GET /admin/ai/suggestions`：`$status` 传入对外字符串枚举（pending/
     * accepted/rejected/reverted/all，`null` 按 pending），控制器负责校验白名单。
     * 按 `updated_at` 倒序（v10 `time_update desc`）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(?int $mid, ?int $rid, ?string $type, ?string $status, int $page, int $perPage): array
    {
        $query = Db::name('ai_suggestion');
        if ($mid !== null) {
            $query->where('mid', $mid);
        }
        if ($rid !== null) {
            $query->where('rid', $rid);
        }
        if ($type !== null) {
            $query->where('type', $type);
        }
        // ：不传 status 默认只看待确认（v10 列表默认 status=0），`all` 不过滤。
        $status ??= 'pending';
        if ($status !== 'all') {
            $query->where('status', self::STATUS_BY_LABEL[$status] ?? -1);
        }

        $total = (clone $query)->count();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('updated_at', 'desc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(fn (array $row): array => $this->formatRow($this->syncFromTask($row)), $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * `POST /admin/ai/suggestions/{id}/accept`：校验通过后把 `suggested_value`
     * 写回内容表（或 `TagService::sync()`），条件更新 `status: pending
     * -> accepted`。
     *
     * 独立审核返工（18C）：`applyValue()` 直接 `Db::`/`TagService::sync()`
     * 写内容表，完全绕开 `VodService::save()`，不会触发 Meili 同步与页面
     * 缓存失效——采纳前这条间隙对 `summary`/`seo_title`/`seo_description`/
     * `tag` 就已经存在，18C 新增 `title`/`body` 两种类型后影响到 `name`
     * （全站主要可搜索字段）与 `content`（正文），从"文档已知限制"升级为
     * "用户可见的正确性缺陷"（采纳后搜索与页面仍展示旧值，且不会自愈，
     * 直到有人手工跑 `meili:reindex` 或再次经 `VodService::save()` 编辑）。
     * 修法照抄 `VodService::save()` 末尾的既定写法（`meiliSyncService::
     * syncOne()` + `pageCacheInvalidator::invalidateContent()`，事务外，
     * 见 `invalidateAfterApply()`）——**不**路由到 `VodService::save()`
     * 本身，那会重新触发 `vod.before_save` 钩子，本插件体系里的
     * `aicontent` 正监听这个钩子，可能再排一条建议，产生循环。
     *
     * @return array<string, mixed>
     *
     * ：照 v10 `AnnotationAdopter` 直接覆盖当前值，不再比较原值快照；简介/标签串截断见 `adoptValue()`。
     *
     * @throws ApiException not_found|ai_suggestion_not_pending|ai_suggestion_not_ready
     */
    public function accept(int $id, ?int $adminId): array
    {
        // 惰性回填必须先在事务外单独落地（自成一条独立的条件 UPDATE，
        // 不开显式事务即自动提交）：随后的采纳校验若失败会抛出异常，
        // 若把回填也塞进同一个 Db::transaction() 闭包，异常会导致
        // 整个事务连带 ROLLBACK，把刚回填的 suggested_value/
        // generation_error 一起撤销——但回填是独立于"这次采纳是否成功"
        // 的幂等缓存填充，不应该被牵连撤销。
        $preRow = $this->findRawOrNull($id);
        if ($preRow === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $this->syncFromTask($preRow);

        $result = Db::transaction(function () use ($id, $adminId): array {
            $row = $this->lockRow($id);
            $this->acceptLockedRow($row, $adminId);

            return $this->formatRow($this->mustFind($id));
        });

        // 事务外（同 VodService::save() 既定顺序）：事务重试/回滚都不会
        // 让这一步被误触发多次的顾虑不存在——Db::transaction() 到这里已经
        // 提交成功，不会再重放。
        $this->invalidateAfterApply((int) $result['mid'], (int) $result['rid']);

        return $result;
    }

    /**
     * `POST /admin/ai/suggestions/{id}/reject`：不改动内容表，仅条件更新
     * `status: pending -> rejected`。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found|ai_suggestion_not_pending
     */
    public function reject(int $id, ?int $adminId): array
    {
        return Db::transaction(function () use ($id, $adminId): array {
            $row = $this->lockRow($id);
            if ((int) $row['status'] !== self::STATUS_PENDING) {
                throw new ApiException(ErrorCode::AiSuggestionNotPending);
            }

            $now      = $this->now();
            $affected = Db::name('ai_suggestion')
                ->where('id', $id)->where('status', self::STATUS_PENDING)
                ->update(['status' => self::STATUS_REJECTED, 'processed_by' => $adminId, 'processed_at' => $now, 'updated_at' => $now]);
            if ($affected === 0) {
                throw new ApiException(ErrorCode::AiSuggestionNotPending);
            }

            return $this->formatRow($this->mustFind($id));
        });
    }

    /**
     * `POST /admin/ai/suggestions/{id}/revoke`：可撤销窗口内把已采纳的
     * 建议回滚到 `original_value`。窗口时长
     * `config.ai_content.revoke_window_minutes`，以 `processed_at`（采纳
     * 时间）为起点；过期后拒绝（422），且再也无法撤销——不做"过期后自动
     * 延期"或"允许管理员强制撤销"的例外。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found|ai_suggestion_not_accepted|ai_suggestion_revoke_window_closed|ai_suggestion_value_stale
     */
    public function revoke(int $id, ?int $adminId): array
    {
        $result = Db::transaction(function () use ($id, $adminId): array {
            $row = $this->lockRow($id);
            if ((int) $row['status'] !== self::STATUS_ACCEPTED) {
                throw new ApiException(ErrorCode::AiSuggestionNotAccepted);
            }

            $windowMinutes = (int) $this->configService->get('ai_content')['revoke_window_minutes'];
            $processedAt   = is_string($row['processed_at']) ? strtotime($row['processed_at']) : false;
            $nowTs         = (int) $this->clock->now();
            if ($processedAt === false || ($nowTs - $processedAt) > $windowMinutes * 60) {
                throw new ApiException(ErrorCode::AiSuggestionRevokeWindowClosed);
            }

            $mid   = (int) $row['mid'];
            $rid   = (int) $row['rid'];
            $type  = AiSuggestionType::from((string) $row['type']);
            $table = self::tableFor($mid);

            $current = $this->currentValue($mid, $rid, $type, $table);
            if ($current === null) {
                throw new ApiException(ErrorCode::NotFound);
            }

            if (!self::valuesEqual($current, (string) $row['suggested_value'])) {
                throw new ApiException(ErrorCode::AiSuggestionValueStale);
            }

            $this->applyValue($mid, $rid, $type, (string) $row['original_value'], $table);

            $now      = $this->now();
            $affected = Db::name('ai_suggestion')
                ->where('id', $id)->where('status', self::STATUS_ACCEPTED)
                ->update(['status' => self::STATUS_REVERTED, 'reverted_by' => $adminId, 'reverted_at' => $now, 'updated_at' => $now]);
            if ($affected === 0) {
                throw new ApiException(ErrorCode::AiSuggestionNotAccepted);
            }

            return $this->formatRow($this->mustFind($id));
        });

        // 事务外，同 accept()：revoke() 同样经 applyValue() 写回内容表
        // （这次写回的是 original_value），需要同样的失效。
        $this->invalidateAfterApply((int) $result['mid'], (int) $result['rid']);

        return $result;
    }

    /**
     * `POST /admin/ai/suggestions/batch-accept`：二次确认见类文档。
     * 第一阶段（令牌校验）任意一条不匹配即整批 409、不做任何修改；
     * 第二阶段逐条采纳，单条失败（如 AI 尚未出结果）计入 `failed`，
     * 不影响其它条目继续处理。
     *
     * @param array<int, array{id: int, confirm_token: string}> $items
     *
     * @return array{accepted: array<int, int>, failed: array<int, array{id: int, error: string}>}
     *
     * @throws ApiException validation_failed|not_found|ai_suggestion_batch_confirm_stale
     */
    public function batchAccept(array $items, int $expectedCount, ?int $adminId): array
    {
        if ($expectedCount !== count($items) || $items === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = array_map(static fn (array $item): int => (int) $item['id'], $items);
        if (count($ids) !== count(array_unique($ids))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 惰性回填同样先在事务外做（理由见 accept() 同一处注释）：
        // 逐条 best-effort 刷新，找不到的 id 留给下面事务里的
        // lockRow() 统一按 not_found 处理。
        foreach ($ids as $id) {
            $preRow = $this->findRawOrNull($id);
            if ($preRow !== null) {
                $this->syncFromTask($preRow);
            }
        }

        // 事务内 lockRow() 拿到的行按 id 缓存到这个引用变量，供事务提交
        // 之后逐条失效使用（同 accept()/revoke()：Meili 同步与页面缓存
        // 失效是非事务性动作，不放进 Db::transaction()，且事务已提交成功
        // 才会执行到这里，不会被重放）。
        $rows = [];

        $result = Db::transaction(function () use ($items, $adminId, &$rows): array {
            foreach ($items as $item) {
                $id  = (int) $item['id'];
                $row = $this->lockRow($id);

                if (!hash_equals(self::confirmToken($row), (string) $item['confirm_token'])) {
                    throw new ApiException(ErrorCode::AiSuggestionBatchConfirmStale);
                }

                $rows[$id] = $row;
            }

            $accepted = [];
            $failed   = [];
            foreach ($rows as $id => $row) {
                try {
                    $this->acceptLockedRow($row, $adminId);
                    $accepted[] = $id;
                } catch (ApiException $e) {
                    $failed[] = ['id' => $id, 'error' => $e->code()->value];
                }
            }

            return ['accepted' => $accepted, 'failed' => $failed];
        });

        foreach ($result['accepted'] as $id) {
            $this->invalidateAfterApply((int) $rows[$id]['mid'], (int) $rows[$id]['rid']);
        }

        return $result;
    }

    /**
     * 建议行当时的状态哈希，供 `GET /admin/ai/suggestions` 逐条下发、
     * `batchAccept()` 逐条核对（见类文档"二次确认"）。不是安全凭证
     * （不含密钥/随机盐），只用于检测"调用方看到的状态"与"服务端当前
     * 状态"是否一致，任何管理员都能看到自己请求过的列表，不构成越权面。
     *
     * @param array<string, mixed> $row
     */
    public static function confirmToken(array $row): string
    {
        return hash('sha256', $row['id'] . '|' . $row['status'] . '|' . (string) $row['original_value'] . '|' . (string) ($row['suggested_value'] ?? ''));
    }

    /**
     * 采纳前置校验 + 落地，供 `accept()`/`batchAccept()` 共用。调用方必须
     * 已经在事务中用 `lockRow()` 拿到最新（含 `syncFromTask()` 回填后）的
     * `$row`。
     *
     * @param array<string, mixed> $row
     *
     * @throws ApiException ai_suggestion_not_pending|ai_suggestion_not_ready|not_found|validation_failed
     */
    private function acceptLockedRow(array $row, ?int $adminId): void
    {
        $id = (int) $row['id'];
        if ((int) $row['status'] !== self::STATUS_PENDING) {
            throw new ApiException(ErrorCode::AiSuggestionNotPending);
        }

        if ($row['suggested_value'] === null || $row['generation_error'] !== null) {
            throw new ApiException(ErrorCode::AiSuggestionNotReady);
        }

        $mid   = (int) $row['mid'];
        $rid   = (int) $row['rid'];
        $type  = AiSuggestionType::from((string) $row['type']);
        $table = self::tableFor($mid);

        // ：v10 采纳直接覆盖当前值，不比较入队时的快照；只确认内容还在。
        if ($this->currentValue($mid, $rid, $type, $table) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $this->adoptValue($mid, $rid, $type, (string) $row['suggested_value'], $table);

        $now      = $this->now();
        $affected = Db::name('ai_suggestion')
            ->where('id', $id)->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_ACCEPTED, 'processed_by' => $adminId, 'processed_at' => $now, 'updated_at' => $now]);
        if ($affected === 0) {
            throw new ApiException(ErrorCode::AiSuggestionNotPending);
        }
    }

    /**
     * 惰性从 `ai_task` 回填 `suggested_value`/`generation_error`。幂等
     * （条件 `UPDATE ... WHERE id=? AND xxx IS NULL`），可在事务内/外
     * 反复调用。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function syncFromTask(array $row): array
    {
        if ($row['suggested_value'] !== null || $row['generation_error'] !== null) {
            return $row;
        }

        $task = $this->aiJobService->findRaw((int) $row['ai_task_id']);
        if ($task === null) {
            return $row;
        }

        $taskStatus = (int) $task['status'];
        $now        = $this->now();

        if ($taskStatus === AiJobService::STATUS_DONE) {
            $output     = (string) ($task['output'] ?? '');
            $confidence = null;
            if ((string) $row['type'] === AiSuggestionType::TypeId->value) {
                $parsed = $this->parseTypeOutput($output, $this->typeCandidates((int) $row['mid']));
                if ($parsed === null) {
                    $error = 'type_id_not_in_candidates';
                    Db::name('ai_suggestion')->where('id', $row['id'])->whereNull('generation_error')
                        ->update(['generation_error' => $error, 'updated_at' => $now]);
                    $row['generation_error'] = $error;
                    $row['updated_at']       = $now;

                    return $row;
                }
                [$output, $confidence] = $parsed;
            }
            $filled = Db::name('ai_suggestion')->where('id', $row['id'])->whereNull('suggested_value')
                ->update(['suggested_value' => $output, 'confidence' => $confidence, 'updated_at' => $now]);
            $row['suggested_value'] = $output;
            $row['confidence']      = $confidence;
            $row['updated_at']      = $now;
            // 只在这次真的回填成功时判定一次（并发的另一次同步已经回填过就不重复采纳）。
            if ($filled > 0) {
                $row = $this->autoAdoptEmpty($row);
            }
        } elseif ($taskStatus === AiJobService::STATUS_FAILED) {
            $error = (string) ($task['error'] ?? 'unknown');
            Db::name('ai_suggestion')->where('id', $row['id'])->whereNull('generation_error')
                ->update(['generation_error' => $error, 'updated_at' => $now]);
            $row['generation_error'] = $error;
            $row['updated_at']       = $now;
        }

        return $row;
    }

    /**
     * ：`config.ai_content.auto_adopt_empty` 开启时，生成完成的 `tag`/`summary`/`type_id` 建议若目标字段为空
     * （标签串/简介 trim 后为空，分类为 0）立即采纳（v10 `ContentAnnotator` → `AnnotationAdopter::adoptEmptyOnly()`）。
     * 写法同手工采纳（截断、分类合法性校验、索引与页面缓存失效），`processed_by=NULL` 表示系统采纳；分类不合法时保持待确认。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function autoAdoptEmpty(array $row): array
    {
        if (!in_array((string) $row['type'], self::V10_ANNOTATION_TYPES, true) || !$this->configService->get('ai_content')['auto_adopt_empty']) {
            return $row;
        }

        $id      = (int) $row['id'];
        $adopted = Db::transaction(function () use ($id): bool {
            $locked = $this->lockRow($id);
            if ((int) $locked['status'] !== self::STATUS_PENDING || $locked['suggested_value'] === null || $locked['generation_error'] !== null) {
                return false;
            }

            $mid     = (int) $locked['mid'];
            $type    = AiSuggestionType::from((string) $locked['type']);
            $current = $this->currentValue($mid, (int) $locked['rid'], $type, self::tableFor($mid));
            if ($current === null || !self::isEmptyTarget($type, $current)) {
                return false;
            }

            try {
                $this->acceptLockedRow($locked, null);
            } catch (ApiException) {
                return false;
            }

            return true;
        });

        if (!$adopted) {
            return $row;
        }

        $this->invalidateAfterApply((int) $row['mid'], (int) $row['rid']);

        return $this->mustFind($id);
    }

    /** v10 `adoptEmptyOnly()` 的判空口径：分类为 0 视为空，标签串/简介 trim 后为空视为空。 */
    private static function isEmptyTarget(AiSuggestionType $type, string $current): bool
    {
        if ($type === AiSuggestionType::TypeId) {
            return (int) $current === 0;
        }

        return trim($current) === '';
    }

    /**
     * 采纳落库（手工采纳、批量采纳、空值自动采纳共用）：照 v10 `AnnotationAdopter` 简介截断到 255、标签串截断到 100 再写。
     * 撤销写回 `original_value` 走 `applyValue()`，不截（原来就超过 100 字的标签串撤销后不能丢尾巴）。
     */
    private function adoptValue(int $mid, int $rid, AiSuggestionType $type, string $value, string $table): void
    {
        if ($type === AiSuggestionType::Summary) {
            $value = mb_substr(trim($value), 0, self::SUMMARY_MAX);
        } elseif ($type->isTag()) {
            $value = mb_substr(trim($value), 0, self::TAG_MAX);
        }

        $this->applyValue($mid, $rid, $type, $value, $table, true);
    }

    /**
     * `SELECT ... FOR UPDATE` 取建议行，供 `accept()`/`reject()`/
     * `revoke()`/`batchAccept()` 在各自的 `Db::transaction()` 内调用——
     * 锁住该行直到事务结束，天然串行化对同一条建议的并发操作，
     * 状态转移仍然额外做条件 `UPDATE`（belt-and-suspenders，同全仓库
     * 既定风格）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private function lockRow(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('ai_suggestion')->where('id', $id)->lock(true)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRawOrNull(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('ai_suggestion')->where('id', $id)->find();

        return $row;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    private function mustFind(int $id): array
    {
        return $this->findRawOrNull($id) ?? throw new ApiException(ErrorCode::NotFound);
    }

    /**
     * 目标字段/标签串的当前值；内容行不存在（已删/已回收）返回 `null`
     * 供调用方判定 404，与"值恰好是空串"区分开。
     */
    private function currentValue(int $mid, int $rid, AiSuggestionType $type, string $table): ?string
    {
        /** @var array<string, mixed>|null $contentRow */
        $contentRow = Db::name($table)->where('id', $rid)->find();
        if ($contentRow === null) {
            return null;
        }

        if ($type->isTag()) {
            return $this->tagString($mid, $rid);
        }

        return (string) ($contentRow[(string) $type->contentColumn()] ?? '');
    }

    private function applyValue(int $mid, int $rid, AiSuggestionType $type, string $value, string $table, bool $checkType = false): void
    {
        if ($type === AiSuggestionType::TypeId) {
            $typeId = (int) $value;
            $pid    = 0;
            if ($typeId > 0) {
                $typeRow = Db::name('type')->where('id', $typeId)->find();
                if ($checkType && ($typeRow === null || (int) $typeRow['mid'] !== $mid || (int) $typeRow['status'] !== 1)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $pid = $typeRow !== null ? (int) $typeRow['pid'] : 0;
            }
            Db::name($table)->where('id', $rid)->update(['type_id' => $typeId, 'type_id_1' => $pid, 'updated_at' => $this->now()]);

            return;
        }

        if ($type->isTag()) {
            $names = $value === '' ? [] : array_map('trim', explode(',', $value));
            $this->tagService->sync($mid, $rid, $names);

            return;
        }

        $column = (string) $type->contentColumn();
        Db::name($table)->where('id', $rid)->update([$column => $value, 'updated_at' => $this->now()]);
    }

    /**
     * `applyValue()` 落库之后的索引同步与页面缓存失效——照抄
     * `VodService::save()` 末尾的既定写法（同样放在事务外，见 `accept()`/
     * `revoke()`/`batchAccept()` 调用点的注释）。`type_id` 取内容行当前值
     * 用于分类列表页失效标签；行恰好在这中间被删除时 `value()` 返回
     * `null`，退化为只失效详情页与首页标签，不抛异常（同 `currentValue()`
     * 对"行不存在"的一贯处理，不让失效动作本身成为新的失败点）。
     */
    private function invalidateAfterApply(int $mid, int $rid): void
    {
        $table = self::tableFor($mid);

        /** @var int|string|null $typeId */
        $typeId = Db::name($table)->where('id', $rid)->value('type_id');

        $this->meiliSyncService->syncOne($mid, $rid);
        $this->pageCacheInvalidator->invalidateContent($table, $rid, $typeId !== null ? (int) $typeId : null);
    }

    /**
     * 当前标签串（按 `content_tag.sort` 升序、逗号拼接），content_tag
     * 结构见 `20260910000003_create_taxonomy_tables.php`。
     */
    private function tagString(int $mid, int $rid): string
    {
        /** @var \think\db\Query $query */
        $query = Db::name('content_tag');
        /** @var array<int, string> $names */
        $names = $query->alias('ct')
            ->join('tag t', 'ct.tag_id = t.id')
            ->where('ct.mid', $mid)->where('ct.rid', $rid)
            ->order('ct.sort', 'asc')
            ->column('t.name');

        return implode(',', $names);
    }

    /**
     * "原值快照 == 当前值"的比较口径（契约文档
     * `docs/contracts/admin-ai-suggestions.md`"比较口径"一节）：`trim()`
     * 后按 PHP `===` 严格比较，`NULL` 视为空串——不经 SQL，不受
     * `utf8mb4_0900_ai_ci` 排序规则大小写/重音不敏感的影响。
     */
    private static function valuesEqual(?string $a, ?string $b): bool
    {
        return trim((string) $a) === trim((string) $b);
    }

    /**
     * 候选分类（v10 `ContentAnnotator::typeCandidates()`：按 mid 过滤——影片不能被建议成文章分类；
     * 只取显示中的分类，按 sort 升序）。
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function typeCandidates(int $mid): array
    {
        $out = [];
        foreach (Db::name('type')->field('id,name')->where('mid', $mid)->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray() as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>                    $contentRow
     * @param array<int, array{id: int, name: string}> $candidates
     */
    private function buildTypePrompt(array $contentRow, array $candidates, string $table): string
    {
        $lines = [];
        foreach ($candidates as $c) {
            $lines[] = '- ' . $c['id'] . ': ' . $c['name'];
        }
        $kind = $table === 'vod' ? 'video' : ($table === 'art' ? 'article' : 'comic');

        return "You are a media cataloguing assistant. Return STRICT JSON only, with exactly these keys: type_id (integer, MUST be one of the candidate ids below, or 0 if none fits), confidence (number between 0 and 1). Never invent facts that are not present in the input.\n"
            . "Content kind: {$kind}\n"
            . 'Title: ' . (string) ($contentRow['name'] ?? '') . "\n"
            . 'Summary: ' . mb_substr((string) ($contentRow['blurb'] ?? ''), 0, 500) . "\n"
            . "Candidate categories (id: name):\n" . implode("\n", $lines);
    }

    /**
     * 解析并校验模型输出（v10 `ContentAnnotator::parseResult()`）：容忍 ` 围栏；`type_id` 必须落在候选集合内，
     * 否则（含 0=无合适）返回 null；置信度夹到 [0,1]。
     *
     * @param array<int, array{id: int, name: string}> $candidates
     *
     * @return array{0: string, 1: float}|null
     */
    private function parseTypeOutput(string $text, array $candidates): ?array
    {
        $text = trim((string) preg_replace(['/^`[a-zA-Z]*\s*/', '/\s*`$/'], '', trim($text)));
        $json = json_decode($text, true);
        if (!is_array($json)) {
            return null;
        }
        $typeId  = (int) ($json['type_id'] ?? 0);
        $allowed = array_column($candidates, 'id');
        if ($typeId <= 0 || !in_array($typeId, $allowed, true)) {
            return null;
        }
        $confidence = max(0.0, min(1.0, (float) ($json['confidence'] ?? 0)));

        return [(string) $typeId, $confidence];
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', (int) $this->clock->now());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'mid'              => (int) $row['mid'],
            'rid'              => (int) $row['rid'],
            'type'             => (string) $row['type'],
            'status'           => self::STATUS_LABELS[(int) $row['status']] ?? 'pending',
            'original_value'   => (string) $row['original_value'],
            'suggested_value'  => $row['suggested_value']  !== null ? (string) $row['suggested_value'] : null,
            'generation_error' => $row['generation_error'] !== null ? (string) $row['generation_error'] : null,
            'confidence'       => isset($row['confidence']) ? (float) $row['confidence'] : null,
            'ai_task_id'       => (int) $row['ai_task_id'],
            'prompt_version'   => (string) $row['prompt_version'],
            'model'            => (string) $row['model'],
            'processed_by'     => $row['processed_by'] !== null ? (int) $row['processed_by'] : null,
            'processed_at'     => $row['processed_at'],
            'reverted_by'      => $row['reverted_by'] !== null ? (int) $row['reverted_by'] : null,
            'reverted_at'      => $row['reverted_at'],
            'created_at'       => $row['created_at'],
            'updated_at'       => $row['updated_at'],
            'confirm_token'    => self::confirmToken($row),
        ];
    }
}
