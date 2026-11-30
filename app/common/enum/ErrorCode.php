<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * 跨域错误码（规范第十章、计划决策 3）。
 *
 * case 值即失败信封里的 `error` 字段，snake_case，一经发布不得改名。
 * message 文案 key 固定为 `error.<value>`，9 种语言均在 app/lang/<lang>.php 提供真实译文。
 */
enum ErrorCode: string
{
    case ValidationFailed                 = 'validation_failed';
    case Unauthenticated                  = 'unauthenticated';
    case InvalidCredentials               = 'invalid_credentials';
    case Forbidden                        = 'forbidden';
    case NotFound                         = 'not_found';
    case MethodNotAllowed                 = 'method_not_allowed';
    case TooManyRequests                  = 'too_many_requests';
    case InternalError                    = 'internal_error';
    case PluginUploadConfirmationRequired = 'plugin_upload_confirmation_required';
    case PluginUploadForbidden            = 'plugin_upload_forbidden';
    case PluginUploadInvalidPackage       = 'plugin_upload_invalid_package';
    case PluginUploadConflict             = 'plugin_upload_conflict';

    case DependencyUnavailable = 'dependency_unavailable';

    // 分类切片新增（2026-09-11 计划「分类切片」，v10 规则对照）。
    case TypeHasChildren   = 'type_has_children';
    case TypeHasContent    = 'type_has_content';
    case TypeParentInvalid = 'type_parent_invalid';
    // 独立审核第一轮 P2.10：en 全局唯一。
    case TypeEnDuplicate = 'type_en_duplicate';

    // 阶段 1「配置入库」计划新增：标签／扩展分类字典维护。
    case TagNameDuplicate   = 'tag_name_duplicate';
    case TagInUse           = 'tag_in_use';
    case ClassNameDuplicate = 'class_name_duplicate';
    case ClassInUse         = 'class_in_use';
    // 独立审核第二轮 P3-6：改 mid 被引用挡住，跟"删除"是两个不同的操作，
    // 复用 ClassInUse（文案"无法删除"）会让站长以为自己点错了删除按钮。
    case ClassMidLocked = 'class_mid_locked';

    // 阶段 2A「播放器／播放服务器／下载器」计划新增。
    case PlayerCodeDuplicate     = 'player_code_duplicate';
    case PlayerInUse             = 'player_in_use';
    case PlayServerCodeDuplicate = 'play_server_code_duplicate';
    case PlayServerInUse         = 'play_server_in_use';
    case DownloaderCodeDuplicate = 'downloader_code_duplicate';
    case DownloaderInUse         = 'downloader_in_use';

    // 阶段 2B「影片核心」计划新增。
    case VodTypeInvalid          = 'vod_type_invalid';
    case VodRejectRemarkRequired = 'vod_reject_remark_required';
    case VodPublishTimeRequired  = 'vod_publish_time_required';
    case VodPublishTimeFuture    = 'vod_publish_time_future';
    case VodNotInRecycle         = 'vod_not_in_recycle';

    // 阶段 2C「影片后台列表筛选与批量操作」计划新增。
    case VodBatchTargetInvalid = 'vod_batch_target_invalid';
    case VodBatchOpRequired    = 'vod_batch_op_required';
    case VodBatchOpConflict    = 'vod_batch_op_conflict';
    case VodBatchTooMany       = 'vod_batch_too_many';

    // 阶段 3A「文章核心」计划新增（独立于 vod_*，不复用/不改名已发布的
    // vod 错误码）。
    case ArtTypeInvalid        = 'art_type_invalid';
    case ArtNotInRecycle       = 'art_not_in_recycle';
    case ArtContentTooLarge    = 'art_content_too_large';
    case ArtBatchTargetInvalid = 'art_batch_target_invalid';
    case ArtBatchOpRequired    = 'art_batch_op_required';
    case ArtBatchOpConflict    = 'art_batch_op_conflict';
    case ArtBatchTooMany       = 'art_batch_too_many';

    // 阶段 3B「漫画核心」计划新增（独立于 art_*，不复用/不改名已发布的
    // art 错误码）。
    case MangaTypeInvalid        = 'manga_type_invalid';
    case MangaNotInRecycle       = 'manga_not_in_recycle';
    case MangaChapterFromTooLong = 'manga_chapter_from_too_long';
    case MangaBatchTargetInvalid = 'manga_batch_target_invalid';
    case MangaBatchOpRequired    = 'manga_batch_op_required';
    case MangaBatchOpConflict    = 'manga_batch_op_conflict';
    case MangaBatchTooMany       = 'manga_batch_too_many';

    // 阶段 12「后台管理全集」计划任务包 12C：播放失败按筛选批量处置。
    case PlayFailBatchActionInvalid  = 'play_fail_batch_action_invalid';
    case PlayFailBatchNoNarrowing    = 'play_fail_batch_no_narrowing';
    case PlayFailBatchOverHardCap    = 'play_fail_batch_over_hard_cap';
    case PlayFailBatchNoMatch        = 'play_fail_batch_no_match';
    case PlayFailBatchInProgress     = 'play_fail_batch_in_progress';
    case PlayFailBatchFinishConflict = 'play_fail_batch_finish_conflict';
    case PlayFailBatchTooMany        = 'play_fail_batch_too_many';

    // 阶段 4A「演员与角色后台」计划新增。
    case ActorTypeInvalid  = 'actor_type_invalid';
    case ActorNotInRecycle = 'actor_not_in_recycle';
    case RoleVodInvalid    = 'role_vod_invalid';
    case RoleActorInvalid  = 'role_actor_invalid';
    case RoleNotInRecycle  = 'role_not_in_recycle';

    // 阶段 4B「专题与网址导航后台」计划新增。
    case WebsiteTypeInvalid  = 'website_type_invalid';
    case TopicNotInRecycle   = 'topic_not_in_recycle';
    case WebsiteNotInRecycle = 'website_not_in_recycle';

    // 阶段 5A「搜索服务与前台接口」计划新增：站长关闭搜索开关（`config.search.enabled`）
    // 时，`GET /api/search`、`GET /api/search/suggest` 均拒绝，独立于通用 Forbidden
    // （不是权限不足，是功能被站长主动关闭）。
    case SearchDisabled = 'search_disabled';

    // 阶段 6 前置批次「前台会员鉴权」计划新增：注册用户名占用、密码强度不达标。
    // 独立于 admin 侧任何错误码，登录失败统一复用既有 InvalidCredentials
    // （账号不存在/口令错误/账号被禁用/待激活一律同一错误码，不泄露账号状态）。
    case UserNameDuplicate = 'user_name_duplicate';
    case PasswordTooWeak   = 'password_too_weak';

    // 阶段 5D-3「后台管理与自检」计划新增：重建/清空/孤儿索引清理这几个
    // 索引运维端点连不上 Meilisearch 时的失败信封，独立于通用
    // `internal_error`（这是「外部依赖不可达」而不是本站代码缺陷）。
    case MeiliUnreachable = 'meili_unreachable';

    // 阶段 5D-3 独立审核第一轮返工新增：`POST /admin/meili/reindex`/`clear`
    // 与 `php think meili:reindex` 三个入口共用同一把 Valkey 互斥锁
    // （`MeiliOperationLock`），拿不到锁（已有重建/清空在跑）时的失败信封；
    // 409 语义是「与另一个正在进行的操作冲突」，不是 503（Meili 本身可达）。
    case MeiliOperationInProgress = 'meili_operation_in_progress';

    // 阶段 6A「播放/阅读/下载流程」计划新增：影片/文章/漫画密码校验
    // （`vod.pwd`/`pwd_play`/`pwd_down`、`art.pwd`、`manga.pwd`）。字段本身
    // 为空串时表示该内容未设置这一路密码，提交校验请求属于误用，与「密码
    // 提交但不匹配」区分成两个独立错误码，不复用笼统的 validation_failed。
    case PasswordNotRequired = 'password_not_required';
    case PasswordIncorrect   = 'password_incorrect';

    // 阶段 7「用户与账号」计划任务包 7A 新增：`/admin/user-groups` 删除保护。
    case UserGroupProtected = 'user_group_protected';
    case UserGroupInUse     = 'user_group_in_use';

    // 阶段 7「用户与账号」计划任务包 7B 新增：会员改密码时旧密码校验失败。
    // 独立于内容密码的 PasswordIncorrect（`vod.pwd` 等），也独立于登录失败的
    // InvalidCredentials——这是"已登录用户操作自己账号"场景，不涉及账号
    // 枚举风险，用专门错误码而不是复用上述任一个，避免前端据错误码分支时
    // 把三种完全不同的业务场景混在一起判断。
    case OldPasswordIncorrect = 'old_password_incorrect';

    // 阶段 7「用户与账号」计划任务包 7D 新增：注册时提交的 `invite_code`
    // 非空但未匹配到任何会员（生成时只做「查重」不做唯一约束，注册时精确
    // 匹配——见 v11 取舍第 5 条）。协调者裁定采用 422 而非静默忽略：便于
    // 用户发现自己填错了邀请码；错误信息不区分"码不存在"与"码属于谁"，
    // 不构成对具体账号的探测面。
    case InviteCodeInvalid = 'invite_code_invalid';

    // 阶段 7「用户与账号」计划任务包 7C 新增：后台给会员分配会员组
    // （`PUT /admin/users/{id}/groups`）时，`group_ids` 里出现不存在或
    // 已停用（`status=0`）的会员组 id。
    case UserGroupInvalid = 'user_group_invalid';

    // 阶段 18「部署编排」计划任务包 18V「配置逐组评估与对齐」第一批
    // （前端缺口 #6，会员互动配置注册与审核组）新增：`config.user.status`/
    // `reg_open` 任一为 `false` 时 `POST /api/auth/register` 拒绝，同
    // `SearchDisabled`/`CommentDisabled` 等既定"功能被站长主动关闭"口径，
    // 独立于通用 `Forbidden`。
    case UserRegistrationDisabled = 'user_registration_disabled';

    // 同批新增：`config.user.reg_num`（同一 IP 当天注册账号数上限，`0`＝
    // 不限）达到上限时的失败信封，命名与判定思路同既有
    // `AiDailyQuotaExceeded`/`OpenAppQuotaExceeded`（`*_quota_exceeded`
    // 系列，按天计数），但本项按 `user.reg_ip`+当天 `created_at` 查库计数
    // 而非 Valkey 固定窗口，与既有 `too_many_requests`（同一 IP 1 小时内
    // 注册次数限流）是两条独立防线，语义不同故不复用同一错误码。
    case UserRegisterIpDailyLimitExceeded = 'user_register_ip_daily_limit_exceeded';

    // `config.user.filter_words`（用户名过滤词）命中时复用既有
    // `WordFilterRejected`——语义本就是"内容因命中过滤词被拒绝"，用户名
    // 也是一种被过滤的内容，不为它单独开新码（同批验收口径"能复用就
    // 复用"）。

    // 阶段 8「采集与数据交换」计划任务包 8B「资源站采集」新增：
    // `/admin/collects` CRUD、分类绑定、运行（run）状态机。
    case CollectBindingTypeInvalid = 'collect_binding_type_invalid';
    case CollectRunAlreadyActive   = 'collect_run_already_active';
    case CollectRunNotCancellable  = 'collect_run_not_cancellable';
    case CollectRunNotResumable    = 'collect_run_not_resumable';
    // 独立审核第二轮返工 P2-5：`categories()`/`testConnection()` 对称处理
    // 网络/解析/出站拦截异常——资源站不可达、响应无法解析、URL 被
    // SafeHttpClient 拦截，统一映射到这一个错误码，不再是 `testConnection()`
    // 原来的"诊断性质、恒 200"设计。502（网关从上游拿不到可用响应）而非
    // 503（`MeiliUnreachable` 用的——那是本站自己依赖的内部服务不可达）。
    case CollectSourceUnreachable = 'collect_source_unreachable';
    // 采集分类「一键同步分类」/「自动绑定」（照 v10 `admin/resourcehub/no_remote_types`）：
    // 资源站可达但响应里没有任何分类，v10 与「获取分类失败」是两条不同文案，
    // 这里同样独立成码（502：上游没给出可用数据，同 `CollectSourceUnreachable`）。
    case CollectNoRemoteTypes = 'collect_no_remote_types';

