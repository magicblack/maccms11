<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\ConfigService;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 语义 embedding 重排。
 *
 * 混合分 = `基础分 × (1 − w) + 余弦相似度 × w × 3`，`w = semantic_weight_percent / 100`（钳 0..1，v10 是 0..1 浮点配置）。未开启 `semantic_enabled`、
 * 没有条目、查询为空、向量请求失败都**原样返回**条目（fail-open，绝不拖垮检索）。候选取前 `semantic_candidates`（至少 3）条。
 * 单条文本向量按 `model + 文本` 缓存 24 小时（v10 是 ThinkPHP Cache，这里是共享 Valkey）；同请求内再放一级进程内缓存。
 */
final class AiEmbeddingRerank
{
    private const CACHE_TTL = 86400;

    /** @var array<string, array<int, float>|null> */
    private array $memo = [];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiSearchLlm $llm,
        private readonly Cache $cache,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->configService->get('ai_search')['semantic_enabled'];
    }

    /**
     * @param array<int, array<string, mixed>>                       $items
     * @param callable(array<string, mixed>): string                 $snippetOf 取条目用于向量的文本
     * @param callable(array<string, mixed>, int): float|null        $base      基础分，缺省按位置衰减 `max(0.35, 1 - idx * 0.06)`
     * @param callable(array<string, mixed>, array<string, mixed>): int|null $tie 同分比较器
     *
     * @return array<int, array<string, mixed>>
     */
    public function rerank(string $query, array $items, callable $snippetOf, ?callable $base = null, ?callable $tie = null, string $scoreKey = ''): array
    {
        $query = trim($query);
        if ($items === [] || $query === '' || !$this->enabled()) {
            return $items;
        }
        $cfg    = $this->configService->get('ai_search');
        $items  = array_slice($items, 0, max(3, (int) $cfg['semantic_candidates']));
        $weight = max(0.0, min(1.0, (int) $cfg['semantic_weight_percent'] / 100));

        $inputs = [$query];
        foreach ($items as $item) {
            $inputs[] = (string) $snippetOf($item);
        }
        $vectors = $this->vectors($inputs);
        if ($vectors === null) {
            return $items;
        }

        $ranked = [];
        foreach ($items as $idx => $item) {
            $sim   = self::cosine($vectors[0], $vectors[$idx + 1]);
            $basis = $base !== null ? (float) $base($item, $idx) : max(0.35, 1.0 - $idx * 0.06);
            $score = $basis * (1.0 - $weight) + $sim * $weight * 3.0;
            if ($scoreKey !== '') {
                $item[$scoreKey] = $score;
            }
            $ranked[] = ['item' => $item, 'score' => $score, 'idx' => $idx];
        }
        usort($ranked, static function (array $a, array $b) use ($tie): int {
            if ($a['score'] === $b['score']) {
                if ($tie !== null) {
                    $t = (int) $tie($a['item'], $b['item']);
                    if ($t !== 0) {
                        return $t;
                    }
                }

                return $a['idx'] <=> $b['idx'];
            }

            return $b['score'] > $a['score'] ? 1 : -1;
        });

        return array_column($ranked, 'item');
    }

    /**
     * 余弦相似度；维度取两者较小者，任一模长为 0 返回 0。
     *
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    public static function cosine(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n < 1) {
            return 0.0;
        }
        $dot = $na = $nb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $na  += $va * $va;
            $nb  += $vb * $vb;
        }

        return $na <= 0.0 || $nb <= 0.0 ? 0.0 : $dot / (sqrt($na) * sqrt($nb));
    }

    /**
     * 进程内缓存 → 共享缓存 → 只对未命中的一次批量请求，再回填。任一环节失败返回 null。
     *
     * @param array<int, string> $inputs
     *
     * @return array<int, array<int, float>>|null
     */
    private function vectors(array $inputs): ?array
    {
        $model   = trim((string) $this->configService->get('ai_search')['embedding_model']);
        $vectors = array_fill(0, count($inputs), null);
        $missIdx = [];
        $missTxt = [];
        foreach ($inputs as $i => $text) {
            $key = self::cacheKey($model, $text);
            $hit = $this->cacheGet($key);
            if ($hit !== null) {
                $vectors[$i] = $hit;
            } else {
                $missIdx[] = $i;
                $missTxt[] = $text;
            }
        }
        if ($missTxt !== []) {
            $fetched = $this->llm->embeddings($missTxt);
            if ($fetched === null) {
                return null;
            }
            foreach ($missIdx as $k => $i) {
                $vectors[$i] = $fetched[$k];
                $this->cacheSet(self::cacheKey($model, $missTxt[$k]), $fetched[$k]);
            }
        }

        /** @var array<int, array<int, float>> $vectors */
        return $vectors;
    }

    private static function cacheKey(string $model, string $text): string
    {
        return 'ai_embed:' . md5($model . "\x1e" . $text);
    }

    /** @return array<int, float>|null */
    private function cacheGet(string $key): ?array
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $val = null;
        try {
            $val = $this->cache->store('redis')->get($key);
        } catch (Throwable) {
            $val = null;
        }

        return $this->memo[$key] = is_array($val) && $val !== [] ? $val : null;
    }

    /** @param array<int, float> $vec */
    private function cacheSet(string $key, array $vec): void
    {
        $this->memo[$key] = $vec;
        try {
            $this->cache->store('redis')->set($key, $vec, self::CACHE_TTL);
        } catch (Throwable $e) {
            Log::warning('ai_embed.cache_set_failed ' . $e->getMessage());
        }
    }
}
