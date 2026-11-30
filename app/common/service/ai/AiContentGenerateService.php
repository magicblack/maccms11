<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use think\facade\Db;
use Throwable;

/**
 * AI 内容同步生成与批量生成：
 *
 * - {@see generate()}：v10 `Api::generate`（`controller/Api.php:53-108`）。一次同步返回简介、标签、SEO 标题；`content_id>0` 记任务，`=0` 只出结果。
 * - {@see batch()}：v10 `Api::batch`（`:120-219`）。按内容 id 读影片/文章/专题，逐条生成、逐条记任务，返回每条成败；不写回内容表。
 * - {@see buildPrompt()}/{@see parseResponse()}：v10 `service/ContentGenerator.php:76-151`，逐行照搬。
 *
 * 通道用 `ai_content`（{@see AiContentChannel}，#751）。任务记在 `ai_task`（scope `ai_content`，`context` 带 mid/rid/内容类型），
 * #754 的任务看板按 v10 历史一样显示。限流照 v10（generate 每分钟 20 次、batch 5 次），v11 无会话，按管理员计。
 */
final class AiContentGenerateService
{
    public const CONTENT_TYPES = ['video', 'article', 'topic'];

    /** v10 插件 `config.php:150-172` 的九种输出语言（`ai_content.language` 的取值）。 */
    public const LANGUAGES = ['zh-cn', 'zh-tw', 'en-us', 'ko-kr', 'ja-jp', 'de-de', 'fr-fr', 'es-es', 'pt-pt'];

    /** v10 `content_type` => v11 mid。 */
    public const CONTENT_MID = ['video' => 1, 'article' => 2, 'topic' => 3];

    /** v10 模板变量（`view/admin/generate.html` 的表单字段）。 */
    public const DATA_KEYS = ['title', 'type', 'year', 'area', 'actor', 'director'];

    public const GENERATE_PER_MINUTE = 20;

    public const BATCH_PER_MINUTE = 5;

    public const PROMPT_VERSION = 'v10-aicontent-generate';

    private const CONTENT_TABLE = ['video' => 'vod', 'article' => 'art', 'topic' => 'topic'];

    /** `vod_person.role`：1 演员、2 导演（`VodService::ROLE_MAP`）。 */
    private const ROLE_ACTOR = 1;