    // 阶段 8「采集与数据交换」计划任务包 8C「对外供应 + 外部接收」新增：
    // `GET /api/provide/{vod|art|manga}` 站长在 `config.provide` 把某个
    // 内容类型的对外供应整体关闭（`enabled_<type>=false`）时的失败信封，
    // 同 `SearchDisabled` 的口径——功能被站长主动关闭，独立于通用
    // `Forbidden`（不是权限不足）。token 缺失/错误统一复用既有
    // `Unauthenticated`；`POST /api/ingest/*` 恒需鉴权，同样复用
    // `Unauthenticated`，不单独开码。
    case ProvideDisabled = 'provide_disabled';
    // 阶段 8「采集与数据交换」计划任务包 8D「自定义规则采集」新增：
    // `/admin/cj-nodes` CRUD 的规则校验、规则测试/三阶段抓取的出站失败。
    // 规则引擎只做字符串截取 + 正则（v11 取舍 9）：`*_html_rule` 每行
    // `pattern[|]replacement`，pattern 编译失败或探测串命中 pcre 回溯上限
    // 均判定非法。
    case CjRegexInvalid = 'cj_regex_invalid';
    // `program_config.map`/`convert` 引用了不在白名单内的目标字段或转换名
    // （白名单：trim/strip_tags/html_entity_decode/date）。
    case CjProgramConvertInvalid = 'cj_program_convert_invalid';
    // 规则测试（预览列表页/详情页抽取结果）请求目标站点失败：网络错误、
    // 出站被 SafeHttpClient 拦截、响应体超限——与 `collect_source_unreachable`
    // 同语义（502），CJ 独立一个错误码不复用，避免前端据错误码分支时把两个
    // 不同域的"资源站不可达"混在一起判断。
    case CjSourceUnreachable = 'cj_source_unreachable';

    // 阶段 8「采集与数据交换」计划任务包 8E「外部数据源与资源中心 + 定时
    // 调度」新增：`/admin/ext-providers` 保存 `type=scrape`/`type=federation`
    // 时返回本错误码（v11 取舍 11：首批只实现 `type=api`）。
    case ExtProviderTypeUnsupported = 'ext_provider_type_unsupported';
    // 阶段 9「互动与社交」任务包 9A「SSE 基础设施」新增：
    // `GET /api/sse/stream` 站长关闭 `config.sse.enabled` 时的失败信封，
    // 同 `SearchDisabled`/`ProvideDisabled` 口径——功能被站长主动关闭，
    // 独立于通用 `Forbidden`。
    case SseDisabled = 'sse_disabled';
    // 单节点并发 SSE 连接数达到 `config.sse.max_connections` 时，新连接
    // 被拒绝。503（服务端容量上限，temporary）而非 429（`TooManyRequests`
    // 语义是"同一身份短时间内请求过于频繁"，这里是"服务器当前连接槽位已满"，
    // 与请求方是谁、请求频率无关，换一个身份重试同样会被拒，用 503 更准确）。
    case SseConnectionLimitExceeded = 'sse_connection_limit_exceeded';

    // 阶段 9「互动与社交」计划任务包 9B「评论」新增。
    // 站长在 `config.comment.status` 关闭评论功能，同 `SearchDisabled`/
    // `ProvideDisabled` 口径——功能被站长主动关闭，独立于通用 `Forbidden`。
    case CommentDisabled = 'comment_disabled';
    // 回复（`pid>0`）引用的父评论不存在、不可见（`status!=1`）、不属于同一
    // `mid`+`rid`，或本身也是一条回复（本批只做两层，不允许对回复再回复）。
    case CommentParentInvalid = 'comment_parent_invalid';
    // 当前服务器小时数不在 `config.comment.updown_start`/`updown_end`
    // 开放区间内。
    case CommentVoteWindowClosed = 'comment_vote_window_closed';
    // `app\common\service\social\WordFilterService` 在 `strategy=reject`
    // 下命中敏感词，供 9B（评论）/9C（留言板）/9D（弹幕/聊天室）/9E（私信）
    // 共用同一个错误码。
    case WordFilterRejected = 'word_filter_rejected';

    // 阶段 9「互动与社交」计划任务包 9E「关注 + 私信 + 动态流」新增。
    // 站长在 `config.pm.enabled` 关闭私信功能，同 `CommentDisabled`/
    // `SearchDisabled` 口径——功能被站长主动关闭，独立于通用 `Forbidden`。
    case PmDisabled = 'pm_disabled';
    // 收件人已拉黑发信人（`user_block`），拒绝发送——防骚扰硬性要求。
    case PmBlocked = 'pm_blocked';
    // 收件人已关闭陌生人私信（`user.pm_allow_stranger=0`）且发信人与收件人
    // 之间不存在任何关注关系（互不关注），拒绝发送——防骚扰硬性要求。
    case PmStrangerBlocked = 'pm_stranger_blocked';
    // ：v10 私信要求互关（`common/model/UserPm.php` `Follow::isMutual()`，1004）；
    // `config.pm.allow_stranger=false`（出厂）时发信人与收件人未互相关注，拒绝发送。
    case PmMutualRequired = 'pm_mutual_required';
    // 阶段 9「互动与社交」计划任务包 9C「留言板 + 分享」新增：站长在
    // `config.gbook.status` 关闭留言板功能，同 `CommentDisabled` 口径——
    // 功能被站长主动关闭，独立于通用 `Forbidden`。游客留言姓名缺失/超长/
    // 含非法字符复用既有 `ValidationFailed`（同 `CommentService::create()`
    // 对 `guestName` 的既定处理，不单独开码）。
    case GbookDisabled = 'gbook_disabled';
    // 阶段 9「互动与社交」计划任务包 9D「弹幕 + 聊天室」新增。
    // 站长在 `config.danmaku.status` 关闭弹幕功能，同 `CommentDisabled` 口径。
    case DanmakuDisabled = 'danmaku_disabled';
    // 站长在 `config.chatroom.status` 关闭聊天室功能，同 `CommentDisabled` 口径。
    case ChatroomDisabled = 'chatroom_disabled';
    // 被后台禁言（`POST /admin/chatroom/mute`）的会员在禁言到期前尝试发送聊天
    // 消息。403（禁止这个动作，不是资源不存在，也不是通用权限不足）。
    case ChatroomMuted = 'chatroom_muted';

    // 阶段 10「通知体系」计划任务包 10A「站内通知 + 已读记录」新增。
    // 站长在 `config.notify.enabled` 关闭通知功能，同 `CommentDisabled` 口径——
    // 功能被站长主动关闭，独立于通用 `Forbidden`。
    case NotifyDisabled = 'notify_disabled';
    // `NotifyService::send()`/`broadcast()` 收到的 `type` 不在
    // `NotifyTypeRegistry` 显式注册表内（同「分类切片」`v11 取舍`思路：驱动/
    // 类型必须显式注册，不由调用方传入的任意字符串决定，防止配置或参数被
    // 污染后拼出未预期的通知类型）。不写表。
    case NotifyTypeInvalid = 'notify_type_invalid';
    // 阶段 11「会员变现」计划任务包 11A「积分体系与流水台账」新增。
    // `PointsBizTypeRegistry` 未登记的业务类型写入被拒（同阶段 10/16 的
    // 驱动注册表裁定：未注册值一律拒绝，不做动态拼接）。
    case PointsBizTypeInvalid = 'points_biz_type_invalid';
    // 条件更新 `UPDATE user SET points = points - ? WHERE id = ? AND
    // points >= ?` 影响行数为 0 且账号本身存在时判定为余额不足（区别于
    // 账号不存在的 `NotFound`）。422（这是"请求本身在当前状态下不可执行"，
    // 不是账号/权限问题）。
    case PointsInsufficientBalance = 'points_insufficient_balance';

    // 阶段 10「通知体系」计划任务包 10B「邮件通道」新增。
    // `config.mail.driver` 保存了 `MailDriverRegistry` 未登记的驱动代码
    // （同 `NotifyTypeInvalid` 思路：驱动必须显式注册，不由配置值拼类名）。
    case MailDriverInvalid = 'mail_driver_invalid';
    // `config.mail.host` 解析出的地址（或字面量 IP 本身）落在
    // `SsrfGuard` 判定的私网/回环/链路本地/保留地址范围内——无论是保存
    // 配置时，还是 `mail.send` 队列真正投递前的复检，命中一律拒绝。
    case MailHostBlocked = 'mail_host_blocked';
    // 邮箱验证码（注册/找回密码）校验：验证码不存在、已过期、已被使用，
    // 或本人错误尝试已达上限而被作废，或提交的验证码本身不匹配——均不
    // 细分具体原因，统一一个错误码，防止枚举出"到底差在哪一步"帮助
    // 攻击者暴力试错。
    case MailVerifyCodeInvalid = 'mail_verify_code_invalid';
    // 邮件退订令牌校验失败：签名不匹配（被篡改）、已过期、或格式不合法，
    // 统一一个错误码，同样不细分原因。
    case MailUnsubscribeTokenInvalid = 'mail_unsubscribe_token_invalid';
    // ：`config.mail.driver` 为空（未启用，v10 `email.type` 为空 →
    // `mac_send_mail()` 返回 9005 `email_not_config`）时发邮箱验证码。403，同
    // `*_disabled`「功能被站长主动关闭」口径。
    case MailNotConfigured = 'mail_not_configured';

