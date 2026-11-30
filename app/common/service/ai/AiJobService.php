<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ai\TaskJob;
use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\util\FormatCharGuard;
use think\facade\Db;
use think\facade\Queue;

/**
 * AI 任务入队与状态机（阶段 16「AI 与数据分析」计划任务包 16C）：`ai_task`
 * 落库记录一次 AI 调用的入参/结果/状态，真正的出站调用在队列 `ai.task`
 * （`app\common\job\Ai\TaskJob`）里异步执行——照抄
 * `app\common\service\seo\SeoPushService`/`app\common\service\sms\SmsService`
 * 的既定分工，调用方只调本类的公开方法，不直接碰 `ai_task` 表。
 *
 * 本包（16C）不产出任何面向内容的业务语义（如"给某个影片生成 SEO
 * 标题"）——那是阶段16D「AI 标注与 SEO 建议」的范围，本类只提供通用的
 * "登记一次 AI 调用 → 排队 → 异步执行 → 记录结果"基础设施，16D 的
 * 建议表可以引用本表的 `id` 作为 `ai_task_id` 追溯"当时用的是哪次调用、
 * 哪个提示词版本"。
 *
 * **状态机**：`queued`(0) → `processing`(1) → `done`(2)/`failed`(3)，没有
 * 从终态回退的路径。`markProcessing()`/`markDone()`/`markFailed()` 全部
 * 走条件更新（`WHERE id=? AND status=<期望的旧值>`，8B 既定幂等范式，见
 * `app\common\service\collect\CollectRunService::completePage()`/
 * `markFailed()`），未生效即静默跳过——挡住"迟到的重复投递把已经终态的
 * 任务重新改动"（think-queue at-least-once 语义下同一个 `task_id` 可能
 * 被投递并处理不止一次）与"两个并发 worker 同时认领同一个 queued 任务"
 * 两类竞态。
 */
final class AiJobService
{
    public const STATUS_QUEUED     = 0;
    public const STATUS_PROCESSING = 1;
    public const STATUS_DONE       = 2;
    public const STATUS_FAILED     = 3;

    /** 提示词渲染后的最大长度（防御性上限，避免异常调用把巨大文本灌进队列/数据库）。 */
    private const MAX_PROMPT_LENGTH = 8000;

    /**
     * 主题 AI 任务的提示词上限：路径 A 的 spec 由 Service 照 v10 静默截断到 12000
     * （`ThemeDesign.php:1500`），加固定前缀约 12020 字符，超过通用的 8000，否则约 7980 字以上的 spec 会在入队处 422（审核 P1-3）。
     */
    private const MAX_PROMPT_LENGTH_THEME = 32000;

    /**
     * 允许的 task_kind 取值：空串 = 通用调用（既有行为）；theme_a = 路径 A 设计令牌/截图识别；theme_image = AI 生成 Logo/头像。
     * 路径 B 整包产线（v10 `ThemeGen`/`ThemeGenerator`）只在 v10 未合并分支上，master 没有，不做，预留的路径 B 任务种类已删。
     */
    private const TASK_KINDS = ['', 'theme_a', 'theme_image', 'member_image', 'member_playlist'];

    /** system 提示词上限。 */
    private const MAX_SYSTEM_PROMPT_LENGTH = 32000;

    /** params（调用方自行编码的结构化入参）JSON 序列化后的上限；`theme_a` 任务会携带检测用截图的 base64（v10 上限 8MB 解码前，见 detect），故放宽到 11MB 字符。 */
    private const MAX_PARAMS_LENGTH = 20000;

    private const MAX_PARAMS_LENGTH_THEME_A = 11000000;

    private const MAX_PROMPT_VERSION_LENGTH = 40;

    /** `context` 是调用方（如 16D）自行编码的关联信息（如内容标识），本类不解释其内容，只做大小限制。 */
    private const MAX_CONTEXT_LENGTH = 500;

    /** @var array<int, string> */
    private const AI_SCOPES = ['ai', 'ai_content', 'theme_ai'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiBudgetGuard $budgetGuard,
        private readonly AiDriverInterface $driver,
        private readonly MetricsService $metricsService,
    ) {
    }

