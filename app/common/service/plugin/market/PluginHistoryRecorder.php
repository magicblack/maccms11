<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use Closure;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 市场插件版本切换的历史事件：每次切换写一个 `plugins/{slug}/history/{timestamp}.json` 对象，
 * 内容 `{action, from_version, to_version, admin_id, result, reason, created_at}`。
 *
 * - `action`：`rollback` / `upgrade`（切换已经进入执行阶段，成败看 `result`）或 `switch_rejected`（执行前的检查被拒：已是当前版本、
 *   目标不存在、权限不足、锁被占用等）。
 * - 写失败只记 warning、绝不影响切换结果（事件是审计辅助，不是切换的一部分）。
 * - 对象名 = `date('YmdHis')` + 毫秒 + 8 字节随机后缀（16 位十六进制）：同一毫秒内多次写入也不覆盖，且按文件名降序即近似时间降序。
 *   后缀原为 2 字节，同毫秒 50 条约 1.9% 概率撞名、后写覆盖先写；8 字节时约 7e-17。
 */
final class PluginHistoryRecorder
{
    /** @var (Closure(string, string): void)|null */
    private ?Closure $writer;

    /**
     * @param (Closure(string, string): void)|null $writer 仅供测试：替换对象写入（key, body），可抛异常模拟写失败
     */
    public function __construct(?Closure $writer = null)
    {
        $this->writer = $writer;
    }

    /**
     * @param array{action: string, from_version: string, to_version: string, admin_id: int, result: string, reason: string|null} $event
     */
    public function record(string $slug, array $event): void
    {
        if (!PluginPackageKeys::isValidSlug($slug)) {
            return;
        }

        try {
            $timestamp = date('YmdHis') . sprintf('%03d', (int) (fmod(microtime(true), 1) * 1000)) . '-' . bin2hex(random_bytes(8));
            $key       = PluginPackageKeys::historyKey($slug, $timestamp);
            $body      = json_encode($event + ['created_at' => date('Y-m-d H:i:s')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            if ($this->writer !== null) {
                ($this->writer)($key, $body);
            } else {
                Filesystem::disk('s3')->write($key, $body);
            }
        } catch (Throwable $e) {
            Log::warning('PluginHistoryRecorder 写历史事件失败（不影响切换结果）：slug=' . $slug . '，' . $e->getMessage());
        }
    }

    /**
     * 最近的事件，按对象名降序（近似时间降序）。读取失败返回空数组。
     *
     * @return list<array<string, mixed>>
     */
    public function recent(string $slug, int $limit = 50): array
    {
        if (!PluginPackageKeys::isValidSlug($slug)) {
            return [];
        }

        try {
            $disk  = Filesystem::disk('s3');
            $names = [];
            foreach ($disk->listContents(PluginPackageKeys::dirPrefix($slug) . '/history/', false) as $item) {
                $path = (string) $item->path();
                if ($item->isFile() && str_ends_with($path, '.json')) {
                    $names[] = $path;
                }
            }
            rsort($names);

            $events = [];
            foreach (array_slice($names, 0, $limit) as $path) {
                $decoded = json_decode((string) $disk->read($path), true);
                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
            }

            return $events;
        } catch (Throwable $e) {
            Log::warning('PluginHistoryRecorder 读历史事件失败：slug=' . $slug . '，' . $e->getMessage());

            return [];
        }
    }
}