    // 阶段 10「通知体系」计划任务包 10D「Web Push」独立审核 P0 返工新增：
    // `POST /api/push/subscribe` 落库前对 `endpoint` 做与 `WebPushSender`
    // 投递时同一套 SSRF 校验（`SafeHttpClient::validateForSend()`）——
    // 协议不在 http/https 白名单，或目标 IP 落在私网/回环/链路本地/保留
    // 地址范围内，一律拒绝写入。这是纵深防御的入口层：真正兜底的是
    // `PushJob` 对同一异常的 per-item 隔离处理，见该类文档「故障隔离」。
    case PushEndpointBlocked = 'push_endpoint_blocked';
    // ：推送总开关 `config.webpush.enabled` 关闭（或公钥未配，`PushReadiness`）时拒绝新订阅，照 v10 `push_subscribe`
    // 「推送功能未开启」。功能被站长主动关闭，同 `NotifyDisabled` 口径 403。
    case PushDisabled = 'push_disabled';
    // 阶段 10「通知体系」计划任务包 10C「短信通道」新增。
    // `config.sms.driver` 保存了 `SmsDriverRegistry` 未登记的驱动代码
    // （同 `MailDriverInvalid`/`NotifyTypeInvalid` 思路：驱动必须显式
    // 注册，不由配置值拼类名）。
    case SmsDriverInvalid = 'sms_driver_invalid';
    // 短信验证码（注册/绑定手机/找回密码）校验：验证码不存在、已过期、
    // 已被使用，或本人错误尝试已达上限而被作废，或提交的验证码本身不
    // 匹配——均不细分具体原因，统一一个错误码，同 `MailVerifyCodeInvalid`
    // 思路，防止枚举出"到底差在哪一步"帮助攻击者暴力试错。
    case SmsVerifyCodeInvalid = 'sms_verify_code_invalid';
    // ：`config.sms.driver` 为空（未启用，v10 出厂 `sms.type=''` →
    // `mac_send_sms()` 返回 9005 `sms_not_config`）时发短信验证码。403。
    case SmsNotConfigured = 'sms_not_configured';
    // 阶段 11「会员变现」计划任务包 11B「签到 + 任务 + 里程碑」新增。
    // `sign_log` 主键 `(user_id, sign_date)` 唯一约束冲突：当天已经签到过。
    case SignAlreadySigned = 'sign_already_signed';
    // 里程碑不存在或已停用（`sign_milestone.status=0`）。
    case SignMilestoneNotFound = 'sign_milestone_not_found';
    // 当前连续签到天数未达到里程碑要求的 `days`。
    case SignMilestoneNotEligible = 'sign_milestone_not_eligible';
    // 任务不存在或已停用（`task.status=0`）。
    case TaskNotFound = 'task_not_found';
    // 领取奖励时任务尚未达标（`task_log.status=0` 或本期尚无进度记录）。
    case TaskNotReady = 'task_not_ready';
    // 新增/修改任务时 `action` 与既有任务重复（`uk_action` 唯一索引冲突）。
    case TaskActionDuplicate = 'task_action_duplicate';
    // 阶段 11「会员变现」计划任务包 11C「储值订单 + 支付方式 + 卡密」新增。
    // `config.pay.driver` 是 `PaymentDriverRegistry` 未实现的值（含预留位
    // codepay/epay/jeepay/zhapay，以及理论上不可能出现的未注册值——enum
    // 校验已在 `ConfigService` 层挡掉纯粹拼字符串的情况）时，创建储值订单
    // 或收到该驱动的回调一律 422，不做动态类名拼接兜底。
    case PayDriverNotSupported = 'pay_driver_not_supported';
    // 支付回调验签失败（RSA2/MD5 签名与配置的密钥对不上）。422（回调请求
    // 本身格式正确，只是签名校验不通过，不是资源不存在也不是鉴权失败——
    // 回调入口本身不挂鉴权中间件）。
    case PaySignInvalid = 'pay_sign_invalid';
    // 验签通过，但 payload 里的业务状态字段（Alipay `trade_status`、Weixin
    // `return_code`+`result_code`）不是成功值——按验签失败同等对待：不
    // 入账、不改订单状态。独立于 `PaySignInvalid` 开一个错误码，便于排查
    // 时区分"签名本身就不对"和"签名合法但网关说这笔没成功"两种原因。
    case PayTradeNotSuccess = 'pay_trade_not_success';
    // 回调验签通过后，payload 内的金额与订单 `price` 不一致——即使签名
    // 合法也不能入账，独立于验签结果单独校验，防止网关侧错发/重放到
    // 不匹配的订单。
    case PayAmountMismatch = 'pay_amount_mismatch';
    // 阶段 19「支付驱动对齐 v10」计划任务包 19B 新增：创建储值订单时，
    // 驱动向支付网关下单失败——网关返回非成功状态码/业务错误、同步响应
    // 验签失败（支付宝 openapi 模式）、响应缺少下单必需的字段（如
    // `pay_url`/`code_url`/`qr_code`）等，一律归为这一类，不区分具体
    // 网关的失败细节（避免把各网关差异巨大的错误文案直接透给会员）。
    // 与 `PaySignInvalid`/`PayTradeNotSuccess` 是两个不同阶段：那两个
    // 发生在"收到网关回调"时，这个发生在"向网关发起下单请求"时。
    case PayGatewayError = 'pay_gateway_error';
    // 卡号不存在或口令不匹配，两种情况合并成同一个错误码（不单独区分
    // "卡号不存在"，同登录失败不区分"账号不存在"/"密码错误"的既定安全
    // 口径，防止枚举探测卡号）。
    case CardInvalid = 'card_invalid';
    // 卡密已被使用（含并发核销时条件更新 `WHERE no=? AND use_status=0`
    // 影响 0 行的情形）。
    case CardAlreadyUsed = 'card_already_used';
    // 会员组升级：`duration` 不是 day/week/month/year 之一，或目标组不存在/
    // 已停用/不是付费组（`id<=2`），或该档时长未定价（`points_<duration>`
    // 与促销价均为 0，说明该组不支持这个时长的升级）。
    case GroupUpgradeInvalid = 'group_upgrade_invalid';
    // 阶段 11「会员变现」计划任务包 11D「优惠券 + 秒杀」新增。优惠券
    // 定义不存在（领取/后台读取），或前台下单时携带的 `coupon_id`
    // 当前会员从未领取过（`coupon_user` 无对应行）——两种情形合并成同一
    // 个 404，不区分"券本身不存在"与"你没领过这张券"，避免枚举探测
    // 券 id。
    case CouponNotFound = 'coupon_not_found';
    // 领取时优惠券不可领：已停用（`coupon.status=0`）、当前时间不在
    // `[start_at, end_at]` 窗口内，或发行量已满（`total>0 且 received>=
    // total`，条件更新 `WHERE id=? AND (total=0 OR received<total)`
    // 影响 0 行）。
    case CouponNotAvailable = 'coupon_not_available';
    // 领取时当前会员已达 `per_user` 限领张数——`coupon_user` 的三列
    // 唯一键 `uk_coupon_user(coupon_id,user_id,seq)` 把"每人最多领
    // `per_user` 张"钉死在库层（`seq` 从 1 起按占用顺序分配），应用层
    // 的计数校验只是提前给出明确错误码，`per_user` 个 `seq` 槽位全部
    // 冲突时同样映射到本错误码（见独立审核第一轮返工裁定、v11 取舍 8）。
    case CouponLimitExceeded = 'coupon_limit_exceeded';
    // 下单时使用的优惠券已被使用过（`coupon_user.status<>0`），含并发
    // 下条件更新 `WHERE id=? AND status=0` 影响 0 行的情形（同一张券
    // 只可能被核销成功一次）。
    case CouponAlreadyUsed = 'coupon_already_used';
    // 下单时使用的优惠券不适用于本次下单：`scene` 与订单类型不匹配、
    // `target`（如限定支付方式）不包含本次选择的驱动，或订单金额低于
    // `min_price`。
    case CouponNotApplicable = 'coupon_not_applicable';
    // 秒杀活动不存在（购买/后台读取）。
    case SeckillNotFound = 'seckill_not_found';
    // 秒杀活动已停用（`seckill.status=0`）或当前时间不在
    // `[start_at, end_at]` 窗口内。
    case SeckillNotActive = 'seckill_not_active';
    // 秒杀库存已售罄：条件更新 `UPDATE seckill SET sold=sold+1 WHERE
    // id=? AND sold<total` 影响 0 行（本任务包最高风险验收项：并发下
    // 只允许恰好 `total` 个请求成功，`sold` 绝不超过 `total`）。
    case SeckillSoldOut = 'seckill_sold_out';
    // 当前会员已达 `per_user` 限购数——`seckill_user` 的三列唯一键
    // `uk_seckill_user(seckill_id,user_id,seq)` 把"每人最多参与
    // `per_user` 次"钉死在库层（`seq` 从 1 起按占用顺序分配，同
    // `CouponLimitExceeded` 的兜底设计），`per_user` 个 `seq` 槽位全部
    // 冲突时同样映射到本错误码。
    case SeckillLimitExceeded = 'seckill_limit_exceeded';

    // 阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」新增。
    // 商品不存在或已下架（`MallOrderService::redeem()` 合并两种情形，
    // 前台商品列表本就只展示上架商品，不需要单独区分）。
    case MallGoodsUnavailable = 'mall_goods_unavailable';
    // 库存不足：条件更新 `WHERE id=? AND stock>=quantity` 影响 0 行
    // （含并发下多个请求同时兑换最后一件库存的情形）。
    case MallStockInsufficient = 'mall_stock_insufficient';
    // 阶段 19W「后台运营补齐（二）」计划新增。`type=card` 商品
    // `ext.card_mode=assign` 时找不到符合条件（未售出未使用，`0`=不限
    // 档位则不筛 `points`）的既有卡，或并发下刚好被抢走（条件更新影响
    // 0 行）。从 `redeem()` 的事务内部抛出，扣分与下单一并回滚。
    case MallCardStockEmpty = 'mall_card_stock_empty';
    // `config.cash.cash_status` 关闭时拒绝提现申请。
    case CashDisabled = 'cash_disabled';
    // 申请提现的积分数低于 `config.cash.cash_min`。
    case CashAmountBelowMin = 'cash_amount_below_min';
    // 提现单当前状态不是"待审核"（`status=0`）：已经被审核过（通过或
    // 驳回），或条件更新 `WHERE id=? AND status=0` 影响 0 行（含并发下
    // 同一笔提现被审两次的情形，只有一个请求能把 0 行改成受影响 1 行）。
    case CashNotPending = 'cash_not_pending';

    // 阶段 12「后台管理全集」计划任务包 12F「定时任务管理」：同一 key 已有
    // 未超时的 running 记录时再次触发（`schedule_lock` 条件更新/`SELECT
    // ... FOR UPDATE` 判定命中，含并发下多个触发请求只有一个能拿到锁的
    // 情形）。
    case ScheduleAlreadyRunning = 'schedule_already_running';
    // ：`PUT /admin/schedules/{key}/enabled` 的任务登记时没有声明可停用，状态不变。
    case ScheduleNotToggleable = 'schedule_not_toggleable';
    // ：可停用任务处于停用状态时 `POST /admin/schedules/{key}/run` 被拒（照 v10，停用的任务连手动立即执行也不跑）。
    case ScheduleDisabled = 'schedule_disabled';
    // 阶段 12「后台管理全集」计划任务包 12A「管理员账号」新增（v11 取舍 8）。
    // `admin.status=1` 且 `auth` 含 `*` 的账号（可登录超管）数量降到 0 的
    // 操作一律拒绝：`DELETE /admin/admins/{id}` 删除、
    // `PUT /admin/admins/{id}/status` 禁用（`status=0`）命中即返回本错误码，
    // 服务层判定，不在控制器。422（这是"当前状态下不可执行"，不是权限问题）。
    case AdminLastSuperAdminProtected = 'admin_last_super_admin_protected';
    // `PUT /admin/admins/{id}` 请求体含 `auth` 键且 `{id}` 等于当前登录管理员
    // 自身时一律拒绝，不比较新旧值是否相同——防止任何持有 `admin.update`
    // 权限点（不要求是超管）的账号借这个端点自我提权成超管。别的管理员的
    // `auth` 不受此限（只能由别的管理员改）。403（这是"不允许执行这个动作"，
    // 不是资源不存在，也不是通用权限点不足）。
    case AdminSelfAuthForbidden = 'admin_self_auth_forbidden';
    // ：`DELETE /admin/admins/{id}` 的 `{id}` 是当前登录管理员自己（照 v10 `Admin.php:100-120` 的
    // `del_cur_err`）。422。
    case AdminDeleteSelfForbidden = 'admin_delete_self_forbidden';
    // 协调者返工裁定新增：`POST /admin/admins` 新建、`PUT /admin/admins/{id}`
    // 改 auth，被授予的权限集合必须是操作者自身权限集合的子集——操作者
    // `auth` 含 `*` 视为全集，可授任意权限；否则不能授出自己没有的权限点，
    // 尤其不能授出 `*`。堵住"持有 admin.update 的账号新建一个 auth:["*"]
    // 的超管再登录它"这条完整提权链（禁止改自己的 auth 只挡了其中一条路）。
    // 403（不允许执行这个动作，不是权限点缺失，也不是资源问题）。
    case AdminAuthGrantExceedsSelf = 'admin_auth_grant_exceeds_self';
    // ：改资料、改状态、改口令、删除另一个管理员时，目标的 `auth` 必须是操作者 `auth` 的子集（操作者含 `*`
    // 视为全集）。堵住「持有 admin.update 的子管理员改掉超管口令再登录它」这条提权链。403，同上一条。
    case AdminTargetExceedsSelf = 'admin_target_exceeds_self';
    // 阶段 12「后台管理全集」计划任务包 12D「数据库管理」新增。
    // `POST /admin/database/maintain`：`action` 不在 `optimize|repair|analyze`
    // 白名单内，或 `table` 未命中 `information_schema` 现查到的本库实际表清单
    // （v11 取舍 1：不接受请求里的任意字符串拼进 SQL）。
    case DbMaintainTargetInvalid = 'db_maintain_target_invalid';
    // 还原是破坏性操作，请求体携带的目标备份校验和与服务端记录的不一致
    // （v11 取舍 4：二次确认）。
    case DbRestoreChecksumMismatch = 'db_restore_checksum_mismatch';
    // 备份/还原任务当前状态不允许该操作：还原一个尚未 `done` 的备份、
    // 删除一个正在 `running` 的备份任务等。
    case DbBackupNotReady = 'db_backup_not_ready';
    // （对齐总表 P2-10）：`config.monitor.webhook_url` 命中 SSRF 静态判定（非 http(s) 协议、字面量私网 / 回环 / 链路本地 /
    // 保留地址），保存配置时即拒绝；422。
    case AlertWebhookUrlBlocked = 'alert_webhook_url_blocked';
    // ：`config.monitor.heartbeat_url`（外部心跳地址）命中同一套 SSRF 静态判定，保存配置时即拒绝；422。
    case MonitorHeartbeatUrlBlocked = 'monitor_heartbeat_url_blocked';
    // （对齐总表 D-3，作者裁定 14）：后台「执行 SQL 语句」入口 `POST /admin/database/sql`。
    // 二次密码确认失败（422，与 `old_password_incorrect` 分开：文案是「旧密码」，不适用）。
    case DbSqlPasswordIncorrect = 'db_sql_password_incorrect';
    // 语句命中 v10 危险关键字黑名单（`into dumpfile`/`into outfile`/`char(`/`load_file`，规范化后匹配）。
    case DbSqlForbiddenKeyword = 'db_sql_forbidden_keyword';
    // 语句交给 MySQL 执行后报错（`message` 为截断后的 MySQL 错误摘要）。
    case DbSqlExecutionFailed = 'db_sql_execution_failed';
    // （v10 `admin/controller/Index.php:211 unlocked`）：后台锁屏解锁，校验当前管理员密码失败（422）。与
    // `old_password_incorrect`（文案是「原密码」）、`db_sql_password_incorrect`（文案是「执行 SQL」）分开，前端据码分支。
    case AdminUnlockPasswordIncorrect = 'admin_unlock_password_incorrect';
    // 阶段 12「后台管理全集」计划任务包 12G「模板与页面配置」新增。
    // `PUT /admin/config/template` 写入的 `active` 格式合法
    // （`^[A-Za-z0-9_-]{1,60}$`，不合法复用通用 `ValidationFailed`）但不在
    // `TemplateListService` 当前扫描到的可用模板清单内——同
    // `MailDriverInvalid`/`SmsDriverInvalid` 思路，引用的值必须先存在于
    // 一份显式清单里，不接受任意字符串直接落库。422（这是"引用的值当前
    // 不存在"，不是权限或资源路径问题）。
    case TemplateInvalid = 'template_invalid';
    // 阶段 12「后台管理全集」计划任务包 12E「批量数据操作」新增。
    // `POST /admin/data-replace(/preview)`、`POST /admin/batch-player(/preview)`：
    // `table`/`field` 不在 `app\common\service\data\DataFieldWhitelist` 登记的
    // 白名单内（v11 取舍 5：不接受请求里任意的 `table.column`）。422。
    case DataReplaceTargetInvalid = 'data_replace_target_invalid';
    // 已不再抛出： 起照 v10 取消批量替换的命中行数上限（原 10000）。保留取值，旧客户端仍能识别。422。
    case DataReplaceTooMany = 'data_replace_too_many';
    // 提交执行时按预览的相同条件重新计算指纹（覆盖匹配到的行的 id + 当前
    // 字段内容），与请求携带的指纹不一致——预览之后、提交之前数据已经被
    // 改动（v11 取舍 5 的可验证判据）。409（资源状态冲突，不是入参格式
    // 问题，也不是"当前状态不允许此操作"那种 422 语义）。
    case DataReplaceFingerprintStale = 'data_replace_fingerprint_stale';

