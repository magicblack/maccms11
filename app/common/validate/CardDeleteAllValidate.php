<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/cards`（`all=true` 全量清空形态）入参校验（阶段 19W
 * 「后台运营补齐（二）」计划返工第 1 项）。与按 id 批量删除
 * （`CardIdsValidate`）分成两个独立校验器的原因见该类文档「两个校验器
 * 分流」一节。
 *
 * `confirm` 必须精确等于 `Card::DELETE_ALL_CONFIRM`
 * （`DELETE_ALL_CARDS`）——照 v10 `Card::del()` 的 `all=1` 全量删除
 * 分支（无条件删空整张 `card` 表，含已售/已用卡，v10 源码只读参考，
 * 路径不写入仓库），v10 只靠前端 `confirm()` 弹窗拦一道、服务端没有
 * 任何二次校验；本仓库把这道确认搬到服务端，精确值匹配（不做大小写
 * 不敏感之类的宽松匹配），越难"手滑"触发越好——这是个不可逆的破坏性
 * 操作。精确值本身在
 * `app\admin\controller\Card::destroyBatch()` 里判断，本类只管形状。
 */
final class CardDeleteAllValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'all'     => 'require|boolean',
        'confirm' => 'require|string|max:40',
    ];

    /** @var array<string, string> */
    protected $message = [
        'all.require'     => 'all 不能为空',
        'all.boolean'     => 'all 必须是布尔值',
        'confirm.require' => 'confirm 不能为空',
        'confirm.string'  => 'confirm 必须是字符串',
        'confirm.max'     => 'confirm 长度不能超过 40',
    ];
}
