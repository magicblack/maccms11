<?php

declare(strict_types=1);

namespace app\common\validate;

/**
 * `PUT /admin/types/{id}` 专用：`pid` 必填（独立审核第一轮 P3.17）——更新时不允许
 * 省略 pid 静默当 0 处理，避免管理员漏填导致分类被意外挪到顶级。其余规则沿用
 * app\common\validate\TypeValidate（创建时 pid 可省略，默认顶级）。
 *
 * 独立审核第二轮 P3.6：不整份复制父类 `$rule`/`$message` 数组——那样两份规则会
 * 各自维护，容易漂移（第一轮就漏改过一次）。改成在构造函数里只覆盖 `pid`
 * 这一条，其余规则原样继承自 TypeValidate。
 */
final class TypeUpdateValidate extends TypeValidate
{
    public function __construct()
    {
        parent::__construct();

        $this->rule['pid']            = 'require|strict_uint|between:0,65535';
        $this->message['pid.require'] = 'pid 不能为空';
    }
}