    // 阶段 13「系统设置与外部整合」计划任务包 13A「通用上传与附件台账」
    // 新增（v11 取舍 1-5）。
    // `POST /admin/uploads` 的 `type` 不在 `image`/`video_cover`/
    // `subtitle`/`attachment` 四种之内。
    case UploadTypeInvalid = 'upload_type_invalid';
    // 上传文件名的扩展名不在该类型当前生效的白名单内（含 `svg`——
    // 白名单上限清单本身不含它，见 `ConfigService::UPLOAD_IMAGE_EXT_CEILING`
    // 类文档，取舍 3：不提供开关）。
    case UploadExtForbidden = 'upload_ext_forbidden';
    // 取舍 3：`finfo` 嗅探到的真实 MIME 类型与扩展名所属类别不一致
    // （如 `.jpg` 实际是纯文本/脚本），或真实格式本身合法但不在该类型
    // 白名单内。 起不再兼作「图片重编码失败」（改走
    // `upload_image_recode_failed`）与「动图 WebP 不支持/超限」。
    case UploadMimeMismatch = 'upload_mime_mismatch';
    // ：finfo 认定是受支持的图片格式，但 GD 解码/重编码失败
    // （文件损坏等）。独立于 `upload_mime_mismatch`——那一个只表示「真实
    // MIME 与扩展名/白名单类别不符」。
    case UploadImageRecodeFailed = 'upload_image_recode_failed';
    // 文件大小超过该类型当前生效的上限（`config.upload.*_max_size`）。
    case UploadTooLarge = 'upload_too_large';
    // ：GIF 动图超过重编码上限（`ImageRecoder::GIF_MAX_FRAMES`/`GIF_MAX_CANVAS_PIXELS`/
    // `GIF_MAX_TOTAL_PIXELS`），此前是 500 `internal_error`。与 `upload_too_large` 分开：文件体积可能很小，
    // 超的是帧数或画布面积，复用会误导。
    case UploadGifTooComplex = 'upload_gif_too_complex';
    // ：动图 GIF 结构非法/损坏（截断、块越界、帧越画布等）。
    // 与 `upload_gif_too_complex`（帧数/画布上限）分开。
    case UploadGifAnimationInvalid = 'upload_gif_animation_invalid';
    // ：动图 WebP 结构非法/损坏（RIFF 大小不符、chunk 越界、
    // 截断、缺 ANIM、无帧、帧越画布、帧内子 chunk 非法）。独立错误码。
    case UploadWebpAnimationInvalid = 'upload_webp_animation_invalid';
    // ：动图 WebP 帧数/画布/总像素超过与 GIF 同量级的上限
    // （`AnimatedWebpSanitizer::MAX_*`）。
    case UploadWebpTooComplex = 'upload_webp_too_complex';
    // 取舍 2：`POST /admin/uploads/presign` 在 `config.upload.presign_enabled`
    // 为 `false`（默认）时被调用——预签名直传是显式开启的可选项，不是
    // 权限点问题，但语义上是"当前不允许执行这个动作"，同 `search_disabled`
    // 等既有"功能总开关关闭"类错误码一致定为 403。
    case UploadPresignDisabled = 'upload_presign_disabled';
    // `GET/DELETE /admin/annexes/{id}` 目标 id 不存在。
    case AnnexNotFound = 'annex_not_found';
    // 取舍 5：`DELETE /admin/annexes/{id}` 目标行 `mid`/`rid` 均非空
    // （已被业务侧引用）——孤儿清理走 `annex:prune` 命令，手动删除端点
    // 不允许删掉仍被引用的附件（同"删除仍被引用的标签/扩展分类"
    // 既有口径，见 `tag_in_use`/`class_in_use`）。
    case AnnexInUse = 'annex_in_use';

    // 阶段 13「系统设置与外部整合」计划任务包 13D「社交登录」新增。
    // `GET /api/oauth/{provider}/authorize`、`GET /api/oauth/{provider}/callback`、
    // `POST /api/user/oauth-bindings` 三个入口，`provider` 不在
    // `OAuthProviderRegistry::IMPLEMENTED` 登记表内（首批只实现
    // `github`/`gitee`，其余留注册位不实现），同 8E `ext_provider_type_unsupported`
    // 口径：两个只读入口（authorize/callback）与写入口（bindings）一律拒绝，
    // 不留半扇门。422（引用的值当前不支持，不是权限或资源路径问题）。
    case OauthProviderUnsupported = 'oauth_provider_unsupported';
    // 回调 `state` 伪造/过期/重放（一次性消费后再次使用）一律归一，不区分
    // 原因（避免向攻击者泄露"是过期还是伪造"这类可用于探测的信息）。422。
    case OauthStateInvalid = 'oauth_state_invalid';
    // `state` 校验通过后，用授权码向第三方换取 token/拉取用户画像失败——
    // 授权码无效/已过期、出站请求被 `SafeHttpClient` 拦截、网络错误、
    // 第三方响应无法解析出必需字段，均归一为本错误码，不向调用方泄露更
    // 细的网关侧诊断信息（同 `oauth_state_invalid` 的归一化考虑）。422。
    case OauthExchangeFailed = 'oauth_exchange_failed';
    // v11 取舍 7：第三方身份未绑定、且其 email 命中本站已有账号时，
    // 回调**不得**自动登录/合并进那个既有账号——返回本错误码，引导前端走
    // 「登录后在设置里显式绑定」，不下发任何 token。409（这个第三方身份
    // 与一个已存在的账号冲突，需要额外的显式动作才能继续，不是入参错误）。
    case OauthBindRequired = 'oauth_bind_required';
    // `POST /api/user/oauth-bindings` 绑定时，目标 (provider, openid) 已经
    // 绑定在别的账号（或并发下被别的请求抢先绑定）——`user_oauth` 表
    // `uk_provider_openid` 唯一索引兜底，服务层同样判定。409（资源冲突）。
    case OauthBindingDuplicate = 'oauth_binding_duplicate';
    // `DELETE /api/user/oauth-bindings/{id}`：解绑后该账号将没有任何可用
    // 登录方式（`user.password` 为空且这是最后一条 `user_oauth` 绑定）——
    // 同「最后一个超管不可删」的道理（`AdminManageService`），并发下用
    // 「锁住该会员当前全部绑定行再判定」防止两个并发解绑请求把最后两条
    // 绑定同时清空。422（当前状态下不可执行，不是权限问题）。
    case OauthLastBindingProtected = 'oauth_last_binding_protected';
    // 阶段 13「系统设置与外部整合」计划任务包 13B「编辑器集成」新增。
    // `POST /admin/uploads/fetch-remote`：抓取编辑器粘贴的远程图片时，
    // 复用的 `SafeHttpClient` 判定目标 URL 协议不在 http/https 白名单，
    // 或目标 IP（含 DNS 解析结果、重定向逐跳复检的目标）落在私网/回环/
    // 链路本地/保留地址范围内（`BlockedUrlException`）。与 `UploadTooLarge`/
    // `UploadMimeMismatch` 复用既有码不同——这条是"目标地址本身不被允许"，
    // 现有上传错误码语义都假定"文件已经在手"，没有一个能表达这一步。
    case UploadRemoteBlocked = 'upload_remote_blocked';
    // 复用的 `SafeHttpClient` 请求确实发出但没能拿到可用响应
    // （`NetworkException`：超时、DNS 解析失败、连接失败、远程 4xx/5xx、
    // 重定向次数超限），具体原因分类不在响应体里细分暴露（避免把内部
    // 网络诊断信息回显给前端），只统一映射成这一个码。
    case UploadRemoteFetchFailed = 'upload_remote_fetch_failed';
    // 阶段 14「SEO、静态化、多域名」计划任务包 14A「多域名绑定」新增
    // （新表 `domain`，无新 config scope）。
    // `POST /admin/domains`、`PUT /admin/domains/:id` 提交的 `domain`
    // 归一化后与库里已有行重复，`uk_domain` 唯一索引兜底捕获后转这个
    // 语义化错误码（同 `class_name_duplicate`/`oauth_binding_duplicate`
    // 既定写法），不是裸 500、也不是裸 DuplicateException。
    case DomainDuplicate = 'domain_duplicate';
    // `bind_type=type/topic` 时提交的 `bind_id` 在对应的 `type`/`topic`
    // 表里查不到——`domain.bind_id` 不建外键（同全仓库既有风格），由
    // `DomainService` 显式查存在性校验替代数据库约束。
    case DomainBindTargetNotFound = 'domain_bind_target_not_found';

    // 阶段 15「API 平台」计划任务包 15B「签名鉴权中间件」新增（v11 取舍 1）。
    // `OpenApiAuthMiddleware` 按失败原因分别返回，不合并成一个通用码——
    // 计划明确要求「失败按原因分别返回」，五种原因对第三方客户端的排障
    // 含义完全不同（要不要重新计算签名／要不要校准本地时钟／要不要换一个
    // 新 nonce／要不要联系站长启用应用／要不要申请对应 scope），合并会让
    // 客户端无法区分"我该做什么"。
    // `X-App-Key`/`X-Timestamp`/`X-Nonce`/`X-Signature` 四个请求头缺失
    // 或格式不可用、`X-App-Key` 查不到匹配的应用（未登记的 app_key 与
    // "查到了但签名算错"归同一个码，不泄露 app_key 是否存在）、或重新
    // 计算的签名与 `X-Signature` 不一致。401。
    case OpenAppSignatureInvalid = 'open_app_signature_invalid';
    // `X-Timestamp` 不是合法数字，或与服务端当前时间（`Clock::now()`）的
    // 绝对偏差超过 5 分钟（双向：客户端时钟偏快/偏慢对称容忍，见
    // `docs/contracts/open-api.md`「时间窗与 nonce」一节的方向性说明）。
    // 401。
    case OpenAppTimestampExpired = 'open_app_timestamp_expired';
    // 同一 `app_key` 下的 `X-Nonce` 在有效期（与时间戳窗口相同的 5 分钟）
    // 内被消费过第二次——`OpenApiNonceGuard::consume()` 的 Valkey
    // `SET NX EX` 原子占用失败。401。
    case OpenAppNonceReplayed = 'open_app_nonce_replayed';
    // 签名/时间戳/nonce 均通过，但该应用当前 `status=0`（禁用），走
    // `OpenAppService::getEffective()` 的精确失效缓存读取（取舍 7：
    // 禁用后下一次请求立即生效，不等 TTL）。403。
    case OpenAppDisabled = 'open_app_disabled';
    // 应用未被授予该端点要求的 scope（`OpenAppScope`，取舍 6）。403。
    case OpenAppScopeDenied = 'open_app_scope_denied';
    // 阶段 15「API 平台」计划任务包 15C「配额与限流」新增（v11 取舍 3）。
    // 应用当日调用次数超过 `open_app.daily_quota`（`0`＝不限，不会触发本
    // 错误码）。与超限流复用的既有 `too_many_requests` 是两个不同的错误码
    // ——限流是短期窗口防护，配额是按天的业务用量上限，第三方需要能区分
    // 两者以决定重试策略（限流几秒/几十秒后重试通常有效，配额耗尽要等到
    // 次日 00:00 Asia/Shanghai 才会重置）。429（与 `too_many_requests` 同一
    // HTTP 状态码，`error` 字段不同）。
    case OpenAppQuotaExceeded = 'open_app_quota_exceeded';

