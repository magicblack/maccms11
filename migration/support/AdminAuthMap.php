<?php

declare(strict_types=1);

namespace migration\support;

/**
 * v10 管理员权限 token（`admin_auth` 里逗号分隔的 `控制器/动作`）→ v11 权限点。
 *
 * 依据 v10 `application/admin/common/auth.php`：344 个节点，去重后 318 个 token，{@see self::TOKENS} 逐个列出（映射为空的
 * 也显式写出并注明原因）；完整性由 `tests/Unit/Migration/AdminAuthMapTest.php` 对照快照
 * `tests/fixtures/v10/admin_auth_tokens.txt` 校验。逐条理由见各行注释与计划 。
 *
 * **不得给出比 v10 更大的权限**：
 * - {@see self::TOKENS} 里一个 token 只映射到「能力不超过该 token」的 v11 权限点（v10 `info` 同时承担新增与编辑，
 *   打开编辑页即读取单条记录，所以映射到读、增、改）。
 * - v11 有些权限点比任何单个 v10 token 都粗（`config.*` 不分 scope、`user.manage`、`annex.manage`、`security.*` 等），
 *   这类点放在 {@see self::COMBOS}：管理员**同时**持有列出的全部 v10 token 才授予。
 * - `*` 不经本类产生，只由迁移步骤给 v10 `admin_id = 1`（v10 `Base.php:113` 硬编码放行）。
 *
 * **v10 里从未生效的 token**：v10 `check_auth()`（`application/admin/controller/Base.php:53-56`）把当前请求的控制器、
 * 动作 `strtolower()` 后与 `admin_auth` 原串比较，而控制器名来自 `Loader::parseName($controller, 1)`
 * （`thinkphp/library/think/App.php:570`）：`batch_player` 变成 `BatchPlayer`，小写后是 `batchplayer`，永远不等于
 * token 里的 `batch_player`；动作名含大写的 token（`vod/selectStatus`）同理。菜单用原样参数判权，所以会显示，点进去被拒。
 * 这些 token 照 v10 结果映射为空。
 *
 * **v10 隐式放行**（`Base.php:74-111`）体现在映射里：所有管理员都有 `index/welcome`（{@see self::IMPLICIT}）；
 * `addon/index`、`addon/downloaded` 可拉云市场目录（`:93-100`）；各内容 `info` 可调用多语言自动翻译（`:104-109`）；`safety/checkup`
 * 可执行一键修复（`:74-80`，细点 `security.checkup` 同时放行体检与修复）。`database/uploadstorage` 的隐式放行在 v11 没有对应动作
 * （备份直接写对象存储）。
 *
 * **细点**：v11 粗粒度的点（`user.manage`、`annex.manage`、`security.*` 等）在对应路由上并列了与 v10 单个动作一一对应的
 * 细点（`AdminPermission` 的 `粗点|细点`），v10 token 映射到细点，升级后能做的事不少于 v10，也不会拿到粗点里的其它动作；
 * 系统配置按 scope 授予 `config_scope.<scope>`，见 {@see self::CONFIG_SCOPES}。{@see self::COMBOS} 保留：全部持有时仍授予粗点。
 */
final class AdminAuthMap
{
    /** v10 对每个登录后台的管理员都追加 `index/index,index/welcome,index/logout`（`Base.php:111`）。 */
    public const IMPLICIT = ['dashboard.read'];

