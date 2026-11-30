<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 第三方应用调用流水刷写（阶段 15「API 平台」计划任务包 15A「应用凭据」）。
 *
 * 与 `SearchQueryLogFlusher`/`UserAccessLogFlusher` 同一模型：`open_app_log`
 * 是逐条追加的日志表，不是累加计数，借道既有 counter 哈希——把一次调用的
 * 全部维度编码进 `member`，`field` 固定用 `count` 记这个维度组合在本次
 * 刷写窗口内出现了多少次，刷写时按次数展开成对应行数 `INSERT`。
 *
 * **member 编码**：`"<app_id>|<app_key>|<method>|<status_code>|<ip>|<base64(path)>"`。
 * `app_id` 恒为数字、`app_key` 是本类自己生成的定长十六进制串（见
 * `OpenAppService::generateAppKey()`）、`method` 只会是 HTTP 方法字面量、
 * `status_code` 恒为数字、`ip` 是 `ClientIp::resolve()` 解析出的合法 IP
 * 字符串，五者都不可能出现 `|`；`path` 理论上来自请求方可控的 URL，
 * 单独 base64 编码放最后一段，同 `UserAccessLogFlusher` 对 `user_name`
 * 的处理方式。
 *
 * `created_at` 写的是刷写发生的时刻，不是真实调用发生的时刻——与
 * `SearchQueryLogFlusher`/`UserAccessLogFlusher` 同一已知偏差（`CounterBuffer`
 * 的 hIncrBy 计数模型本身就丢失了"哪一次 incr 具体发生在什么时候"这个
 * 信息），最大偏差约等于 `config.buffer.interval`（默认 60 秒）加队列排队
 * 延迟。
 */
final class OpenAppLogFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'open_app_log';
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

            $parts = explode('|', (string) $member, 6);
            if (count($parts) !== 6) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$appIdRaw, $appKey, $method, $statusCodeRaw, $ip, $pathEncoded] = $parts;

            $path = base64_decode($pathEncoded, true);
            $path = is_string($path) ? $path : '';

            $row = [
                'app_id'      => (int) $appIdRaw,
                'app_key'     => mb_substr($appKey, 0, 64),
                'method'      => mb_substr($method, 0, 10),
                'path'        => mb_substr($path, 0, 255),
                'status_code' => (int) $statusCodeRaw,
                'ip'          => mb_substr($ip, 0, 45),
                'created_at'  => $now,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('open_app_log')->insertAll($data);
    }
}