    // 阶段 16「AI 与数据分析」计划任务包 16C「AI 基础设施」新增（v11
    // 取舍 3）。`config.ai.driver` 不在 `AiDriverRegistry` 登记集合内——
    // 同 `MailDriverInvalid`/`SmsDriverInvalid` 思路，驱动必须显式登记，
    // 不由配置值拼类名。422。
    case AiDriverInvalid = 'ai_driver_invalid';
    // v11 取舍 4：`config.ai.endpoint` 命中 SSRF 静态判定（字面量私网/
    // 回环/链路本地/保留地址，或协议不在 http/https 白名单）——同
    // `MailHostBlocked` 思路，独立错误码而不是复用通用
    // `validation_failed`，让调用方能明确区分"这是安全拦截"而不是"格式
    // 不合法"。422。
    case AiEndpointBlocked = 'ai_endpoint_blocked';
    // v11 取舍 2：AI 调用当日次数已达 `config.ai.daily_call_limit`
    // （不支持 0＝不限，见 `AiBudgetGuard` 类文档），`AiJobService::enqueue()`
    // 直接拒绝入队。与超限流复用的既有 `too_many_requests`、与
    // `OpenAppQuotaExceeded` 均是两个不同维度的配额，各自独立计数。429。
    case AiDailyQuotaExceeded = 'ai_daily_quota_exceeded';
    // ：会员当日 AI 用量已用完（`config.ai.member_quota_*`，`AiMemberQuotaService`）。与站点级
    // `AiDailyQuotaExceeded` 是两个维度，任一触发即拒。429。
    case AiMemberQuotaExceeded = 'ai_member_quota_exceeded';
    // ：会员文生图未开启（`config.ai.member_image_enabled`）。403。
    case AiMemberImageDisabled = 'ai_member_image_disabled';
    // ：该会员进行中的出图任务数已达 `config.ai.member_image_concurrency`。429。
    case AiMemberImageBusy = 'ai_member_image_busy';
    // ：语音转写未配置（`config.ai.asr_endpoint`/`asr_secret` 任一为空）。503。
    case AiAsrUnavailable = 'ai_asr_unavailable';
    // ：语音转写服务返回错误或响应无法识别。502。
    case AiAsrFailed = 'ai_asr_failed';
    // ：该会员同时在途的语音转写数已达 `config.ai.asr_concurrency`（`MemberAsrConcurrencyGate`）。429。
    case AiAsrBusy = 'ai_asr_busy';
    // ：AI 片单生成未开启（`config.ai.playlist_enabled`）。403。
    case AiPlaylistDisabled = 'ai_playlist_disabled';
    // ：该会员进行中的片单生成数已达 `config.ai.playlist_concurrency`。429。
    case AiPlaylistBusy = 'ai_playlist_busy';
    // ：生成用的模型未配置（`ai_search` 的 OpenAI 兼容凭据；图片模式另需 `config.ai.playlist_vision_model`）。503。
    case AiPlaylistUnavailable = 'ai_playlist_unavailable';
    // ：片单生成已结束（成功/失败/已取消），不能再取消。409。
    case AiPlaylistNotCancelable = 'ai_playlist_not_cancelable';
    /**
     * 会员 AI 写接口（生图/语音转写/AI 片单）被按会员或按 IP 的频率限制拦下。429，
     * `Retry-After` 为两个滑动窗口里更长的剩余秒数。Valkey 不可用时按 `ai_chat_circuit_open`（503）拒绝。
     */
    case AiRateLimited          = 'ai_rate_limited';
    case AiSeoDisabled          = 'ai_seo_disabled';
    case AiCoverDisabled        = 'ai_cover_disabled';
    case AiCoverKeyMissing      = 'ai_cover_key_missing';
    case AiCoverOriginalMissing = 'ai_cover_original_missing';
    case AiCoverRateLimited     = 'ai_cover_rate_limited';
    case AiCoverResponseInvalid = 'ai_cover_response_invalid';

    // （TPL-6，v10 `ThemeDesign::gen_image`）：AI 生成 Logo/头像的图像凭据解析失败。
    // `theme_ai_image_disabled`：`ai_cover` 未启用（或无密钥）且 `theme_ai.enabled=false`
    // （v10 `gen_disabled`），同 `AiCoverDisabled` 的「功能被站长关闭」口径，403；
    // `theme_ai_image_key_missing`：解析不出图像端点或密钥（v10 `gen_no_key`），422。
    case ThemeAiImageDisabled   = 'theme_ai_image_disabled';
    case ThemeAiImageKeyMissing = 'theme_ai_image_key_missing';

    // 19J-2 内容翻译代理：翻译服务商调用失败（超时、5xx、4xx、
    // 响应不是合法 JSON、响应缺少译文、目标地址命中 SSRF 校验，或译文为空）
    // 统一收敛成这一个码，消息不含密钥与端点。对应 v10 `content_lang_translate_err`
    // （「没有已安装的翻译插件，或翻译调用失败」）。网关从上游拿不到可用响应，502。
    case ContentTranslateFailed = 'content_translate_failed';

    // 阶段 16「AI 与数据分析」计划任务包 16D「AI 标注与 SEO 建议」新增
    // （v11 取舍 1）。
    // `config.ai_content.enabled` 关闭时拒绝批量入队，同 `SearchDisabled`/
    // `CommentDisabled` 等既定"功能开关"口径——功能被站长主动关闭，独立于
    // 通用 `Forbidden`。403。
    case AiContentDisabled = 'ai_content_disabled';
    // 采纳/驳回/批量采纳的目标建议当前不是 `pending`（待确认）——已经被
    // 处理过（含并发下条件更新 `WHERE id=? AND status=0` 影响 0 行的
    // 情形），同 `CashNotPending`/`CollectRunNotCancellable` 一类"当前
    // 状态下不可执行"口径。422。
    case AiSuggestionNotPending = 'ai_suggestion_not_pending';
    // 采纳时 AI 尚未产出结果（`ai_task` 仍是 queued/processing）或已经
    // 产出结果但调用失败（`generation_error` 非空）——两种情形均"当前
    // 没有可采纳的建议值"，合并成同一个错误码，不细分原因（`GET
    // /admin/ai/suggestions*` 的 `generation_error` 字段已经能看到具体
    // 失败原因，不需要在这个错误码上再区分）。422。
    case AiSuggestionNotReady = 'ai_suggestion_not_ready';
    // 采纳/撤销时校验"原值快照 == 当前值"不通过：内容在建议生成后（采纳
    // 场景）或在采纳后（撤销场景）被别人改动过，盲目采纳/撤销会覆盖那次
    // 改动。409（与 `data_replace_fingerprint_stale`/
    // `oauth_binding_duplicate` 同属"当前状态与请求假设的前提不一致"这一
    // 类语义，不是资源不存在也不是校验失败）。
    case AiSuggestionValueStale = 'ai_suggestion_value_stale';
    // 撤销的目标建议当前不是 `accepted`（已采纳）——同
    // `AiSuggestionNotPending` 思路，独立开一个错误码是因为"该被撤销的
    // 前置状态"与"该被采纳/驳回的前置状态"是两个不同的状态集合，复用
    // 同一个错误码会让调用方无法区分自己到底传错了什么状态的 id。422。
    case AiSuggestionNotAccepted = 'ai_suggestion_not_accepted';
    // 撤销窗口（`config.ai_content.revoke_window_minutes`）已过期。422
    // （这是"当前状态下不可执行"，不是权限问题，同 `CommentVoteWindowClosed`
    // 思路）。
    case AiSuggestionRevokeWindowClosed = 'ai_suggestion_revoke_window_closed';
    // `POST /admin/ai/suggestions/batch-accept` 的二次确认令牌
    // （`confirm_token`，逐条随 `GET /admin/ai/suggestions` 列表下发，
    // 编码该建议当时的 `status`/`original_value`/`suggested_value`）
    // 与服务端重新计算的结果不一致——批次中任意一条已经被处理过、或
    // AI 建议值刚从 `ai_task` 回填导致状态变化，均会让令牌失配。同
    // `data_replace_fingerprint_stale` 思路，409，且整批拒绝、不做任何
    // 修改（同"全有或全无"的确认闸门语义），要求调用方重新拉取列表、
    // 重新确认后再提交。
    case AiSuggestionBatchConfirmStale = 'ai_suggestion_batch_confirm_stale';
    // ：`POST /admin/ai/suggestions/{id}/regenerate` 只处理生成失败
    // （`generation_error` 非空）的待确认建议，生成中或已出结果的不重新生成
    // （v10 只在 status=3 的行上给「重新生成」）。422。
    case AiSuggestionNotFailed = 'ai_suggestion_not_failed';

    // 阶段 17「监控与安全」计划任务包 17D「异常访问与封禁」新增。
    /**
     * 请求来源 IP 命中当前生效的 `ip_block` 记录，且本次请求是写入类
     * 方法（POST/PUT/PATCH/DELETE）——取舍 5「自动封禁默认只对写入类
     * 端点生效」，读取类请求即便来自被封禁 IP 也不会命中本错误码
     * （见 `app\common\middleware\IpAccessGuard` 类文档）。
     */
    case IpBlocked = 'ip_blocked';
    /**
     * `POST /admin/ip-blocks` 尝试封禁的 IP/网段命中 `config.security.
     * anomaly_ip_whitelist`——取舍 5「白名单内地址永不被自动封禁」在本
     * 仓库的实现里同时约束手动封禁（见 `IpBlockService::create()`
     * 类文档"取舍 5 的更强解读"一节），拒绝而不是静默忽略，避免站长
     * 以为已经封禁成功。
     */
    case IpWhitelisted = 'ip_whitelisted';
    // ：手动封禁的目标等于或包含操作者自身 IP（v10 `IpBanRepository::isProtected()`
    // `ban_reject_self`——封了自己就进不了站点）。422。
    case IpBlockSelf = 'ip_block_self';
    // ：手动封禁的目标等于或包含 `site.url` 的 host 解析出的 IP（v10 `ban_reject_site`）。422。
    case IpBlockSite = 'ip_block_site';

    // 阶段 18「插件体系」计划任务包 18A「插件运行时」新增（取舍 1/2）。
    /**
     * `POST /admin/plugins/:slug/install` 时插件声明的 `hooks()` 里含有
     * 不在 `PluginRegistry::hookPoints()` 白名单内的钩子名——校验发生在
     * 任何 `plugin` 表写入之前，未知钩子名一律拒绝，不写库（验收标准 6）。
     */
    case PluginUnknownHook = 'plugin_unknown_hook';
    /**
     * 对一个当前状态已经是"已安装"或"已启用"的插件再次调用
     * `POST /admin/plugins/:slug/install`。
     */
    case PluginAlreadyInstalled = 'plugin_already_installed';
    /**
     * 对一个当前状态是"未安装"（或从未安装过）的插件调用
     * `uninstall`/`enable`/配置读写等要求"已安装"的动作。
     */
    case PluginNotInstalled = 'plugin_not_installed';
    /**
     * 对一个当前状态不是"已启用"的插件调用
     * `POST /admin/plugins/:slug/disable`。
     */
    case PluginNotEnabled   = 'plugin_not_enabled';
    case PluginSlugConflict = 'plugin_slug_conflict';
    /** ：启用插件时其声明的前台路由不合法（方法、路径形状、handler、域名形状）。422。 */
    case PluginRouteInvalid = 'plugin_route_invalid';
    /** ：启用插件时其前台路由与核心地址冲突或与其它已启用插件重复；message 列出冲突项。422。 */
    case PluginRouteConflict      = 'plugin_route_conflict';
    case PluginInstallBusy        = 'plugin_install_busy';
    case PluginPackageUnavailable = 'plugin_package_unavailable';
    case PluginManifestMismatch   = 'plugin_manifest_mismatch';
    /** （PLG-5）：版本切换的目标版本不在对象存储保留的历史里（manifest 不存在，含已被回收）。 */
    case PluginVersionNotFound = 'plugin_version_not_found';
    /** （PLG-5）：版本切换的目标版本就是当前运行的版本。 */
    case PluginVersionAlreadyCurrent = 'plugin_version_already_current';
    /** ：AI 短视频插件的业务失败（v10 `addons/mpt` 接口返回 code=0 的情形），`message` 是脱敏后的具体原因。 */
    case AivideoFailed                       = 'aivideo_failed';
    case KanjuthemePlaylistNotFound          = 'kanjutheme_playlist_not_found';
    case KanjuthemePlaylistForbidden         = 'kanjutheme_playlist_forbidden';
    case KanjuthemePlaylistSystemUndeletable = 'kanjutheme_playlist_system_undeletable';
    case KanjuthemeVodNotFound               = 'kanjutheme_vod_not_found';
    case KanjuthemeShareNotFound             = 'kanjutheme_share_not_found';
    case KanjuthemeMidnightForbidden         = 'kanjutheme_midnight_forbidden';
    /** 午夜智能推荐 / `scope_midnight`：未配置 `plugin.kanjutheme.midnight_type_id` 或生效分类为空。422。 */
    case KanjuthemeMidnightUnbound = 'kanjutheme_midnight_unbound';
    case MarketDisabled            = 'market_disabled';
    case MarketCatalogUnavailable  = 'market_catalog_unavailable';
    case MarketItemNotFound        = 'market_item_not_found';
    case MarketRateLimited         = 'market_rate_limited';
    case MarketPackageInvalid      = 'market_package_invalid';
    /** ：目录项的 `cms_compat` 范围不含当前程序版本（v10 `installById()` 审计 `denied_compat`），`message` 为具体范围。 */
    case MarketIncompatible = 'market_incompatible';
    /** ：`plugin_market.mock` 开时只能浏览 mock 目录，不能安装 / 刷新（v10 `admin/addon/cloud_mock_no_install`）。 */
    case MarketMockNoInstall = 'market_mock_no_install';

