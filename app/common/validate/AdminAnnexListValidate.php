<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\enum\AnnexMid;
use think\Validate;

/**
 * `GET /admin/annexes` 查询参数形状校验（阶段 13「系统设置与外部整合」
 * 计划任务包 13A）。出现本表之外的查询键由控制器 `array_diff_key()`
 * 拦截 422（既有约定）。
 *
 * `mid` 白名单消费 `AnnexMid::values()`（阶段 18F「插件体系收尾」计划
 * 任务包 18F-A），不再硬编码字面量——18B 交付时曾因字面量漏了插件的 30
 * 导致新域在后台附件列表不可筛选。
 */
final class AdminAnnexListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'rid'        => 'integer|gt:0',
        'ext'        => 'max:8',
        'referenced' => 'in:0,1',
        'keyword'    => 'length:1,100',
        'type'       => 'in:image,media,file',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'rid.integer'      => 'rid 必须是整数',
        'rid.gt'           => 'rid 必须大于 0',
        'ext.max'          => 'ext 最多 8 字',
        'referenced.in'    => 'referenced 只能是 0 或 1',
        'keyword.length'   => 'keyword 长度 1～100',
        'type.in'          => 'type 只能是 image、media 或 file',
        'page.egt'         => 'page 不能小于 1',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];

    public function __construct()
    {
        parent::__construct();

        $this->rule['mid'] = 'integer|in:' . implode(',', AnnexMid::values());
    }
}
