<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\cache\RawRedis;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\service\TypeVisibilityService;
use RedisException;
use think\facade\Cache;
use think\facade\Db;
use Throwable;

/**
 * AI 找片输入联想：每项带一个可执行的 `plan`（前端点选后
 * 原样作为 `/api/ai/responses` 的请求体）。
 *
 * - 没给 `q`：站长热词（`legacy.search_hot`）+ 按搜索日志统计的热词（搜索关闭时只有前者），最多 {@see LIMIT} 条；
 * - 给了 `q`：可见影片里片名以 `q` 开头的（按热度）+ 含 `q` 的热词。
 *
 * 限频沿用搜索联想的 `search.suggest_rate_ip`/`suggest_rate_window_sec`（按真实客户端 IP，`ClientIp::resolve()`），超限返回空列表
 * （同 v10 联想口径）；Valkey 不可用时放行。
 */
final class AiSuggestService
{
    public const LIMIT = 8;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SearchService $searchService,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @return array{items: list<array{text: string, kind: string, id?: int, plan: array<string, mixed>}>}
     */
    public function suggest(string $q, string $ip): array
    {
        $q = mb_substr(trim($q), 0, 40);
        if (!$this->consumeRate($ip)) {
            return ['items' => []];
        }

        $items = [];
        $seen  = [];
        $add   = static function (string $text, string $kind, ?int $id = null) use (&$items, &$seen): void {
            $key = mb_strtolower($text);
            if ($text === '' || isset($seen[$key]) || count($items) >= self::LIMIT) {
                return;
            }
            $seen[$key] = true;
            $item       = ['text' => $text, 'kind' => $kind, 'plan' => ['input' => $text, 'metadata' => ['search_mode' => AiResponsesService::MODE_FAST]]];
            if ($id !== null) {
                $item['id'] = $id;
            }
            $items[] = $item;
        };

        if ($q !== '') {
            $rows = $this->typeVisibility->excludeDisabled(Db::name('vod')->where('status', 1)->whereNull('recycled_at'))
                ->whereLike('name', addcslashes($q, '%_\\') . '%')
                ->order('hits', 'desc')->order('id', 'desc')->limit(self::LIMIT)->field('id, name')->select()->toArray();
            foreach ($rows as $row) {
                $add((string) $row['name'], 'title', (int) $row['id']);
            }
        }
        foreach ($this->hotWords() as $word) {
            if ($q === '' || mb_stripos($word, $q) !== false) {
                $add($word, 'hot');
            }
        }

        return ['items' => $items];
    }

    /** @return list<string> */
    private function hotWords(): array
    {
        $words = $this->searchService->configHotWords();
        try {
            foreach ($this->searchService->hotWords(self::LIMIT, 30) as $row) {
                $words[] = (string) $row['keyword'];
            }
        } catch (Throwable) {
            // 搜索关闭（search_disabled）或日志查询失败：只用站长热词。
        }

        return array_values(array_filter(array_map('trim', $words), static fn (string $w): bool => $w !== ''));
    }

    private function consumeRate(string $ip): bool
    {
        $cfg    = $this->configService->get('search');
        $limit  = (int) ($cfg['suggest_rate_ip'] ?? 90);
        $window = max(1, (int) ($cfg['suggest_rate_window_sec'] ?? 60));
        if ($limit <= 0 || $ip === '') {
            return true;
        }
        $store = Cache::store('redis');
        $key   = $store->getCacheKey('ai-suggest-rate:' . md5($ip) . ':' . intdiv(time(), $window));
        $lua   = 'local n = redis.call("INCR", KEYS[1]); if n == 1 then redis.call("EXPIRE", KEYS[1], ARGV[1]) end; return n';
        try {
            $count = (int) RawRedis::run($store, static fn (\Redis $handler) => $handler->eval($lua, [$key, (string) ($window + 1)], 1));
        } catch (RedisException) {
            return true;
        }

        return $count <= $limit;
    }
}