    // 阶段 18「插件体系」计划任务包 18D「mpt（会员付费点播）」新增。
    /** `plugin_mpt_rule` 里不存在该 `id`（`show`/`update`/`delete`/`unlock`）。 */
    case MptRuleNotFound = 'mpt_rule_not_found';
    /**
     * `POST /admin/plugins/mpt/rules` 尝试为一个已存在规则的
     * `(scope_type, scope_id)` 组合再建一条规则——同一个分类/专题只允许
     * 存在一条规则，避免出现无法确定性判定的价格歧义。
     */
    case MptRuleScopeDuplicate = 'mpt_rule_scope_duplicate';
    /** `POST /api/mpt/rules/unlock` 目标规则当前 `status=0`（已被禁用）。 */
    case MptRuleDisabled = 'mpt_rule_disabled';

    // 阶段 18「安全巡检」计划任务包 18K-A 新增。
    /**
     * `POST /admin/safety/checkup/fix` 的 `action` 不在
     * `SecurityCheckupService` 登记的白名单内——包含"确实是已知检查项但
     * 该项标记为不可自动修（如 `.env` 类）"与"完全未知的字符串"两种情形，
     * 统一按同一个错误码拒绝，不额外区分（见该类文档"拒绝路径"一节）。
     */
    case SafetyFixActionUnknown = 'safety_fix_action_unknown';
    /**
     * `POST /admin/safety/integrity/scan` 时尚未跑过
     * `php think integrity:manifest` 生成清单——没有基线，无法比对，
     * 不登记任何任务行。
     */
    case IntegrityManifestMissing = 'integrity_manifest_missing';
    /** 已有一次文件完整性扫描处于 `queued`/`running`，拒绝重复触发。 */
    case IntegrityScanAlreadyRunning = 'integrity_scan_already_running';
    /**
     * 阶段 18Q 安全巡检缺陷修复第 3 条：`POST /admin/safety/integrity/scan`
     * 触发时对象存储不可达，无法判断清单是否存在——与"清单确实不存在"
     * （{@see IntegrityManifestMissing}）区分成两个错误码，前者的补救
     * 动作是排查对象存储连通性，后者是跑
     * `php think integrity:manifest`，指向完全不同。
     */
    case IntegrityStorageUnreachable = 'integrity_storage_unreachable';

    // 阶段 18「安全巡检」计划任务包 18K-B「DB 挂马扫描与清洗」新增。
    /** 已有一次 DB 挂马扫描处于 `queued`/`running`，拒绝重复触发。 */
    case MalwareScanAlreadyRunning = 'malware_scan_already_running';
    /**
     * `POST /admin/safety/malware/clean` 引用的 `scan_id` 存在，但该次
     * 扫描尚未完成（`queued`/`running`/`failed`）——清洗必须以一次已
     * 完成的扫描结果为依据（铁律 2）。`scan_id` 不存在时是 404
     * `not_found`，不是本错误码。
     */
    case MalwareScanNotDone = 'malware_scan_not_done';
    /**
     * 提交的 `fingerprint` 与该次扫描的 `confirm_fingerprint` 不一致——
     * 引用了错误/过期的扫描依据（铁律 2 的可验证判据）。409（资源状态
     * 冲突，与 `data_replace_fingerprint_stale` 同一语义口径）。
     */
    case MalwareCleanFingerprintStale = 'malware_clean_fingerprint_stale';
    /** 已有一次针对同一 `scan_id` 的清洗任务处于 `queued`/`running`，拒绝重复触发。 */
    case MalwareCleanAlreadyRunning = 'malware_clean_already_running';

    /**
     * `POST /admin/resource-center/check`/`.../catalog/add-to-collect`：
     * 提交的 `url` 不在 云端目录 ∪ `ext_provider` ∪ `collect` 三者之一
     * 里——阶段 18N-A 计划 §2.2 硬约束，防止该端点变成任意地址探测器
     * （SSRF/内网扫描）。
     */
    case ResourceHubUnknownUrl = 'resource_hub_unknown_url';
    /** 自动补建播放器：资源站响应里没有侦测到任何播放来源标识，422。 */
    case ResourceHubNoPlayerFound = 'resource_hub_no_player_found';

    // 阶段 18「部署编排」计划任务包 18U「静态生成」新增。
    /**
     * `config.static.enabled=false` 时拒绝 `POST /admin/static/build`——
     * 功能被站长主动关闭，同 `SearchDisabled`/`CommentDisabled` 等既定
     * "功能开关"口径，403（不是通用 `Forbidden`：这是"这个功能当前关着"，
     * 不是"你没权限"）。
     */
    case StaticDisabled = 'static_disabled';
    /** 已有一次预热任务处于 `queued`/`running`，拒绝重复触发（同 `ScheduleAlreadyRunning`/`MalwareScanAlreadyRunning` 口径，422）。 */
    case StaticWarmAlreadyRunning = 'static_warm_already_running';

    // 阶段 18T「图片本地化与附件台账工具」计划新增。
    /** 已有一次图片本地化任务处于 `queued`/`running`，拒绝重复触发。 */
    case ImageLocalizeAlreadyRunning = 'image_localize_already_running';
    /** 已有一次附件台账工具（verify/init/scan 任一种）预览或执行任务处于 `queued`/`running`，拒绝重复触发。 */
    case AnnexToolAlreadyRunning = 'annex_tool_already_running';
    /**
     * `.../execute` 引用的预览任务存在，但尚未完成（`queued`/
     * `running`/`failed`）——执行必须以一次已完成的预览结果为依据，
     * 与 `malware_scan_not_done` 同一语义口径。
     */
    case AnnexToolPreviewNotDone = 'annex_tool_preview_not_done';
    /**
     * 提交的 `fingerprint` 与该次预览任务的 `confirm_fingerprint` 不
     * 一致——引用了错误/过期的预览依据，与 `malware_clean_fingerprint_
     * stale` 同一语义口径。409。
     */
    case AnnexToolFingerprintStale = 'annex_tool_fingerprint_stale';

    // 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」计划新增。
    /**
     * 站点处于维护模式（`config.site.maintenance=true`）。web/api 两个
     * 应用统一 503；豁免路由（健康检查、支付回调、开放平台接收）与
     * admin 应用不受影响，见 `app\common\middleware\MaintenanceMode`。
     */
    case SiteMaintenance = 'site_maintenance';

    // 阶段 19C「图形验证码与找回密码」计划新增。
    /**
     * 图形验证码校验失败：验证码不存在、已过期、已被使用（一次性），或
     * 提交的验证码本身不匹配——均不细分具体原因，统一一个错误码，同
     * `MailVerifyCodeInvalid`/`SmsVerifyCodeInvalid` 既定口径，防止枚举出
     * "到底差在哪一步"帮助攻击者暴力试错。422。
     */
    case CaptchaInvalid = 'captcha_invalid';

    /**
     * 图形验证码依赖的 Valkey 不可达：生成/校验均无法进行，明确告知调用方
     * "服务当前不可用"，不能静默放行也不能误报成"验证码错误"。503。
     */
    case CaptchaServiceUnavailable = 'captcha_service_unavailable';

    /**
     * AI 对话：匿名访客在窗口内的次数超过 `ai_search.anon_captcha_after`，要先过图形验证码
     * （`POST /api/verify` 签发 `type=ai_chat` 的通行令牌，带 `X-Verify-Token` 重试）。403。
     */
    case AiChatCaptchaRequired = 'ai_chat_captcha_required';

    /** AI 对话全站日预算用完（v10 5031）。503，`Retry-After` 是到次日零点的秒数。 */
    case AiChatDailyExceeded = 'ai_chat_daily_exceeded';

    /** AI 对话熔断打开（v10 5032）；也用于限流状态读不出来（Valkey 不可用）时的拒绝。503。 */
    case AiChatCircuitOpen = 'ai_chat_circuit_open';

    /** AI 找片会话的消息数已达上限（每会话 40 条，`AiThreadService::MAX_MESSAGES`），需新建会话。409。 */
    case AiThreadMessageLimit = 'ai_thread_message_limit';

    /** AI 找片客户端动作已回传过：同一 `action_id` 只推进一次。409。 */
    case AiClientActionConsumed = 'ai_client_action_consumed';

    /** AI 找片客户端动作回传的播放快照与站内数据对不上（影片不可见、线路或集不存在）。动作保持待回传。422。 */
    case AiClientSnapshotInvalid = 'ai_client_snapshot_invalid';

    /** AI 找片同一响应的报错反馈已达上限（每响应 5 条，`AiResponseFeedbackService::MAX_BUG_REPORTS`）。429。 */
    case AiFeedbackLimit = 'ai_feedback_limit';

    /** `ai_search.ext_enabled` 关闭时拒绝手动触发站外目录同步，422。 */
    case AiSearchExtSyncDisabled = 'ai_search_ext_sync_disabled';

    /**
     * `config.search.verify` 开启时，搜索/筛选类请求缺少或携带了无效/过期
     * 的验证通行令牌（`POST /api/verify/check` 签发）。403。
     */
    case SearchVerificationRequired = 'search_verification_required';

    /**
     * `POST /api/auth/register/check` 的邮箱预检：该邮箱已被其它会员占用。
     * 422。
     */
    case UserEmailDuplicate = 'user_email_duplicate';

    /**
     * 找回密码（用户名 + 密保问题 + 答案组合，`POST /api/auth/find-password`）：
     * 未找到与三者同时匹配的会员，同 v10 `findpass()` 语义，不细分是用户名
     * 不存在还是问题/答案不符，防止帮攻击者做区分。422。
     */
    case FindPasswordAnswerMismatch = 'find_password_answer_mismatch';

    /**
     * 阶段 18W「多站（站群）能力」计划任务包 18W-1「数据模型与基础
     * CRUD」新增：`domain.bind_id` 语义扩展为 `bind_type=site/mobile`
     * 时可选指向 `site.id`（此前恒为 `NULL`）。提交的非 `null` `bind_id`
     * 在 `site` 表里查不到——同 `domain_bind_target_not_found`，只是
     * 校验目标换成 `site` 表，不建外键，由 `DomainService` 显式查存在性
     * 校验替代数据库约束。422。
     */
    case SiteBindTargetNotFound = 'site_bind_target_not_found';

    /**
     * `DELETE /admin/sites/{id}`：该站点仍有 `domain` 行绑定
     * （`bind_type=site` 或 `mobile` 且 `bind_id` 等于该站点 id），需先
     * 解绑/删除对应域名才能删除站点，防止产生悬空引用。422。
     */
    case SiteDomainBound = 'site_domain_bound';

    /**
     * 阶段 19「自定义定时任务」：`POST`/`PUT /admin/custom-schedule-tasks`
     * 提交的 `name` 与既有行冲突（更新时排除自身）。422。
     */
    case CustomScheduleTaskNameDuplicate = 'custom_schedule_task_name_duplicate';

    /**
     * `POST /admin/custom-schedule-tasks/{id}/run`：条件更新未命中
     * （`next_run_at` 已被分发器或另一次立即执行请求抢先认领），提示
     * 「任务正在被派发，请稍后重试」。与 `schedule_already_running` 是两个
     * 独立错误码——本场景没有「运行中」状态，只有认领竞争失败，语义不同，
     * 见设计文档第 8 节。422。
     */
    case CustomScheduleTaskBusy = 'custom_schedule_task_busy';

    /**
     * **已废弃，自阶段 19K 起不再产出**：`action_type=page_cache_prewarm`
     * 曾在阶段 18U「静态生成」尚未合并期间恒拒绝保存，18U 合并后阶段 19K
     * 已接入真实执行（`app\common\service\schedule\action\
     * PageCachePrewarmAction` 转发到 `StaticWarmTaskService::
     * registerTask()`），不再有调用点会抛出这个错误码。枚举值/语言包保留
     * 兼容，不主动删除已登记的错误码（仓库暂无「删除错误码」的既有先例，
     * 见 `docs/contracts/admin-custom-schedule-tasks.md` 该错误码条目）。
     * 422。
     */
    case CustomScheduleTaskActionUnavailable = 'custom_schedule_task_action_unavailable';

