<?php

declare(strict_types=1);

namespace app\common\service\update;

use think\facade\Db;

/**
 * 官方更新审计（协议 §12.3，）。只写事件、操作者、任务/版本、清单摘要与结果；
 * **不写**密钥、签名、清单正文、制品内容或完整响应体。
 */
final class UpdateAuditService
{
    public function record(
        string $event,
        string $actor,
        string $result,
        ?string $taskId = null,
        ?string $version = null,
        ?string $manifestSha256 = null,
        ?string $errorCode = null,
    ): void {
        Db::name('update_audit')->insert([
            'event'           => mb_substr($event, 0, 48),
            'actor'           => mb_substr($actor, 0, 64),
            'task_id'         => $taskId,
            'version'         => $version === null ? null : mb_substr($version, 0, 64),
            'manifest_sha256' => $manifestSha256,
            'result'          => mb_substr($result, 0, 16),
            'error_code'      => $errorCode === null ? null : mb_substr($errorCode, 0, 64),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forTask(string $taskId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = Db::name('update_audit')->where('task_id', $taskId)->order('id', 'asc')->select()->toArray();

        return $rows;
    }
}
