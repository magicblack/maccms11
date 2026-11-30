<?php

declare(strict_types=1);

// 异步批量写入缓冲注册表（2026-09-11 计划「异步批量写入」/「阶段 2D」2D1）。
//
// 不可变静态清单：每个缓冲名声明它累加计数用到的字段列表，以及负责把
// Valkey 里攒的增量刷写进业务表的 Flusher 类。`app\common\buffer\BufferRegistry`
// 只认这张表里出现过的 name/field，命令与队列任务遇到未登记的 name 直接
// 报错退出，不做动态拼接（计划「组件」第 2 条）。

return [
    'vod_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\VodHitsFlusher::class,
    ],
    // ：旧入口供应 detail_inc_hits 只加 hits 一列（v10 `vod_hits` 单列 inc）。
    'vod_hits_total' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\VodHitsTotalFlusher::class,
    ],
    'vod_play_fail' => [
        'fields'  => ['fail_count', 'switch_count'],
        'flusher' => \app\common\buffer\flusher\VodPlayFailFlusher::class,
    ],
    // 阶段 3C「文章漫画前台」计划：art/manga 点击计数，SQL 与 vod_hits 逐字
    // 相同（复用 ContentHitsFlusher，见 app/common/buffer/flusher/）。
    'art_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\ArtHitsFlusher::class,
    ],
    'manga_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\MangaHitsFlusher::class,
    ],
    // 阶段 4D「前台与计数」计划：演员/角色/专题/网址/直播点击计数，SQL 与
    // vod_hits 逐字相同（复用 ContentHitsFlusher）。
    'actor_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\ActorHitsFlusher::class,
    ],
    'role_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\RoleHitsFlusher::class,
    ],
    'topic_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\TopicHitsFlusher::class,
    ],
    'website_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\WebsiteHitsFlusher::class,
    ],
    'live_hits' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\LiveHitsFlusher::class,
    ],
    // 网址导航带回流量：列名与取值键都不是 hits*，不复用 ContentHitsFlusher
    // （见 WebsiteRefererFlusher 类注释）。
    'website_referer' => [
        'fields'  => ['referer'],
        'flusher' => \app\common\buffer\flusher\WebsiteRefererFlusher::class,
    ],
    // 阶段 5C「关键词日志与热搜」计划：搜索关键词日志是逐条追加的日志表，
    // 不是累加计数，借道既有 counter 哈希——member 编码全部维度，field
    // 固定 `count` 记出现次数，刷写时按次数展开成对应行数插入
    // `search_query_log`（见 SearchQueryLogFlusher 类注释）。
    'search_query_log' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\SearchQueryLogFlusher::class,
    ],
    // 阶段 6C「顶踩与评分」计划：vod/art/manga 顶踩计数，SQL 逐字相同
    // （复用 ContentDiggFlusher）。`up`/`down` 增量可能为负（改票），与
    // hits 类只增不减不同。
    'vod_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\VodDiggFlusher::class,
    ],
    'art_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\ArtDiggFlusher::class,
    ],
    'manga_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\MangaDiggFlusher::class,
    ],
    // 阶段 6C「顶踩与评分」计划：vod/art/manga 评分聚合，SQL 逐字相同
    // （复用 ContentScoreFlusher）：`score_all`/`score_num` 累加，`score`
    // 每次刷写按二者重算并保留一位小数。
    'vod_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\VodScoreFlusher::class,
    ],
    'art_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\ArtScoreFlusher::class,
    ],
    'manga_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\MangaScoreFlusher::class,
    ],
    // 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」：actor/role/topic/
    // website 顶踩计数与评分聚合，SQL 与 vod/art/manga 逐字相同（复用
    // ContentDiggFlusher/ContentScoreFlusher）。
    'actor_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\ActorDiggFlusher::class,
    ],
    'role_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\RoleDiggFlusher::class,
    ],
    'topic_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\TopicDiggFlusher::class,
    ],
    'website_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\WebsiteDiggFlusher::class,
    ],
    'actor_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\ActorScoreFlusher::class,
    ],
    'role_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\RoleScoreFlusher::class,
    ],
    'topic_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\TopicScoreFlusher::class,
    ],
    'website_score' => [
        'fields'  => ['score_all', 'score_num'],
        'flusher' => \app\common\buffer\flusher\WebsiteScoreFlusher::class,
    ],
    // 阶段 7「用户与账号」计划任务包 7B：前台风控日志（login/login_fail/
    // register），逐条追加，借道 counter 哈希，与 search_query_log 同一模型
    // （见 UserAccessLogFlusher 类注释）。
    'user_access_log' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\UserAccessLogFlusher::class,
    ],
    // 阶段 9 任务包 9B「评论」计划：评论顶踩，SQL 与 vod/art/manga 逐字相同
    // （复用 ContentDiggFlusher）。
    'comment_digg' => [
        'fields'  => ['up', 'down'],
        'flusher' => \app\common\buffer\flusher\CommentDiggFlusher::class,
    ],
    // 阶段 9 任务包 9B「评论」计划：父评论回复计数、举报计数，均为单字段
    // 只增计数（复用 AdditiveCounterFlusher）。
    'comment_reply_count' => [
        'fields'  => ['reply_count'],
        'flusher' => \app\common\buffer\flusher\CommentReplyCountFlusher::class,
    ],
    'comment_report' => [
        'fields'  => ['report'],
        'flusher' => \app\common\buffer\flusher\CommentReportFlusher::class,
    ],
    // 阶段 9 任务包 9E「关注 + 私信 + 动态流」：关注数/粉丝数，均为单字段
    // 只增减计数（复用 AdditiveCounterFlusher）。
    'user_follow_count' => [
        'fields'  => ['follow_count'],
        'flusher' => \app\common\buffer\flusher\UserFollowCountFlusher::class,
    ],
    'user_fans_count' => [
        'fields'  => ['fans_count'],
        'flusher' => \app\common\buffer\flusher\UserFansCountFlusher::class,
    ],
    // 阶段 9 任务包 9C「留言板 + 分享」计划：`vod.share_count`，单字段只增
    // 计数（复用 AdditiveCounterFlusher，同 comment_reply_count/comment_report
    // 的形态）。只对 mid=1（vod）内容生效，见 ShareCountFlusher 类注释。
    'vod_share_count' => [
        'fields'  => ['share_count'],
        'flusher' => \app\common\buffer\flusher\ShareCountFlusher::class,
    ],
    // 阶段 9 任务包 9D「弹幕 + 聊天室」计划：举报计数，单字段只增（复用
    // AdditiveCounterFlusher）。两张表均无顶踩列，不登记 digg 缓冲。
    'danmaku_report' => [
        'fields'  => ['report'],
        'flusher' => \app\common\buffer\flusher\DanmakuReportFlusher::class,
    ],
    'chat_message_report' => [
        'fields'  => ['report'],
        'flusher' => \app\common\buffer\flusher\ChatMessageReportFlusher::class,
    ],
    // 阶段 19L 批次六（v10 旧入口兼容 G2「互动社交」）：`gbook.report`，
    // 单字段只增（复用 AdditiveCounterFlusher，同 comment_report/
    // danmaku_report 的形态）。
    'gbook_report' => [
        'fields'  => ['report'],
        'flusher' => \app\common\buffer\flusher\GbookReportFlusher::class,
    ],
    // 阶段 15「API 平台」计划任务包 15A「应用凭据」：第三方应用调用流水，
    // 逐条追加，借道 counter 哈希，与 search_query_log/user_access_log 同一
    // 模型（见 OpenAppLogFlusher 类注释）。
    'open_app_log' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\OpenAppLogFlusher::class,
    ],
    // 阶段 15「API 平台」计划任务包 15E：支付回调流水，逐条追加，借道
    // counter 哈希，与 search_query_log/user_access_log 同一模型（见
    // PaymentCallbackLogFlusher 类注释）。
    'payment_callback_log' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\PaymentCallbackLogFlusher::class,
    ],
    // 阶段 16「AI 与数据分析」计划任务包 16A「埋点收集与明细存储」（取舍
    // 5）：会话/页面浏览/自定义事件三张明细表均走异步缓冲，不在
    // `POST /api/pv`/`POST /api/events` 请求内 INSERT。`stat_pv`/`stat_event`
    // 与 `search_query_log`/`open_app_log` 同一"逐条追加日志"模型；
    // `stat_session` 落库方式不同（`INSERT ... ON DUPLICATE KEY UPDATE`
    // 按 session_id 合并），见 `StatSessionFlusher` 类文档。
    'stat_session' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\StatSessionFlusher::class,
    ],
    'stat_pv' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\StatPvFlusher::class,
    ],
    'stat_event' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\StatEventFlusher::class,
    ],
    // 阶段 17「监控与安全」计划任务包 17F「审核规则命中可观测性」：
    // `vod_audit_rule_hit` 逐条追加，借道 counter 哈希，与
    // `search_query_log`/`user_access_log`/`open_app_log` 同一模型（见
    // VodAuditRuleHitFlusher 类注释）。
    'vod_audit_rule_hit' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\VodAuditRuleHitFlusher::class,
    ],
    // 阶段 17「监控与安全」计划任务包 17E「访问日志」（取舍 7）：抽样后的
    // 访问记录，逐条追加，借道 counter 哈希，与 search_query_log/
    // open_app_log/user_access_log 同一模型（见 AccessLogFlusher 类注释）。
    'access_log' => [
        'fields'  => ['count'],
        'flusher' => \app\common\buffer\flusher\AccessLogFlusher::class,
    ],
    // ：搜索引擎蜘蛛每日抓取次数（v10 欢迎页 botlist()），member 为 `<日期>|<引擎>`，
    // 由 web 中间件 SpiderStatTrack 计入（见 SpiderStatFlusher 类注释）。
    'spider_stat' => [
        'fields'  => ['hits'],
        'flusher' => \app\common\buffer\flusher\SpiderStatFlusher::class,
    ],
];