    private const ROLE_DIRECTOR = 2;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly AiBudgetGuard $budgetGuard,
        private readonly AiDriverInterface $driver,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param array<string, string> $data 模板变量（{@see DATA_KEYS}）
     *
     * @return array{description: string, tags: list<string>, seo_title: string, raw: string, task_id: ?int}
     *
     * @throws ApiException too_many_requests|validation_failed|assistant_no_key|ai_daily_quota_exceeded|assistant_upstream_failed
     */
    public function generate(int $adminId, string $contentType, int $contentId, string $contentName, array $data): array
    {
        $this->rateLimiter->assert('ai_content_generate', 'a:' . $adminId, self::GENERATE_PER_MINUTE, 60);

        // v10：title 为空时取 content_name，仍为空报错。
        if (trim($data['title'] ?? '') === '' && trim($contentName) !== '') {
            $data['title'] = $contentName;
        }
        if (trim($data['title'] ?? '') === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg    = $this->channel();
        $prompt = self::buildPrompt($data, $contentType, $this->configService->get('ai_content'));
        $taskId = $contentId > 0 ? $this->openTask($prompt, $contentType, $contentId) : null;
        if ($taskId === null) {
            $this->budgetGuard->assertDailyCallBudget(AiTaskBoardService::SCOPE);
        }

        $outcome = $this->call($cfg, $prompt, $taskId);
        if (is_string($outcome)) {
            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        return $outcome + ['task_id' => $taskId];
    }

    /**
     * @param list<int> $ids
     *
     * @return array{items: list<array<string, mixed>>, processed: int, succeeded: int}
     *
     * @throws ApiException too_many_requests|assistant_no_key|ai_daily_quota_exceeded
     */
    public function batch(int $adminId, string $contentType, array $ids): array
    {
        $this->rateLimiter->assert('ai_content_batch', 'a:' . $adminId, self::BATCH_PER_MINUTE, 60);

        $content = $this->configService->get('ai_content');
        // v10：`array_slice($ids, 0, batch_size)`。
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, max(1, (int) $content['batch_size']));
        $cfg = $this->channel();

        $items = [];
        foreach ($this->loadRows($contentType, $ids) as $id => $data) {
            $prompt = self::buildPrompt($data, $contentType, $content);
            try {
                $taskId = $this->openTask($prompt, $contentType, $id);
            } catch (ApiException $e) {
                // 每日调用次数用尽（429）中断剩余项（同 AI 建议批量）；提示词超长、含非法字符只记这一条失败。
                if ($e->code() !== ErrorCode::ValidationFailed) {
                    throw $e;
                }
                $items[] = ['id' => $id, 'name' => $data['title'], 'success' => false, 'error' => 'invalid_prompt', 'task_id' => null];

                continue;
            }
            $outcome = $this->call($cfg, $prompt, $taskId);

            $items[] = is_string($outcome)
                ? ['id' => $id, 'name' => $data['title'], 'success' => false, 'error' => $outcome, 'task_id' => $taskId]
                : ['id' => $id, 'name' => $data['title'], 'success' => true, 'result' => $outcome, 'task_id' => $taskId];
        }

        return ['items' => $items, 'processed' => count($items), 'succeeded' => count(array_filter($items, static fn (array $i): bool => $i['success']))];
    }

    /**
     * v10 `ContentGenerator::buildPrompt()`：模板取 `prompt_<type>` → `prompt_video` → 内置默认；`{key}` 换成数据值，剩余占位符换成 `N/A`。
     * v10 用 `??`（空串也算有值）；v11 设置页的空值表示「未配置」，按非空判断。
     *
     * @param array<string, string> $data
     * @param array<string, mixed>  $content `ai_content` scope
     */
    public static function buildPrompt(array $data, string $contentType, array $content): string
    {
        $template = trim((string) ($content['prompt_' . $contentType] ?? ''));
        if ($template === '') {
            $template = trim((string) ($content['prompt_video'] ?? ''));
        }
        if ($template === '') {
            $template = self::defaultTemplate($contentType);
        }

        foreach ($data as $key => $value) {
            $template = str_replace('{' . $key . '}', (string) $value, $template);
        }

        return (string) preg_replace('/\{[a-z_]+\}/', 'N/A', $template);
    }

    /**
     * v10 `ContentGenerator::parseResponse()`：去掉 ` 围栏后按 JSON 解析；不是 JSON 对象时整段当简介。
     *
     * @return array{description: string, tags: list<string>, seo_title: string, raw: string}
     */
    public static function parseResponse(string $raw): array
    {
        $raw = trim($raw);
        $raw = (string) preg_replace('/^`(?:json)?\s*/i', '', $raw);
        $raw = (string) preg_replace('/\s*`$/', '', $raw);

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return [
                'description' => is_scalar($decoded['description'] ?? null) ? (string) $decoded['description'] : '',
                'tags'        => self::normalizeTags($decoded['tags'] ?? []),
                'seo_title'   => is_scalar($decoded['seo_title'] ?? null) ? (string) $decoded['seo_title'] : '',
                'raw'         => $raw,
            ];
        }

        return ['description' => $raw, 'tags' => [], 'seo_title' => '', 'raw' => $raw];
    }

    /**
     * v10 `ContentGenerator::normalizeTags()`：数组取字符串值去空；字符串按 `,` 拆分、trim、去空。
     *
     * @return list<string>
     */
    private static function normalizeTags(mixed $tags): array
    {
        if (is_array($tags)) {
            return array_values(array_filter(array_map(static fn (mixed $t): string => is_scalar($t) ? (string) $t : '', $tags), static fn (string $t): bool => $t !== ''));
        }
        if (is_string($tags)) {
            return array_values(array_filter(array_map('trim', explode(',', $tags)), static fn (string $t): bool => $t !== ''));
        }

        return [];
    }