    /**
     * 登记一次 AI 调用并入队。`$maxOutputTokens` 为 null 时直接使用
     * `config.ai.max_output_tokens`；显式传入时经
     * `AiBudgetGuard::clampOutputTokens()` 钳制到不超过该配置上限
     * （v11 取舍 2「单次输出 token 上限」，钳制式）。
     *
     * （TPL-5）追加三个可选参数，默认值均不改变既有调用方的
     * 行为（不传即与改造前完全一致）：
     * - `$systemPrompt`：系统提示词，落 `ai_task.system_prompt`，
     *   `deliver()` 组装 `AiCompletionRequest` 时带上；
     * - `$taskKind`：任务种类（白名单见 {@see self::TASK_KINDS}），
     *   `theme_a` 的提示词上限放宽到 32000（见 {@see self::MAX_PROMPT_LENGTH_THEME}）；
     * - `$params`：结构化入参（JSON 序列化落 `ai_task.params`），
     *   `deliver()` 不解释、由业务侧（PR B 的队列任务）读取。
     *
     * @param array<string, mixed> $params
     *
     * @param bool $withTaskJob 是否同时把通用出站任务（`TaskJob`，队列
     *                          `ai.task`）入队；false 时只写台账，由调用方
     *                          自行投递自己的 job（：主题 AI 的
     *                          `ThemeAiJob` 也在同一条 `ai.task` 队列上，
     *                          完成模型调用后还要做后处理，不能由
     *                          `TaskJob` 先行消费）。
     *
     * @throws ApiException validation_failed（提示词/版本号/context 形状不合法）、
     *                       ai_driver_invalid（config.ai.driver 未登记）、
     *                       ai_daily_quota_exceeded（429，当日调用次数已达上限，不入队）
     */
    public function enqueue(string $prompt, string $promptVersion, ?int $maxOutputTokens = null, ?string $context = null, string $scope = 'ai', ?string $systemPrompt = null, string $taskKind = '', array $params = [], bool $withTaskJob = true): int
    {
        if (!in_array($scope, self::AI_SCOPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $prompt          = trim($prompt);
        $maxPromptLength = $taskKind === 'theme_a' ? self::MAX_PROMPT_LENGTH_THEME : self::MAX_PROMPT_LENGTH;
        if ($prompt === '' || mb_strlen($prompt) > $maxPromptLength || FormatCharGuard::hasDisallowedMultilineChar($prompt)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!in_array($taskKind, self::TASK_KINDS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($systemPrompt !== null) {
            $systemPrompt = trim($systemPrompt);
            if ($systemPrompt === '' || mb_strlen($systemPrompt) > self::MAX_SYSTEM_PROMPT_LENGTH || FormatCharGuard::hasDisallowedMultilineChar($systemPrompt)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if ($params !== []) {
            try {
                $paramsJson = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $maxParamsLength = $taskKind === 'theme_a' ? self::MAX_PARAMS_LENGTH_THEME_A : self::MAX_PARAMS_LENGTH;
            if (mb_strlen($paramsJson) > $maxParamsLength) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        } else {
            $paramsJson = null;
        }

        $promptVersion = trim($promptVersion);
        if ($promptVersion === '' || mb_strlen($promptVersion) > self::MAX_PROMPT_VERSION_LENGTH || FormatCharGuard::hasDisallowedChar($promptVersion)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($context !== null && (mb_strlen($context) > self::MAX_CONTEXT_LENGTH || FormatCharGuard::hasDisallowedChar($context))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg = $this->scopeConfig($scope);

        // 防御性复检：唯一权威是 AiDriverRegistry::isRegistered()，不由
        // 调用方/配置值拼类名（同 SmsService::deliver() 对 SmsDriverRegistry
        // 的双重校验思路）——正常情况下 ConfigService::update('ai', ...)
        // 已经在保存时挡过一次，这里是纵深防御。
        if (!AiDriverRegistry::isRegistered((string) $cfg['driver'])) {
            throw new ApiException(ErrorCode::AiDriverInvalid);
        }

        // 按日调用次数上限（拒绝式）：达到上限直接 429，不写库、不入队。
        $this->budgetGuard->assertDailyCallBudget($scope);

        // 路径 A（`theme_a`）同其它任务按 scope 配置钳制：v10 `ThemeDesign::themeAiChat()`（`:1020`）用的是站长配置的
        // `max_tokens`（500–8000、缺省 4000），不另设内定值（审核 P1-4）。
        $effectiveMaxOutputTokens = $this->budgetGuard->clampOutputTokens($maxOutputTokens ?? (int) $cfg['max_output_tokens'], $scope);

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name('ai_task')->insertGetId([
            'status'            => self::STATUS_QUEUED,
            'scope'             => $scope,
            'driver'            => (string) $cfg['driver'],
            'model'             => (string) $cfg['model'],
            'prompt'            => $prompt,
            'prompt_version'    => $promptVersion,
            'max_output_tokens' => $effectiveMaxOutputTokens,
            'context'           => $context,
            'system_prompt'     => $systemPrompt,
            'task_kind'         => $taskKind,
            'params'            => $paramsJson,
            'attempts'          => 0,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        if ($withTaskJob) {
            Queue::push(TaskJob::class, ['task_id' => $id], 'ai.task');
        }

        return $id;
    }

    /**
     * 入队但不投递通用出站任务（`withTaskJob=false` 的 enqueue 的内部实现），
     * 返回台账 id；调用方自行 `Queue::push(自己的 Job, ['task_id' => $id], 'ai.task')`。
     *
     * @param array<string, mixed> $params
     */
    public function enqueueWithoutTaskJob(string $prompt, string $promptVersion, ?int $maxOutputTokens = null, ?string $context = null, string $scope = 'ai', ?string $systemPrompt = null, string $taskKind = '', array $params = []): int
    {
        return $this->enqueue($prompt, $promptVersion, $maxOutputTokens, $context, $scope, $systemPrompt, $taskKind, $params, false);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRaw(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('ai_task')->where('id', $id)->find();

        return $row;
    }

    /**
     * 内容 AI 轮询视图：只返回契约字段，不含 prompt/context/凭据。
     *
     * @return array{id:int,state:string,result:mixed,error:?string}
     */
    public function contentAiPublicTask(int $id): array
    {
        $task = $this->findRaw($id);
        if ($task === null || !in_array((string) ($task['scope'] ?? ''), ['ai_seo', 'ai_cover', 'ai', 'ai_content'], true)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $result = null;
        if ($task['output'] !== null && (string) $task['output'] !== '') {
            $decoded = json_decode((string) $task['output'], true);
            $result  = is_array($decoded) ? $decoded : null;
        }

        return [
            'id'    => (int) $task['id'],
            'state' => match ((int) $task['status']) {
                self::STATUS_QUEUED     => 'queued',
                self::STATUS_PROCESSING => 'processing',
                self::STATUS_DONE       => 'done',
                default                 => 'failed',
            },
            'result' => $result,
            'error'  => $task['error'] !== null ? (string) $task['error'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function detail(int $id): array
    {
        $row = $this->findRaw($id);
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * `app\common\job\Ai\TaskJob` 专用：真正调用 `AiDriverInterface::complete()`
     * 并按结果更新状态。已经不是 `queued`/`processing`（即已是终态）时
     * 静默返回，不重复处理（8B 幂等范式）。
     *
     * 网络类异常（`NetworkException`/`BlockedUrlException`/
     * `AiResponseInvalidException`/`AiTestEnvironmentBlockedException`）
     * 原样向上抛出，由 `TaskJob` 决定重试或标记失败——本方法本身不吞掉
     * 任何异常（同 `MailService::deliver()` 的既定分工）。
     *
     * @throws \app\common\service\http\BlockedUrlException
     * @throws \app\common\service\http\NetworkException
     * @throws AiResponseInvalidException
     * @throws AiTestEnvironmentBlockedException
     */
    public function deliver(int $taskId): void
    {
        $task = $this->findRaw($taskId);
        if ($task === null) {
            return;
        }

        $status = (int) $task['status'];
        if ($status === self::STATUS_QUEUED) {
            if (!$this->markProcessing($taskId)) {
                // 已被并发的另一次投递抢先处理，跳过。
                return;
            }
        } elseif ($status !== self::STATUS_PROCESSING) {
            // 已是终态（done/failed），不重复处理。
            return;
        }

        // 按日花费上限（停止式）：已经达标就不再发起这次出站调用，
        // 直接标记失败并记录明确原因（v11 取舍 2）。
        if (!$this->budgetGuard->hasSpendBudgetRemaining((string) ($task['scope'] ?? 'ai'))) {
            $this->markFailed($taskId, 'daily_spend_limit_reached');

            return;
        }

        $cfg = $this->scopeConfig((string) ($task['scope'] ?? 'ai'));

        $request = $this->buildRequest($task, $cfg);

        $result = $this->driver->complete($request);

        $scope     = (string) ($task['scope'] ?? 'ai');
        $costCents = $this->budgetGuard->costForOutputTokens($result->outputTokens, $scope);
        $this->markDone($taskId, $result->text, $result->outputTokens, $costCents);
        $this->budgetGuard->recordSpend($costCents, $scope);
    }

    /**
     * 由台账行组装出站请求（deliver 与主题 AI 的 ThemeAiJob 共用；
     * ：theme 任务的 system_prompt 在 PR A 已落列，这里带上）。
     *
     * @param array<string, mixed> $task
     * @param array<string, mixed> $cfg scopeConfig() 的产出
     */
    public function buildRequest(array $task, array $cfg): AiCompletionRequest
    {
        return new AiCompletionRequest(
            endpoint: (string) $cfg['endpoint'],
            secret: (string) $cfg['secret'],
            model: (string) $task['model'],
            prompt: (string) $task['prompt'],
            maxOutputTokens: (int) $task['max_output_tokens'],
            timeoutSeconds: (float) $cfg['timeout_seconds'],
            driver: (string) $task['driver'],
            systemPrompt: ($task['system_prompt'] ?? null) !== null && (string) $task['system_prompt'] !== '' ? (string) $task['system_prompt'] : null,
        );
    }

    /**
     * 幂等条件更新：仅当当前仍是 `queued` 时生效，返回是否真的生效。

        $scope     = (string) ($task['scope'] ?? 'ai');
        $costCents = $this->budgetGuard->costForOutputTokens($result->outputTokens, $scope);
        $this->markDone($taskId, $result->text, $result->outputTokens, $costCents);
        $this->budgetGuard->recordSpend($costCents, $scope);
    }

    /**
     * 幂等条件更新：仅当当前仍是 `queued` 时生效，返回是否真的生效。
     */
    public function markProcessing(int $id): bool
    {
        $affected = Db::name('ai_task')
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_PROCESSING, 'updated_at' => date('Y-m-d H:i:s')]);

        return $affected > 0;
    }

    /**
     * 可重试的网络错误：只记录原因、递增尝试计数，不改变状态（仍是
     * `processing`，`TaskJob` 随后会 `release()` 重新投递）。仅当仍是
     * `processing` 时生效（同 8B `CollectRunService::recordTransientError()`）。
     */
    public function recordTransientError(int $id, string $message): void
    {
        Db::name('ai_task')
            ->where('id', $id)
            ->where('status', self::STATUS_PROCESSING)
            ->update([
                'error'      => $message,
                'attempts'   => Db::raw('attempts + 1'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * 仅当仍是 `processing` 时生效（挡住迟到的重复投递把已经终态的任务
     * 重新改动）。
     *
     * `$result`：业务侧后处理产物（JSON），与 `status=done` 在
     * **同一条 UPDATE** 里写入——轮询方读到 `done` 时 `result` 必然已就位，
     * 不存在「先 done 后补写结果」的中间态（审核 P2-7）。通用调用不传，保持
     * 既有行为。
     */
    public function markDone(int $id, string $output, int $outputTokens, int $costCents, ?string $result = null): bool
    {
        $update = [
            'status'        => self::STATUS_DONE,
            'output'        => $output,
            'output_tokens' => $outputTokens,
            'cost_cents'    => $costCents,
            'updated_at'    => date('Y-m-d H:i:s'),
        ];
        if ($result !== null) {
            $update['result'] = $result;
        }

        $affected = Db::name('ai_task')
            ->where('id', $id)
            ->where('status', self::STATUS_PROCESSING)
            ->update($update);

        // 阶段 17「监控与安全」计划任务包 17B：只在这次调用真的把任务
        // 推进到 done 时才计数（挡住迟到的重复投递重复计数，同
        // `CollectRunService::completePage()` 的思路）。
        if ($affected > 0) {
            $this->metricsService->incrementCounter(MetricsService::METRIC_AI_CALL);
        }

        // ：返回「这次调用是否真的把任务推进到 done」，图片任务据此
        // 只在真正推进时记一次花费（既有调用方忽略返回值，行为不变）。
        return $affected > 0;
    }

    /**
     * 改写任务行记录的驱动与模型（：图片任务在 `theme_ai` scope 下入队时
     * 记的是文本驱动/文本模型，执行时改写成实际使用的图像端点模型，台账才如实）。
     * 仅 `processing` 行生效。
     */
    public function setChannel(int $id, string $driver, string $model): void
    {
        Db::name('ai_task')
            ->where('id', $id)
            ->where('status', self::STATUS_PROCESSING)
            ->update(['driver' => $driver, 'model' => $model, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 仅当仍是 `processing` 时生效。`$reason` 是给运维/16D 排障看的分类
     * 原因（如 `timeout: ...`/`daily_spend_limit_reached`/`internal_error`），
     * 不得包含密钥明文（调用方已保证——见 `AiClient` 类文档）。
     */
    public function markFailed(int $id, string $reason, ?string $output = null, ?int $outputTokens = null, ?int $costCents = null): void
    {
        $update = [
            'status'     => self::STATUS_FAILED,
            'error'      => $reason,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        // （审核 P2-4）：模型已经调用成功、仅后处理失败时，原文与计费列照常落库
        // （事后可排障、日花费不被低估）；其余失败路径不传，保持既有行为。
        if ($output !== null) {
            $update['output']        = $output;
            $update['output_tokens'] = $outputTokens ?? 0;
            $update['cost_cents']    = $costCents    ?? 0;
        }

        $affected = Db::name('ai_task')
            ->where('id', $id)
            ->where('status', self::STATUS_PROCESSING)
            ->update($update);

        // 阶段 17「监控与安全」计划任务包 17B：`ai_call` 统计全部到达
        // 终态的调用（成功+失败，同 http_request 的口径），`ai_call_failure`
        // 只统计失败——与 `markDone()` 对称，同样只在这次调用真的生效
        // 时才计数。
        if ($affected > 0) {
            $this->metricsService->incrementCounter(MetricsService::METRIC_AI_CALL);
            $this->metricsService->incrementCounter(MetricsService::METRIC_AI_CALL_FAILURE);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'status'            => (int) $row['status'],
            'driver'            => (string) $row['driver'],
            'scope'             => (string) ($row['scope'] ?? 'ai'),
            'model'             => (string) $row['model'],
            'prompt'            => (string) $row['prompt'],
            'prompt_version'    => (string) $row['prompt_version'],
            'max_output_tokens' => (int) $row['max_output_tokens'],
            'output'            => $row['output']        !== null ? (string) $row['output'] : null,
            'output_tokens'     => $row['output_tokens'] !== null ? (int) $row['output_tokens'] : null,
            'cost_cents'        => $row['cost_cents']    !== null ? (int) $row['cost_cents'] : null,
            'error'             => $row['error']         !== null ? (string) $row['error'] : null,
            'attempts'          => (int) $row['attempts'],
            'context'           => $row['context'] !== null ? (string) $row['context'] : null,
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'],
        ];
    }

    /**
     * scope → AI 通道配置适配。
     *
     * - `ai`：原样（即 base）。
     * - `ai_content`：见 {@see AiContentChannel::resolve()}。
     * - 其余与 base 同键名的 scope：空键回退 base 的
     *   `endpoint`/`secret`/`model`/`prompt_template`/`prompt_version`
     *   （既有行为，不改）。
     * - `theme_ai`：键名与 base 不同
     *   （`api_base`/`api_key`/`timeout`/`max_tokens`），且驱动由
     *   `provider` 映射（openai→openai_compatible、claude→anthropic）
     *   而不是 `driver` 字段；`api_base` 是基址（同 v10），endpoint 由它按
     *   provider 拼 `/chat/completions` 或 `/messages`；空键回退 base 的 `endpoint`/`secret`/`model`
     *   （`theme_max_tokens`/超时放宽由调用方经 `maxOutputTokens` 显式
     *   传入，不经本适配）。
     *
     * @return array<string, mixed>
     */
    /**
     * scope → 通道配置的公共读口（主题 AI 的 ThemeAiJob 与 deliver 共用；
     * 含 theme_ai 的 provider→driver 与键名适配，见 scopeConfig()）。
     *
     * @return array<string, mixed>
     */
    public function scopeConfigFor(string $scope): array
    {
        return $this->scopeConfig($scope);
    }

    /** 按日花费上限是否仍有余量（ThemeAiJob 与 deliver 共用同一判据）。 */
    public function budgetRemaining(string $scope): bool
    {
        return $this->budgetGuard->hasSpendBudgetRemaining($scope);
    }

    /** 按输出 token 折算花费（ThemeAiJob 与 deliver 共用同一折算）。 */
    public function costFor(int $outputTokens, string $scope): int
    {
        return $this->budgetGuard->costForOutputTokens($outputTokens, $scope);
    }

    /** 累加当日已花费（ThemeAiJob 与 deliver 共用）。 */
    public function recordSpend(int $costCents, string $scope): void
    {
        $this->budgetGuard->recordSpend($costCents, $scope);
    }

    /** @return array<string, mixed> */
    private function scopeConfig(string $scope): array
    {
        $base = $this->configService->get('ai');
        if ($scope === 'ai') {
            return $base;
        }

        $scoped = $this->configService->get($scope);

        // ：AI 内容按 v10 `AiProvider::resolveConfig()` 由 provider/api_base/api_key 换算通道，没有密钥时整条回退 `ai`。
        if ($scope === 'ai_content') {
            return AiContentChannel::resolve($scoped, $base, $this->configService->get('ai_search'));
        }

        if ($scope === 'theme_ai') {
            $isClaude = (string) ($scoped['provider'] ?? 'openai') === 'claude';
            $driver   = $isClaude ? AiDriverRegistry::DRIVER_ANTHROPIC : AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE;
            // v10 `ThemeDesign::themeAiChat()`：`api_base` 是**基址**（形如
            // https://host/v1），代码按 provider 再拼 `/messages`（claude）或
            // `/chat/completions`（其余），拼之前去掉末尾 `/`。`AiClient` 把
            // endpoint 当完整地址 POST，所以在这里拼，v10 迁来的 api_base 才不会 404。
            // 只对 theme_ai 自己的 `api_base` 拼接；回退到 `ai.endpoint` 时它本来就是完整地址。
            $apiBase = rtrim(trim((string) ($scoped['api_base'] ?? '')), '/');

            return [
                'driver'            => $driver,
                'endpoint'          => $apiBase                            !== '' ? $apiBase . ($isClaude ? '/messages' : '/chat/completions') : (string) ($base['endpoint'] ?? ''),
                'secret'            => (string) ($scoped['api_key'] ?? '') !== '' ? (string) $scoped['api_key'] : (string) ($base['secret'] ?? ''),
                'model'             => (string) ($scoped['model'] ?? '')   !== '' ? (string) $scoped['model'] : (string) ($base['model'] ?? ''),
                'timeout_seconds'   => $scoped['timeout']    ?? 60,
                'max_output_tokens' => $scoped['max_tokens'] ?? 4000,
            ];
        }

        foreach (['endpoint', 'secret', 'model', 'prompt_template', 'prompt_version'] as $key) {
            if (($scoped[$key] ?? '') === '') {
                $scoped[$key] = $base[$key] ?? '';
            }
        }

        return $scoped;
    }
}
