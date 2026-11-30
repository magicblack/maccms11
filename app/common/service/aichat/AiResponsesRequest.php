<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * `POST /api/ai/responses` 的请求体。只校验形状并归一化；
 * 门槛（开关、长度、限频、验证码、预算、熔断）在 `AiChatGate`。
 *
 * - `input`：问题，字符串（长度上限由门槛按 `ai_search.max_question_chars` 判）；
 * - `metadata.search_mode`：`fast`（出厂）/ `thinking`；`metadata.thread_id`：续聊的会话；`previous_response_id`：同上，按响应找会话；
 * - `movie`：结构化过滤（{@see AiCatalogFilter}），以及参考站的 `kind`/`sort`/`seed_*` 等字段——只校验是标量，作为上下文交给模型；
 * - `tools`：本页可用的**客户端工具**白名单（{@see AiClientTools::NAMES}），每项是工具名或 `{type?: 'client', name}`，最多 8 项，
 *   其它 422。只有声明了的客户端工具才会提供给模型；
 * - `client_context`：`{page?, playback?: {variant_id?, playback_group_id?, episode?, status?}}`，标量，作为上下文交给模型；
 * - `model`/`stream`/`metadata.quality`：参考站客户端会带，接受但不使用（恒为流式；模型由站点配置决定）。
 *
 * 未知顶层键 422（同仓库前台端点口径）。
 */
final class AiResponsesRequest
{
    private const TOP_KEYS = ['input', 'model', 'previous_response_id', 'stream', 'tools', 'client_context', 'metadata', 'movie'];

    private const MOVIE_SCALAR_KEYS = ['kind', 'year', 'area', 'language', 'genre', 'person_name', 'person_role', 'search_fields', 'relation_type', 'seed_query', 'seed_variant_id', 'same_kind', 'sort', 'playable', 'suggested_plan'];

    /**
     * @param array<string, scalar>      $movieContext
     * @param list<string>               $clientTools
     * @param array<string, mixed>       $clientContext
     * @param array<string, mixed>       $movie         原样（已校验）的 `movie`，客户端动作续接时还原过滤用
     */
    private function __construct(
        public readonly string $input,
        public readonly string $searchMode,
        public readonly ?string $threadId,
        public readonly ?string $previousResponseId,
        public readonly AiCatalogFilter $filter,
        public readonly array $movieContext,
        public readonly array $clientTools = [],
        public readonly array $clientContext = [],
        public readonly array $movie = [],
    ) {
    }

    /**
     * 客户端动作续接时要还原的部分。
     *
     * @return array{movie: array<string, mixed>, context: array<string, scalar>, client_tools: list<string>, client_context: array<string, mixed>}
     */
    public function toStored(): array
    {
        return ['movie' => $this->movie, 'context' => $this->movieContext, 'client_tools' => $this->clientTools, 'client_context' => $this->clientContext];
    }

    /**
     * 从 {@see toStored()} 还原：智能档、没有新问题（续接时模型只收到工具结果）。
     *
     * @param array<string, mixed> $stored
     */
    public static function restore(array $stored): self
    {
        $movie = is_array($stored['movie'] ?? null) ? $stored['movie'] : [];

        return new self(
            '',
            AiResponsesService::MODE_THINKING,
            null,
            null,
            AiCatalogFilter::fromArray($movie),
            is_array($stored['context'] ?? null) ? $stored['context'] : [],
            array_values(array_intersect(AiClientTools::NAMES, is_array($stored['client_tools'] ?? null) ? $stored['client_tools'] : [])),
            is_array($stored['client_context'] ?? null) ? $stored['client_context'] : [],
            $movie,
        );
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws ApiException validation_failed
     */
    public static function fromBody(array $body): self
    {
        if (array_diff(array_keys($body), self::TOP_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $input = $body['input'] ?? null;
        if (!is_string($input)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $meta = $body['metadata'] ?? [];
        if (!is_array($meta)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $mode = $meta['search_mode'] ?? AiResponsesService::MODE_FAST;
        if (!in_array($mode, [AiResponsesService::MODE_FAST, AiResponsesService::MODE_THINKING], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $threadId = self::optionalId($meta['thread_id'] ?? null, '/^thr_[0-9a-f]{24}$/');
        $prevId   = self::optionalId($body['previous_response_id'] ?? null, '/^resp_[0-9a-f]{24}$/');

        $movie = $body['movie'] ?? [];
        if (!is_array($movie)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $context = [];
        foreach ($movie as $key => $value) {
            if ($key === 'exclude_ids') {
                if (!is_array($value) || count($value) > AiCatalogFilter::MAX_EXCLUDE) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                foreach ($value as $id) {
                    if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                }
                continue;
            }
            if (!in_array($key, self::MOVIE_SCALAR_KEYS, true) || ($value !== null && !is_scalar($value))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($key === 'playable' && $value !== null && !is_bool($value)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (is_scalar($value) && $value !== '') {
                $context[(string) $key] = is_string($value) ? mb_substr($value, 0, 100) : $value;
            }
        }

        return new self(
            trim($input),
            $mode,
            $threadId,
            $prevId,
            AiCatalogFilter::fromArray($movie),
            $context,
            self::clientTools($body['tools'] ?? null),
            self::clientContext($body['client_context'] ?? null),
            $movie
        );
    }

    /**
     * @return list<string>
     *
     * @throws ApiException
     */
    private static function clientTools(mixed $tools): array
    {
        if ($tools === null) {
            return [];
        }
        if (!is_array($tools) || count($tools) > count(AiClientTools::NAMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $names = [];
        foreach ($tools as $tool) {
            if (is_array($tool)) {
                if (array_diff(array_keys($tool), ['type', 'name']) !== [] || ($tool['type'] ?? 'client') !== 'client') {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $tool = $tool['name'] ?? null;
            }
            if (!is_string($tool) || !in_array($tool, AiClientTools::NAMES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $names[$tool] = $tool;
        }

        return array_values($names);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private static function clientContext(mixed $context): array
    {
        if ($context === null) {
            return [];
        }
        if (!is_array($context) || array_diff(array_keys($context), ['page', 'playback']) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $out = [];
        if (isset($context['page'])) {
            if (!is_string($context['page'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $out['page'] = mb_substr($context['page'], 0, 60);
        }
        if (isset($context['playback'])) {
            $pb = $context['playback'];
            if (!is_array($pb) || array_diff(array_keys($pb), ['variant_id', 'playback_group_id', 'episode', 'status']) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($pb as $key => $value) {
                if ($value !== null && !is_scalar($value)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $out['playback'][$key] = is_string($value) ? mb_substr($value, 0, 40) : $value;
            }
        }

        return $out;
    }

    /** @throws ApiException */
    private static function optionalId(mixed $value, string $pattern): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }
}
