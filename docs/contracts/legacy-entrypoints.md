# 旧入口（api.php）兼容契约

本文件是 v10 旧入口兼容层（阶段 19L）的**唯一契约文档**。旧入口路径是面向历史调用方（v10 采集脚本、旧客户端、小程序）的过渡通道，
按设计**不进** `docs/contracts/openapi.yaml`（设计文档 §8、§9 与验收方决定 8），所以这里逐个写清：每个端点收什么参数、回什么形状、
有哪些错误码、对应 v10 哪个动作、偏离了什么。

- 覆盖范围：(a) 类 5 个端点（`provide`、`receive`、`wechat`、`timming`、`monitor`）与 (b) 类 27 个控制器共 165 个 v10 动作，另加 (c) 类 `Auth` 的 `jwt` 动作
  （另有 v11 补的 6 条空 `index` 应答）。
- 事实来源：以**代码现状**为准；设计文档  是素材，其中偏离表 D1 至 D106 的状态已按
  P1、P2a、P2bc、PS、P4 及 /#4/#6/#7/#9/#10/#13/#16/#95 之后的现状重新核对。文档与代码不一致时以代码为准，分歧列在各节的「发现」里。
- 代码与文档的对账：`tests/Unit/Legacy/LegacyEntrypointsContractTest.php` 读各服务 `match ($action)` 的臂与本文各控制器动作表逐项比对，
  文档缺的、多的都会红；偏离编号与设计文档偏离表互相覆盖。改旧入口代码时必须同步改本文。
- v10 源码不在本仓库，v10 依据只引用设计文档已写出的位置；无法在仓库内核对 v10 的地方，「发现」里如实标出，不编造。
- **单次返回量上限**：公开免登录列表接口的 `limit` 改拒绝式，上限 500（`manga` / `actor` / `link` 的 `get_list`，越界 `1001`，同既有的 `vod/get_list`）；`num` 类接口一律钳制到 `[1, 60]`（vod 的 `get_banner`/`get_hot`/`get_rank`、art 的 `get_hot`/`get_latest`、manga 的 `get_hot`/`get_latest`、actor/role 的 `get_recommend`）；`num=0` 不再按 TP5 `LIMIT <start>` 取前 `start` 行。v10 原样不设上限，这是按规范安全口径的偏离（公开接口不允许一次拉整表）。逐端点见各控制器小节。
- 阅读约定：动作表「登录」列写是／否／按条件；「v11 实现」列是 `类名::方法名`；「偏离」列是设计文档偏离编号。

## 总览

本节说明 `api.php/<controller>/<action>` 旧入口的整体行为：谁认领、怎么解析路径、怎么鉴权、关闭时输出什么、响应是什么方言。逐动作细节见后文各控制器小节。一切以代码现状为准（分发器 `LegacyApiPhpDispatch`、认领判定 `LegacyApiRoute`、路径解析 `LegacyPathinfo`）。

请求进入 `api` 应用后的中间件顺序（`app/api/middleware.php`）：`LangResolver`、`LegacyEntryIpGuard`、`DomainResolve`、`SecurityHeaders`、`MaintenanceMode`、`XssInputFilter`、`LegacyApiPhpDispatch`。含义：

- `LegacyEntryIpGuard` 对原始 URI 以 `api.php` 开头的请求提前做 IP 封禁与降速判定。被封禁的 IP 在到达分发器之前就被拒，响应是 v11 的 `ip_blocked` 失败信封（HTTP 403），不是 v10 方言。
- 同样因为分发器短路，`api.php/*` 的请求原先不进 `access_log`； 起 `AccessLogSampler` 排在 `api` 应用分组最外层，旧入口的请求（含上面两种拒绝）照常记录。
- `MaintenanceMode` 在分发器之前运行，旧入口在站点关闭时的行为见本节「站点关闭（维护模式）」。
- `LegacyApiPhpDispatch` 是最后一条：不认领就 `$next`，落到原生路由。

### 三类入口与分流

旧入口分三类（设计文档第 1 节）：

- (a) 机器调用方：`provide`、`receive`、`wechat`、`timming`、`monitor`。调用方是下游采集站、推送入库脚本、微信服务器、外部 crontab，格式写死，不能用 301。
- (b) v10 `PublicApi` 家族：27 个控制器、165 个 v10 公开动作，面向外部 APP 与第三方，要求协议兼容。分四组：G0 会员（`user`、`user_pm`）、G1 内容浏览与检索（11 个）、G2 互动社交（8 个）、G3 会员变现与交易（6 个）。
- (c) 主题 AJAX 助手：v10 `Analytics`、`Auth`、`Index`、`Recommend`、`Ulog` 五个控制器（v10 主题页面自己的 AJAX 助手，不挂 `PublicApi` 开关，不过 `publicapi_*` 网关）。原先不认领； 起全部认领：`auth` 的 `jwt`与 `me`、`permission` 见 G0「`auth`」一节，其余四个控制器见「(c) 类主题 AJAX 助手」一节。业务全部复用 v11 既有 Service（会员识别 `LegacyUserAuthResolver`、播放进度 `UserRecordService`、线路失败 `PlayFailReportService`、推荐 `RecommendService`、埋点 `AnalyticsIngestService`），兼容层只做「解析 v10 请求 → 调 Service → 拼 v10 信封」。

分流表（原始 URI 路径经解析规则归一化后判断；「认领」指分发器自己产出响应、不 `$next`）：

| 路径 | 类别 | 认领条件 | 处理方 | 备注 |
|---|---|---|---|---|
| `api.php/provide/<type>` | (a) | `<type>` 属 `vod`、`art`、`actor`、`role`、`website`、`manga` 之一 | `LegacyProvideService::handle()` | 未知类型不认领，落到原生 `/api/provide/*` |
| `api.php/receive/<type>` | (a) | 同上六种类型，另加 `comment` | `LegacyReceiveService::handle()` | 同上 |
| `api.php/timming` 或 `api.php/timming/index` | (a) | 无后续段，或首段恰为 `index` | `LegacyTimmingService::handle()` | `api.php/timming/foo` 不认领 |
| `api.php/monitor/cron` | (a) | 首段恰为 `cron` | `LegacyMonitorCronService::handle()` | `api.php/monitor/xxx` 与裸 `api.php/monitor` 不认领 |
| `api.php/wechat` | (a) | 分发器不处理（`dispatches()` 为假），原样 `$next` | 原生 `GET wechat` 对应 `Wechat::verify()`，`POST wechat` 对应 `Wechat::receive()` | 特例：路径剥完前缀恰好等于原生路由 `wechat`，天然命中，不写任何新代码；`claims()` 对恰好无后续段的 `api.php/wechat` 返回真，仅用于维护模式放行；`api.php/wechat/extra` 不认领 |
| `api.php/user/<action>` | (b) G0 | 至少有一段动作名 | `LegacyUserService::handle()` | 裸 `api.php/user` 不认领；动作集由服务内 `match` 兜底 |
| `api.php/user_pm/<action>` | (b) G0 | 至少有一段动作名 | `LegacyUserPmService::handle()` | `user_pm` 是 v10 `UserPm` 控制器在 ThinkPHP 5 URL 里的下划线写法 |
| `api.php/auth/<jwt\|me\|permission>` | (b) G0 / (c) | 首段恰为 `jwt`、`me` 或 `permission` | `LegacyAuthApiService::handle()` | 裸 `api.php/auth` 与其它首段不认领；不过 `publicapi_*` 网关（v10 `Auth` 不挂 `PublicApi`） |
| `api.php/<controller>/<action>`，`<controller>` 取 `vod`、`art`、`manga`、`actor`、`role`、`topic`、`website`、`live`、`type`、`search`、`config` | (b) G1 | 控制器名在 `LegacyApiRoute` 的 G1 处理器表内 | 对应的 `Legacy<Controller>ApiService::handle()` | 缺动作名按 ThinkPHP 5 默认动作 `index` 处理（`api.php/search` 等价 `api.php/search/index`），不放行 |
| `api.php/<controller>/<action>`，`<controller>` 取 `link`、`comment`、`gbook`、`danmaku`、`chatroom`、`follow`、`share`、`dynamics` | (b) G2 | G2 处理器表 | 对应的 `Legacy<Controller>ApiService::handle()` | 同 G1，缺动作按 `index` |
| `api.php/<controller>/<action>`，`<controller>` 取 `task`、`coupon`、`seckill`、`cash`、`order`、`payment` | (b) G3 | G3 处理器表 | 对应的 `Legacy<Controller>ApiService::handle()` | 同 G1；`payment/notify` 另见「特例」 |
| `api.php/<controller>/<action>`，`<controller>` 取 `analytics`、`recommend`、`ulog`、`index` | (c) | (c) 类处理器表 | 对应的 `Legacy<Controller>ApiService::handle()` | 同 G1，缺动作按 `index`；不过 `publicapi_*` 网关 |
| `api.php/<其它任何控制器>`、裸 `api.php`、`api.phpX` | 不认领 | 无 | 原样 `$next` | 落到同 pathinfo 的原生 `/api/*` 路由（`think\app\MultiApp` 把 `api.php` 剥成 `api` 应用并去掉前缀，路由层看不出区别） |

补充：

- 控制器名一律转小写后比对（v10 `url_convert`），`api.php/Task/get_task_list` 与 `api.php/task/get_task_list` 等价；动作名不转小写，`match` 按字面量比对，大小写不对会得到未知动作应答。
- 动作不存在时 (b) 类统一应答 `{"code":404,"msg":"未找到该动作"}`（在网关通过之后才产生，见偏离 D24 与发现）。
- 不认领的路径一律放行，是为了不拦截原生 `/api/*`；也因此不能用「原始 URI 以 `api.php` 开头」判断旧入口，否则任何人用 `/api.php/<任意原生路径>` 都能绕过维护模式。
- 本契约不含 `index.php/...` 旧链接（301 到当前 URL 规则的地址）与 `admin.php/...`（301 到 `/admin/`），它们不是 `api.php` 入口。唯一例外是支付回调旧地址 `index.php/payment/notify[/...]`，它与 `api.php/payment/notify` 由同一个方法处理，写在「特例」里。

### PATHINFO 兼容规则

分发器完整复刻 v10（ThinkPHP 5）对 `api.php/*` 的 PATHINFO 解析，规则由 `LegacyPathinfo` 与 `LegacyApiRoute::parse()` 实现：

1. 前缀：原始 URI 路径（`$request->url()` 的 path 部分，不受 `think\app\MultiApp` 的 pathinfo 归一化影响）以字面量 `api.php` 开头，其后必须紧跟分隔符（`legacy.pathinfo_depr`，出厂 `/`），否则不是旧入口（裸 `api.php`、`api.phpX` 均不认领）。
2. 分隔符：读 `legacy.pathinfo_depr`（出厂 `/`，最多 1 个字符）。运行时读到空串按 `/` 处理。
3. 两端多余的分隔符被去掉，所以 `api.php/provide/vod/` 与 `api.php/provide/vod` 等价。
4. URL 后缀读 `legacy.url_html_suffix`（出厂 `html|htm|shtm|shtml|xml`，管道分隔的候选列表），在整条路径的最末尾**一次性**剥离（不是逐段），匹配不区分大小写，各候选逐个转义。配成空串时语义是「接受任意后缀」（剥离最后一段里最靠右的 `.<任意扩展名>`）。
5. 切段：按分隔符切成分段。第一段是控制器（转小写）。`provide`、`receive` 之后第一段是内容类型；`timming` 之后可有 `index`；`monitor` 之后必须是 `cron`；`user`、`user_pm` 及 G1/G2/G3 控制器之后第一段是动作名。
6. 路径参数：动作（或类型、`index`、`cron`）之后的剩余分段按「参数名、参数值」交替两两配对；落单的最后一段丢弃；同名参数后者覆盖前者。例如 `api.php/provide/vod/ac/list/pg/2` 等价 `api.php/provide/vod?ac=list&pg=2`。
7. 合并优先级：只在确实解析出至少一对参数时才改写请求。合并顺序是 `array_merge(查询串, 表单, 路径参数)`，路径参数最后，**同名键以路径参数为准**（这是 v10 所用的 ThinkPHP 5 的顺序，与 ThinkPHP 8 相反）。合并结果同时写回请求的 GET 与 POST 承载。没有路径参数的请求完全不受影响。

### 鉴权模型

旧入口有三种互不相通的鉴权，按入口类别区分，不是叠加关系（(b) 类同时用到第二、三种）。

**1. IP 白名单（(a) 类 provide，各类型独立）**

- 开关与名单：`legacy.provide_status_<type>`（总开关，出厂开）、`legacy.provide_charge_<type>`（是否启用白名单，出厂关）、`legacy.provide_auth_<type>`（`#` 分隔的域名或 IP 列表，出厂空）。`<type>` 为六种内容类型，每种一份。
- 判断：取客户端 IP（`ClientIp::resolve`），`127.0.0.1` 恒在白名单内；名单里的域名先 `gethostbyname()` 转 IP 再比较，解析失败时只按原样比较，不额外收窄。
- 出厂 `charge` 关闭，即完全公开；`status` 关闭输出 `closed`。

**2. `publicapi_*` 总网关（(b) 类全部控制器共用一份）**

- `LegacyPublicApiGate`：`legacy.publicapi_status`（出厂开）关闭输出纯文本 `closed`；`legacy.publicapi_charge`（出厂关）开启时按 `legacy.publicapi_auth`（`#` 分隔，出厂空）做同一套 IP 白名单（`LegacyDomainAuth`），未授权输出纯文本 `域名未授权`。
- 生效范围：`LegacyUserService`、`LegacyUserPmService` 与继承 `AbstractLegacyApiService` 的 G1/G2/G3 服务，在分派动作之前先过网关。`Payment::notify` 例外（见「特例」）。

**3. 会员身份（(b) 类需要登录的动作）**

`LegacyUserAuthResolver` 独立于 v11 原生的 `UserAuth` 中间件与不透明令牌，直接按 v10 两条凭证解析出 v11 `user` 表里的会员：

- JWT Bearer 优先：`legacy.jwt_enabled` 为真、`legacy.jwt_secret` 长度不少于 32 字符、且请求带 `Authorization: Bearer <token>` 三者同时成立才走这条路径。校验 HS256 签名与 `exp`，取 `sub`（用户 id）与 `rnd`（与 `user.random` 用 `hash_equals` 比较）。**一旦走了 JWT 路径，校验失败就是游客，不再回落去看 Cookie。** 条件不成立（开关关、密钥太短、没带头）时整体落到 Cookie。
- Cookie 三件套回退：`user_id`、`user_name`、`user_check`，三值各做 `htmlspecialchars(urldecode(trim()))`；`user_id` 必须是纯数字；用户须 `status=1`；`user_check` 必须等于 `md5(<user.random>-<name>-<id>-)`（`hash_equals` 常量时间比较）。
- 游客不是错误：解析不出会员时返回空，由各动作自己决定是否要求登录，未登录的 `code` 因控制器而异（如 `1010 请先登录`、`1401 未登录`，以各动作表为准）。
- 登录与注册成功后签发 v10 Cookie（`user_id`、`user_name`、`group_id`、`group_name`、`user_check`、`user_portrait`，有效期 30 天）并重置 `user.random`；登出清空这六个 Cookie。

(a) 类里另外三个入口各用自己的凭证，不属于上面三种：

| 入口 | 凭证 | 配置键与出厂值 |
|---|---|---|
| `receive/<type>` | 查询参数 `pass`，与全局共享口令比对（`hash_equals`），口令长度不足 16 位一律拒绝 | `legacy.receive_status` 出厂关，`legacy.receive_pass` 安装/升级时随机生成 16 位 |
| `monitor/cron` | 参数 `token`，与令牌比对（`hash_equals`） | `legacy.monitor_cron_token` 安装/升级时随机生成 32 位；未配置或短于 16 字符一律 403 |
| `timming` | 无鉴权（照 v10），只受「任务是否到期」自然限流 | 无 |

### 特例

- `Payment::notify`（`api.php/payment/notify`）：支付网关服务端回调，`LegacyPaymentApiService::handle()` 对它直达 `notify()`，**绕过 `publicapi_*` 网关与登录**（v10 控制器构造函数的登录检查对它实际不该生效）。仍会经过 IP 封禁与维护模式这两层中间件。
- `index.php/payment/notify[/pay_type/<驱动>]`：v10 六个支付驱动下单时交给网关的 `notify_url`/`return_url`（v10 `application/common/extend/pay/Alipay.php:19-20` 等），落到 v10 `index` 模块 `Payment::notify()`。web 应用中间件 `app\web\middleware\LegacyIndexPaymentNotify` 按原始 URI 认领，**直接调用** `LegacyPaymentApiService::handle('notify', …)`——与 `api.php/payment/notify` 同一个方法，输出、验签、金额、幂等、失败字样完全相同；不 301。
  - 认领条件：原始路径以字面量 `index.php/` 开头；其后剥 URL 后缀（`legacy.url_html_suffix`），`legacy.pathinfo_depr` 与 `/` 都当分隔符（ThinkPHP 5 `Route.php:1225`、`:1283`，站长改过分隔符时网关仍按驱动写死的 `/` 回调）；控制器、动作转小写后恰好是 `payment`、`notify`。其余 `index.php/payment/*`、`index.php/<其它>` 不认领，照旧走 `index.php` 旧链接第三环。
  - 动作之后的分段两两配对成参数，与查询串、表单合并，路径参数优先；`pay_type` 也可以放在查询串或表单里。GET（浏览器 `return_url` 回跳）与 POST 都接，GET 回跳输出与 v10 相同的纯文本字样，没有单独的结果页。
  - 与 `api.php` 入口的区别：照 v10 `index` 控制器 `Base` 构造函数（`application/index/controller/Base.php:15-18`），大陆 IP 限制、站点关闭（返回 503 关闭页、不入账，网关稍后重试）、微信/QQ 内置浏览器引导对它生效；手机域名 302（`PcWapSwitch`，v11 才有）与 XSS 入参清洗不作用于它。
- `index.php/comment/<动作>`、`index.php/gbook/<动作>`：v10 前台评论、留言板交互（`home.js` 与基于它的第三方模板），落到 v10 `index` 模块 `Comment`、`Gbook` 控制器。web 应用中间件 `app\web\middleware\LegacyIndexSocial`（栈的最后一项，`XssInputFilter` 之后）按原始 URI 认领，解析规则同上面的 `payment/notify`；交给 `app\web\controller\LegacyIndexSocial`，写操作在 `app\common\service\social\LegacyIndexSocialService`（委托 `CommentService`、`GbookService`）。

  | 地址（任何方法） | v10 | 输出 |
  |---|---|---|
  | `comment/ajax`、`gbook/ajax` | `label_fetch('<控制器>/ajax',0,'json')` | 当前主题同名模板的 HTML 片段；带 `X-Requested-With: XMLHttpRequest` 时是该片段的 JSON 字符串（ThinkPHP 5 `default_ajax_return=json`）；主题没有该模板 404；不受 `content_list.ajax_page` 影响 |
  | `gbook/report` | `label_fetch('gbook/report')` | 当前主题 `gbook/report` 模板的 HTML（`{$param.name}` 等按 v10 `mac_param_url()` 转义） |
  | `comment/saveData`、POST `comment/index` | `Comment::saveData()` | `{"code":1,"msg":"感谢你的留言！"}`（审核开启「谢谢，我们会尽快审核你的留言！」）；1002 验证码错误（`comment.verify`，答案在 `verify`，会话同 #815 的 `mac_verify_sid`）、1003 需登录、1004 内容为空、1005 冷却中（`comment.timespan`）、1006 mid 不在 1/2/3/8/9/11/12、1007 敏感词、1001 参数错误（回复的父评论无效）。`comment_mid` 可写模块名（`vod` 等）或用 `mid`/`rid` 别名；游客署名恒为「游客」 |
  | `gbook/saveData`、POST `gbook/index` | `Gbook::saveData()` | 同上文案；参数 `gbook_rid` 可选，按 v10 `max(0, intval(...))` 写入 `gbook.rid`（PB 播放页报错用当前视频 id，普通留言缺省为 0；超出列范围 4294967295 的伪造值丢弃为 0）；1002、1003、1004（内容为空或被敏感词拒绝）、1005（`gbook.timespan`）；游客署名恒为「游客」 |
  | `comment/report` | `Comment::report()` | `{"code":1,"msg":"操作成功"}`；`id` 缺失 1001；同一身份 `comment.timespan` 秒内再举报 1002「您已参与过了！」 |
  | `comment/digg` | `Comment::digg()` | `{"code":1,"msg":"操作成功","data":{"comment_up":N,"comment_down":N}}`；`id`/`type` 缺失 1001；`type` 为 `up`/`down` 才计数，同一身份 `comment.timespan` 秒内再投 1002 |

  - 功能关闭（`comment.status`/`gbook.status` 为假）时，该控制器每个动作都是 200 纯文本 `comment is close`／`gbook is close`（v10 构造函数 `echo` 后 `exit`）。
  - GET 的 `comment/index`、`gbook/index` 不认领，照旧走 `index.php` 旧链接第三环（301 到 `/comment`、`/gbook`）。
  - 偏离（类别 1，无状态）：冷却、举报、顶踩窗口按会员 id／来源 IP 存 Valkey，不是 Cookie；`comment.timespan=0` 时 v10 种的是浏览器会话 Cookie，这里取 `api.php` 同一动作的窗口（举报 86400 秒、顶踩 30 秒）。会员识别先认 v10 Cookie／JWT，再认 v11 页面登录态。
  - 一次请求同时有多个错误时，mid 与「内容为空」先于图形码、登录判定（同 `api.php/comment/submit` 兼容层），返回的码可能与 v10 不同。
- `index.php/user/ajax_mall_goods`、`index.php/user/ajax_mall_orders`：v10 `index/controller/User.php:1046-1123`，web 路由直接登记
  （带或不带 `index.php` 前缀两条，FrankenPHP 与 nginx 的 pathinfo 不同，同 #818 的 `user/ulog_del`），GET。会员按 v11 页面登录态（Bearer 或页面 Cookie）
  识别，未登录 `{"code":1001,"msg":"未登录","list":[]}`。登录后输出 v10 `listData()` 整个返回 `{code:1,msg:"数据列表",page,pagecount,limit,total,list}`
  （`limit<20` 取 20）：商品行 `mall_goods_id/name/type/points/stock/status/sort` + 按类型的 `days`／`quota`／`card_money`+`card_points`，
  `type` 为 vip/card/download_quota 才筛选，排序 `sort asc, id desc`；订单行 `mall_order_id/…/mall_order_remarks/mall_order_delivery_arr/mall_order_snapshot_arr`，
  `id desc`，快照的 `ext` 去掉 `card_mode/role_no/role_pwd`；`mall_order_delivery_arr.card_pwd` 是解密后的口令（库里加密存储，）。
- `index.php/user/ajax_info`、`ajax_upgrade`、`ajax_ulog`、`ajax_buy_popedom`：v10 `index/controller/User.php:42-301, 776-786`，
  web 路由直接登记（带或不带 `index.php` 前缀两条），任何方法（v10 `MAC.Pop.Show` 用 POST 取片段）。会员按 v11 页面登录态识别。

  | 地址 | 游客 | 输出 |
  |---|---|---|
  | `ajax_info` | 302 到登录页（v10 构造函数） | 当前主题 `user/ajax_info` 片段（基本资料，数据同 `/user/info`） |
  | `ajax_upgrade` | 可访问 | `user/ajax_upgrade` 片段渲染后的 **JSON 字符串**（v10 `return json($html)`），内含会员组套餐与「确认」按钮 |
  | `ajax_ulog` | 302 到登录页 | `ac=set`：非 POST `{1001,参数错误}`；要 `X-Requested-With: XMLHttpRequest`，`Origin` 若有须同主机（同 `api.php` 的 CSRF 过渡），否则 `{1001,参数错误}`；参数 `mid/id/type/sid/nid`，其后与 `api.php/user/add_ulog` 同一实现（`id` 即 `rid`）。其它 `ac`：v10 `Ulog::listData()` 形状 `{code:1,msg:"数据列表",page,pagecount,limit,total,list}`，`mid`/`id`/`type` 大于 0 才过滤，`limit` 默认 10、上限 100（v11 收紧），行形状同 `api.php/user/get_ulog` |
  | `ajax_buy_popedom` | `{1001,未登录，请先登录}` | 非 POST `{1002,参数错误}`；CSRF 同上；`mid` 不是 1/2/12、`type` 不是 1/4/5 或缺 `id` → `{2001,参数错误}`；`mid=12` 漫画、`type=1` 文章、其余影片（4 播放、5 下载）；已购 `{1,您已经购买过此条数据，无需再次支付，请刷新页面重试！}`；积分不足 `{2002,对不起,查看此页面数据需要[N]金币，您还剩下[M]金币，请先充值！}`，下载额度兑换失败 `{2002,下载额度不足}`；其它失败 `{2003,对不起,更新用户金币信息失败，请刷新重试！}`；成功 `{code:1,msg:"保存成功!",ulog_id,info:{ulog_id}}`，额度兑换成功 `{1,已使用下载额度}` |
- `index.php/user/oauth?type=<provider>`、`index.php/user/logincallback/type/<provider>`：v10 `index/controller/User.php:331-412`，
  web 路由直接登记（带或不带 `index.php` 前缀两条；回调另收 `logincallback?type=<provider>` 形式），GET。
  - `oauth`：302 到 `GET /api/oauth/{provider}/authorize` 同一个授权地址（带一次性 `state`）；provider 未实现或凭据不全 → 302 `/user/login?oauth_error=oauth_provider_unsupported`。
  - `logincallback`：`code`、`state` 交给 `OAuthLoginService::callback()`（与 `GET /api/oauth/{provider}/callback` 同一个实现）。
    成功 302 `/user/index` 并下发会员页 Cookie（同原生回调的浏览器分支），失败 302 `/user/login?oauth_error=<错误码>`；缺 `code`/`state` 按 `validation_failed`。
    **已登录**（Bearer 或页面 Cookie 有效）时照 v10 改绑：该第三方身份原先绑在别的会员名下就改到当前会员，未绑过就绑给当前会员，已绑本人不变；
    不签发新 token，302 `/user/index`。照 v10 不检查原会员是否因此失去唯一登录方式。
  - 偏离：v10 无 `state`，v11 必须带（授权地址由 v11 生成，第三方原样带回）。v10 已绑本人时返回 `{"code":1001}` JSON，改绑成功返回 `{"code":1}` JSON，v11 都 302 到会员中心。
  - 授权地址里的 `redirect_uri` 就是这个旧回调地址（`{site.url}/index.php/user/logincallback/type/<provider>`），所以 v10 在 QQ 互联登记的回调地址升级后不用改。

  - 偏离（类别 3，v10 缺陷）：`ajax_buy_popedom` 内容不存在时 v10 返回 `[{"code":1002,…}]`（多包一层数组，模板读不到 `code`），这里返回 `{"code":1002,"msg":"获取失败"}`。
  - 偏离（类别 2，非法输入收紧，同 ）：按集/页/话计价时 `sid`/`nid` 不指向真实存在的集/页/话 → `{2001,参数错误}`（v10 照样扣分并写一条无效坐标记录）。
  - 要价为 0 时不写购买记录，回「已购」那条（v10 扣 0 分照写一条 ulog）。
- `Wechat`：不经分发器，直接走原生 `GET/POST wechat` 路由；是否响应由 `weixin.status` 决定（关闭时输出纯文本 `closed`）。
- `Timming`：路径 `api.php/timming[/index]`，无鉴权；`name` 参数缺省时对全部到期的自定义定时任务逐一认领，带 `name` 时只处理该任务；不支持 `enforce=1`。响应是纯文本（`text/plain`）。
- `Monitor`：路径 `api.php/monitor/cron`，令牌 `token` 经 `hash_equals` 比对。令牌未配置或短于 16 字符回 HTTP 403 `{"code":0,"msg":"monitor cron_token not configured"}`；令牌不匹配回 HTTP 403 `{"code":0,"msg":"forbidden"}`；通过后照 v10 按阶段执行（55 秒闸门、各阶段到期间隔），回 `{"code":1,"msg":"ok","data":{"took_ms":…,"stages":{…},"errors":…}}`，闸门内重复调用回 `msg=skipped`、`stages=["locked"]`（这里是 `data` 键，不是 `info`；详见下文「`monitor`」，）。

### `status` 关闭时的输出与判断顺序

下表中「先」到「后」就是实际判断顺序，不能颠倒（颠倒会把「功能没开」误报成「你没权限」）。

| 入口 | 判断顺序与对应输出 |
|---|---|
| `provide/<type>` | 先 `legacy.provide_status_<type>` 关闭，输出纯文本 `closed`（HTTP 200）；再 `provide_charge_<type>` 开启且 IP 不在 `provide_auth_<type>`（含 127.0.0.1 恒放行），输出纯文本 `域名未授权`（HTTP 200）；通过后才处理参数 |
| `receive/<type>` | 先 `legacy.receive_status` 关闭，输出 JSON `{"code":3001,"msg":"接口关闭err"}`；再 `pass` 与 `legacy.receive_pass` 不相等，输出 `{"code":3002,"msg":"非法使用err"}`；最后口令长度小于 16，输出 `{"code":3003,"msg":"安全起见入库密码必须大于等于16位"}`。注意口令相等判断在长度判断之前：口令未配置且请求未带 `pass` 时两个空串相等，落到 3003；请求带了 `pass` 则是 3002 |
| (b) 类 | 先 `legacy.publicapi_status` 关闭，输出纯文本 `closed`；再 `publicapi_charge` 开启且 IP 不在 `publicapi_auth`，输出纯文本 `域名未授权`；再按动作分派（未知动作回 `{"code":404,"msg":"未找到该动作"}`）；最后各动作自己的登录、参数校验与业务失败。`Payment::notify` 跳过前两步与登录 |
| `monitor/cron` | 无 `status` 开关；先令牌未配置或过短（403），再令牌不匹配（403） |
| `timming` | 无 `status` 开关、无鉴权 |
| `wechat` | 原生路由：`weixin.status` 关闭输出纯文本 `closed`，不做签名校验 |

`provide` 与 (b) 类网关的纯文本输出（`closed`、`域名未授权`）Content-Type 为 `text/plain; charset=utf-8`，HTTP 状态码为 200。

### 响应方言

旧入口的响应不套 v11 的 `status`、`data`、`trace_id` 信封，错误码也不进 `ErrorCode` 枚举，全部是 v10 字面量。

**(a) 类 `provide`**（v10 `Provide` 家族方言）

- JSON：`{"code":1,"msg":"","page":<页码>,"pagecount":<总页数>,"limit":<每页条数>,"total":<总数>,"list":[...]}`，其中 `page`、`pagecount`、`limit`、`total` 均为整数。`ac=list`（默认）时追加 `class`（分类列表数组，每项含 `type_id`、`type_pid`、`type_name`），`ac=videolist` 与 `ac=detail`（rich 模式，输出整行列）不带 `class`。
- XML：只有 `vod` 与 `manga` 在 `at=xml` 时输出 XML（根为 `<rss>`，其下 `<list page= pagecount= pagesize= recordcount=>`，条目标签统一 `<video>`）；`art`、`actor`、`role`、`website` 忽略 `at`，仍输出 JSON。
- 失败：开关或白名单拒绝是上节的纯文本，不是 JSON。

**(a) 类 `receive`**：`{"code":<数字>,"msg":"<文案>"}`。成功 `code` 为 1；入口校验失败为 2001 到 2003（`receive/comment` 另有 2004）；鉴权类为 3001 到 3003；入库过程其它失败为 1001。

**(b) 类（v10 `PublicApi` 家族方言）**

- 成功：`{"code":1,"msg":"<文案>","info":{...}}`；`info` 为空时省略该键。失败：`{"code":<数字>,"msg":"<文案>"}`，参数校验失败固定为 `{"code":1001,"msg":"参数错误: <校验器消息>"}`。
- 列表有六种形状，逐动作以各控制器表为准：
  1. `info` 内含 `offset`、`limit`、`total`、`rows`（offset 与 limit 分页，`rows` 数组）：`vod/get_list`、`art/get_list`、`actor/get_list`、`role/get_list`、`topic/get_list`、`website/get_list`、`link/get_list`、`gbook/get_list`、`user/get_list`；
  2. 顶层 `{"code":1,"msg":"<数据列表或获取成功>","page":..,"pagecount":..,"limit":..,"total":..,"list":[...]}`（v10 模型 `listData()` 的整个返回值，page 与 limit 分页）：`manga/get_list`、`live/get_list`、`share/history`、`dynamics/feed`、`dynamics/user_dynamics`、`follow/following`、`follow/fans`、各控制器的 `suggest`；
  3. 把第 2 种整体再嵌进 `info`（v10 怪癖，内层仍带 `code`、`msg`）：`cash/get_list`、`order/get_list`、`payment/get_cards`；
  4. `info` 内含 `page`、`limit`、`total`、`pagecount`、`list`、`rows`（`list` 与 `rows` 内容相同，个别另带 `unread`）：`user/get_ulog`、`user/get_plog`、`user/get_orders`、`user/get_notify_list`；
  5. `info` 内含 `offset`、`limit`、`total`、`page`、`pagecount`、`rows`：`comment/get_list`；`danmaku/get_list` 的 `info` 只含 `total`、`rows`；
  6. `live/get_category` 为 `{"code":1,"msg":"获取成功","list":[...]}`。
- 以 `data` 键代替 `info` 的动作以代码为准，已核实的有：`user/ajax_upgrade_data`、`user/upgrade_order_create`、`update_hits`、`digg`、`update_score`（Vod、Art、Manga 等经 `LegacyContentInteraction`）、`comment/digg`、`config/get_extra_var`（`msg` 为未翻译的键名 `api/get_ok`）、`danmaku/dplayer`。
- `danmaku/dplayer` 与 `danmaku/send` 沿用 DPlayer 协议：成功 `code` 为 0（`{"code":0,"data":[...]}`、`{"code":0,"msg":"保存成功!"}`），失败与空数据 `code` 为 1。
- `index` 动作：v10 是空方法，应答 HTTP 200、空响应体（`Content-Type` 为 `text/html`）。
- JSON 编码用框架默认（保留中文，不转义斜杠）；`config` 控制器按 v10 另加 `JSON_UNESCAPED_SLASHES`。

### 站点关闭（维护模式）时旧入口的行为

依据：；v10 `application/api/controller/Base.php` 里站点关闭分支是空块，没有输出也没有退出，API 控制器照常执行动作，只有前台页面显示关闭页。v11 对应：

- 站点配置 `site.maintenance` 为真时，`MaintenanceMode` 对原生 `/api/*` 抛 503（失败信封，文案取 `close_reason`，空则取默认文案 `error.site_maintenance`）；web 页面返回 503 HTML。后台不受影响。
- 旧入口：`LegacyApiRoute::claims()` 为真的路径（分发器会处理的 `api.php/...`，加上恰好无后续段的 `api.php/wechat`）在关站时**照常工作**，响应与开站时一致。
- 放行依据是认领判定，不是 `api.php` 前缀：分发器不认领的路径（`api.php/site`、裸 `api.php/user`、`api.php/provide/unknown`、`api.php/timming/foo`、`api.php/monitor/xxx`、`api.php/wechat/extra`）关站时仍是 503。
- 原生 `/api/*`（含原生 `/api/wechat`）关站时仍是 503；原生豁免清单（`captcha`、`admin-login-bg`、`robots`、`trade/pay/notify/`、`ingest/`）不变。
- `index.php/payment/notify[/...]`不是 `api.php` 入口，照 v10 `index` 模块关站时返回 503 关闭页，见「特例」。

### 动作数核对口径

- 控制器：32 个（`user`、`user_pm`、`auth`，加 G1 的 11 个、G2 的 8 个、G3 的 6 个、(c) 类的 4 个；`auth` 含  的 `jwt` 与  的 `me`、`permission`）。
- v10 动作：181 个（设计文档第 4.1 节的逐控制器点数 165 个，含各自的 `index` 空壳；加 `Auth` 的 3 个，加 (c) 类 `ulog` 7、`recommend` 1、`analytics` 4、`index` 1，`ulog` 与 `index` 含 v10 的空 `index`）。
- 各服务 `match ($action)` 臂合计 186，等式 `186 = 181 - 1 + 6` 成立：减 1 是 `Payment::notify` 不经 `match`（由 `LegacyPaymentApiService::handle()` 单独覆盖）；加 6 是 v11 为 `Cash`、`Coupon`、`Order`、`Seckill`、`Task`、`Payment` 补的空 `index`（v10 无此动作）。
- 本次逐文件数过各服务 `match` 臂，实数如下，合计与等式相符：

| 分组 | 控制器与臂数 | 小计 |
|---|---|---|
| G0 | `user` 30，`user_pm` 5，`auth` 3 | 38 |
| G1 | `vod` 17，`art` 10，`manga` 6，`actor` 5，`role` 5，`topic` 5，`website` 4，`live` 4，`type` 5，`search` 2，`config` 5 | 68 |
| G2 | `link` 2，`comment` 5，`gbook` 4，`danmaku` 5，`chatroom` 4，`follow` 8，`share` 3，`dynamics` 3 | 34 |
| G3 | `task` 7，`coupon` 3，`seckill` 4，`cash` 6，`order` 5，`payment` 8（不含 `notify`） | 33 |
| (c) | `ulog` 7，`recommend` 1，`analytics` 4，`index` 1 | 13 |
| 合计 | 32 个控制器 | 186 |

- 契约文档按控制器列的动作行共 187 行：186 个 `match` 臂加 `payment` 的 `notify` 一行；其中 6 行是 v11 补的空 `index`，其余 181 行对应 v10 动作。

#### 发现

- 设计文档 §3.7 的配置键表已落后于代码：`legacy` scope 现有键远多于该表（另有 `typefilter_<type>`、`pagesize_<type>`、`detail_inc_hits`、`from_vod`、`receive_type_map_<type>`、`receive_type_fuzzy`、`monitor_cron_token`、`player_sort`、`encrypt`、`search_hot`、`extra_var`），且两处默认值与表不符：`receive_status` 表中写 `true`，代码是 `false`（v10 出厂 `interface.status` 为 0，代码注释说明已改正）；`url_html_suffix` 表中写 `html`，代码是 `html|htm|shtm|shtml|xml`（v10 出厂值）。以代码为准。
- `LegacyApiRoute::parse()` 要求 `api.php` 之后紧跟的字符等于 `legacy.pathinfo_depr`：depr 为 `-` 时认领的是 `api.php-provide-vod`，而 `api.php/provide/vod` 不再被认领（测试 `LegacyApiRouteTest` 钉死了这一点）。`index.php` 旧链接解析则明确「前缀分隔符永远是 `/`，与 `pathinfo_depr` 无关」。两处口径不一致；v10 里 `api.php` 与 pathinfo 之间的 `/` 是服务器层的 PATH_INFO 分隔，`pathinfo_depr` 只分隔 pathinfo 内部，`api.php` 一侧疑似应与 `index.php` 一致（无法在本仓库核对 v10 源码，仅标出）。出厂值是 `/`，只对改过分隔符的站点有影响。
- 设计文档第 0、1 节与 §4.3 的「Vod 17 个动作」与 §16.1「Vod 18 个公开方法，index 加 17 个数据动作」自相矛盾：`LegacyVodApiService` 类文档沿用后一种说法，但 `match` 里只有 17 臂（`index` 加 16 个数据动作），G1 合计 68 与 165 的口径一致，而 §16.1 的 69 对不上。v10 源码不在本仓库，无法判定是设计文档点数有误还是 v11 漏了一个 `Vod` 动作，需要对照 v10 `Vod` 控制器确认。
- `LegacyApiEnvelope::dataEnvelope()` 的类文档称 `User` 控制器只有两个动作用 `data` 键，但同一方法还被 `update_hits`、`digg`、`update_score`、`comment/digg` 使用，另有 `config/get_extra_var` 与 `danmaku/dplayer` 经 `raw()` 输出 `data` 键。类文档表述过窄，以代码为准（见「响应方言」）。
- `LegacyProvideService` 读取参数用 `$request->get()`（只读查询串，路径参数经分发器合并后可见），而 `LegacyReceiveService` 与 `LegacyTimmingService`、`LegacyMonitorCronService` 用 `$request->param()`（含表单）。若 v10 `Provide` 同样读合并后的 `param`（设计文档称 `$this->_param`），则 POST 表单传给 `provide` 的参数在 v11 被忽略；未能在本仓库核对 v10 源码，仅标出。
- v10 只有 `POST api.php/auth/jwt` 签发 JWT，`api.php/user/login` 只写 Cookie；v11 已照此实现，`legacy.jwt_ttl`、`legacy.jwt_iss` 由 `LegacyUserAuthResolver::issueJwt()` 消费。
- 设计文档 §4.5 曾把 (c) 类五个控制器（`analytics`、`auth`、`index`、`recommend`、`ulog`）定为不认领，其路径剥掉 `api.php` 后会误命中原生同名端点（`api.php/auth/me` 落到原生 `GET /api/auth/me`，按 v11 信封作答）；现已全部认领，v10 主题脚本拿到的是 v10 方言。

## (a) 类端点

(a) 类是 v10 `api.php` 下不挂会员网关（`PublicApi`）的五个控制器：`provide`、`receive`、`wechat`、`timming`、`monitor`。它们的响应形状是外部协议常量（供应与接收的 `code`／`msg` 字面量、纯文本 `closed` 等），不经 v11 的 `ApiResponse`／`ErrorCode`／`lang()` 机制，也不登记进错误码枚举。

**统一分流**：`api.php/<控制器>/...` 由 `api` 应用最外层中间件 `app\api\middleware\LegacyApiPhpDispatch` 按原始请求 URI 认领（认领判定只有一份，在 `app\common\util\LegacyApiRoute`），不是声明式路由；不认领的路径原样放行到原生 `/api/*` 路由。路径解析规则（`app\common\util\LegacyPathinfo`，照 v10 ThinkPHP 5 PATHINFO）：

- 控制器段转小写；两端分隔符去掉；URL 后缀在整段路径末尾一次性剥离（后缀候选读 `legacy.url_html_suffix`，出厂 `html`、`htm`、`shtm`、`shtml`、`xml` 五个，空串表示接受任意后缀）；分隔符读 `legacy.pathinfo_depr`（出厂 `/`，空串按 `/`）。
- 控制器（及 `provide`／`receive` 的类型段、`timming` 的 `index`、`monitor` 的 `cron`）之后的剩余分段按「参数名／参数值」两两配对成参数，落单的尾随分段丢弃，同名后者覆盖前者；路径参数与查询串、表单字段合并时路径参数优先级最高（v10 `Request::param()` 的合并顺序）。
- 认领条件：`provide`、`receive` 首段须是 `vod`、`art`、`actor`、`role`、`website`、`manga` 之一（`receive` 另认 `comment`，v10 `Receive::comment()`；`provide/comment` 在 v10 是空方法，不认领）；`timming` 无后续段或首段为 `index`；`monitor` 首段须为 `cron`。不满足的（如 `api.php/provide/unknown`、`api.php/timming/foo`、`api.php/monitor/xxx`）落到同 pathinfo 的原生路由。
- 请求方法不限制（GET、POST 均可进入）。
- 维护模式（`site_status` 关闭）：已被认领的 `api.php/...` 路径以及恰好 `api.php/wechat` 关站期间照常工作；原生 `/api/*`（含原生 `/api/wechat`）仍返回 503（偏离编号 D12，已改回 v10）。五个端点都适用，下文各节不再重复。

### `provide`

- **路径与方法**：`api.php/provide/<type>`，`<type>` 为 `vod`、`art`、`actor`、`role`、`website`、`manga`；方法不限，但服务只读查询串（以及路径参数；有路径参数时表单字段会被一并并入），不读请求体。
- **v10 对应**：`application/api/controller/Provide.php` 的 `vod()`、`art()`、`actor()`、`role()`、`website()`、`manga()` 及 `vod_json()`／`vod_xml()`／`manga_json()`／`manga_xml()`。
- **鉴权**（判断顺序固定，先开关后白名单）：
  1. `legacy.provide_status_<type>` 为假：纯文本 `closed`。出厂 `true`。
  2. `legacy.provide_charge_<type>` 为真时做 IP 白名单：客户端 IP（`ClientIp::resolve`）须在 `legacy.provide_auth_<type>`（`#` 分隔的域名或 IP，域名经 `gethostbyname()` 解析后比较）之内，`127.0.0.1` 恒放行；不在白名单：纯文本 `域名未授权`。`provide_charge_<type>` 出厂 `false`（默认公开）。
  3. 没有 `key`／`token` 类参数，与原生 `GET /api/provide/*` 的 bearer token 模型互不相干；两套配置（`legacy.*` 与 `provide.*`）互相独立。
- **请求参数**（逐字取自 `LegacyProvideService::handle()`）：

| 参数 | 类型 | 必填 | 默认 | 范围与语义 | 适用类型 |
|---|---|---|---|---|---|
| `ac` | string | 否 | `list` | vod 的 `videolist`、`detail` 触发 rich 模式（两者输出相同）；art、actor、role、website、manga 只有 `detail` 触发 rich，`videolist` 与缺省同为列表模式（列表字段加 `class`，照 v10，）；其它任何值按 `list` | 全部 |
| `pg` | int | 否 | `1` | `max(1, (int)值)` | 全部 |
| `pagesize` | int | 否 | `legacy.pagesize_<type>`（出厂 `20`） | 仅 vod、manga 读取：正整数时取 `min(值, 100)`，否则用配置值；其余四种类型忽略请求参数，只用配置值（配置下限 1，无上限） | vod、manga |
| `ids` | string | 否 | 无 | 逗号分隔，只保留纯数字项，`id IN (...)`；没有有效项则忽略；非字符串（数组形态）忽略 | 全部 |
| `t` | int | 否 | 无 | `0`／空视为未传；`legacy.typefilter_<type>` 为空，或 `t` 精确命中白名单，才按 `type_id = t` 过滤，否则忽略（不报错） | 除 role 外（role 无分类维度，忽略） |
| `h` | int | 否 | 无 | 纯数字且非 `0`；`updated_at > 下界` 且 `updated_at < 明天零点`；下界 vod、manga 是「现在 - h 小时」，art、actor、role、website 是「现在 - h 小时」所在那一天的零点（照 v10 `Provide.php:63,377,488,600,705,881`，） | 全部 |
| `wd` | string | 否 | 无 | 非空字符串（`0` 视为未传），`name LIKE %wd%`（演员、角色、网址的名称列同为 `name`） | 全部 |
| `isend` | string | 否 | 无 | 出现即过滤：值为 `1` 取 `is_end = 1`，其它值取 `is_end = 0` | 仅 vod |
| `year` | string | 否 | 无 | `YYYY` 单年；或 9 字符 `YYYY-YYYY` 区间（起大于止则对调，起夹到不小于 1900，止夹到不大于当年加 3，夹取后起大于止则忽略）；其它形态忽略 | 仅 vod |
| `sort_direction` | string | 否 | `desc` | 不区分大小写等于 `asc` 取升序，其它取降序；排序键固定 `updated_at`、`id` | 仅 vod（其余类型恒降序） |
| `from` | string | 否 | 无 | `legacy.from_vod` 非空时恒定生效、请求值被完全忽略；`legacy.from_vod` 为空时请求值长度不小于 2 才在本次请求内临时生效（不写回配置）；逗号分隔播放分组名；生效时整行排除（`vod_play_source.flag LIKE %名%` 无命中则结果为空），并把 `vod_play_from`／`vod_play_server`／`vod_play_note`／`vod_play_url` 按分组收窄 | 仅 vod |
| `at` | string | 否 | 无 | 值为 `xml` 且类型是 vod 或 manga 才输出 XML；其它类型、其它值一律输出 JSON | vod、manga |

  固定行为：不按状态过滤，状态由 `legacy.datafilter_<type>` 决定（出厂 `status=1`，同 v10 `<t>_status=1`；清空则含停用内容，）；vod、art、manga 排除回收站（`recycled_at` 非空）；vod、manga 在 `legacy.typefilter_<type>` 非空时无条件按 `type_id IN 白名单` 收窄列表，art、actor、website 不收窄（白名单只影响 `t` 是否生效与 `class` 列表）；六种类型都会应用 `legacy.datafilter_<type>`（受限语法，`LegacyDataFilterParser` 参数化重建，不透传原始 SQL）；`ac=detail` 且 `ids` 是单个纯数字、`legacy.detail_inc_hits` 为真（出厂 `true`）、类型为 vod 时，给该影片点击加 1（经 `VodCounterService::hitTotal`，不看影片是否存在或启用）。

- **成功响应（JSON）**：HTTP 200，`Content-Type` 为 JSON，字符不转义 Unicode。

  `{"code":1,"msg":"","page":<int>,"pagecount":<int>,"limit":<int>,"total":<int>,"list":[...]}`，非 rich 模式（`ac` 不是 `videolist`／`detail`）另有 `class`：`[{"type_id":<int>,"type_pid":<int>,"type_name":"<string>"}]`（该类型分类树中命中 `legacy.typefilter_<type>` 的分类，含停用分类，同 v10；role 恒为 `[]`）。`code` 恒为 `1`，`msg` 恒为空串；没有 `code` 大于 1 的错误形态。`pagecount` 为整数。

  播放与章节串：vod rich 的 `vod_play_from`／`vod_play_server`／`vod_play_note`／`vod_play_url`、`vod_down_*` 是 `$$$` 分隔的原串，`from` 生效时 `vod_play_from` 改用 `,` 拼；vod 列表模式 `vod_play_from` 用 `,`。manga 的 `manga_chapter_from` 两种模式都是 `$$$` 原串（取 `manga.chapter_from`），rich 的 `manga_chapter_url` 是 `章节名$图1,图2#…`（章节 `url` 为空时由 `pages` 图片清单用 `,` 拼）。

  输出过滤：JSON 与 XML 输出里的 `{:`、`<script`、`<iframe`、`<frameset`、`<object`、`onerror` 不区分大小写换成 `*`，数字值不变（`app\common\util\LegacyFilterTags`）。
- **成功响应（XML）**：`at=xml`（仅 vod、manga），HTTP 200，`Content-Type` 为 XML。结构 `<rss version="5.1"><list page= pagecount= pagesize= recordcount=>…</list>[<class><ty id="…">分类名</ty>…</class>]</rss>`，`<class>` 仅非 rich 模式输出；条目标签统一 `<video>`（manga 也是）：
  - 公共子节点：`<last>`（更新时间）、`<id>`、`<tid>`、`<name>`（CDATA）、`<type>`（CDATA）。
  - vod 非 rich：`<dt>`（CDATA；`from` 生效时原样输出该生效值本身，否则输出未收窄的 `vod_play_from`）、`<note>`；vod rich：`<pic>`、`<lang>`、`<area>`、`<year>`、`<state>`（取 `vod_serial`，不是 `vod_state`）、`<note>`、`<actor>`、`<director>`、`<dl>`（每个播放分组一个 `<dd flag="分组名">` CDATA 播放串）、`<des>`。
  - manga 非 rich：`<dt>`（`manga_chapter_from`，`$$$` 换成 `,`）、`<note>`；manga rich：`<pic>`、`<lang>`／`<area>`／`<year>` 恒空、`<state>`（取 `manga_serial`）、`<note>`、`<actor>`／`<director>` 恒空、`<des>`，没有 `<dl>`。
- **失败响应**（全部是纯文本，没有 JSON 错误信封）：

| 条件 | HTTP | 响应体 | Content-Type |
|---|---|---|---|
| `legacy.provide_status_<type>` 为假 | 200 | `closed` | `text/plain; charset=utf-8` |
| 启用白名单且客户端 IP 不在白名单 | 200 | `域名未授权` | `text/plain; charset=utf-8` |
| 类型不在六种之内（服务层兜底；经分发器认领的路径不会到达，实际落到原生路由） | 404 | `closed` | `text/plain; charset=utf-8` |

- **偏离编号**：D12（关站期间放行）；D101（§18.3 末尾那组 D101，`t` 与 `legacy.typefilter_<type>` 比较用精确匹配，v10 是 `strpos` 子串匹配，只在传白名单之外的非正常 `t` 时有差别，见设计 §12.2）。设计 §12.3（`pagesize`）、§12.4（`h` 上界）、§12.5 与 §13.1（`from` 持久配置与整行排除）记录的早期差距已补齐，现按 v10 行为。`*_tag`、`*_class`、`*_rel_*` 从 `content_tag`／`content_class`／`content_relation` 还原（逗号串，同 v10，）。vod、manga 的 JSON `class` 只列本类型分类（v10 `vod_json`／`manga_json` 列出全部模块的分类，偏离类 3）。
- **图片地址**：`<type>_pic` 主图以 `mac:` 开头时换成协议——`legacy.imgurl_<type>` 以 `https` 开头取 `https:`，否则取 `upload.protocol`；
  非空且不以 `http`、`//` 开头时拼 `legacy.imgurl_<type>` 前缀（`/` 开头也拼）。`imgurl_<type>` 为空时相对路径仍补成绝对地址（`upload/` → 对象存储地址，其它拼站点地址；
  v10 原样输出相对路径，偏离类 1：`upload/` 文件已迁到对象存储）。其它图片字段（`*_pic_thumb` 等）不拼 `imgurl`，`mac:` 按 `upload.protocol` 替换，相对路径补绝对地址。
- **整页缓存**：`legacy.cachetime_<type>` 秒数大于 0 时，按全部请求参数（`md5(http_build_query)`）缓存整段输出（JSON 或 XML），
  内容修改不失效；开关与授权判断在读缓存之前；影片 `ac=detail` 的点击加 1 在缓存之外，命中缓存也计数。缓存域 `legacy_provide`，后台「清除缓存」失效。
- **v11 对应 Service**：`app\common\service\provide\LegacyProvideService::handle()`；XML 由 `LegacyProvideXmlRenderer::render()`；字段映射 `LegacyProvideFieldMap`；白名单 `app\common\util\LegacyDomainAuth::isAuthorized()`；过滤条件 `app\common\util\LegacyDataFilterParser`；配置 `ConfigService` 的 `legacy` scope。

**六种内容类型的差异**

| 类型 | 数据表（分类 mid） | `t`／分类白名单 | 请求 `pagesize` | `at=xml` | vod 专属参数 | light 字段（`ac=list`） |
|---|---|---|---|---|---|---|
| `vod` | `vod`（1） | 支持；`legacy.typefilter_vod` 非空时无条件收窄列表 | 支持（`min(值, 100)`） | 支持 | `isend`、`year`、`sort_direction`、`from` 全部生效；`detail_inc_hits` | `vod_id`、`type_id`、`type_name`、`vod_name`、`vod_en`、`vod_time`、`vod_remarks`、`vod_play_from`（共 8 个） |
| `art` | `art`（2） | 支持；白名单只在带 `t` 时参与 | 忽略，只用配置值 | 忽略（恒 JSON） | 忽略 | `art_id`、`type_id`、`type_name`、`art_name`、`art_en`、`art_time`、`art_author`、`art_from`、`art_remarks`、`art_pic`（共 10 个） |
| `actor` | `actor`（8） | 支持；白名单只在带 `t` 时参与 | 忽略 | 忽略 | 忽略 | `actor_id`、`type_id`、`type_name`、`actor_en`、`actor_name`、`actor_area`、`actor_time`、`actor_alias`、`actor_sex`、`actor_pic`（共 10 个） |
| `role` | `role`（无分类树） | 无（忽略 `t`，无 `legacy.typefilter_role`，`class` 恒 `[]`） | 忽略 | 忽略 | 忽略 | `role_id`、`role_name`、`role_rid`、`role_en`、`role_actor`、`role_time`、`role_pic`、`douban_id`、`vod_name`、`vod_director`（共 10 个，后三个由所属影片联表取得，list 与 rich 都有；没有 `type_id`／`type_name`） |
| `website` | `website`（11） | 支持；白名单只在带 `t` 时参与 | 忽略 | 忽略 | 忽略 | `website_id`、`type_id`、`type_name`、`website_name`、`website_en`、`website_time`、`website_area`、`website_lang`、`website_pic`（共 9 个） |
| `manga` | `manga`（12） | 支持；`legacy.typefilter_manga` 非空时无条件收窄列表 | 支持（`min(值, 100)`） | 支持（XML 下 `<dt>` 取 `manga_chapter_from`） | 忽略 | `manga_id`、`type_id`、`type_name`、`manga_name`、`manga_en`、`manga_time`、`manga_remarks`、`manga_chapter_from`（共 8 个） |

rich 模式（vod 为 `ac=videolist`／`detail`，其余为 `ac=detail`）在 light 字段之外追加下列键（按源码 `format*()` 的输出顺序；时间类字段为 Unix 时间戳整数，图片类字段补全站点域名）：

| 类型 | rich 追加键 |
|---|---|
| `vod`（80 个） | `type_id_1`、`group_id`、`vod_sub`、`vod_status`、`vod_audit_remark`、`vod_letter`、`vod_color`、`vod_tag`、`vod_class`、`vod_pic`、`vod_pic_thumb`、`vod_pic_slide`、`vod_pic_original`、`vod_pic_screenshot`、`vod_actor`、`vod_director`、`vod_writer`、`vod_behind`、`vod_blurb`、`vod_pubdate`、`vod_publish_time`、`vod_total`、`vod_serial`、`vod_tv`、`vod_weekday`、`vod_area`、`vod_lang`、`vod_year`、`vod_version`、`vod_state`、`vod_author`、`vod_jumpurl`、`vod_tpl`、`vod_tpl_play`、`vod_tpl_down`、`vod_isend`、`vod_lock`、`vod_level`、`vod_copyright`、`vod_points`、`vod_points_play`、`vod_points_down`、`vod_hits`、`vod_hits_day`、`vod_hits_week`、`vod_hits_month`、`vod_duration`、`vod_up`、`vod_down`、`vod_score`、`vod_score_all`、`vod_score_num`、`vod_time_add`、`vod_time_hits`、`vod_time_make`、`vod_recycle_time`、`vod_trysee`、`vod_douban_id`、`vod_douban_score`、`vod_reurl`、`vod_rel_vod`、`vod_rel_art`、`vod_pwd`、`vod_pwd_url`、`vod_pwd_play`、`vod_pwd_play_url`、`vod_pwd_down`、`vod_pwd_down_url`、`vod_content`、`vod_play_server`、`vod_play_note`、`vod_play_url`、`vod_down_from`、`vod_down_server`、`vod_down_note`、`vod_down_url`、`vod_plot`、`vod_plot_name`、`vod_plot_detail`、`vod_share_count` |
| `art`（38 个） | `type_id_1`、`group_id`、`art_sub`、`art_status`、`art_letter`、`art_color`、`art_tag`、`art_class`、`art_pic_thumb`、`art_pic_slide`、`art_pic_screenshot`、`art_blurb`、`art_jumpurl`、`art_tpl`、`art_level`、`art_lock`、`art_points`、`art_points_detail`、`art_up`、`art_down`、`art_hits`、`art_hits_day`、`art_hits_week`、`art_hits_month`、`art_time_add`、`art_time_hits`、`art_time_make`、`art_recycle_time`、`art_score`、`art_score_all`、`art_score_num`、`art_rel_art`、`art_rel_vod`、`art_pwd`、`art_pwd_url`、`art_title`、`art_note`、`art_content` |
| `actor`（33 个） | `type_id_1`、`actor_status`、`actor_lock`、`actor_letter`、`actor_color`、`actor_blurb`、`actor_remarks`、`actor_height`、`actor_weight`、`actor_birthday`、`actor_birtharea`、`actor_blood`、`actor_starsign`、`actor_school`、`actor_works`、`actor_tag`、`actor_class`、`actor_level`、`actor_time_add`、`actor_time_hits`、`actor_time_make`、`actor_hits`、`actor_hits_day`、`actor_hits_week`、`actor_hits_month`、`actor_score`、`actor_score_all`、`actor_score_num`、`actor_up`、`actor_down`、`actor_tpl`、`actor_jumpurl`、`actor_content` |
| `role`（22 个） | `role_status`、`role_lock`、`role_letter`、`role_color`、`role_remarks`、`role_sort`、`role_level`、`role_time_add`、`role_time_hits`、`role_time_make`、`role_hits`、`role_hits_day`、`role_hits_week`、`role_hits_month`、`role_score`、`role_score_all`、`role_score_num`、`role_up`、`role_down`、`role_tpl`、`role_jumpurl`、`role_content` |
| `website`（34 个） | `type_id_1`、`website_sub`、`website_status`、`website_letter`、`website_color`、`website_lock`、`website_sort`、`website_jumpurl`、`website_pic_screenshot`、`website_logo`、`website_level`、`website_hits`、`website_hits_day`、`website_hits_week`、`website_hits_month`、`website_time_add`、`website_time_hits`、`website_time_make`、`website_time_referer`、`website_score`、`website_score_all`、`website_score_num`、`website_up`、`website_down`、`website_referer`、`website_referer_day`、`website_referer_week`、`website_referer_month`、`website_tag`、`website_class`、`website_remarks`、`website_tpl`、`website_blurb`、`website_content` |
| `manga`（47 个） | `type_id_1`、`group_id`、`manga_sub`、`manga_status`、`manga_letter`、`manga_color`、`manga_from`、`manga_author`、`manga_tag`、`manga_class`、`manga_pic`、`manga_pic_thumb`、`manga_pic_slide`、`manga_pic_screenshot`、`manga_blurb`、`manga_jumpurl`、`manga_tpl`、`manga_level`、`manga_lock`、`manga_points`、`manga_points_detail`、`manga_up`、`manga_down`、`manga_hits`、`manga_hits_day`、`manga_hits_week`、`manga_hits_month`、`manga_time_add`、`manga_time_hits`、`manga_time_make`、`manga_score`、`manga_score_all`、`manga_score_num`、`manga_rel_manga`、`manga_rel_vod`、`manga_pwd`、`manga_pwd_url`、`manga_content`、`manga_serial`、`manga_total`、`manga_chapter_url`、`manga_last_update_time`、`manga_age_rating`、`manga_orientation`、`manga_is_vip`、`manga_copyright_info`、`manga_recycle_time` |

### `receive`

- **路径与方法**：`api.php/receive/<type>`，`<type>` 同上六种（另有 `comment`）；方法不限。裸 `api.php/receive` 与 `api.php/receive/index`（v10 `index()` 空动作）鉴权通过后回 HTTP 200 空响应体，鉴权失败同下表 3001／3002／3003。参数经 `$request->param()` 读取（查询串、表单、路径参数合并），协议是单条、字段直接铺在请求顶层（不是 JSON 数组）。
- **v10 对应**：`application/api/controller/Receive.php` 与 `application/common/model/Collect.php`（`vod_data()`、`actor_data()`、`role_data()`、`website_data()` 等）。
- **鉴权**（顺序固定）：
  1. `legacy.receive_status` 为假：`3001`。出厂 `false`（旧入口默认关闭，站长须显式开启）。
  2. `pass` 与 `legacy.receive_pass` 用 `hash_equals()` 比较不等：`3002`。
  3. `legacy.receive_pass` 的字节长度小于 16：`3003`（未配置时两个空串相等，落到这一步，等价「未配置即拒绝」）。`legacy.receive_pass` 代码默认空串，安装/升级时由迁移 `GenerateLegacySecrets` 在 trim 后短于 16 字符时补 16 位随机值（照 v10 安装器，；不复刻 v10 源码里的固定明文），secret。
- **请求参数**：

| 参数 | 类型 | 必填 | 默认 | 范围与语义 | 适用类型 |
|---|---|---|---|---|---|
| `pass` | string | 是 | 无 | 共享密钥，须等于 `legacy.receive_pass` | 全部 |
| `type_id` | string（十进制数字） | 与 `type_name` 二选一（role 除外） | 无 | 非 `0` 的纯数字才解析为分类 id；须属于该内容类型的分类树（vod 1、art 2、actor 8、website 11、manga 12），否则视为未绑定 | vod、art、actor、website、manga |
| `type_name` | string | 与 `type_id` 二选一（role 除外） | 无 | 没有可用 `type_id` 时才用：按 `legacy.receive_type_map_<type>` 精确映射（外部名称在映射右侧、本站分类名在左侧），仅 `legacy.receive_type_fuzzy` 为真时未命中才按同 mid 模糊匹配（`ReceiveTypeMapper::resolve`） | vod、art、actor、website、manga |
| `vod_name`／`art_name`／`manga_name` | string | 是 | 无 | 空串或 `0` 视为缺失 | vod、art、manga（各自前缀） |
| `<type>_pic`、`<type>_remarks`、`<type>_content` | string | 否 | 空串 | 经入库管线写入 | vod、art、manga |
| `vod_year`、`vod_area`、`vod_lang`、`vod_actor`、`vod_director` | string | 否 | 空串 | 仅 vod 读取，art、manga 对应项恒为空串 | vod |
| `vod_play_from`、`vod_play_url`、`manga_play_from`、`manga_play_url` | string | 否 | 空串 | 播放分组与播放串（v10 编码）；art 不读取 | vod、manga |
| `actor_name`、`actor_sex` | string | 是 | 无 | 空串或 `0` 视为缺失 | actor |
| `actor_*` 其余字段 | string／数字 | 否 | 无 | `alias`、`color`、`pic`、`remarks`、`area`、`height`、`weight`、`birthday`、`blood`、`starsign`、`school`、`works`、`tpl`、`jumpurl`、`blurb`、`content`、`tag`、`class`、`lock`、`level`（见发现 3） | actor |
| `website_name` | string | 是 | 无 | 空串或 `0` 视为缺失 | website |
| `website_*` 其余字段 | string／数字 | 否 | 无 | 由 `MasterIngestService::ingestWebsite` 读取 | website |
| `role_name`、`role_actor` | string | 是 | 无 | 空串或 `0` 视为缺失 | role |
| `vod_name`、`douban_id` | string | 二者至少一个 | 无 | 关联影片；`vod_name` 在入库阶段仍是必填（见失败表） | role |
| `role_*` 其余字段 | string／数字 | 否 | 无 | 由 `MasterIngestService::ingestRole` 读取 | role |

  入库规则：vod、art、manga 复用 `CollectIngestService::ingestItem()`，规则取 `config.provide` 的 `ingest_opt_<type>`、`ingest_inrule_<type>`、`ingest_uprule_<type>`；actor、role、website 交给 `MasterIngestService`，规则取 `provide.ingest_inrule_<t>`、`ingest_uprule_<t>`、`ingest_status_<t>`（新入库审核状态，请求里的 `status` 被忽略），过滤词取 `collect.filter_<t>`。
- **成功响应**：HTTP 200，JSON。
  - vod、art、manga：新增 `{"code":1,"msg":"新加入库，成功ok。"}`，更新成功 `{"code":1,"msg":""}`；art 的 `msg` 前加 `<名称> `。文案取语言包 `legacy.collect_*`（九种语言，v10 `model/collect/*` 原文，按请求语言）。
  - vod、art、manga 写入请求里的全部 `<type>_*` 字段（字段清单见 ）；art 的 `art_title`／`art_note`／`art_content` 按 `$$$` 分页；计数（`*_hits*`、`*_up`、`*_down`、`*_score*`）与 10 位时间戳 `*_time_add`、`*_time_update` 在新增后按请求值写回。
  - actor、role、website：`{"code":1,"msg":"<名称> <提示>"}`，提示为 `新加入库，成功ok。`（新增）或空串（更新成功）。
- **失败响应**（HTTP 均为 200，`code` 在 JSON 体内）：

| code | msg | 触发 | 适用类型 |
|---|---|---|---|
| 3001 | 接口关闭err | `legacy.receive_status` 为假（类型不在六种之内的兜底也是这条，经分发器不可达） | 全部 |
| 3002 | 非法使用err | `pass` 与 `legacy.receive_pass` 不相等 | 全部 |
| 3003 | 安全起见入库密码必须大于等于16位 | `legacy.receive_pass` 长度小于 16 | 全部 |
| 2001 | 名称必须err | `<type>_name` 缺失 | vod、art、manga；website 同文案 |
| 2002 | 分类名称和分类ID至少填写一项err | `type_id` 与 `type_name` 均缺失 | vod、art、manga、website |
| 1001 | 分类未绑定，跳过err（art 前加 `<名称> `） | `type_id` 不存在或不属于该模块，或 `type_name` 映射不出本站分类；不入库 | vod、art、manga |
| 1001 | 数据在过滤单中，跳过err／没有设置任何二次更新项目，跳过。／数据已经锁定，跳过。／数据操作没有勾选新增，跳过。／数据操作没有勾选更新，跳过。／无需更新。（art 前加 `<名称> `） | 命中过滤词／命中已有记录且 `uprule` 为空／已锁定／`opt=2` 未命中／`opt=1` 命中／命中但无可更新项 | vod、art、manga |
| 1001 | （入库管线失败信息，见源码） | `ingestItem()` 返回失败，或入库抛出异常（此时 `msg` 为异常消息） | vod、art、manga；全部类型的异常兜底同样回 `1001` 与异常消息 |
| 2001 | 演员名必须err | `actor_name` 缺失 | actor |
| 2002 | 性别必须err | `actor_sex` 缺失 | actor |
| 2003 | 分类名称和分类ID至少填写一项err | `type_id` 与 `type_name` 均缺失 | actor |
| 2001 | 角色名必须err | `role_name` 缺失 | role |
| 2002 | 演员名必须err | `role_actor` 缺失 | role |
| 2003 | 关联数据名vod_name或豆瓣编号douban_id至少填写一项err | `vod_name` 与 `douban_id` 均缺失 | role |
| 1001 | `<名称> 分类未绑定，跳过err` | 分类解析不出或不属于该模块 | actor、website |
| 1001 | `<名称> 数据在过滤单中，跳过err` | 名称命中 `collect.filter_<t>` | actor、role、website |
| 1001 | `<名称> 数据不完整，跳过err` | 名称为空 | website |
| 1001 | `<名称> 数据不完整role_name,role_actor,vod_name必须，跳过err。` | 缺 `role_name`、`role_actor` 或 `vod_name`（仅给 `douban_id` 而无 `vod_name` 时到达） | role |
| 1001 | `<名称> 未找到相关视频无法关联，跳过。` | 关联影片未找到 | role |
| 1001 | `<名称> 没有设置任何二次更新项目，跳过。` | 命中已有记录且 `uprule` 为空 | actor、role、website |
| 1001 | `<名称> 数据已经锁定，跳过。` | 命中已有记录且已锁定 | actor、role、website |
| 1001 | `<名称> 无需更新。` | 命中已有记录但没有任何字段需要更新 | actor、role、website |

- **偏离编号**：D12；D102（已改回 v10： 起按 `collect.hits_*_<t>` 等写随机初始计数，正文先做伪原创再取默认简介）、D103（role 关联影片的演员与导演匹配改为 `vod_person` 按人名 `LIKE`，回收站内视同已删除）、D104（actor、website 的 `type_id` 不存在于本站该模块时回 1001，v10 会写悬空分类）、D105（接收时新封面为空不替换旧封面）；以上四条均为 §18.3 末尾那组 D102 至 D105。设计 §13.2 记录了尚未覆盖项：vod、art、manga 的 `<名称> <提示>` 响应文案。 补齐：六类按全站 `collect.sync_pic_<t>` 投递封面下载；vod 的地址二次更新规则取全站 `collect.urlrole`；actor、role、website 新增时请求里带的计数（`hits*`、`up/down`、`score*`，网址另有 `referer*`）照 v10 先写入、再由配置的随机区间覆盖。
- **v11 对应 Service**：`app\common\service\provide\LegacyReceiveService::handle()`；`app\common\service\collect\CollectIngestService::ingestItem()`、`app\common\service\collect\MasterIngestService::ingestActor()`／`ingestRole()`／`ingestWebsite()`；`app\common\service\ReceiveTypeMapper::resolve()`。

### `wechat`

- **路径与方法**：不走分发器，直接是原生路由：`GET /api/wechat`（`Wechat/verify`，公众平台「服务器配置」握手）与 `POST /api/wechat`（`Wechat/receive`，消息与事件推送）。字面量 `api.php/wechat` 不被分发器处理，pathinfo 剥掉前缀后天然落在这两条原生路由上（见 `tests/Feature/Legacy/LegacyWechatNativeResolutionTest.php`）。两条路由都不挂 `UserAuth`。
- **v10 对应**：`application/api/controller/Wechat.php` 与 `application/common/util/WechatPublic.php`（`valid()`、`responseMsg()`、`receiveText()`、`receiveEvent()`、`transmitText()`、`transmitNews()`）。
- **鉴权**：`weixin.status`（出厂 `true`）为假时两个方法都回纯文本 `closed`，不验签、不解析请求体；签名共享密钥 `weixin.token`（secret，出厂空串，空串时验签必败）；算法为微信协议常量：`token`、`timestamp`、`nonce` 三者排序拼接取 SHA1，与 `signature` 用 `hash_equals()` 比较。GET 与 POST 共用同一验签；POST 另加时间戳新鲜度（`weixin.timestamp_tolerance_seconds`，出厂 300 秒，范围 60 至 3600，非数字时间戳一律拒绝）和按来源 IP 的限频（`weixin.rate_limit_max` 出厂 120、`weixin.rate_limit_window_seconds` 出厂 60；Valkey 故障时放行并记 Warning）。限频超限与验签失败对外响应相同，不泄露原因。
- **请求参数**：

| 方法 | 参数 | 类型 | 必填 | 语义 |
|---|---|---|---|---|
| GET | `signature`、`timestamp`、`nonce` | string | 是 | 验签三元组；缺失或非标量即验签失败 |
| GET | `echostr` | string | 是（握手时） | 验签通过后原样回显，不转义 |
| POST | `signature`、`timestamp`、`nonce` | string（查询串） | 是 | 同 GET，另需时间戳新鲜 |
| POST | 请求体 | XML | 是 | 验签与时间戳通过后才解析；`simplexml_load_string` 用 `LIBXML_NONET`、`LIBXML_NOCDATA`，不设 `LIBXML_NOENT` |

- **成功响应**（HTTP 200）：
  - GET：`echostr` 原文，`text/plain; charset=utf-8`。
  - POST：被动回复 XML（`application/xml; charset=utf-8`，内容以 `<xml>` 开头），或纯文本 `success`。回复规则（`WechatMessageDispatchService::dispatch`）：
    - `MsgType=text`：依次匹配 `weixin.gjc1` 至 `gjc4` 四个关键词位（命中即停，空位跳过），回图文或文字；都未命中则走站内搜索兜底（`module=vod`，图文模式取 1 条、文字模式取 7 条；无结果回 `weixin.wuziyuan` 文案；`weixin.bofang` 为 2 回搜索页链接）；`weixin.msgtype` 为 1 回纯文字，否则回图文。
    - `MsgType=event`：`subscribe` 回 `weixin.guanzhu`；`unsubscribe` 回 `拜拜了您内~`；`CLICK` 回空文本；其它事件回 `receive a new event: <Event>`。
    - `MsgType=link`：`你发送的是链接已收到，请等待处理`；`image`、`location`、`voice`、`video`：`暂不支持处理这类消息`；其它未知类型：`unknow msg type: <MsgType>`。
- **失败响应**（HTTP 均为 200，纯文本 `text/plain; charset=utf-8`，没有 JSON 信封）：

| 方法 | 条件 | 响应体 |
|---|---|---|
| GET、POST | `weixin.status` 为假 | `closed` |
| GET | 触发限频、验签失败、`weixin.token` 为空、参数缺失 | 空响应体 |
| POST | 触发限频、验签失败、时间戳超出容差 | `success`（验签失败与时间戳失败另记一条只含来源 IP 的 Warning 日志） |
| POST | 请求体不是合法 XML | `success` |

- **偏离编号**：D12（`api.php/wechat` 关站期间放行，原生 `/api/wechat` 仍 503）。非 D 编号的差异：POST 新增验签、时间戳容差与限频（v10 POST 不验签）；验签失败对外回 `success`，比 v10 保守但符合微信协议；`image`／`location`／`voice`／`video` 在 v10 是未完成实现（触发致命错误），v11 回统一兜底文本。
- **v11 对应 Service**：控制器 `app\api\controller\Wechat`（`verify()`、`receive()`）；`app\common\service\wechat\WechatSignatureService`（`verifySignature()`、`isTimestampFresh()`、`isRateLimited()`、`resolveRateLimitParams()`）；`app\common\service\wechat\WechatMessageDispatchService::dispatch()`；配置 `ConfigService` 的 `weixin` scope（本节不展开）。

### `timming`

- **路径与方法**：`api.php/timming` 或 `api.php/timming/index`；方法不限。
- **v10 对应**：`application/api/controller/Timming.php::index()`。
- **鉴权**：无（照 v10，端点本身不鉴权，只受「任务是否到期」天然限流）。
- **请求参数**：

| 参数 | 类型 | 必填 | 默认 | 范围与语义 |
|---|---|---|---|---|
| `name` | string | 否 | 空 | `trim` 后非空时只考察 `custom_schedule_task.name` 等于该值的一条；空则扫描全部到期任务 |

  不支持 v10 的 `enforce=1`（立即触发，v10 要求管理员会话）；站长要「立即执行」走后台 `POST /admin/custom-schedule-tasks/{id}/run`。
- **成功响应**：HTTP 200，纯文本（`text/plain; charset=utf-8`），无 JSON 信封。到期任务按「认领后推送队列」处理（队列 `custom_schedule.run`，任务体 `RunJob`），文本为：
  - 无 `name`：没有到期任务时 `本次没有到期的自定义定时任务`；有则每个任务一行：`已投递：<任务名>，上次执行：<时间或从未>，下次执行：<时间>`，认领失败的一行 `任务未认领（被并发抢先）：<任务名>`。单次最多处理 200 条。
  - 有 `name`：`已投递：...`（同上格式）。
- **失败响应**（同样是 HTTP 200 纯文本，没有错误码）：`任务不存在：<name>`；`任务未到期：<name>，下次执行时间：<next_run_at>`（任务存在但没有到期，或任务被停用时也是这条）。
- **并发与「同一把锁」**：本端点直接调用 `CustomScheduleDispatchDue::dispatchDue()`，与站内 `schedule:tick` 驱动的 `custom-schedule:dispatch-due` 是同一段认领逻辑。互斥靠逐任务的条件更新：`UPDATE custom_schedule_task ... WHERE id = <id> AND next_run_at = <读到的原值>`，`affected` 大于 0 才投递，同一任务同一时刻只会被一方认领。没有额外的全局锁。
- **偏离编号**：D12。非 D 编号的差异（设计 §3.5）：不带 `name` 时 v11 对全部到期任务逐一独立认领（v10 一次请求最多执行一条）；不支持 `enforce=1`；输出文案只求格式相似，不逐字节对齐 v10 的 `lang()` 文案。
- **v11 对应 Service**：`app\common\service\schedule\LegacyTimmingService::handle()`；`app\common\command\CustomScheduleDispatchDue::dispatchDue()`。

### `monitor`

- **路径与方法**：`api.php/monitor/cron`；方法不限。
- **v10 对应**：`application/api/controller/Monitor.php::cron()`，内部工作对应 `app\common\util\MonitorCron::run()` 的各阶段。
- **鉴权（令牌规则）**：令牌配置在 `legacy.monitor_cron_token`（secret，代码默认空串；安装或升级时由迁移 `GenerateLegacySecrets` 在缺失或短于 16 字符时补 32 位随机值，照 v10，；后台读取掩码，站长要配给外部 cron 时在后台填入自己的值）。规则照 v10：
  1. 令牌未配置，或字节长度小于 16：一律拒绝（空令牌不是放行）。
  2. 请求参数 `token` 用 `hash_equals()` 与配置值比较，不等拒绝。
  失败一律 HTTP 403。令牌可经查询串、表单或路径参数（`api.php/monitor/cron/token/<值>`）传入。
- **请求参数**：

| 参数 | 类型 | 必填 | 默认 | 范围与语义 |
|---|---|---|---|---|
| `token` | string | 是 | 无 | 须等于 `legacy.monitor_cron_token`，且后者长度不小于 16 |

- **成功响应**：HTTP 200，JSON：
  `{"code":1,"msg":"ok","data":{"took_ms":<int>,"stages":{<阶段名>:<计数>,...},"errors":{<阶段名>:<异常消息>,...}}}`。
  - **55 秒闸门**：同一窗口内再调用回 `{"code":1,"msg":"skipped","data":{"took_ms":<int>,"stages":["locked"],"errors":[]}}`，
    一个阶段都不跑。闸门执行完不释放（v10「闸门不是锁」），用 Valkey `SET NX EX 55`（多节点共享）；Valkey 不可用时放行，
    `errors.gate` 记原因。
  - **阶段顺序**：`flush → collect → biz → heartbeat → access → alert → anomaly → rollup → purge → ping`。每个阶段独立捕获异常，
    异常记进 `errors[阶段名]` 并写日志，后续阶段照常执行。阶段未到期、未启用或未配置时**不出现在 `stages` 里**；`errors` 没有
    条目时是空数组 `[]`。
  - **各阶段**：

| 阶段 | v11 执行 | `stages` 取值 | 到期间隔 / 跳过条件 |
|---|---|---|---|
| `flush` | `buffer:flush-all`，再把最近已结束的指标分钟桶写进 `metric_minute` | 写入的分钟指标行数 | 每次 |
| `collect` | 本节点资源采样（同 `metric:sample-resources`） | `1` | `monitor.resource_sample_enabled=false` 时跳过；Valkey 写不进记 error |
| `biz` | 在线人数、近 5 分钟 PV（v11 尚无这两项时序，） | `"unavailable"` | 每次 |
| `heartbeat` | 写 cron 来源心跳（`monitor:heartbeat:cron`，与 scheduler 心跳分开） | `1` | 每次 |
| `access` | 异常访问检测（同 `anomaly:detect`） | 五类命中数之和 | 60 秒；`security.anomaly_track_enabled=false` 时跳过 |
| `alert` | 告警评估（同 `alert:evaluate`） | `"<触发数>/<恢复数>"` | 60 秒 |
| `anomaly` | 运营数据异常检测（v11 告警尚无 analytics 规则源，） | `"unavailable"` | 3600 秒 |
| `rollup` | 指标小时与日聚合（同 `metric:rollup` 不带 `--at`） | 聚合组数 | 3600 秒 |
| `purge` | 指标小时/分钟清理与异常访问/封禁清理（天数同 `metric:prune`、`security:prune` 不带参数） | 删除行数 | 86400 秒 |
| `ping` | 外部心跳（`MonitorHeartbeatPinger`，连接 3 秒、总 5 秒、不跟随重定向） | 2xx/3xx 为 `1`，其余为 `0` | `monitor.heartbeat_url` 为空时跳过、不发请求 |

  - 鉴权失败、监控总开关关闭时任何阶段都不执行，也不占闸门。
- **失败响应**（JSON）：

| HTTP | code | msg | 条件 |
|---|---|---|---|
| 403 | 0 | monitor cron_token not configured | 令牌未配置或短于 16 字节 |
| 403 | 0 | forbidden | `token` 与配置值不相等 |

- **与 v10 阶段的对应**：阶段名、顺序、到期间隔、`stages`/`errors`/`took_ms` 形状照 v10。`biz`、`anomaly` 在 v11
  对应能力合入前标 `"unavailable"`。`alert` 的计数没有 v10 的 `notified`（v11 通知在评估内同步发出，不单独计数）。
- **与 `schedule:tick` 的并发**：本端点的闸门只挡住它自己的重复调用。`schedule:tick` 本身不取分布式锁；本端点与 `schedule:tick` 恰好同时触发时，重复调用的安全性完全靠各命令自身的幂等语义。唯一的真实锁是 `buffer:flush-all` 内部按缓冲名取的 Valkey 锁（`SET NX PX`，拿不到锁的缓冲名本次跳过），与 `schedule:tick` 调用同一条路径；`metric:rollup`、`metric:prune`、`security:prune` 是按固定时间桶重算或按保留天数删除，天然幂等；`alert:evaluate` 靠 `alert_rule.last_*_notified_at` 冷却期抑制重复通知。
- **偏离编号**：D12。非 D 编号的差异：设计 §13.3（`anomaly`、`biz` 标 `unavailable`，见上；`ping` 已于  照 v10 补上）、§13.4（`legacy.monitor_cron_token` 是新键，不是复用 v10 `monitor.cron_token`）、§3.6（原先只给 `stages` 布尔， 起还原 v10 的 `took_ms`／`stages`／`errors`）。
- **v11 对应 Service**：`app\common\service\monitor\LegacyMonitorCronService::handle()`。

## 附：分类映射与 admin 配置端点

### 接收 `api.php/receive/{type}` 的分类定位

`type` 为 `vod|art|actor|website|manga` 时，直接提交本站数字 `type_id`
的路径保持既有行为。`type_id` 为空且提交 `type_name` 时，默认只读
`legacy.receive_type_map_<type>` 精确映射表，不直接按本站分类名查找。
`role` 无分类。原生 `POST /api/ingest/{vod|art|manga}` 仍仅接受本站
`type_id`，不增加 `type_name`。

映射表每行 `本站分类名=外部名称`，左侧本站、右侧外部，与 v10
`interface.vodtype/arttype/actortype/websitetype/mangatype` 表单一致。
支持 LF、CRLF 与 `#` 分隔；空行与无等号行忽略，外部名称区分大小写。
同一外部名称出现多次时后一行覆盖前一行；含多个等号时只取前两段。
命中后按 `mid + 本站分类名` 查分类：vod=1、art=2、actor=8、website=11、
manga=12。不存在或仅存在于其它 mid 的分类视为未绑定。

默认无映射或分类不存在时返回 v10 的 `1001` 失败，且不入库。
`legacy.receive_type_fuzzy=false` 为出厂默认；显式设为 `true` 后，
未命中精确映射表时才调用 `TypeMatchService` 匹配同 mid 的分类。

### `GET/PUT /admin/config/legacy`

读取需要 `config.read`，更新需要 `config.update`。GET 返回全部五个映射
键与 `receive_type_fuzzy`；PUT 部分合并，未提交的键保持当前值。五个
映射键均为最长 10000 字符的字符串，类型或长度不符返回 422 且不写入。
`receive_type_fuzzy` 为布尔值。

| 配置键 | 出厂值 | v10 对应键 |
|---|---|---|
| `receive_type_map_vod` | `动作片=动作` | `interface.vodtype` |
| `receive_type_map_art` | `头条=头条` | `interface.arttype` |
| `receive_type_map_actor` | 空串 | `interface.actortype` |
| `receive_type_map_website` | 空串 | `interface.websitetype` |
| `receive_type_map_manga` | 空串 | `interface.mangatype`（缺省空串） |
| `receive_type_fuzzy` | `false` | v11 可选增量，v10 无模糊接收 |

v10 配置迁移由 #4 验收，将 `#` 与换行分隔的配置统一存为换行分隔。
自定义采集发布的非数字分类复用相同映射服务：art 用 art 表，manga 用
manga 表，其余用 vod 表；数字分类路径保持既有行为。

## `legacy` 配置键表

`ConfigService` 的 `legacy` scope 在代码里实数为 **78** 个键（`app\common\service\ConfigService` 的 `legacy` 定义块，逐行数得）；全部 `public = false`（不经 `GET /api/site` 对外公开）。 迁移步骤（`migration/step/LegacyConfigStep.php`，步骤名 `legacy_config`）实际迁入其中 42 个；`rewrite_routes` 由 `url_rule_config` 步骤写入，`rewrite_route_status`、`rewrite_suffix_hide`、`static_paths`、`static_page_sp`、`static_suffix` 同样由该步骤写入；另 18 个键没有迁移来源（`typefilter_<t>` 5 个、`pagesize_<t>` 6 个、`detail_inc_hits` 1 个、`receive_type_map_<t>` 5 个、`receive_type_fuzzy` 1 个）。迁移通用规则：源文件只读解析（不 include、不执行）；源中缺失的键取 `ConfigService` 当前出厂默认；迁移写入与账本同事务，已被管理员改过的目标键重跑时拒绝覆盖。

| 键 | 类型 | 出厂默认 | 镜像的 v10 配置路径 | 迁移来源 | 是否 secret |
|---|---|---|---|---|---|
| `provide_status_vod` | bool | `true` | `api.vod.status` | `legacy_config` 步骤：读 `api.vod.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_status_art` | bool | `true` | `api.art.status` | `legacy_config` 步骤：读 `api.art.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_status_actor` | bool | `true` | `api.actor.status` | `legacy_config` 步骤：读 `api.actor.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_status_role` | bool | `true` | `api.role.status` | `legacy_config` 步骤：读 `api.role.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_status_website` | bool | `true` | `api.website.status` | `legacy_config` 步骤：读 `api.website.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_status_manga` | bool | `true` | `api.manga.status` | `legacy_config` 步骤：读 `api.manga.status`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_vod` | bool | `false` | `api.vod.charge` | `legacy_config` 步骤：读 `api.vod.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_art` | bool | `false` | `api.art.charge` | `legacy_config` 步骤：读 `api.art.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_actor` | bool | `false` | `api.actor.charge` | `legacy_config` 步骤：读 `api.actor.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_role` | bool | `false` | `api.role.charge` | `legacy_config` 步骤：读 `api.role.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_website` | bool | `false` | `api.website.charge` | `legacy_config` 步骤：读 `api.website.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_charge_manga` | bool | `false` | `api.manga.charge` | `legacy_config` 步骤：读 `api.manga.charge`，0／1 转布尔；源缺失取出厂默认 | 否 |
| `provide_auth_vod` | string（最长 500） | 空串 | `api.vod.auth` | `legacy_config` 步骤：读 `api.vod.auth`，原字符串；源缺失取出厂默认 | 否 |
| `provide_auth_art` | string（最长 500） | 空串 | `api.art.auth` | `legacy_config` 步骤：读 `api.art.auth`，原字符串；源缺失取出厂默认 | 否 |
| `provide_auth_actor` | string（最长 500） | 空串 | `api.actor.auth` | `legacy_config` 步骤：读 `api.actor.auth`，原字符串；源缺失取出厂默认 | 否 |
| `provide_auth_role` | string（最长 500） | 空串 | `api.role.auth` | `legacy_config` 步骤：读 `api.role.auth`，原字符串；源缺失取出厂默认 | 否 |
| `provide_auth_website` | string（最长 500） | 空串 | `api.website.auth` | `legacy_config` 步骤：读 `api.website.auth`，原字符串；源缺失取出厂默认 | 否 |
| `provide_auth_manga` | string（最长 500） | 空串 | `api.manga.auth` | `legacy_config` 步骤：读 `api.manga.auth`，原字符串；源缺失取出厂默认 | 否 |
| `datafilter_vod` | string（最长 500） | `status=1` | `api.vod.datafilter` | `legacy_config` 步骤：读 `api.vod.datafilter`，先把 `vod_` 前缀列名换成 v11 列名（`vod_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `datafilter_art` | string（最长 500） | `status=1` | `api.art.datafilter` | `legacy_config` 步骤：读 `api.art.datafilter`，先把 `art_` 前缀列名换成 v11 列名（`art_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `datafilter_actor` | string（最长 500） | `status=1` | `api.actor.datafilter` | `legacy_config` 步骤：读 `api.actor.datafilter`，先把 `actor_` 前缀列名换成 v11 列名（`actor_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `datafilter_role` | string（最长 500） | `status=1` | `api.role.datafilter` | `legacy_config` 步骤：读 `api.role.datafilter`，先把 `role_` 前缀列名换成 v11 列名（`role_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `datafilter_website` | string（最长 500） | `status=1` | `api.website.datafilter` | `legacy_config` 步骤：读 `api.website.datafilter`，先把 `website_` 前缀列名换成 v11 列名（`website_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `datafilter_manga` | string（最长 500） | `status=1` | `api.manga.datafilter` | `legacy_config` 步骤：读 `api.manga.datafilter`，先把 `manga_` 前缀列名换成 v11 列名（`manga_lock` 换成 `is_locked`）再过受限解析器；含时间戳列或解析失败则目标写空串，原文以 warn 级 `legacy_config_datafilter_rejected` 进报告 | 否 |
| `from_vod` | string（最长 200） | 空串 | `api.vod.from` | `legacy_config` 步骤：读 `api.vod.from`，原字符串；源缺失取出厂默认 | 否 |
| `typefilter_vod` | string_list（每项须为十进制数字） | 空数组 | `api.vod.typefilter` | `operations_config` 步骤：逗号拆分，只留十进制数字项 | 否 |
| `typefilter_art` | string_list（每项须为十进制数字） | 空数组 | `api.art.typefilter` | `operations_config` 步骤：逗号拆分，只留十进制数字项 | 否 |
| `typefilter_actor` | string_list（每项须为十进制数字） | 空数组 | `api.actor.typefilter` | `operations_config` 步骤：逗号拆分，只留十进制数字项 | 否 |
| `typefilter_website` | string_list（每项须为十进制数字） | 空数组 | `api.website.typefilter` | `operations_config` 步骤：逗号拆分，只留十进制数字项 | 否 |
| `typefilter_manga` | string_list（每项须为十进制数字） | 空数组 | `api.manga.typefilter` | `operations_config` 步骤：逗号拆分，只留十进制数字项 | 否 |
| `pagesize_vod` | int（最小 1） | `20` | `api.vod.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `pagesize_art` | int（最小 1） | `20` | `api.art.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `pagesize_actor` | int（最小 1） | `20` | `api.actor.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `pagesize_role` | int（最小 1） | `20` | `api.role.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `pagesize_website` | int（最小 1） | `20` | `api.website.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `pagesize_manga` | int（最小 1） | `20` | `api.manga.pagesize` | `operations_config` 步骤：正整数原样写，空或非正整数不写并报 warn | 否 |
| `detail_inc_hits` | bool | `true` | `api.vod.detail_inc_hits` | `operations_config` 步骤：照 v10 `!empty()`，空串与 `'0'` 为关，其余（`1`、`on`、`2`…）为开 | 否 |
| `imgurl_vod` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | `http://img.test.com/` | `api.vod.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `imgurl_art` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | 空串 | `api.art.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `imgurl_actor` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | 空串 | `api.actor.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `imgurl_role` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | 空串 | `api.role.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `imgurl_website` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | 空串 | `api.website.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `imgurl_manga` | string（最长 200；空、`/` 或 `http(s)://` 开头，无空白、引号、尖括号） | 空串 | `api.manga.imgurl` | `operations_config` 步骤：去首尾空白原样写，格式不合法时跳过并报 warn | 否 |
| `cachetime_vod` | int（最小 0，秒） | `0` | `api.vod.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `cachetime_art` | int（最小 0，秒） | `0` | `api.art.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `cachetime_actor` | int（最小 0，秒） | `0` | `api.actor.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `cachetime_role` | int（最小 0，秒） | `0` | `api.role.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `cachetime_website` | int（最小 0，秒） | `0` | `api.website.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `cachetime_manga` | int（最小 0，秒） | `0` | `api.manga.cachetime` | `operations_config` 步骤：`max(0, intval)` 原样写 | 否 |
| `receive_status` | bool | `false` | `interface.status` | `legacy_config` 步骤：读 `interface.status`，转布尔；源缺失取出厂默认 `false` | 否 |
| `receive_pass` | string（最长 100） | 空串 | `interface.pass` | `legacy_config` 步骤：读 `interface.pass`，原值（密钥不进报告），覆盖安装时生成的随机值；源缺失保留当前值 | 是 |
| `receive_type_map_vod` | multiline_string（最长 10000） | `动作片=动作` | `interface.vodtype` | 无（`legacy_config` 步骤不迁移；`#` 与换行分隔需自行转换，源值仅以 info 级 `legacy_config_key_unmapped` 报告） | 否 |
| `receive_type_map_art` | multiline_string（最长 10000） | `头条=头条` | `interface.arttype` | 无（`legacy_config` 步骤不迁移；`#` 与换行分隔需自行转换，源值仅以 info 级 `legacy_config_key_unmapped` 报告） | 否 |
| `receive_type_map_actor` | multiline_string（最长 10000） | 空串 | `interface.actortype` | 无（`legacy_config` 步骤不迁移；`#` 与换行分隔需自行转换，源值仅以 info 级 `legacy_config_key_unmapped` 报告） | 否 |
| `receive_type_map_website` | multiline_string（最长 10000） | 空串 | `interface.websitetype` | 无（`legacy_config` 步骤不迁移；`#` 与换行分隔需自行转换，源值仅以 info 级 `legacy_config_key_unmapped` 报告） | 否 |
| `receive_type_map_manga` | multiline_string（最长 10000） | 空串 | `interface.mangatype` | 无（`legacy_config` 步骤不迁移；`#` 与换行分隔需自行转换，源值仅以 info 级 `legacy_config_key_unmapped` 报告） | 否 |
| `receive_type_fuzzy` | bool | `false` | 无（v11 可选增量，v10 无模糊接收） | 无（v10 无此项，无迁移来源） | 否 |
| `monitor_cron_token` | string（最长 100） | 空串 | `monitor.cron_token` | `legacy_config` 步骤：读 `monitor.cron_token`，原值；短于 16 个字符不写入（保留安装时生成的随机值）并以 warn 级 `legacy_config_value_skipped` 报告 | 是 |
| `pathinfo_depr` | string（最长 1） | `/` | `app.pathinfo_depr`（v10 运行期分隔符，框架默认 `/`） | `legacy_config` 步骤：读 `app.pathinfo_depr`，空串回退 `/`；只接受 `/`、`-`、`_`，其它值改用 `/` 并 warn；源缺失为 `/` | 否 |
| `url_html_suffix` | string（最长 50） | `html`、`htm`、`shtm`、`shtml`、`xml`（五个候选，以管道符分隔存储） | v10 框架配置 `url_html_suffix`（非主配置文件） | `legacy_config` 步骤：只读框架配置里该字段的字面量，原字符串（保留多后缀列表与空串）；值为 `false`（关闭后缀）无法表达，不写入并 warn；字段含函数调用、变量等表达式时整步拒绝 | 否 |
| `publicapi_status` | bool | `true` | `api.publicapi.status` | `legacy_config` 步骤：读 `api.publicapi.status`，转布尔；源缺失取出厂默认 | 否 |
| `publicapi_charge` | bool | `false` | `api.publicapi.charge` | `legacy_config` 步骤：读 `api.publicapi.charge`，转布尔；源缺失取出厂默认 | 否 |
| `publicapi_auth` | string（最长 500） | 空串 | `api.publicapi.auth` | `legacy_config` 步骤：读 `api.publicapi.auth`，原字符串；源缺失取出厂默认 | 否 |
| `jwt_enabled` | bool | `false` | `app.api_jwt_enabled` | `legacy_config` 步骤：读 `app.api_jwt_enabled`，转布尔；源缺失取出厂默认 | 否 |
| `jwt_secret` | string（最长 200） | 空串 | `app.api_jwt_secret` | `legacy_config` 步骤：读 `app.api_jwt_secret`，`trim` 后原值；超过 200 个字符不截断也不写入，并 warn；源缺失保留当前值（安装时生成的随机值，#514） | 是 |
| `jwt_ttl` | int（最小 300，最大 2592000） | `7200` | `app.api_jwt_ttl` | `legacy_config` 步骤：读 `app.api_jwt_ttl`，钳制到 300 至 2592000 秒；源缺失取出厂默认 | 否 |
| `jwt_iss` | string（最长 200） | `maccms` | `app.api_jwt_iss` | `legacy_config` 步骤：读 `app.api_jwt_iss`，trim 后原样写（空串签发时按 `maccms`）；超过 200 字符不写并报 warn；源缺失取出厂默认 | 否 |
| `rewrite_routes` | string_list（最多 200 项，每项最长 400） | 空数组 | `rewrite.route` | `url_rule_config` 步骤：每行 `规则 => 控制器/动作`，经 `LegacyRewriteRoute::parse()` 校验，不合法的不写；只在 `rewrite_route_status=true` 时参与识别 | 否 |
| `rewrite_route_status` | bool | `false` | `rewrite.route_status` | `url_rule_config` 步骤：`1` 为 true。后台切换时按规则派生或还原 `url_rule` 模板（`LegacyRewriteTemplateService`） | 否 |
| `rewrite_suffix_hide` | bool | `false` | `rewrite.suffix_hide` | `url_rule_config` 步骤：`1` 为 true | 否 |
| `static_paths` | string_list（最多 40 项，每项最长 220） | 空数组 | `view.<页型>=2` 的 `path.<页型>` | `url_rule_config` 步骤：每项 `页型键[@view] => 路径`，经 `LegacyStaticPath::parseEntry()` 校验，不合法的报 error 不写 | 否 |
| `static_page_sp` | string（`[A-Za-z0-9_-]{1,5}`） | `_` | `path.page_sp` | `url_rule_config` 步骤：不合法时按 `_` 并报 error | 否 |
| `static_suffix` | string（`[A-Za-z0-9]{1,10}`） | `html` | `path.suffix` | `url_rule_config` 步骤：不合法时按 `html` 并报 error | 否 |
| `player_sort` | bool | `true` | `app.player_sort` | `legacy_config` 步骤：读 `app.player_sort`，转布尔；源缺失取出厂默认 | 否 |
| `encrypt` | enum（`0`、`1`、`2`） | `0` | `app.encrypt` | `legacy_config` 步骤：读 `app.encrypt`，转字符串；源缺失取出厂默认 | 否 |
| `search_hot` | string_list（最多 100 项，每项最长 60） | `变形金刚`、`火影忍者`、`复仇者联盟`、`战狼`、`红海行动` | `app.search_hot` | `legacy_config` 步骤：读 `app.search_hot`，逗号串拆成词列表（去空白与空项）；源缺失取出厂默认 | 否 |
| `extra_var` | multiline_string（最长 10000） | 空串 | `app.extra_var` | `legacy_config` 步骤：读 `app.extra_var`，CRLF／CR 统一成 LF；源缺失取出厂默认 | 否 |
| `browser_jump` | bool | `false` | `app.browser_junmp` | `legacy_config` 步骤：读 `app.browser_junmp`，**等于 1**（v10 `== 1`）才为 `true`，`0`、`2`、空、缺失都取出厂关闭；该键同时登记为已映射，不进未映射报告 | 否 |

#### 发现

1. 键数：任务预期 `legacy` scope 有 40 个键，代码实数为 58 个（`ConfigService` 的 `legacy` 定义块）；40 恰好等于 `LegacyConfigStep` 实际迁入的键数，其余 18 个（`typefilter_<t>` 5、`pagesize_<t>` 6、`detail_inc_hits` 1、`receive_type_map_<t>` 5、`receive_type_fuzzy` 1）是后续 issue（#7、#53 等）追加、没有迁移来源。
2. 设计文档 §3.7 的 `legacy` 键表已陈旧：`receive_status` 出厂值写 `true`（代码为 `false`，§13 与 `ConfigService` 注释已更正，§3.7 表未改）；`url_html_suffix` 出厂值写 `html`（代码为 `html`、`htm`、`shtm`、`shtml`、`xml` 五个候选）；表中也没有 `from_vod`、`typefilter_<t>`、`pagesize_<t>`、`detail_inc_hits`、`receive_type_map_<t>`、`receive_type_fuzzy`、`monitor_cron_token`、`player_sort`、`encrypt`、`search_hot`、`extra_var`。
3. 疑似与 v10 不一致：`MasterIngestService::ingestActor()` 用 `$v['actor_birth_area']` 取出生地，但 v10 请求参数与 `LegacyProvideFieldMap` 的名字是 `actor_birtharea`；`stripFields()` 只按前缀透传键名，因此请求里的 `actor_birtharea` 在接收时不会写入 `birth_area`（供应输出侧 `actor_birtharea` 是正确的）。
4. 设计文档偏离编号重复：§18.3 末尾的 D101 至 D105（供应 `t` 精确匹配、接收 actor、role、website 的四条）与 §19.1 的 D101 至 D106（`index.php` 旧链接）同号不同义；本片段引用前者时已注明「§18.3 末尾那组」。
5. 设计 §13.2 称「`interface.*type` 名称映射仍未覆盖」，与代码不符：`ReceiveTypeMapper` 与 `legacy.receive_type_map_<t>`、`legacy.receive_type_fuzzy` 已实现并接入 `LegacyReceiveService`（契约 `docs/contracts/legacy-entrypoints.md` 已记录）。
6. 迁移与契约不一致：`docs/contracts/legacy-entrypoints.md` 写「v10 配置迁移由 #4 验收，将 `#` 与换行分隔的配置统一存为换行分隔」，但 `LegacyConfigStep` 不读取 `interface.<t>type`，仅以 info 级 `legacy_config_key_unmapped` 报告；`api.<t>.typefilter`、`api.<t>.pagesize`、`api.vod.detail_inc_hits` 同样不迁移。
7. `docs/contracts/admin-monitor.md` 仍写「v11 不存在外部 cron 请求一个 URL 驱动任务这个机制，`cron_token` 不搬」，与现状（`api.php/monitor/cron` 与 `legacy.monitor_cron_token` 已存在）冲突；设计 §13.4 说明那条裁决只针对后台监控页，但契约文本没有同步更新。
8. `monitor` 与设计 §3.6 描述的 v10 行为相比：v10 外层有「每分钟最多跑一次」的 55 秒闸门、每阶段独立 `try`／`catch`，v11 `LegacyMonitorCronService` 没有闸门，每次请求都跑六个命令，且 `runOne()` 不捕获异常（某个命令抛异常会中断后续阶段并冒泡），`stages` 只给布尔不给错误明细；设计 §13 没有记录这两点差异。v10 对应实现读不到，仅据设计 §3.6 的描述。
9. `timming` 输出文案：`已投递` 行里的「下次执行」是认领前读到的 `next_run_at`（旧值，已到期的那个时刻），不是认领后推进的新值，与标签语义不符；`?name=` 指向被停用（`status = 0`）的任务时因扫描条件含 `status = 1` 而输出「任务未到期」，实际是未启用。
10. 设计 §3.5 对认领 SQL 的描述（`WHERE status=1 AND next_run_at<=NOW() AND (locked_until IS NULL OR locked_until<NOW())`）与代码不符：代码扫描条件是 `status = 1` 且 `next_run_at <= now`，认领更新条件只有 `id` 与读到的 `next_run_at` 原值，没有 `locked_until`；认领成功后推送队列 `custom_schedule.run`（投递，不是同步执行）。
11. 设计 §3.1、§3.4 仍写「在 `web` 应用下新增 `ApiPhpDispatch` 控制器」「`api.php/wechat` 再挂一次字面量别名路由」，与代码不符：实际是 `api` 应用中间件 `LegacyApiPhpDispatch` 分流（§7.2、§12.1 已更正），`wechat` 没有别名路由，而是 pathinfo 剥前缀后天然落在原生 `wechat` 路由上。
12. `app\api\controller\Wechat` 的类文档陈旧：称 `weixin.status=false`（默认）并称本控制器不在维护模式豁免清单、v10 `Base` 构造函数命中维护模式即 503；现状是 `weixin.status` 出厂 `true`（P4 起取 v10 出厂值），`MaintenanceMode` 已更正 v10 `Base` 对关站是空块，`api.php/wechat` 关站期间放行（D12），只有原生 `/api/wechat` 仍 503。
13. `ConfigService` 的 `legacy` 块头部注释陈旧：称 `receive_*`、`publicapi_*`、`jwt_*`、`pathinfo_depr`、`url_html_suffix` 「留给后续批次」，这些键现已全部存在；块内其它注释已更新。
14. `provide` 只读 `$request->get()`（无路径参数时不读 POST 表单），而设计 §13.5 引用的 v10 `Request::param()` 合并 GET 与 POST；表单形态的 `ac`、`pg` 等参数在 v11 无路径参数时被忽略（有路径参数时因 `applyPathParams()` 合并而生效）。v10 供应入口是否读 POST 无法在设计文档中核实，疑似差异。
15. 设计 §2.2 A 称 v10 在 `model()->listData()` 报错时回 `{"code":>1,"msg":"..."}`；`LegacyProvideService` 没有对应分支，`code` 恒为 `1`，数据库异常走框架异常处理。v10 对应代码读不到，无法核对。
16. `provide` 的 `year` 区间（`YYYY-YYYY`）实现带夹取（起不小于 1900、止不大于当年加 3、起大于止对调）与「夹取后仍无效则忽略」，设计文档没有记录这些细节，v10 对应逻辑读不到，无法核对是否一致。
17. `legacy.pathinfo_depr` 在 `ConfigService` 只限定最长 1 个字符，迁移步骤只接受 `/`、`-`、`_`；`legacy.monitor_cron_token` 迁移用字符数（`mb_strlen`）判断不足 16，`LegacyMonitorCronService` 运行时用字节数（`strlen`）判断，多字节令牌两边口径不同（仅迁移判定更严，不会放行更短的令牌）。

## (b) 类控制器与动作

27 个控制器分四组：G0 会员账号（`user`、`user_pm`）、G1 内容浏览与检索（11 个）、G2 互动社交（8 个）、G3 会员变现与交易（6 个）。
每个控制器一节，节标题严格为 ### `<控制器名>`（<Service 类名>），下面是动作表。

## G0 会员账号

### `user`（LegacyUserService）

对应 v10 `application/api/controller/User.php`（挂 `PublicApi` trait，30 个公开动作）。入口 `api.php/user/<动作>`，至少要有一段动作名才由兼容层分发；未知动作回 `{"code":404,"msg":"未找到该动作"}`。所有动作先过总网关 `LegacyPublicApiGate`：`legacy.publicapi_status` 为 false 时直接输出纯文本 `closed`；`legacy.publicapi_charge` 为 true 且客户端 IP 不在 `legacy.publicapi_auth`（`#` 分隔）内时输出纯文本 `域名未授权`（两者都不是 JSON 信封，下表不再逐行重复）。

登录识别由 `LegacyUserAuthResolver::resolve()` 完成，JWT 优先：请求带 `Authorization: Bearer <token>` 且 `legacy.jwt_enabled` 为 true 且 `legacy.jwt_secret` 不少于 32 字符时，只走 JWT（HS256 签名、`exp`、`sub` 为会员 id、`rnd` 与 `user.random` 常量时间相等、会员状态为 1），失败即未登录，不回落 Cookie；否则走 Cookie 三件套 `user_id`／`user_name`／`user_check`（`user_check` 必须等于 `md5(random-name-id-)`，会员状态为 1）。游客不是异常，各动作自行决定是否拦截；未登录统一回 `1401：请先登录`，仅 `upgrade_order_create` 回 `1002：请先登录`。CSRF 由 `LegacyCsrfGuard::check()` 负责：请求头 `X-Requested-With` 必须恰为 `XMLHttpRequest`，且 `Origin` 为空或其主机等于去掉端口的 `Host`，否则回 `1001：参数错误`（v10 的 `__token__`／session 分支在 v11 不实现）；需要 CSRF 的动作是 `push_subscribe`、`push_unsubscribe`、`add_ulog`（仅 Cookie 会话，JWT Bearer 免）、`upgrade_order_create`，顺序均为先登录后 CSRF。

响应信封默认 `{code,msg,info}`（成功 `code=1`，`info` 为空时省略）；`ajax_upgrade_data` 与 `upgrade_order_create` 用 `{code,msg,data}`。时间字段均为 Unix 秒整数；分页的 `page`／`limit` 取值越界时钳制而非报错（`limit` 钳到 1 至 100）。下层 Service 抛出但本层未单独映射的错误按「回落码：错误码字符串」输出，即 `code` 为回落码、`msg` 为英文错误码字面量（如 `validation_failed`），表中以「回落 `<code>：<错误码>`」标注。限流命中或 Valkey 不可用（fail-closed）统一映射为 `1020`。登录／注册本层不接收图形验证码，见「发现」。本控制器的偏离在设计文档只记在类文档的「与 v10 仍然成立的偏离」1 至 7 条，设计文档偏离表（D1 至 D100）没有 User 条目，表中「偏离」列只列真实存在的 D 编号。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 空 body（`html` 空响应），无 JSON 信封 | 无 | `LegacyUserService::handle`（match 臂直接返回空响应） | 无（v10 原有的空 index 动作） |
| `login` | 否 | `user_name`（string，必填，trim；形如邮箱时按会员邮箱查，同邮箱取状态正常、id 最小的一个，照 v10 `User::login()`，）<br>`user_pwd`（string，必填，trim）<br>`verify`（string，`user.login_verify` 开启时必填：先 `GET /verify/index`（v10 `index.php/verify/index` 301 到此）取图，带同一会话 Cookie `mac_verify_sid` 提交图中答案，一次性，） | `code=1`，`msg=登录成功`，`info`：`user_id`／`user_name`／`user_nick_name`／`user_email`／`user_phone`／`group_id`／`user_points`／`user_exp`（恒 0）／`user_reg_time`／`user_portrait`／`user_invite_code`；同时下发 Cookie `user_id`／`user_name`／`group_id`／`group_name`／`user_check`／`user_portrait`（30 天），并重置 `user.random` | `1001：账号或密码不能为空`<br>`1002：验证码错误`（`user.login_verify` 开启且 `verify` 缺失、错误、过期或会话 Cookie 不对）<br>`1003：账号或密码错误`（账号不存在、口令错误、状态非正常均同此）<br>`1020：登录尝试过于频繁，请稍后再试`（默认 IP 每 60 秒 10 次；`user.strict_rate_limit` 开启后按 IP 900 秒 30 次、账号加 IP 900 秒 5 次、账号 900 秒 50 次；Valkey 不可用同） | `LegacyUserService::login` | v10 控制器不把 `verify` 传给 model，开关一开恒 1002（v10 缺陷，偏离类别 3） |
| `register` | 否 | `user_name`（string，必填，trim；只含字母数字，至少 6 位）<br>`user_pwd`（string，必填，trim）<br>`user_pwd2`（string，必填，须等于 `user_pwd`）<br>`verify`（string，`user.reg_verify` 开启时必填，取法同 `login`）<br>`to`、`code`（string，`user.reg_phone_sms` 开启时为手机号与短信码，否则 `user.reg_email_sms` 开启时为邮箱与邮件码；码由 `POST /api/auth/register/code` 发送）<br>`invite_code`（string，可选；查无此码或邀请人状态异常时静默忽略）<br>`uid`（int，可选；`invite_code` 为空时按会员 id 指定邀请人，不存在则忽略） | `code=1`，`msg=注册成功`，`info` 同 `login` 并下发同一组 Cookie；`user.reg_status` 为 false 时 `msg=注册成功，待审核后可登录`，`info={pending:true}`，不下发 Cookie | `1002：请输入完整信息`<br>`1004：两次密码输入不一致`<br>`1006：用户名只能包含字母和数字，请更换`<br>`1007：参数错误：名称最少不能低于6个字符`<br>`1001：当前未开放注册`<br>`1003：验证码错误`<br>`1008：用户名包含敏感词`<br>`1005：该用户名已被注册`<br>`1007：密码强度不符合要求`<br>`1009：当前 IP 今日注册数已达上限`<br>`9001：参数错误`（开了短信/邮件验证却缺 `to`/`code`）<br>`9002：验证信息错误，请重试`（短信/邮件码错误或过期）<br>`1001：邮箱域名不允许`<br>`1011：手机号已被使用，请更换`<br>`1012：邮箱已被使用，请更换`<br>`1020：注册尝试过于频繁，请稍后再试`（仅 `user.strict_rate_limit` 开启或 Valkey 不可用时）<br>`1010：注册失败`（落库后读不回会员） | `LegacyUserService::register` | 无 |
| `login_or_register` | 否 | `user_name`（string，必填，trim；存在性判断只读 POST 体与路径参数，不读 GET 查询串；照 v10 `loginOrRegister()` 只按会员名，不按邮箱，）<br>`user_pwd`（string，登录或注册分支必填）<br>`invite_code`（string，可选，仅注册分支；查无此码静默忽略） | 账号已存在按 `login` 处理（不校验图形码），否则自动注册（`msg=注册成功并已登录`）；成功时顶层追加 `action`（`login` 或 `register`），并保留 Set-Cookie。自动注册照 v10 只看会员系统总开关、用户名、过滤词、`reg_num`，不看 `user.reg_open`、图形码、短信/邮件码 | `1001：账号不能为空`<br>`1005：用户功能未开放`（账号不存在且会员系统总开关 `user.status` 关闭，照 v10 `model/User.php:539`，）<br>`1006：用户名只能包含英文和数字，3-30位`<br>`1008：用户名包含敏感词`<br>`1009：今日注册次数已达上限`<br>`1010：密码强度不符合要求`<br>`1011：注册失败，请稍后重试`<br>登录分支同 `login`（`1002` 除外） | `LegacyUserService::loginOrRegister` | 密码规则沿用 v11 `PasswordPolicy`，不是 v10 的 ≥6 位（偏离类别 2） |
| `logout` | 否 | 无 | `code=1`，`msg=已退出登录`，无 `info`；把六个 Cookie（`user_id`／`user_name`／`group_id`／`group_name`／`user_check`／`user_portrait`）置空并过期，不改 `user.random`，已签发的 JWT 不失效 | 无 | `LegacyUserService::logout` | 无 |
| `get_info` | 是 | 无 | `code=1`，`msg` 为空串，`info`：`user_id`／`user_name`／`user_nick_name`／`user_email`／`user_phone`／`user_qq`／`group_id`／`user_points`／`user_exp`（恒 0）／`user_integral`（等于 `user_points`）／`user_invite_code`／`user_invite_count`／`user_reg_time`／`user_status`／`user_portrait` | `1401：请先登录` | `LegacyUserService::getInfo` | 无 |
| `update_info` | 是 | `user_nick_name`（string，可选，非空才更新）<br>`user_email`（string，可选，非空才更新）<br>`user_phone`（string，可选，非空才更新）<br>`user_qq`（string，可选，非空才更新）<br>`user_old_pwd`、`user_new_pwd`（string，改密时两者都要非空） | `code=1`，`msg=更新成功`，无 `info`。资料与改密在同一事务内：任何一项失败整体不写（照 v10 先校验旧密码再一次更新，） | `1401：请先登录`<br>`1001：没有需要更新的内容`<br>回落 `1001：validation_failed`（昵称、邮箱、QQ、手机格式不合规，或新密码与旧密码相同）<br>`1012：原密码错误`<br>`1007：新密码强度不符合要求`<br>`1020：尝试过于频繁，请稍后再试`（旧密码校验每会员 900 秒 5 次） | `LegacyUserService::updateInfo` | 无 |
| `get_my_invite` | 是 | 无 | `code=1`，`msg` 为空串，`info`：`user_id`／`user_name`／`user_nick_name`／`user_invite_code`／`user_invite_count`／`user_reg_time` | `1401：请先登录` | `LegacyUserService::getMyInvite` | 无 |
| `get_invite_list` | 是 | `user_id`（int，可选，非空时必须等于当前会员 id）<br>`page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100） | `code=1`，`msg` 为空串，`info`：`user`（当前会员 6 字段，同 `get_my_invite`）／`page`／`limit`／`total`／`list`；`list` 每项含一级下线 6 字段（`user_id`／`user_name`／`user_nick_name`／`user_invite_code`／`user_invite_count`／`user_reg_time`）加 `sub_invitees`（二级下线同 6 字段数组）／`sub_invitees_count` | `1401：请先登录`<br>`1001：user_id 与当前登录会员不一致` | `LegacyUserService::getInviteList` | 无 |
| `get_list` | 否 | `name`（string，可选，模糊匹配用户名，非字符串报错）<br>`nickname`（string，可选，模糊匹配昵称，非字符串报错）<br>`offset`（int，可选，默认 0，最小 0）<br>`limit`（int，可选，默认 20，钳到 1 至 100）<br>`time_start`、`time_end`（int，可选，Unix 秒，按注册时间闭区间）<br>`orderby`（string，可选，仅识别 `reg_time`，排序恒为注册时间倒序）<br>`id`／`phone`／`email`／`qq`／`group_id` 任一非空即拒绝 | `code=1`，`msg` 为空串，`info`：`offset`／`limit`／`total`／`rows`；`rows` 每项 `user_id`／`user_name`／`user_nick_name`／`user_reg_time`；只列状态为 1 的会员 | `1001：不支持的参数：<参数名>`（`id`／`phone`／`email`／`qq`／`group_id`）<br>`1001：参数格式错误：<参数名>`（`name`／`nickname` 非字符串） | `LegacyUserService::getList` | 无 |
| `get_detail` | 否 | `id`（int，必填，至少 1） | `code=1`，`msg` 为空串，`info`：`user_id`／`user_name`／`user_nick_name`／`user_reg_time`／`user_portrait`（仅状态为 1 的会员） | `1001：参数错误：id`<br>`1002：会员不存在` | `LegacyUserService::getDetail` | 无 |
| `find_password` | 否 | `user_email`（string，可选，trim）<br>`user_phone`（string，可选，trim，二者至少给一个，同时给时手机号优先） | `code=1`，`msg=验证码已发送`，无 `info`（只发验证码，不在本动作内重置密码） | `1001：请提供邮箱或手机号`<br>`1002：会员不存在`（该邮箱或手机号无对应会员）<br>`1020：请求过于频繁，请稍后再试`（验证码单目标限频或全站每小时上限）<br>回落 `1001：<错误码>` | `LegacyUserService::findPassword` | 无 |
| `push_vapid` | 否 | 无 | `code=1`，`msg` 为空串，`info`：`enabled`（int，0 或 1）／`vapid_public`（string，未配置时为空串） | 无 | `LegacyUserService::pushVapid` | 无 |
| `push_subscribe` | 是（并需 CSRF） | `endpoint`（string，必填）<br>`keys[p256dh]`、`keys[auth]`（string，可选，也可平铺传 `p256dh`、`auth`）<br>请求头 `User-Agent` 作为订阅来源记录 | `code=1`，`msg=订阅成功`，无 `info` | `1401：请先登录`<br>`1001：参数错误`（CSRF 未过）<br>`1020：请求过于频繁，请稍后再试`（同一来源 IP 在 `webpush.subscribe_timespan` 秒内重复提交）<br>回落 `1001：push_endpoint_blocked`（`endpoint` 为空、非 https 或命中 SSRF 黑名单） | `LegacyUserService::pushSubscribe` | 无 |
| `push_unsubscribe` | 是（并需 CSRF） | `endpoint`（string，必填，trim） | `code=1`，`msg=已取消订阅`，无 `info`（订阅不存在同样成功，幂等） | `1401：请先登录`<br>`1001：参数错误`（CSRF 未过）<br>`1001：参数错误：endpoint` | `LegacyUserService::pushUnsubscribe` | 无 |
| `get_ulog` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100）<br>`type`（int，可选；`1` 浏览、`2` 收藏、`3` 想看、`4` 播放、`5` 下载；其它取值返回空列表；不传时只聚合 2、3、4，不含 1 与 5）<br>`mid`（int，可选，按模块过滤） | `code=1`，`msg` 为空串，`info`：`page`／`limit`／`total`／`list`／`rows`（与 `list` 相同）；每项 `ulog_id`／`ulog_mid`／`ulog_type`／`ulog_rid`／`ulog_sid`／`ulog_nid`／`ulog_point`／`ulog_duration`／`ulog_time` | `1401：请先登录` | `LegacyUserService::getUlog` | 无 |
| `get_read_chapters` | 是 | `mid`（int，必填，只接受 `2` 文章或 `12` 漫画）<br>`rid`（int，必填，至少 1）<br>`sid`（int，漫画必填且至少 1，文章忽略） | `code=1`，`msg` 为空串，`info`：`mid`／`rid`／`sid`（文章恒为 1）／`read_chapters`（int 数组，去重升序）／`read_count`／`last_chapter`／`last_read_time`（无记录为 0） | `1401：请先登录`<br>`1001：参数错误` | `LegacyUserService::getReadChapters` | 无 |
| `add_ulog` | 是（Cookie 会话另需 CSRF，JWT Bearer 免 CSRF） | 以下均取自 POST 体：<br>`mid`（int，必填，至少 1）<br>`rid`（int，必填，至少 1）<br>`type`（int，必填，至少 1；`1` 浏览、`2` 收藏、`3` 想看、`4` 播放、`5` 下载）<br>`sid`（int，可选，默认 0）<br>`nid`（int，可选，默认 0）<br>`mid` 为 1 且 `type` 为 4 或 5 时先过收费门槛 | `code=1`，`msg=保存成功`，`info`：9 个 `ulog_*` 字段（同 `get_ulog` 每项）加 `msg`（`保存成功`） | `1401：请先登录`<br>`1001：参数错误`（CSRF 未过，或 `mid`／`rid`／`type` 小于 1）<br>`1002：获取失败`（`mid` 为 1 且 `type` 为 4 或 5 时影片不存在或在回收站）<br>`2001：收费收据需单独记录`（该片对应维度定价大于 0 且未解锁）<br>`1001：该类型 v11 暂不支持记录`（`type` 不在 1 至 5）<br>`1020：请求过于频繁，请稍后再试`（写入每会员 60 秒 120 次；`type=5` 分支不捕获，见「发现」）<br>回落 `1001：validation_failed`（`mid` 不在白名单等）<br>回落 `1001：not_found`（`type=4` 播放目标不存在） | `LegacyUserService::addUlog` | D97 |
| `del_ulog` | 是 | `all`（string，可选，值为 `1` 时按类型清空）<br>`type`（string，`all=1` 时必填，只接受 `1` 至 `5`）<br>`ids`（string，可选，逗号分隔的 `ulog_id`）<br>`ulog_id`（int，可选，`ids` 为空时用） | `code=1`，`msg=删除成功`，无 `info`（逐条删除时他人或不存在的记录静默跳过） | `1401：请先登录`<br>`1001：缺少 type 参数`<br>`1001：缺少 ids 参数` | `LegacyUserService::delUlog` | 无 |
| `get_plog` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100）<br>`filter`（string，可选；`income` 取类型码 1、2、3、4、5、6、10、11 与 v11 新编的 14、15、16，`expense` 取 7、8、9；12（商城兑换）、13（秒杀购买）是 v10 已有码但 v10 api 入口不纳入，旧入口同样不纳入；其它值不过滤） | `code=1`，`msg` 为空串，`info`：`page`／`limit`／`total`／`pagecount`／`list`／`rows`（与 `list` 相同）；每项 `plog_id`／`plog_type`（int，v10 数字码 1–13；v11 新编 14＝注册赠送积分、15＝邀请里程碑奖励、16＝秒杀到账；其余 v11 独有业务为 0）／`plog_points`／`plog_type_text`／`plog_remarks`／`plog_time` | `1401：请先登录` | `LegacyUserService::getPlog` | 无 |
| `del_plog` | 是 | 取自 POST 体：<br>`ids`（string，可选，逗号分隔的流水 id）<br>`all`（string，可选，值为 `1` 时清空本人全部流水） | `code=1`，`msg=删除成功`，无 `info`（只删 `points_log` 记录，不改 `user.points`） | `1401：请先登录`<br>`1001：参数错误`（`ids` 与 `all` 都没给，或 `ids` 解析后为空） | `LegacyUserService::delPlog` | 无 |
| `get_orders` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100） | `code=1`，`msg` 为空串，`info`：`page`／`limit`／`total`／`pagecount`／`list`／`rows`（与 `list` 相同）；每项 `order_id`／`user_id`／`user_name`／`order_status`／`order_code`／`order_price`（string）／`order_time`／`order_points`／`order_pay_type`／`order_pay_time`／`order_remarks` | `1401：请先登录` | `LegacyUserService::getOrders` | 无 |
| `get_favorites_status` | 是 | `vod_ids`（string，必填，逗号分隔的 id）<br>`mid`（int，可选，默认 1）<br>`ulog_type`（int，可选，默认 2；只有 2、3、4 会查表，其它取值全部判为未收藏） | `code=1`，`msg` 为空串，`info`：`total`／`rows`；`rows` 每项 `rid`／`is_fav`（0 或 1）／`ulog_id`（未命中为 0） | `1401：请先登录`<br>`1001：缺少 vod_ids 参数` | `LegacyUserService::getFavoritesStatus` | 无 |
| `get_reward_list` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100）<br>`level`（int，可选，默认 1，只认 1、2、3，其它回落为 1，对应一、二、三级下线） | `code=1`，`msg` 为空串，`info`：`page`／`limit`／`total`／`list`（无 `rows`、无 `pagecount`）；每项 `user_id`／`user_name`／`user_nick_name`／`user_invite_code`／`user_invite_count`／`user_reg_time` | `1401：请先登录` | `LegacyUserService::getRewardList` | 无 |
| `ajax_upgrade_data` | 按条件（游客也可访问，登录只影响会员字段） | 无 | `code=1`，`msg=ok`，`data`：`is_login`（bool）／`user_points`／`user_group_id`（游客为 1）／`expire_mode`（`guest` 或 `permanent` 或 `date`）／`expire_date`（string 或 null）／`member_mode`（`guest` 或 `member`）／`member_name`（string 或 null）／`groups`；`groups` 每项 `group_id`／`group_name`，并对 `day`、`week`、`month`、`year` 各有 `group_points_<档>`／`price_<档>`（积分除以 `pay.scale`，保留两位小数）／`activity_countdown_<档>`／`is_activity_<档>`（0 或 1） | 无 | `LegacyUserService::ajaxUpgradeData` | D100 |
| `upgrade_order_create` | 是（并需 CSRF） | 取自 POST 体：<br>`group_id`（int，必填，至少 3）<br>`long`（string，必填，枚举 `day`／`week`／`month`／`year`）<br>`coupon_user_id`（int，可选，缺省／0 = 不用券，领取记录 id，） | `code=1`，`msg=下单成功`，`data`：`order_id`／`order_code`／`order_price`（数值，券后现金）／`order_points`（原价积分）／`pay_url`（形如 `/user/pay?order_code=<订单号>`）；只建待支付现金订单，券只减现金、升级授予按原价，支付回调后核销并升级 | `1002：请先登录`<br>`1001：参数错误`（CSRF 未过）<br>`1003：参数错误`（`long` 不在枚举或 `group_id` 小于 3）<br>`1004：会员组不存在或不可购买`（含价格折算后不足 1 积分的免费组）<br>回落 `1004：internal_error`（订单号多次重试仍冲突）<br>用券失败（`CouponPricingException` 原样）：`1003：优惠券已下架`、`1004：优惠券尚未开始`、`1005：优惠券已过期`、`1010：优惠券不属于当前用户`、`1010：优惠券已使用`、`1011：优惠券已被其他订单占用`、`1012：订单金额未达满减门槛`、`1013：优惠券场景不匹配`、`1014：优惠券适用目标不匹配`、`1015：全额抵扣券不能创建零元订单` | `LegacyUserService::upgradeOrderCreate` | D79, D80, D100 |
| `get_notify_list` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100） | `code=1`，`msg` 为空串，`info`：`page`／`limit`／`total`／`pagecount`／`unread`／`list`／`rows`（与 `list` 相同）；每项 `notify_id`／`notify_title`／`notify_content`／`notify_isread`（0 或 1）／`notify_time` | `1401：请先登录`<br>回落 `1001：notify_disabled`（`notify.enabled` 关闭） | `LegacyUserService::getNotifyList` | 无 |
| `get_notify_unread` | 是 | 无 | `code=1`，`msg` 为空串，`info`：`unread`（int） | `1401：请先登录`<br>回落 `1001：notify_disabled` | `LegacyUserService::getNotifyUnread` | 无 |
| `read_notify` | 是 | 取自 POST 体：<br>`all`（string，可选，值为 `1` 时全部标记已读）<br>`ids`（string，可选，逗号分隔的通知 id，`all` 不为 `1` 时必填） | `code=1`，`msg=操作成功`，无 `info` | `1401：请先登录`<br>`1001：参数错误`（`ids` 解析后为空）<br>回落 `1001：not_found`（通知不存在或不属于本人也非广播）<br>回落 `1001：too_many_requests`（标记已读限流）<br>回落 `1001：notify_disabled` | `LegacyUserService::readNotify` | 无 |
| `del_notify` | 是 | 取自 POST 体：<br>`ids`（string，必填，逗号分隔的通知 id） | `code=1`，`msg=删除成功`，无 `info`（只删 `user_id` 为本人的定向通知，广播通知删不掉） | `1401：请先登录`<br>`1001：参数错误`（`ids` 解析后为空） | `LegacyUserService::delNotify` | 无 |

#### 发现

- 设计文档 §4.2 动作表称 `login`／`register` 成功后「签发 Cookie（或返回 JWT）」；v10 这两个动作只写 Cookie，JWT 由 `api.php/auth/jwt` 签发。
- 设计文档 §4.2 动作表把 `get_plog`／`del_plog` 写成「播放记录」、`get_reward_list` 写成「积分/奖励流水」、`get_orders` 写成「v11 无列表端点」；代码里 `get_plog`／`del_plog` 操作积分流水 `points_log`，`get_reward_list` 返回的是一二三级下线会员列表，`get_orders` 直查 `payment_order` 表，三处均与该表的描述不符。
- 设计文档 §14.2 第 5、6 项（下载无落点、`get_orders` 待接 `listOwn()`）已被 §15 与当前代码取代：`type=5` 已接入下载历史并开放写入，`get_orders` 维持直查 `payment_order`。
- 设计文档偏离表（D1 至 D100）没有 `User` 控制器条目，本控制器的偏离只存在于 `LegacyUserService` 类文档的「与 v10 仍然成立的偏离」1 至 7 条（`type=5` 收费门槛、现金金额精度、升级失败回滚、重复下单不去重、`get_orders` 字段、`del_notify` 无法删广播、登录限流合并），故「偏离」列仅 `add_ulog`、`ajax_upgrade_data`、`upgrade_order_create` 按相关 D 编号（D97、D100、D79、D80）填写。
-  已合入后：`upgrade_order_create` 增加可选 `coupon_user_id`，用券码与 `order/create` 同一套 `CouponPricingException` 字面量；`order_price` 为券后现金、`order_points` 仍原价。对账用例只比对动作增减，不抓字段，本行以 `LegacyUserService::upgradeOrderCreate` 源码为准。
- 下层 Service 异常的回落输出把 `msg` 写成英文错误码（如 `validation_failed`、`not_found`、`too_many_requests`、`notify_disabled`、`push_endpoint_blocked`、`invite_code_invalid`），而其余失败都是中文文案；`read_notify` 的限流甚至回 `1001` 而不是其它动作使用的 `1020`，疑似与 v10 的字面量不一致，v10 出处未在设计文档中给出，未核对。
- 三种未登录码并存：绝大多数动作 `1401`，`upgrade_order_create` 为 `1002`，`UserPm` 全部为 `1010`；代码注释称均为 v10 字面量，但设计文档没有逐动作出处，未核对。
- `login_or_register` 判断账号是否存在时只读 `$request->post()`：`user_name` 若仅放在 GET 查询串，会回 `1001：账号不能为空`，即使 `login` 动作本身从 `param()` 读取并接受 GET；v10 是否同样只读 POST 未核对。
- `add_ulog` 的 `type=5` 分支直接调用 `UserRecordService::recordDownload()`，未包 try/catch，写入限流（`TooManyRequests`）不会映射成 `1020`，而是由全局异常处理输出 v11 信封；同动作其它类型分支则映射为 `1020`。`del_ulog` 的逐条删除循环吞掉全部 `ApiException`（包括限流），`all=1` 的 `type` 为 2、3、4 时调用 `clear()` 同样不捕获限流异常。
- `update_info` 先写资料、再改密码，两步不在同一事务：改密失败（`1012`／`1007`／`1020`／回落 `1001`）时已通过的资料更新不回滚。
- `del_ulog`、`del_plog`、`del_notify`、`read_notify`、`update_info` 这几个写动作没有 CSRF 校验，只有 `push_subscribe`、`push_unsubscribe`、`add_ulog`、`upgrade_order_create` 有；是否与 v10 的逐动作 CSRF 挂载一致，设计文档未记录，未核对。
- `get_ulog` 不传 `type` 时默认聚合不含浏览（1）与下载（5），类文档已列为已知小缺口；`user_exp` 在 `login`／`register`／`get_info` 中硬编码为 0（v11 无经验值），类文档偏离清单未列此项。
- `get_favorites_status` 对 `vod_ids` 的个数没有上限，`get_list` 的 `orderby` 只认 `reg_time` 且排序方向恒为倒序（其它取值被忽略），均为代码事实，未与 v10 逐项核对。
- 未知动作的 `404：未找到该动作` 兜底来自批次四既定做法，设计文档偏离表只对 `Manga`／`Config` 记了 D24，`User` 未单独登记。

### `user_pm`（LegacyUserPmService）

对应 v10 `application/api/controller/UserPm.php`（挂 `PublicApi` trait，5 个公开动作）。入口 `api.php/user_pm/<动作>`，总网关（`legacy.publicapi_status`／`publicapi_charge`／`publicapi_auth`，关闭时纯文本 `closed`、IP 未授权时纯文本 `域名未授权`）与登录识别（`LegacyUserAuthResolver`：JWT 优先，否则 Cookie `user_id`／`user_name`／`user_check`）与 `User` 控制器完全相同；除 `index` 外全部动作要求登录，未登录统一回 `1010：请先登录`（不是 `1401`）。

唯一需要 CSRF 的动作是 `send`（`LegacyCsrfGuard::check()`：`X-Requested-With` 必须为 `XMLHttpRequest` 且 `Origin` 为空或与 `Host` 主机一致，否则 `1001：参数错误`），且没有 JWT 免 CSRF 的分支。 起错误码与 `conversation(s)` 的响应形状照 v10（`api/controller/UserPm.php`、`common/model/UserPm.php`）；会话、会话列表、未读数只算 `status=1`（后台未屏蔽）的私信。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 空 body（`html` 空响应），无 JSON 信封 | 无 | `LegacyUserPmService::handle`（match 臂直接返回空响应） | 无（v10 原有的空 index 动作） |
| `send` | 是（并需 CSRF） | `to_uid`（int，必填，至少 1）<br>`content`（string，必填，trim 后非空；超过 500 字截断） | `{"code":1,"msg":"发送成功","info":{"pm_id":<新私信 id>}}`；收件人收到一条 `pm.new` 站内通知 | `1010：请先登录`<br>`1001：参数错误`（CSRF 未过，或 `to_uid` 小于 1）<br>`1002：私信内容不能为空`<br>`1002：不能给自己发私信`<br>`1003：发送过于频繁，请稍后再试`（`pm.rate_max`／`pm.rate_window`，出厂 3 秒 1 条）<br>`1004：只有互相关注的用户才能发送私信`（未互关；收件人不存在时也是它，照 v10；被对方拉黑、`pm.allow_stranger` 打开后对方拒收陌生人也回它）<br>`1005：目标用户不存在`（仅 `pm.allow_stranger` 打开时可达）<br>`1006：内容包含敏感词`<br>`1007：私信功能已关闭`（`pm.enabled` 关闭，v11 才有） | `LegacyUserPmService::send` | 拉黑（v11 会员功能）回 1004 |
| `conversation` | 是 | `peer_uid`（int，必填，至少 1）<br>`page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 50，钳到 1 至 100） | `{code:1,msg:"数据列表",page,pagecount,limit,total,list}`；先把对方发来的未读标记已读；`list` 取按 id 倒序的一页再反转成正序，每项 `pm_id`／`from_uid`／`to_uid`／`pm_content`（v10 `mac_filter_xss` 形态）／`pm_time`（Unix 秒）／`pm_read`（0/1）／`pm_status`（恒 1）／`from_portrait`／`pm_time_text`（`Y-m-d H:i:s`） | `1010：请先登录`<br>`1001：参数错误`（`peer_uid` 小于 1） | `LegacyUserPmService::conversation` | 无 |
| `conversations` | 是 | `page`（int，可选，默认 1，最小 1）<br>`limit`（int，可选，默认 20，钳到 1 至 100） | `{code:1,msg:"数据列表",page,pagecount,limit,total,list}`；每项 `peer_uid`／`peer_name`（昵称优先，无昵称用用户名）／`peer_portrait`／`last_pm_id`／`last_content`（前 100 字）／`last_time`（Unix 秒）／`unread`，按最新消息倒序，只统计当前会员未删除、未被屏蔽的消息 | `1010：请先登录` | `LegacyUserPmService::conversations` | 无 |
| `unread` | 是 | 无 | `{"code":1,"msg":"ok","info":{"unread":N}}`，`to_uid` 为当前会员、`is_read=0`、`deleted_by_to=0`、`status=1` 的行数（`PmService::unreadCount()`） | `1010：请先登录` | `LegacyUserPmService::unread` | 无 |

#### 发现

- `pm.enabled` 开关只在 `send` 生效（`PmService::send()` 内部校验）；`conversation`、`conversations`、`unread` 不受该开关影响，开关关闭时仍可读取历史私信。
- `conversation` 在取消息列表之前先调用 `markRead()`，且该调用不在 try/catch 内、也没有 CSRF 校验，属于带副作用的读取动作；代码注释称与 v10 同一顺序，v10 出处未在设计文档给出，未核对。
- `send` 要求 CSRF 但没有 `User::add_ulog` 那样的 JWT Bearer 免 CSRF 分支，纯 JWT 调用方（无 `X-Requested-With`）调用 `send` 会回 `1001：参数错误`；v10 `UserPm::send` 是否如此未核对。
- 设计文档偏离表（D1 至 D100）没有 `UserPm` 条目，`LegacyUserPmService` 类文档也已移除旧的「与 v10 的偏离」一节，故「偏离」列全部为「无」。

### `auth`（LegacyAuthApiService，、#616）

对应 v10 `application/api/controller/Auth.php` 的三个动作：`jwt`（`:361-409`，）、`me`（`:33-80`）、`permission`（`:97-338`，）。认领 `api.php/auth/<jwt|me|permission>`；不过 `publicapi_*` 网关。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `jwt` | 否 | POST：`user_name`（必填，trim）<br>`user_pwd`（必填，trim）<br>`verify`（`user.login_verify` 开启时必填，验证码）<br>`captcha_id`（同上，v11 新增） | `{"code":1,"msg":"ok","info":{"token_type":"Bearer","access_token":<JWT>,"expires_in":<legacy.jwt_ttl>}}`；JWT 载荷依次 `iss`（`legacy.jwt_iss`，trim 后为空用 `maccms`）、`iat`、`exp`、`sub`（字符串会员 id）、`rnd`，与 v10 `JwtService::encode()` 逐字节同形；登录换新 `user.random`（此前的 Cookie 与 JWT 失效），不写 Cookie；写 `login`、`api_token` 两条风控日志 | `1004：JWT disabled`（`legacy.jwt_enabled` 关闭或 `jwt_secret` 不足 32 字符，先于一切判断）<br>`1001：POST required`<br>`1001：请填写必填项`（名或密码为空串或 `"0"`，同 v10 `empty()`）<br>`1002：验证码错误`<br>`1003：获取用户信息失败`（账号不存在、口令错误、状态非正常均同此）<br>`1020：登录尝试过于频繁，请稍后再试`（同 `login`） | `LegacyAuthApiService::jwt` | 验证码需另带 `captcha_id`（v11 无会话，架构强制）；名称形如邮箱时按邮箱登录 |
| `me` | 否 | 无 | 恒 `{"code":1,"msg":"ok","info":{...}}`；会员：`is_login=1`、`user_id`、`user_name`、`nick_name`、`group_id`（主组）、`group_name`、`points`、`user_portrait`（无头像为 v10 默认图）、`vip_expire_time`（VIP 到期 Unix 时间戳，没有为 0）；游客：`is_login=0`，其余全 0／空串 | 无（游客也是 `code=1`） | `LegacyAuthApiService::me` | 无 |
| `permission` | 否 | `mid`（1 影片／2 文章／6 漫画，必填）<br>`id`（必填）<br>`action`（可选，`play`／`read`／`download`／`comment`／`favorite`） | `{"code":1,"msg":"ok","info":{"is_login","is_vip","resource":{"mid","id"},"can_play","can_read","can_download","can_comment","can_favorite","deny_reason"}}`；`deny_reason` 取 `RESOURCE_NOT_FOUND`／`RESOURCE_OFFLINE`（五位全 0）、`NOT_LOGIN`、`VIP_REQUIRED`、`POINTS_NOT_ENOUGH`、`GROUP_PERMISSION_DENIED` 中第一个命中的，五位全 1 时为空串；带 `action` 时只回该位，该位为 1 时 `deny_reason` 为空串；VIP = 有效组含 id ≥ 3 的组（免积分） | `1001：参数错误: mid 和 id 必须`<br>`1001：参数错误: action 值无效`<br>`1001：参数错误: mid 不支持` | `LegacyAuthApiService::permission` | 会员组判定用 popedom 播放列（可播可读）与下载列（可下载），不用 v10 写错的详情列／播放列；VIP 专属按会员组现算，不读 v10 从不写入的 `type_extend.type_is_vip_exclusive`（均为类别 3）；回收站内容按不存在 |

## G1 内容浏览与检索

### `vod`（LegacyVodApiService）
v10 对应 `application/api/controller/Vod.php`（挂 `PublicApi` trait）；全部动作游客可访问，登录态（v10 凭证：JWT 或 Cookie 三件套，不认 v11 原生 Bearer）只影响 `get_detail`/`get_banner` 的收藏标记，以及 `get_detail`/`get_play_info`/`get_down_info` 的地址是否置空。入口先过总网关：`legacy.publicapi_status` 关闭输出纯文本 `closed`；`legacy.publicapi_charge` 开启且 IP 不在 `legacy.publicapi_auth`（`#` 分隔）内输出纯文本 `域名未授权`；未知动作 `404：未找到该动作`。
信封：成功 `{code:1,msg,info}`（列表 `info` 为 `offset/limit/total/rows`，聚合/热门类为 `info.total/rows`）；`update_hits`/`digg`/`update_score` 的结果在 `data` 键而不是 `info`；`suggest` 是顶层 `{code,msg,page,pagecount,limit,total,list,url}`。
校验失败统一 `1001：参数错误: <文案>`，按 `RULES` 定义顺序取第一个失败字段，文案模板：`<字段>不能为空`／`<字段>必须是数字`／`<字段>只能在 <min> - <max> 之间`／`<字段>长度不能超过 <n>`／`<字段>必须在 <列表> 范围内`；上限常量 `9223372036854775807` 即 `PHP_INT_MAX`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，响应体为空串（v10 空方法体） | 网关：纯文本 `closed`／`域名未授权` | `AbstractLegacyApiService::emptyIndex` | 无（v10 原有的空 index 动作） |
| `get_list` | 否 | `id`（number，可选，0 至 9223372036854775807，等值过滤）<br>`offset`（number，可选，默认 0，0 至 9223372036854775807）<br>`limit`（number，可选，默认 20，1 至 500，拒绝式）<br>`orderby`（可选，枚举 hits,up,pubdate,hits_week,hits_month,hits_day,score，缺省按更新时间倒序，再 id 倒序）<br>`type_id`（number，可选，大于 0 时匹配 type_id 或 type_id_1）<br>`vod_letter`（可选，最长 10，`0` 视为未传）<br>`vod_name`（最长 50）<br>`vod_tag`（最长 20）<br>`vod_blurb`（最长 20）<br>`vod_class`（最长 10）<br>`vod_area`（最长 20）<br>`vod_year`（最长 10）<br>`vod_lang`（最长 20）<br>`vod_level`（最长 50，逗号被格式化剥掉，多值实际失效）<br>`vod_state`（最长 20）<br>`vod_isend`（number，枚举 0,1）<br>`vod_actor`（最长 128）；文本类经 `format_sql_string` 净化 | `code=1`，`msg=获取成功`，`info.offset`/`info.limit`（原样回显请求值）、`info.total`（int）、`info.rows`（数组，每项为 `vod_id,vod_en,vod_name,vod_sub,vod_pic,vod_actor,vod_hits,vod_hits_day,vod_hits_week,vod_hits_month,vod_time,vod_remarks,vod_duration,vod_score,vod_area,vod_year,vod_class,vod_lang,vod_version,vod_state,vod_blurb,vod_points_play,vod_isend,type_id,type_id_1` 加 `vod_link`、`vod_play_link`（`playlink.btn` 关闭时为空串）、`type_is_vip_exclusive`）；只过滤 `status=1`，不过滤回收站 | 1001：参数错误: 校验文案（如 `limit只能在 1 - 500 之间`、`orderby必须在 hits,up,pubdate,hits_week,hits_month,hits_day,score 范围内`、`vod_isend必须在 0,1 范围内`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getList` | D7，D27 |
| `get_detail` | 按条件（登录后才有真实 `is_fav`/`fav_ulog_id`，播放/下载地址按解锁判定置空） | `vod_id`（number，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info` 为 v10 `mac_vod` 整行（去掉 `vod_play_url`/`vod_play_server`/`vod_play_note`/`vod_down_url`/`vod_down_server`/`vod_down_note`；`vod_pwd`/`vod_pwd_play`/`vod_pwd_down` 输出 0 或 1）加 `vod_link`、`vod_play_list`（每组 `from`、`player_info{show,from}`、`urls[{name,url}]`）、`vod_down_list`（每组 `from`、`urls`）、`type_is_vip_exclusive`、`is_fav`、`fav_ulog_id`、`user_has_up`；过滤回收站，不看审核状态 | 1001：参数错误: 校验文案（如 `vod_id不能为空`、`vod_id必须是数字`）<br>1001：数据不存在（含已进回收站）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getDetail` | D7 |
| `get_year` | 否 | `type_id_1`（number，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info.total`（int）、`info.rows`（该一级分类下去重后的非空年份字符串数组）；不看状态与回收站 | 1001：参数错误: 校验文案（如 `type_id_1不能为空`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getDistinct` | 无 |
| `get_class` | 否 | `type_id_1`（number，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（该一级分类下去重后的非空分类词字符串数组，取自 `content_class` 关联表）；不看状态与回收站 | 1001：参数错误: 校验文案（如 `type_id_1不能为空`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getDistinct` | 无 |
| `get_area` | 否 | `type_id_1`（number，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（该一级分类下去重后的非空地区字符串数组）；不看状态与回收站 | 1001：参数错误: 校验文案（如 `type_id_1不能为空`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getDistinct` | 无 |
| `get_banner` | 按条件（登录后 `is_fav`/`fav_uid` 才有真实值） | `num`（int，可选，默认 5，负数返回空列表；0 与超过 60 一律钳到 `[1,60]`， 不再有 TP5 `LIMIT <start>`）<br>`start`（int，可选，默认 0，负数取 0）<br>`level`（字符串，可选，默认 `9`，逗号分隔多值） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项为 `vod_id,vod_name,vod_sub,vod_pic,vod_pic_slide,vod_actor,vod_director,vod_score,vod_content,vod_blurb,vod_remarks,vod_duration,vod_year,vod_area,vod_class,vod_lang,vod_version,vod_state,vod_points_play,type_id,type_id_1` 加 `vod_link`、`is_fav`、`fav_uid`、`type_is_vip_exclusive`；`vod_content` 去标签后超过 100 字截断并加 `...`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getBanner` | D3，D7，D27 |
| `get_hot` | 否 | `num`（int，可选，默认 6，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数返回空列表）<br>`type_id`（int，可选，默认 0，大于 0 时匹配 type_id 或 type_id_1）<br>`level`（字符串，可选，逗号分隔，空或 `0` 不过滤）<br>`by`（可选，默认 `hits_month`，枚举 hits,hits_day,hits_week,hits_month,score,time，其它值回落 `hits_month`） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项为 `vod_id,vod_name,vod_sub,vod_pic,vod_actor,vod_director,vod_score,vod_remarks,vod_duration,vod_year,vod_area,vod_class,vod_lang,vod_version,vod_state,vod_blurb,vod_time,vod_hits_month,type_id,type_id_1` 加 `vod_time_text`（`m-d`）、`vod_link`、`type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getHot` | D3，D7，D27 |
| `get_latest_by_type` | 否 | `type_id`（int，必填，空或 `0` 视为缺失；匹配自身与直属子分类，负数得空结果）<br>`num`（int，可选，默认 24，夹取到 1 至 60）<br>`start`（int，可选，默认 0，负数取 0） | `code=1`，`msg=获取成功`，`info.total`（本页条数）、`info.today_new_count`（当天新增或更新的影片数，`status=1`）、`info.rows`（每项为 `vod_id,vod_name,vod_sub,vod_pic,vod_actor,vod_score,vod_remarks,vod_duration,vod_year,vod_area,vod_class,vod_lang,vod_version,vod_state,vod_blurb,vod_time,vod_isend,vod_points_play,type_id,type_id_1` 加 `vod_time_text`、`vod_link`、`type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 1001：参数错误: type_id 必须<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getLatestByType` | D7，D27，D30 |
| `get_rank` | 否 | `type_id`（int，可选，默认 0，大于 0 时匹配 type_id 或 type_id_1）<br>`num`（int，可选，默认 10，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数取 0）<br>`by`（可选，默认 `hits_month`，枚举 hits,hits_day,hits_week,hits_month,score,time，其它值回落 `hits_month`） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项为 `vod_id,vod_name,vod_pic,vod_score,vod_remarks,vod_duration,vod_hits,vod_hits_day,vod_hits_week,vod_hits_month,vod_year,vod_area,vod_class,vod_lang,vod_version,vod_state,vod_isend,vod_points_play,type_id,type_id_1` 加 `rank`（从 1 起）、`vod_link`、`type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getRank` | D3，D7，D27 |
| `update_hits` | 否 | `id`（int，必填，小于 1 即失败）<br>`type`（字符串，可选，仅等于 `update` 时累加，其它值只查询） | `code=1`，`msg=ok`，`data.hits`/`data.hits_day`/`data.hits_week`/`data.hits_month`（均为 int；累加时按 v10 公式对落库快照做日/周/月滚动后 +1，计数异步落库） | 1001：参数错误<br>1002：获取失败（不存在或已进回收站，不看审核状态）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::updateHits` | D1，D2 |
| `digg` | 否 | `id`（int，必填，小于 1 即失败）<br>`type`（字符串，可选，`up` 或 `down` 才投票；其它非空值只检查 30 秒窗口；空值只查询） | `code=1`，`msg=ok`，`data.up`/`data.down`（int，落库快照加本次实际生效的增量）；投票成功时下发 30 秒 Cookie `vod-digg-<id>=t` | 1001：参数错误<br>1002：获取失败（不存在或已进回收站）<br>1002：您已参与过了！（同身份同内容同动作 30 秒窗口内重复，或开启 `vote.rate_limit` 后超限）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::digg` | D1，D2，D5，D29 |
| `update_score` | 否 | `id`（int，必填，小于 1 即失败）<br>`score`（int，可选，大于 0 才评分，其它值只查询；上限为 `score_all` 列物理上限 16777215） | 评分成功：`code=1`，`msg=感谢您的参与，评分成功`，`data.score`（字符串，一位小数平均分）、`data.score_num`（int）、`data.score_all`（int），并下发 30 秒 Cookie `vod-score-<id>=t`；只查询：`code=1`，`msg=ok`，`data` 同三键（落库值） | 1001：参数错误（含 `id` 小于 1 与服务层校验失败）<br>1002：获取失败（不存在或已进回收站）<br>1002：您已参与过了！<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::updateScore` | D1，D2，D5，D6，D29 |
| `suggest` | 否 | `wd`（字符串，必填，去空白后经 `mac_filter_xss`、截断到 `search.search_len` 与 `search.max_length`（默认 50））<br>`limit`（int，可选，默认 10，夹取到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）、`pagecount`（int）、`limit`、`total`、`list`（每项 `id,name,en,pic,vod_link`）、`url`（`/search?wd=<编码后>&module=vod`）；Meili 命中且有可见行时 `total` 为本页条数、`pagecount` 为 1，回退 MySQL 时为全量命中数与 `ceil(total/limit)` | 999：联想搜索功能关闭中（`search.enabled` 关闭）<br>1001：参数错误（`wd` 为空）<br>网关：纯文本 `closed`／`域名未授权` | `LegacySuggest::handle` | D9 |
| `verify_pwd` | 否 | `id`（int，必填，小于 1 即失败）<br>`pwd`（字符串，必填，去空白后为空或 `0` 即失败）<br>`type`（int，必填，枚举 1（详情）、4（播放）、5（下载）） | `code=1`，`msg=ok`，无 `info`/`data` | 1001：参数错误<br>1002：请不要重复验证!<br>1003：请不要频繁请求，请稍后重试!<br>1011：获取失败（内容不存在）<br>1012：密码错误（含该内容无需密码）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::verifyPwd` | D1，D4 |
| `get_play_info` | 按条件（身份用于解锁判定：积分、会员组、访问密码；游客拿到置空地址） | `id`（int，必填，小于 1 即失败）<br>`sid`（int，可选，默认 1，播放分组序号）<br>`nid`（int，可选，默认 1，分组内集序号） | `code=1`，`msg=ok`，`info`：`vod_id,vod_name,vod_pic,vod_remarks,vod_score,vod_copyright,vod_points_play,vod_pwd_play`（0 或 1）、`type_id`、`play_list`（按分组，每组 `sid,player_info,server_info,from,url,server,note,url_count,urls`；未登记或停用的播放器整组丢弃；锁定时各地址与分组 `url` 为空串，结构不变）、`current`（当前集或 `null`）、`sid`、`nid`、`play_url`；只取 `status=1` 且未进回收站 | 1001：参数错误: id 必须<br>1002：获取失败（不存在、未审核或已进回收站）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getEpisodeInfo` | D7，D14，D25 |
| `get_down_info` | 按条件（同 `get_play_info`） | `id`（int，必填，小于 1 即失败）<br>`sid`（int，可选，默认 1）<br>`nid`（int，可选，默认 1） | `code=1`，`msg=ok`，`info`：`vod_id,vod_name,vod_pic,vod_points_down,vod_pwd_down`（0 或 1）、`type_id`、`down_list`（结构同 `play_list`，来源为下载器配置）、`current`、`sid`、`nid`；只取 `status=1` 且未进回收站，锁定时地址置空串 | 1001：参数错误: id 必须<br>1002：获取失败<br>网关：纯文本 `closed`／`域名未授权` | `LegacyVodApiService::getEpisodeInfo` | D7，D14，D25 |

#### 发现
- 设计文档 §16.1 写 `Vod` 实有 18 个公开方法（§4.3 表写 17），代码 `match` 只有 17 个臂（`index` 加 16 个数据动作），类文档却写「`index` 空壳 + 17 个数据动作」，缺的那一个动作无法从本仓库确认（v10 源码不在仓库），疑似少接一个，待对照 v10 `Vod.php`。
- §16.3 的 D3 写「`num`/`start` 为负时返回空列表」，实际代码按动作分化：`get_banner`/`get_rank` 的 `start` 负数取 0，`get_latest_by_type` 的 `num` 夹取 1 至 60、`start` 负数取 0，不返回空；只有 `get_hot` 的 `start` 与 `get_banner`/`get_hot`/`get_rank` 的 `num` 为负时才返回空列表。
- 作者裁定 A1（`get_detail` 过滤回收站、三个访问密码输出 0 或 1）与 A2（`get_play_info`/`get_down_info`/`get_detail` 的地址按 v11 解锁判定置空）在 §16.4 登记但没有 D 编号，本表「偏离」列无法引用，实现事实已写入各行成功响应。
- §16.3 的 D25 文字只列 `get_play_info`/`get_down_info`/`verify_pwd`，`get_detail` 同样不做多语言覆盖，但没有写进 D25，故 `get_detail` 行偏离列未引 D25。
- `LegacyContentInteraction` 的 `digg`/`update_score`/`verify_pwd` 对未列入映射表的 `ApiException` 直接重新抛出，会落到 v11 全局异常处理而不是 v10 信封，表中未列。
- 校验文案里 `get_list` 的 `vod_level` 等逗号参数因 `format_sql_string` 剥逗号而多值失效，与 v10 一致（§16.2 已记），非分歧。

### `art`（LegacyArtApiService）
v10 对应 `application/api/controller/Art.php`；全部动作游客可访问，登录态只影响 `get_detail` 的收藏标记与 `get_read_page` 的阅读权限判定。网关、未知动作 `404：未找到该动作`、校验失败 `1001：参数错误: <文案>`（模板同 `vod` 节）均同 `vod`。
信封：列表 `info.offset/limit/total/rows`，热门/最新 `info.total/rows`；`digg`/`update_hits`/`update_score` 同样把结果放在 `data`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，响应体为空串 | 网关：纯文本 `closed`／`域名未授权` | `AbstractLegacyApiService::emptyIndex` | 无（v10 原有的空 index 动作） |
| `get_list` | 否 | `type_id`（number，可选，大于 0 时匹配 type_id 或 type_id_1）<br>`offset`（number，可选，默认 0，0 至 9223372036854775807）<br>`limit`（number，可选，默认 20，1 至 500，拒绝式）<br>`tag`（可选，最长 50，关联表匹配）<br>`orderby`（可选，枚举 id,time,time_add,score,hits,hits_day,hits_week,hits_month,up,down,level，缺省按更新时间倒序）<br>`letter`（可选，最长 1）<br>`status`（number，可选，1 至 10，显式传才按状态过滤）<br>`name`／`sub`／`blurb`（可选，最长 100，LIKE）<br>`title`（可选，最长 50，LIKE）<br>`content`（可选，最长 100，LIKE）<br>`class`（可选，最长 50）<br>`level`（可选，最长 50，逗号分隔）<br>`time_start`／`time_end`（number，可选，1 至 9223372036854775807，Unix 时间戳，两者都给为闭区间，只给其一为 `>=` 或 `<=`） | `code=1`，`msg=获取成功`，`info.offset`/`info.limit`（回显请求值）、`info.total`、`info.rows`（每项 `art_id,art_name,art_sub,art_en,art_pic,art_blurb,art_time,art_time_add,art_hits,art_points,art_points_detail,art_remarks,art_author,type_id` 加 `type`、`type_1`（分类存在时；顶级分类的 `type_1` 为 `{type_id:0,type_en:""}`）、`art_link`、`art_read_points`、`type_is_vip_exclusive`；`art_time` 为 `Y-m-d H:i:s` 字符串）；默认不按状态过滤，也不过滤回收站 | 1001：参数错误: 校验文案（如 `limit只能在 1 - 500 之间`、`status只能在 1 - 10 之间`、`letter长度不能超过 1`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyArtApiService::getList` | D7，D27 |
| `get_detail` | 按条件（登录后才有真实 `is_fav`/`fav_ulog_id`） | `art_id`（number，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info` 为 `mac_art` 整行（去掉 `art_content`）加 `art_link`、`art_page_list`（页码到 `{page,title,note}`，恒存在）、`art_page_total`、`art_prev`／`art_next`（同分类 `status=1` 的上下篇 `{art_id,art_name,art_en,art_link}` 或 `null`）、`type`、`type_1`、`group`、`type_is_vip_exclusive`、`is_fav`、`fav_ulog_id`、`user_has_up`；过滤回收站，不看审核状态 | 1001：参数错误: 校验文案（如 `art_id不能为空`、`art_id必须是数字`）<br>1001：获取失败（不存在或已进回收站）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyArtApiService::getDetail` | D7，D25 |
| `get_read_page` | 按条件（阅读权限与已购判定依赖登录态；游客可调用，但无权限时 `can_read=0`） | `art_id`（number，必填，0 至 9223372036854775807，仅校验该字段）<br>`page`（int，可选，默认 1，小于 1 取 1，大于总页数取末页，不校验） | `code=1`，`msg=ok`，`info`：`can_read`（0 或 1）、`deny_code`（1 通过，3001 无权限，3003 需付费）、`deny_msg`（无权限时为 `您没有权限访问此数据，请升级会员` 或 `观看此数据，需要支付【N】金币，确认支付吗？`，通过时空串）、`points_hint`（int）、`art_id`、`art_name`、`art_jumpurl`、`page`、`page_total`、`title`、`note`、`content_html`（`can_read=0` 时为空串）、`has_prev`、`has_next`（布尔） | 1001：参数错误: 校验文案（如 `art_id不能为空`）<br>1002：获取失败（不存在或已进回收站）<br>1002：数据不存在（`status` 不为 1）<br>1002：暂无正文<br>1002：该页不存在<br>网关：纯文本 `closed`／`域名未授权` | `LegacyArtApiService::getReadPage` | D16 |
| `digg` | 否 | `id`（int，必填，小于 1 即失败）<br>`type`（字符串，可选，`up` 或 `down` 才投票；其它非空值只检查 30 秒窗口；空值只查询） | `code=1`，`msg=ok`，`data.up`/`data.down`（int，落库快照加本次实际增量）；投票成功时下发 30 秒 Cookie `art-digg-<id>=t` | 1001：参数错误<br>1002：获取失败（不存在或已进回收站）<br>1002：您已参与过了！<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::digg` | D1，D2，D5，D29 |
| `update_hits` | 否 | `id`（int，必填，小于 1 即失败）<br>`type`（字符串，可选，仅等于 `update` 时累加） | `code=1`，`msg=ok`，`data.hits`/`data.hits_day`/`data.hits_week`/`data.hits_month`（int） | 1001：参数错误<br>1002：获取失败（不存在或已进回收站，不看审核状态）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::updateHits` | D1，D2 |
| `update_score` | 否 | `id`（int，必填，小于 1 即失败）<br>`score`（int，可选，大于 0 才评分，其它值只查询） | 评分成功：`code=1`，`msg=感谢您的参与，评分成功`，`data.score`（字符串）、`data.score_num`、`data.score_all`（int），并下发 30 秒 Cookie `art-score-<id>=t`；只查询：`msg=ok`，`data` 同三键 | 1001：参数错误<br>1002：获取失败<br>1002：您已参与过了！<br>网关：纯文本 `closed`／`域名未授权` | `LegacyContentInteraction::updateScore` | D1，D2，D5，D6，D29 |
| `get_hot` | 否 | `num`（int，可选，默认 6，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数返回空列表）<br>`type_id`（int，可选，默认 0，大于 0 时匹配 type_id 或 type_id_1）<br>`by`（可选，默认 `time`，枚举 hits,hits_day,hits_week,hits_month,time，其它值回落 `time`） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `art_id,art_name,art_sub,art_pic,art_author,art_blurb,art_time,art_hits,art_hits_month,art_points,art_remarks,type_id` 加 `art_time_text`（`m-d`）、`art_link`，无 `type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyArtApiService::getHot` | D3，D7，D27 |
| `get_latest` | 否 | `num`（int，可选，默认 24，负数返回空列表，超过 60 钳到 60，）<br>`type_id`（int，可选，默认 0）<br>`start`（int，可选，默认 0，负数取 0） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `art_id,art_name,art_sub,art_pic,art_author,art_blurb,art_remarks,art_points,art_hits,art_time,type_id` 加 `art_time_text`、`art_link`、`type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyArtApiService::getLatest` | D3，D7，D27 |
| `suggest` | 否 | `wd`（字符串，必填，去空白、`mac_filter_xss`、按 `search.search_len` 与 `search.max_length` 截断）<br>`limit`（int，可选，默认 10，夹取到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）、`pagecount`、`limit`、`total`、`list`（每项 `id,name,en,pic,art_link`）、`url`（`/search?wd=<编码后>&module=art`） | 999：联想搜索功能关闭中<br>1001：参数错误（`wd` 为空）<br>网关：纯文本 `closed`／`域名未授权` | `LegacySuggest::handle` | D9 |

#### 发现
- `get_list` 的 `time_start`/`time_end` 在 `Art` 里是闭区间（只给其一时为 `>=` 或 `<=`），而 `AbstractLegacyApiService::strictTimeRange`（`Actor` 用）注释写明 v10 `Actor`/`Topic`/`Website` 是严格 `<`/`>`；两处口径不同，是否与 v10 `Art::get_list` 一致本仓库读不到，待对照 v10。
- `get_list` 的 `tag` 在场景里参与校验，但 `RULES` 中 `tag` 排在 `orderby` 之前，校验失败顺序按 `RULES` 定义顺序而非场景顺序，表中已按此写。
- `get_read_page` 的 `can_read=0` 不是失败码，仍是 `code=1`（阅读权限拒绝只体现在 `info.deny_code`），调用方需自行判断。
- §16.2 对 `Art::get_list` 记「显式 `status` 才过滤」与代码一致；`status` 的有效范围 1 至 10 来自 v10 校验类，注意 0 与 `-1` 会被校验拒绝，因此无法按未审核（`status=0`）筛选。
- 设计文档 D3 对 `get_latest` 的描述（负数返回空）与代码一致：`num` 负数空列表，`start` 负数取 0。

### `manga`（LegacyMangaApiService）
v10 对应 `application/api/controller/Manga.php`（6 个公开方法，没有 `index`）；全部动作游客可访问，登录态只影响 `get_detail` 的收藏标记与 `get_chapter` 的阅读权限判定。网关、未知动作同 `vod` 节；因 v10 无 `index`，缺动作名（`api.php/manga`）与 `index` 一样得到 `404：未找到该动作`。
校验失败 `1001：参数错误: <文案>`：仅 `id` 有自定义文案 `id is required`／`id must be a number`，其余字段用默认中文模板（`<字段>必须是数字`、`<字段>长度不能超过 <n>`、`<字段>必须在 <列表> 范围内`）。`get_list` 是 `listData()` 原样的扁平信封（不是 `info.rows`）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `get_list` | 否 | `t`（number，可选，大于 0 时匹配 type_id 或 type_id_1）<br>`page`（number，可选，默认 1，小于 1 取 1）<br>`limit`（number，可选，默认 20，1 至 500，越界返回 1001；v10 无上限， 收紧为拒绝式，同 `vod/get_list`）<br>`ids`（可选，最长 255，逗号分隔的漫画 id）<br>`wd`（可选，最长 100，名称 LIKE）<br>`order`（可选，枚举 `manga_time desc`、`manga_time asc`、`manga_hits desc`、`manga_hits asc`，缺省 `manga_time desc`） | 顶层 `code=1`，`msg=数据列表`，`page`、`pagecount`（int）、`limit`、`total`、`list`（每项为 `mac_manga` 整行加 `type_is_vip_exclusive`、`type`、`type_1`、`group`、`manga_link`；`manga_pic` 非空时转为可访问地址）；`status=1` 且过滤回收站 | 1001：参数错误: 校验文案（如 `t必须是数字`、`ids长度不能超过 255`、`order必须在 manga_time desc,manga_time asc,manga_hits desc,manga_hits asc 范围内`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyMangaApiService::getList` | D7，D11，D27 |
| `get_detail` | 按条件（登录后才有真实 `is_fav`/`fav_ulog_id`） | `id`（number，必填；`0` 通过校验但不加 id 条件，取 `status=1` 的第一条） | `code=1`，`msg=获取成功`，`info` 为 `mac_manga` 整行（去掉 `manga_chapter_url`/`manga_chapter_from`）加 `manga_link`、`manga_page_list`（按来源分组，每话带 `play_link`）、`manga_page_total`（章节地址非空时）、`type`、`type_1`、`group`、`type_is_vip_exclusive`、`is_fav`、`fav_ulog_id`；`status=1` 且过滤回收站 | 1001：参数错误: id is required<br>1001：参数错误: id must be a number<br>1002：获取失败<br>网关：纯文本 `closed`／`域名未授权` | `LegacyMangaApiService::getDetail` | D7，D25 |
| `get_chapter` | 按条件（阅读权限与已购判定依赖登录态；无权限时 `can_read=0` 且 `images` 为空） | `id`（number，必填）<br>`sid`（int，可选，默认 1，小于 1 取 1，不校验）<br>`nid`（int，可选，默认 1，小于 1 取 1，不校验） | `code=1`，`msg=ok`，`info`：`can_read`（0 或 1）、`deny_code`（1／3001／3003）、`deny_msg`、`points_hint`、`manga_id`、`manga_name`、`manga_jumpurl`、`sid`、`nid`、`episode_name`（空时为 `第<nid>话`）、`episode_total`、`has_prev`、`has_next`（布尔）、`images`（图片地址数组；优先取 `manga_chapter.pages`，为空才按逗号切分该话地址） | 1001：参数错误: id is required<br>1001：参数错误: id must be a number<br>1002：获取失败（不存在、未审核或已进回收站）<br>1002：章节数据不存在<br>1002：该话不存在<br>网关：纯文本 `closed`／`域名未授权` | `LegacyMangaApiService::getChapter` | D7，D16，D17 |
| `get_hot` | 否 | `num`（int，可选，默认 6，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数返回空列表）<br>`by`（可选，默认 `hits_month`，枚举 hits,hits_day,hits_week,hits_month,time，其它值回落 `hits_month`） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `manga_id,manga_name,manga_pic,manga_blurb,manga_remarks,manga_score,manga_time,manga_hits_month,type_id` 加 `manga_time_text`（`m-d`）、`manga_link`，无 `type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyMangaApiService::getHot` | D3，D7，D27 |
| `get_latest` | 否 | `num`（int，可选，默认 24，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数取 0） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `manga_id,manga_name,manga_pic,manga_blurb,manga_remarks,manga_score,manga_points,manga_time,type_id` 加 `manga_time_text`、`manga_link`、`type_is_vip_exclusive`）；`status=1`，不过滤回收站 | 网关：纯文本 `closed`／`域名未授权` | `LegacyMangaApiService::getLatest` | D3，D7，D27 |
| `suggest` | 否 | `wd`（字符串，必填，去空白、`mac_filter_xss`、按 `search.search_len` 与 `search.max_length` 截断）<br>`limit`（int，可选，默认 10，夹取到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）、`pagecount`、`limit`、`total`、`list`（每项 `id,name,en,pic,manga_link`）、`url`（`/search?wd=<编码后>&module=manga`） | 999：联想搜索功能关闭中<br>1001：参数错误（`wd` 为空）<br>网关：纯文本 `closed`／`域名未授权` | `LegacySuggest::handle` | D9 |

#### 发现
- `Manga` 没有 `index` 臂，缺动作名按 ThinkPHP 默认动作 `index` 分流后落到 `404：未找到该动作`（D24）；v10 是 TP5「方法不存在」错误页，状态码与响应体都不同，兼容层有意取批次四既定兜底。
- `RULES` 里 `sid`/`nid` 有 `number` 规则，但 `get_chapter` 场景只校验 `id`，所以 `sid=abc` 不会被拒绝而是被 `intParam` 转成 0 再取 1；与 v10 校验类的场景定义是否一致本仓库读不到（v10 源码不在仓库），待对照。
- `get_list` 的 `limit` 无上限（照 v10 §16.4 第 4 项），一次请求可拉全表，属于已记录的保持 v10 行为。
- `get_detail` 的 `id=0` 取第一条上架漫画（照 v10 `!empty($param['id'])`），代码注释已写明。

### `actor`（LegacyActorApiService）
v10 对应 `application/api/controller/Actor.php`（5 个公开方法）；全部动作游客可访问，无任何登录相关分支。网关、未知动作、校验失败模板同 `vod` 节（`1001：参数错误: <文案>`）。
过滤：`get_list`/`get_detail` 取 `status IN (0,1)`（v10 有意展示未审核），`get_recommend` 只取 `status=1`；v11 回收站内的演员一律排除（D15）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，响应体为空串 | 网关：纯文本 `closed`／`域名未授权` | `AbstractLegacyApiService::emptyIndex` | 无（v10 原有的空 index 动作） |
| `get_list` | 否 | `offset`（number，可选，默认 0，0 至 9223372036854775807）<br>`limit`（number，可选，默认 20，1 至 500，越界返回 1001；v10 上限是 9223372036854775807， 收紧）<br>`id`（number，可选，1 至 9223372036854775807，仅校验，不参与过滤）<br>`type_id`（number，可选，1 至 9223372036854775807，等值过滤）<br>`sex`（可选，枚举 男,女，等值过滤）<br>`area`（最长 255，LIKE）<br>`letter`（最长 1，LIKE）<br>`level`（最长 1，LIKE）<br>`name`（最长 64，LIKE）<br>`blood`（最长 10，LIKE）<br>`starsign`（最长 255，LIKE）<br>`orderby`（可选，枚举 hits,hits_month,hits_week,hits_day,time,level，缺省按更新时间倒序）<br>`time_start`／`time_end`（Unix 时间戳，可选，不经校验，两者都给为闭区间，只给其一为严格 `<` 或 `>`） | `code=1`，`msg=获取成功`，`info.offset`/`info.limit`（回显）、`info.total`、`info.rows`（每项 `actor_id,actor_name,actor_en,actor_alias,actor_sex,actor_pic,actor_remarks,actor_hits,actor_hits_month,actor_hits_week,actor_hits_day,actor_time,type_id` 加 `actor_link`） | 1001：参数错误: 校验文案（如 `sex必须在 男,女 范围内`、`limit只能在 1 - 500 之间`、`level长度不能超过 1`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyActorApiService::getList` | D7，D15，D27 |
| `get_detail` | 否 | `actor_id`（number，必填，1 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info` 为 `mac_actor` 整行（`actor_pic` 转为可访问地址）加恒为空串的 `actor_pic_thumb`、`actor_link` | 1001：参数错误: 校验文案（如 `actor_id不能为空`、`actor_id只能在 1 - 9223372036854775807 之间`）<br>1001：数据不存在（含已进回收站）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyActorApiService::getDetail` | D7，D15 |
| `get_recommend` | 否 | `ids`（字符串，可选，逗号分隔的演员 id，各项取整）<br>`num`（int，可选，默认 8，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数取 0）<br>`by`（可选，默认 `time`，枚举 hits,hits_day,hits_week,hits_month,time，其它值回落 `time`） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `actor_id,actor_name,actor_pic,actor_sex,actor_area,actor_hits,actor_hits_month,actor_time` 加 `actor_link`）；只取 `status=1` | 网关：纯文本 `closed`／`域名未授权` | `LegacyActorApiService::getRecommend` | D3，D7，D15，D27 |
| `suggest` | 否 | `wd`（字符串，必填，去空白、`mac_filter_xss`、按 `search.search_len` 与 `search.max_length` 截断）<br>`limit`（int，可选，默认 10，夹取到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）、`pagecount`、`limit`、`total`、`list`（每项 `id,name,en,pic,actor_link`）、`url`（`/search?wd=<编码后>&module=actor`） | 999：联想搜索功能关闭中<br>1001：参数错误（`wd` 为空）<br>网关：纯文本 `closed`／`域名未授权` | `LegacySuggest::handle` | D9 |

#### 发现
- `get_list` 的 `id` 参数只做校验，查询里没有任何用到它的条件（与 `Vod::get_list` 的 `id` 等值过滤不同）；是否照抄 v10 本仓库读不到，待对照 v10 `Actor.php`。
- `time_start`/`time_end` 在 `RULES` 里有定义（`number|between:1,PHP_INT_MAX`），但不在 `SCENE_LIST` 内，所以不校验；非数字值经 `intParam` 强转为整数后参与过滤，不会报 1001。
- `get_list` 的 `limit` 上限是 `PHP_INT_MAX`（实际无上限），照 v10（§16.4 第 4 项）。
- `get_detail` 里 `actor_pic_thumb` 恒为空串：v10 `mac_actor` 没有该列，v10 的 `?? ''` 总会多出这个键，代码照抄。

### `role`（LegacyRoleApiService）
v10 对应 `application/api/controller/Role.php`（5 个公开方法）；全部动作游客可访问，无登录相关分支。网关、未知动作、校验失败模板同 `vod` 节（`1001：参数错误: <文案>`）。
过滤：`get_list`/`get_recommend` 只取 `status=1`，`get_detail` 不看 `status`，关联影片按 id 直查、不看影片状态；v11 回收站内的角色一律排除（D15）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，响应体为空串 | 网关：纯文本 `closed`／`域名未授权` | `AbstractLegacyApiService::emptyIndex` | 无（v10 原有的空 index 动作） |
| `get_list` | 否 | `offset`（number，可选，默认 0，0 至 9223372036854775807）<br>`limit`（number，可选，默认 20，1 至 500，拒绝式；传空串时按 TP5 `LIMIT <offset>` 取前 offset 行）<br>`rid`（number，可选，1 至 9223372036854775807，按关联影片 id 过滤）<br>`name`（可选，最长 50，名称或英文名 LIKE）<br>`letter`（可选，最长 1，取首字符转大写后等值）<br>`level`（可选，最长 50，逗号分隔）<br>`actor`（可选，最长 128，演员名 LIKE）<br>`orderby`（可选，枚举 id,time,time_add,hits,hits_day,hits_week,hits_month,score,up,down,level，缺省 `time`） | `code=1`，`msg=获取成功`，`info.offset`/`info.limit`（回显）、`info.total`、`info.rows`（每项 `role_id,role_name,role_en,role_pic,role_actor,role_remarks,role_content,role_rid,role_letter,role_level,role_hits,role_hits_day,role_hits_week,role_hits_month,role_score,role_time,role_time_add` 加 `role_link`、`vod_name`（关联影片名，无关联为空串）） | 1001：参数错误: 校验文案（如 `limit只能在 1 - 500 之间`、`rid只能在 1 - 9223372036854775807 之间`、`orderby必须在 id,time,time_add,hits,hits_day,hits_week,hits_month,score,up,down,level 范围内`）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyRoleApiService::getList` | D7，D15，D27 |
| `get_detail` | 否 | `role_id`（number，必填，1 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info` 为 `mac_role` 整行（`role_pic` 转为可访问地址，`role_content` 里的 `mac:` 前缀换成 `http:`）加 `role_link`、`vod_info`（无关联或影片不存在为 `null`，否则 `vod_id,vod_name,vod_sub,vod_pic,vod_remarks,vod_duration,vod_score,vod_year,vod_area,vod_class,type_id,type_id_1,vod_link`） | 1001：参数错误: 校验文案（如 `role_id不能为空`）<br>1001：数据不存在（仅回收站内或不存在）<br>网关：纯文本 `closed`／`域名未授权` | `LegacyRoleApiService::getDetail` | D7，D15 |
| `get_recommend` | 否 | `num`（int，可选，默认 8，负数返回空列表，超过 60 钳到 60，）<br>`start`（int，可选，默认 0，负数取 0）<br>`by`（可选，默认 `time`，枚举 hits,hits_day,hits_week,hits_month,time,score，其它值回落 `time`）<br>`rid`（int，可选，默认 0，大于 0 时按关联影片过滤）<br>`level`（字符串，可选，逗号分隔，空不过滤） | `code=1`，`msg=获取成功`，`info.total`、`info.rows`（每项 `role_id,role_name,role_en,role_pic,role_actor,role_remarks,role_rid,role_hits,role_hits_month,role_score,role_time` 加 `role_link`）；只取 `status=1` | 网关：纯文本 `closed`／`域名未授权` | `LegacyRoleApiService::getRecommend` | D3，D7，D15，D27 |
| `suggest` | 否 | `wd`（字符串，必填，去空白、`mac_filter_xss`、按 `search.search_len` 与 `search.max_length` 截断）<br>`limit`（int，可选，默认 10，夹取到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）、`pagecount`、`limit`、`total`、`list`（每项 `id,name,en,pic,role_link`）、`url`（`/search?wd=<编码后>&module=role`） | 999：联想搜索功能关闭中<br>1001：参数错误（`wd` 为空）<br>网关：纯文本 `closed`／`域名未授权` | `LegacySuggest::handle` | D9 |

#### 发现
- `get_detail` 的 `1001：数据不存在` 在 v11 里还包含「已进回收站」（D15），v10 没有回收站，所以回收站内角色在 v10 下本应能查到。
- `get_recommend` 的 `by` 白名单含 `score`，而 `Actor::get_recommend` 与其它控制器的同名白名单不含，以代码为准（`RECOMMEND_BY`）；是否与 v10 `Role::get_recommend` 一致本仓库读不到。
- `get_list` 的 `limit` 传空串时不被校验拦截（非 require 规则对空串跳过），随后按 TP5 `LIMIT <offset>` 语义取前 offset 行，代码注释已说明。
- `vod_info` 查关联影片时不过滤回收站与审核状态（`Db::name('vod')->where('id', ...)->find()`），与类文档「不看视频状态」一致；v11 回收站内影片仍会被带出，与 §18.3 D103（接收侧「回收站视同已删除」）口径不一致，需作者确认是否要排除。

### `topic`（LegacyTopicApiService）
v10 对应 `application/api/controller/Topic.php`（挂 `PublicApi` trait）。全部动作游客可访问，不看登录态；只有 `get_detail` 在带 v10 凭证时回填收藏标记。受 `legacy.publicapi_status`／`publicapi_charge`／`publicapi_auth` 总网关约束：状态关闭时输出纯文本 `closed`、IP 白名单拒绝时输出纯文本 `域名未授权`（均不是 `code：msg` 信封）；未知动作回 `404：未找到该动作`。校验失败统一为 `1001：参数错误: <校验文案>`，校验按规则定义顺序、首个失败字段即返回。进了回收站的专题视同已删除。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | LegacyTopicApiService::emptyIndex | 无 |
| `get_list` | 否 | `offset`（整数，可选，默认 0，0 至 9223372036854775807）<br>`limit`（整数，可选，默认 20，1 至 500）<br>`orderby`（字符串，可选，枚举 id／time／time_add／score／hits／hits_day／hits_week／hits_month／up／down／level，不传按 updated_at 降序）<br>`time_start`（整数时间戳，可选，0 至 9223372036854775807）<br>`time_end`（整数时间戳，可选，范围同上；两个都给为闭区间，只给一个为严格大于或小于 updated_at） | `code=1`，`msg=获取成功`，`info`：`offset`／`limit`／`total`（整数）、`rows`（数组，每项含 `topic_id`／`topic_name`／`topic_en`／`topic_sub`／`topic_pic`／`topic_pic_slide`／`topic_blurb`／`topic_rel_vod`／`topic_content`／`topic_time`／`topic_hits`／`topic_up`／`topic_down`，另追加 `topic_link`（字符串）、`topic_rel_count`（整数）） | 1001：参数错误: offset必须是数字<br>1001：参数错误: offset只能在 0 - 9223372036854775807 之间<br>1001：参数错误: limit必须是数字<br>1001：参数错误: limit只能在 1 - 500 之间<br>1001：参数错误: orderby必须在 id,time,time_add,score,hits,hits_day,hits_week,hits_month,up,down,level 范围内<br>1001：参数错误: time_start必须是数字<br>1001：参数错误: time_start只能在 0 - 9223372036854775807 之间<br>1001：参数错误: time_end必须是数字<br>1001：参数错误: time_end只能在 0 - 9223372036854775807 之间 | LegacyTopicApiService::getList | D7，D15，D27 |
| `get_detail` | 按条件（可选登录：带 v10 凭证时 `is_fav`／`fav_ulog_id` 才可能有值，游客也可调用） | `topic_id`（整数，必填，0 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info`：专题整行（v10 全列，`topic_rel_vod`／`topic_rel_art` 非空且非 0 时展开为关联影片／文章数组，每项带 `vod_link`／`art_link`）加 `is_fav`、`fav_ulog_id`、`user_has_up`（整数）；查不到（含回收站、`topic_id=0`）时仍是 `code=1`，`msg=获取成功`，`info=null`，不看 `topic_status` | 1001：参数错误: topic_id不能为空<br>1001：参数错误: topic_id必须是数字<br>1001：参数错误: topic_id只能在 0 - 9223372036854775807 之间 | LegacyTopicApiService::getDetail | D7，D15 |
| `get_recommend` | 否 | `num`（整数，可选，默认 5，钳制到 1 至 20）<br>`ids`（字符串，可选，逗号分隔专题 id；非空时按格子顺序返回，不足 `num` 的格子补占位）<br>`start`（整数，可选，默认 0，负数按 0，仅 `ids` 为空时生效）<br>`by`（字符串，可选，默认 time，枚举 time／hits，其他值回落 time，仅 `ids` 为空时生效） | `code=1`，`msg=获取成功`，`info`：`total`（整数，等于 `rows` 条数）、`rows`（每项含 `topic_id`／`topic_name`／`topic_en`／`topic_sub`／`topic_pic`／`topic_pic_slide`／`topic_blurb`／`topic_rel_vod`／`topic_time`／`topic_hits`、`topic_link`、`topic_empty=0`）；传 `ids` 时无效、未审核、回收站或 id 不合法的格子是 `topic_empty=1` 的占位行（12 个键，字符串键为空串、数值键为 0），且 `rows` 恒为 `num` 条 | 无（无校验，不产生 1001） | LegacyTopicApiService::getRecommend | D7，D15 |
| `suggest` | 否 | `wd`（字符串，必填，trim 后经 XSS 过滤与规范化，截到 `search.max_length` 个字符，默认 50）<br>`limit`（整数，可选，默认 10，钳制到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）／`pagecount`／`limit`／`total`／`list`（每项 `id`／`name`／`en`／`pic`／`topic_link`）／`url`（`/search?wd=...&module=topic`）；Meili 命中时 `total=count(list)` 且 `pagecount=1`，回退 MySQL 时为全量命中数与 `ceil(total/limit)` | 999：联想搜索功能关闭中<br>1001：参数错误 | LegacySuggest::handle | D9，D11 |

### `website`（LegacyWebsiteApiService）
v10 对应 `application/api/controller/Website.php`（挂 `PublicApi` trait）。全部动作游客可访问，总网关与未知动作兜底同 `topic`。进了回收站的网址视同已删除。`get_list` 默认不按状态过滤，`get_detail` 只看 `status=1`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | LegacyWebsiteApiService::emptyIndex | 无 |
| `get_list` | 否 | `offset`（整数，可选，默认 0，0 至 9223372036854775807）<br>`limit`（整数，可选，默认 20，1 至 500）<br>`type_id`（整数，可选，1 至 100，等值过滤）<br>`name`／`sub`／`en`（字符串，可选，最长 20，经 SQL 关键字剥离后模糊匹配）<br>`status`（整数，可选，1 至 9，等值过滤，不传不过滤状态）<br>`letter`（字符串，可选，最长 1，仅长度恰为 1 时过滤）<br>`area`／`lang`（字符串，可选，最长 10，模糊匹配）<br>`level`（整数，可选，1 至 9，等值过滤）<br>`tag`（字符串，可选，最长 20，按关联标签名模糊匹配）<br>`orderby`（字符串，可选，不校验；仅能映射到 v10 `website_<取值>` 一对一物理列时生效，否则按更新时间降序）<br>`time_start`／`time_end`（整数时间戳，可选，不校验；两个都给闭区间，只给一个为严格大于或小于 updated_at） | `code=1`，`msg=获取成功`，`info`：`offset`／`limit`／`total`（整数）、`rows`（数组，每项为 v10 `mac_website` 整行全部列，不追加键） | 1001：参数错误: offset必须是数字<br>1001：参数错误: offset只能在 0 - 9223372036854775807 之间<br>1001：参数错误: limit必须是数字<br>1001：参数错误: limit只能在 1 - 500 之间<br>1001：参数错误: type_id必须是数字<br>1001：参数错误: type_id只能在 1 - 100 之间<br>1001：参数错误: name长度不能超过 20<br>1001：参数错误: sub长度不能超过 20<br>1001：参数错误: en长度不能超过 20<br>1001：参数错误: status必须是数字<br>1001：参数错误: status只能在 1 - 9 之间<br>1001：参数错误: letter长度不能超过 1<br>1001：参数错误: area长度不能超过 10<br>1001：参数错误: lang长度不能超过 10<br>1001：参数错误: level必须是数字<br>1001：参数错误: level只能在 1 - 9 之间<br>1001：参数错误: tag长度不能超过 20 | LegacyWebsiteApiService::getList | D15，D23，D27 |
| `get_detail` | 否 | `website_id`（整数，必填，1 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info`：网址整行（`website_pic`／`website_logo` 已规范化）加 `website_link`、`type`（分类对象，无分类时 `[]`）、`type_1`（父分类对象，无时 `[]`）、`type_link`、`type_1_link`（字符串，无时空串） | 1001：参数错误: website_id不能为空<br>1001：参数错误: website_id必须是数字<br>1001：参数错误: website_id只能在 1 - 9223372036854775807 之间<br>1001：数据不存在 | LegacyWebsiteApiService::getDetail | D7，D8，D15 |
| `suggest` | 否 | `wd`（字符串，必填，trim 后经 XSS 过滤与规范化，截到 `search.max_length` 个字符，默认 50）<br>`limit`（整数，可选，默认 10，钳制到 1 至 20） | `code=1`，`msg=数据列表`，顶层 `page`（恒 1）／`pagecount`／`limit`／`total`／`list`（每项 `id`／`name`／`en`／`pic`／`website_link`）／`url`（`/search?wd=...&module=website`）；Meili 命中时 `total=count(list)` 且 `pagecount=1`，回退 MySQL 时为全量命中数与 `ceil(total/limit)` | 999：联想搜索功能关闭中<br>1001：参数错误 | LegacySuggest::handle | D9，D11 |

### `live`（LegacyLiveApiService）
v10 对应 `application/api/controller/Live.php`（挂 `PublicApi` trait）。全部动作游客可访问，总网关与未知动作兜底同 `topic`。三种响应形状各不相同：`get_category` 是 `{code,msg,list}`（无 `info`），`get_list` 是扁平 `{code,msg,page,pagecount,limit,total,list}`，`get_detail` 是 `{code,msg,info}`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | LegacyLiveApiService::emptyIndex | 无 |
| `get_category` | 否 | 无 | `code=1`，`msg=获取成功`，顶层 `list`（`status=1` 的直播分类整行，按 `cate_sort` 升序再按 `cate_id` 升序；无 `info`） | 无 | LegacyLiveApiService::getCategory | 无 |
| `get_list` | 否 | `cate_id`（整数，可选，默认 0，0 至 9223372036854775807，大于 0 时等值过滤）<br>`offset`（整数，可选，默认 0，0 至 9223372036854775807）<br>`limit`（整数，可选，默认 20，1 至 500）<br>`orderby`（字符串，可选，默认 sort，枚举 sort／hits／hits_day／hits_week／time／id）<br>`name`（字符串，可选，最长 100，`htmlspecialchars` 后模糊匹配）<br>`level`（整数，可选，默认 0，0 至 9，大于 0 时按大于等于过滤） | `code=1`，`msg=获取成功`，顶层 `page`（恒 1）／`pagecount`（整数）／`limit`／`total`／`list`（`status=1` 的直播整行，不含 `live_url`，另加 `cate_name`（字符串）、`live_url_list`（数组，每项 `name`／`url`））；无 `info` | 1001：参数错误: cate_id必须是数字<br>1001：参数错误: cate_id只能在 0 - 9223372036854775807 之间<br>1001：参数错误: offset必须是数字<br>1001：参数错误: offset只能在 0 - 9223372036854775807 之间<br>1001：参数错误: limit必须是数字<br>1001：参数错误: limit只能在 1 - 500 之间<br>1001：参数错误: orderby必须在 sort,hits,hits_day,hits_week,time,id 范围内<br>1001：参数错误: name长度不能超过 100<br>1001：参数错误: level必须是数字<br>1001：参数错误: level只能在 0 - 9 之间 | LegacyLiveApiService::getList | D11，D27 |
| `get_detail` | 否 | `live_id`（整数，必填，1 至 9223372036854775807） | `code=1`，`msg=获取成功`，`info`：直播整行（不含 `live_url`），加 `live_url_list`（数组，每项 `name`／`url`）、`cate_name`（字符串，无分类时空串）；点击数经 `live_hits` 缓冲异步累加，响应里是本次读到的落库值（自增前） | 1001：参数错误: live_id不能为空<br>1001：参数错误: live_id必须是数字<br>1001：参数错误: live_id只能在 1 - 9223372036854775807 之间<br>1002：获取失败 | LegacyLiveApiService::getDetail | D2，D25，D28 |

### `type`（LegacyTypeApiService）
v10 对应 `application/api/controller/Type.php`（挂 `PublicApi` trait）。全部动作游客可访问，总网关与未知动作兜底同 `topic`。四个数据动作都不按 `type_status` 过滤（隐藏分类同样下发），共用同一次请求内的分类表快照。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | LegacyTypeApiService::emptyIndex | 无 |
| `get_list` | 否 | `type_id`（整数，可选，1 至 9223372036854775807，收窄到该顶级分类） | `code=1`，`msg=获取成功`，`info`：`total`（整数）、`rows`（顶级分类 `type_pid=0` 的原始整行，按 `type_sort` 降序再按 `type_id` 降序；有子分类才带 `child`（子分类原始整行数组，按主键序），无子分类时不出现该键） | 1001：参数错误: type_id必须是数字<br>1001：参数错误: type_id只能在 1 - 9223372036854775807 之间 | LegacyTypeApiService::getList | D13 |
| `get_all_list` | 否 | 无 | `code=1`，`msg=获取成功`，`info`：`total`（整数）、`rows`（以 `type_id` 为键的对象，值含 `type_id`／`type_name`／`type_en`，仅顶级分类；无数据时为空数组） | 无 | LegacyTypeApiService::getAllList | D13 |
| `get_nav_types` | 否 | `ids`（字符串，可选，逗号分隔分类 id，收窄范围）<br>`num`（整数，可选，默认 0，大于 0 时截取前 N 条）<br>`mid`（整数，可选，默认 0，大于 0 时按 `type_mid` 过滤）<br>`parent`（整数，可选，默认 0，非 0 时只留顶级分类） | `code=1`，`msg=获取成功`，`info`：`total`（整数）、`rows`（分类整行按 `type_sort` 升序，`type_extend` 已解码为对象，加 `type_link`，另有 `children` 数组，每个子分类同样加工） | 无（无校验，不产生 1001） | LegacyTypeApiService::getNavTypes | D8，D13 |
| `get_type_with_children` | 否 | `type_id`（整数，必填，空值或 0 视为缺失）<br>`num`（整数，可选，默认 0，大于 0 时截取前 N 个子分类） | `code=1`，`msg=获取成功`，`info`：该分类整行（`type_extend` 已解码，加 `type_link`），另有 `children` 数组（子分类按 `type_sort` 升序，每项同样加工） | 1001：参数错误: type_id 必须<br>1002：分类不存在 | LegacyTypeApiService::getTypeWithChildren | D8，D13 |

### `search`（LegacySearchApiService）
v10 对应 `application/api/controller/Search.php`（挂 `PublicApi` trait，仅 `index`／`suggest` 两个动作，`index` 是真实搜索动作）。游客可访问，总网关与未知动作兜底同 `topic`；依赖 `search.enabled` 开关，同一 IP 的 `index` 与 `suggest` 共用 `search.rate_max`／`search.rate_window` 固定窗口配额（出厂 30 次／60 秒），成功结果缓存 300 秒，缓存命中不计限流。失败判定顺序：`wd` 为空、搜索关闭、关键字过滤后为空、限流。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | `wd`（字符串，必填，trim 后截到 50 个字符并规范化，`0` 也视为空）<br>`module`（字符串，可选，默认 all，枚举 all／vod／art／manga，大小写不敏感，其他值回落 all）<br>`limit`（整数，可选，默认 10，钳制到 1 至 50）<br>`page`（整数，可选，默认 1，下限 1） | `code=1`，`msg=搜索成功`，`info`：`wd`／`module`／`page`／`limit`，以及被选模块（all 时为 `vod`／`art`／`manga` 三个）各一个 `{total（整数）, list}`，`list` 每项 22 个键：`id`／`name`／`en`／`sub`／`pic`／`actor`／`director`／`remarks`／`score`／`area`／`year`／`class`／`tag`／`blurb`／`time`／`hits`／`link`／`type_id`／`type_id_1`／`type_is_vip_exclusive`／`module`／`module_name`（模块没有的字段给空串或 0） | 1001：参数错误: wd 不能为空<br>999：搜索功能已关闭<br>1001：参数错误: 关键字无效<br>1004：请求过于频繁，请稍后再试 | LegacySearchApiService::index | D7，D9，D10，D32 |
| `suggest` | 否 | `wd`（字符串，必填，trim 后截到 50 个字符并规范化，`0` 也视为空）<br>`limit`（整数，可选，默认 5，钳制到 1 至 10，每个模块各取这么多条） | `code=1`，`msg=获取成功`，`info`：`wd`（字符串）、`total`（整数）、`list`（vod／art／manga 依次合并，每项 `id`／`name`／`en`／`pic`／`link`／`module`／`module_name`） | 1001：参数错误: wd 不能为空<br>999：搜索功能已关闭<br>1001：参数错误: 关键字无效<br>1004：请求过于频繁，请稍后再试 | LegacySearchApiService::suggestAll | D7，D9，D10，D32 |

### `config`（LegacyConfigApiService）
v10 对应 `application/api/controller/Config.php`（挂 `PublicApi` trait，5 个动作，没有 `index`）。游客可访问，总网关同 `topic`；五个动作的 JSON 都不转义斜杠与中文（v10 `JSON_UNESCAPED_SLASHES` 与 `JSON_UNESCAPED_UNICODE`）。没有请求参数，除 `get_config`／`get_extra_var` 外都按请求域名命中的站点取模板目录（站点 `template_dir`、全局 `template.active`，为空回落 `default`）。v10 没有 `index`，v11 缺动作名（`index`）或未知动作回 `404：未找到该动作`（设计文档 D24，不属于任何一个 match 臂，故不在动作行列出）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `get_config` | 否 | 无 | `code=1`，`msg=获取成功`，`data`：`site_banner`（字符串数组，已规范化图片地址）、`site_app_launch_image`（字符串） | 无 | LegacyConfigApiService::getConfig | D7，D22 |
| `get_extra_var` | 否 | 无 | `code=1`，`msg=api/get_ok`（v10 未翻译的键名字面量），`data` 共 14 个键：`player_sort`（字符串 `1` 或 `0`）、`encrypt`（字符串）、`search_hot`（字符串数组）、9 个字典数组 `art_extend_class`／`vod_extend_class`／`vod_extend_state`／`vod_extend_version`／`vod_extend_area`／`vod_extend_lang`／`vod_extend_year`／`vod_extend_weekday`／`actor_extend_area`、`filter_words`（字符串数组）、`extra_var`（键值对象，由 `legacy.extra_var` 的 `键$$$值` 行解析，键值不 trim） | 无 | LegacyConfigApiService::getExtraVar | D18 |
| `get_tpl_config` | 否 | 无 | `code=1`，`msg=获取成功`，`info`：`site`（`site_name`／`site_url`／`site_logo`／`site_wap_logo`／`site_keywords`／`site_description`／`site_icp`／`site_email`／`template_dir`，均为字符串）、`features`（`user_status`／`gbook_status`／`comment_status`，整数 0 或 1）、`search`（`search_hot`，逗号串）、`tpl_config`（模板包根 `config.json` 解码结果，不存在或非数组时 `[]`） | 无 | LegacyConfigApiService::getTplConfig | D7，D20，D21 |
| `get_mctheme` | 否 | 无 | `code=1`，`msg=获取成功`，`info`：`template_dir`（字符串）、`mctheme`（对象，仅一个根键 `theme`，值为主题显示配置的公开分组） | 无 | LegacyConfigApiService::getMctheme | D20 |
| `get_ads_files` | 否 | 无 | `code=1`，`msg=获取成功`，`info`：`template_dir`（字符串）、`ads_dir`（`asset/` 加生效广告目录，默认 `asset/ads`）、`files`（数组，按 `name` 排序，每项 `name`（带 `.js`）／`path`（包内相对路径）／`url`（动态包为对象存储公开地址，内建包为空串））；模板包不存在时 `files=[]` | 无 | LegacyConfigApiService::getAdsFiles | D19，D20 |

#### 发现
- 设计文档 §16.3 D18 写「`extra_var` 按 LF 分行」，代码 `LegacyConfigApiService::parseExtraVar()` 实际把 CRLF、CR、LF 都当行分隔，且行内的 `#` 仍按 v10 当分隔符；D18 描述与代码不完全一致。
- 校验失败文案（如 `参数错误: limit只能在 1 - 500 之间`）不是源码里的整串字面量，而是 `LegacyTp5Validator::TYPE_MSG` 模板代入字段名与规则参数的结果；本片段按该模板与各 `RULES` 常量逐条推算，未逐条对运行输出核验。
- `LegacyTopicApiService::getList` 与 `getDetail` 只对 `topic_pic` 做 `imageUrl()`，`topic_pic_slide`（列表）与 `topic_pic_slide`／`topic_pic_thumb`（详情）原样输出，而 `get_recommend` 的 `recommendRow()` 对 `topic_pic_slide` 也做了规范化；是否与 v10 一致本仓库无 v10 源码可核，疑似不一致，需对照 v10 `Topic.php`。
- `LegacyWebsiteApiService::SCENE_LIST` 含 `time`，但 `RULES` 里只有 `start_time`／`end_time`，实际时间过滤读的是 `time_start`／`time_end`（`AbstractLegacyApiService::strictTimeRange`），所以网址的时间参数无任何校验；类注释称这是 v10 场景原样，参数名对应关系本仓库无法核对 v10。
- `Search::index`／`Search::suggest` 有结果缓存与 IP 限流（1004），而七个控制器的单模块 `suggest`（含本片段的 `topic`、`website`）走 `LegacySuggest::handle()`，既无限流也无缓存，且 999 的文案不同（`联想搜索功能关闭中` 对 `搜索功能已关闭`）；设计文档只把 D9、D10、D32 写给 Search，未说明单模块 `suggest` 无限流是否与 v10 一致，本仓库读不到 v10 源码。
- 总网关失败（`closed`、`域名未授权`）与未知动作（`404：未找到该动作`）由 `AbstractLegacyApiService::handle()` 与 `LegacyPublicApiGate` 统一产生，不是各动作自己的分支，故各动作行的「失败」列未重复列出网关项，只在各节首段说明。
- 设计文档 §16.2 对 Topic、Website、Live、Type、Config 只记了 D15／D23／D2／D11／D28／D13／D18 至 D22，未列图片地址（D7）、分类链接（D8）、排序兜底（D27）、响应内容无多语言覆盖（D25）；偏离列按代码涉及面补列了这些编号，编号均存在于设计文档偏离表。

## G2 互动社交

### `link`（LegacyLinkApiService）

v10 对应 `application/api/controller/Link.php`（`mac_link` 表）。无需登录，全部动作游客可用；先过 `PublicApi::check_config()` 总网关（`legacy.publicapi_status` 关闭时输出纯文本 `closed`；`legacy.publicapi_charge` 开启且来源不在 `legacy.publicapi_auth` 白名单时输出纯文本 `域名未授权`），未知动作回 `{"code":404,"msg":"未找到该动作"}`。
校验失败统一 `1001：参数错误: <校验文案>`，文案模板为 `<字段>必须是数字`、`<字段>只能在 <最小> - <最大> 之间`、`<字段>长度不能超过 <n>`、`<字段>必须在 <列表> 范围内`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `get_list` | 否 | `offset`（整数，可选，默认 0，0 至 9223372036854775807，越界返回 1001； 起纳入校验场景）<br>`limit`（整数，可选，默认 20，1 至 500，越界返回 1001；v10 不在场景内、等于无上限， 收紧）<br>`id`（数字，可选，1 至 9223372036854775807）<br>`type`（数字，可选，1 至 9223372036854775807）<br>`name`（字符串，可选，长度至多 100，模糊匹配）<br>`sort`（数字，可选，1 至 9223372036854775807）<br>`time_start`（数字时间戳，可选，1 至 9223372036854775807，闭区间）<br>`time_end`（数字时间戳，可选，1 至 9223372036854775807，闭区间）<br>`orderby`（枚举，可选，`id`、`time`、`time_add`，默认按 `link_time` 降序） | `code` 为 1，`msg` 为 `获取成功`，`info` 为 `offset`、`limit`、`total`（整数）与 `rows`（数组，行字段 `link_id`、`link_type`、`link_name`、`link_sort`、`link_add_time`、`link_time`、`link_url`、`link_logo`；`link_name`、`link_logo`、`link_url` 已做 htmlspecialchars；只含 `status=1` 的行） | 1001：参数错误: <校验文案> | `LegacyLinkApiService::getList` | D34 |

#### 发现
- `orderby=time_add` 经 `LegacyContentRows::column('link', 'link_time_add')` 映射不到物理列（COLUMNS 里只有 `link_add_time`），实际回落为按 `updated_at` 降序，与参数名字面含义（按添加时间）不符；v10 在该取值下的真实行为未在设计文档写明，需与 v10 核对。
- `RULES` 里的 `offset`/`limit` 规则不在 `SCENE_LIST` 内，实际不生效（`limit` 范围 1 至 500 不会被校验），响应里原样回显传入的 `offset`/`limit`，而 SQL 用钳制后的值；类文档称这是照抄 v10 校验场景，无法在本仓库核对 v10。
- 设计文档 D33 为「保留未用」编号，本节不引用。

### `gbook`（LegacyGbookApiService）

v10 对应 `application/api/controller/Gbook.php`（`mac_gbook` 表）。`get_list`、`report` 游客可用；`submit` 是否要求登录取决于 `config.gbook.login`。先过总网关（同 `link` 节）；业务落库、冷却窗口、敏感词复用 `GbookService`，身份识别统一走 `LegacyUserAuthResolver`（JWT 或 Cookie 三件套，不信任裸 `user_id` Cookie）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `get_list` | 否 | `offset`（数字，可选，默认 0，0 至 9223372036854775807）<br>`limit`（数字，可选，默认 20，1 至 500）<br>`id`（数字，可选，1 至 9223372036854775807）<br>`rid`（数字，可选，1 至 9223372036854775807）<br>`user_id`（数字，可选，1 至 9223372036854775807）<br>`status`（数字，可选，0 至 10）<br>`name`（字符串，可选，长度至多 20，模糊）<br>`content`（字符串，可选，不经校验，模糊）<br>`time_start`（整数时间戳，可选，不经校验，只给它时为严格大于）<br>`time_end`（整数时间戳，可选，不经校验，只给它时为严格小于；两者都给为闭区间）<br>`orderby`（枚举，可选，`id`、`time`、`reply_time`，默认按 `gbook_time` 降序） | `code` 为 1，`msg` 为 `获取成功`，`info` 为 `offset`、`limit`、`total`、`rows`（行字段 `gbook_id`、`gbook_rid`、`user_id`、`gbook_status`、`gbook_name`、`gbook_ip`、`gbook_time`、`gbook_reply_time`、`gbook_content`、`gbook_reply`；不做输出转义） | 1001：参数错误: <校验文案> | `LegacyGbookApiService::getList` | 安全例外：只列已审核（`status=1`）的留言；`gbook_ip` 照 v10 保留键名、值恒为空串 |
| `submit` | 按条件（`config.gbook.login` 开启且未登录时拒绝；关闭时游客可发） | `gbook_content`（字符串，必填，trim 后非空；`config.gbook.content_max_len>0` 时不超过它，出厂 `0` 不限，只受列宽约束）<br>`gbook_name`（字符串，可选，默认空；仅游客使用，缺省昵称为「游客」，只受列宽约束）<br>`gbook_rid`（整数，可选，默认 0；按 v10 `max(0, intval(...))` 写入 `gbook.rid`，超出列范围 4294967295 的伪造值丢弃为 0） | `code` 为 1，`msg` 为 `保存成功!`，无 `info`（同一身份 30 秒内只能提交一次）。照 v10 不看 `config.gbook.status`、不校验验证码（`config.gbook.verify`），；`config.gbook.legacy_submit=false` 时一律拒绝 | 1006：留言功能已关闭（`legacy_submit=false`）<br>1004：内容不能为空（内容为空、内容超过 `content_max_len` 或列宽、游客昵称超过列宽、敏感词命中）<br>1003：登录后才可以发表留言<br>1005：请不要频繁操作<br>1002：保存失败! | `LegacyGbookApiService::submit` | D35，D36 |
| `report` | 否 | `id`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `ok`，无 `info`（同一身份对同一留言 86400 秒内只计一次） | 1001：参数错误（`id` 小于 1，或留言不存在或未审核）<br>1002：您已参与过了！（窗口内重复、同 IP 限频、其余未归类异常） | `LegacyGbookApiService::report` | D36 |

#### 发现
- `get_list` 固定只列已审核（`status=1`）的留言，`status` 取 1 以外的值时为空集。
- `get_list` 行字段 `gbook_ip` 照 v10 保留键名，值恒为空串，不对外输出作者来源 IP。
- `RULES` 中 `content`、`time_start`、`time_end` 规则不在 `SCENE_LIST` 内，不生效，但三个参数仍参与过滤；`get_list` 也不受 `config.gbook.status` 开关影响（直接查表）。
- `get_list` 的 `name` 与 `content` 是前导通配 `LIKE '%…%'`，会扫描 `gbook` 全表，`limit` 不减少扫描行数。
- `submit` 里 `ErrorCode::CaptchaInvalid`（`config.gbook.verify` 开启时，旧入口不接收验证码参数，必然触发）落到 `default`，回 `1002：保存失败!`；`ErrorCode::GbookDisabled` 只会来自 `legacy_submit=false`，回 `1006：留言功能已关闭`；`report` 里 `GbookDisabled` 落到 `default`，回 `1002：您已参与过了！`，文案与真实原因不符。
- `report` 的 `1001` 在 v10 里本是「`setInc('gbook_up')` 必然报错」的路径（类文档 D36 说明），v11 是显式回 1001，行为不同于 v10 的报错，属已登记偏离但文案未写进设计文档偏离表以外的位置。

### `comment`（LegacyCommentApiService）

v10 对应 `application/api/controller/Comment.php`（`mac_comment` 表）。`get_list`、`report`、`digg` 游客可用；`submit` 是否要求登录取决于 `config.comment.login`。先过总网关（同 `link` 节）；业务复用 `CommentService`、`ContentVoteService`。注意同一控制器内 `1003` 含义随动作不同（`submit` 为未登录，`report`、`digg` 为评论功能已关闭）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `get_list` | 否 | `offset`（数字，可选，默认 0，0 至 9223372036854775807）<br>`limit`（数字，可选，默认 20，1 至 100）<br>`rid`（数字，可选，缺省按 0，1 至 9223372036854775807）<br>`mid`（数字，可选，缺省按 0，1 至 99）<br>`orderby`（枚举，可选，`time`、`up`、`down`、`id`，默认 `time`） | `code` 为 1，`msg` 为 `获取成功`，`info` 为 `offset`、`limit`、`total`、`page`、`pagecount`、`rows`；`rows` 为顶层评论（`pid=0`、`status=1`），行字段为 v10 评论列（`comment_id`、`comment_mid`、`comment_rid`、`comment_pid`、`user_id`、`comment_status`、`comment_name`、`comment_ip`、`comment_time`、`comment_content`、`comment_up`、`comment_down`、`comment_reply`、`comment_report`）加 `user_portrait`、`comment_time_iso`、`comment_time_title`、`comment_time_label`、`sub`（一级回复数组，字段同上，`comment_time_label` 用 `H:i`） | 1001：参数错误: <校验文案> | `LegacyCommentApiService::getList` | D37，D38；安全例外：`comment_ip` 照 v10 保留键名、值恒为空串 |
| `submit` | 按条件（`config.comment.login` 开启且未登录时拒绝；关闭时游客可发） | `comment_mid`（字符串，必填，白名单 `1`、`2`、`3`、`8`、`9`、`11`、`12`）<br>`comment_rid`（整数，可选，默认 0）<br>`comment_pid`（整数，可选，默认 0；非 0 时须是同内容下已审核的顶层评论）<br>`comment_content`（字符串，必填，trim 后非空）<br>`comment_name`（字符串，可选；仅游客使用，未提交时缺省为「游客」） | `code` 为 1，`msg` 为 `保存成功!`，无 `info` | 1006：模型mid错误<br>1004：内容不能为空（内容为空、昵称或内容超长、敏感词命中）<br>1003：登录后才可以发表留言<br>1005：请不要频繁操作<br>1007：父级评论不存在<br>1008：评论功能已关闭<br>1002：保存失败! | `LegacyCommentApiService::submit` | D35，D38，D40 |
| `report` | 否 | `id`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `ok`，无 `info`（评论不存在或未审核时同样成功且不计数） | 1001：参数错误<br>1002：您已参与过了！（86400 秒窗口内重复、同 IP 限频、其余未归类异常）<br>1003：评论功能已关闭 | `LegacyCommentApiService::report` | D43 |
| `digg` | 否 | `id`（整数，必填，不小于 1）<br>`type`（字符串，可选，`up` 或 `down`；其他值只回显当前计数、不投票） | `code` 为 1，`msg` 为 `ok`，`data`（注意键名是 `data` 不是 `info`）为 `up`、`down`（整数，落库值加本次实际增量；评论不存在时回 0） | 1001：参数错误<br>1003：评论功能已关闭<br>1004：不在投票时间段内<br>1002：您已参与过了！（同身份同评论 30 秒内重复） | `LegacyCommentApiService::digg` | D39，D40，D41，D42 |

#### 发现
- 设计文档 D40 只写了 `submit`（1007、1008）与 `digg`（1003、1004）分配的新码，代码里 `report` 对 `CommentDisabled` 也回 `1003：评论功能已关闭`，设计文档偏离表未登记。
- `submit` 里 `ErrorCode::CaptchaInvalid`（`config.comment.verify` 开启时，旧入口不接收验证码参数）落到 `default`，回 `1002：保存失败!`。
- `get_list` 不受 `config.comment.status` 开关影响（直接查表），关闭评论功能后读仍可用、写回 1008。
- `get_list` 行字段（含 `sub`）`comment_ip` 与 v10 兼容标签 `{maccms:comment}`/`{maccms:gbook}` 的行一样，照 v10 保留键名、值恒为空串，不对外输出作者来源 IP。

### `danmaku`（LegacyDanmakuApiService）

v10 对应 `application/api/controller/Danmaku.php`（`mac_danmaku` 表）。读取（`get_list`、`dplayer` GET）游客可用；发送与举报要求登录（旧入口恒要求登录，不受 `config.danmaku.login` 影响）。先过总网关（同 `link` 节）；`config.danmaku.status` 关闭时各动作按偏离表 D45 分配的码返回。校验失败统一 `1001：参数错误: <文案>`，文案取自 `MESSAGES`：`影片ID不能为空`、`影片ID必须为数字`、`播放源ID不能为空`、`播放源ID必须为数字`、`集数ID不能为空`、`集数ID必须为数字`、`弹幕时间点不能为空`、`弹幕时间点必须为数字`、`弹幕内容不能为空`、`弹幕内容最多200个字符`、`弹幕ID不能为空`、`弹幕ID必须为数字`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `get_list` | 否 | `vod_id`（数字，必填）<br>`sid`（数字，必填）<br>`nid`（数字，必填）<br>`limit`（整数，可选，不经校验；缺省 1000，显式值取 min(limit,2000)，0 返回全集，负数按 1） | `code` 为 1，`msg` 为 `ok`，`info` 为 `total`（实际返回行数）与 `rows`（行字段 `danmaku_id`、`danmaku_time`、`danmaku_type`、`danmaku_color`、`danmaku_text`、`user_name`、`danmaku_send_time`），只含 `status=1`，按播放时间升序 | 1001：参数错误: <校验文案><br>1002：弹幕功能已关闭 | `LegacyDanmakuApiService::getList` | D45，D47 |
| `dplayer` | 按方法而定：GET 否，POST 是（未登录回 `code` 为 1 的信封），其余方法无登录判断 | GET：`id`（字符串，必填，格式 `{vod_id}-{sid}-{nid}`，段数不足三段回空数据）<br>POST：`id`（同上）、`text`（字符串，必填，非空）、`time`（数字，可选，默认 0）、`type`（整数，可选，默认 0）、`color`（字符串，可选，默认 `#FFFFFF`） | GET：`code` 为 0，`data` 为二维数组，每项 `[播放时间(float), 类型(int), 颜色(字符串), 作者(字符串), 文本(字符串)]`，恒取 1000 条<br>POST：`code` 为 0，`msg` 为 `保存成功!`<br>其余 HTTP 方法：`code` 为 1，`msg` 为 `参数错误` | GET：`code` 为 1 且 `data` 为空数组（`id` 段数不足，或弹幕功能已关闭）<br>POST（均为 `code` 为 1 的信封，只带 `msg`）：请先登录；参数错误（`id` 段数不足或发送校验失败）；影片不存在；影片当前不可用；弹幕内容不能为空；发送过于频繁，请稍后再试；内容包含敏感词；弹幕功能已关闭；保存失败!<br>其余方法：`code` 为 1，`msg` 为 `参数错误` | `LegacyDanmakuApiService::dplayer`（分派到 `dplayerGet`、`dplayerPost`） | D44，D45，D47，D49 |
| `send` | 是（未登录 1010） | `vod_id`（数字，必填）<br>`sid`（数字，必填）<br>`nid`（数字，必填）<br>`time`（数字，必填，播放时间点）<br>`text`（字符串，必填，长度至多 200，trim 后须非空，另受 `config.danmaku.max_length` 约束）<br>`type`（整数，可选，默认 0，不在 0、1、2 内静默改 0）<br>`color`（字符串，可选，默认 `#FFFFFF`，不合法值由 `DanmakuService` 静默回落 `#FFFFFF`） | `code` 为 1，`msg` 为 `保存成功!`，无 `info` | 1010：请先登录<br>1001：参数错误: <校验文案><br>1004：影片不存在<br>1006：影片当前不可用<br>1002：弹幕内容不能为空<br>1003：发送过于频繁，请稍后再试<br>1003：内容包含敏感词<br>1008：参数错误<br>1007：弹幕功能已关闭<br>1002：保存失败! | `LegacyDanmakuApiService::send` | D44，D45，D49 |
| `report` | 是（未登录 1010） | `danmaku_id`（数字，必填） | `code` 为 1，`msg` 为 `举报成功`，无 `info`；24 小时内同一用户重复举报也是 `code` 为 1，`msg` 为 `您已举报过该弹幕` | 1010：请先登录<br>1001：参数错误: <校验文案><br>1002：弹幕不存在<br>1003：该弹幕已被处理，无需再举报<br>1004：弹幕功能已关闭<br>1005：操作过于频繁，请稍后再试（仅 `config.danmaku.report_max` 大于 0 时可能出现） | `LegacyDanmakuApiService::report` | D45，D46，D48 |

#### 发现
- 设计文档 D45 称 `config.danmaku.login` 关闭后「会出现允许游客发送的分支」，但旧入口 `send`、`dplayer` POST、`report` 在兼容层先强制要求登录，该配置对旧入口无效（原生端点有效）。
- `dplayer` GET 成功时 `code` 为 0，而「段数不足」「功能关闭」时 `code` 为 1，成功码与空结果码方向相反，类文档称这是 v10 原始形状与 DPlayer 约定，未能在本仓库核对 v10。
- `dplayer` GET 忽略 `limit`（恒走 `listLegacy` 默认 1000），与类文档及 D47「`dplayer` GET 恒 1000」一致；`dplayer` POST 的「保存失败!」等文案取自 `dplayerPost` 的 `match` 兜底，`dplayer` 没有数字错误码。
- `send` 的 `1002：弹幕内容不能为空` 只有 `text` 为纯空白时才可达（空串已被 `require` 规则在更前面拦成 1001）。

### `chatroom`（LegacyChatroomApiService）

v10 对应 `application/api/controller/Chatroom.php`（`mac_chatroom` 表）。`get_list` 游客可用（受读取限频），`send`、`report` 要求登录（旧入口恒要求登录）。先过总网关（同 `link` 节）；`config.chatroom.status` 关闭时各动作回「聊天室功能已关闭」（码因动作而异）。不查 `vod` 表（与 v10 一致）。校验失败统一 `1001：参数错误: <文案>`，文案取自 `MESSAGES`：`影片ID不能为空`、`影片ID必须为数字`、`聊天内容不能为空`、`聊天内容最多500个字符`、`聊天ID不能为空`、`聊天ID必须为数字`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `get_list` | 否 | `vod_id`（数字，必填）<br>`after_id`（整数，可选，不经校验，大于 0 时增量拉取）<br>`limit`（整数，可选，不经校验，缺省取 `config.chatroom.history_limit_default`，上限 `history_limit_max`，下限 1） | `code` 为 1，`msg` 为 `ok`，`info` 为 `rows`（行字段 `chat_id`、`vod_id`、`user_id`、`user_name`、`chat_content`、`chat_time`、`user_portrait`、`chat_time_text`）、`last_id`（本页最后一条 `chat_id`，无数据为 0）、`total`（本页条数）；只含 `status=1`，按 `id` 升序；`user_portrait` 为会员头像，无头像、游客或会员不存在时为 `/static_new/images/touxiang.png`（一次批量查询） | 1001：参数错误: <校验文案><br>1004：发送过于频繁，请稍后再试（读取限频：登录按用户 2 秒，匿名按 IP 3 秒）<br>1002：聊天室功能已关闭 | `LegacyChatroomApiService::getList` | D51 |
| `send` | 是（未登录 1010） | `vod_id`（数字，必填）<br>`content`（字符串，必填，长度至多 500，trim 后须非空，另受 `config.chatroom.max_length` 约束） | `code` 为 1，`msg` 为 `保存成功`，无 `info` | 1010：请先登录<br>1001：参数错误: <校验文案><br>1002：聊天内容不能为空<br>1006：您已被禁言<br>1003：发送过于频繁，请稍后再试<br>1003：内容包含敏感词<br>1008：参数错误<br>1007：聊天室功能已关闭<br>1002：保存失败! | `LegacyChatroomApiService::send` | D44，D45 |
| `report` | 是（未登录 1010） | `chat_id`（数字，必填） | `code` 为 1，`msg` 为 `举报成功`，无 `info`；24 小时内同一用户重复举报也是 `code` 为 1，`msg` 为 `您已举报过该消息` | 1010：请先登录<br>1001：参数错误: <校验文案><br>1002：消息不存在<br>1003：该消息已被处理，无需再举报<br>1004：聊天室功能已关闭<br>1005：操作过于频繁，请稍后再试（仅 `config.chatroom.report_max` 大于 0 时可能出现） | `LegacyChatroomApiService::report` | D46，D48，D50 |

#### 发现
- 类文档与 `report` 方法注释里的 D50 描述、以及设计文档 §17.5.1 的 D50 仍写「`ChatroomService::report()` 本身不做登录判断」，现代码里该方法已接收 `?User` 并在未登录时抛 `Unauthenticated`（P2b 收进 Service）；兼容层仍先做一次登录判断，行为一致，但文档描述过期，且 `report` 的 `match` 里没有 `Unauthenticated` 分支（不可达）。
- `get_list` 里任何非 `TooManyRequests` 的 `ApiException` 都回 `1002：聊天室功能已关闭`。
- 同 `danmaku`：`config.chatroom.login` 关闭对旧入口无效（兼容层恒要求登录）。
- `get_list` 的读取限频码 `1004` 文案为 `发送过于频繁，请稍后再试`（照抄 v10 `chatroom/rate_limit`），无法在本仓库核对 v10。

### `follow`（LegacyFollowApiService）

v10 对应 `application/api/controller/Follow.php` 与模型 `Follow`（`user_follow` 表）。`follow`、`unfollow`、`mutual`、`status` 要求登录；`following`、`fans` 仅在未给出有效 `uid` 时要求登录；`profile` 游客可读。`follow`、`unfollow` 在登录之后还要过 CSRF 检查（`LegacyCsrfGuard`：请求头 `X-Requested-With` 必须为 `XMLHttpRequest`，且 `Origin` 为空或与 `Host` 同域，否则回 `1001：参数错误`）。先过总网关（同 `link` 节）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `follow` | 是 | `follow_uid`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `关注成功`，`info` 为 `mutual`（0 或 1） | 1010：请先登录<br>1001：参数错误（CSRF 不通过，或 `follow_uid` 小于 1）<br>1002：不能关注自己<br>1003：目标用户不存在<br>1003：操作过于频繁，请稍后再试（`config.follow.timespan` 窗口，默认 3 秒）<br>1004：保存失败! | `LegacyFollowApiService::follow` | D52 |
| `unfollow` | 是 | `follow_uid`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `已取消关注`，无 `info` | 1010：请先登录<br>1001：参数错误（CSRF 不通过，或 `follow_uid` 小于 1）<br>1003：操作过于频繁，请稍后再试<br>1003：取消关注失败!（含自己取关自己、目标用户不存在等其余异常）<br>1002：未关注该用户 | `LegacyFollowApiService::unfollow` | D52 |
| `following` | 按条件（`uid` 缺省或小于 1 时要求登录并取自己的 id；`uid` 不小于 1 时无需登录） | `uid`（整数，可选，默认取当前登录用户）<br>`page`（整数，可选，默认 1，下限 1）<br>`limit`（整数，可选，默认 20，范围 1 至 100，超出钳制） | `code` 为 1，`msg` 为 `数据列表`，顶层 `page`、`pagecount`、`limit`、`total`、`list`（行字段 `user_id`、`follow_uid`、`follow_status` 恒为 1、`follow_mutual`、`follow_time`、`follow_user_name`、`follow_portrait`）；`uid` 对应用户不存在时回 `total` 为 0 的空列表 | 1010：请先登录 | `LegacyFollowApiService::following` | D37，D53 |
| `fans` | 按条件（同 `following`） | 同 `following` | 同 `following`，每行 `user_id`、`follow_uid` 两侧互换（`follow_uid` 为被查用户，`user_id` 为粉丝） | 1010：请先登录 | `LegacyFollowApiService::fans` | D37，D53 |
| `mutual` | 是 | `follow_uid`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `ok`，`info` 为 `mutual`（0 或 1） | 1010：请先登录<br>1001：参数错误 | `LegacyFollowApiService::mutual` | 无 |
| `status` | 是 | `follow_uid`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `ok`，`info` 为 `following`、`mutual`（均为 0 或 1）、`following_count`、`fans_count`（实时计数，整数） | 1010：请先登录<br>1001：参数错误 | `LegacyFollowApiService::status` | 无 |
| `profile` | 否（登录可选，登录后 `is_login` 为 1） | `uid`（整数，必填，不小于 1） | `code` 为 1，`msg` 为 `ok`，`info` 为 `user_id`、`display_name`、`user_portrait`、`user_reg_time`、`following_count`、`fans_count`、`dynamics_count`、`following`、`mutual`、`is_self`、`is_login`、`recent_dynamics`（最近 3 条动态，字段 `dynamics_id`、`user_id`、`dynamics_type`、`dyn_mid`、`dyn_rid`、`dyn_pid`、`dyn_text`、`dyn_time`、`user_name`、`user_portrait`、`dynamics_type_text`） | 1001：参数错误<br>1003：目标用户不存在<br>1007：该用户已被禁用 | `LegacyFollowApiService::profile` | D37 |

#### 发现
- `unfollow` 对「自己取关自己」与「目标用户不存在」实际回 `1003：取消关注失败!`（`FollowService::unfollow()` 在这两处先抛 `ValidationFailed`/`NotFound`），而类文档称自己取关自己「天然落到未关注分支」即 `1002：未关注该用户`，与代码不符；这两种情形在 v10 下的返回码需与 v10 核对。
- `following`、`fans` 的 `catch` 吞掉的是所有 `ApiException`，不只是 D53 描述的 `NotFound`（实际只会出现 `NotFound`，行为等价，但描述不精确）。
- 设计文档 §4.4 早期清单把 `following`/`fans`/`mutual`/`status`/`profile` 都标为「需要」登录；现代码里 `profile` 游客可读，`following`/`fans` 仅在 `uid` 缺省或小于 1 时要求登录（类文档称照抄 v10 顺序）。
- 设计文档 D52 与 D53 的「命中后 1003」两处同码不同文案（目标用户不存在 与 操作过于频繁，请稍后再试），客户端只能靠 `msg` 区分。

### `share`（LegacyShareApiService）

v10 对应 `application/api/controller/Share.php` 与模型 `ShareLog`（`share_log` 表）。`record`、`history` 都要求登录（v10 `record()` 第一步即登录检查，与派单原文「游客可访问」不符，以 v10 源码为准）。`record` 在登录之后还要过 CSRF 检查（`LegacyCsrfGuard`，规则同 `follow` 节）。先过总网关（同 `link` 节）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `record` | 是 | `mid`（整数，必填，不小于 1，白名单 1、2、3、8、12）<br>`rid`（整数，必填，不小于 1）<br>`platform`（字符串，必填，trim 后非空，长度至多 30） | `code` 为 1，`msg` 为 `分享成功`，无 `info`（同一用户同一内容按天去重，重复分享也回同一成功信封） | 1010：请先登录<br>1001：参数错误（CSRF 不通过，缺 `mid`、`rid`、`platform`，或 `platform` 超过 30 字节）<br>1003：参数错误（`mid` 不在白名单）<br>1004：内容不存在<br>1003：分享过于频繁，请稍后再试（`config.share.timespan` 窗口，默认 3 秒）<br>1005：保存失败! | `LegacyShareApiService::record` | D54 |
| `history` | 是 | `page`（整数，可选，默认 1，下限 1）<br>`limit`（整数，可选，默认 20，范围 1 至 100，超出钳制） | `code` 为 1，`msg` 为 `数据列表`，顶层 `page`、`pagecount`、`limit`、`total`、`list`（行字段 `share_id`、`user_id`、`share_mid`、`share_rid`、`share_platform`、`share_ip`、`share_day`、`share_time`、`user_name`、`user_portrait`）；只返回当前登录用户自己的记录，不接受 `uid` 覆盖 | 1010：请先登录 | `LegacyShareApiService::history` | D37 |

#### 发现
- `record` 的 `1003` 同时用于「`mid` 不在白名单（`参数错误`）」与「限流（`分享过于频繁，请稍后再试`）」，同码不同文案，类文档称照抄 v10。
- `record` 的 `strlen($platform) > 30` 按字节而非字符计长，与 v10 校验器 `max:30`（按字符）在多字节输入下可能不同，无法在本仓库核对 v10。
- `record` 的 `ErrorCode::ValidationFailed` 在 `ShareService::store()` 中只有 `mid` 不在更宽白名单时才抛，被兼容层前置的窄白名单挡住，`match` 里该情形走 `default` 的 `1005：保存失败!` 不可达。

### `dynamics`（LegacyDynamicsApiService）

v10 对应 `application/api/controller/Dynamics.php` 与模型 `Dynamics`（`mac_dynamics` 表）。`feed` 无条件要求登录；`user_dynamics` 仅在 `uid` 缺省或小于 1 时要求登录，`uid` 不小于 1 时匿名可查任意用户的公开动态（v10 无关系校验，照抄）。动态类型白名单为 `fav`、`comment`、`reply`、`follow`、`share`。先过总网关（同 `link` 节）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | HTTP 200，空响应体（无 JSON） | 无 | `AbstractLegacyApiService::emptyIndex` | 无 |
| `feed` | 是 | `page`（整数，可选，默认 1，下限 1）<br>`limit`（整数，可选，默认 20，范围 1 至 100，超出钳制） | `code` 为 1，`msg` 为 `数据列表`，顶层 `page`、`pagecount`、`limit`、`total`、`list`（行字段 `dynamics_id`、`user_id`、`dynamics_type`、`dyn_mid`、`dyn_rid`、`dyn_pid`、`dyn_text`、`dyn_time`、`user_name`、`user_portrait`、`dynamics_type_text`）；来源为当前用户关注的人，零关注时 `total` 为 0 的空列表 | 1010：请先登录 | `LegacyDynamicsApiService::feed` | D55 |
| `user_dynamics` | 按条件（`uid` 缺省或小于 1 时要求登录并取自己的 id；`uid` 不小于 1 时无需登录） | `uid`（整数，可选，默认取当前登录用户）<br>`page`（整数，可选，默认 1，下限 1）<br>`limit`（整数，可选，默认 20，范围 1 至 100，超出钳制） | 同 `feed`，来源为 `uid` 对应用户本人的动态 | 1010：请先登录 | `LegacyDynamicsApiService::userDynamics` | D55 |

#### 发现
- 类文档称 `user_dynamics` 委托 `DynamicService::legacyListForUser()`，代码实际调用 `DynamicService::publicListForUser()`（前者仅转调后者，行为等价）。
- 设计文档 D37 的适用范围只列了 `following`/`fans`/`profile`/`share history`；`feed`、`user_dynamics` 的 `user_portrait` 同属一类。 已把这些输出点连同评论、聊天室、会员 `login`/`get_info`/`get_detail` 与登录 Cookie 一并改回 v10 默认图回退（`LegacyUserPortrait`）。
- `user_dynamics` 在 `uid` 不小于 1 时对匿名调用方开放，且不套用 `DynamicService::isVisible()`（D55）；这是照抄 v10 的有意口径，但属于需要作者知悉的暴露面。

## G3 会员变现与交易

### `task`（LegacyTaskApiService）

v10 对应 `application/api/controller/Task.php`。所有动作先过 `PublicApi::check_config()` 总网关（`legacy.publicapi_status` 关闭输出纯文本 `closed`；`legacy.publicapi_charge` 开启且来源 IP 不在 `legacy.publicapi_auth` 名单输出纯文本 `域名未授权`），未知动作输出 `404：未找到该动作`。除 `index` 外每个动作都要登录（v10 凭证：JWT 或 Cookie 三件套），未登录统一 `1401：请先登录`；`1001` 参数错误类校验文案以代码为准，下表逐字列出。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `get_task_list` | 是 | 无 | `1：获取成功`；`info` 为对象：`daily_tasks`（数组，`type=1` 的任务行）、`newbie_tasks`（数组，其余类型任务行）、`sign_info`（对象，见 `get_sign_info`）、`today_earned`（int）、`user_points`（int）；任务行 14 键：`task_id`/`task_name`/`task_type`/`task_action`/`task_icon`/`task_desc`/`task_points`/`task_target`/`task_sort`/`task_status`/`task_time_add`/`task_time`/`progress`/`status`；读取前先按新手任务规则现场检测并置为可领取 | `1401：请先登录` | `LegacyTaskApiService::getTaskList` | D58 |
| `daily_sign` | 是 | 无 | `1：签到成功`；`info` 对象：`points`（int，本次签到积分）、`base_points`（int，与 `points` 相同）、`serial_days`（int，连续天数）、`claimable_milestones`（int，可领取的里程碑数） | `1401：请先登录`<br>`1001：今日已签到`<br>`1002：保存失败!` | `LegacyTaskApiService::dailySign`（调 `SignInService::checkin`） | D59 |
| `get_sign_info` | 是 | 无 | `1：获取成功`；`info` 对象 8 键：`is_signed_today`、`serial_days`、`total_signs`、`month_signs`、`month_dates`（数组）、`month_total_points`、`milestones`（数组，每项 11 键：`milestone_id`/`milestone_name`/`milestone_days`/`milestone_points`/`milestone_icon`/`milestone_desc`/`milestone_sort`/`milestone_status`/`milestone_time_add`/`milestone_time`/`status`，`status` 为领取状态 0／1／2）、`next_milestone` | `1401：请先登录` | `LegacyTaskApiService::getSignInfo` | 无 |
| `claim_sign_milestone` | 是 | `milestone_id`（整数，必填，小于等于 0 或缺省按参数错误） | `1：里程碑奖励领取成功`；`info` 对象：`points`（int）、`milestone_days`（int） | `1401：请先登录`<br>`1001：参数错误`<br>`1001：里程碑不存在`<br>`1002：连续签到天数未达标`<br>`1003：里程碑奖励已领取`<br>`1004：保存失败!` | `LegacyTaskApiService::claimSignMilestone`（调 `SignInService::claimMilestone`） | D60 |
| `claim_reward` | 是 | `task_id`（整数，必填，小于等于 0 或缺省按参数错误） | `1：领取成功`；`info` 对象：`points`（int） | `1401：请先登录`<br>`1001：参数错误`<br>`1001：任务不存在`<br>`1002：任务尚未完成`（本期无进度行）<br>`1003：任务尚未完成`（本期有进度行但未达标）<br>`1004：奖励已领取`<br>`1005：保存失败!` | `LegacyTaskApiService::claimReward`（调 `TaskService::claim`） | 无 |
| `report_progress` | 是 | `task_action`（字符串，必填，枚举 `watch_vod`／`share_vod`／`post_comment`，其余值按参数错误） | `1：ok`（本次进度已累加）或 `1：任务已完成`（已达标或已领取，不再累加）；`info` 对象 10 键：`log_id`/`user_id`/`task_id`/`task_action`/`log_progress`/`log_status`/`log_points`/`log_date`/`log_time`/`log_claim_time` | `1401：请先登录`<br>`1001：参数错误`<br>`1001：任务不存在` | `LegacyTaskApiService::reportProgress`（调 `TaskProgressService::reportByClient`） | D57 |

#### 发现
- `LegacyTaskApiService` 类文档里 D60 的描述（「v11 `claimMilestone()` 先判已领，已领过又断签得 `1003`」）已过时：当前 `SignInService::claimMilestone()` 先判连续天数再判已领（与 v10 一致），已领过又断签得 `1002：连续签到天数未达标`；设计文档偏离表 D60 已是「已改回 v10」，类文档未同步。
- 设计文档 §18.2 把 `Task::report_progress` 写成「不迁移」，与代码和偏离表 D57 不一致：代码已实现该动作（客户端上报进度；作者 2026-10-08 裁定保留）。
- 设计文档 §18.2 的 `claim_reward` 描述为「`1002` 无进度行、`1003` 未达标」，代码里两者文案同为「任务尚未完成」，仅 code 不同（有无进度行：`TaskService::hasPeriodLog`）；v10 对应文案出处读不到，已按代码逐字写出。

### `coupon`（LegacyCouponApiService）

v10 对应 `application/api/controller/Coupon.php`。先过 `PublicApi::check_config()` 总网关（`closed`／`域名未授权` 纯文本，未知动作 `404：未找到该动作`）；两个动作都要登录，未登录 `1401：未登录`。`receive` 的门禁顺序同 v10：登录、POST、CSRF（请求头 `X-Requested-With: XMLHttpRequest`，带 `Origin` 时主机须与 `Host` 一致，不满足 `1001：参数错误`）、限流、参数校验、领取。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `get_list` | 是 | `scene`（字符串，可选，默认 `all`，枚举 `all`／`recharge`／`vip`，其余值按 `all`）<br>`price`（浮点，可选，默认 0；大于 0 时过滤满减门槛高于它的券）<br>`group_id`（整数，可选，默认 0；仅 `scene=vip` 且券目标限定会员组时参与过滤）<br>`long`（字符串，可选，默认空；仅 `scene=vip` 且券目标限定时长时参与过滤） | `1：获取成功`；`info` 对象：`available`（数组，可领取且本会员未持有的券）、`mine`（数组，本会员已持有的券，另附 `coupon_user_id`/`coupon_user_status`/`order_code`/`usable`）；券行 15 键：`coupon_id`/`coupon_name`/`coupon_type`/`coupon_value`/`coupon_min_price`/`coupon_scene`/`coupon_target`/`coupon_total`/`coupon_received`/`coupon_used`/`coupon_per_user`/`coupon_start_time`/`coupon_end_time`/`coupon_status`/`coupon_time`，两组均附 `coupon_target_arr`；折扣券 `coupon_value` 按 v10 口径输出（抵扣百分比）；不分页 | `1401：未登录` | `LegacyCouponApiService::getList` | D61，D62，D63，D99 |
| `receive` | 是 | `coupon_id`（整数，必填，小于 1 或缺省按参数错误）<br>HTTP 方法须为 POST；请求头 `X-Requested-With: XMLHttpRequest` | `1：领取成功`；`info` 对象：`coupon_user_id`（int） | `1401：未登录`<br>`1001：参数错误`（非 POST、CSRF 不通过、`coupon_id` 非法）<br>`1020：请求过于频繁，请在 60 秒后再试`（会员桶与来源 IP 桶各 10 次每 60 秒）<br>`1002：优惠券不存在`<br>`1003：优惠券已下架`<br>`1004：优惠券尚未开始`<br>`1005：优惠券已过期`<br>`1006：已达每人领取上限`<br>`1007：优惠券已领完`<br>`1009：保存失败!` | `LegacyCouponApiService::receive`（调 `CouponService::claim`） | D61，D64，D65 |

#### 发现
- 无设计文档与代码的实质分歧；`receive` 的 `1003`／`1004`／`1005`／`1007` 由 `CouponService::unavailableReason()` 还原，原因不可判定时落到 `1007：优惠券已领完`。
- `get_list` 的 `mine` 分组先于库存判断，`available` 才受库存、满减门槛、`vip` 场景目标过滤影响（代码顺序如此，与类文档一致）。

### `seckill`（LegacySeckillApiService）

v10 对应 `application/api/controller/Seckill.php`。先过 `PublicApi::check_config()` 总网关（`closed`／`域名未授权` 纯文本，未知动作 `404：未找到该动作`）；三个动作都要登录，未登录 `1401：未登录`。`buy` 的门禁顺序同 v10：登录、POST、CSRF（请求头 `X-Requested-With: XMLHttpRequest`，带 `Origin` 时主机须与 `Host` 一致）、限流（会员桶与来源 IP 桶各 20 次每 60 秒）、参数校验、购买。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `get_list` | 是 | 无（固定取最多 20 条，进行中的活动，按创建时间倒序） | `1：获取成功`；`info` 对象：`list`（数组，每项为 14 键活动行 `seckill_id`/`seckill_name`/`seckill_target_type`/`seckill_target_id`/`seckill_target_long`/`seckill_origin_points`/`seckill_price_points`/`seckill_total`/`seckill_sold`/`seckill_per_user`/`seckill_start_time`/`seckill_end_time`/`seckill_status`/`seckill_time`，另附 `countdown`（int，剩余秒数，无结束时间或已过为 0）、`stock_remaining`（int，不小于 0）、`already_bought`（0/1，当前用户是否已参与过该活动；按本页活动 ID 一次批量查询））、`total`（int，命中总数） | `1401：未登录` | `LegacySeckillApiService::getList` | D66，D70 |
| `get_detail` | 是 | `seckill_id`（整数，必填，小于 1 或缺省按参数错误） | `1：获取成功`；`info` 为 14 键活动行（键同 `get_list`，不过滤状态与时间），另附 `already_bought`（0/1） | `1401：未登录`<br>`1001：参数错误`<br>`1002：获取失败` | `LegacySeckillApiService::getDetail` | D66，D70 |
| `buy` | 是 | `seckill_id`（整数，必填，小于 1 或缺省按参数错误）<br>HTTP 方法须为 POST；请求头 `X-Requested-With: XMLHttpRequest` | `1：秒杀成功`；`info` 对象：`order_code`（string）、`seckill_price_points`（int） | `1401：未登录`<br>`1001：参数错误`（非 POST、CSRF 不通过、`seckill_id` 非法）<br>`1020：请求过于频繁，请在 60 秒后再试`<br>`1002：秒杀活动不存在`<br>`1003：秒杀活动已下架`<br>`1004：秒杀尚未开始`<br>`1005：秒杀已结束`<br>`1006：已达每人限购上限`<br>`1007：秒杀已售罄`<br>`1008：积分不够，无法升级`<br>`1002：获取会员组信息失败`<br>`1010：保存失败!` | `LegacySeckillApiService::buy`（调 `SeckillService::purchase`） | D66，D67，D68，D69 |

#### 发现
- `buy` 还会输出 `1002：获取会员组信息失败`（目标会员组无效时，对应 `GroupUpgradeInvalid`），类文档与设计文档 §18.2 的错误码清单（`1002/1003/1004/1005/1006/1007/1008`）只写了 `1002` 不存在，未提这条同码异文案的分支。
- 类文档 D68 提到 v10 有 `1008 秒杀价配置错误` 兜底，v11 代码里 `1008` 只用于「积分不够，无法升级」，没有价格配置错误分支（v11 允许价格为 0）。

### `cash`（LegacyCashApiService）

v10 对应 `application/api/controller/Cash.php`，涉及真钱。先过 `PublicApi::check_config()` 总网关（`closed`／`域名未授权` 纯文本，未知动作 `404：未找到该动作`）。`get_list`／`get_detail`／`create`／`del` 要登录，未登录 `1401：未登录，请先登录`；`get_config` 不要登录。校验失败统一 `1001：参数错误: <校验文案>`，自定义文案：`提现记录ID不能为空`、`提现金额不能为空`、`提现金额必须大于0`、`银行名称不能为空`、`银行账号不能为空`、`收款人姓名不能为空`，其余规则（`number`／`between`／`max`／`in`／`float`）按 ThinkPHP 5 中文模板，如 `limit只能在 1 - 100 之间`、`status必须在 0,1 范围内`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `get_list` | 是 | `page`（整数，可选，默认 1，范围 1 到 9223372036854775807）<br>`limit`（整数，可选，默认 20，范围 1 到 100）<br>`status`（整数，可选，不传不过滤，枚举 0／1） | `1：获取成功`；`info` 为 v10 `listData()` 整个返回值（含嵌套 `code`=1、`msg`=`数据列表`）：`page`、`pagecount`、`limit`、`total`、`list`（数组，每项为 10 键提现行 `cash_id`/`user_id`/`cash_status`/`cash_points`/`cash_money`/`cash_bank_name`/`cash_bank_no`/`cash_payee_name`/`cash_time`/`cash_time_audit`，另附 `user_name`）；只列本人，不含已撤销（`status=3`）的记录 | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`（`page`／`limit`／`status` 规则） | `LegacyCashApiService::getList`（调 `CashService::legacyListOwn`） | D74，D75，D76 |
| `get_detail` | 是 | `cash_id`（整数，必填，范围 1 到 9223372036854775807） | `1：获取成功`；`info` 为 10 键提现行（键同 `get_list` 的行，不含 `user_name`） | `1401：未登录，请先登录`<br>`1001：参数错误: 提现记录ID不能为空`（及 `cash_id` 的 `number`／`between` 文案）<br>`1002：获取失败`（不存在与不是本人不区分） | `LegacyCashApiService::getDetail`（调 `CashService::legacyFindOwn`） | D74，D75 |
| `create` | 是 | `cash_money`（浮点，必填，大于 0）<br>`cash_bank_name`（字符串，必填，长度不超过 60）<br>`cash_bank_no`（字符串，必填，长度不超过 30）<br>`cash_payee_name`（字符串，必填，长度不超过 30）<br>请求头 `X-Requested-With: XMLHttpRequest`（v10 无 POST 方法限制） | `1：保存成功!`（无 `info`） | `1401：未登录，请先登录`<br>`1001：参数错误`（CSRF 不通过）<br>`1001：参数错误: <校验文案>`<br>`1005：提现功能未开启！`<br>`1006：最低提现金额！：<下限，单位元>`<br>`1007：提现太多了,没有这么多积分哦！`<br>`1004：保存失败!` | `LegacyCashApiService::create`（调 `CashService::applyByMoney`） | D71，D72，D75 |
| `del` | 是 | `ids`（字符串，可选，逗号分隔的提现记录 id，长度不超过 200）<br>`all`（可选，值为 `1` 时删除本人全部记录；`ids` 与 `all=1` 至少给一个） | `1：删除成功`（无 `info`，命中 0 条同样成功） | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`（`ids` 超长，如 `ids长度不能超过 200`）<br>`1001：参数错误: ids 或 all=1 必须`<br>`1001：参数错误: ids 格式不正确` | `LegacyCashApiService::del`（调 `CashService::legacyDelete`） | D73，D75，D77 |
| `get_config` | 否 | 无 | `1：获取成功`；`info` 对象：`cash_status`（int，0／1）、`cash_min`（浮点，单位元，由配置的积分下限除以兑换比例换算，比例不大于 0 时为 0）、`cash_ratio`（int，1 元兑积分数） | 无 | `LegacyCashApiService::getConfig` | D71 |

#### 发现
- 类文档开头与设计文档 §18.2 把 `del` 描述为「撤销待审核、同事务解冻」并提到 `legacyCancelPending()`，与代码不一致：代码调用的是 `CashService::legacyDelete()`（对本人任意状态记录物理删除，仅待审核的退回冻结积分，与偏离表 D73 一致），全仓不存在 `legacyCancelPending`。
- `create` 的 `1006` 文案末尾的下限金额取自配置换算，字面量为 `最低提现金额！：` 加数值，数值格式（PHP 浮点转字符串）未在代码里固定位数。
- v10 校验文案模板的出处（ThinkPHP 5 语言包）读不到，`<校验文案>` 以 `LegacyTp5Validator::TYPE_MSG` 为准。

### `order`（LegacyOrderApiService）

v10 对应 `application/api/controller/Order.php`（充值订单）。先过 `PublicApi::check_config()` 总网关（`closed`／`域名未授权` 纯文本，未知动作 `404：未找到该动作`）；四个动作都要登录，未登录 `1401：未登录，请先登录`。`create` 只建单、不调支付网关，付款由 `payment/gopay` 另行发起；`create` 门禁顺序同 v10：登录、POST、CSRF（请求头 `X-Requested-With: XMLHttpRequest`）、限流（会员桶与来源 IP 桶各 20 次每 60 秒）、参数校验、最低充值额、用券、落库。校验失败统一 `1001：参数错误: <校验文案>`，自定义文案仅 `订单号格式错误`（`order_code` 超过 30 字符），其余按 ThinkPHP 5 中文模板。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `create` | 是 | `price`（浮点，可选，缺省按 0，规则大于等于 0，允许两位小数）<br>`coupon_user_id`（整数，可选，默认 0 表示不用券，规则大于等于 0，为领取记录 id）<br>HTTP 方法须为 POST；请求头 `X-Requested-With: XMLHttpRequest` | `1：订单创建成功`；`info` 对象：`order_code`（string）、`order_price`（应付金额，券只减应付现金）、`order_points`（int，到账积分按原价计）、`order_time`（int，时间戳） | `1401：未登录，请先登录`<br>`1001：参数错误`（非 POST、CSRF 不通过）<br>`1020：请求过于频繁，请在 60 秒后再试`<br>`1001：参数错误: <校验文案>`（`price`／`coupon_user_id` 规则）<br>`1002：最小充值金额不能低于<下限>元`<br>`1002：保存失败!`<br>用券失败（码与文案取自 `CouponService` 的 v10 口径）：`1003：优惠券已下架`、`1004：优惠券尚未开始`、`1005：优惠券已过期`、`1010：优惠券不属于当前用户`、`1010：优惠券已使用`、`1011：优惠券已被其他订单占用`、`1012：订单金额未达满减门槛`、`1013：优惠券场景不匹配`、`1014：优惠券适用目标不匹配`、`1015：全额抵扣券不能创建零元订单` | `LegacyOrderApiService::create`（调 `OrderService::createOrderRecord`） | D78，D79，D80，D83，D85 |
| `get_list` | 是 | `page`（整数，可选，默认 1，范围 1 到 9223372036854775807）<br>`limit`（整数，可选，默认 20，范围 1 到 100）<br>`status`（整数，可选，不传不过滤，枚举 0／1） | `1：获取成功`；`info` 为 v10 `listData()` 整个返回值（含嵌套 `code`=1、`msg`=`数据列表`）：`page`、`pagecount`、`limit`、`total`、`list`（数组，每项 10 键订单行 `order_id`/`user_id`/`order_status`/`order_code`/`order_price`/`order_time`/`order_points`/`order_pay_type`/`order_pay_time`/`order_remarks`，另附 `user_name`）；只列本人；`order_remarks` 只下发带 `biz` 的订单快照，折扣券快照里的 `coupon_value` 按 v10 口径换算 | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>` | `LegacyOrderApiService::getList`（调 `OrderService::legacyListOwn`） | D81，D82，D83，D84，D99 |
| `get_detail` | 是 | `order_id`（整数，可选，范围 1 到 9223372036854775807，优先于 `order_code`）<br>`order_code`（字符串，可选，长度不超过 30；`order_id` 与 `order_code` 至少给一个） | `1：获取成功`；`info` 为 10 键订单行（键同 `get_list` 的行，不含 `user_name`） | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`（含 `订单号格式错误`）<br>`1001：参数错误: order_id 或 order_code 必须`<br>`1002：获取失败`（不存在与不是本人不区分） | `LegacyOrderApiService::getDetail`（调 `OrderService::legacyFindOwn`） | D81，D82，D83，D99 |
| `check_status` | 是 | `order_code`（字符串，必填，长度不超过 30） | `1：获取成功`；`info` 对象 8 键：`order_code`、`order_price`、`order_points`、`order_status`、`order_status_text`（`已支付` 或 `未支付`）、`order_pay_type`、`order_pay_time`、`order_time`；纯读库，不向网关查询 | `1401：未登录，请先登录`<br>`1001：参数错误: 订单号格式错误`（及其他校验文案）<br>`1001：参数错误: order_code 必须`<br>`1002：获取失败` | `LegacyOrderApiService::checkStatus`（调 `OrderService::legacyFindOwn`） | D81，D83 |

#### 发现
- 用券在订单事务内还有一层兜底：`CouponService::reserveForOrder()` 抛出的 `CouponPricingException` 带的是另一组码（`1002：优惠券不属于当前用户`、`1003：优惠券已使用`、`1004：优惠券已被其他订单占用`），经 `create` 的 `catch` 原样输出；正常路径下 `priceRechargeOrder()` 已先拦截，这三条只在并发竞态下出现。其中 `1004` 与「优惠券尚未开始」同码异文案，设计文档 D80 的码表（`1010`/`1011`/`1003`/`1004`/`1005`/`1012`-`1015`）没有写这三条。
- `create` 的 `1002：最小充值金额不能低于<下限>元` 有两处来源：入口处按配置下限先判，以及 `ApiException(ValidationFailed)` 回落时同文案；`1002：保存失败!` 是其余 `ApiException` 的统一出口。
- `price` 不是必填：缺省按 0 处理，规则只要求大于等于 0；最低充值额为 0（未配置）时 0 元订单是否被拒绝取决于 `placeOrder()` 后续逻辑，本片段未单独核实该分支。

### `payment`（LegacyPaymentApiService）

v10 对应 `application/api/controller/Payment.php`。`notify` 覆盖 `handle()` 直达：**不经总网关、不要求登录、输出全是纯文本**；其余动作先过 `PublicApi::check_config()` 总网关（`closed`／`域名未授权` 纯文本，未知动作 `404：未找到该动作`）。`get_config`／`get_groups` 不要登录；`gopay`／`use_card`／`buy_popedom`／`upgrade`／`get_cards` 要登录，未登录 `1401：未登录，请先登录`。校验失败统一 `1001：参数错误: <校验文案>`，自定义文案：`订单号不能为空`、`订单ID不能为空`、`支付方式不能为空`、`卡号不能为空`、`卡密码不能为空`、`模型ID不能为空`、`模型ID只能为1(视频)或2(文章)`、`资源ID不能为空`、`操作类型不能为空`、`操作类型只能为1(阅读)、4(播放)或5(下载)`、`用户组ID不能为空`、`用户组ID必须大于等于3`、`时长周期不能为空`、`时长周期只能为day、week、month或year`，其余规则按 ThinkPHP 5 中文模板。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体 | 无 | `AbstractLegacyApiService::emptyIndex` | 无（v11 补的空 index，v10 无此动作） |
| `get_config` | 否（带有效凭证时回填会员信息） | 无 | `1：获取成功`；`info` 对象 6 键：`min`（浮点，最低充值额）、`scale`（int，兑换比例）、`methods`（数组，按渠道键升序，每项 `key`/`name`/`enabled`，`codepay`／`zhapay`／`jeepay` 另附 `paytypes`（每项 `value`/`label`/`label_en`/`label_key`，`label_key` 见 `api-trade.md` ），不含密钥）、`card_config`（读 `pay.card_url`：非空为 `{enabled:1, card_url:<值>}`，空为 `{enabled:0, card_url:""}`；照 v10 `Payment.php:167-170`）、`is_login`（int，0／1）、`user_points`（int，未登录为 0） | 无 | `LegacyPaymentApiService::getConfig` | D86 |
| `gopay` | 是 | `order_code`（字符串，必填，长度不超过 30）<br>`order_id`（整数，必填，范围 1 到 9223372036854775807）<br>`payment`（字符串，必填，长度不超过 30，转小写）<br>`paytype`（字符串，可选，默认空；子渠道，不校验白名单）<br>请求头 `X-Requested-With: XMLHttpRequest`（无 POST 方法限制） | `1：支付发起成功`；`info` 对象：`payment`、`order_code`、`order_price`（两位小数字符串）、`payment_data`（微信为 `type=qrcode` 加 `code_url`／`total_fee`／`out_trade_no`，其余通道为 `type=html` 加 `html`，内容是跳转脚本） | `1401：未登录，请先登录`<br>`1001：参数错误`（CSRF 不通过）<br>`1001：参数错误: <校验文案>`<br>`1001：参数错误: order_code, order_id, payment 必须`<br>`1002：该支付方式未开启或不存在`<br>`1003：订单不存在`<br>`1004：该订单已支付完成`<br>`1006：获取微信支付二维码失败`（`payment=weixin`）<br>`1006：支付发起失败`（其他通道） | `LegacyPaymentApiService::gopay`（调 `OrderService::startPayment`） | D86，D89 |
| `notify` | 否（不经总网关，不要求任何凭证） | `pay_type`（字符串，必填，来自回调 URL 查询串；取值 `alipay`／`weixin`／`codepay`／`epay`／`jeepay`／`zhapay`，大小写敏感）<br>网关回调原始报文：取 `php://input`，为空取 POST 表单，再为空取查询串（均剔除 `pay_type`） | 纯文本，内容为各驱动 `ackBody()` 的成功应答（各网关约定，字面量见源码各驱动类） | 无 code 信封，输出纯文本：<br>`pay_type is required`<br>`该支付选项未开启！`（通道未实现或必填项未配齐）<br>各通道验签或处理失败字样：微信为 `FAIL` 的 XML（`return_msg` 为 `签名失败`），`jeepay` 为 `sign verify failed`／`order not found`／`amount mismatch`／`fail`，`zhapay` 验签失败为 `fail`、其余失败（订单不存在、金额不符）为 `fail2`（照 v10，），其余通道为 `fail` | `LegacyPaymentApiService::notify`（调 `OrderService::handleNotify`） | D90，D91 |
| `use_card` | 是 | `card_no`（字符串，必填，长度不超过 16）<br>`card_pwd`（字符串，必填，长度不超过 64；v10 为 8， 放宽以便核销 v11 生成的 21-29 位口令） | `1：充值成功，增加积分【<N>】`（无 `info`，`<N>` 为到账积分） | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`<br>`1001：参数错误`（经 `htmlspecialchars(urldecode())` 后为空）<br>`1002：充值卡信息有误，请重试`（卡号口令不对或已使用）<br>`1020：请求过于频繁，请稍后再试`（仅当 `config.pay.card_redeem_rate_max` 大于 0 时可能出现）<br>`1004：更新充值卡状态失败，请重试` | `LegacyPaymentApiService::useCard`（调 `CardService::redeem`） | D87，D92 |
| `buy_popedom` | 是 | `mid`（整数，必填，枚举 1／2；只影响下载额度判断）<br>`id`（整数，必填，范围 1 到 9223372036854775807，内容 id）<br>`type`（整数，必填，枚举 1 阅读文章／4 播放视频／5 下载视频）<br>`sid`（整数，可选，默认 0，范围 0 到 9223372036854775807，集坐标）<br>`nid`（整数，可选，默认 0，范围 0 到 9223372036854775807，集内序号） | 已购买：`1：您已经购买过此条数据，无需再次支付`（无 `info`）；下载额度兑换：`1：已使用下载额度`（无 `info`）；积分购买：`1：保存成功!`，顶层 `ulog_id`（int）并重复在 `info.ulog_id` | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`<br>`1002：获取失败`（内容不存在或无定价）<br>`1001：参数错误`（按集计价时 `sid`／`nid` 不指向真实集）<br>`1005：积分不足，需要<价格>积分，您还剩<余额>积分`（带 `info`：`need_points`、`current_points`）<br>`1005：积分不足，请充值后再试`（含要价为 0 与并发抢光）<br>`1005：下载额度不足`<br>`1006：操作失败，请重试` | `LegacyPaymentApiService::buyPopedom`（调 `ContentUnlockService::unlock`） | D94，D95，D96，D97 |
| `upgrade` | 是 | `group_id`（整数，必填，范围 3 到 9223372036854775807）<br>`long`（字符串，必填，枚举 `day`／`week`／`month`／`year`） | `1：升级会员组成功`（无 `info`）；每次请求都是一次独立购买，无幂等键 | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>`<br>`1003：获取会员组信息失败`<br>`1004：会员组已经关闭，无法升级`<br>`1005：积分不够，无法升级`<br>`1009：升级会员组失败` | `LegacyPaymentApiService::upgrade`（调 `GroupUpgradeService::upgrade`） | D93，D98，D100 |
| `get_groups` | 否 | 无 | `1：获取成功`；`info` 为数组，每项 7 键：`group_id`、`group_name`、`group_status`、`group_points_day`、`group_points_week`、`group_points_month`、`group_points_year`（四档原价）；只含 id 不小于 3 且启用的会员组 | 无 | `LegacyPaymentApiService::getGroups`（调 `GroupUpgradeService::legacyPurchasableGroups`） | 无 |
| `get_cards` | 是 | `page`（整数，可选，默认 1，范围 1 到 9223372036854775807）<br>`limit`（整数，可选，默认 20，范围 1 到 100） | `1：获取成功`；`info` 为 v10 `listData()` 整个返回值（含嵌套 `code`=1、`msg`=`数据列表`）：`page`、`pagecount`、`limit`、`total`、`list`（数组，每项 `card_id`/`card_no`/`card_pwd`（口令明文，库里加密存储，；没有密文的旧卡为空串）/`card_money`/`card_points`/`card_use_status`/`card_sale_status`/`user_id`/`card_add_time`/`card_use_time`，另嵌 `user` 对象 7 键：`user_id`/`user_name`/`user_nick_name`/`user_email`/`user_phone`/`user_points`/`user_portrait`） | `1401：未登录，请先登录`<br>`1001：参数错误: <校验文案>` | `LegacyPaymentApiService::getCards`（调 `CardService::legacyListOwn`） | D87 |

#### 发现
- `LegacyPaymentApiService` 类文档里 `gopay` 的顺序写成「通道已配齐（`1002`）」，与代码不一致：代码用 `PayChannelCatalog::isOpenForPayment()`，只看该通道 `<通道>_app_id` 是否非空且驱动已实现；「必填项配齐」（`isReady()`）是 `notify` 的判定，设计文档 §18.2 与代码内注释已是「只看 appid」口径。
- 类文档 D97 保留了作废的历史说明（「`sid`/`nid` 只校验不入记录，本批不改代码」）；代码现状是  之后 `sid`／`nid` 传给 `ContentUnlockService`、按集计价各买各的，不指向真实集返回 `1001：参数错误`，类文档标题已注明作废，片段按代码写。
- `use_card` 的 `1020` 文案是 `请求过于频繁，请稍后再试`，与 `coupon`／`seckill`／`order` 经 `LegacyApiRateLimiter` 输出的 `请求过于频繁，请在 <窗口> 秒后再试` 不同；v10 对应文案读不到，按代码逐字写出。
- `notify` 的成功应答字样由各驱动 `ackBody()` 决定，本片段读的是 `LegacyPaymentApiService`，各驱动的具体字面量标为「见源码」；`notify` 限频（`pay_notify`）超限时输出的是通道失败字样（经 `failureBody()`），出厂默认不限。
- `get_config` 带有效凭证与否都能成功，`is_login`／`user_points` 随之变化；设计文档 §18.2 同此口径，无分歧。

## (c) 类主题 AJAX 助手

v10 主题页面自己的 AJAX 助手，只继承 `application/api/controller/Base.php`，不挂 `PublicApi` trait：**不过** `publicapi_*` 总网关（`publicapi_status` 关闭时照常工作）。会员只认 v10 凭证（JWT 或 Cookie 三件套）。未知动作 `404：未找到该动作`；`recommend`、`analytics` 在 v10 没有 `index` 方法，缺动作同样 404，不补空 `index`。

### `ulog`（LegacyUlogApiService）

对应 v10 `application/api/controller/Ulog.php` 与 `application/common/model/Ulog.php::continueWatchData()`。进度存 `user_record`（`mid=1`、`type=4`，与原生 `/api/user/records` 同一类行），`point` 即 `position`，时间取 `created_at`。游客 `1401：未登录，请先登录`；参数错 `1001：参数错误`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体（v10 空方法） | 无 | `LegacyUlogApiService::dispatch` | 无 |
| `progress` | 是 | POST：`vod_id`（必填）、`sid`、`nid`、`point`、`duration` | `{"code":1,"msg":"保存成功!","info":{"vod_id","sid","nid","point","duration"}}`；`point`、`duration` 负数归 0，`duration` 大于 0 时 `point` 不超过它；同一影片同一集只记一条，换线路时改写该行的 `sid`；`duration` 传 0 不覆盖已记的总时长 | `1001`（非 POST、`vod_id` 小于 1）<br>`1401` | `LegacyUlogApiService::progress` | `sid`、`nid` 负数归 0（v11 列无符号） |
| `get_progress` | 是 | `vod_id`（必填）、`nid`（可选，只看该集） | `{"code":1,"msg":"获取成功","info":{"vod_id","sid","nid","point","duration","time"}}`，取最近一条；没有记录时 `info` 为 `null` | `1001`<br>`1401` | `LegacyUlogApiService::getProgress` | 无 |
| `merge` | 是 | POST：`list`（JSON 串或数组，每项 `vod_id`、`sid`、`nid`、`point`、`duration`） | `{"code":1,"msg":"保存成功!","info":{"total","success"}}`；只处理前 50 条，仅本地进度更靠后时覆盖，库里没有的新增，`vod_id` 不合法或不是数组的项跳过 | `1001`（非 POST、`list` 为空或解析失败）<br>`1401` | `LegacyUlogApiService::merge` | 无 |
| `continue_list` | 是 | `page`（小于 1 按 1）、`limit`（默认 12，小于 1 按 12，上限 30）、`hide_finished`（1 时去掉进度 ≥ 95% 的） | v10 `listData` 方言 `{"code":1,"msg":"数据列表","page","pagecount","limit","total","list":[...]}`，每行 `ulog_id`、`vod_id`、`vod_name`、`vod_pic`、`vod_remarks`、`type`（`{type_id,type_name,link}`，分类不存在为 `[]`）、`sid`、`nid`、`point`、`duration`、`percent`、`finished`、`episode_name`、`link_play`（`sid`、`nid` 都大于 0 时为播放页，否则详情页）、`link_detail`、`time`；影片已删除或在回收站的行不输出（`total` 照 v10 不扣除） | `1401` | `LegacyUlogApiService::continueList` | 无 |
| `delete_progress` | 是 | POST：`vod_id`（必填）、`nid`（可选，只删该集） | `{"code":1,"msg":"删除成功","info":{"deleted":N}}`；只删当前会员自己的记录 | `1001`<br>`1401` | `LegacyUlogApiService::deleteProgress` | 无 |
| `report_fail` | 否 | POST：`vod_id`（必填）、`sid`、`nid`、`switched`；`play_from`、`vod_name` 收下不用 | `{"code":1,"msg":"保存成功!"}`；记一次失败，`switched=1` 另记一次切换；限流命中时 `{"code":1,"msg":"保存成功!","info":{"throttled":1}}` | `1001`（非 POST、`vod_id` 小于 1、线路或集数不存在） | `LegacyUlogApiService::reportFail`（`PlayFailReportService::reportLegacy`） | v10 用 Cookie 节流 30 秒、不校验线路；v11 与原生上报共用服务端限流（同 IP 60 秒 30 次、同 IP 同线路同集 300 秒 1 次）与线路存在性校验（类别 2）；`play_from`、`vod_name` 两列取自影片本身 |

### `recommend`（LegacyRecommendApiService）

对应 v10 `application/api/controller/Recommend.php`。推荐本身是 `RecommendService::list()`（v10 `Recommend::list()` 的移植：画像偏好分类 × 质量分 Top-N，降级全站热门）。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `list` | 否 | `limit`（默认 12，小于 1 按 12，上限 30）<br>`user_id`（只用于拒绝） | `{"code":1,"msg":"获取成功","info":[{"vod_id","vod_name","vod_pic","vod_score","vod_year","vod_area","vod_remarks","type_id"}]}` | `1429：请求过于频繁，请在 N 秒后再试`（同 IP 60 秒 30 次）<br>`1403：您没有权限访问此页面`（登录会员带了别人的 `user_id`） | `LegacyRecommendApiService::list` | IDOR 判断在限流之前，被拒请求不消耗配额；`vod_year` 为 0 时输出空串 |

### `analytics`（LegacyAnalyticsApiService）

对应 v10 `application/api/controller/Analytics.php`。写入走 v11 唯一的埋点路径 `AnalyticsIngestService` → 缓冲 → `stat_session`／`stat_pv`／`stat_event`（v10 `analytics_*` 明细表只保留历史数据）。v10 `session_key` 换算成 v11 会话 id `md5('v10:' . session_key)`，同一 key 恒挂同一会话。参数优先取请求参数，没有时把请求体当 JSON 解析。失败信封 `{"code":0,"msg":"..."}`；写入超频（`analytics.rate_limit_ip`／`rate_limit_visitor`）为 `0：rate limit exceeded`。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `session` | 否 | `session_key`（必填，最长 64）、`channel`（记作首次来源） | `{"code":1,"msg":"ok","data":{"session_id":0}}` | `0：session_key required`<br>`0：rate limit exceeded` | `LegacyAnalyticsApiService::session`（`AnalyticsIngestService::touchLegacySession`） | `session_id` 恒为 0（写入走缓冲，类别 1）；v10 其余会话字段（设备、系统、时长等）由 v11 自行从 UA 与 PV 推算，不收客户端值 |
| `pageview` | 否 | `path`（必填，只允许字母数字与 `/_-.?&=%:+`）、`session_key`、`mid`、`rid`、`referer_host` | `{"code":1,"msg":"ok","data":{"pageview_id":0}}`；`path` 记作路由（截到 255），`mid`+`rid` 记作 `vod:12` 形态的内容标识 | `0：path required`<br>`0：path invalid`<br>`0：rate limit exceeded` | `LegacyAnalyticsApiService::pageview`（`AnalyticsIngestService::recordPv`） | `pageview_id` 恒为 0（类别 1） |
| `event` | 否 | `event_code`（必填，`[a-z0-9_:-.]{1,48}`）、`session_key`、`props`（对象） | `{"code":1,"msg":"ok","data":{"event_id":0}}`；`props` 只保留 `analytics.event_prop_keys` 里的键，超过 2048 字节记 `{}` | `0：event_code required`<br>`0：event_code invalid`（格式不合法，或不在 `analytics.events` 白名单）<br>`0：rate limit exceeded` | `LegacyAnalyticsApiService::event`（`AnalyticsIngestService::recordLegacyEvent`） | `event_id` 恒为 0；事件名只收白名单；`page_leave` 不回填停留时长（v11 无此列）（均为类别 1） |
| `aggregate` | 否 | POST：`mode`（`day` 或其它按 `hour`）、`date`（`Y-m-d H:i[:s]`，缺省上一个整点） | `{"code":1,"msg":"hour aggregated","hour":"Y-m-d H:00:00"}`（重算该小时的 `stat_hour`） | `0：method not allowed`<br>`0：rate limit exceeded`（同 IP 60 秒 3 次、全站 60 秒 10 次，先于其余判断）<br>`0：day mode requires admin`<br>`0：invalid hour` | `LegacyAnalyticsApiService::aggregate`（`StatRollupService::rollupHour`） | `mode=day` 一律拒绝：v10 靠后台 Cookie 会话判管理员，v11 后台无 Cookie 会话，日汇总由 `stat:rollup` 定时任务完成（类别 1） |

### `index`（LegacyIndexApiService）

对应 v10 `application/api/controller/Index.php`，只有一个空方法。

| 动作 | 登录 | 请求参数 | 成功响应 | 失败（code：msg） | v11 实现 | 偏离 |
|---|---|---|---|---|---|---|
| `index` | 否 | 无 | 200 空响应体（v10 空方法）；裸 `api.php/index` 同此 | 无 | `LegacyIndexApiService::dispatch` | 无 |

## 偏离总表

本表汇总旧入口兼容层相对 v10 的全部偏离，按**当前状态**写：以设计文档（）偏离表的现行行文与当前代码为准，不照抄早期描述。许多偏离已被后续 issue（#3、#4、#6、#7、#9、#10、#11、#13、#14、#16、#40、#46、#95 等）和 P1、P2a、P2bc、PS、P3、P4 各包改回 v10，状态列写「已改回 v10」；仍存在差异的写「保留」。

列说明：

- 类别：`1 架构强制`（v11 无状态、无 session、表里没有该列、配置布局不同等）、`2 安全`、`3 v10 明显 bug`、`兼容`（行为差异不属于前三类，或已改回后无残余的原偏离）。设计文档只给了 D57 起的类别；D1 至 D56 多数没有明示归类，按理由文字推断的类别带「＊」。
- 状态：`已改回 v10` 或 `保留`，括号里写明残留部分。
- **作者 2026-10-08 裁定**（本表各行「作者 2026-10-08 裁定」的出处）：「所有『待作者裁定』项，一律按照 v10 的业务逻辑写。」以下 4 项例外，保留 v11 的安全防护（照 v10 会重新打开漏洞）：

  | 编号 | 事项 | v10 的行为 | 保留的 v11 行为 |
  |---|---|---|---|
  | D35 | 留言板、评论、弹幕 `submit` 的登录识别 | 只信任裸 `user_id` Cookie，改 Cookie 就能冒充任意会员 | 统一走 `LegacyUserAuthResolver`（`user_check` 签名、JWT） |
  | 支付 P1 | `notify` 回调验签通道 | 任何一个通道的合法回调都能给别的通道的订单入账 | 订单 `pay_type` 必须等于回调 URL 的驱动 |
  | `weixin.token` | 出厂值 | `'qweqwe'`（弱口令） | 出厂空串 |
  | `play.prestrain`、`play.buffer` | 出厂值 | 嵌入 `//union.maccms.la/...` 第三方页面 | 出厂空串 |

  安全类里原先标注为「逻辑已与 v10 一致、写口留待作者裁决」的行（D57、D73、D93）按此定为「已改回 v10」，不采用原先建议的收紧做法。
- 编号：设计文档的 D 编号全集是 D1 至 D106 共 106 个。**D26、D31 未使用**（设计文档 §16.3 末注）；D33 曾预留给 Link 的 `orderby` 白名单，核对后确认照抄 v10，编号保留未用。**D101 至 D105 在设计文档里被用了两次**（§18.3 的  条目与 §19.1 的  条目各一套，含义不同），本表分别列出，编号后加章节标注区分。D44 至 D56 在设计文档里行首带括注，写法不同但都是偏离表行。
- 重复出现的编号（D37、D44、D46、D48、D52、D54、D58 等在后续小节被沿用或补充）只在本表出现一次，合并其全部说明。

### 一、设计文档偏离表 D1 至 D106

| 编号 | 类别 | 事项 | 状态 | 依据 |
|---|---|---|---|---|
| D1 | 兼容 | 顶踩、评分、详情密码校验的内容可见性：v11 曾要求审核通过，v10 只排除回收站 | 已改回 v10（P1） | §16.3 D1；P1 计划；`ContentVoteService::isVisible()` 只看回收站，`PasswordUnlockService::verify()` 去掉审核状态 |
| D2 | 1 架构强制＊ | 点击、顶踩、评分写入走缓冲异步落库，回显 = 落库快照 + 本次实际生效增量 | 保留 | §16.3 D2；v11 计数统一异步批量写 |
| D3 | 3 v10 明显 bug＊ | `num`、`start` 为负时返回空列表（v10 拼出非法 SQL 报 500）；`num=0` 仍照抄 TP5 的 `LIMIT <start>` | 保留 | §16.3 D3；`AbstractLegacyApiService::tp5Limited()` |
| D4 | 1 架构强制 | `verify_pwd` 的重复验证与 5 秒间隔：v10 的 session 换成服务端键 | 已改回 v10（PS），v10 session 换服务端键的介质差异保留 | §16.3 D4；P2a-PS 计划第 4 项；`PasswordUnlockService::assertMinInterval()`；原 5 分钟 10 次改为可选 `security.password_attempt_limit`（默认关） |
| D5 | 1 架构强制 | 顶踩、评分 30 秒窗口：v10 的 Cookie 换成 Valkey 窗口键；5 分钟 20 次限流改为可选 `vote.rate_limit`（默认关） | 已改回 v10（P1），窗口存储介质保留 | §16.3 D5；P1 计划验收 3、4；重复提交回 `1002 您已参与过了！` |
| D6 | 3 v10 明显 bug | `update_score` 接受任意正整数；上限取列宽 16777215（超出 422，v10 写库会报错），`score` 列钳到 99.9；`vote.unique_voter` 打开后仍限 1 至 10 | 已改回 v10（PS），上限与钳制保留 | §16.3 D6；`ScoreRequestValidate` 为 `between:1,16777215` |
| D7 | 1 架构强制 | `mac_url_img` 的站内相对路径前缀 `/`（v10 `MAC_PATH`） | `upload.mode=remote`/`remoteurl` 已改回 v10，外链代理 `img_key` 已改回，`mac:` 按 `upload.protocol` 替换已改回 | §16.3 D7 |
| D8 | 1 架构强制＊ | `mac_url_type` 的 `show` 形态落到 v11 页面型 `type` | 保留 | §16.3 D8；v11 分类页与筛选列表页是同一个页面型 |
| D9 | 兼容 | 搜索匹配轮廓：旧入口 index、suggest 使用固定 v10 匹配轮廓；关键词按 `max_length` 截断，LIKE 转义 | 已改回 v10（P3） | §16.3 D9；P3 计划；Meili 路径不变，差异仅限可配置的 MySQL 降级 |
| D10 | 兼容 | 旧入口 `search/index`、`search/suggest` 仅缓存未命中计入共享 IP 配额，成功响应缓存 300 秒，缓存键不含 IP | 已改回 v10（P3） | §16.3 D10；Valkey 故障按未命中处理，限流保持 fail-closed |
| D11 | 兼容 | `pagecount` 输出整数（v10 `ceil()` 返回 float，JSON 为 `1.0`） | 保留 | §16.3 D11；代码一律 `(int) ceil(...)`；与 D76、D84 的「无偏离」说法矛盾，见发现 |
| D12 | 兼容 | 站点关闭（维护模式）时旧入口 `api.php/...` 的行为 | 已改回 v10 | §16.3 D12；`MaintenanceMode` 加 `LegacyApiRoute::claims()`；原生 `/api/*` 仍 503 |
| D13 | 兼容 | `Type` 四个动作从同一次查询加工，不复刻 v10 逐父分类的 N+1 | 保留 | §16.3 D13；输出形状不变 |
| D14 | 1 架构强制 | 线路顺序与 `player_info.sort`、`server_info.sort` 输出方向 | 已改回 v10，`sort` 绝对值与 v10 原值不同保留 | §16.3 D14；`PlayerSourceOrder`，原生详情与旧入口共用；迁移时降序基准未保留 |
| D15 | 1 架构强制＊ | Actor、Role、Topic、Website 在 v11 回收站里的记录一律视同已删除 | 保留 | §16.3 D15；v10 这四张表没有回收站 |
| D16 | 兼容 | 文章、漫画阅读的「已购买」判断（带页码或章节坐标） | 已改回 v10，坐标不指向真实页或话时拒绝购买（非法输入收紧）保留 | §16.3 D16；`ContentUnlockService::isUnlocked()` 带坐标 |
| D17 | 1 架构强制＊ | `get_chapter` 的 `images` 优先取 `manga_chapter.pages`，为空才按 v10 口径把地址按逗号切分 | 保留 | §16.3 D17；v11 章节图片清单存在 `pages` 列 |
| D18 | 兼容＊ | `extra_var` 按 LF 分行（v10 删 LF、把 CR 当分隔），键与值不 trim，不含 `$$$` 的行丢弃 | 保留 | §16.3 D18；v11 `multiline_string` 经 `FormatCharGuard` 拒绝 CR，照抄会解析不出任何键 |
| D19 | 1 架构强制＊ | `get_ads_files` 扫描模板包 `asset/<生效广告目录>/*.js`，`path` 为包内相对路径，`url` 为对象存储地址 | 已改回 v10，`path`、`url` 形态保留 | §16.3 D19；站点优先于全局；后台写入仍固定 `asset/ads` |
| D20 | 1 架构强制＊ | 模板目录按 `SitePresentationResolver::pcTemplate()` 回落（域名命中站点的模板目录，其次全局，其次 `default`） | 保留 | §16.3 D20；对应 v10 `site_tpl_dir`、`template_dir` 回落链 |
| D21 | 1 架构强制 | `get_tpl_config` 读模板包根 `config.json`（内建包读镜像，动态包经 `DynamicTemplatePackCache`，对象存储不可达视同文件不存在） | 保留 | §16.3 D21；TPL-1 存储模型 |
| D22 | 兼容＊ | `get_config.site_banner` 取 v11 字符串数组（v10 是换行分隔的单串） | 保留 | §16.3 D22 |
| D23 | 1 架构强制 | Website 排序白名单：v10 全部可排序列均在白名单内，只有 `website_tag`、`website_class` 在 v11 是关联表 | 保留（PS 核对，不影响升级） | §16.3 D23；P2a-PS 计划第 11 项 |
| D24 | 兼容 | `Manga`、`Config` 缺动作名或未知动作回 `{"code":404,"msg":"未找到该动作"}`（v10 是「方法不存在」错误页） | 保留 | §16.3 D24；代码里全部 27 个控制器的未知动作都如此（网关通过之后），范围比该行所写更广，见发现 |
| D25 | 兼容＊ | `Vod` 的 `get_play_info`、`get_down_info`、`verify_pwd` 与 `Art`、`Manga`、`Live` 详情不做 `mac_content_lang_overlay` 多语言覆盖 | 保留 | §16.3 D25；兼容层固定输出默认语言 |
| D26 | 兼容（未使用） | 无此偏离，编号未使用 | 未使用 | §16.3 末注「编号 D26/D31 未使用」 |
| D27 | 兼容 | 排序在 v10 主排序之后追加 `id` 兜底（`Manga::get_list` 与主排序同向，`Live::get_list` 不追加） | 保留 | §16.3 D27；保证分页稳定 |
| D28 | 兼容 | 直播点击日、周、月计数不再按 `hits_at` 滚动归零，四列无条件累加 | 已改回 v10（PS） | §16.3 D28；`LiveHitsFlusher`（`ContentHitsFlusher` 的滚动参数为假）；原生 `POST /api/lives/{id}/hit` 共用 |
| D29 | 1 架构强制 | 顶踩累加（`up`、`down`、`score_num`、`score_all`），不做一人一票，不写 `user_record`；同身份同内容同动作 30 秒窗口 | 已改回 v10（P1），窗口存储介质保留 | §16.3 D29；`ContentVoteService::digg()`、`score()`；一身份一票改为可选 `vote.unique_voter`（默认关） |
| D30 | 1 架构强制＊ | 不复刻 v10 结果缓存（`get_latest_by_type` 按天缓存、`infoData()` 详情缓存） | 保留 | §16.3 D30；兼容层每次直接读库 |
| D31 | 兼容（未使用） | 无此偏离，编号未使用 | 未使用 | §16.3 末注「编号 D26/D31 未使用」 |
| D32 | 兼容 | 旧入口搜索成功结果使用 `legacy-search` 域 300 秒缓存，命中回写原始 `info.wd` 且跳过限流 | 已改回 v10（P3），`cache_minutes=5` 保留，`vod_search` 增量维护未实现 | §16.3 D32；P3 计划 |
| D33 | 兼容（未使用） | 曾预留给 Link 的 `orderby` 白名单，核对 v10 后确认照抄，不登记为偏离 | 未使用（编号保留，后续编号不回收） | §17.8.1 D33 |
| D34 | 兼容 | `link` 表比 v10 多 `status` 列，`get_list` 默认只出 `status=1`，不暴露成筛选参数 | 保留 | §17.8.1 D34；与 v11 原生 `LinkService::publicList()` 口径一致 |
| D35 | 2 安全 | Gbook `submit` 不信任裸 `user_id` Cookie（v10 可伪造冒充任意会员），统一走 `LegacyUserAuthResolver` | 保留（作者 2026-10-08 裁定：安全例外） | §17.1 D35；Comment 的 `submit` 同口径 |
| D36 | 1 架构强制，另含 3 | Gbook `submit` 冷却窗口与 `report` 24 小时去重放 Valkey；`report` 对不存在的 id 回 1001（v10 写不存在的列必然报错） | 已改回 v10（P2a），`report` 对不存在 id 回 1001 保留 | §17.1 D36；`SocialRateLimiter::acquireWindow()`；旧入口 `submit` 窗口固定 30 秒；按 IP 举报限频改为可选 `gbook.report_max`（默认 0） |
| D37 | 兼容＊ | 头像照 v10 `mac_get_user_portrait`：有头像原样输出，无头像、游客、会员不存在输出 `/static_new/images/touxiang.png`（与 v10 同名文件逐字节相同）。类 1 架构强制：不探测本地 `upload/user/<id%10>/<id>.jpg`，以 `user.portrait` 为准 | 已改回 v10（作者 2026-10-08 裁定，） | §17.1 D37、§17.6.1；`LegacyUserPortrait`；评论、`following`、`fans`、`profile`、`feed`、`user_dynamics`、`share history`、会员 `login`/`get_info`/`get_detail` 与登录 Cookie |
| D38 | 兼容 | 评论、留言写入转义（`htmlentities` 加 `mac_filter_xss`）与读出还原，旧入口 `get_list` 做 `[em:N]` 表情替换 | 已改回 v10（PS） | §17.1 D38；`GbookText`；原生接口不做表情替换 |
| D39 | 兼容 | `comment/digg` 30 秒内重复提交回 `1002 您已参与过了！` | 已改回 v10（P1） | §17.1 D39；窗口由 `ContentVoteService` 提供 |
| D40 | 兼容 | `CommentDisabled`、`CommentVoteWindowClosed`、`CommentParentInvalid` 三个 v11 专属异常在 v10 无对应错误码，分配新码（`submit` 1007、1008，`digg` 1003、1004） | 保留 | §17.1 D40 |
| D41 | 兼容 | v10 `digg()` 的 30 秒去重由 Service 窗口承担，兼容层不叠 Cookie | 已改回 v10（P1） | §17.1 D41；见 D29、D39 |
| D42 | 兼容 | `digg` 目标评论不存在时不报错，回显 `{up:0,down:0}`，不写计数，仍占用窗口 | 已改回 v10（P1） | §17.1 D42；原生 `POST /api/comments/{id}/vote` 不存在时 204 |
| D43 | 1 架构强制 | 评论 `report` 对不存在或未审核的评论空操作仍返回成功；按 (身份, 评论 id) 86400 秒去重 | 已改回 v10（P2a） | §17.1 D43；`CommentService::report()`；按 IP 限频改为可选 `comment.report_max`（默认 0） |
| D44 | 兼容 | v10 `_preSendCheck()` 的 IP 黑名单单点判定（弹幕、聊天室 1005，评论 1008）不复刻 | 保留（已裁定，：由全局 `IpAccessGuard` 承担，v10 单点码因全局行为抢先而不可达） | §17.4.1 D44、§17.5.1； 计划；旧入口由 `LegacyEntryIpGuard` 覆盖 |
| D45 | 兼容 | 弹幕、聊天室新增 `config.<域>.status`、`login` 可关闭开关（v10 无总开关，恒要求登录） | 保留（出厂值与 v10 恒定行为逐值一致，只有管理员改动才出现 v10 没有的分支） | §17.4.1 D45；各动作的功能关闭码见各控制器表 |
| D46 | 1 架构强制 | 弹幕、聊天室 `report`：要求登录，`(用户, id)` 24 小时去重，重复举报旧入口回 `{code:1,msg:您已举报过该弹幕}` 或 `您已举报过该消息` | 已改回 v10（P2b），原「同 IP 窗口限流」降为可选 `report_max`（出厂 0 关闭） | §17.4.1 D46、§17.5.1；P2bc 计划；`DanmakuService::report()`、`ChatroomService::report()` |
| D47 | 3 v10 明显 bug＊ | 弹幕 `get_list` 的 limit 语义：缺省 1000，显式取 `min(limit,2000)`，`limit=0` 返回全集，`dplayer` GET 恒 1000；负数按 1（v10 拼出非法 SQL） | 已改回 v10（P2b），负数按 1 保留 | §17.4.1 D47；`DanmakuService::listLegacy()` |
| D48 | 兼容 | `report` 对「不存在」1002 与「已处理」1003 给出不同文案 | 已改回 v10（P2b） | §17.4.1 D48、§17.5.1；原生端点两种情形仍同为 404 |
| D49 | 2 安全＊ | 弹幕 `color` 白名单校验，不合法值（含未传）静默回落 `#FFFFFF` | 已改回 v10（已照 v10 补回） | §17.4.1 D49；`DanmakuService::send()` 的 `normalizeColor()`，原生与旧入口共用 |
| D50 | 兼容 | 聊天室 `report` 登录门禁在兼容层复刻（当时 `ChatroomService::report()` 不判登录） | 已改回 v10（P2b 之后 `ChatroomService::report()` 自带登录要求，兼容层门禁与之冗余，原前提已不成立） | §17.5.1 D50；P2bc 计划；见发现 |
| D51 | 兼容 | 聊天室 `get_list` 每行带 `user_portrait`（同 D37 口径，一次批量查询） | 已改回 v10（作者 2026-10-08 裁定，） | §17.5.1 D51；`LegacyChatroomApiService::getList`、`LegacyUserPortrait::forUserIds()` |
| D52 | 兼容 | `follow`、`unfollow` 各自 3 秒窗口限流（v10 `_rateCheck`） | 已改回 v10（19L-5 补回），`follow_uid` 校验先于限流的次要顺序差异保留 | §17.6.1 D52；`FollowService` 内 `SocialRateLimiter`，`follow.timespan` 默认 3；原生端点共用，`openapi.yaml` 已补 429 |
| D53 | 兼容 | `following`、`fans` 对不存在的 uid 给空列表（v10 行为） | 已改回 v10（兼容层把 Service 的 NotFound 翻译成空列表；原生端点仍 404） | §17.6.1 D53 |
| D54 | 兼容 | Share：3 秒窗口与成功即触发 `share_vod` 任务进度；附 #1 校验与限流的顺序差异；附 #2 内容存在性窄表照 v10；附 #3 补写 dynamic 流 | 已改回 v10（P2b、P2c），附 #1 顺序差异保留，附 #2 照 v10，附 #3 已补齐 | §17.7.1 D54 及三条附注；`config.share.timespan` 出厂 3；`ShareService::store()` 原生共用 |
| D55 | 兼容 | Dynamics 读取不做 `isVisible()` 二次校验，类型白名单只含 `fav`、`comment`、`reply`、`follow`、`share` | 保留（照 v10，与原生 `FeedService` 并存） | §17.9.1 D55 |
| D56 | 1 架构强制 | `following`、`fans` 每行不含 v10 代理键 `follow_id` | 保留 | §17.6.1 D56；v11 `user_follow` 以 (user_id, follow_uid) 为主键 |
| D57 | 2 安全 | `report_progress` 按 v10 实现：客户端可自行上报进度、领取任务积分（v11 原生刻意不提供） | 已改回 v10（作者 2026-10-08 裁定，保留该写口） | §18.3 D57、§18.4；`TaskProgressService::reportByClient()` |
| D58 | 兼容 | 新手任务读时检测五种 action | 已改回 v10（无偏离，仅兼容层调用） | §18.3 D58；`TaskService::syncNewbieCompletion()` |
| D59 | 兼容 | `daily_sign` 签到积分取每日签到任务奖励，并联动任务进度 | 已改回 v10 | §18.3 D59；`SignInService::checkin()`，原生共用 |
| D60 | 兼容 | 里程碑领取先判连续天数再判已领 | 已改回 v10 | §18.3 D60；`SignInService::claimMilestone()`，原生共用 |
| D61 | 1 架构强制 | Coupon 登录门禁单层（v10 另有回查用户存在的 `1002`） | 保留 | §18.3 D61；两次查询之间用户被删的竞态下才有差别 |
| D62 | 1 架构强制 | v11 `coupon.total=0` 表示不限量、`per_user` 可大于 1 | 保留 | §18.3 D62；v10 迁移数据里没有这两种行 |
| D63 | 1 架构强制 | `coupon_target` 输出 MySQL JSON 规范化文本 | 保留 | §18.3 D63；`coupon_target_arr` 解码结果一致 |
| D64 | 1 架构强制 | `receive` 限流后端由 Redis 换成 `LegacyApiRateLimiter`（Valkey，会员桶加 IP 桶各 10 次每 60 秒，fail-closed） | 保留 | §18.3 D64；v10 本来就有这条限流，只换存储 |
| D65 | 兼容 | 不可领的原因拆回 `1003`、`1004`、`1005`、`1007` | 已改回 v10 | §18.3 D65；`CouponService::unavailableReason()` |
| D66 | 1 架构强制 | Seckill 登录门禁单层 | 保留 | §18.3 D66；同 D61 |
| D67 | 1 架构强制 | `buy` 成功后不刷新 `group_id`、`group_name` Cookie | 保留 | §18.3 D67；v11 无会员组 Cookie |
| D68 | 1 架构强制 | v11 后台允许秒杀价 0（免费领取），`buy` 不拦 | 保留（增量） | §18.3 D68；v10 迁移数据没有价格 0 的活动 |
| D69 | 1 架构强制 | `buy` 限流后端换 `LegacyApiRateLimiter`（20 次每 60 秒） | 保留 | §18.3 D69 |
| D70 | 1 架构强制 | Seckill 时间字段取 v11 datetime 换算（`get_list` 20 条、`get_detail` 不过滤状态均同 v10） | 保留（仅换算差异） | §18.3 D70 |
| D71 | 1 架构强制 | `cash_min` 单位：v10 为元，v11 配置为积分，`create` 按 `cash_ratio` 换算，`get_config` 与 `1006` 文案换回元 | 保留（单位换算；迁移口径已由  改为两位小数，见发现） | §18.3 D71、§18.4 批次九须知；`CashService::applyByMoney()` |
| D72 | 兼容 | 提现只有开关、下限、余额三条规则 | 已改回 v10（本就一致） | §18.3 D72 |
| D73 | 2 安全 | `Cash::del` 本人任意状态记录物理删除，仅待审核的同时退回冻结积分 | 已改回 v10（作者 2026-10-08 裁定，不改为会员侧隐藏） | §18.3 D73、§18.4；`CashService::legacyDelete()` |
| D74 | 1 架构强制 | v11 状态多一个取值 2（已驳回），`status` 筛选参数仍只接受 0、1 | 保留 | §18.3 D74；v10 数据只有 0、1 |
| D75 | 1 架构强制 | Cash 登录门禁单层 | 保留 | §18.3 D75；同 D61 |
| D76 | 兼容 | Cash `pagecount` 输出整数 | 保留（设计文档写作「无偏离」，代码仍输出整数，与 D11 同一差异） | §18.3 D76；见发现 |
| D77 | 兼容 | `del` 退款走条件更新加账本方法 | 已改回 v10（非并发下结果相同，并发下只是不丢更新） | §18.3 D77；设计文档称它不算偏离 |
| D78 | 兼容 | 订单金额允许小数，支付驱动与回调金额全线按分处理 | 已改回 v10 | §18.3 D78；`YuanAmount`，六个驱动，原生共用 |
| D79 | 兼容 | 订单号格式 `PAY`、`UPG`、`SK` 加 `YmdHis` 加 6 位随机数 | 已改回 v10（PS） | §18.3 D79；`OrderCodeGenerator`；原生路由 `trade/orders/:code` 的 pattern 放宽；订单号可推导，读订单一律按 user_id 校验 |
| D80 | 兼容 | 用券：券只减现金、到账积分按原价计，下单预占，支付成功回调才核销，预占超半小时可被释放 | 已改回 v10 | §18.3 D80；`CouponPricingException`；折扣券 value 口径见 D99 |
| D81 | 1 架构强制 | `order_pay_type` 未支付输出空串，时间由 datetime 换算 | 保留 | §18.3 D81；v11 建单即写驱动名 |
| D82 | 2 安全（防泄露） | `order_remarks` 只在内容是带 `biz` 的订单快照时下发 | 保留 | §18.3 D82；网关原始报文不进这一列 |
| D83 | 1 架构强制 | Order 登录门禁单层 | 保留 | §18.3 D83；同 D61 |
| D84 | 兼容 | Order `pagecount` 输出整数 | 保留（同 D76 的矛盾） | §18.3 D84；见发现 |
| D85 | 1 架构强制 | `create` 限流后端换 `LegacyApiRateLimiter`（20 次每 60 秒） | 保留 | §18.3 D85；同 D64 |
| D86 | 1 架构强制 | `isPayChannelReady()` 的必填项落到 v11 扁平配置键（`PayChannelCatalog`，支付宝按 `alipay_mode` 分 openapi 与 mapi） | 保留 | §18.3 D86；v10 是嵌套键 |
| D87 | 1 架构强制 | 核销只比对 sha256； 起另存 AES-256-GCM 密文，`get_cards` 的 `card_pwd` 解密回显（没有密文的旧卡为空串）；`use_card` 的 `card_pwd` 上限 8 → 64（v11 口令 21-29 位，） | 保留 | §18.3 D87 |
| D88 | 兼容 | `card_config` 读 `pay.card_url`，非空即启用（v10 `pay.card.url` 由 `v10:migrate` 的 `legacy_config` 步骤迁入） | 已改回 v10（作者 2026-10-08 裁定，#522） | §18.3 D88；`LegacyPaymentApiService::getConfig()`、`LegacyConfigStep::assignCardUrl()` |
| D89 | 1 架构强制 | `gopay` 非微信通道 `payment_data.html` 为 `<script>location.href="<pay_url>";</script>` | 保留 | §18.3 D89；v11 驱动只产出 `pay_url` |
| D90 | 1 架构强制 | `notify` 回调原文取 `php://input`、POST 表单、查询串 | 保留 | §18.3 D90 |
| D91 | 2 安全 | 支付回调限频 `pay.notify_rate_max` 出厂 0（不限，等于 v10）；验签、状态校验保持 v11 驱动；金额校验只在报文带金额字段时比对（Zhapay 回调不带 `total_fee` 时不比对，照 v10，） | 已改回 v10（PS），验签部分保持 | §18.3 D91；P2a-PS 计划第 8 项 |
| D92 | 2 安全 | 卡密核销限频 `pay.card_redeem_rate_max` 出厂 0（不限，等于 v10） | 已改回 v10（PS） | §18.3 D92；站长可自行调大 |
| D93 | 2 安全 | `upgrade` 对要价 0 的付费组零积分授予 | 已改回 v10（作者 2026-10-08 裁定，不补 `<1` 拒绝） | §18.3 D93、§18.4；`GroupUpgradeService::upgrade()`，原生同步 |
| D94 | 兼容 | `buy_popedom` 无会员组积分豁免短路 | 已改回 v10 | §18.3 D94；`ContentUnlockService::unlock()` 删除豁免判断，原生同步 |
| D95 | 兼容 | 购买要价 0 的内容回 `1005 积分不足，请充值后再试` | 已改回 v10（照 v10 结果，无偏离） | §18.3 D95 |
| D96 | 1 架构强制（仅 Cookie 部分） | `buy` 成功后不刷新会员组 Cookie；`buy` 事件写 `user_access_log` | 保留（Cookie 部分），`buy` 埋点已改回 v10 | §18.3 D96；`UserAccessLogWriter` 异步缓冲写；设计文档仍称 v10 的 10 分钟节流与总开关待 #38 |
| D97 | 兼容 | 内容购买按集、页、话计价：`content_unlock` 加 `sid`、`nid` 与六列唯一键 | 已改回 v10 | §18.3 D97；迁移 `20261001010001`；坐标不指向真实集返回 `1001`（非法输入收紧）；原「按集计价迁移后收入变少」的说明已作废 |
| D98 | 1 架构强制 | 升级到期写 `user.vip_end_at` 并登记 `user_group_map` | 保留 | §18.3 D98；v10 是 `user_end_time`，同为顺延 N 天 |
| D99 | 1 架构强制 | 旧入口输出折扣券 `coupon_value` 按 `(1 - value) * 100`（0.90 输出 `10.00`） | 已改回 v10（PS），v11 后台与计价仍用 0 到 1 比例 | §18.3 D99；`LegacyCouponApiService::legacyValue()`；v10 折扣券不随迁移 |
| D100 | 1 架构强制 | 会员组促销价窗口：促销价大于 0 且开始、结束时间都已设置才生效 | 已改回 v10（判定照 v10，v11 后台只设一端的开放式促销能力随之关闭） | §18.3 D100；`resolvePrice()`、`priceDetail()`，原生共用 |
| D101（§18.3） | 兼容（判据 4：非法输入收紧） | 供应的 `t` 与分类白名单 `typefilter` 精确匹配（v10 用 `strpos` 子串） | 保留 | §18.3 D101；§12.2；；`LegacyProvideService`；只在传白名单之外的非正常 `t` 时有差别 |
| D101（§19.1） | 1 架构强制（非法输入收紧） | `index.php` 旧链接：白名单之外一律 404，不猜测。 起，v10 `index` 模块 173 个公开动作逐个定了去向（）：有 v11 页面的（`rss`、`map`、`plot`、`label`、`vod/role`、`vod/index`、会员中心页等）都已 301；剩下 404 的是 AJAX、接口、表单提交这类不是可浏览页面的动作，以及 v11 没有对应页面、另开  的。 起 `user/visit?uid=`、`user/order_info?order_id=` 也 301 到 v11 同名兼容路由 `/user/visit`、`/user/order_info`。 起单条内容 RSS（`vod/art/actor/role/topic/website` 的 `rss`，`id` 按该模块 `<type>_id_mode`）301 到 `/<模块>/rss/{id}`，`manga/rss` 照 v10 没有，404； 起 `plot/rss`（`id` 按 `vod_id_mode`）301 到 `/plot/rss/{id}` | 部分改回 v10 | §19.1 D101；、#535、#650、#696；`LegacyIndexLinkResolver` |
| D102（§18.3） | 兼容 | 旧入口接收 actor、role、website 新增时按 `collect.hits_*_<t>`、`updown_*_<t>`、`score_<t>` 写随机初始计数，正文按 `psernd_<t>`/`psesyn_<t>` 加工 | 已改回 v10 | §18.3 D102；、#592；`ExtendedContentProcessor` |
| D102（§19.1） | 1 架构强制（非法输入收紧） | `index.php` 旧链接：内容或分类不存在 404，没有 `Location`，不 301 到死链；站点域名取不到或协议拿不准同样放弃 301 | 保留 | §19.1 D102；；v10 走 `page_error` 或 `error()` 跳转页 |
| D103（§18.3） | 1 架构强制 | role 关联影片的「演员或导演含 `role_actor`」改为 `vod_person` 表按人名 LIKE；回收站内的影片、演员、角色、网址视同已删除 | 保留 | §18.3 D103；；v11 数据模型不同 |
| D103（§19.1） | 兼容 | `index.php` 旧链接 `show`、`type` 的筛选参数：`lang` 映射 `vod_lang`，`by` 映射 `order`，v10 的 `order`（升降序）映射 `sort`；`actor`、`director`、`wd`、`sex` 原样带上，v11 分类页与列表接口都认 | 已改回 v10 | §19.1 D103；、#535 |
| D104（§18.3） | 兼容（判据 4：非法输入收紧） | 接收 actor、website 时 `type_id` 给了但不存在于本站该模块分类，回 `1001 分类未绑定，跳过err` | 保留 | §18.3 D104；；v10 会写一个悬空分类 |
| D104（§19.1） | 兼容 | `index.php` 旧链接白名单比 issue 列表多 `manga/type`、`manga/show` | 保留（待作者确认） | §19.1 D104；；v10 `Manga` 控制器同样有这两个动作 |
| D105（§18.3） | 3 v10 明显 bug | 接收时新封面为空不替换旧封面 | 保留 | §18.3 D105；；v10 `uprule` 含封面且新封面为空时会清空旧封面 |
| D105（§19.1） | 1 架构强制 | `index.php` 旧链接 `play`、`down`、`manga/play` 的 `id`、`sid`、`nid` 缺失、非数字或为 0 时 404，不默认第 1 集 | 保留 | §19.1 D105；；v10 没有明确默认值 |
| D106 | 兼容 | `index.php`、`index.php/` 等价 v10 默认 `index/index`，301 到 `/` | 已改回 v10（无偏离） | §19.1 D106；；ThinkPHP `default_controller`、`default_action` |

### 二、(a) 类入口的偏离（`provide`、`receive`、`timming`、`monitor`、`wechat`）

(a) 类偏离大多没有 D 编号，按设计文档 §12.2 至 §13.5 各节标题与服务类文档登记。编号列写出处。§13.6 是测试方法论记录（黑盒并发用例测不出乐观锁条件），没有偏离条目。

| 编号 | 类别 | 事项 | 状态 | 依据 |
|---|---|---|---|---|
| §12.2 `t` 参数与分类白名单 | 兼容 | 供应的分类白名单读 `legacy.typefilter_<type>`，vod、manga 无条件收窄，art、actor、website 只在带 `t` 时参与，role 无分类维度 | 已改回 v10，`t` 精确匹配的差异见 D101（§18.3） | §12.2；`LegacyProvideService::typeWhitelist()` |
| §12.3 `pagesize` | 兼容 | 每页条数读 `legacy.pagesize_<type>`（出厂 20，不设上限）；只有 vod、manga 允许请求参数 `pagesize`（取 `min(请求值, 100)`），其余四种忽略 | 已改回 v10 | §12.3；`LegacyProvideService::resolvePageSize()` |
| §12.4 `h` 更新时间过滤 | 兼容 | 早期只做下界，缺 v10 的「小于明天零点」上界 | 已改回 v10（19L2 批次三补上界，对六种类型生效） | §12.4、§13.1；`LegacyProvideService::handle()` 的 `whereTime('updated_at', '<', 明天零点)` |
| §12.5 `from` 播放分组过滤 | 兼容 | 持久配置 `legacy.from_vod` 非空时恒定生效并忽略请求参数，为空时请求参数（长度不少于 2）本次请求内临时生效；`from` 生效时整行排除没有匹配来源的 vod | 已改回 v10（持久默认值在 §12.5，整行排除在 §13.1 补齐） | §12.5、§13.1；`LegacyProvideService::vodIdsMatchingFrom()`；v11 改查 `vod_play_source` 关联表，SQL 形态不同、结果等价 |
| §13.2 Receive 的 actor、role、website | 兼容 | 入口校验留在 `LegacyReceiveService`，分类、过滤词、去重、锁定、`uprule` 逐字母更新交给 `MasterIngestService`，返回 `{code,msg}` | 已改回 v10，仍未覆盖的两项保留：随机热度、评分、伪原创、图片同步，以及 vod、art、manga 的 `<名称> <提示>` 响应文案（仍回 `{"code":1,"msg":""}`， 待确认） | §13.2；`MasterIngestService`；设计文档同处写「`interface.*type` 名称映射未覆盖」已不符代码，见发现 |
| §13.3 Monitor 的 `anomaly` 阶段 | 1 架构强制 | v10 小时级 `anomaly` 阶段（按 `rule_source=analytics` 评估告警）在 v11 没有独立对应物，不重复调用 `alert:evaluate` | 保留 | §13.3；v11 `alert_rule` 无 `rule_source` 列，全部规则统一 60 秒评估 |
| §13.3 Monitor 的 `ping` 阶段 | 兼容 | 已改回 v10：`config.monitor.heartbeat_url` + `MonitorHeartbeatPinger`，`stages.ping` 为 `true`/`false`/`null`；scheduler 的 `monitor:heartbeat-ping` 每分钟同样执行（作者 2026-10-08 裁定，） | 已改回 v10 | §13.3、§3.6；`LegacyMonitorCronService`、`MonitorHeartbeatPinger` 类文档 |
| 类文档：Monitor 的 `heartbeat`、`collect` 阶段 | 1 架构强制 | 不调用 `heartbeat`（v11 心跳语义是「scheduler 是否活着」，外部触发不应写它）；`collect` 无对应命令（v10 拉模型，v11 请求中间件实时写分钟桶） | 保留 | `LegacyMonitorCronService` 类文档的对应表 |
| §13.4 `legacy.monitor_cron_token` | 兼容 | 代码默认空串；安装/升级时缺失或短于 16 字符补 32 位随机值（照 v10 安装器与升级脚本，字符集同 `mac_get_rndstr()`）；空或短于 16 字符一律 403 | 已改回 v10（作者 2026-10-08 裁定，） | §13.4；迁移 `GenerateLegacySecrets`（`20261008051401`）；后台读取仍掩码，站长要配给 cron 时在后台填入自己的值 |
| 类文档：`legacy.receive_pass` 出厂值 | 兼容 | 代码默认空串；安装/升级时 trim 后短于 16 字符补 16 位随机值（照 v10 安装器；v10 无条件重写，v11 只在过短时补，不覆盖站长已填口令）；不复刻 v10 源码里的固定口令 | 已改回 v10（作者 2026-10-08 裁定，） | 迁移 `GenerateLegacySecrets`（`20261008051401`）；后台读取仍掩码，站长要配给采集端时在后台填入自己的值 |
| 类文档：`legacy.jwt_secret` 出厂值 | 兼容 | 代码默认空串；安装/升级时 trim 后短于 32 字符补 32 位随机值（照 v10 安装器） | 已改回 v10（作者 2026-10-08 裁定，） | 迁移 `GenerateLegacySecrets`（`20261008051401`）；`LegacyUserAuthResolver`；`jwt_enabled` 出厂仍关闭 |
| §13.5 PATHINFO 兼容 | 兼容 | 尾随分隔符、整段末尾一次性剥离后缀、「参数名/参数值」交替解析、路径参数优先级最高（与 ThinkPHP 8 相反） | 已改回 v10（线上实测反馈后补齐，对 provide、receive、timming、monitor 及 G 类控制器统一生效） | §13.5；`LegacyPathinfo`；`LegacyApiPhpDispatch::applyPathParams()` |
| §3.5 Timming 的任务认领 | 兼容 | `name` 缺省时对全部到期任务逐一独立认领（v10 一次请求最多跑一条）；复用 `CustomScheduleDispatchDue::dispatchDue()`，与站内调度靠同一条乐观锁互斥 | 保留（吞吐更高，不影响正确性） | §3.5；`LegacyTimmingService` 类文档 |
| §3.5 Timming 的 `enforce=1` | 1 架构强制 | 不支持立即触发（v10 该分支要求已登录管理员的 Cookie 会话，v11 后台鉴权是 token） | 保留（范围外，改走 `POST /admin/custom-schedule-tasks/{id}/run`） | §3.5、第 10 节 |
| §3.5 Timming 的输出文本 | 兼容 | 纯文本排障输出，格式相似但不逐字节对齐 v10 的 `lang()` 文案 | 保留 | §3.5；`LegacyTimmingService`（已投递、任务未到期、任务未认领、任务不存在等中文行） |
| §3.6 Monitor 的响应形状 | 兼容 | 成功回 `{"code":1,"msg":"ok","data":{"stages":{...}}}`，不还原 v10 的 `stages`、`errors` 明细结构 | 保留 | §3.6；`LegacyMonitorCronService::handle()` |
| 类文档：Provide 的已删列 | 1 架构强制 | v10 有但 v11 规范化时已删除、无数据可回填的字段（`vod_tag`、`vod_class`、`vod_rel_vod`、`vod_rel_art` 等）保留 v10 键名、值恒为空串 | 保留 | `LegacyProvideService` 类文档「字段集合」 |
| §2.1 Wechat 被动回复 | 兼容 | 验签失败或超时容差统一回 `success`（比 v10 更保守，但属微信合法应答）；旧入口 `api.php/wechat` 直接命中原生路由，无新代码 | 保留 | §2.1、§3.4、第 7.1 节；`app\api\controller\Wechat` |

#### 发现

- 设计文档偏离表里 **D101 至 D105 被用了两次**：§18.3与 §19.1各占一套，含义完全不同；§19 标题写「D101 起，接续 §18 的 D57 至 D100」，实际与 §18.3 末尾新增的 D101 至 D105 撞号。本表按章节标注分别列出，需要在设计文档里把其中一套改号。
- 设计文档 §18.3 的标题写「D57 至 D100」，表里却还有 D101 至 D105；§18.3 的汇总计数（「共 44 条、无偏离 13 条、类 1 保留 23 条、类 2 保留 6 条」）没有随后续改动同步，未重新核对。
- §18.3 表中 D79、D91、D92、D96、D97、D99 六行的列数与表头不符（缺类别列，或把说明与依据合并成一格），D97 一行同时保留了已作废的旧说明；§18.4 里 D79、D91、D92、D99 又整行重复了一遍。表格渲染会错位，需修整。
- 契约对账用例 `LegacyEntrypointsContractTest` 的 `legacyDesignDeviationIds()` 用正则 `^\| (D\d+) \|` 取偏离表编号，只能匹配 91 个；D44 至 D56（13 个，行首写成 `D44（已裁定…` 之类）不被匹配，D26、D31 只出现在括注里。若契约按要求引用全部 106 个编号，该用例的「契约引用了设计文档偏离表里没有的编号」断言会对这 15 个编号报红。需把正则放宽为 `^\| (D\d+)\b`（得 104 个），并对 D26、D31 做单独约定（要么契约不引用，要么对账用例豁免）。
- D11 称 v10 `ceil()` 的 float 在 JSON 里是 `1.0`，因此 v11 输出整数是偏离；D76、D84 却称「v10 `ceil()` 的 float 经 `json_encode` 输出为整数，逐字节相同，无偏离」。两处对同一事实的说法相反。PHP 7.1 及以后 `json_encode(2.0)` 输出 `2.0`，更像 D11 对；代码里全部 `pagecount` 都是 `(int) ceil(...)`，所以实际是 D11 所述的保留偏离。
- D24 只写 `Manga`、`Config` 缺动作名或未知动作回 404，但代码里 `AbstractLegacyApiService::handle()`、`LegacyUserService`、`LegacyUserPmService` 对 27 个控制器的未知动作都回 `{"code":404,"msg":"未找到该动作"}`；同时 G1 至 G3 缺动作名按 `index` 处理，`Manga`、`Config` 没有 `index` 所以落到 404。D24 的描述范围偏窄。
- D50 的理由写「`ChatroomService::report()` 完全不做登录判断」，现在该方法已要求登录（P2b 改动，未登录抛 `unauthenticated`），D46 行已记录；D50 的前提已不成立，兼容层的手动登录门禁与 Service 重复，但行为与 v10 一致。
- **已解决**：D88 的理由写「v11 没有 `pay.card.url` 配置」，但 THM-1 已新增 `pay.card_url`（`ConfigService`，THM-1 计划建议 19L 的 `card_config` 改读它）；`LegacyPaymentApiService::getConfig()` 仍恒输出 `{enabled:0,card_url:""}`，尚未接线，D88 的偏离因此比必要的更大。#522 已接线：`card_config` 读 `pay.card_url`，迁移补上 `pay.card.url`，D88 不再是偏离。
- D71 与 §18.4「批次九须知」写迁移时 `cash_min`、`pay.min` 向下取整； 的迁移计划改为两位小数（提现下限按金额乘比例的精确乘积、`pay.min` 与 `cash.cash_min` 允许小数，低于配置下限 1 时取 1 并报告），设计文档该须知未回写。
- 设计文档 §13.2 写「`interface.*type` 名称映射仍未覆盖」，但代码里 `LegacyReceiveService` 已通过 `ReceiveTypeMapper` 按 `legacy.receive_type_map_<type>` 把 `type_name` 映射到本站分类，该项已实现；#52（随机热度、评分、伪原创、图片同步）仍未做（`MasterIngestService` 类文档同样写归 #52）。
- D96 行仍称 v10 的 10 分钟节流与总开关「待 #38」，本次没有核对 #38 是否已合并，设计文档未回写。
- D1 至 D56 的偏离表没有「类别」列，类别是按理由文字推断的（带「＊」），建议作者对推断项复核；D57 起的类别取自设计文档原文。
- 设计文档 §3.7 的 `legacy` 键表落后于代码，详见总览的发现；本表按代码现状引用键名与出厂值。

## 微信 / QQ 内置浏览器引导页

v10 依据：`index/controller/Base.php:192` `check_browser_jump()`、`index/controller/Pwa.php:14`、`common/controller/All.php:33`、
`template/default/html/public/browser.html`；配置 `app.browser_junmp`，出厂 `'0'`。v11 配置键 `legacy.browser_jump`（出厂 `false`）。

- **触发**：web 应用的页面请求，开关开启，且 UA 满足 v10 `strpos($agent,'QQ/')`（取真值）**或** `strpos($agent,'MicroMessenger') !== false`。
  `strpos` 区分大小写；`QQ/` 位于 UA **开头**（位置 0）时为假值不触发——v10 的边角，真实 QQ 内置浏览器 UA 以 `Mozilla/5.0` 开头所以正常使用不可见，
  按「不修 v10 自身问题」照搬，`MicroMessenger` 用 `!== false` 所以位置 0 照常触发。不区分请求方法。
- **响应**：HTTP 200 的 HTML 引导页（中间件 `BrowserJumpGuard`，在控制器之前短路）。页面内容对应 v10 `public/browser`：右上角箭头提示、
  「避免微信和QQ屏蔽本站网址」、「复制网址」按钮（复制当前完整地址，成功后提示）；UA 含 `QQ/` 时页面加载与点击时依次尝试 7 个外部浏览器唤起链接
  （`ucbrowser://`、`mttbrowser://url=`、`baiduboxapp://browse?url=`、`googlechrome://browse?url=`、`mibrowser:`、`taobao://`、`alipays://platformapi/startapp?appId=20000067&url=`），
  微信 Android 只建一个隐藏 iframe（v10 同，无实际效果）。文案九种语言，语言由 URL 第一段决定（已启用的语言前缀，否则站点默认语言），cookie 与 `Accept-Language` 不参与。
- **优先级**：维护模式先于引导页（v10 构造函数里 `check_site_status` 在前）。**豁免**（精确路径）：`/pwa/manifest.json`、`/pwa/sw.js`、`/pwa/offline`
  （v10 `Pwa` 覆写为空）、`/healthz`（v11 存活探针）、`/player/*`（v10 的播放器脚本是 Web 服务器直出的静态文件，不经 PHP）。api 应用与旧入口 `api.php/*` 不受影响（v10 `ENTRANCE=='index'` 才检查）。
- **页面缓存**：引导页不读不写页面缓存（中间件在控制器之前返回）；v10 `All::load_page_cache` 里「开关开启时首页不读缓存」的保险在 v11 无需对应。
- **偏离 v10**：(1) 页面内置，不引用 `gw.alicdn.com` 图片、jQuery、ClipboardJS，复制用 `navigator.clipboard`（类别：架构强制，v11 没有本地静态资源目录）；
  (2) 响应加 `Cache-Control: no-store` 与 `Vary: User-Agent`（类别：安全/正确性，v11 前面有 CDN 与页面缓存，引导页被共享缓存留存会让普通浏览器读到它，页面内容与 v10 一致）；
  (3) v10 只有中英两种文案，其余七种语言为新译文。
- **已知限制**：v10 允许主题自带 `public/browser` 模板覆盖该页，本批不做（`theme/` 属前端范围）。

## 前台 `index.php/ajax/*`、`qrcode/index`、`verify/check`

v10 主题与第三方模板直接调用的前台小接口（`application/index/controller/{Ajax,Qrcode,Verify}.php`），不属于 `api.php` 分发器。
地址三种形态都认（`index.php/ajax/data`、伪静态开启后的 `ajax/data`、`?s=` 形态由 pathinfo 解析得到同一路径），分隔符与后缀照
`legacy.pathinfo_depr`/`legacy.url_html_suffix`，路径参数两两配对并与查询串合并（路径优先）。由 `LegacyIndexLinkResolver::resolveIndexAjax()`
认领、`UrlRuleDispatch` 兜底链（现行 `url_rule` 之后、片段接口之前）转 `LegacyIndexAjaxService`。只认 GET（v10 主题均用 GET 调用）。

| 地址 | 参数 | 成功响应 | 失败 | v10 |
|---|---|---|---|---|
| `ajax/data` | `mid`（1/2/3/8/9/11）、`page`（1..20，越界按 1）、`limit`（10/20/30，其余按 10）、`tid`（仅 1/2，父类含直属子类） | `{code:1,msg:"数据列表",page,pagecount,limit,total,list}`；`list` 为 v10 表全列（去掉 `*_time_hits`/`*_time_make`，影片再去掉播放/下载 8 列），`*_time`/`*_time_add` 为 `Y-m-d H:i:s`，补 `detail_link`，图片列按 `mac_url_img` | `{code:1001,msg:"参数错误"}` | `Ajax.php:28-92` |
| `ajax/suggest` | `mid`（同上）、`wd`（urldecode、XSS 过滤、截 64 字）、`limit`（<1 按 20，上限 50） | `{code:1,msg,page:1,pagecount,limit,total,list:[{id,name,en,pic}],url}`，`url` 恒为 `/search?wd=mac_wd&module=<模块>`；不足 `search.suggest_min_chars` 字或 (IP, 访客) 超出 `search.suggest_rate_*` 时 `list=[]`；结果缓存 `max(30, suggest_cache_sec)` 秒，排序按 `search.suggest_order` | 搜索关闭 `{code:999,msg:"联想搜索功能关闭中"}`；`{code:1001,msg:"参数错误"}` | `Ajax.php:94-183` |
| `ajax/search_history` | `limit`（缺省 15，钳到 1..50） | `{code:1,list:[{word,time}]}`，按关键词去重、最近一次降序（原生 `GET /api/search/history` 同口径） | 未登录 `{code:1001,msg:"not logged in",list:[]}`；搜索关闭 999 | `Ajax.php:219-231` |
| `ajax/search_history_clear` | 无 | `{code:1,msg:"ok"}`，清空当前会员的搜索历史（原生 `DELETE /api/search/history` 同一 Service） | 搜索关闭 999；未登录 `{code:1001,msg:"not logged in"}`；关键词日志关闭（`search.query_log`）或删除失败 `{code:1002,msg:"clear failed"}` | `Ajax.php:236-247`、`SearchService.php:135-147` |
| `ajax/ai_chat` | JSON 体或表单 `question`（缺省取 `wd`）、`mid`（不在 0/1/2/3/8/9/11/12/13 按 0）、`limit`（<1 按 6、>12 按 12） | `{code:1,msg:"ok",data:<同原生 POST /api/ai/chat 的 data>}` | 失败一律带 `data`（v10 空载荷，见下）：空问题 1001；超长 1003；IP 窗口 HTTP 429 + `Retry-After`、`code:429`；需登录 1003；匿名需验证 1004；当日预算 HTTP 503 `code:5031`；熔断 HTTP 503 `code:5032`；组装异常 5001；`ai_search.enabled` 关 `code:1` + 空载荷 | `Ajax.php:960-1110` |
| `ajax/search_hot` | `limit`（缺省 15，钳到 1..50）、`days`（缺省 30，钳到 1..365） | `{code:1,data:{hot:[{word,count}],config_hot:[{word,count:0}]}}`；`hot` 为近 `days` 天搜索日志聚合（同原生 `GET /api/search/hot`），`config_hot` 为站长手工热词 `legacy.search_hot` | 搜索关闭 999 | `Ajax.php:186-216` |
| `ajax/guess_manga`、`ajax/guess_art` | `id`（排除）、`tid`（精确分类）、`num`（1..20，其余按 9） | `{code:1,msg,list:[{<模块>_id,<模块>_name,<模块>_pic,link,ep_count｜page_total}]}`；按 `hits desc, id desc`，前 min(5, 总页数) 页里随机一页 | — | `Ajax.php:590-682` |
| `ajax/home_hot_tab` | `tab`（2..7，缺省读 `id`） | `{code:1,msg:"ok",data:{tab,content_type,img_list,txt_list[,append_remarks]}}`；2..5 取主题配置 `hotvod.tabs[tab-2]` 的分类，`hits_month` 降序图 6 条（含收藏态 `is_fav`/`fav_uid`）+ 文字 12 条（`time_md` 为 `m-d`）；6 漫画、7 文章按 `manga`/`art` 的 `hbtn`/`hnum` | `{code:1001,msg:"参数错误"}` | `Ajax.php:685-929` |
| `qrcode/index` | `url` | `image/png` | `url` 为空或不是合法 URL：空响应 | `Qrcode.php:14-24` |
| `verify/check` | `verify`、`captcha_id`（可选，缺省按会话 Cookie `mac_verify_sid` 取 `GET /verify/index`最近一张图） | 纯文本 `1`（正确）/`0`（错误或已用过，一次性） | — | `Verify.php:21-31` |
| `ajax/hits` | `mid`（1/2/3/8/9/11）、`id`、`type`（`update` 时 +1） | `{code:1,msg:"ok",data:{hits,hits_day,hits_week,hits_month}}`，`type=update` 时为落库快照 + 本次（按 v10 日/周/月滚动），否则为快照 | `{code:1001,msg:"参数错误"}`；内容不存在或在回收站 `{code:1002,msg:"获取失败"}` | `Ajax.php:278-343` |
| `ajax/referer` | `url`、`domain`、`type`（`update` 时来路计数 +1） | `{code:1,msg:"ok",data:{referer,referer_day,referer_week,referer_month}}`；同时写一行 `visit`（`user_id=0`） | `url` 空 1001；请求头 Referer 不含本站 host 1002；`domain` 空或 `url` 不含 `domain` 1003；按 `jump_url LIKE http(s)://<domain>%` 找不到网址（`domain` 里的 `%`/`_` 按字面量）或网址不可见 `{1002,获取失败}`；同 IP 当日超过 1 次 `{102,每日仅能1次来路记录}` | `Ajax.php:345-426` |
| `ajax/digg` | `mid`（1/2/3/4/8/9/11，4 为评论）、`id`、`type`（`up`/`down`，不带只查询） | `{code:1,msg:"ok",data:{up,down}}`，同 `api.php/<模块>/digg` | 1001；1002（获取失败、30 秒内重复） | `Ajax.php:428-471` |
| `ajax/score` | `mid`（1/2/3/8/9/11/12）、`id`、`score`（不带只查询） | `{code:1,msg:"感谢您的参与，评分成功",data:{score,score_num,score_all}}`（查询与评分同一文案） | 1001；1002 | `Ajax.php:473-524` |
| `ajax/pwd` | `mid`（1 影片 / 2 文章）、`id`、`type`（1/4/5）、`pwd` | `{code:1,msg:"ok"}` | 1001；1002 请不要重复验证；1003 请不要频繁请求；影片不存在 1011、密码错 1012/1013/1014（按 type）；文章不存在 1021、密码错 1022 | `Ajax.php:526-587` |
| `ajax/desktop` | `name`、`url`（`name` 空时取站点名称与网址） | `application/octet-stream` 的 Windows `.url` 快捷方式下载，文件名按 RFC 5987 编码 | — | `Ajax.php:249-276` |

**防爬限频**：`ajax/suggest`、`ajax/data`、`ajax/search_hot`、`ajax/search_history`
（GET 与 POST、有无 `index.php/` 前缀）在 `security.anti_scrape_index_enabled` 打开时按 (客户端 IP, `ix_<动作>`) 计数，窗口
`anti_scrape_index_window_sec`、上限 `anti_scrape_index_max`；与原生 `/api/search`、`/api/search/suggest`、`/api/search/hot`、
`/api/search/history` 共用同一计数器（同一 IP 走新旧地址共享一个窗口），四个动作各自独立。超限 HTTP 429，头 `Retry-After: N`，体照 v10
`{"code":100429,"msg":"请求过于频繁，请在 N 秒后再试","data":{"retry_after":N}}`。Valkey 不可用时放行。

`verify/index` 取图见 （`GET /verify/index`）。POST 的 `index.php/ajax/*`（v10 `home.js` 用 POST 调 `ajax/score`）、
`index.php/user/login`（同 `api.php/user/login` 的实现，不挂 `PublicApi` 总网关）与 `index.php/user/logout`（清登录 Cookie，
`{code:1,msg:"退出成功"}`）由 web 中间件 `LegacyIndexAjaxPost` 认领（`Route::miss()` 只接 GET），只认字面量 `index.php/` 前缀。偏离：验证码答案存 Valkey、会话走 Cookie（v10 存 Session；类别 1 架构强制）。`ajax/ai_chat`与原生 `POST /api/ai/chat` 共用门槛 `AiChatGate` 与载荷 `AiChatService`，只把拒绝原因换成 v10 的 `code`；
失败的 `data` 是 v10 `emptyPayload()`（`tag`、`cms_hit`、`cms_count`、`cards`、`internal_results`、`content`、`enriched_answer`、`related_links`、
`ai_results`、`external_results`、`external_cards`、`suggestions`、`trace_id`），429/1004 另带 `retry_after`，1004 带 `captcha_required`，
5031 带 `daily_exceeded`/`used`/`limit`，5032 带 `circuit_open`。偏离：不校验 `__token__`（v10 不匹配回 1002；类别 1，v11 无 PHP session）；
匿名窗口身份用 IP、验证凭证走 `X-Verify-Token` 头（类别 1）；`ai_search.enabled` 关时直接回空载荷、`max_question_chars=0` 仍封顶 8000 字
（v10 都不判断；只在非正常使用下可见）。v10 对话页的漫画编号 13 按 v11 的 12 处理。原生主题的首页热门 tab 与「猜你喜欢」改调上面两个接口。
