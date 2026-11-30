<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 「按 ids 或 all 批量物理删除」端点的共用入参解析与分块执行（，对应 v10
 * `admin/controller/Order.php:48`、`Plog.php:41`、`Cash.php:45`、`index/controller/User.php:1196` 的
 * `ids`/`all` 参数）。
 *
 * 入参：`{ids: int[]}` 与 `{all: true}` 恰好给一个，`ids` 1-1000 项、元素严格正整数；
 * 未知键、两者同给、都没有、`all` 不是 `true` 一律 422（v10 为 `param_err`）。
 */
final class BatchDeleteTarget
{
    private const MAX_IDS = 1000;

    /** `all` 时单条 `DELETE ... LIMIT` 的行数，避免一条语句锁住整张大表。 */
    private const ALL_CHUNK = 5000;

    /**
     * @param array<string, mixed> $data
     *
     * @return array<int, int>|null `null` 表示 `all`
     */
    public static function parse(array $data): ?array
    {
        if (array_diff_key($data, ['ids' => true, 'all' => true]) !== [] || array_key_exists('ids', $data) === array_key_exists('all', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('all', $data)) {
            if ($data['all'] !== true) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return null;
        }

        $ids = $data['ids'];
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > self::MAX_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 物理删除 `$table` 里命中的行并返回实际删除数。`$ids === null` 即全部（分块删到没有行为止）；
     * `$scope` 是额外的等值条件（会员只能删自己的行：`['user_id' => $uid]`）。
     *
     * @param array<int, int>|null $ids
     * @param array<string, int>   $scope
     */
    public static function delete(string $table, ?array $ids, array $scope = []): int
    {
        if ($ids !== null) {
            return (int) Db::name($table)->where($scope)->whereIn('id', $ids)->delete();
        }

        $deleted = 0;
        do {
            $batch = (int) Db::name($table)->where($scope)->where('id', '>', 0)->limit(self::ALL_CHUNK)->delete();
            $deleted += $batch;
        } while ($batch >= self::ALL_CHUNK);

        return $deleted;
    }
}
