<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\upload\AnnexService;
use think\Validate;

/**
 * `POST /admin/annexes/delete` 请求体：`ids` 是正整数列表、`paths` 是 1～512 字节的字符串列表、`force` 布尔。
 * 只允许这三个键、二者合计 1～{@see AnnexService::BATCH_DELETE_MAX} 项由控制器校验（同 `Annex::index()` 拦未知查询键的写法）。
 */
final class AdminAnnexBatchDeleteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'ids'   => 'array|checkIds',
        'paths' => 'array|checkPaths',
        'force' => 'boolean',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.array'     => 'ids 必须是数组',
        'paths.array'   => 'paths 必须是数组',
        'force.boolean' => 'force 必须是布尔值',
    ];

    protected function checkIds(mixed $value): bool|string
    {
        foreach ((array) $value as $id) {
            if (!is_int($id) && !(is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1)) {
                return 'ids 必须是正整数';
            }
            if ((int) $id < 1) {
                return 'ids 必须是正整数';
            }
        }

        return true;
    }

    protected function checkPaths(mixed $value): bool|string
    {
        foreach ((array) $value as $path) {
            if (!is_string($path) || $path === '' || strlen($path) > 512) {
                return 'paths 每项须为 1～512 字节的字符串';
            }
        }

        return true;
    }
}