    /** v10 `ContentGenerator::getDefaultTemplate()`：文章一套，其余（影片、专题）用影片模板。 */
    private static function defaultTemplate(string $contentType): string
    {
        if ($contentType === 'article') {
            return 'Based on the article titled "{title}" in the category "{type}", generate content in JSON format with keys: description, tags (array), seo_title. Reply ONLY with valid JSON.';
        }

        return 'Based on the video titled "{title}" ({year}, {area}), starring {actor}, directed by {director}, genre: {type}, generate content in JSON format with keys: description, tags (array), seo_title. Reply ONLY with valid JSON.';
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException assistant_no_key
     */
    private function channel(): array
    {
        $cfg = $this->aiJobService->scopeConfigFor(AiTaskBoardService::SCOPE);
        if ((string) $cfg['secret'] === '' || (string) $cfg['endpoint'] === '') {
            throw new ApiException(ErrorCode::AssistantNoKey);
        }

        return $cfg;
    }

    /** 登记任务并置为处理中（同步调用，不进队列）。 */
    private function openTask(string $prompt, string $contentType, int $contentId): int
    {
        $context = json_encode(['mid' => self::CONTENT_MID[$contentType], 'rid' => $contentId, 'type' => $contentType], JSON_UNESCAPED_UNICODE);
        $taskId  = $this->aiJobService->enqueueWithoutTaskJob($prompt, self::PROMPT_VERSION, null, $context !== false ? $context : null, AiTaskBoardService::SCOPE);
        $this->aiJobService->markProcessing($taskId);

        return $taskId;
    }

    /**
     * 同步调用一次；成功返回解析结果，失败返回分类码（任务同步记为失败）。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array{description: string, tags: list<string>, seo_title: string, raw: string}|string
     */
    private function call(array $cfg, string $prompt, ?int $taskId): array|string
    {
        $maxTokens = $taskId !== null
            ? (int) Db::name('ai_task')->where('id', $taskId)->value('max_output_tokens')
            : $this->budgetGuard->clampOutputTokens((int) $cfg['max_output_tokens'], AiTaskBoardService::SCOPE);

        try {
            $result = $this->driver->complete(new AiCompletionRequest(
                endpoint: (string) $cfg['endpoint'],
                secret: (string) $cfg['secret'],
                model: (string) $cfg['model'],
                prompt: $prompt,
                maxOutputTokens: $maxTokens,
                timeoutSeconds: (float) $cfg['timeout_seconds'],
                driver: (string) $cfg['driver'],
            ));
        } catch (AiTestEnvironmentBlockedException $e) {
            throw $e;
        } catch (BlockedUrlException) {
            return $this->fail($taskId, 'blocked');
        } catch (NetworkException $e) {
            return $this->fail($taskId, match ($e->kind) {
                NetworkErrorKind::ClientError => 'client_error',
                NetworkErrorKind::ServerError => 'server_error',
                NetworkErrorKind::Timeout     => 'timeout',
                default                       => 'connection_failed',
            });
        } catch (AiResponseInvalidException) {
            return $this->fail($taskId, 'invalid_response');
        } catch (Throwable) {
            return $this->fail($taskId, 'connection_failed');
        }

        $parsed    = self::parseResponse($result->text);
        $costCents = $this->aiJobService->costFor($result->outputTokens, AiTaskBoardService::SCOPE);
        if ($taskId !== null) {
            $this->aiJobService->markDone($taskId, (string) json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $result->outputTokens, $costCents);
        }
        $this->aiJobService->recordSpend($costCents, AiTaskBoardService::SCOPE);

        return $parsed;
    }

    private function fail(?int $taskId, string $reason): string
    {
        if ($taskId !== null) {
            $this->aiJobService->markFailed($taskId, $reason);
        }

        return $reason;
    }

    /**
     * 按 id 读内容（v10 `Api::batch` 的 `$fieldMap`）：影片带年份、地区、演员、导演；分类名取 `type` 表（v10 读不存在的 `type_name` 列，
     * 恒为空，见计划偏离表）；专题没有分类。顺序同传入的 id，不存在的跳过。
     *
     * @param list<int> $ids
     *
     * @return array<int, array<string, string>> id => 模板变量
     */
    private function loadRows(string $contentType, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $table  = self::CONTENT_TABLE[$contentType];
        $fields = $contentType === 'video' ? 'id,name,type_id,year,area' : ($contentType === 'article' ? 'id,name,type_id' : 'id,name');
        $rows   = Db::name($table)->whereIn('id', $ids)->column($fields, 'id');

        $typeIds = array_filter(array_map(static fn (array $r): int => (int) ($r['type_id'] ?? 0), $rows));
        $types   = $typeIds === [] ? [] : Db::name('type')->whereIn('id', array_values(array_unique($typeIds)))->column('name', 'id');

        $persons = [];
        if ($contentType === 'video' && $rows !== []) {
            foreach (Db::name('vod_person')->whereIn('vod_id', array_keys($rows))->whereIn('role', [self::ROLE_ACTOR, self::ROLE_DIRECTOR])->order(['sort' => 'asc', 'id' => 'asc'])->field('vod_id,role,name')->select()->toArray() as $p) {
                $persons[(int) $p['vod_id']][(int) $p['role']][] = (string) $p['name'];
            }
        }

        $out = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                continue;
            }
            $row  = $rows[$id];
            $data = ['title' => (string) $row['name'], 'type' => (string) ($types[(int) ($row['type_id'] ?? 0)] ?? '')];
            if ($contentType === 'video') {
                $data['year']     = (int) $row['year'] > 0 ? (string) $row['year'] : '';
                $data['area']     = (string) $row['area'];
                $data['actor']    = implode(',', $persons[$id][self::ROLE_ACTOR] ?? []);
                $data['director'] = implode(',', $persons[$id][self::ROLE_DIRECTOR] ?? []);
            }
            $out[$id] = $data;
        }

        return $out;
    }
}
