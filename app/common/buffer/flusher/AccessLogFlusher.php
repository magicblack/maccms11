<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 抽样后的访问日志刷写（阶段 17「监控与安全」计划任务包 17E，取舍 7）。
 *
 * 与 `OpenAppLogFlusher`/`UserAccessLogFlusher` 同一模型：`access_log`
 * 是逐条追加的日志表，不是累加计数，借道既有 counter 哈希——把一次
 * 请求的全部维度编码进 `member`，`field` 固定用 `count` 记这个维度组合
 * 在本次刷写窗口内出现了多少次，刷写时按次数展开成对应行数 `INSERT`。
 *
 * **member 编码**：`"<method>|<status_code>|<is_admin>|<ip>|<base64(path)>"`。
 * `method` 只会是 HTTP 方法字面量、`status_code` 恒为数字、`is_admin`
 * 恒为 `0`/`1`/`2`（`2` 是已认证后台请求，）、`ip` 是写入端（`AccessLogSampler`）已经截断过的合法 IP
 * 字符串，四者都不可能出现 `|`；`path` 理论上来自请求方可控的 URL，
 * 单独 base64 编码放最后一段，同 `OpenAppLogFlusher` 对 `path` 的处理
 * 方式。
 *
 * `created_at` 写的是刷写发生的时刻，不是真实请求发生的时刻——与
 * `OpenAppLogFlusher`/`UserAccessLogFlusher` 同一已知偏差（`CounterBuffer`
 * 的 hIncrBy 计数模型本身就丢失了"哪一次 incr 具体发生在什么时候"这个
 * 信息），最大偏差约等于 `config.buffer.interval`（默认 60 秒）加队列
 * 排队延迟。
 */
final class AccessLogFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'access_log';
    }

    public function upsertChunk(array $rows): void
    {
        $now  = date('Y-m-d H:i:s');
        $data = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member, 5);
            if (count($parts) !== 5) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$method, $statusCodeRaw, $isAdminRaw, $ip, $pathEncoded] = $parts;

            $path = base64_decode($pathEncoded, true);
            $path = is_string($path) ? $path : '';

            $row = [
                'method'      => mb_substr($method, 0, 10),
                'path'        => mb_substr($path, 0, 255),
                'status_code' => (int) $statusCodeRaw,
                'ip'          => mb_substr($ip, 0, 45),
                'is_admin'    => $isAdminRaw === '1' || $isAdminRaw === '2' ? 1 : 0,
                // ：`2` = 后台 token 校验通过的请求（`AccessLogSampler`），异常检测排除这些行。
                'admin_authenticated' => $isAdminRaw === '2' ? 1 : 0,
                'created_at'          => $now,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('access_log')->insertAll($data);
    }
}
