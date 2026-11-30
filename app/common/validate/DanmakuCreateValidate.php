<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/danmaku` 请求体形状校验（阶段 9 任务包 9D「弹幕 + 聊天室」
 * 计划）。影片是否存在、`config.danmaku.login` 是否要求登录、游客昵称是否
 * 必填均在 `app\common\service\social\DanmakuService` 判断（同
 * `CommentCreateValidate` 既定分工：跨表引用与运行时配置判断放 Service，
 * 不放静态 Validate），这里只做形状校验。
 *
 * `text` 长度上限用 `danmaku.text` 列宽度 200（`config.danmaku.max_length`
 * 可以调得更小，但不能超过列宽度，Service 层会再夹一次）。
 *
 * `color` 不在这里做格式校验（阶段 19L-5 批次六 D49）：v10 对不合法颜色值的
 * 处理是静默回落默认色，不是拒绝请求，此前这里的 `regex:/^#[0-9A-Fa-f]{6}$/`
 * 规则会让不合法颜色直接 422，与 v10 行为不符，已删除；白名单校验与回落
 * 逻辑统一收在 {@see \app\common\service\social\DanmakuService::normalizeColor()}。
 */
final class DanmakuCreateValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'vod_id'    => 'require|integer|gt:0',
        'sid'       => 'require|integer|egt:0',
        'nid'       => 'require|integer|egt:0',
        'play_time' => 'require|float|egt:0',
        'type'      => 'integer|in:0,1,2',
        'text'      => 'require|max:200',
        'name'      => 'max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.require'    => 'vod_id 不能为空',
        'vod_id.integer'    => 'vod_id 必须是整数',
        'vod_id.gt'         => 'vod_id 必须大于 0',
        'sid.require'       => 'sid 不能为空',
        'sid.integer'       => 'sid 必须是整数',
        'sid.egt'           => 'sid 不能小于 0',
        'nid.require'       => 'nid 不能为空',
        'nid.integer'       => 'nid 必须是整数',
        'nid.egt'           => 'nid 不能小于 0',
        'play_time.require' => 'play_time 不能为空',
        'play_time.float'   => 'play_time 必须是数字',
        'play_time.egt'     => 'play_time 不能小于 0',
        'type.integer'      => 'type 必须是整数',
        'type.in'           => 'type 只能是 0、1 或 2',
        'text.require'      => 'text 不能为空',
        'text.max'          => 'text 最多 200 字',
        'name.max'          => 'name 最多 30 字',
    ];
}
