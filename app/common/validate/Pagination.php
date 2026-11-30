<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\Validate;

/**
 * 分页参数校验（规范第十章、计划决策 5）。
 * `page` 从 1 起，`per_page` 上限 100；越界一律 validation_failed。
 * 调用方先补默认值（page=1、per_page=20）再校验，本类只管边界。
 */
final class Pagination extends Validate
{
    /**
     * ：`page` 的上界，前台列表/搜索/用户中心类校验共用（`elt:` 拒绝式，超出与 `page=-1` 一样 422）。
     * think-validate 的 `integer` 只看 `is_numeric()`，`page=99999999999999999999` 会通过，`(page-1)*per_page`
     * 溢出成 float 拼进 LIMIT 或传给 int 形参就是 500。取 10 亿：乘上 `per_page` 上限 100 仍远小于 PHP_INT_MAX，
     * 又远大于任何真实的页数（v10 对超出总页数但不溢出的页码照常渲染空页，这部分不变）。
     */
    public const PAGE_MAX = 1000000000;

    /**
     * 不经 Validate 类、直接把 `(int) $query['page']` 交给 `->page()`/offset 计算的 Service 用（web `/map`、`/plot`、`/gbook`、`/search`）。
     *
     * @throws ApiException validation_failed
     */
    public static function assertPageWithinMax(int $page): void
    {
        if ($page > self::PAGE_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    // 注意：think-validate 的 min/max 校验的是字符串长度，不是数值大小
    // （'0' 长度为 1 会通过 min:1）；数值下限必须用 egt（>=）。
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1|elt:' . self::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . self::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