    // 阶段 18W「多站（站群）能力」计划任务包 18W-2「站点导入导出」新增。
    /**
     * `POST /admin/sites/import(/preview)`：上传文件的有效行数超过单次
     * 导入上限（v10 `Domain::import()` 没有这个限制，v11 新增，具体数值
     * 见 `app\common\service\SiteImportExportService::MAX_LINES` 与
     * 契约）。422。
     */
    case SiteImportTooManyLines = 'site_import_too_many_lines';

    // 阶段 19「运维支撑与合规收尾」计划任务包 19M「会员头像上传 + 专题
    // 推荐位与个性化推荐端点」新增。
    /**
     * `POST /api/user/portrait`：站长在 `config.user.portrait_status`
     * 关闭头像上传功能，同 `SearchDisabled`/`CommentDisabled` 等既定
     * "功能被站长主动关闭"口径——独立于通用 `Forbidden`。403。
     */
    case PortraitDisabled = 'portrait_disabled';

    // 阶段 19「运维支撑与合规收尾」计划任务包 19R「注册短信/邮件验证」新增。
    /**
     * `POST /api/auth/register`：`config.user.reg_phone_sms=true` 时，提交
     * 的手机号已被其它会员占用，同 `UserEmailDuplicate` 既定口径——明确
     * 告知，不做防枚举模糊化（v10 事实：`User::register()` 的
     * `1011 phone_haved`）。422。
     */
    case UserPhoneDuplicate = 'user_phone_duplicate';

    /**
     * `PUT /admin/users/{id}/groups`：`group_ids` 含付费组（id>2）时，最终生效的 `vip_end_at` 为空或不晚于当前时间。
     * v10 事实：`common/model/User.php:120-145 saveData()` 返回 `model/user/vip_end_time_must_future`（「包时截止时间必须
     * 大于当前时间」），整条拒绝。422。
     */
    case UserVipEndAtMustFuture = 'user_vip_end_at_must_future';

    /**
     * `config.user.email_white_hosts`/`email_black_hosts` 生效时，目标邮箱
     * 域名不在白名单内，或落在黑名单内（同 v10 `UserValidate::
     * validateEmail()` 单一错误码语义，不细分是白名单未命中还是黑名单
     * 命中）。v10 事实：`model/user/email_host_not_allowed`（1001/1002 两个
     * v10 内部 code 共用同一条译文）。422。
     */
    case EmailHostNotAllowed = 'email_host_not_allowed';

    // 阶段 19「前台内容列表页」计划任务包 19T 新增。
    /**
     * 演员/角色/专题/网址/直播列表页与分类页内容列表：站长在
     * `config.content_list.enabled` 关闭该功能，同 `SearchDisabled`/
     * `CommentDisabled` 等既定"功能被站长主动关闭"口径——独立于通用
     * `Forbidden`。403。
     */
    case ContentListDisabled = 'content_list_disabled';

    /**
     * `config.content_list.verify` 开启时，上述列表页缺少或携带了无效/
     * 过期的验证通行令牌（`POST /api/verify/check`，`type=show` 签发）。
     * 同 `SearchVerificationRequired` 口径。403。
     */
    case ContentListVerificationRequired = 'content_list_verification_required';

    // 阶段 19「模板/主题管理」计划任务包 TPL-1 新增。
    /**
     * `PUT /admin/templates/{dir}/files/{relpath}`（含广告位
     * `PUT /admin/templates/{dir}/ads/{name}`）：提交内容未通过 `ThemeGate`
     * （contract 正则扫描命中禁用构造，或 compile 阶段 Twig 语法错误/沙箱
     * 越权）。路径本身格式不合法或不在白名单内复用通用
     * `ValidationFailed`——本码专指"路径合法但内容被拒绝"，422，`message`
     * 附带闸门给出的具体原因（原样回显，不是笼统的"保存失败"）。
     */
    case TemplateFileRejected = 'template_file_rejected';
    /** （TPL-2）：启用的模板包 `dir` / `version` 没有安装（对象存储里没有对应 manifest）。 */
    case TemplateNotInstalled = 'template_not_installed';
    /** （TPL-2）：目标版本的包在本节点预热失败（对象存储拉不到、哈希 / 路径校验不通过），指针与配置均不变。 */
    case TemplatePackageUnavailable = 'template_package_unavailable';
    /** （TPL-2）：`template_market.enabled` 关闭时调用刷新 / 安装（v10 `TemplateCloudService::isEnabled()`）。 */
    case TemplateMarketDisabled = 'template_market_disabled';
    /** （TPL-2）：模板目录拉取 / 验签 / 格式校验失败且没有可用的已验签备份。 */
    case TemplateCatalogUnavailable = 'template_catalog_unavailable';
    /** （TPL-2）：安装请求的 `id` 不在当前已验签目录里（v10 `admin/template_market/not_found`）。 */
    case TemplateMarketItemNotFound = 'template_market_item_not_found';
    /** （TPL-2）：模板包下载失败、哈希不符、解压 / 文件白名单 / 整包闸门不通过；`message` 只给通用文案，细节进日志。 */
    case TemplatePackageInvalid = 'template_package_invalid';
    /** （TPL-2）：目录项 `dir` 与镜像内建模板包同名（内建包无法被替换，动态同名包会永久遮蔽它）。 */
    case TemplateDirConflict = 'template_dir_conflict';
    /** ：删除的模板包正被默认站点（`template.active` / `mobile_active`）或站群站点使用。 */
    case TemplateInUse = 'template_in_use';
    /** ：删除的是 `theme/` 内建模板（随代码发布，不能删）。 */
    case TemplateBuiltinUndeletable = 'template_builtin_undeletable';
    /** ：`POST /admin/templates/{dir}/restore-builtin` 对象存储里没有该内建包的站点数据。 */
    case TemplateSiteDataEmpty = 'template_site_data_empty';
    /** ：清空站点数据仅适用于内建模板。 */
    case TemplateClearBuiltinOnly = 'template_clear_builtin_only';
    /** ：主题设计写操作仅 PB 主题（`info.ini` 的 `pb_enabled`）。 */
    case ThemeDesignRequiresPbTheme = 'theme_design_requires_pb_theme';
    /** ：非 PB 主题不得 `save_step` `preset`。 */
    case ThemeDesignPresetRequiresPbTheme = 'theme_design_preset_requires_pb_theme';
    /** ：非 PB 主题不得 `save_step` `preset_reset`。 */
    case ThemeDesignPresetResetRequiresPbTheme = 'theme_design_preset_reset_requires_pb_theme';

    /**
     * `POST /admin/theme-design/{dir}/publish`：该包还没有草稿
     * （从未调用过 `PUT .../draft`），没有可发布的内容。422（v10 `publish:3573` 的
     * `no_draft`）。
     */
    case ThemeDesignNoDraft = 'theme_design_no_draft';

    /**
     * `POST /admin/theme-design/{dir}/publish` 的 `mode=new`：`new_dir` 已是现有模板包
     * （内建或动态）。409（v10 `publishAsNew:3787` 的 `new_dir_exists`）。目录名格式
     * 非法或为保留名复用通用 `ValidationFailed`。
     */
    case ThemeDesignDirExists = 'theme_design_dir_exists';

    /**
     * 主题 AI：`config.theme_ai.enabled` 非 true（v10
     * `ThemeDesign::themeAiChat()` 的 `gen_disabled`）。同 `AiCoverDisabled`
     * 既定「功能被站长关闭」口径，403。
     */
    case ThemeAiDisabled = 'theme_ai_disabled';

    /**
     * 主题 AI 已启用但 `api_key` 或 `api_base` 为空（v10 `gen_no_key`）。
     * 不回退 `ai` scope 的凭据（分池，防止站长没配主题 AI 却花通用 AI 的密钥与额度）。
     * 同 `AiCoverKeyMissing`，422。
     */
    case ThemeAiKeyMissing = 'theme_ai_key_missing';

    // 「AI 后台助手」新增：后台悬浮助手 `POST /admin/ai/assistant/chat`
    // 与编辑器 AI 代理 `POST /admin/ai/editor-assist` 共用的错误码族
    // （对应 v10 `AdminAssistantService`/`UeditorAiProxy` 的码表，收敛映射
    // 见 `docs/contracts/admin-assistant.md`）。

    // `config.admin_assistant.enabled` 非 true（v10 `Assistant.php` 1003）。
    // 同 `SearchDisabled`/`AiContentDisabled` 既定"功能被站长主动关闭"口径。403。
    case AssistantDisabled = 'assistant_disabled';
    // 助手已启用，但合并配置（含 `use_ai_search_credentials` 继承）后
    // `api_key` 仍为空（v10 1004）；编辑器 AI 代理复用同一个码表示
    // `config.ai_seo.api_key` 为空。422。
    case AssistantNoKey = 'assistant_no_key';
    // 问题文本疑似粘贴了 API 密钥/私钥（三条正则见
    // `AdminAssistantService` 类文档，照抄 v10 1005），直接拒绝、不发起
    // 出站调用。422。
    case AssistantSecretPaste = 'assistant_secret_paste';
    // AI 服务商调用失败的统一码：网络失败、响应非法 JSON、响应缺少
    // 预期字段、上游返回 4xx/5xx（v10 分别是 1006/1007/1008），同
    // `ContentTranslateFailed` 既定"失败原因收敛成一个稳定码，消息不含
    // 密钥与端点"口径。502。
    case AssistantUpstreamFailed = 'assistant_upstream_failed';
    // `config.ai_seo.enabled` 非 true（v10 `Upload::ueditorAi()` 的
    // `ai_seo.enabled` 校验）。403。
    case EditorAiDisabled = 'editor_ai_disabled';
    // ：已有一次后台「执行数据库迁移」处于排队或执行中，拒绝重复触发（同 `StaticWarmAlreadyRunning` 口径，422）。
    case MigrationAlreadyRunning = 'migration_already_running';

    // ：官方更新写接口的协议错误码（值与 UpdateErrorCode 一致，HTTP 映射见契约）。
    case UpdateBusy              = 'update_busy';
    case UpdateInvalidTransition = 'update_invalid_transition';
    case UpdateRateLimited       = 'update_rate_limited';
    case UpdateNotAuthorized     = 'update_not_authorized';

