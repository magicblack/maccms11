<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 把联合同步（AI 对话站外目录，）留在 `ext_sync_job` 里的任务改成独立类型 `federation_recent`。
 *
 * #330 把这些任务记成 `feed_recent`，与 8E 站长建的任务同型，`collect:dispatch-due` 会把它们当 8E 任务认领。
 * 判据：`type=feed_recent` 且 `provider_code` 对应的 `ext_provider.type=federation`（联合同步的快照行；8E 的资源站是 `api`）。
 *
 * 可逆、幂等：`up()` 只改仍是 `feed_recent` 的命中行，`down()` 只改回 `federation_recent` 的行；重复执行无副作用。
 */
final class RetagFederationSyncJobType extends Migrator
{
    public function up(): void
    {
        $this->execute(
            "UPDATE ext_sync_job SET type = 'federation_recent' WHERE type = 'feed_recent' "
            . "AND provider_code IN (SELECT code FROM ext_provider WHERE type = 'federation')"
        );
    }

    public function down(): void
    {
        $this->execute("UPDATE ext_sync_job SET type = 'feed_recent' WHERE type = 'federation_recent'");
    }
}
