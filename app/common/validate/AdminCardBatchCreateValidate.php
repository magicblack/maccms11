<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/cards/batch` 请求体形状校验（阶段 11「会员变现」计划任务
 * 包 11C，阶段 19W「后台运营补齐（二）」计划补 `no_charset`）。
 *
 * `no_charset`（照抄 v10 `Card::info()` 的 `role_no` 单选：mixing/abc/
 * number，改成更易读的英文枚举）只影响卡号 `no` 的取字符集。
 *
 * `pwd_charset`只影响口令 `password`：
 * 换字符集时同时加长（letter 21 位、number 29 位），口令熵仍 ≥ 96 位
 * （11C 独立审核裁定的安全属性），`mixed`（默认）沿用 24 位十六进制，
 * 见 `CardService::PWD_CHARSETS`。
 *
 * `format`（阶段 19W 返工第 3 项，作者 2026-09-25 裁定）：`format=csv`
 * 时响应体是含明文口令的 CSV 附件，`format=json`（默认，不传等价）
 * 维持原有 JSON 形态不变——这是全流程里**唯一**能拿到明文口令的时机，
 * `card.password` 只存哈希，`GET /admin/cards/export` 之后再也读不到，
 * 见 `CardService::formatBatchCsv()` 类文档。
 */
final class AdminCardBatchCreateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'count'       => 'require|integer|between:1,1000',
        'money'       => 'require|float|egt:0',
        'points'      => 'require|integer|egt:0',
        'no_charset'  => 'string|in:mixed,letter,number',
        'pwd_charset' => 'string|in:mixed,letter,number',
        'format'      => 'string|in:json,csv',
    ];

    /** @var array<string, string> */
    protected $message = [
        'count.require'  => 'count 不能为空',
        'count.integer'  => 'count 必须是整数',
        'count.between'  => 'count 必须在 1 到 1000 之间',
        'money.require'  => 'money 不能为空',
        'money.float'    => 'money 必须是数字',
        'money.egt'      => 'money 不能小于 0',
        'points.require' => 'points 不能为空',
        'points.integer' => 'points 必须是整数',
        'points.egt'     => 'points 不能小于 0',
        'no_charset.in'  => 'no_charset 只能是 mixed、letter 或 number',
        'pwd_charset.in' => 'pwd_charset 只能是 mixed、letter 或 number',
        'format.in'      => 'format 只能是 json 或 csv',
    ];
}