    /**
     * 该错误码对应的 HTTP 状态码。
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::ValidationFailed                                                                                   => 422,
            self::Unauthenticated, self::InvalidCredentials                                                          => 401,
            self::Forbidden                                                                                          => 403,
            self::NotFound                                                                                           => 404,
            self::MethodNotAllowed                                                                                   => 405,
            self::TooManyRequests                                                                                    => 429,
            self::InternalError                                                                                      => 500,
            self::DependencyUnavailable                                                                              => 503,
            self::TypeHasChildren, self::TypeHasContent, self::TypeParentInvalid, self::TypeEnDuplicate              => 422,
            self::TagNameDuplicate, self::TagInUse, self::ClassNameDuplicate, self::ClassInUse, self::ClassMidLocked => 422,
            self::PlayerCodeDuplicate, self::PlayerInUse                                                             => 422,
            self::PlayServerCodeDuplicate, self::PlayServerInUse                                                     => 422,
            self::DownloaderCodeDuplicate, self::DownloaderInUse                                                     => 422,
            self::VodTypeInvalid, self::VodRejectRemarkRequired, self::VodPublishTimeRequired,
            self::VodPublishTimeFuture, self::VodNotInRecycle => 422,
            self::VodBatchTargetInvalid, self::VodBatchOpRequired,
            self::VodBatchOpConflict, self::VodBatchTooMany => 422,
            self::ArtTypeInvalid, self::ArtNotInRecycle, self::ArtContentTooLarge,
            self::ArtBatchTargetInvalid, self::ArtBatchOpRequired,
            self::ArtBatchOpConflict, self::ArtBatchTooMany => 422,
            self::MangaTypeInvalid, self::MangaNotInRecycle, self::MangaChapterFromTooLong,
            self::MangaBatchTargetInvalid, self::MangaBatchOpRequired,
            self::MangaBatchOpConflict, self::MangaBatchTooMany => 422,
            self::PlayFailBatchActionInvalid, self::PlayFailBatchNoNarrowing,
            self::PlayFailBatchOverHardCap, self::PlayFailBatchNoMatch,
            self::PlayFailBatchInProgress, self::PlayFailBatchFinishConflict,
            self::PlayFailBatchTooMany => 422,
            self::ActorTypeInvalid, self::ActorNotInRecycle,
            self::RoleVodInvalid, self::RoleActorInvalid, self::RoleNotInRecycle         => 422,
            self::WebsiteTypeInvalid, self::TopicNotInRecycle, self::WebsiteNotInRecycle => 422,
            self::SearchDisabled                                                         => 403,
            self::UserNameDuplicate, self::PasswordTooWeak                               => 422,
            self::MeiliUnreachable                                                       => 503,
            self::MeiliOperationInProgress                                               => 409,
            self::PasswordNotRequired, self::PasswordIncorrect                           => 422,
            self::UserGroupProtected, self::UserGroupInUse                               => 422,
            self::OldPasswordIncorrect                                                   => 422,
            self::InviteCodeInvalid                                                      => 422,
            self::UserGroupInvalid                                                       => 422,
            self::UserRegistrationDisabled                                               => 403,
            self::UserRegisterIpDailyLimitExceeded                                       => 429,
            self::CollectBindingTypeInvalid, self::CollectRunAlreadyActive,
            self::CollectRunNotCancellable, self::CollectRunNotResumable => 422,
            self::CollectSourceUnreachable, self::CollectNoRemoteTypes   => 502,
            self::ProvideDisabled                                        => 403,
            self::CjRegexInvalid, self::CjProgramConvertInvalid          => 422,
            self::CjSourceUnreachable                                    => 502,
            self::ExtProviderTypeUnsupported                             => 422,
            self::CommentDisabled                                        => 403,
            self::CommentParentInvalid, self::CommentVoteWindowClosed,
            self::WordFilterRejected                 => 422,
            self::SseDisabled                        => 403,
            self::SseConnectionLimitExceeded         => 503,
            self::PmDisabled                         => 403,
            self::PmBlocked, self::PmStrangerBlocked => 403,
            self::PmMutualRequired                   => 422,
            self::GbookDisabled                      => 403,
            self::DanmakuDisabled                    => 403,
            self::ChatroomDisabled                   => 403,
            self::ChatroomMuted                      => 403,
            self::NotifyDisabled                     => 403,
            self::NotifyTypeInvalid                  => 422,
            self::PointsBizTypeInvalid               => 422,
            self::PointsInsufficientBalance          => 422,
            self::MailDriverInvalid, self::MailHostBlocked,
            self::MailVerifyCodeInvalid, self::MailUnsubscribeTokenInvalid => 422,
            self::PushEndpointBlocked                                      => 422,
            self::PushDisabled                                             => 403,
            self::SmsDriverInvalid, self::SmsVerifyCodeInvalid             => 422,
            self::MailNotConfigured, self::SmsNotConfigured                => 403,
            self::SignAlreadySigned                                        => 422,
            self::SignMilestoneNotFound                                    => 404,
            self::SignMilestoneNotEligible                                 => 422,
            self::TaskNotFound                                             => 404,
            self::TaskNotReady                                             => 422,
            self::TaskActionDuplicate                                      => 422,
            self::PayDriverNotSupported, self::PaySignInvalid, self::PayTradeNotSuccess,
            self::PayAmountMismatch, self::PayGatewayError, self::CardInvalid,
            self::CardAlreadyUsed, self::GroupUpgradeInvalid => 422,
            self::CouponNotFound, self::SeckillNotFound      => 404,
            self::CouponNotAvailable, self::CouponLimitExceeded,
            self::CouponAlreadyUsed, self::CouponNotApplicable,
            self::SeckillNotActive, self::SeckillSoldOut,
            self::SeckillLimitExceeded                            => 422,
            self::MallGoodsUnavailable                            => 404,
            self::MallStockInsufficient, self::MallCardStockEmpty => 422,
            self::AdminLastSuperAdminProtected                    => 422,
            self::AdminSelfAuthForbidden                          => 403,
            self::AdminDeleteSelfForbidden                        => 422,
            self::AdminAuthGrantExceedsSelf                       => 403,
            self::AdminTargetExceedsSelf                          => 403,
            self::CashDisabled                                    => 403,
            self::CashAmountBelowMin, self::CashNotPending        => 422,
            self::ScheduleAlreadyRunning                          => 422,
            self::ScheduleNotToggleable, self::ScheduleDisabled   => 422,
            self::DbMaintainTargetInvalid, self::DbRestoreChecksumMismatch,
            self::DbBackupNotReady, self::DbSqlPasswordIncorrect, self::AdminUnlockPasswordIncorrect,
            self::DbSqlForbiddenKeyword, self::DbSqlExecutionFailed  => 422,
            self::TemplateInvalid                                    => 422,
            self::DataReplaceTargetInvalid, self::DataReplaceTooMany => 422,
            self::DataReplaceFingerprintStale                        => 409,
            self::UploadTypeInvalid, self::UploadExtForbidden,
            self::UploadMimeMismatch, self::UploadImageRecodeFailed,
            self::UploadTooLarge, self::UploadGifTooComplex, self::UploadGifAnimationInvalid,
            self::UploadWebpAnimationInvalid, self::UploadWebpTooComplex => 422,
            self::UploadPresignDisabled                                  => 403,
            self::AnnexNotFound                                          => 404,
            self::AnnexInUse                                             => 422,
            self::OauthProviderUnsupported, self::OauthStateInvalid,
            self::OauthExchangeFailed, self::OauthLastBindingProtected => 422,
            self::OauthBindRequired, self::OauthBindingDuplicate       => 409,
            self::UploadRemoteBlocked, self::UploadRemoteFetchFailed   => 422,
            self::DomainDuplicate, self::DomainBindTargetNotFound      => 422,
            self::OpenAppSignatureInvalid, self::OpenAppTimestampExpired,
            self::OpenAppNonceReplayed                      => 401,
            self::OpenAppDisabled, self::OpenAppScopeDenied => 403,
            self::OpenAppQuotaExceeded                      => 429,
            self::AiDriverInvalid                           => 422,
            self::AiEndpointBlocked                         => 422,
            self::AlertWebhookUrlBlocked                    => 422,
            self::MonitorHeartbeatUrlBlocked                => 422,
            self::AiDailyQuotaExceeded                      => 429,
            self::AiMemberQuotaExceeded                     => 429,
            self::AiMemberImageDisabled                     => 403,
            self::AiMemberImageBusy                         => 429,
            self::AiAsrUnavailable                          => 503,
            self::AiAsrFailed                               => 502,
            self::AiAsrBusy                                 => 429,
            self::AiPlaylistDisabled                        => 403,
            self::AiPlaylistBusy                            => 429,
            self::AiPlaylistUnavailable                     => 503,
            self::AiPlaylistNotCancelable                   => 409,
            self::AiSeoDisabled                             => 403,
            self::AiCoverDisabled                           => 403,
            self::ThemeAiImageDisabled                      => 403,
            self::ThemeAiImageKeyMissing                    => 422,
            self::AiCoverKeyMissing, self::AiCoverOriginalMissing,
            self::AiCoverResponseInvalid => 422,
            self::AiCoverRateLimited     => 429,
            self::ContentTranslateFailed => 502,
            self::AiContentDisabled      => 403,
            self::AiSuggestionNotPending, self::AiSuggestionNotReady,
            self::AiSuggestionNotAccepted, self::AiSuggestionRevokeWindowClosed,
            self::AiSuggestionNotFailed                                       => 422,
            self::AiSuggestionValueStale, self::AiSuggestionBatchConfirmStale => 409,
            self::IpBlocked                                                   => 403,
            self::IpWhitelisted                                               => 422,
            self::IpBlockSelf, self::IpBlockSite                              => 422,
            self::PluginUnknownHook, self::PluginAlreadyInstalled,
            self::PluginNotInstalled, self::PluginNotEnabled,
            self::PluginPackageUnavailable, self::PluginManifestMismatch,
            self::PluginVersionAlreadyCurrent                                    => 422,
            self::AivideoFailed                                                  => 422,
            self::KanjuthemePlaylistNotFound, self::KanjuthemeShareNotFound      => 404,
            self::KanjuthemePlaylistForbidden, self::KanjuthemeMidnightForbidden => 403,
            self::KanjuthemePlaylistSystemUndeletable, self::KanjuthemeVodNotFound,
            self::KanjuthemeMidnightUnbound                       => 422,
            self::PluginSlugConflict, self::PluginInstallBusy     => 409,
            self::PluginRouteInvalid, self::PluginRouteConflict   => 422,
            self::MarketItemNotFound, self::PluginVersionNotFound => 404,
            self::MarketRateLimited                               => 429,
            self::MarketCatalogUnavailable                        => 502,
            self::MarketDisabled, self::MarketPackageInvalid      => 422,
            self::MarketIncompatible, self::MarketMockNoInstall   => 422,
            self::MptRuleNotFound                                 => 404,
            self::MptRuleScopeDuplicate, self::MptRuleDisabled    => 422,
            self::SafetyFixActionUnknown, self::IntegrityManifestMissing,
            self::IntegrityScanAlreadyRunning => 422,
            self::IntegrityStorageUnreachable => 422,
            self::MalwareScanAlreadyRunning, self::MalwareScanNotDone,
            self::MalwareCleanAlreadyRunning   => 422,
            self::MalwareCleanFingerprintStale => 409,
            self::ResourceHubUnknownUrl        => 422,
            self::ResourceHubNoPlayerFound     => 422,
            self::StaticDisabled               => 403,
            self::StaticWarmAlreadyRunning     => 422,
            self::ImageLocalizeAlreadyRunning, self::AnnexToolAlreadyRunning,
            self::AnnexToolPreviewNotDone                       => 422,
            self::AnnexToolFingerprintStale                     => 409,
            self::SiteMaintenance                               => 503,
            self::CaptchaInvalid                                => 422,
            self::CaptchaServiceUnavailable                     => 503,
            self::AiChatCaptchaRequired                         => 403,
            self::AiChatDailyExceeded, self::AiChatCircuitOpen  => 503,
            self::AiThreadMessageLimit                          => 409,
            self::AiClientActionConsumed                        => 409,
            self::AiClientSnapshotInvalid                       => 422,
            self::AiFeedbackLimit                               => 429,
            self::AiRateLimited                                 => 429,
            self::AiSearchExtSyncDisabled                       => 422,
            self::SearchVerificationRequired                    => 403,
            self::UserEmailDuplicate                            => 422,
            self::FindPasswordAnswerMismatch                    => 422,
            self::SiteBindTargetNotFound, self::SiteDomainBound => 422,
            self::CustomScheduleTaskNameDuplicate, self::CustomScheduleTaskBusy,
            self::CustomScheduleTaskActionUnavailable                                             => 422,
            self::SiteImportTooManyLines                                                          => 422,
            self::PortraitDisabled                                                                => 403,
            self::UserPhoneDuplicate                                                              => 422,
            self::UserVipEndAtMustFuture                                                          => 422,
            self::EmailHostNotAllowed                                                             => 422,
            self::ContentListDisabled, self::ContentListVerificationRequired                      => 403,
            self::TemplateFileRejected                                                            => 422,
            self::TemplatePackageUnavailable                                                      => 422,
            self::TemplateNotInstalled                                                            => 404,
            self::TemplateMarketDisabled, self::TemplatePackageInvalid                            => 422,
            self::TemplateCatalogUnavailable                                                      => 502,
            self::TemplateMarketItemNotFound                                                      => 404,
            self::TemplateDirConflict                                                             => 409,
            self::TemplateInUse, self::TemplateBuiltinUndeletable, self::TemplateClearBuiltinOnly => 409,
            self::TemplateSiteDataEmpty                                                           => 404,
            self::ThemeDesignNoDraft                                                              => 422,
            self::ThemeDesignRequiresPbTheme, self::ThemeDesignPresetRequiresPbTheme,
            self::ThemeDesignPresetResetRequiresPbTheme                              => 422,
            self::ThemeDesignDirExists                                               => 409,
            self::ThemeAiDisabled                                                    => 403,
            self::ThemeAiKeyMissing                                                  => 422,
            self::AssistantDisabled, self::EditorAiDisabled                          => 403,
            self::AssistantNoKey, self::AssistantSecretPaste                         => 422,
            self::AssistantUpstreamFailed                                            => 502,
            self::PluginUploadConfirmationRequired, self::PluginUploadInvalidPackage => 422,
            self::PluginUploadForbidden                                              => 403,
            self::PluginUploadConflict                                               => 409,
            self::MigrationAlreadyRunning                                            => 422,
            self::UpdateBusy, self::UpdateInvalidTransition                          => 409,
            self::UpdateRateLimited                                                  => 429,
            self::UpdateNotAuthorized                                                => 403,
        };
    }

    /**
     * 语言包里对应的文案 key。
     */
    public function messageKey(): string
    {
        return 'error.' . $this->value;
    }
}
