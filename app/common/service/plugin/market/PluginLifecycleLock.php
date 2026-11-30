<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use Closure;
use think\db\Connection;
use think\facade\Db;

final class PluginLifecycleLock
{
    /** @param Closure(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    public function run(string $slug, Closure $operation): array
    {
        /** @var Connection $connection */
        $connection = Db::connect();
        $key        = 'plugin_install:' . $slug;
        // @phpstan-ignore method.notFound
        $result = $connection->query('SELECT GET_LOCK(?, 0) AS acquired', [$key]);
        if ((int) ($result[0]['acquired'] ?? 0) !== 1) {
            throw new ApiException(ErrorCode::PluginInstallBusy);
        }
        try {
            return $operation();
        } finally {
            // @phpstan-ignore method.notFound
            $connection->query('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }
}
