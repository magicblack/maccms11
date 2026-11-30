<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/danmaku`、`GET /api/danmaku/dplayer` 共用的查询参数形状校验
 * （阶段 9 任务包 9D「弹幕 + 聊天室」计划）。三者均必填——弹幕恒按"某一集"
 * 拉取（`danmaku` 表索引 `idx_episode(vod_id,sid,nid,status)`），不支持
 * 跨集的全站弹幕流。`limit` 上限由 `config.danmaku.pull_limit_max` 在
 * Service 层截断，这里只做基本形状校验（正整数）。
 */
final class DanmakuListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'vod_id' => 'require|integer|gt:0',
        'sid'    => 'require|integer|egt:0',
        'nid'    => 'require|integer|egt:0',
        'limit'  => 'integer|gt:0',
    ];

    /** @var array<string, string> */
    protected $message = [
        'vod_id.require' => 'vod_id 不能为空',
        'vod_id.integer' => 'vod_id 必须是整数',
        'vod_id.gt'      => 'vod_id 必须大于 0',
        'sid.require'    => 'sid 不能为空',
        'sid.integer'    => 'sid 必须是整数',
        'sid.egt'        => 'sid 不能小于 0',
        'nid.require'    => 'nid 不能为空',
        'nid.integer'    => 'nid 必须是整数',
        'nid.egt'        => 'nid 不能小于 0',
        'limit.integer'  => 'limit 必须是整数',
        'limit.gt'       => 'limit 必须大于 0',
    ];
}