    /** @var array<string, list<string>> */
    public const TOKENS = [
        // actor
        'actor/data'  => ['actor.read'], // 列表
        'actor/del'   => ['actor.delete'], // 删除
        'actor/field' => ['actor.update'], // 单字段修改（状态、推荐等）
        'actor/info'  => ['actor.read', 'actor.create', 'actor.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译

        // addon
        'addon/add'          => [], // 本地安装说明页，无操作
        'addon/cloudcatalog' => ['plugin_market.read'], // 云市场目录
        'addon/cloudinstall' => ['plugin_market.install'], // 从云市场安装
        'addon/cloudrefresh' => ['plugin_market.read'], // 刷新云市场（v11 刷新在 plugin_market.read 下）
        'addon/config'       => ['plugin.read', 'plugin.config'], // 插件配置页：读取与保存
        'addon/downloaded'   => ['plugin.read', 'plugin_market.read'], // 已下载插件；同上可拉云市场目录
        'addon/index'        => ['plugin.read', 'plugin_market.read'], // 插件列表；v10 Base.php:93-100 授权 addon/index 即可拉云市场目录
        'addon/install'      => ['plugin.install'], // 安装已下载插件
        'addon/local'        => ['plugin_market.install_unsigned'], // 上传本地插件包
        'addon/state'        => ['plugin.state'], // 启用/停用
        'addon/uninstall'    => ['plugin.uninstall'], // 卸载
        'addon/upgrade'      => ['plugin_market.install'], // 插件升级（v11 经插件市场重新安装新版本）

        // admin
        'admin/del'   => ['admin.delete'], // 删除管理员
        'admin/field' => ['admin.update'], // 单字段修改（状态）
        'admin/index' => ['admin.read'], // 管理员列表
        'admin/info'  => ['admin.read', 'admin.update'], // v10 info 新增与编辑管理员（含口令、权限）；v11 新增管理员也在 admin.update 下

        // adminaudit
        'adminaudit/index' => ['audit.read'], // 操作审计列表
        'adminaudit/info'  => ['audit.read'], // 审计详情

        // ai_annotation
        'ai_annotation/adopt'    => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'ai_annotation/generate' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'ai_annotation/index'    => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'ai_annotation/reject'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // analytics
        'analytics/export' => ['analytics.read'], // 统计分析（v11 导出也在 analytics.read 下）
        'analytics/index'  => ['analytics.read'], // 统计分析（v11 导出也在 analytics.read 下）
        'analytics/trend'  => ['analytics.read'], // 统计分析（v11 导出也在 analytics.read 下）

        // annex
        'annex/check' => ['annex.check'], // 检测失效附件
        'annex/data'  => ['annex.read'], // 附件列表
        'annex/del'   => ['annex.delete'], // 删除附件
        'annex/file'  => ['annex.read'], // 附件文件浏览
        'annex/init'  => ['annex.init'], // 初始化附件表

        // api_doc
        'api_doc/index'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'api_doc/openapi' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // art
        'art/batch' => ['art.update'], // 批量修改
        'art/data'  => ['art.read'], // 列表
        'art/del'   => ['art.delete'], // 删除
        'art/field' => ['art.update'], // 单字段修改（状态、推荐等）
        'art/info'  => ['art.read', 'art.create', 'art.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译

        // batch_player
        'batch_player/batchDel'    => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'batch_player/batchStatus' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'batch_player/index'       => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // card
        'card/del'   => ['card.delete'], // 删除卡密
        'card/index' => ['card.read'], // 卡密列表（含导出）
        'card/info'  => ['card.manage'], // 批量生成卡密

        // cash
        'cash/audit' => ['cash.manage'], // 审核提现（通过/驳回）
        'cash/del'   => ['cash.delete'], // 删除提现记录
        'cash/index' => ['cash.read'], // 提现列表

        // chatroom
        'chatroom/data'  => ['chatroom.read'], // 聊天记录
        'chatroom/del'   => ['chatroom.delete'], // 删除聊天记录
        'chatroom/field' => ['chatroom.update'], // 审核、屏蔽消息（v11 同一权限点下还有禁言，同属聊天室管理）

        // cj
        'cj/col_content' => ['cj.run'], // 采集内容
        'cj/col_url'     => ['cj.run'], // 采集网址
        'cj/del'         => ['cj.delete'], // 删除节点与采集内容
        'cj/export'      => ['cj.read'], // 导出节点（v11 导出在 cj.read 下）
        'cj/import'      => ['cj.create'], // 导入节点
        'cj/index'       => ['cj.read'], // 自定义采集节点列表
        'cj/info'        => ['cj.read', 'cj.create', 'cj.update'], // 节点新增与编辑
        'cj/program'     => ['cj.read'], // 节点采集结果列表
        'cj/publish'     => ['cj.run'], // 发布到内容库

        // collect
        'collect/api'    => ['collect.run'], // 执行采集
        'collect/art'    => ['collect.run'], // 执行文章采集
        'collect/bind'   => ['collect.update'], // 分类绑定
        'collect/del'    => ['collect.delete'], // 删除资源站
        'collect/index'  => ['collect.read'], // 资源站列表
        'collect/info'   => ['collect.read', 'collect.create', 'collect.update'], // 资源站新增与编辑
        'collect/load'   => ['collect.run'], // 断点续采
        'collect/timing' => ['collect.read'], // 定时采集地址说明页（只读）
        'collect/union'  => ['ext.read'], // 联盟资源库列表：v11 对应资源中心，读权限在 ext.read 下
        'collect/vod'    => ['collect.run'], // 执行视频采集

        // comment
        'comment/data'  => ['comment.read'], // 评论列表
        'comment/del'   => ['comment.delete'], // 删除
        'comment/field' => ['comment.update'], // 审核、屏蔽
        'comment/info'  => ['comment.read', 'comment.update'], // 查看与编辑评论

        // content_quality
        'content_quality/index'         => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'content_quality/markRecommend' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // coupon
        'coupon/del'   => ['coupon.delete'], // 删除
        'coupon/field' => ['coupon.update'], // 单字段修改
        'coupon/index' => ['coupon.read'], // 列表
        'coupon/info'  => ['coupon.read'], // 新增/编辑表单页（只读）
        'coupon/save'  => ['coupon.create', 'coupon.update'], // 保存（新增与编辑共用）

        // danmaku
        'danmaku/data'  => ['danmaku.read'], // 弹幕列表
        'danmaku/del'   => ['danmaku.delete'], // 删除
        'danmaku/field' => ['danmaku.update'], // 审核、屏蔽

        // data_replace
        'data_replace/doReplace' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'data_replace/index'     => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // database
        'database/columns'       => ['database.read'], // 查看表字段
        'database/del'           => ['database.backup_delete'], // 删除备份
        'database/export'        => ['database.export'], // 备份
        'database/import'        => ['database.restore'], // 还原备份
        'database/index'         => ['database.read'], // 数据表与备份列表
        'database/optimize'      => ['database.optimize'], // 优化表
        'database/rep'           => ['data.replace'], // 数据库批量替换：v11 对应数据替换
        'database/repair'        => ['database.repair'], // 修复表（同上）
        'database/sql'           => [], // 执行 SQL：v11 只允许超级管理员（Database.php 判 *），安全收紧
        'database/uploadstorage' => [], // 备份上传对象存储：v11 备份直接写对象存储，无单独上传动作

        // domain
        'domain/del'    => ['site.delete', 'domain.delete'], // 删除站群条目（站点与其域名绑定）
        'domain/export' => ['site.read'], // 导出站群
        'domain/import' => ['site.update'], // 导入站群
        'domain/index'  => ['site.read', 'site.update', 'domain.read', 'domain.update'], // v10 站群（按域名配置站点名称、关键词等）：v11 拆成站点与域名绑定两张表，index 页同时读写

        // gbook
        'gbook/data'  => ['gbook.read'], // 留言列表
        'gbook/del'   => ['gbook.delete'], // 删除
        'gbook/field' => ['gbook.update'], // 审核
        'gbook/info'  => ['gbook.read', 'gbook.update'], // 查看与回复留言

        // group
        'group/del'   => ['user_group.delete'], // 删除会员组
        'group/field' => [], // 会员组单字段修改：v11 只有整体 PUT，授予会放大到全部字段；有 group/info 时已能修改
        'group/index' => ['user_group.read'], // 会员组列表
        'group/info'  => ['user_group.read', 'user_group.edit'], // 会员组新增与编辑

        // images
        'images/opt'  => [], // 图片同步选项页（只读表单）
        'images/sync' => ['image.localize'], // 远程图片同步到本地

        // index
        'index/clear'     => ['cache.clear'], // 清理缓存
        'index/iframe'    => [], // 切换后台布局，纯前端行为，v11 无对应端点
        'index/quickmenu' => [], // 快捷菜单：见 CONFIG_SCOPES quickmenu
        'index/select'    => [], // 公共下拉框数据：v11 由各资源自己的读接口提供，不单设权限点
        'index/unlocked'  => [], // 锁屏解锁：v11 auth/unlock 对所有已登录管理员开放，不需要权限点
        'index/welcome'   => ['dashboard.read'], // 后台首页统计（v10 Base.php:111 对所有管理员隐式放行）

        // link
        'link/batch' => ['link.update'], // 批量修改
        'link/del'   => ['link.delete'], // 删除
        'link/field' => ['link.update'], // 单字段修改
        'link/index' => ['link.read'], // 友链列表
        'link/info'  => ['link.read', 'link.update'], // 新增与编辑（v11 新增也在 link.update 下）

        // live
        'live/category'      => ['live_category.read'], // 直播分类列表
        'live/category_del'  => ['live_category.delete'], // 删除直播分类
        'live/category_info' => ['live_category.read', 'live_category.create', 'live_category.update'], // 直播分类新增与编辑
        'live/del'           => ['live.delete'], // 删除
        'live/field'         => ['live.update'], // 单字段修改
        'live/index'         => ['live.read'], // 列表
        'live/info'          => ['live.read', 'live.create', 'live.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑；授权 info 即可调用多语言自动翻译（v10 Base.php:104-109）

        // make
        'make/index'         => ['page_cache.read'], // 静态生成首页
        'make/index?ac2=wap' => [], // 手机版生成入口：动作名带查询串，check_auth 比较的是纯动作名，从未生效
        'make/info'          => ['page_cache.update'], // 生成详情页（v11 预热与清除同一权限点）
        'make/label'         => ['page_cache.update'], // 生成自定义页面（v11 预热与清除同一权限点）
        'make/make'          => ['page_cache.update'], // 执行生成（v11 预热与清除同一权限点）
        'make/map'           => ['sitemap.read', 'sitemap.update'], // 生成网站地图
        'make/opt'           => ['page_cache.read'], // 生成选项页
        'make/rss'           => [], // v11 RSS 动态输出，没有生成动作
        'make/topic_index'   => ['page_cache.update'], // 生成专题首页（v11 预热与清除同一权限点）
        'make/topic_info'    => ['page_cache.update'], // 生成专题详情（v11 预热与清除同一权限点）
        'make/type'          => ['page_cache.update'], // 生成分类页（v11 预热与清除同一权限点）

        // mall_goods
        'mall_goods/del'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'mall_goods/field' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'mall_goods/index' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'mall_goods/info'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // manga
        'manga/batch' => ['manga.update'], // 批量修改
        'manga/data'  => ['manga.read'], // 列表
        'manga/del'   => ['manga.delete'], // 删除
        'manga/field' => ['manga.update'], // 单字段修改（状态、推荐等）
        'manga/info'  => ['manga.read', 'manga.create', 'manga.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译

        // meilisearch
        'meilisearch/index'     => ['meili.read'], // 搜索引擎状态页
        'meilisearch/save'      => [], // 保存搜索设置：见 CONFIG_SCOPES meili
        'meilisearch/selfcheck' => ['meili.read'], // 自检
        'meilisearch/setup'     => ['meili.setup'], // 初始化索引
        'meilisearch/status'    => ['meili.read'], // 状态
        'meilisearch/sync'      => ['meili.sync'], // 同步数据 = 全量重建

        // monitor
        'monitor/access'                  => ['security.access'], // 访问分级：异常访问与封禁列表
        'monitor/access_ban'              => ['security.ban'], // 封禁 IP
        'monitor/access_unban'            => ['security.unban'], // 解封 IP
        'monitor/cron_token_reset'        => [], // 重置 cron 口令：见 CONFIG_SCOPES legacy
        'monitor/event'                   => ['alert.read'], // 告警事件
        'monitor/event_ack'               => ['alert.ack'], // 确认告警事件
        'monitor/index'                   => ['monitor.read', 'metric.read'], // 监控首页
        'monitor/live'                    => ['metric.read'], // 在线统计
        'monitor/realtime'                => ['metric.read'], // 实时指标
        'monitor/rule'                    => ['alert.read'], // 告警规则列表
        'monitor/rule_del'                => ['alert.delete'], // 删除告警规则
        'monitor/rule_enable_recommended' => ['alert.recommend'], // 启用推荐规则
        'monitor/rule_field'              => ['alert.status'], // 规则启停
        'monitor/rule_info'               => ['alert.read'], // 告警规则详情
        'monitor/rule_save'               => ['alert.save'], // 新增与修改规则
        'monitor/rule_test'               => ['alert.test'], // 测试规则
        'monitor/series'                  => ['metric.read'], // 时序指标
        'monitor/setting'                 => [], // 监控设置读取：见 CONFIG_SCOPES monitor
        'monitor/setting_save'            => [], // 监控设置保存：见 CONFIG_SCOPES monitor

        // notify
        'notify/broadcast' => ['notify.create'], // 广播通知
        'notify/del'       => ['notify.delete'], // 删除通知
        'notify/field'     => ['notify.update'], // 设为已读（PATCH /admin/notifications/{id}，）
        'notify/index'     => ['notify.read'], // 通知列表
        'notify/info'      => ['notify.read', 'notify.create'], // 发送通知

        // order
        'order/del'   => ['order.delete'], // 删除订单
        'order/index' => ['order.read'], // 订单与支付回调记录

        // plog
        'plog/del'   => ['points.delete'], // 删除积分日志
        'plog/index' => ['points.read'], // 积分日志

        // resource_hub
        'resource_hub/index'         => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'resource_hub/multi_collect' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'resource_hub/poster'        => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // role
        'role/data'  => ['role.read'], // 列表
        'role/del'   => ['role.delete'], // 删除
        'role/field' => ['role.update'], // 单字段修改（状态、推荐等）
        'role/info'  => ['role.read', 'role.create', 'role.update'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）

        // safety
        'safety/checkup' => ['security.checkup'], // 安全体检与一键修复（v10 Base.php:74-80 授权 checkup 即可执行 fix； 细点）
        'safety/data'    => ['security.data'], // 数据挂马检测与清洗
        'safety/file'    => ['security.file'], // 文件安全检测
        'safety/fix'     => [], // 一键修复：v10 是体检页上的按钮（auth.php show=0），单独持有而没有 checkup 时看不到体检结果；随 checkup 授予

        // seckill
        'seckill/del'   => ['seckill.delete'], // 删除
        'seckill/field' => ['seckill.update'], // 单字段修改
        'seckill/index' => ['seckill.read'], // 列表
        'seckill/info'  => ['seckill.read'], // 新增/编辑表单页（只读）
        'seckill/save'  => ['seckill.create', 'seckill.update'], // 保存（新增与编辑共用）

        // sign_milestone
        'sign_milestone/data'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'sign_milestone/del'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'sign_milestone/field' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'sign_milestone/info'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // system
        'system/config'           => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configaicontent'  => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configaicover'    => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configaisearch'   => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configaiseo'      => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configanalytics'  => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configapi'        => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configassistant'  => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configcollect'    => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configcomment'    => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configconnect'    => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configemail'      => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configinterface'  => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configpay'        => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configplay'       => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configpush'       => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configseo'        => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configsms'        => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configthemeai'    => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configupload'     => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configurl'        => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configuser'       => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configuseraccess' => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES
        'system/configweixin'     => [], // 系统配置页：按 scope 授予 config_scope.<scope>，见 CONFIG_SCOPES

        // task
        'task/data'    => ['task.read'], // 任务列表
        'task/del'     => ['task.delete'], // 删除
        'task/field'   => ['task.update'], // 单字段修改
        'task/info'    => ['task.read', 'task.create', 'task.update', 'content_i18n.translate'], // 新增与编辑；可调用多语言自动翻译（v10 Base.php:104-109）
        'task/log'     => ['task_log.read'], // 任务日志
        'task/log_del' => ['task_log.delete'], // 删除任务日志

        // template
        'template/ads'    => ['template.ads.read', 'template.ads.write'], // 广告位管理
        'template/del'    => ['template.file.write'], // 删除模板文件（v11 写权限含删除与回滚）
        'template/index'  => ['template.read', 'template.file.read'], // 模板目录与文件列表
        'template/info'   => ['template.file.read', 'template.file.write'], // 编辑模板文件
        'template/wizard' => [], // 标签向导说明页，无操作

        // template_market
        'template_market/activate' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'template_market/index'    => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'template_market/install'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'template_market/refresh'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // theme_design
        'theme_design/design'         => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/detect'         => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/gen_image'      => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/generate'       => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/generate_apply' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/history'        => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/index'          => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/load'           => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/preview'        => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/publish'        => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/rollback'       => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/save_step'      => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'theme_design/upload'         => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // timming
        'timming/del'   => ['custom_schedule_task.delete'], // 删除
        'timming/field' => ['custom_schedule_task.update'], // 启停
        'timming/index' => ['custom_schedule_task.read'], // 自定义定时任务列表
        'timming/info'  => ['custom_schedule_task.read', 'custom_schedule_task.create', 'custom_schedule_task.update'], // 新增与编辑

        // topic
        'topic/batch' => ['topic.update'], // 批量修改
        'topic/data'  => ['topic.read'], // 列表
        'topic/del'   => ['topic.delete'], // 删除
        'topic/field' => ['topic.update'], // 单字段修改（状态、推荐等）
        'topic/info'  => ['topic.read', 'topic.create', 'topic.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译

        // tpl_config
        'tpl_config/theme' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // type
        'type/batch'  => ['type.update'], // 批量修改
        'type/del'    => ['type.delete'], // 删除
        'type/extend' => ['type.read', 'type.update'], // 分类扩展字段：v11 读 types/:id/extend，写入走分类编辑
        'type/field'  => ['type.update'], // 单字段修改
        'type/index'  => ['type.read'], // 列表
        'type/info'   => ['type.read', 'type.create', 'type.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑；可调用多语言自动翻译（v10 Base.php:104-109）

        // ulog
        'ulog/del'   => ['user_record.delete'], // 删除记录
        'ulog/index' => ['user_record.read'], // 会员浏览/收藏记录

        // upload
        'upload/upload' => ['upload.create'], // 文件上传

        // urlsend
        'urlsend/baidu_bear' => ['seo_push.create'], // 熊掌号推送
        'urlsend/baidu_push' => ['seo_push.create'], // 百度推送
        'urlsend/index'      => ['seo_push.read'], // 推送记录
        'urlsend/push'       => ['seo_push.create'], // 推送

        // user
        'user/data'  => ['user.read'], // 会员列表
        'user/del'   => ['user.delete'], // 删除会员
        'user/field' => ['user.status'], // 会员单字段修改即改状态
        'user/info'  => ['user.read', 'user.edit'], // 会员新增与编辑（含改组、重置口令， 细点）

        // user_access_log
        'user_access_log/ban'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'user_access_log/del'   => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'user_access_log/index' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'user_access_log/info'  => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节
        'user_access_log/unban' => [], // v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节

        // vod
        'vod/audit'        => ['vod.update'], // 审核（改状态）
        'vod/batch'        => ['vod.update'], // 批量修改
        'vod/data'         => ['vod.read'], // 列表
        'vod/del'          => ['vod.delete'], // 删除
        'vod/field'        => ['vod.update'], // 单字段修改（状态、推荐等）
        'vod/info'         => ['vod.read', 'vod.create', 'vod.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译
        'vod/selectStatus' => [], // 批量选状态弹窗（v10 中从未生效：控制器名含下划线或动作名含大写，check_auth 小写比较永不命中，见计划第二节）

        // vodauditrule
        'vodauditrule/del'   => ['vod_audit_rule.delete'], // 删除
        'vodauditrule/field' => ['vod_audit_rule.update'], // 单字段修改
        'vodauditrule/index' => ['vod_audit_rule.read'], // 列表
        'vodauditrule/info'  => ['vod_audit_rule.read', 'vod_audit_rule.create', 'vod_audit_rule.update'], // 新增与编辑

        // voddowner
        'voddowner/del'   => ['downloader.delete'], // 删除
        'voddowner/field' => ['downloader.update'], // 单字段修改
        'voddowner/index' => ['downloader.read'], // 列表
        'voddowner/info'  => ['downloader.read', 'downloader.create', 'downloader.update', 'content_i18n.translate'], // 新增与编辑；可调用多语言自动翻译（v10 Base.php:104-109）

        // vodplayer
        'vodplayer/del'   => ['player.delete'], // 删除
        'vodplayer/field' => ['player.update'], // 单字段修改
        'vodplayer/index' => ['player.read'], // 列表
        'vodplayer/info'  => ['player.read', 'player.create', 'player.update', 'content_i18n.translate'], // 新增与编辑；可调用多语言自动翻译（v10 Base.php:104-109）

        // vodplayfail
        'vodplayfail/del'   => ['playfail.update'], // 清理上报记录（v11 清理在 playfail.update 下，该点另含改处理状态）
        'vodplayfail/index' => ['playfail.read'], // 播放失败上报列表

        // vodserver
        'vodserver/del'   => ['play_server.delete'], // 删除
        'vodserver/field' => ['play_server.update'], // 单字段修改
        'vodserver/index' => ['play_server.read'], // 列表
        'vodserver/info'  => ['play_server.read', 'play_server.create', 'play_server.update', 'content_i18n.translate'], // 新增与编辑；可调用多语言自动翻译（v10 Base.php:104-109）

        // website
        'website/batch' => ['website.update'], // 批量修改
        'website/data'  => ['website.read'], // 列表
        'website/del'   => ['website.delete'], // 删除
        'website/field' => ['website.update'], // 单字段修改（状态、推荐等）
        'website/info'  => ['website.read', 'website.create', 'website.update', 'content_i18n.translate'], // v10 info 同时承担新增与编辑（打开编辑页即读取单条；v11 读权限不分列表与单条）；v10 Base.php:104-109 授权 info 即可调用多语言自动翻译
    ];

    /** @var array<string, list<string>> v11 权限点 => 必须同时持有的 v10 token */
    public const COMBOS = [
        // config/:scope 不分 scope：只有 v10 全部系统配置页、快捷菜单、监控设置、搜索设置都有权限的管理员才授予
        'config.read' => ['system/config', 'system/configaicontent', 'system/configaicover', 'system/configaisearch', 'system/configaiseo', 'system/configanalytics', 'system/configapi', 'system/configassistant', 'system/configcollect', 'system/configcomment', 'system/configconnect', 'system/configemail', 'system/configinterface', 'system/configpay', 'system/configplay', 'system/configpush', 'system/configseo', 'system/configsms', 'system/configthemeai', 'system/configupload', 'system/configurl', 'system/configuser', 'system/configuseraccess', 'system/configweixin', 'index/quickmenu', 'monitor/setting', 'meilisearch/save'],
        // 同上，写入还要求监控设置保存与重置 cron 口令
        'config.update' => ['system/config', 'system/configaicontent', 'system/configaicover', 'system/configaisearch', 'system/configaiseo', 'system/configanalytics', 'system/configapi', 'system/configassistant', 'system/configcollect', 'system/configcomment', 'system/configconnect', 'system/configemail', 'system/configinterface', 'system/configpay', 'system/configplay', 'system/configpush', 'system/configseo', 'system/configsms', 'system/configthemeai', 'system/configupload', 'system/configurl', 'system/configuser', 'system/configuseraccess', 'system/configweixin', 'index/quickmenu', 'monitor/setting_save', 'monitor/cron_token_reset', 'meilisearch/save'],
        // 新增、编辑、改口令、改组、改状态、删除会员
        'user.manage' => ['user/info', 'user/field', 'user/del'],
        // 新增、编辑、删除会员组
        'user_group.manage' => ['group/info', 'group/field', 'group/del'],
        // 删除、检测、初始化（扫描）附件
        'annex.manage' => ['annex/del', 'annex/check', 'annex/init'],
        // 插件安装、卸载、启停、配置写入
        'plugin.update' => ['addon/config', 'addon/state', 'addon/install', 'addon/uninstall'],
        // 创建与删除备份
        'database.backup' => ['database/export', 'database/del'],
        // 优化与修复表
        'database.maintain' => ['database/optimize', 'database/repair'],
        // 重建、清空索引
        'meili.manage' => ['meilisearch/setup', 'meilisearch/sync'],
        // 告警规则新增、修改、启停、测试与事件确认
        'alert.update' => ['monitor/rule_save', 'monitor/rule_field', 'monitor/rule_enable_recommended', 'monitor/rule_test', 'monitor/event_ack'],
        // 还含会员访问日志（v10 user_access_log 从未生效），实际不会授予普通管理员
        'security.read' => ['monitor/access', 'safety/checkup', 'safety/file', 'safety/data', 'user_access_log/index'],
        // 同上，实际不会授予普通管理员
        'security.update' => ['monitor/access_ban', 'monitor/access_unban', 'safety/fix', 'user_access_log/del', 'user_access_log/ban', 'user_access_log/unban'],
    ];

    /**
     * v11 配置 scope => 必须同时持有的 v10 页面 token。持有后授予 `config_scope.<scope>`（该 scope 的读与写，路由
     * `config/:scope` 的 `config_scope.{scope}` 占位符）。一个 scope 由几个 v10 页面的字段合并而来时，要求全部页面都有授权，
     * 不会因为只持有其中一页就拿到另一页的字段。依据各 `*ConfigStep` 的来源：`SiteConfigStep`（v10 `site`/`app`/`extra`
     * 即 `system/config` 页 → site/template/content_list/search/social/page_cache/collect/security/lang/captcha）、
     * `AiSearchConfigStep`（`trusted_proxies` → security）、`OperationsConfigStep`、`UrlRuleConfigStep`、`LegacyConfigStep`
     * （`rewrite`/`interface`/`api`/`user`/`monitor.cron_token` → legacy）、`IntegrationConfigStep`、`UserConfigStep`、
     * `UserAccessConfigStep`。其余 scope 是 v11 新增功能，不经映射授予。
     *
     * @var array<string, list<string>>
     */
    public const CONFIG_SCOPES = [
        'site'            => ['system/config'],
        'template'        => ['system/config'],
        'content_list'    => ['system/config'],
        'search'          => ['system/config'],
        'social'          => ['system/config'],
        'page_cache'      => ['system/config'],
        'lang'            => ['system/config'],
        'captcha'         => ['system/config'],
        'security'        => ['system/config', 'system/configaisearch'],
        'collect'         => ['system/configcollect', 'system/config'],
        'seo'             => ['system/configseo'],
        'url_rule'        => ['system/configurl'],
        'legacy'          => ['system/configurl', 'system/configinterface', 'system/configapi', 'system/configuser', 'monitor/cron_token_reset'],
        'user'            => ['system/configuser'],
        'invite'          => ['system/configuser'],
        'cash'            => ['system/configuser'],
        'monitor'         => ['system/configuseraccess', 'monitor/setting', 'monitor/setting_save'],
        'upload'          => ['system/configupload'],
        'watermark'       => ['system/configupload'],
        'play'            => ['system/configplay'],
        'comment'         => ['system/configcomment'],
        'gbook'           => ['system/configcomment'],
        'weixin'          => ['system/configweixin'],
        'pay'             => ['system/configpay'],
        'oauth'           => ['system/configconnect'],
        'mail'            => ['system/configemail'],
        'sms'             => ['system/configsms'],
        'provide'         => ['system/configapi'],
        'webpush'         => ['system/configpush'],
        'analytics'       => ['system/configanalytics'],
        'ai_content'      => ['system/configaicontent'],
        'ai_cover'        => ['system/configaicover'],
        'ai_seo'          => ['system/configaiseo'],
        'ai_search'       => ['system/configaisearch'],
        'admin_assistant' => ['system/configassistant'],
        'theme_ai'        => ['system/configthemeai'],
        'quickmenu'       => ['index/quickmenu'],
        'meili'           => ['meilisearch/save'],
    ];

    /**
     * 把 v10 `admin_auth` 原串解析成 v11 权限点。token 按原样比较（v10 也是原样比较，大小写不同的 token 在 v10 本来就不生效）；
     * 空段与首尾空白忽略。
     *
     * @return array{points: list<string>, unmapped: list<string>, empty: list<string>} `unmapped` 是不在映射表里的 token，
     *         `empty` 是在映射表里、单独没有对应 v11 权限点、也没有参与任何已授予的组合规则或配置 scope 的 token
     */
    public static function resolve(string $v10Auth): array
    {
        $held = [];
        foreach (explode(',', $v10Auth) as $token) {
            $token = trim($token);
            if ($token !== '') {
                $held[$token] = true;
            }
        }

        $points   = self::IMPLICIT;
        $unmapped = [];
        $empty    = [];
        $used     = [];
        foreach (self::COMBOS as $point => $required) {
            if (array_diff($required, array_keys($held)) === []) {
                $points[] = $point;
                array_push($used, ...$required);
            }
        }
        foreach (self::CONFIG_SCOPES as $scope => $required) {
            if (array_diff($required, array_keys($held)) === []) {
                $points[] = 'config_scope.' . $scope;
                array_push($used, ...$required);
            }
        }

        foreach (array_keys($held) as $token) {
            $token = (string) $token;
            if (!array_key_exists($token, self::TOKENS)) {
                $unmapped[] = $token;
                continue;
            }
            // 单独没有对应点、也没有参与任何已授予的组合（含配置 scope）的 token 才列入 empty。
            if (self::TOKENS[$token] === [] && !in_array($token, $used, true)) {
                $empty[] = $token;
            }
            array_push($points, ...self::TOKENS[$token]);
        }

        $points = array_values(array_unique($points));
        sort($points);

        return ['points' => $points, 'unmapped' => $unmapped, 'empty' => $empty];
    }
}
