<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 影片点击计数刷写（2026-09-11 计划「阶段 2D：前台接口与计数」2D1「接入方
 * 1」）。只做 `UPDATE`，不做 `INSERT`——`vod.id` 只可能由影片创建流程产生，
 * 缓冲里攒的增量如果指向一个已经被物理删除的影片，直接丢弃（计划：「不得
 * 插入不存在的影片」），不存在往 `vod` 表插入新行的路径，天然满足这条
 * 约束，也不需要行别名 upsert。
 *
 * 日/周/月归零按 `hits_at`（上次刷写时间，`NULL` 视为很久以前）与当前时间
 * 比较：跨零点的那一批记入新周期，是已知的、写进计划的误差（刷写有延迟，
 * 最多一个周期）。时区以数据库会话时区为准。
 *
 * 独立审核第一轮 P1-1 点 4：整个 chunk 一条 `UPDATE ... JOIN` 语句（MySQL
 * 8.0.19+ 的 `VALUES ROW(...)` 表值构造器当派生表，同 `VodPlayFailFlusher`
 * 的行别名 upsert 一样是 8.4 的新写法），取代原来「先查存在的 id、再逐行
 * UPDATE」——逐行 UPDATE 在 chunk 较大、`max_rows` 配得较大时会显著拉长
 * 单个事务的持有时间，从而拉长刷写锁的实际占用时长；一条语句缩短锁持有
 * 时间，是 P1-1 点 1（锁续期）之外从根源上降低并发接管概率的配套修复。
 * `JOIN` 天然只会匹配 `vod` 表里真实存在的 id，不存在的 id 不会被这条
 * 语句以任何方式插入新行，与原来「不得插入不存在的影片」的约束等价。
 * 所有值都走命名参数绑定，不做字符串拼接。
 *
 * 阶段 3C「文章漫画前台」计划做法第 0 节：SQL 构造已抽到通用基类
 * `ContentHitsFlusher`（`art`/`manga` 复用同一份 SQL 文本），本类改为
 * 薄子类，只把缓冲 name 与表名传给基类，行为逐字不变。
 */
final class VodHitsFlusher extends ContentHitsFlusher
{
    public function __construct()
    {
        parent::__construct('vod_hits', 'vod');
    }
}
