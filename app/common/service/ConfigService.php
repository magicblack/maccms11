<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RequestLocalCache;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginRegistry;
use app\common\service\ai\AiContentGenerateService;
use app\common\service\ai\AiDriverRegistry;
use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRuleLetters;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\SafeHttpClient;
use app\common\service\mail\MailDriverRegistry;
use app\common\service\mail\MailHostGuard;
use app\common\service\seo\StaticPageTypes;
use app\common\service\sms\SmsDriverRegistry;
use app\common\service\trade\YuanAmount;
use app\common\util\AnalyticsCode;
use app\common\util\CacheKey;
use app\common\util\ExternalImageProxy;
use app\common\util\FormatCharGuard;
use app\common\util\InstallDir;
use app\common\util\LegacyRewriteRoute;
use app\common\util\LegacyStaticPath;
use app\common\util\PublishGate;
use app\common\util\SecretMask;
use app\common\util\SeoTemplateValidator;
use app\common\util\UrlRuleConflictDetector;
use app\common\util\UrlRuleTemplate;
use Closure;
use think\db\exception\PDOException;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 站点配置读写（阶段 1「配置入库」计划）。
 *
 * 每个配置组（scope）在代码里声明一张「键 → 类型/默认值」定义表（不可变默认值，
 * 规范第四章）；读取 = 默认值 ⊕ 库里站长改过的值。库里没有的键落回代码默认值，
 * 新增配置项不需要迁移旧数据。`scope` 白名单只有 `site`/`lang`（计划「实施修订」
 * 第 1 条）——`config` 表还被迁移 CLI 占用 `scope=migration`（v10 迁移台账），
 * 那个 scope 不在这张定义表里，天然不可读写，任何未定义的 scope 一律 404。
 *
 * 读路径走 Valkey 缓存（`CacheKey` 域 `config`），写操作校验通过后落库、
 * `bumpDomain('config')` 令整域缓存版本 +1——多节点即时一致（规范第四章
 * 「失效广播」）。不存在任何写本地文件的回退路径。
 *
 * **多行密文字段的类型选择约定**（独立审核 11C 返工 P2-4）：像 PEM 格式
 * RSA 密钥这种天然带换行的多行密文，新字段一律用 `type=multiline_string`
 * （见 `isValidMultilineString()`/`FormatCharGuard::hasDisallowedMultilineChar()`），
 * 不要 base64 编码后塞进 `type=string`。10D Web Push 的 VAPID 私钥配置项
 * （另一个并行任务包，不在本分支代码里）据审核反馈是早于本类型加入之前
 * 就存在的 base64-in-string 写法，历史包袱不必为此专门返工，但**不是**
 * 值得效仿的先例——新字段照抄它会重新引入本类型本来就是为了消除的那个
 * 转编码步骤。
 *
 * ## `get()` 的异常保护边界（阶段 18H「降级韧性收尾」H3）
 *
 * 本类是全站几乎每个请求都要碰的依赖（Web/API 的多语言、SEO、上传限制…
 * 全部经 `get()` 读取），`get()` 路径上任何一环裸抛都等于"这个依赖挂了、
 * 整站跟着挂"。取舍如下，两种情况分开处理：
 *
 * - **Valkey 缓存读/写失败 → 降级到直接查库**：缓存只是加速手段，`config`
 *   表本身才是权威数据源，缓存不可用不代表数据不可用，理应降级而不是
 *   放弃读取。写回缓存失败也不影响本次已经查到的结果，只吞异常记日志。
 * - **查库也失败 → 返回声明过的默认值，不向上抛**：选择"返回默认值"而
 *   不是"报错"，理由是 `SCOPES` 定义表里的默认值本来就是"库里没有该行时
 *   的正确取值"（见类文档开头"读取 = 默认值 ⊕ 库里站长改过的值"），MySQL
 *   彻底不可达时退化为"当作库里一行都没有"，是这条既有语义的自然延伸，
 *   不是新发明一种行为；反过来，如果 `get()` 在数据库故障时抛异常，会让
 *   多语言/SEO/上传限制这些读了 `get()` 结果就地展开的调用方各自决定
 *   "要不要也裸抛"，等于把降级的责任下推给几十个调用点，本类作为唯一
 *   入口应该在这里一次性兜住。**代价是显式的**：MySQL 故障期间站长通过
 *   后台改过的配置会短暂"失忆"、退回代码默认值，这是本类文档承诺的已知
 *   行为，不是静默 bug。
 * - **`assertKnownScope()` 的 404 不在降级范围内，必须抛**：请求一个未定义
 *   的 `scope` 是调用方（客户端或代码）的错误，不是依赖故障——不存在
 *   "默认值"可言（`fieldsFor()` 返回 `null` 时连字段定义表都没有），继续
 *   往下走只会在 `defaultsFor()` 里对着空字段表返回空数组，把一个本该是
 *   404 的编程错误伪装成"配置为空"的正常响应，比抛出更危险。同理，
 *   `getForAdmin()`/`set()`/`bumpDomain()` 等写路径与管理端专用路径不在
 *   本次收口范围内——H3 只覆盖 `get()` 这一个全站热路径读入口。
 */
final class ConfigService
{
    private const CACHE_TTL = 300;


    /**
     * 独立审核第二轮 P3-2：某个 scope 第一次写入（库里还没有任何该 scope 的行）
     * 时，`update()` 里的 `SELECT ... FOR UPDATE WHERE scope=$scope` 锁不住
     * 任何东西（没有行可锁）——两个并发的首次写请求都能各自往下走到
     * `INSERT ... ON DUPLICATE KEY UPDATE`，InnoDB 对同一个不存在的唯一键
     * （`uk_scope_name`）并发插入是有文档记录的可能产生 `1213 Deadlock` 而
     * 不是把其中一个正常阻塞排队。跟 `TagService::withDeadlockRetry()` 同一个
     * 思路：对 1213/40001 做有上限的重试（小退避），重试后 `SELECT FOR UPDATE`
     * 已经能看到对方事务插入的行，会正常走排队而不是再次交叉冲突。
     *
     * 第三轮独立审核 P3-2：3 次上限在更激进的并发压测下仍有极小概率把 1213
     * 漏出去（重试用尽时正好又撞上一次），提到 5 次，退避保持毫秒级随机抖动
     * （见 `withDeadlockRetry()`）。
     */
    private const DEADLOCK_RETRY_LIMIT = 5;

    // 独立审核第一轮 P2-6：站内 URL 与分类切片 `TypeValidate::URL_OR_EMPTY`
    // 同一条正则（只允许「空串｜https?:// 绝对 URL｜单个 `/` 开头的站内绝对
    // 路径」，`D` 修饰符防止结尾换行绕过、负向先行断言防止 `//evil`/`/\evil`
    // 协议相对地址）——`ConfigService` 是 Service 层，不便直接依赖
    // `app\common\validate` 命名空间下的 Validate 类，这里按同一条规则重复
    // 声明一份常量，两处修改需同步维护，已在两处都留了这条注释互相指向。
    public const URL_OR_EMPTY = '/^($|https?:\/\/\S+$|\/(?!\/|\\\\)\S*$)/D';

    /**
     * ：`ai_search.module` 的取值域（v10 `module.*` 九个开关里 v11 有对应模块的七个；`plot` 不迁移）。
     *
     * @var array<int, string>
     */
    public const AI_SEARCH_MODULES = ['vod', 'art', 'manga', 'topic', 'actor', 'role', 'website'];

    /**
     * ：`ai_search` 里属于出站目标的 URL 字段（保存前过 SSRF 静态校验）。
     *
     * @var array<int, string>
     */
    private const AI_SEARCH_OUTBOUND_URL_KEYS = [
        'api_base', 'ext_tmdb_base_url', 'ext_tmdb_image_base_url', 'ext_douban_search_url', 'ext_douban_recent_url', 'ext_imdb_search_url',
    ];

    /**
     * 每个 scope 的字段定义：`type` ∈ {string,int,decimal,decimal_map,bool,string_list,url,enum}（`decimal_map` 是键集固定、
     * 每项按 `decimal` 校验的对象，键清单在 `keys`，存成两位小数的浮点数，），
     * `default` 为代码里的不可变默认值，`public` 标记是否出现在 `/api/site`，
     * `max` 对 `string`/`url` 类字段是最大长度（独立审核第一轮 P2-6：定义表
     * 原来没有长度上限，`name`/`icp`/`copyright`/`close_reason` 可以塞进任意
     * 长度的字符串，`url` 甚至能塞 `javascript:`/`//evil.example` 这类值，
     * 未经审校就经 `/api/site` 公开出去），对 `int` 类字段是取值上限
     * （独立审核第三轮 P3-1：`buffer.chunk` 直接决定单个刷写事务写进
     * `buffer_flush_log.members` 那份 JSON 的 member 数量，原来只有
     * `min => 1` 没有上限，站长通过 `PUT /admin/config/buffer` 能把它调到
     * 任意大，撑爆单行 JSON——见 `chunk` 字段定义处的说明）；`required`
     * 标记该字段不允许写成空串（目前只有 `name`——站点名不能被清空成空
     * 字符串）；`min` 是 `int` 类型的下限（`buffer` 组各字段都要求 ≥1，
     * 见阶段 2D「异步批量写入」计划）；`options` 是 `enum` 类型的合法取值
     * 集合（`buffer.driver` 用，`valkey`/`sync`）；`secret` 标记该字段是否为
     * 敏感凭据（阶段 8「采集与数据交换」计划任务包 8C 新增，`provide` 组的
     * `token_*`/`ingest_token_*`）——`getForAdmin()` 据此把非空值掩码后再
     * 返回给 `GET /admin/config/{scope}`，`get()`（内部读取真实值）不受
     * 影响，未标记的字段等同 `false`。
     *
     * @var array<string, array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool}>>
     */
    private const SCOPES = [
        'site' => [
            'name'         => ['type' => 'string', 'default' => 'maccms', 'public' => true, 'max' => 100, 'required' => true],
            'url'          => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 255],
            'icp'          => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 100],
            'copyright'    => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 200],
            'maintenance'  => ['type' => 'bool', 'default' => false, 'public' => false],
            'close_reason' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            // ：子目录部署前缀（v10 `site.install_dir`，`maccms.php:66` 出厂 `/`）。保存时规范化为 `/` 或 `/a/`，规则与保留名见
            // `app\common\util\InstallDir`；入站由 `app\Request` 去掉、出站由 `InstallDirPrefix` 中间件加上。
            'install_dir' => ['type' => 'string', 'default' => '/', 'public' => false, 'max' => 100],
            // （v10 `site.mainland_ip_limit`，`Base::check_ip_limit()`）：整站大陆 IP 限制。0=不限，1=只允许大陆 IP，
            // 2=不允许大陆 IP；只作用于前台页面（web 应用），见 `app\common\middleware\MainlandIpLimit`。
            'mainland_ip_limit' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            // （v10 `site.mob_status`，`Init::pickTemplate()`）：手机端模式。0=关闭（出厂，同 v10 `'0'`），
            // 1=多域名（手机 UA 302 到站点手机域名、PC UA 访问手机域名 302 回 PC 域名），2=单域名自适应（同域切手机模板）。
            // 读取方：`SitePresentationResolver::decide()`、`V10PageContext`。
            'mob_status' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            // 版权提示。
            // `copyright_status`：对 `vod.copyright=1` 的影片，1 = 不展示提示页（只置空播放/下载地址）、
            // 2 = 详情页、3 = 播放页、4 = 播放器页展示版权提示页。照 v10：地址只在 1 时整片置空，
            // 4 时只置空播放地址（v10 `All.php:900` 播放器页锁），2、3 只出提示、地址照常。0 = 关闭（v10 后台「关闭」，运行时不做任何
            // 版权处理，）。均不对外公开。
            'copyright_status' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 4],
            'copyright_notice' => ['type' => 'string', 'default' => '该视频由于版权限制，暂不提供播放。', 'public' => false, 'max' => 500],
            // ：v10 `site.site_polyfill`（出厂 '0'）。开启时前台 HTML 页面在 `</body>` 前插入 polyfill 脚本、
            // `content="no-referrer"` 改成 `content="always"`（v10 `All.php:72-80`）。读取方：`ThemeRenderer::render()`。
            'polyfill' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：插件域名绑定（v10 `application/config.php:100` `url_domain_deploy`，出厂 false）。读取方：`PluginRouteService::register()`。
            'plugin_domain_deploy' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 阶段 13「系统设置与外部整合」计划任务包 13F「系统设置总集」新增，
            // 对应 v10 `System.php` 的 `site.site_keywords`/`site_description`/
            // `site_qq`/`site_email`——都是站点级的公开展示信息（meta 标签/
            // 联系方式），与既有 `name`/`url`/`icp`/`copyright` 同一档次，一样
            // `public => true`（供 `/api/site` 前台展示，不涉及任何安全阈值或
            // 凭据，标 public 没有信息泄露风险）。v10 `System.php` 里其余散落
            // 站点级字段本次未纳入：`site_wapurl`/`template_dir`/`html_dir`/
            // `mob_*`/`ads_dir` 绑定 v10 的模板选择与独立 wap 站点机制，v11
            // 是响应式单模板、`admin-ui`/`theme` 不在本包范围，没有对应落点；
            // `site_logo`/`site_waplogo`/`site_banner`/`site_app_launch_image`
            // 已在阶段 19「运维支撑与合规收尾」计划任务包 19Q 接入（见本组
            // 末尾定义与 `app\common\service\SiteImageService`），不再是缺口；
            // `site_tj`（统计代码注入）在 v10 是把站长填的任意字符串写成 `<script>`、拼进静态
            // JS 文件执行——既是无状态铁律不允许的本地文件写入，也是一个
            // 站长自助 XSS/脚本注入口子； 换了实现：存成本组末尾的 `analytics_code`，
            // 写入按统计片段文法校验（`AnalyticsCode`），经 `/api/site` 下发、主题动态注入；`site_status`/
            // `site_close_tip` 已被现有 `maintenance`/`close_reason` 覆盖，不是
            // 缺口；`new_version`（版本更新检查）是需要更新检查机制的独立功能，超出
            // 本包"归入 ConfigService"的范畴；`mainland_ip_limit` 已由  接入（见本组 `close_reason` 后）。
            'keywords'    => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 200],
            'description' => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 300],
            'qq'          => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 20],
            'email'       => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 100],
            // ：v10 `site.site_tj` 的换实现版（v10 出厂值是占位文本「统计代码」，会在每页显示这四个字，
            // v11 出厂 `''`）。只接受统计片段文法（`app\common\util\AnalyticsCode`），`public => true` 经 `/api/site` 下发。
            // ：`code => true`：统计代码常带 Tab 缩进，放行 Tab、剔除零宽字符（FormatCharGuard::hasDisallowedCodeChar()）
            'analytics_code' => ['type' => 'multiline_string', 'default' => '', 'public' => true, 'max' => 10000, 'code' => true],
            // 地址发布页门闸（阶段 18W「多站（站群）能力」计划任务包 18W-4，
            // v10 `application/extra/maccms.php` 的 `site_publish_*` 五键，
            // `application/admin/controller/System.php:183-231` 保存逻辑）。
            // **验收方决定第 2 条：门闸维持 v10 全局一份，不做按站点独立**——
            // `site` 表不建对应列（`database/migrations/
            // 20260924000601_create_site_table.php`），这 5 个键就是权威
            // 数据源，任何请求命中哪个站点都读同一份，与 v10「所有域名共享
            // 同一份 `maccms.php`」逐字对应。全部 `public => false`：v10
            // `application/api/controller/Config.php` 的公开站点信息输出
            // 不含任何 `site_publish_*` 键（已读源码核实），`publicSite()`
            // 因此原样不下发这 5 个键，不需要额外代码。
            //
            // `publish_status`：门闸总开关，`bool`，默认 `false`（v10
            // `site_publish_status` 默认 `0`）。
            //
            // `publish_permanent_text`：永久地址按钮展示文本，`string`，
            // 默认空，`max => 200`（v10 `System.php` 显式校验
            // `mb_strlen() > 200` 拒绝，非静默截断，此处用字段定义的 `max`
            // 复用既有 `isValidString()` 长度校验达到同等效果）。
            //
            // `publish_permanent_url`：永久地址按钮链接，`type => 'url'`
            // 复用既有 `URL_OR_EMPTY` 正则（只接受空串／`https?://`绝对
            // 地址／单个 `/` 开头的站内路径，`javascript:`/`data:` 等前缀
            // 因为不匹配这三种形式而被自然拒绝）。**与 v10 的一处有意偏离**：
            // v10 `PublishPage::sanitizeUrl()` 对不合法的值是静默清空
            // （存入空字符串，不报错），且额外接受以 `.` 开头的相对路径；
            // v11 遵循本类既有 `url` 类型字段（如 `site.url`）的统一口径，
            // 校验不通过直接 422 `validation_failed`，不做"悄悄改写请求体"
            // 这种在本类其它字段上都不存在的静默纠正；`.` 前缀路径这种
            // v10 边角形式未被使用，不纳入。
            //
            // `publish_links`：旧式纯文本域名组（`名称|URL` 每行一条，最多
            // 10 条），`type => 'multiline_string'`（天然多行，同
            // `pay.alipay_private_key` 的类型选择），默认空，`max => 4000`
            // （v10 无长度上限，此处新增的防御性上限——10 行、每行含一个
            // URL，4000 字符留有充分余量，正常使用不会触达）。**只做存储，
            // 不做逐行格式校验**：与 v10 完全一致，格式解析在读侧
            // `PublishGate::parseLinks()` 按需宽容处理（不合法的行直接
            // 跳过，不报错），本字段仅供导入历史配置延续（新配置建议使用
            // `publish_groups`）。
            //
            // `publish_groups`：结构化域名组 JSON 字符串
            // `[{id,title,hint,urls[]}]`，`type => 'string'`（与
            // `invite.milestone_tiers` 同一类型选择：紧凑 JSON 不含真实
            // 换行字节，不需要 `multiline_string`），默认 `'[]'`，
            // `max => 120000`（v10 同款上限）。写入时的结构校验/组数与
            // URL 条数上限见 `assertPublishGroupsValid()`；"门闸开启时
            // 必须至少一组有效域名组"的跨字段一致性见
            // `assertPublishConsistent()`。
            'publish_status'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'publish_permanent_text' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'publish_permanent_url'  => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'publish_links'          => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            'publish_groups'         => ['type' => 'string', 'default' => '[]', 'public' => false, 'max' => 120000],

            // 站点图片资产（阶段 19「运维支撑与合规收尾」计划任务包 19Q，
            // v10 功能对齐总表 P1-7；v10 源码 `application/extra/maccms.php`
            // 的 `site` 分组）。四个键接入 13A `annex` 附件台账
            // （`app\common\service\SiteImageService`）：站长上传一张图片后，
            // 这里存的是 `Filesystem::disk('s3')->url()` 算出的完整 URL，
            // 不是相对路径——与 19M `user.portrait` 的既定口径一致。**同时
            // 兼容裸字符串**：直接 `PUT /admin/config/site` 提交任意合法值
            // （含外部 `https://` 链接）同样允许，不强制经上传端点写入，
            // 对应 v10「纯文本框，无本地/外链限制」的历史数据/自填外链场景
            // （v10 `mac_url_img()` 对 `http`/`//`/`/` 开头的值原样放行，
            // 已读源码核实）。**有意偏离**：v11 仍套用与 `site.url` 等既有
            // 字段相同的 `url` 类型格式护栏（拒绝 `javascript:` 等伪协议），
            // 比 v10「完全不校验」更严格，理由与其它 `url` 类型字段一致
            // （独立审核第一轮 P2-6），详见设计文档
            // 。
            //
            // `site_logo`/`site_waplogo`/`site_app_launch_image`：默认空串。
            // v10 默认指向框架自带的静态资源 `static/images/logo.jpg`，v11
            // 不在后端硬编码任何 `theme/` 静态资源路径（同
            // `UserPortraitService` 类文档「删除头像后的返回值」既定口径），
            // 未设置时由前台主题自行展示默认图，这是与 v10 的一处刻意差异。
            // `max => 500`：比其它 `url` 类型字段（如 `site.url` 的 255）
            // 更宽，因为对象存储 URL 含日期目录 + 64 位十六进制哈希，天然
            // 比手填的站点主页 URL 长。
            'site_logo'             => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 500],
            'site_waplogo'          => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 500],
            'site_app_launch_image' => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 500],

            // `site_banner`：v10 是多图逐张上传，后台表单内部用换行拼接成
            // 一个字符串（`application/admin/view_new/system/config.html`
            // 122-134 行），`get_config()` 再 `explode` 还原成数组、逐条
            // `mac_url_img()`。v11 直接存「完整 URL 数组」
            // （`type => 'string_list'`，同 `lang.enabled`/
            // `security.anomaly_ip_whitelist` 的既有类型选择），不需要
            // "内部拼接字符串再切分"这一步。`item_url`（本包新增的
            // `string_list` 可选字段定义键，见 `isStringList()`）要求每个
            // 元素都是合法 URL；`item_required` 禁止空字符串元素（v10 无
            // 此限制，但空字符串元素在前台只会渲染成一张裂图，纯防御性
            // 收紧）；`max_items => 20`（v10 无上限，比照 `publish_groups`
            // 同档次的既有上限做法，防止把数组塞到任意大）。默认空数组
            // （v10 `site_banner` 默认同样是空）。
            'site_banner' => ['type' => 'string_list', 'default' => [], 'public' => true, 'max_items' => 20, 'item_max_len' => 500, 'item_required' => true, 'item_url' => true],
        ],
        'lang' => [
            // 缺省值取 config/lang.php 的九语言全集/默认语言，与改造前行为一致
            // （计划「实施修订」第 3 条：该文件的 allow_lang_list 是取值上限，
            // 不再是唯一权威，但缺省值沿用它，不破坏既有行为）。
            'enabled' => ['type' => 'string_list', 'default' => null, 'public' => true],
            'default' => ['type' => 'string', 'default' => null, 'public' => true],
        ],
        // 异步批量写入缓冲的可调参数（2026-09-11 计划「异步批量写入」/
        // 「阶段 2D：前台接口与计数」2D1）。不新增 admin 写端点，沿用本类既有的
        // `GET/PUT /admin/config/buffer`；均不对外公开（`public` 恒 false）。
        'buffer' => [
            'driver'             => ['type' => 'enum', 'default' => 'valkey', 'public' => false, 'options' => ['valkey', 'sync']],
            'interval'           => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'batch_size'         => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1],
            'backlog_multiplier' => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 1],
            // 独立审核第三轮 P3-1：上限 5000——`buffer_flush_log.members`
            // 一行 JSON 存的是这一个 chunk 的全部 member（vod_hits 是纯数字
            // id 字符串，vod_play_fail 是 `<vod_id>:<sid>:<nid>` 复合串），
            // 5000 条在两种 member 格式下都远小于 MySQL 8.4 `json` 列的
            // 存储上限，同时也是一个远超正常刷写批量、留了充分余量的实用
            // 上限，不会反过来限制到正常业务场景。
            'chunk'    => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 5000],
            'max_rows' => ['type' => 'int', 'default' => 50000, 'public' => false, 'min' => 1],
        ],
        // 阶段 5A「搜索服务与前台接口」计划新增，`cache_minutes` 由阶段 5B
        // 「搜索缓存」接上行为。不新增 admin 写端点，沿用本类既有的
        // `GET/PUT /admin/config/search`。全部字段不对外公开——`enabled`
        // 原先标了 `public: true`（意图同 `site` 组「前台需要知道搜索功能
        // 是否开放」），但 `publicSite()` 只读 `SCOPES['site']`，从未真的
        // 消费过 `search` 组的 `public` 标记，前台探测搜索是否开放实际靠
        // 调 `GET /api/search` 直接看 403 `search_disabled`，不依赖这个
        // 标记（阶段 5D-2「查询接入与降级」计划清理，5A 审核 P3 遗留）：
        // 标记与实际消费路径不符是死代码，予以更正，不是新增限制。
        // `cache_minutes`：`vod_search` 结果缓存表的 TTL（分钟），出厂 20160 = v10
        // `app.vod_search_optimise_cache_minutes`（`maccms.php:113`，），见
        // `SearchService::resolveOrderedIds()`/`clearExpiredCache()`。
        // `query_log`（关键词日志开关）由阶段 5C「关键词日志与热搜」计划
        // 接上行为——`true` 时 `SearchService::search()` 才会调用
        // `logFromParam()` 写入 `search_query_log`（异步缓冲，见
        // `SearchQueryLogFlusher`）；`rate_max`/`rate_window` 仍只留键位，
        // 不实现限流（阶段 7 风控）。`suggest_limit` 是 5A 起在
        // `SearchService::suggest()` 里真正生效的字段。
        'search' => [
            'enabled'       => ['type' => 'bool', 'default' => true, 'public' => false],
            'query_log'     => ['type' => 'bool', 'default' => true, 'public' => false],
            'cache_minutes' => ['type' => 'int', 'default' => 20160, 'public' => false, 'min' => 1],
            'suggest_limit' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 1, 'max' => 50],
            'search_len'    => ['type' => 'int', 'default' => 50, 'public' => false, 'min' => 1, 'max' => 500],
            'rate_max'      => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 1],
            'rate_window'   => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'match_vod'     => ['type' => 'string_list', 'default' => ['en', 'sub'], 'public' => false, 'options' => ['en', 'sub', 'tag', 'actor', 'director']],
            'match_art'     => ['type' => 'string_list', 'default' => ['en', 'sub'], 'public' => false, 'options' => ['en', 'sub', 'tag']],
            'match_manga'   => ['type' => 'string_list', 'default' => [], 'public' => false, 'options' => ['en', 'sub', 'tag']],
            'max_length'    => ['type' => 'int', 'default' => 50, 'public' => false, 'min' => 1],
            'timespan'      => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0],
            // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
            // `app.search_verify`，`Base::check_search()` 消费）。默认
            // `false`（保持现状）。开启后 `GET /api/search` 要求请求头
            // `X-Verify-Token` 携带一枚经 `POST /api/verify/check`
            // （`type=search`）签发、仍在有效期内的通行令牌，否则 403
            // `search_verification_required`；令牌本身与图形验证码校验
            // 由 `app\common\service\captcha\VerifyChallengeService` 负责，
            // TTL 见 `captcha.pass_token_ttl_seconds`。
            'verify' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 `app.search_suggest_*` / `search_query_log_dedupe_sec` / `search_hot_cache_sec` / `vod_search_optimise`
            // （`maccms.php:112,121-128`，出厂值照 v10）。下限钳制在读取处照 v10 各自的 `max()`，见 `SearchService`。
            'suggest_min_chars'       => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 1, 'max' => 50],
            'suggest_cache_sec'       => ['type' => 'int', 'default' => 180, 'public' => false, 'min' => 0, 'max' => 86400],
            'suggest_rate_ip'         => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 0, 'max' => 100000],
            'suggest_rate_window_sec' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 86400],
            // ：前台 GET /api/search 按身份限频与同参数短锁。v11 增量（v10 无对应能力），
            // 出厂开启、阈值宽松；0 即关闭。读取方 SearchApiGuard。
            'api_rate_max'         => ['type' => 'int', 'default' => 120, 'public' => false, 'min' => 0, 'max' => 100000],
            'api_rate_window_sec'  => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 86400],
            'api_dedupe_sec'       => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 60],
            'suggest_order'        => ['type' => 'enum', 'default' => 'popular', 'public' => false, 'options' => ['popular', 'id']],
            'query_log_dedupe_sec' => ['type' => 'int', 'default' => 120, 'public' => false, 'min' => 0, 'max' => 86400],
            'hot_cache_sec'        => ['type' => 'int', 'default' => 600, 'public' => false, 'min' => 0, 'max' => 86400],
            'vod_search_optimise'  => ['type' => 'string_list', 'default' => ['frontend', 'collect'], 'public' => false, 'options' => ['frontend', 'collect']],
            // ：热点接口（/api/search、/api/search/suggest、/api/search/hot、/api/events）的
            // **全站**令牌预算，一个桶四条路由共用。v11 运维增量（v10 无对应能力），出厂开启、阈值
            // 宽松（3000 次 / 60 秒 ≈ 50 req/s），只挡异常洪峰；api_global_rate_max=0 关闭。
            // 读取方：ApiGlobalRateLimit；挂载点 HotspotGlobalRateLimit。
            'api_global_rate_max'        => ['type' => 'int', 'default' => 3000, 'public' => false, 'min' => 0, 'max' => 1000000],
            'api_global_rate_window_sec' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 86400],
            // ：v10 `app.wall_filter`（出厂 0）——搜索词回显防墙：1 = 每个字符写成 `&#码点;`，2 = 不回显
            // （v10 `mac_escape_param()`）。读取方：`app\common\util\WallFilter`。
            'wall_filter' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
        ],
        // 阶段 19「前台内容列表页」计划任务包 19T 新增（v10 事实：
        // `app.show`/`app.show_verify`，`Base::check_show()` 消费）。均
        // 不对外公开，与 `search` 组同一套口径。
        //
        // `enabled`：演员/角色/专题/网址/直播列表页与分类页内容列表的总
        // 开关，默认 `true`（v10 `app.show` 默认 `1`），关闭时这些页面
        // 一律 403 `content_list_disabled`（同 `SearchDisabled` 既定
        // "功能被站长主动关闭"口径）。
        //
        // `verify`：开启后要求 `X-Verify-Token` 请求头（或 `verify_token`
        // 查询参数）携带一枚经 `POST /api/verify/check`（`type=show`）
        // 签发、仍在有效期内的通行令牌，否则 403
        // `content_list_verification_required`，默认 `false`（v10
        // `app.show_verify` 默认 `0`，保持现状）；令牌本身与图形验证码
        // 校验由 `app\common\service\captcha\VerifyChallengeService`
        // 负责，TTL 见 `captcha.pass_token_ttl_seconds`。
        'content_list' => [
            'enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            'verify'  => ['type' => 'bool', 'default' => false, 'public' => false],
            // 前台列表按会员组可见分类过滤：开启后前台页面的影片 / 文章 /
            // 漫画列表、分类树与 web 搜索页隐藏当前会员组 `type_rules` 之外的分类（原生 `/api/*` 不受影响，同 v10 只对前台入口生效）。
            'popedom_filter' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 `app.ajax_page`（出厂 0）：`index.php/<模块>/ajax_show|ajax_search|ajax_detail` 片段接口总开关，
            // 关闭时这些接口输出 v10「ajax页功能关闭中」提示（`Base::check_ajax()`）。
            'ajax_page' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：随机排序（`order=rnd`）的候选集窗口，v10 `app.rnd_window_size`（后台无表单，代码兜底 3000）。
            // 候选集超过它时先在随机起点圈这么多个 id 再 `ORDER BY RAND()`；0 = 不圈窗口、直接随机。`ContentListRandom` 消费。
            'rnd_window_size' => ['type' => 'int', 'default' => 3000, 'public' => false, 'min' => 0, 'max' => 1000000],
            // ：原生内容列表端点（`/api/{vods,arts,…}`）的防采集钳制，同 v10 `ajax/data`（页码 1..20、每页 10/20/30）。
            // v10 没有原生列表端点，这是 v11 额外收紧，出厂关闭；`ContentListApiGuard` 消费。
            'api_page_guard' => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 任务包 P1「可见性与投票累加照 v10」新增，`ContentVoteService` 消费。
        // v10 顶踩/评分/评论顶踩是累加计数、只有 30 秒 Cookie 防重复，v11
        // 默认照此（累加 + 同身份同内容同动作 30 秒窗口，窗口放 Valkey）。
        // 下面两项是 v11 早先自加的更严格口径，做成可选配置，均默认关闭
        // （关闭 = v10 行为）。均不对外公开。
        //
        // `unique_voter`：开启后回到「一身份一票、改票替换」——登录用户用
        // `user_record` 去重、游客用 Valkey 键去重，同方向重复提交是幂等
        // 空操作，此时不再套用 30 秒窗口。`rate_limit`：开启后同一身份对
        // 同一内容的同一类动作 5 分钟内最多 20 次，超限 429。
        'vote' => [
            'unique_voter' => ['type' => 'bool', 'default' => false, 'public' => false],
            'rate_limit'   => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 阶段 19C「图形验证码与找回密码」计划新增。图形验证码基础设施
        // （`app\common\service\captcha\CaptchaService`）：字符集/位数/字号/
        // 噪点/干扰线均照 v10 `application/extra/captcha.php` 的默认值
        // 照搬（数字验证码、无噪点、无干扰曲线），做成可调是为了给站长
        // 收紧强度留口子，不代表默认开启更复杂的样式。均不对外公开。
        //
        // `code_set`：验证码字符集合，默认纯数字 `1234567890`（v10
        // `codeSet`）。`length`：验证码位数，默认 4（v10 `length`）。
        // `font_size`：验证码字号（像素），默认 16（v10 `fontSize`）——
        // v11 用 GD 内置位图字体绘制（没有像 v10 think-captcha 那样随镜像
        // 打包 TTF 字体文件，见 `CaptchaService` 类文档「与 v10 的差异」），
        // 本字段实际按比例控制放大倍数，不是字面 TTF 磅值，但语义仍是
        // "数值越大字越大"，站长可调整口径不变。`use_noise`/`use_curve`：
        // 杂点/干扰曲线开关，默认均为 `false`（v10 `useNoise`/`useCurve`
        // 默认值）。
        //
        // `ttl_seconds`：验证码从生成到过期的秒数，默认 1800（v10
        // think-captcha `Captcha` 类默认值 `expire=1800`，`application/
        // extra/captcha.php` 未覆盖这一项，因此是 v10 实际生效值，非本包
        // 臆测的兜底）。校验一次无论对错立即失效（一次性），不等到 TTL。
        //
        // `rate_max`/`rate_window`：`GET /api/captcha` 按来源 IP 的限频
        // 阈值/窗口，v10 无对应项（v10 没有为取图接口单独限流），是 v11
        // 新增的防护，默认 20 次/60 秒，足够正常用户连续换图，同时挡住
        // 用图片生成本身当放大器的滥用。
        //
        // `pass_token_ttl_seconds`：`search`/`gbook`/`comment` 等验证码墙
        // 通过后签发的短时通行令牌有效期（`VerifyChallengeService`），
        // 对应 v10 `Ajax::verify_check()` 写 `session($type.'_verify','1')`
        // 这枚 session 标记的存活时间——v10 未显式覆盖 session 过期时间
        // （随 PHP `session.gc_maxlifetime`/浏览器会话 cookie，量级通常
        // 在半小时到数小时之间，无法照抄出一个精确值），v11 取一个居中的
        // 合理值 3600 秒（1 小时），在契约里明确写出这是 v11 新定的值。
        'captcha' => [
            'code_set'               => ['type' => 'string', 'default' => '1234567890', 'public' => false, 'max' => 64],
            'length'                 => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 1, 'max' => 10],
            'font_size'              => ['type' => 'int', 'default' => 16, 'public' => false, 'min' => 8, 'max' => 48],
            'use_noise'              => ['type' => 'bool', 'default' => false, 'public' => false],
            'use_curve'              => ['type' => 'bool', 'default' => false, 'public' => false],
            'ttl_seconds'            => ['type' => 'int', 'default' => 1800, 'public' => false, 'min' => 60, 'max' => 3600],
            'rate_max'               => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'rate_window'            => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'pass_token_ttl_seconds' => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 60, 'max' => 86400],
        ],
        // 阶段 5D-0「运维与配置骨架」计划新增。Meilisearch 是可选旁路（主路径
        // MySQL LIKE 必须能独立工作），本组只落运维/开关类可调项，均不对外
        // 公开（`public` 恒 false——前台不需要知道后端搜索走的是 Meili 还是
        // MySQL）。鉴权凭据：`.env` 的 `MEILI_MASTER_KEY`（`config/meili.php`）非空时优先；为空时用本组
        // `api_key`，`secret`（`SecretMask`）。
        //
        // `enabled`：功能总开关，默认关闭（新引入的外部依赖，不默认开启）。
        // `host`/`port`：Meili 服务地址，默认指向本机（生产环境按实际部署改）。
        // `timeout`：单次请求超时秒数，默认 8（v10 出厂值，P4 对齐）；v10 无上限，v11 上限 300。
        // `breaker_threshold`/`breaker_cooldown`：熔断阈值/冷却秒数，本批次
        // 只留键位，熔断逻辑本身由 5D-2 实现。
        // `search_only_wd`：是否仅纯关键词搜索才走 Meili（同 v10 语义），
        // 默认开启（更保守，筛选类查询默认落回 MySQL）。
        // `index_prefix`：阶段 5D-1「索引与同步管道」计划新增，见
        // `MeiliIndexNaming` 的索引命名方案——多个 v11 站点共享同一 Meili
        // 集群时用它显式隔离各自的索引，默认空串（单站点场景索引名不带
        // 前缀）。`index_uid`：（v10 `meilisearch.index_uid`），非空时直接用作索引 uid，空串保持上面的命名。
        'meili' => [
            'enabled'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'host'              => ['type' => 'string', 'default' => '127.0.0.1', 'public' => false, 'max' => 255],
            'port'              => ['type' => 'int', 'default' => 7700, 'public' => false, 'min' => 1, 'max' => 65535],
            'timeout'           => ['type' => 'int', 'default' => 8, 'public' => false, 'min' => 1, 'max' => 300],
            'breaker_threshold' => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 100],
            'breaker_cooldown'  => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 3600],
            'search_only_wd'    => ['type' => 'bool', 'default' => true, 'public' => false],
            'index_prefix'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 60],
            // ：v10 `meilisearch.host` 带协议、`ssl_verify`/`sync_on_save` 出厂 '1'（MeilisearchService.php:47-57）。
            'scheme'       => ['type' => 'enum', 'default' => 'http', 'public' => false, 'options' => ['http', 'https']],
            'ssl_verify'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'sync_on_save' => ['type' => 'bool', 'default' => true, 'public' => false],
            'api_key'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'index_uid'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'pattern' => '/^[A-Za-z0-9_-]*$/'],
        ],
        // 阶段 7「用户与账号」计划任务包 7A：v10 全局 `maccms.user.trysee`
        // （分钟，0=关闭）的落点，单片覆盖见 `vod.try_see` 列
        // （`UserAccessService::tryseeMinutes()` 消费）。不对外公开——
        // 试看分钟数只随内容详情响应（`trysee_minutes` 字段），不需要
        // 站点级公开配置探测。
        //
        // 阶段 18「部署编排」计划任务包 18V「配置逐组评估与对齐」第一批
        // （前端缺口 #6「会员互动配置」注册与审核组）新增 6 键，均不对外
        // 公开。原验收方裁定「默认值取 v11 现状」已被 P4「配置出厂默认值对齐
        // v10」取代：出厂默认一律等于 v10 出厂值（迁移后结果与 v10 一致），
        // 见 。
        // `reg_status` 是验收方追加拍板（"v10 怎么做 v11 就怎么做"），其余
        // 5 键随第一批一起落地。
        //
        // `status`/`reg_open`：会员模块与注册总开关，语义在 v10 完全重叠
        // （两个键同时存在、同时生效），这里原样保留两个键名以贴合 v10
        // 字段形状，`UserAuthService::register()` 用 `status && reg_open`
        // 一起判定，任一为 `false` 即 403 `user_registration_disabled`。
        // 默认均为 `true`（现状：随时可注册）。
        //
        // `reg_status`：新注册账号初始状态，`true`＝立即可用（`user.status`
        // 置 1，现状不变），`false`＝待审核（`user.status` 置 0——v11
        // `user.status` 本就是三态 0=待激活/1=正常/2=封禁，"待激活"与 v10
        // "待审核"语义相通，不需要另造第四态）。默认 `true`。置 `false`
        // 时 `UserAuthService::register()` 不签发 token（同 v10 `reg()`
        // 成功后紧接着自动登录、但 `login()` 的 `user_status=1` 查询条件
        // 命中不到刚创建的待审账号、自动登录失败的既有行为——v11 用响应体
        // `pending: true` 显式表达这个状态，不复用错误码硬套一个"失败"
        // 语义，因为账号创建本身是成功的），响应形状变化写进
        // `docs/contracts/openapi.yaml` `/api/auth/register`。待审账号
        // 由管理员经既有 `PUT /admin/users/{id}/status`（或
        // `PUT /admin/users/batch-status`）改成 1 才能登录，`GET
        // /admin/users?status=0` 已支持按此筛选（`AdminUserService`
        // 既有能力，未新增）。
        //
        // `reg_points`：注册赠送积分，默认 `10`（v10 出厂值；`0` 表示不送）。
        // 非零时 `UserAuthService::register()` 经
        // `PointsLedgerService::record()`（`PointsBizTypeRegistry::
        // USER_REGISTER`）在建号的**同一个事务**内发放，`record()` 内部
        // 自带 `Db::transaction()`，与外层事务经 savepoint 嵌套（同
        // `CashService::approve()` 调 `settleFrozen()` 的既有先例），建号
        // 失败（`DuplicateException`）整体回滚、不会发出积分；`0` 时跳过
        // 调用——`record()` 对 `$delta===0` 会抛 `validation_failed`，语义
        // 上"不送积分"本就不该产生一笔台账。
        //
        // `reg_num`：同一 IP 当天注册账号数上限，默认 `1`（v10 出厂值）。
        // `0` 表示不限；非零时按 `user.reg_ip` 列
        // （`created_at` 落在当天 `[今日 00:00, 明日 00:00)` 区间内）计数，
        // 达到上限 429 `user_register_ip_daily_limit_exceeded`。`reg_ip`
        // 的取值必须与既有 `registerRateLimitKey()`/`REGISTER_RATE_LIMIT_*`
        // 限流用的客户端 IP 同源——都是 `Auth::register()` 经
        // `ClientIp::resolve()` 解析后传入的同一个 `$ip` 参数，不另起一套
        // 解析逻辑，与既有限流"可信代理感知"的口径保持一致。已知限制（与
        // v10 同源、非本批新增）：计数走"先查后插"，不加锁，理论上存在
        // 并发窗口，与本类既有的 `REGISTER_RATE_LIMIT_MAX`（Valkey 固定
        // 窗口计数）不同——这里用 DB 计数是因为口径是"当天累计"而非"滑动
        // 窗口"，量级很小（同一 IP 当天注册）时可接受。
        //
        // `filter_words`：用户名过滤词，默认 `['admin','cao','sex','xxx']`
        // （v10 出厂值 `admin,cao,sex,xxx`；置为空数组＝不过滤）。
        // 命中判定为**大小写不敏感**的子串匹配（本批验收口径——v10
        // `User.php::reg()` 原实现是 `str_replace()`，按 PHP 语义是大小写
        // 敏感的，这里刻意收紧成不敏感，不是照搬 v10 原样）；命中即拒绝
        // 注册，复用既有 422 `word_filter_rejected`（同 `WordFilterService`
        // 的错误码语义——"内容因命中过滤词被拒绝"，不为用户名过滤单独开
        // 一个新码）。与 `social.words`/`WordFilterService`（9B/9C/9D，
        // 过滤评论/留言/弹幕正文）是两个独立配置项——用途不同（用户名 vs
        // 内容正文），不合并。
        'user' => [
            'trysee'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1440],
            'status'     => ['type' => 'bool', 'default' => true, 'public' => false],
            'reg_open'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'reg_status' => ['type' => 'bool', 'default' => true, 'public' => false],
            // 外站登录/注册/会员导流 URL：非空时前台入口新开窗跳转。由
            // V10PageContext/ThemeRenderer 写入 `maccms.user_auth_external_url`
            //（不经 `/api/site`）。空串=本站行为。
            'auth_external_url' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 2048],
            'reg_points'        => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0],
            'reg_num'           => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0],
            'filter_words'      => ['type' => 'string_list', 'default' => ['admin', 'cao', 'sex', 'xxx'], 'public' => false],
            // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
            // `user.reg_verify`/`user.login_verify`，`User::register()`/
            // `login()` 消费）。均默认 `false`（v10 出厂 `'0'`）。开启后对应
            // 端点要求请求体携带 `captcha_id`/`captcha_code`，校验失败
            // 422 `captcha_invalid`。`reg_verify` 只约束
            // `POST /api/auth/register`（站内账号密码注册）；OAuth 自动
            // 建号（`app\common\service\oauth\OAuthLoginService::
            // createAccountJoiningRaceIfNeeded()`）走独立的建号路径、不
            // 调用 `UserAuthService::register()`，天然不受本开关影响，
            // 效果等同 v10 `$is_from_3rdparty` 豁免，不需要额外的豁免
            // 代码。
            'reg_verify'   => ['type' => 'bool', 'default' => false, 'public' => false],
            'login_verify' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 任务包 PS「登录/注册限流照 v10」：v10 前台只有「每 IP 每 60 秒最多 10 次登录
            // 尝试」（`api\User::_checkLoginRateLimit()`，注册没有 IP 小时限流）。v11 额外
            // 加的 IP 900 秒 30 次、账号+IP 5 次、纯账号 50 次三个登录维度与「同 IP 1 小时
            // 最多注册 10 次」改为可选：`strict_rate_limit=false`（默认）= v10；打开后回到
            // v11 原有严格口径（成功登录清零账号维度、退还 IP 维度）。读取方 `?? false` 兜底。
            'strict_rate_limit' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 阶段 19「运维支撑与合规收尾」计划任务包 19M「会员头像上传」
            // 新增（v10 事实：`user.portrait_status`/`portrait_size`，
            // `index/controller/User.php::portrait()` 消费）。默认值照抄
            // v10（`application/extra/maccms.php`：`portrait_status='1'`、
            // `portrait_size='100x100'`）。`portrait_size` 沿用 v10 的
            // `"宽x高"` 纯文本格式，不新开专门的类型——`UserPortraitService::
            // parsePortraitSize()` 按同一套 `explode('x', ...)` 语义解析，
            // 缺 `x` 时宽高相同（v10 原样行为），解析失败或越界额外做
            // 1-2000 像素钳制（v10 没有这道钳制，纯 GD 层防炸，见该方法
            // 类文档「与 v10 的差异」）。
            'portrait_status' => ['type' => 'bool', 'default' => true, 'public' => false],
            'portrait_size'   => ['type' => 'string', 'default' => '100x100', 'public' => false, 'max' => 20],
            // 阶段 19「运维支撑与合规收尾」计划任务包 19N「积分购买单条
            // 内容」新增（v10 事实：`vod_points_type`/`art_points_type`/
            // `manga_points_type`，`application/common/controller/All.php`/
            // `application/common.php::mac_content_read_points_amount()`
            // 消费）。三键语义一致。`vod_points_type`/`art_points_type` 默认
            // `true`（v10 出厂值 `'1'`，整片/整篇计费）；`manga_points_type`
            // 默认 `false`（v10 出厂无此键，代码按 `=='1'` 判定即非整篇）。
            // `false`（对应 v10 字符串值 `'0'`）表示按次/按维度独立定价：
            //
            // - `false`（v10 `0`）：vod 的 play/down 各自独立按
            //   `vod_points_play`/`vod_points_down` 定价；art/manga 的
            //   单一 `view` 维度优先取 `points_detail`（非 0 时），否则
            //   回退 `points`——`mac_content_read_points_amount()` 原样
            //   口径，与本仓库改动前的实现**相反**（改动前是
            //   `points` 优先、`points_detail` 回退，是与 v10 默认口径
            //   不一致的既有缺陷，本包顺带纠正，见
            //   `ContentUnlockService::resolvePrice()` 类文档）。
            // - `true`（v10 `1`，出厂默认，"整片/整资源"计费）：vod 的 play/down
            //   改为与详情页共用同一个 `vod_points` 定价（`points_play`/
            //   `points_down` 列被忽略，即使历史遗留非零值也不再生效）；
            //   art/manga 改为只认 `points` 单列，`points_detail` 被忽略
            //   （即使非 0 也不生效）。
            //
            // `manga_points_type` 在 v10 没有出处（v10 无漫画内容类型，
            // 是 admin-ui 为 v11 新增内容类型补的字段），语义与
            // `art_points_type` 保持一致，理由见
            //  第 2904 行裁定
            // 「三个键是同一缺失功能的三个开关，要做就一起做」。
            //
            // 三键只改变"哪一列供价"，不改变 `ContentUnlockService` 既有的
            // 维度粒度（vod 三维度独立购买、art/manga 单一 `view` 维度）
            // ——那是阶段 11「会员变现」计划任务包 11C 已经落地、并被多个
            // 后续任务包（18D mpt、19I-2 分佣）依赖的既有设计，本包不改
            // 动其"是否要拆/合维度"这个决定，只补齐 v10 就有的定价开关，
            // 详见 
            // 「与 v10 的差异」一节。
            'vod_points_type'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'art_points_type'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'manga_points_type' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 阶段 19「运维支撑与合规收尾」计划任务包 19R「注册短信/邮件
            // 验证」新增（v10 事实：`user.reg_phone_sms`/`reg_email_sms`，
            // `User::register()` 消费）。均默认 `false`（对应 v10 `'0'`，
            // 保持现状不变）。二者**互斥**，`reg_phone_sms` 优先——同 v10
            // `if(reg_phone_sms){...} elseif(reg_email_sms){...}`：两者
            // 都开启时只校验手机验证码，不会同时要求手机+邮箱。开启后
            // `POST /api/auth/register` 要求携带对应的
            // `phone`+`sms_code`／`email`+`mail_code`，验证码复用既有
            // `SmsService`/`MailService` 的 `SCENE_REGISTER` 场景；
            // `POST /api/auth/register/code` 发码端点同样受这两个开关
            // 门禁（v11 新增，v10 `send_msg()` 本身不做这层门禁，见
            // 
            // 「与 v10 的差异」#2）。OAuth 自动建号不经过
            // `UserAuthService::register()`，天然豁免，同 `reg_verify`
            // 既定口径。
            'reg_phone_sms' => ['type' => 'bool', 'default' => false, 'public' => false],
            'reg_email_sms' => ['type' => 'bool', 'default' => false, 'public' => false],
            // 验收退回项（v10 事实：`user.email_white_hosts`/
            // `email_black_hosts`，`UserValidate::validateEmail()` 消费，
            // ）：邮箱域名黑白名单，均默认空数组（保持现状，
            // 不限制）。v10 原始存储是"逗号或换行分隔的一段文本"，v11
            // 按仓库既有 `string_list` 类型口径改成字符串数组（类型规范化，
            // 语义不变），逐项即为一个完整域名（`app\common\util\
            // EmailHostPolicy` 消费）。
            //
            // 匹配规则（逐字核实 v10 `UserValidate::validateEmail()` +
            // `formatEmailHostSets()` 源码，非猜测）：
            // - **完整域名精确匹配，不是后缀匹配**——`a@mail.qq.com` 不会
            //   被白名单里的 `qq.com` 命中。
            // - **大小写敏感**——v10 全程未对邮箱域名或配置值做
            //   `strtolower()`，`QQ.com` 与 `qq.com` 是两个不同的值；v11
            //   原样保留这个行为（即使邮箱域名按 RFC 大小写不敏感，这里
            //   是"照抄 v10 行为"而非"修正 v10 缺陷"，已知限制见
            //   `EmailHostPolicy` 类文档）。
            // - 白名单**非空**时，域名必须精确出现在白名单里才放行；
            //   白名单为空则跳过白名单检查。
            // - 黑名单命中即拒绝，与白名单检查**独立生效**（v10 原文
            //   注释"如果黑白名单都填写，策略将同时生效"：先查白名单，
            //   通过后再查黑名单，不是"二选一"）。
            // - 两者都为空数组时放行（默认行为，不改变现状）。
            //
            // 生效入口：v10 实际只在 `send_msg()`/`check_msg()` 里对
            // `ac=email && type in [1,3]`（`bind`/`register`，不含
            // `findpass` 的 `type=2`）触发这段校验（源码
            // `application/common/model/User.php` 两处完全相同的
            // `if ($param['ac'] == 'email' && in_array($param['type'], [1, 3]))`
            // 判断）。v11 注册与绑定都调用同一策略：
            // `UserAuthService::sendRegisterCode()`（channel=email）、
            // `UserAuthService::register()` 的邮箱分支，以及
            // `UserBindService` 的发码与绑定。19C 找回密码
            // （`UserFindPasswordService`）**不接入**——v10 源码明确排除
            // `type=2`，接入找回密码反而是不照抄 v10 行为的擅自扩大范围，
            // 见 
            // 「与 v10 的差异」一节。
            'email_white_hosts' => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 200, 'item_max_len' => 255],
            'email_black_hosts' => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 200, 'item_max_len' => 255],
        ],
        // 阶段 8「采集与数据交换」计划任务包 8B「资源站采集」独立审核第二轮
        // 返工 P1-A/P2-4：名称过滤词与封面同步开关改为站点级全局配置——
        // 不再是每个资源站各自一份（`collect` 表原有的 `filter`/`filter_from`
        // 列按 v10 语义还原为播放源分组过滤，见 `CollectIngestService`）。
        // `filter_vod`/`filter_art`/`filter_manga`：按内容类型分别一份名称
        // 过滤词表，`CollectIngestService::doIngest()` 按 `mid` 读取对应一项，
        // 条目名称命中任意一个词（子串、大小写不敏感）即整条跳过、不入库；
        // 默认空数组＝不过滤。`sync_pic_<类型>`（，v10 `collect.<类型>.pic`，
        // 取代早先的全站 `sync_pic`）：封面异步下载开关，单个资源站的
        // `sync_pic_opt=0`（跟随全局）按条目类型读取对应一项，`1`/`2` 分别恒
        // 开启/关闭，不受本项影响，见 `CollectImageSyncPolicy`。
        // 均不对外公开。
        // 阶段 18M「资源站健康检测」计划 §3.6：自动检测间隔——`hourly_at`
        // 的每小时触发是 `collect:health-check` 命令本身的频率上限，本项
        // 决定"距上次检测至少间隔多久才重新检测"，二者是两件独立的事
        // （见 `app\common\command\CollectHealthCheck` 类文档）。默认 1
        // 小时；1-168（一周）之间，不设更宽的上限——健康检测的意义随间隔
        // 拉长而递减，168 小时已经是"一周才检测一次"，超出没有实际场景。
        'collect' => [
            'filter_vod'   => ['type' => 'string_list', 'default' => ['色戒', '色即是空'], 'public' => false],
            'filter_art'   => ['type' => 'string_list', 'default' => ['无奈的人'], 'public' => false],
            'filter_manga' => ['type' => 'string_list', 'default' => [], 'public' => false],
            //  / #51：旧入口接收与扩展采集的名称过滤词（v10 `collect.<t>.filter`）
            'filter_actor'     => ['type' => 'string_list', 'default' => ['无奈的人'], 'public' => false],
            'filter_role'      => ['type' => 'string_list', 'default' => [], 'public' => false],
            'filter_website'   => ['type' => 'string_list', 'default' => [], 'public' => false],
            'status_actor'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'status_role'      => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'status_website'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'sync_pic_vod'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'sync_pic_art'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'sync_pic_manga'   => ['type' => 'bool', 'default' => false, 'public' => false],
            'sync_pic_actor'   => ['type' => 'bool', 'default' => false, 'public' => false],
            'sync_pic_role'    => ['type' => 'bool', 'default' => false, 'public' => false],
            'sync_pic_website' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：影片地址二次更新规则（v10 `collect.vod.urlrole`，出厂 0）：0=替换 1=合并。站外入库（没有资源站行）使用；
            // 资源站各自的 `collect.urlrole` 列在迁移时已按 v10 这一项写入。
            'urlrole'                     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'health_check_interval_hours' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1, 'max' => 168],
            // ：后台发起的采集翻页间隔秒数（v10 `app.collect_timespan`，出厂 3；0 照 v10 按 3，换算在 `IngestJob`）。
            'page_interval_seconds' => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 3600],
            // 采集分类自动绑定的自定义规则（v10 `collect.vod_type_map`）：每行 `本站分类名=远端分类名`，
            // 自动绑定第二级匹配（精确匹配之后、模糊匹配之前）读取；v10 出厂无此项，默认空。
            'vod_type_map' => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            // ：分类同义词表（v10 `application/extra/type_synonyms.php`，站长可改的文件）。每行
            // `标准名=同义词1,同义词2`；非空时 `TypeMatchService` 用它整表替换内置的 `config/type_synonyms.php`
            // （= v10 出厂表），空串（出厂）用内置表。代码文件不可写（无状态），站长改过的表只能落这里。
            'type_synonyms' => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 20000],
            // （对齐总表 P2-5）：采集入库内容加工，v10 `collect.<类型>.*`（`maccms.php:321-446`），键名沿用 v10 并加类型后缀，出厂值 = v10 出厂值。
            // 本组对 `CollectIngestService` 的所有调用方生效（资源站采集、api.php/receive/*、原生 POST /api/ingest/*、自定义采集发布，v10 同）。
            // 词表：`*words_*` / `thesaurus_*` 是 `旧=新#旧2=新2`，`words_*` 是 `词1#词2#…`，总长度 ≤ 5000 字符、`=` 对数 ≤ 500（防超大词表拖慢每条入库）。
            // 影片（vod）：名称替换 / 随机词 / 同义词 / 播放器 / 地区 / 语言替换、随机初始热度顶踩评分、入库状态、分类词过滤。
            'psename_vod'      => ['type' => 'bool', 'default' => true, 'public' => false],
            'namewords_vod'    => ['type' => 'multiline_string', 'default' => '第1季=第一季#第2季=第二季#第3季=第三季#第4季=第四季', 'public' => false, 'max' => 5000],
            'psernd_vod'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_vod'        => ['type' => 'multiline_string', 'default' => 'aaa#bbb#ccc#ddd#eee', 'public' => false, 'max' => 5000],
            'psesyn_vod'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_vod'    => ['type' => 'multiline_string', 'default' => ' =', 'public' => false, 'max' => 5000],
            'pseplayer_vod'    => ['type' => 'bool', 'default' => false, 'public' => false],
            'playerwords_vod'  => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psearea_vod'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'areawords_vod'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'pselang_vod'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'langwords_vod'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'hits_start_vod'   => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'hits_end_vod'     => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_start_vod' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_vod'   => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'score_vod'        => ['type' => 'bool', 'default' => true, 'public' => false],
            'status_vod'       => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 1],
            'class_filter_vod' => ['type' => 'bool', 'default' => true, 'public' => false],
            // 文章（art）：随机词 / 同义词（只作用于正文）、随机初始热度顶踩评分、入库状态。
            'psernd_art'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_art'        => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psesyn_art'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_art'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'hits_start_art'   => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'hits_end_art'     => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_start_art' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_art'   => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'score_art'        => ['type' => 'bool', 'default' => true, 'public' => false],
            'status_art'       => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 1],
            // ：人物（actor）、角色（role）、网址（website）：随机初始热度顶踩评分、正文随机词 / 同义词（v10 `maccms.php:363-411`）。
            // 资源站采集（`ExtendedContentIngestService`）与 `api.php/receive/*`（`MasterIngestService`）共用（v10 两条入口都调
            // `Collect::actor_data()` 等）。website 的四个区间键 v10 出厂是空串，等于 0（不生效）。
            'hits_start_actor'     => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'hits_end_actor'       => ['type' => 'int', 'default' => 999, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_start_actor'   => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_actor'     => ['type' => 'int', 'default' => 999, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'score_actor'          => ['type' => 'bool', 'default' => false, 'public' => false],
            'psernd_actor'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_actor'          => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psesyn_actor'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_actor'      => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'hits_start_role'      => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'hits_end_role'        => ['type' => 'int', 'default' => 999, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_start_role'    => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_role'      => ['type' => 'int', 'default' => 999, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'score_role'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'psernd_role'          => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_role'           => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psesyn_role'          => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_role'       => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'hits_start_website'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'hits_end_website'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_start_website' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_website'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'score_website'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'psernd_website'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_website'        => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psesyn_website'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_website'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            // 漫画（manga）：v10 入库只应用状态（不应用热度与伪原创），照做。
            'status_manga' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            // ：采集 / 接收入库时条目与库里都没有标签则调官方分词云服务补标签（v10 `collect.vod.tag` / `collect.art.tag`，出厂 0，只有影片与文章）。
            'tag_vod' => ['type' => 'bool', 'default' => false, 'public' => false],
            'tag_art' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：评论外部入库（v10 `collect.comment.*`，`maccms.php:414-425`，出厂 status=0 / updown 1..100 / 无伪原创 / 无过滤词）。
            // 调用方：旧入口 `api.php/receive/comment`（v10 `Collect::comment_data()` 的唯一在用入口）。
            // 词表约束与 vod/art 同（`旧=新#…` 对数 ≤ 500、`词1#词2#…` 条数 < 500）。
            'filter_comment'       => ['type' => 'string_list', 'default' => [], 'public' => false],
            'status_comment'       => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'updown_start_comment' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'updown_end_comment'   => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 0, 'max' => 2000000000],
            'psernd_comment'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'words_comment'        => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
            'psesyn_comment'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'thesaurus_comment'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 5000],
        ],
        // 阶段 8「采集与数据交换」计划任务包 8C「对外供应 + 外部接收」新增：
        // `GET /api/provide/{vod|art|manga}`（对外供应）与
        // `POST /api/ingest/{vod|art|manga}`（外部接收入库）共用一份配置，
        // 按内容类型各出一份同名字段（`_vod`/`_art`/`_manga` 后缀）。均不
        // 对外公开（`public` 恒 false）。
        //
        // `enabled_<t>`：供应总开关，关闭时 `GET /api/provide/<t>` 一律
        // 403 `provide_disabled`（同 `search.enabled`/`SearchDisabled` 口径）。
        // 不设接收侧的开关——接收端"必须鉴权"（见下）已经等价于开关：
        // `ingest_token_<t>` 留空时任何 key 都无法通过 `hash_equals()`，
        // 效果与关闭一致，不重复建一个字段。
        //
        // `auth_<t>`：供应是否要求 `?key=` 匹配 `token_<t>`（可关闭供应
        // 鉴权，计划原文）；关闭时供应端点完全公开。`token_<t>`/
        // `ingest_token_<t>`：供应 key 与接收 key 分开（计划原文），均为
        // `secret`——`GET /admin/config/provide` 读取时由
        // `ConfigService::maskSecrets()` 掩码为占位串，不回显明文（未查到
        // 仓库内既有先例，本类新引入这一处理方式，`PUT` 写入不受影响）。
        // 两者默认空串：`auth_<t>=true` 但 `token_<t>` 未配置时，供应按
        // "任何 key 都不匹配" 处理，同样等价于关闭，不会因为默认空串而
        // 意外放行。
        //
        // `cache_minutes_<t>`：供应响应缓存 TTL（分钟），复用
        // `CacheKey` 的 `vod`/`art`/`manga` 域（内容更新时 `VodService`/
        // `ArtService`/`MangaService` 已有的 `bumpDomain()` 顺带让供应缓存
        // 失效，不需要新开一个缓存域）；`0`＝不缓存。
        //
        // `type_ids_<t>`：分类白名单（本站 `type.id` 的十进制字符串列表，
        // `string_list` 类型没有整数列表可用，读取时统一 `(int)` 转换），
        // 同 v10 `typefilter` 语义——非空时供应结果整体限定在白名单分类内，
        // `t` 查询参数只有落在白名单内（或白名单为空）才生效，否则忽略；
        // 默认空数组＝不限定。
        //
        // `ingest_opt_<t>`：接收入库的新增/更新策略，同
        // `CollectIngestService`/v10 语义：`0`＝
        // 都做 `1`＝只新增 `2`＝只更新。`ingest_inrule_<t>`/`ingest_uprule_<t>`：
        // 接收入库的去重/更新字段门控，字母**按内容类型各一套**，含义与合法
        // 集合见 `CollectRuleLetters` 与 `docs/contracts/admin-collect.md`
        // （本管线直接复用 `CollectIngestService`，不新增规则）；出厂默认＝
        // v10 出厂值（`v10 application/extra/maccms.php:337-339,357-358,441-442`）：
        // vod `inrule=[f,g]`/`uprule=[a]`，art `[b]`/`[a,d]`，manga `[a]`/`[a]`。
        // 这两项同时是「新建采集资源站没带 inrule/uprule 时」的默认来源（v10
        // 规则全站一份）。分类映射不设配置项——
        // 接收端直接在 payload 里给本站 `type_id`，校验存在且模块匹配后
        // 原样透传给 `CollectIngestService`（见 `IngestService`），不需要
        // 像采集资源站那样维护一份远端 id 到本站 id 的绑定表。
        'provide' => [
            'enabled_vod'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'enabled_art'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'enabled_manga' => ['type' => 'bool', 'default' => true, 'public' => false],

            'auth_vod'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'auth_art'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'auth_manga' => ['type' => 'bool', 'default' => true, 'public' => false],

            'token_vod'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            'token_art'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            'token_manga' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],

            'ingest_token_vod'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            'ingest_token_art'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            'ingest_token_manga' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],

            'cache_minutes_vod'   => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 0, 'max' => 1440],
            'cache_minutes_art'   => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 0, 'max' => 1440],
            'cache_minutes_manga' => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 0, 'max' => 1440],

            'type_ids_vod'   => ['type' => 'string_list', 'default' => [], 'public' => false],
            'type_ids_art'   => ['type' => 'string_list', 'default' => [], 'public' => false],
            'type_ids_manga' => ['type' => 'string_list', 'default' => [], 'public' => false],

            'ingest_opt_vod'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'ingest_opt_art'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'ingest_opt_manga' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],

            'ingest_inrule_vod'   => ['type' => 'string_list', 'default' => ['f', 'g'], 'public' => false],
            'ingest_inrule_art'   => ['type' => 'string_list', 'default' => ['b'], 'public' => false],
            'ingest_inrule_manga' => ['type' => 'string_list', 'default' => ['a'], 'public' => false],

            'ingest_uprule_vod'   => ['type' => 'string_list', 'default' => ['a'], 'public' => false],
            'ingest_uprule_art'   => ['type' => 'string_list', 'default' => ['a', 'd'], 'public' => false],
            'ingest_uprule_manga' => ['type' => 'string_list', 'default' => ['a'], 'public' => false],

            // ：旧入口接收 actor/role/website 的入库规则（v10 `collect.<t>.inrule/uprule/status`，
            // 出厂值 `maccms.php:363-426`）。字母含义见 `CollectRuleLetters` 与 admin-collect.md；
            // `ingest_status_<t>` 是新入库的审核状态（0 待审 / 1 已审），请求里的 status 被忽略。
            'ingest_inrule_actor'   => ['type' => 'string_list', 'default' => ['a'], 'public' => false],
            'ingest_inrule_role'    => ['type' => 'string_list', 'default' => ['a'], 'public' => false],
            'ingest_inrule_website' => ['type' => 'string_list', 'default' => ['a'], 'public' => false],

            'ingest_uprule_actor'   => ['type' => 'string_list', 'default' => ['a', 'b', 'c'], 'public' => false],
            'ingest_uprule_role'    => ['type' => 'string_list', 'default' => ['a', 'b', 'c'], 'public' => false],
            'ingest_uprule_website' => ['type' => 'string_list', 'default' => [], 'public' => false],

            // ：评论入库规则（v10 `collect.comment.inrule=,b` / `uprule=,`）。inrule `a` 界面勾选项 `b` 内容相同 `c` 昵称相同；uprule `a` 更新时间。
            'ingest_inrule_comment' => ['type' => 'string_list', 'default' => ['b'], 'public' => false],
            'ingest_uprule_comment' => ['type' => 'string_list', 'default' => [], 'public' => false],

            'ingest_status_actor'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'ingest_status_role'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
            'ingest_status_website' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],
        ],
        // 阶段 19L「v10 旧入口兼容」计划批次一/二：`api.php/*` 等字面量旧地址
        // 兼容层专用配置（
        // §3.7）。键名尽量镜像 v10 原配置路径，方便后续批次的迁移 CLI 逐字段
        // 直接搬运，不需要写语义翻译层。本批（批次一+二）只登记 `provide`/
        // `datafilter` 相关键；`receive_*`/`publicapi_*`/`jwt_*`/
        // `pathinfo_depr`/`url_html_suffix` 留给后续批次（Receive/Timming/
        // Monitor/(b) 类/index.php 反解均不在本批范围内）。均不对外公开。
        //
        // `provide_status_<type>`/`provide_charge_<type>`/`provide_auth_<type>`
        // 六种内容类型各一份，分别镜像 v10 `api.<type>.status`/
        // `api.<type>.charge`/`api.<type>.auth`——`status` 是总开关（关闭时
        // 输出纯文本 `closed`，同 v10）；`charge` 是否启用 IP 白名单；`auth`
        // 是 `#` 分隔的域名/IP 列表（`LegacyProvideService::isDomainAuthorized()`
        // 消费，逻辑照抄 v10 `checkDomainAuth()`）。默认值照 v10 出厂值：
        // `status=true`（默认开放供应）、`charge=false`（默认不启用白名单，
        // 即完全公开）——与 v11 原生 `provide.auth_<type>` 默认 `true` 但
        // `token_<type>` 空串（效果等价关闭）刻意不同：这里复刻的是 v10 的
        // 语义而不是 v11 的语义，两套配置各自独立生效，互不影响。
        //
        // `datafilter_<type>`：出厂 `status=1`（v10 `api.<t>.datafilter` 出厂 `<t>_status=1`，
        // `maccms.php:455-511`； 起供应查询不再硬编码状态过滤，全由它决定）。
        // 站长自定义过滤条件，v10 原值是拼进 SQL
        // `WHERE` 的自由文本（安全隐患），v11 改为受限语法（第 3.2.1 节，
        // `LegacyDataFilterParser`）：只接受列名/比较运算/`IN`/`NOT IN`/
        // `AND`/`OR`/括号/字面量，解析成结构后用查询构造器参数化重建，不
        // 透传原始字符串。保存时（`update()`）对全部 6 个类型的有效值跑一遍
        // 解析器，解析失败 422 并指出具体位置（`assertLegacyDatafilterValid()`）；
        // 只有超级管理员能改这几个字段——校验放在 `app\admin\controller\Config`
        // （需要 `$request->authUser` 判断是否为超级管理员，`ConfigService`
        // 本身不持有管理员身份，见该控制器 `update()` 方法注释）；改动写入
        // 现有的管理员操作审计日志（`app\admin\middleware\AdminAuditLogger`
        // 对全部 PUT/POST/PATCH/DELETE 请求全局生效，本字段不需要额外埋点）。
        //
        // `from_vod`：镜像 v10 `api.vod.from`（仅 vod 支持，`art`/`actor`/
        // `role`/`website`/`manga` 五个方法 v10 从不读取这个参数，同
        // `isend`/`year`/`sort_direction` 三个既有键的范围限定）。语义**不是**
        // 普通的"配了就按配置过滤、没配就不过滤"——v10
        // `application/api/controller/Provide.php:96-97` 逐行核实：这个持久
        // 配置值一旦非空就**恒定生效**，请求参数 `from` 被完全忽略；只有它
        // 为空时，请求参数（长度 ≥2）才会在本次请求内临时生效（不写回持久
        // 配置）。`LegacyProvideService::handle()` 按这个优先级统一算出"本次
        // 请求实际生效值"，同时影响 JSON（`vod_play_from`/`vod_play_url`/
        // `vod_play_server`/`vod_play_note` 按值收窄到匹配的播放分组）与 XML
        // （非 detail 分支 `<dt>` 直接原样输出这个值本身，不是收窄后的
        // `vod_play_from` 字段）两条路径。
        'legacy' => [
            'provide_status_vod'     => ['type' => 'bool', 'default' => true, 'public' => false],
            'provide_status_art'     => ['type' => 'bool', 'default' => true, 'public' => false],
            'provide_status_actor'   => ['type' => 'bool', 'default' => true, 'public' => false],
            'provide_status_role'    => ['type' => 'bool', 'default' => true, 'public' => false],
            'provide_status_website' => ['type' => 'bool', 'default' => true, 'public' => false],
            'provide_status_manga'   => ['type' => 'bool', 'default' => true, 'public' => false],

            'provide_charge_vod'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'provide_charge_art'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'provide_charge_actor'   => ['type' => 'bool', 'default' => false, 'public' => false],
            'provide_charge_role'    => ['type' => 'bool', 'default' => false, 'public' => false],
            'provide_charge_website' => ['type' => 'bool', 'default' => false, 'public' => false],
            'provide_charge_manga'   => ['type' => 'bool', 'default' => false, 'public' => false],

            'provide_auth_vod'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'provide_auth_art'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'provide_auth_actor'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'provide_auth_role'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'provide_auth_website' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'provide_auth_manga'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],

            'datafilter_vod'     => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],
            'datafilter_art'     => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],
            'datafilter_actor'   => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],
            'datafilter_role'    => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],
            'datafilter_website' => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],
            'datafilter_manga'   => ['type' => 'string', 'default' => 'status=1', 'public' => false, 'max' => 500],

            'from_vod' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],

            // （偏离复核 P5）：旧入口供应的分类白名单、每页条数、详情点击三组配置，
            // 镜像 v10 `api.<t>.typefilter`/`api.<t>.pagesize`/`api.vod.detail_inc_hits`。
            // 与原生 `GET /api/provide/*` 的 `provide.type_ids_*` 是两套配置，互不影响。
            // - `typefilter_<t>`：分类 id 十进制串列表（vod/art/actor/website/manga；role 没有分类维度，
            //   不设键）。vod、manga 无条件收窄列表；art、actor、website 只在请求带 `t` 时参与；
            //   五种类型的 `class` 分类列表都按它过滤（`LegacyProvideService`）。
            // - `pagesize_<t>`：默认每页条数（出厂 20，≥1，不设上限，同 v10 `maccms.php:452`）；只有 vod、
            //   manga 允许请求参数 `pagesize` 覆盖（`min(请求值, 100)`）。
            // - `detail_inc_hits`：`ac=detail&ids=<id>` 时自动给影片点击加 1（出厂开，同 v10
            //   `maccms.php:451`），不再读请求参数。
            'typefilter_vod'     => ['type' => 'string_list', 'default' => [], 'public' => false, 'item_digits' => true],
            'typefilter_art'     => ['type' => 'string_list', 'default' => [], 'public' => false, 'item_digits' => true],
            'typefilter_actor'   => ['type' => 'string_list', 'default' => [], 'public' => false, 'item_digits' => true],
            'typefilter_website' => ['type' => 'string_list', 'default' => [], 'public' => false, 'item_digits' => true],
            'typefilter_manga'   => ['type' => 'string_list', 'default' => [], 'public' => false, 'item_digits' => true],

            'pagesize_vod'     => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'pagesize_art'     => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'pagesize_actor'   => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'pagesize_role'    => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'pagesize_website' => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'pagesize_manga'   => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],

            'detail_inc_hits' => ['type' => 'bool', 'default' => true, 'public' => false],

            // ：旧入口供应的图片前缀与整页缓存，镜像 v10 `api.<t>.imgurl`/`api.<t>.cachetime`（`maccms.php:453-512`）。
            // - `imgurl_<t>`：`<t>_pic` 不以 `http`、`//` 开头时拼在前面（`Provide.php:191` 等）；以 `https` 开头时 `mac:` 换成 `https:`
            //   （`Provide.php:986-997`）。出厂 vod `http://img.test.com/`、其余空（= v10 出厂）。校验口径同 `upload.remoteurl`。
            // - `cachetime_<t>`：整页输出缓存秒数，0 不缓存（出厂空 = 0）；内容修改不失效，同 v10。与原生供应的
            //   `provide.cache_minutes_<t>` 是两套配置。
            'imgurl_vod'     => ['type' => 'string', 'default' => 'http://img.test.com/', 'public' => false, 'max' => 200],
            'imgurl_art'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'imgurl_actor'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'imgurl_role'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'imgurl_website' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'imgurl_manga'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],

            'cachetime_vod'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'cachetime_art'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'cachetime_actor'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'cachetime_role'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'cachetime_website' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'cachetime_manga'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],

            // 阶段 19L「v10 旧入口兼容」计划批次三：`api.php/receive/*`
            // 专用（设计 §3.3）。`receive_status` 镜像 v10
            // `interface.status`（总开关，关闭时 `LegacyReceiveService`
            // 输出 `{"code":3001,...}`）——**默认值已按验收方要求核实并
            // 改为 `false`**：本机 v10 检出 `application/extra/maccms.php`
            // 出厂值 `'status' => 0`（关闭），此前误按"接口默认可用更方便
            // 联调"写成 `true`，是没有对照出厂值的臆测，已改正为与 v10
            // 出厂状态一致——旧入口默认关闭，站长需显式开启。
            //
            // `receive_pass` 镜像 v10 `interface.pass`：`?pass=` 用
            // `hash_equals()` 比对，长度 <16 视为未安全配置（即便恰好与
            // 请求相等也拒绝，同 v10 `Receive::__construct()` 判断顺序）。
            // 出厂值（代码默认）为空串；安装/升级时由迁移 `GenerateLegacySecrets`
            // 随机生成 16 位（照 v10 安装器 `interface.pass = mac_get_rndstr(16)`，
            // ，作者 2026-10-08 裁定）。不照抄 v10 源码里的固定串
            // `E4UMURASOGWCLH8C`——v10 自己的安装流程也会把它覆盖成随机值。
            'receive_status'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'receive_pass'             => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],
            'receive_type_map_vod'     => ['type' => 'multiline_string', 'default' => '动作片=动作', 'public' => false, 'max' => 10000],
            'receive_type_map_art'     => ['type' => 'multiline_string', 'default' => '头条=头条', 'public' => false, 'max' => 10000],
            'receive_type_map_actor'   => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000],
            'receive_type_map_website' => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000],
            'receive_type_map_manga'   => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000],
            'receive_type_fuzzy'       => ['type' => 'bool', 'default' => false, 'public' => false],

            // 阶段 19L 计划批次三：`api.php/monitor/cron` 专用。v10
            // `monitor.cron_token` 在 v11 迁移阶段 18S 时被判定"没有对应物、
            // 不搬"（`docs/contracts/admin-monitor.md`「外部 cron 探测」
            // 一节）——那个决定的前提是"v11 不存在外部 cron 驱动机制"，
            // 本批次新增了这个机制（旧入口兼容），因此需要一个独立的新键，
            // 不是"复用一个本来就不存在的既有键"。语义照抄 v10
            // `Monitor::cron()`：token 未配置或短于 16 字符时无条件拒绝
            // （不是"空 token＝放行"），配置齐全时 `hash_equals()` 常量时间
            // 比较，失败一律 403。
            //
            // 默认值：v10 出厂配置数组里没有 `monitor.cron_token`，v10 靠安装器
            // （`application/install/controller/Index.php:340-343`）与升级脚本
            // （`application/data/update/database.php:1483-1486`）在缺失或短于
            // 16 位时补 `mac_get_rndstr(32)`。v11 同样在安装/升级时由迁移
            // `GenerateLegacySecrets` 随机生成 32 位，代码默认值
            // 仍是空串。
            'monitor_cron_token' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],

            // 提前从设计 §3.7/第 8 节批次八挪到本批次登记（键名与默认值不变，
            // 批次八原样消费，不需要再改一次 SCOPES）：协调方线上实测发现
            // 下游采集脚本对 `api.php/provide|receive|timming|monitor/*` 也
            // 会用 ThinkPHP 5 PATHINFO 惯例传参（`/键/值` 成对 + 可选 URL
            // 后缀），`app\api\middleware\LegacyApiPhpDispatch` 因此需要
            // 提前用到这两个键，不能等到批次八的 index.php 反解才引入。
            // `pathinfo_depr`：PATH_INFO 分段分隔符。**默认值已核实**：
            // 本机 v10 检出 `application/extra/maccms.php` 出厂值就是
            // `'pathinfo_depr' => '/'`，与本键默认值一致，不需要改。运行时
            // 若取到空字符串按 `/` 处理（防 `explode('', …)` 抛
            // `ValueError`）。
            //
            // `url_html_suffix`：URL 伪静态后缀。**默认值核实结论：原实现
            // 有误，已改正**——最初误取 ThinkPHP 框架 `convention.php` 的
            // 泛用默认值 `'html'`，但 v10 实际出厂值（本机
            // `application/config.php:86` 核实）是
            // `'html|htm|shtm|shtml|xml'`——**管道分隔的多后缀列表**，
            // 消费方 `thinkphp/library/think/Request.php::path()` 直接把
            // 这个值原样拼进正则 `/\.(<suffix>)$/i` 当作候选分支，不是单一
            // 字面量。已改正默认值并同步改造
            // `LegacyApiPhpDispatch::stripSuffix()`（拆分 `|`、逐段
            // `preg_quote()` 再用 `|` 重新拼接候选分支，而不是把整个字符串
            // 当一个字面量转义——语义等价于 v10 的正则候选写法，只是
            // 逐段转义更安全，不依赖"站长配置里不含正则元字符"这个
            // 假设）。显式设为空字符串时语义仍是"接受任意后缀"（照抄 v10
            // `Request::path()` 对该值为空字符串这一分支的处理，不是
            // "关闭后缀支持"——那是 `false` 才有的语义，字符串类型的配置项
            // 表达不了 `false`，本项目不提供这个变体）。`max` 从 20 提到
            // 50，容纳 v10 出厂值本身（23 字符）与站长自行追加更多后缀。
            'pathinfo_depr'   => ['type' => 'string', 'default' => '/', 'public' => false, 'max' => 1],
            'url_html_suffix' => ['type' => 'string', 'default' => 'html|htm|shtm|shtml|xml', 'public' => false, 'max' => 50],

            // 阶段 19L 计划批次四（(b) 类会员账号与鉴权基础设施，设计
            // §3.7/§4.1/§4.2）：`api.publicapi.*`——挂 `PublicApi` trait 的
            // 27 个 v10 控制器共用的总网关，与 `provide_status_<type>` 等
            // 六份各自独立的开关不同，这里只有一份，对 `User`/`UserPm`
            // （本批次）与后续批次的 G1~G3 全部生效。判断顺序、`closed`
            // 输出、IP 白名单逻辑照抄 `PublicApi::check_config()`/
            // `checkDomainAuth()`（第 4.1 节已逐行核对），与
            // `LegacyProvideService` 共用的 IP 白名单判断已抽成
            // `app\common\util\LegacyDomainAuth`。默认值照 v10 出厂
            // （`application/extra/maccms.php`）：`status=true`（默认开放）、
            // `charge=false`（默认不启用白名单）。
            'publicapi_status' => ['type' => 'bool', 'default' => true, 'public' => false],
            'publicapi_charge' => ['type' => 'bool', 'default' => false, 'public' => false],
            'publicapi_auth'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],

            // `app.api_jwt_*`：v10 会员鉴权两条路径之一（第 4.1/4.2 节）。
            // `jwt_enabled`：总开关，默认 `false`（照抄 v10 出厂值）。
            // `jwt_secret`：HS256 对称密钥，**必须 ≥32 字符才生效**——短于
            // 32 字符视为"未强配置"，`LegacyUserAuthResolver` 据此整条 JWT
            // 路径直接不生效（同 v10 `JwtService::hasStrongSecret()`），
            // 不会退化成"用一个弱密钥签发/校验"。代码默认空串；安装/升级时
            // 由迁移 `GenerateLegacySecrets` 随机生成 32 位（照 v10 安装器
            // `Index.php:216-218`，）。
            // `jwt_ttl`：签发的 JWT 有效期秒数，默认 7200（v10
            // `app.api_jwt_ttl` 出厂值）。
            'jwt_enabled' => ['type' => 'bool', 'default' => false, 'public' => false],
            'jwt_secret'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            // `min`/`max` 照抄 v10 `JwtService::getTtl()` 的钳制区间
            // （300 秒 ~ 30 天），本键的合法取值范围本身就该与 v10 一致，
            // 不是"任意正整数都行"。
            'jwt_ttl' => ['type' => 'int', 'default' => 7200, 'public' => false, 'min' => 300, 'max' => 2592000],
            // ：`app.api_jwt_iss`，`api.php/auth/jwt` 签发令牌的 `iss` 声明（v10 `JwtService::getIss()`：
            // trim 后为空按 `maccms`，读取方 `LegacyUserAuthResolver::issueJwt()` 同样兜底）。验签不检查 `iss`（v10 同）。
            'jwt_iss' => ['type' => 'string', 'default' => 'maccms', 'public' => false, 'max' => 200],

            // 阶段 19L 计划批次五（(b) 类 G1 内容浏览与检索，设计第 16 节）：
            // v10 `application/extra/maccms.php` 的 `app` 分组里有四个键，
            // v11 此前没有对应物，唯一的消费方就是本批次的旧入口兼容层
            // （`api.php/config/get_extra_var`/`get_tpl_config`、
            // `api.php/vod/get_play_info` 的线路排序），因此登记在本组，
            // 键名去掉 `app.` 前缀、其余照抄，默认值照 v10 出厂值：
            // - `player_sort`：v10 `app.player_sort`（出厂 `'1'`）——前台/
            //   API 入口的播放线路是否按播放器排序值重排（`mac_play_list()`
            //   的 `MAC_PLAYER_SORT` 分支）。
            // - `encrypt`：v10 `app.encrypt`（出厂 `'0'`），播放地址加密方式
            //   `0`=不加密/`1`=escape/`2`=base64，v10 只把它下发给前台播放器
            //   脚本，本组同样只存储 + 由 `get_extra_var` 原样下发。
            // - `search_hot`：v10 `app.search_hot`（出厂逗号串，这里存成
            //   字符串数组，同 `OptionsService` 对 `*_extend_*` 的既定做法），
            //   站长手工维护的热门搜索词（与 v11 按关键词日志统计的
            //   `SearchService::hotWords()` 是两回事）。
            // - `extra_var`：v10 `app.extra_var`（"预留参数"页的自定义参数，
            //   每行 `键$$$值`，出厂空串），`get_extra_var` 解析成键值对下发。
            'player_sort' => ['type' => 'bool', 'default' => true, 'public' => false],
            'encrypt'     => ['type' => 'enum', 'default' => '0', 'public' => false, 'options' => ['0', '1', '2']],
            'search_hot'  => ['type' => 'string_list', 'default' => ['变形金刚', '火影忍者', '复仇者联盟', '战狼', '红海行动'], 'public' => false, 'max_items' => 100, 'item_max_len' => 60],
            'extra_var'   => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000],

            // ：v10 `app.browser_junmp`（出厂 `'0'`）——开启后前台页面在微信 / QQ 内置浏览器里显示
            // 「请用浏览器打开」引导页（`BrowserJumpGuard` 中间件，`BrowserJumpService` 判定）。出厂关闭 = v10。
            // 读取方 `?? false` 兜底。键名不照搬 v10 的拼写错误 `junmp`。
            'browser_jump' => ['type' => 'bool', 'default' => false, 'public' => false],

            // ：v10 `rewrite.route`（`route_status=1` 时生效的自定义伪静态规则，每行 `规则 => 控制器/动作`）。
            // 只由迁移步骤 `url_rule_config` 写入，兜底链用它识别 v10 形态的旧地址、转发或 301（`LegacyRewriteLinkResolver`），
            // 出厂空 = 不识别。每项写入时经 `LegacyRewriteRoute::parse()` 校验（变量名白名单、必须含字面量、目标形如 `控制器/动作`）。
            'rewrite_routes' => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 200, 'item_max_len' => 400, 'item_required' => true],
            // ：v10 `rewrite.route_status`（自定义伪静态规则开关）。开启时由规则派生 `url_rule` 模板，v10 兼容模板的地址函数按规则
            // 反向生成；关闭时派生模板改回出厂值、规则保留（照 v10 后台关闭开关不删规则）。入站识别不受开关影响，旧地址照常可达。出厂 false = v10。
            'rewrite_route_status' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 `rewrite.suffix_hide`（伪静态链接把 `.html` 换成 `/`），只作用于由规则生成的链接。出厂 false = v10。
            'rewrite_suffix_hide' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 静态生成路径（`view.<页型>=2` 时的 `path.<页型>`），每项 `页型键 => 路径`，播放类写成 `页型键@view => 路径`。
            // 由迁移写入；兜底链按它同址识别旧静态地址（`LegacyStaticPathResolver`），v10 兼容模板的地址函数按它生成。每项经
            // `LegacyStaticPath::parseEntry()` 校验。出厂空 = 不识别。
            'static_paths' => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 40, 'item_max_len' => 220, 'item_required' => true],
            // ：v10 `path.page_sp`、`path.suffix`（出厂 `_`、`html` = v10）。
            'static_page_sp' => ['type' => 'string', 'default' => '_', 'public' => false, 'max' => 5],
            'static_suffix'  => ['type' => 'string', 'default' => 'html', 'public' => false, 'max' => 10],
        ],
        // 阶段 9「互动与社交」计划任务包 9B「评论」新增，v10 事实第 1 条键名
        // 语义照旧。均不对外公开（`public` 恒 false）——评论功能是否开放、
        // 是否需要登录，前台直接调用评论端点看返回结果即可，不需要
        // `GET /api/site` 提前探测。
        //
        // `status`：评论功能总开关，关闭时前后台全部评论端点一律 403
        // `comment_disabled`（同 `search.enabled`/`provide.enabled_*` 口径）。
        // `audit`：1=先审后放（新评论 `status=0`，需后台批量审核通过才在
        // 前台可见）。`login`：1=必须登录才能评论，游客提交 401；0=允许
        // 游客（存 `name`/`ip` 快照）。`pagesize`：前台评论列表默认
        // `per_page`（未显式传参时使用；仍受通用分页上限 100 约束）。
        // `timespan`：同一来源 IP 两次提交评论的最小间隔秒数（v10 语义，
        // 不区分登录/游客——限流身份恒为来源 IP），`0`＝不限制。
        // `updown_start`/`updown_end`：顶踩开放的小时区间（0-24，
        // `[start, end)` 左闭右开，服务器当前小时数），默认 `0`/`24`
        // 即全天开放；`start >= end` 一律 422 `validation_failed`（独立审核
        // 9B 返工 P2-1：跨字段校验，同 `assertLangConsistent()` 先例，见
        // `update()`/`assertCommentConsistent()`）。
        // `verify`：验证码开关，**本轮预留，当前无效**——验证码基础设施
        // 不在阶段 9 范围内（派单原文），键位保留但不接入任何校验逻辑。
        // `report_max`/`report_window`：`POST /api/comments/{id}/report`
        // 限频阈值/窗口（独立审核 9B 返工 P1-1），见该字段定义处注释。
        'comment' => [
            'status'       => ['type' => 'bool', 'default' => true, 'public' => false],
            'audit'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'login'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'pagesize'     => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100],
            'timespan'     => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 86400],
            'updown_start' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 24],
            'updown_end'   => ['type' => 'int', 'default' => 24, 'public' => false, 'min' => 0, 'max' => 24],
            // 阶段 9B 新增时无验证码基础设施可接，长期"预留字段"（阶段 18V
            // 核对维持现状）；阶段 19C「图形验证码与找回密码」计划补齐
            // 图形验证码基础设施后，本字段收回"预留"状态，`CommentService::
            // create()` 真正消费。默认 `true`（P4 对齐 v10 出厂 `verify='1'`）。
            'verify' => ['type' => 'bool', 'default' => true, 'public' => false],
            // 独立审核 9B 返工 P1-1 新增：`POST /api/comments/{id}/report` 限频
            // 阈值/窗口（`SocialRateLimiter` 域 `comment_report`，身份固定按来源
            // IP，见 `CommentService::report()`）。命名照抄 `search` 域既有的
            // `rate_max`/`rate_window` 组合（本文件 `rate_max`/`rate_window`
            // 先例），不新造命名风格。
            //
            // 任务包 P2a：v10 举报只有按 (身份, 内容 id) 的 86400 秒 Cookie 去重，没有
            // 「同 IP N 秒 M 次」限频，本限频改为可选：`report_max=0`（默认）即关闭；
            // >0 才按来源 IP 在 `report_window` 秒内最多 `report_max` 次。
            'report_max'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'report_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
        ],
        // 阶段 9「互动与社交」计划任务包 9B 新增，`app\common\service\social\
        // WordFilterService` 消费：9C（留言板）/9D（弹幕/聊天室）/9E（私信）
        // 共用同一份词库与命中策略，不各自维护一份。不对外公开。
        //
        // `words`：敏感词表，一个词一个数组元素（前端可用多行文本框每行一词
        // 拆成数组，本组件不关心前端如何编辑，只认数组）。`strategy`：命中后
        // 的处理策略，`reject`＝整段文本拒绝、`replace`＝命中词替换为等长的
        // `*`。不做 v10 的 `thesaurus` 同义词库（v11 取舍第 7 条）。
        'social' => [
            'words'    => ['type' => 'string_list', 'default' => ['www', 'http', 'com', 'net'], 'public' => false],
            'strategy' => ['type' => 'enum', 'default' => 'replace', 'public' => false, 'options' => ['reject', 'replace']],
            // 任务包 PS：默认照 v10（区分大小写、命中处固定替换为 `***`，`str_replace` 语义）；
            // `true` 时回到 v11 早先的不区分大小写、Unicode 安全、等长 `*` 替换。读取方 `?? false` 兜底。
            'strict_match' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 `application/extra/blacks.php` 的 `black_keyword_list`（后台「评论管理 → 黑名单关键字」），
            // 命中即整条拒绝，与上面的替换词表互相独立；评论/弹幕/聊天室/私信生效，留言板不读。出厂 `[]`（v10 出厂空表）。
            // 读取方 `?? []` 兜底，见 `WordFilterService::hitsBlackKeyword()`。
            'black_keywords' => ['type' => 'string_list', 'default' => [], 'public' => false],
            // ：游客昵称是否与正文同口径过敏感词（留言板只过 `words`/`strategy`，评论另查 `black_keywords`，
            // 与各自正文一致）。v10 只过滤正文、不过滤昵称，出厂 `false`＝v10。读取方 `?? false` 兜底，
            // 见 `WordFilterService::filterGuestName()`。会员昵称不经此开关。
            'filter_guest_name' => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 阶段 9「互动与社交」计划任务包 9C「留言板」新增，v10 事实第 4 条键名
        // 语义照旧，均不对外公开。`status`/`audit`/`login`/`pagesize` 与
        // `comment` scope 同义（`GbookService` 照 `CommentService` 的既定
        // 口径消费）。`timespan`：同一来源 IP 两次提交留言的最小间隔秒数，
        // `0`＝不限制（同 `comment.timespan`）。`content_max_len`：留言正文
        // 最长字符数（v10 无此限制； 起出厂 `0`＝不限制、只受列宽约束，>0 时才检查）。上限收紧到 1000
        // ——`gbook.content` 列宽度与 `GbookCreateValidate::$rule['content']`
        // 的 `max:1000` 一致（独立审核 9C 第一轮 P3-1 返工裁定：原上限 5000
        // 会让配 1000 以上的值看起来生效实际被验证器静默封顶）。
        'gbook' => [
            'status'          => ['type' => 'bool', 'default' => true, 'public' => false],
            'audit'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'login'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'pagesize'        => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100],
            'timespan'        => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 86400],
            'content_max_len' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000],
            // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
            // `gbook.verify`，`Gbook::saveData()` 消费）。默认 `true`
            // （P4 对齐 v10 出厂 `verify='1'`）。此前阶段 18V 因验证码基础设施不存在而判定
            // "不补这个字段"，本包补齐图形验证码基础设施后收回该判定，
            // 见 `GbookService::store()`。
            'verify' => ['type' => 'bool', 'default' => true, 'public' => false],
            // 阶段 19L 批次六（v10 旧入口兼容 G2「互动社交」）新增：v10
            // `Gbook::report()` 没有真正的举报计数字段（把 `id` 累加进
            // `gbook_up`，见 §17 偏离说明），v11 补齐真实举报计数时同
            // `comment.report_max`/`report_window` 口径复用（限频domain
            // 固定 `gbook_report`，见 `GbookService::report()`）。
            //
            // 任务包 P2a：v10 举报只有按 (身份, 内容 id) 的 86400 秒 Cookie 去重，没有
            // 「同 IP N 秒 M 次」限频，本限频改为可选：`report_max=0`（默认）即关闭；
            // >0 才按来源 IP 在 `report_window` 秒内最多 `report_max` 次。
            'report_max'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'report_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            // ：管理员回复留言时给登录会员作者发 `gbook.reply` 站内通知。v10 没有这个能力，
            // 出厂 `false`＝v10 行为，见 `GbookService::notifyReply()`。
            'reply_notify' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：旧入口 `api.php/gbook/submit` 开关。该入口照 v10 不看 `status`、不校验验证码，
            // 站长开验证码或关留言后机器人仍可从这里写入；关掉本开关即一律拒绝（1006）。出厂 `true`＝v10 行为，
            // 见 `GbookService::store()`。
            'legacy_submit' => ['type' => 'bool', 'default' => true, 'public' => false],
        ],
        // 阶段 9「互动与社交」任务包 9A「SSE 基础设施」新增：`GET /api/sse/stream`
        // 的总开关与容量上限，均不对外公开（前台不需要探测这些运维参数，
        // 探测不到就是探测不到，不经这个接口暴露）。见
        // `app\common\service\sse\SseHub`、`docs/contracts/sse.md`。
        //
        // `enabled`：总开关，关闭时端点一律 403 `sse_disabled`（同
        // `search.enabled`/`SearchDisabled` 口径）。
        // `max_connections`：单节点并发 SSE 连接数上限（规范第五章「集群下的
        // 要求」——classic 模式每条长连接占一个请求处理单元，必须实配，不
        // 能指望运行时兜底）；达到上限时新连接 503
        // `sse_connection_limit_exceeded`。计数器实现见
        // `SseConnectionLimiter`（Valkey 有序集合 + 租约 TTL，不是裸
        // INCR/DECR，进程异常退出时租约到期自动回收，不需要显式 DECR）。
        // `max_lifetime_sec`：单连接最长存活秒数，到点服务端主动结束响应，
        // 客户端按 SSE 规范自动重连。
        // `window_size`：`EventWindow` 每频道保留的最近事件条数（超出的
        // 部分滚出窗口，续传时用 `trim` 标记判断是否需要客户端回落全量
        // 拉取，见 `docs/contracts/sse.md`）。
        // `window_ttl_sec`：窗口三组 Valkey key（索引/数据/滚出标记）的
        // 过期时间，频道连续这么久没有新事件即视为「冷」，窗口整体过期
        // 回收（窗口是缓存性质、可丢，权威数据仍在 MySQL，见任务包 9A
        // 说明）。
        // `heartbeat_sec`：无事件时的心跳注释帧（`: hb`）发送间隔，防止
        // 中间设备因长时间无数据掐断连接。
        'sse' => [
            'enabled'          => ['type' => 'bool', 'default' => true, 'public' => false],
            'max_connections'  => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 100000],
            'max_lifetime_sec' => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 30, 'max' => 86400],
            'window_size'      => ['type' => 'int', 'default' => 200, 'public' => false, 'min' => 1, 'max' => 10000],
            'window_ttl_sec'   => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 60, 'max' => 604800],
            'heartbeat_sec'    => ['type' => 'int', 'default' => 15, 'public' => false, 'min' => 1, 'max' => 300],
        ],
        // 阶段 9「互动与社交」计划任务包 9E「关注 + 私信 + 动态流」新增。
        // 均不对外公开（`public` 恒 false）——私信功能是否开放、限频阈值等
        // 运维参数不需要 `GET /api/site` 提前探测。
        //
        // `enabled`：私信功能总开关，关闭时 `POST /api/pm/messages` 等全部
        // 私信端点一律 403 `pm_disabled`（同 `comment.status`/
        // `search.enabled` 口径）。`rate_max`/`rate_window`：发送限频
        // （`app\common\service\social\SocialRateLimiter` 域 `pm_send`，身份
        // 固定按发信人 `user_id`——私信恒要求登录，不存在游客身份，与评论
        // 按来源 IP 限频的口径不同）。`pagesize`：会话列表/会话消息列表的
        // 默认 `per_page`（未显式传参时使用，仍受通用分页上限 100 约束）。
        //
        // ：限频出厂值照 v10（`api/controller/UserPm.php` 同一会员 3 秒 1 次）；`allow_stranger`：
        // 出厂 false = v10 只允许互关会员之间私信，打开后沿用 v11 原有规则（收件人可在个人设置里拒收陌生人）。
        'pm' => [
            'enabled'        => ['type' => 'bool', 'default' => true, 'public' => false],
            'rate_max'       => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1],
            'rate_window'    => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1],
            'pagesize'       => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100],
            'allow_stranger' => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 阶段 9「互动与社交」计划任务包 9C「分享」新增，均不对外公开。
        // `timespan`：同一来源身份（登录用户 id 或游客 IP）两次分享请求的
        // 最小间隔秒数，限的是「请求频率」，与「按天去重是否已分享过」是
        // 两回事（见 `ShareService::store()`）；`0`＝不限制。出厂 3 秒 = v10
        // `Share::record()` 的 `_rateCheck(..., 3)`（P2c D54）。
        'share' => [
            'timespan' => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 86400],
        ],
        // 阶段 19L-5 批次六 Follow 兼容层新增（D52：补回 v10 `follow`/
        // `unfollow` 各自的 3 秒 `_rateCheck()` 限流，`FollowService` 原生
        // 与兼容层共用）。v10 硬编码窗口 3 秒，这里做成可配置但默认值照抄。
        'follow' => [
            'timespan' => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 86400],
        ],
        // 阶段 9「互动与社交」计划任务包 9D「弹幕 + 聊天室」新增，均不对外公开。
        //
        // `status`：总开关，关闭时全部弹幕端点 403 `danmaku_disabled`。
        // `audit`：`true`=先审后放，新弹幕 `status=0`（不出现在
        // `GET /api/danmaku`/`GET /api/danmaku/dplayer`），需后台审核通过
        // 才可见；`false`=立即可见（同 `comment.audit` 口径）。
        // `login`：`true`=必须登录才能发送弹幕，游客提交 401；`false`=允许
        // 游客（存 `user_name`/`ip` 快照）。v10 弹幕恒要求登录（v10 事实第 5
        // 条），本批派单明确要求把「游客是否可发」做成可调配置，属于对计划
        // 正文 v11 取舍第 13 条的显式偏离，见交付报告「设计取舍」。
        // `timespan`：发送弹幕的限频窗口秒数，`0`＝不限制（v10 固定 5 秒，
        // 见事实第 5 条，这里改为可调）。限频身份见 `DanmakuService::send()`
        // 文档（登录会员按 `user_id`，游客按来源 IP，`ClientIdentity` 既有
        // 口径，不同于 `CommentService` 固定按 IP——差异原因见交付报告）。
        // `max_length`：弹幕正文长度上限（字符数），不得超过 `danmaku.text`
        // 列宽度 200。
        // `pull_limit_default`/`pull_limit_max`：`GET /api/danmaku` 未显式
        // 传 `limit` 时的默认拉取条数 / 显式传参时的硬上限（v10 事实第 5 条：
        // 默认 1000、上限 2000）。`default > max` 一律 422 `validation_failed`
        // （9D 独立审核 P3-1 返工，见 `assertMinMaxConsistent()`）。
        // `report_max`/`report_window`：可选的「同一来源 IP 举报限频」阈值/窗口
        // （独立审核 9B 返工 P1-1 引入；P2b 起出厂 `report_max=0` = 关闭 =
        // v10 无此限流，v10 只有「同一会员对同一弹幕 24 小时只计一次」的去重，
        // 该去重恒开、不可配）。`0` 视为不限制。
        'danmaku' => [
            'status'             => ['type' => 'bool', 'default' => true, 'public' => false],
            'audit'              => ['type' => 'bool', 'default' => false, 'public' => false],
            'login'              => ['type' => 'bool', 'default' => true, 'public' => false],
            'timespan'           => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 0, 'max' => 86400],
            'max_length'         => ['type' => 'int', 'default' => 200, 'public' => false, 'min' => 1, 'max' => 200],
            'pull_limit_default' => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 1, 'max' => 2000],
            'pull_limit_max'     => ['type' => 'int', 'default' => 2000, 'public' => false, 'min' => 1, 'max' => 2000],
            'report_max'         => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'report_window'      => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
        ],
        // 阶段 9「互动与社交」计划任务包 9D「弹幕 + 聊天室」新增，均不对外公开。
        //
        // `status`：总开关，关闭时全部聊天室端点 403 `chatroom_disabled`。
        // `login`：同 `danmaku.login`，`false`=允许游客发言（存 `user_name`/
        // `ip` 快照，但游客无法被 `mute()` 禁言——禁言按 `user_id` 记录，见
        // `ChatroomService::mute()` 文档）。
        // `timespan`：发送消息的限频窗口秒数（v10 事实第 6 条只有"读取限频"
        // 的具体数字，SSE 取代轮询后读取限频随之去掉——v11 取舍第 1 条——
        // 发送限频数值由本任务包实现者裁定），`0`＝不限制，身份口径同
        // `danmaku.timespan`。
        // `max_length`：消息正文长度上限（字符数），不得超过
        // `chat_message.content` 列宽度 500。
        // `history_limit_default`/`history_limit_max`：`GET /api/chatroom/messages`
        // （`after_id` 兜底拉取）未显式传 `limit` 时的默认条数 / 硬上限（v10
        // 事实第 6 条：默认 50、上限 100）。`default > max` 一律 422
        // `validation_failed`（9D 独立审核 P3-1 返工，见 `assertMinMaxConsistent()`）。
        // `retain_days`：消息保留天数，超过的历史消息由
        // `php think chatroom:clean` 命令清理（建议加入 scheduler，见
        // `docs/contracts/admin-chatroom.md`），`0`＝不自动清理。
        // `report_max`/`report_window`：可选的举报 IP 限频，同 `danmaku` 组
        // （出厂 `report_max=0` = 关闭；v10 去重恒开、不可配）。
        // `read_timespan`：`GET /api/chatroom/messages` 读取限流窗口秒数
        // （身份同发送限频口径：会员按 id、游客按 IP），`0`＝不限制（出厂，
        // 原生端点走 SSE）；v10 旧入口 `get_list` 固定 2 秒（登录）/3 秒（游客），
        // 由旧入口显式传窗口，不读本键（P2b U7）。
        // `mute_default_minutes`：`POST /admin/chatroom/mute` 未显式传
        // `minutes` 时的默认禁言时长。
        'chatroom' => [
            'status'                => ['type' => 'bool', 'default' => true, 'public' => false],
            'login'                 => ['type' => 'bool', 'default' => true, 'public' => false],
            'timespan'              => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 0, 'max' => 86400],
            'max_length'            => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 500],
            'history_limit_default' => ['type' => 'int', 'default' => 50, 'public' => false, 'min' => 1, 'max' => 100],
            'history_limit_max'     => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 1, 'max' => 100],
            'retain_days'           => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 3650],
            'report_max'            => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'report_window'         => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'read_timespan'         => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 86400],
            'mute_default_minutes'  => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 43200],
        ],
        // 阶段 10「通知体系」计划任务包 10A「站内通知 + 已读记录」新增。
        // `enabled`：总开关，关闭后前台读接口一律 403 `notify_disabled`（后台
        // 发送/管理不受影响，同 `comment.status` 只挡前台读写的口径）。
        // `pagesize`：`GET /api/notifications` 未显式传 `per_page` 时的默认
        // 分页大小。`unread_cache_ttl`：未读数 Valkey 缓存 TTL（秒）——「标记
        // 已读」路径会精确失效、不依赖这个 TTL 自然过期，但 `broadcast()`
        // 新增广播不主动使已缓存的未读数失效（独立审核 10A 返工 P2-1，详见
        // `docs/contracts/api-notify.md`「已知限制」），广播路径下的滞后就是
        // 完整一个 TTL。
        // `retain_days`：`php think notify:prune --days=N` 未显式传 `--days`
        // 时的默认保留天数，`0`＝不自动清理。
        // `broadcast_rate_max`/`broadcast_rate_window`：`POST /admin/notifications`
        // 发广播（`user_id=0`）限频阈值/窗口（`SocialRateLimiter` 域
        // `notify_broadcast`，身份按发起管理员 id），防止误触发/连点刷广播；
        // 定向通知不受此限。
        // `mark_read_rate_max`/`mark_read_rate_window`：独立审核 10A 返工
        // P2-3 新增——`POST /api/notifications/{id}/read`（域
        // `notify_mark_read`）与 `POST /api/notifications/read-all`（域
        // `notify_read_all`）各自的限频阈值/窗口，身份按会员 id，两个域配额
        // 互不影响；任一 `<=0` 视为不限制（同 `SocialRateLimiter::assert()`
        // 既有口径）。`read-all` 每次都要 `SELECT` 该会员尚未读过的全部广播
        // id 再 `insertAll`，本限频主要防的是这条查询被高频触发。
        'notify' => [
            'enabled'               => ['type' => 'bool', 'default' => true, 'public' => false],
            'pagesize'              => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100],
            'unread_cache_ttl'      => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 86400],
            'retain_days'           => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 0, 'max' => 3650],
            'broadcast_rate_max'    => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1],
            'broadcast_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'mark_read_rate_max'    => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0],
            'mark_read_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 0],
        ],
        // 阶段 11「会员变现」计划任务包 11A「积分体系与流水台账」新增，均不
        // 对外公开。各业务类型（`admin_adjust` 之外，11B 签到/任务、11C
        // 储值/卡密等）的默认积分值属于该业务类型自身的实现细节，随各任务
        // 包代码一起声明在 `PointsBizTypeRegistry`（或各自 Service），不是
        // 站长可调的运行时配置，因此本组只放确实需要站长在运行期调整的
        // 数值——单次调账上限、调账限频、流水查询的时间跨度上限、流水
        // 保留期。
        //
        // `admin_adjust_max`：`POST /admin/users/:id/points/adjust` 单次
        // `|delta|` 的绝对值上限，超过 422 `validation_failed`。
        // `admin_adjust_rate_max`/`admin_adjust_rate_window`：同一管理员
        // 调账的限频阈值/窗口秒数，复用 `SocialRateLimiter`（domain
        // `points_admin_adjust`，identity `admin:<id>`）。
        // `query_range_max_days`：`GET /api/user/points/ledger`、
        // `GET /admin/points/ledger`、`GET /admin/users/:id/points/ledger`
        // 同时传 `start_date`+`end_date` 时，两者间隔的天数上限（含首尾两
        // 天），超过 422——`points_log` 只有 `(user_id, created_at)`/
        // `(biz_type, created_at)` 两个复合索引，不设上限等于放行任意范围
        // 的全表区间扫描。
        // `ledger_retention_days`：流水保留天数声明位，`0`＝不清理；11A
        // 只登记这个配置键供站长查看/预设，实际清理任务（`php think
        // points:clean-ledger` 之类）留给后续任务包按需实现（登记不等于
        // 实现，见交付报告）。
        'points' => [
            'admin_adjust_max'         => ['type' => 'int', 'default' => 100000, 'public' => false, 'min' => 1],
            'admin_adjust_rate_max'    => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1],
            'admin_adjust_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'query_range_max_days'     => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 1, 'max' => 3650],
            'ledger_retention_days'    => ['type' => 'int', 'default' => 365, 'public' => false, 'min' => 0, 'max' => 3650],
        ],
        // 阶段 10「通知体系」计划任务包 10B「邮件通道」新增，均不对外公开。
        //
        // `driver`：`MailDriverRegistry` 显式登记的驱动代码，当前只有
        // `smtp`；未登记的值 422 `mail_driver_invalid`（`update()` 里跨字段
        // 校验，见 `assertMailDriverRegistered()`）。
        // `host`/`port`/`encryption`/`username`/`password`：SMTP 连接参数，
        // `password` 标记 `secret`（`SecretMask`，8C/8E 既定口径）。`host`
        // 保存前必须过 `MailHostGuard`（复用 `SsrfGuard`）——命中私网/回环/
        // 链路本地/保留地址一律 422 `mail_host_blocked`，见
        // `assertMailHostAllowed()`。`encryption` 取值 `''`(明文)/`ssl`/`tls`。
        // `from_address`/`from_name`：信封发件地址与展示名。
        // `verify_code_rate_max`/`verify_code_rate_window`：同一收件地址请求
        // 验证码的限频（`SocialRateLimiter` 域 `mail_verify_code`）。
        // `verify_code_ttl_seconds`：验证码有效期。`verify_code_max_attempts`：
        // 错误尝试上限，达到即作废（`MailService::verifyCode()`）。
        // `hourly_limit`：全站每小时发信量上限（`SocialRateLimiter` 域
        // `mail_hourly`，身份固定 `global`），超限时验证码请求端 429、通知
        // 邮件副本静默跳过（不是关键路径，见 `NotifyMailBridge`）。
        // `template_override_enabled`：模板总开关，`false` 时下面几个
        // `template_*` 字段即使非空也被忽略，一律使用内置 `lang()` 译文
        // （9 语言，见 `app/lang/*.php` 的 `mail.*` key）；`true` 且对应字段
        // 非空时使用站长自定义文案。占位符是**白名单**替换（`strtr()`，不是
        // 表达式求值），未在允许列表内的 `{xxx}` 原样保留、不做任何处理，
        // 见 `MailTemplateRenderer`。
        // `unsubscribe_secret`：退订令牌 HMAC 签名密钥，`secret` 字段，默认
        // 空串——首次签发令牌时如果为空会自动生成一个随机值并写回配置
        // （`MailUnsubscribeTokenService::secret()`），不需要站长手工填写。
        // `test_rate_max`/`test_rate_window`：`POST /admin/config/mail/test`
        // 连通性测试限频（`SocialRateLimiter` 域 `mail_config_test`，身份按
        // 管理员 id）。
        'mail' => [
            // `type=>string` 而非 `enum`：合法驱动集合的唯一权威是
            // `MailDriverRegistry::isRegistered()`（`update()` 里的
            // `assertMailDriverRegistered()` 校验，422 `mail_driver_invalid`），
            // 不在这里另开一份 `options` 列表——两处各写一份必然漂移（同
            // `SsrfGuard` 不重复维护两份 CIDR 表的理由）。
            // ：`encryption=auto` = 服务器宣告 STARTTLS 才升级（v10 PHPMailer `SMTPAutoTLS`）；出厂照 v10 `secure='tsl'` 取 `auto`。
            'driver'     => ['type' => 'string', 'default' => 'smtp', 'public' => false, 'max' => 20],
            'host'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'port'       => ['type' => 'int', 'default' => 587, 'public' => false, 'min' => 1, 'max' => 65535],
            'encryption' => ['type' => 'enum', 'default' => 'auto', 'public' => false, 'options' => ['', 'ssl', 'tls', 'auto']],
            'username'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 150],
            'password'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],

            'from_address' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 150],
            'from_name'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],

            'verify_code_rate_max'     => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1],
            'verify_code_rate_window'  => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'verify_code_ttl_seconds'  => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 60, 'max' => 3600],
            'verify_code_max_attempts' => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 20],

            'hourly_limit' => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1],

            'template_override_enabled'             => ['type' => 'bool', 'default' => false, 'public' => false],
            'template_verify_register_subject'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'template_verify_register_body'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],
            'template_verify_find_password_subject' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'template_verify_find_password_body'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],
            // 阶段 19U「前台会员中心」计划新增：绑定邮箱验证码模板，
            // 与上面两组同一套 `template_override_enabled` 总开关。
            'template_verify_bind_subject' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'template_verify_bind_body'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],
            'template_notify_copy_subject' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'template_notify_copy_body'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],

            'unsubscribe_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],

            'test_rate_max'    => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1],
            'test_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],

            // ：照 v10 `System.php:15-41` 与 `maccms.php:35,38-39`。`test_to` 是后台测试邮件的收件地址（请求体没给 `to` 时用它）；
            // 测试邮件模板与 v10 一样不受 `template_override_enabled` 控制，某一项为空串时回落内置文案。占位符 `{site_name}`、
            // `{code}`（随机 6 位数字）、`{ttl_minutes}`；出厂值是 v10 出厂模板换成 v11 占位符写法。
            'test_to'               => ['type' => 'string', 'default' => 'test@qq.com', 'public' => false, 'max' => 150],
            'template_test_subject' => ['type' => 'string', 'default' => '【{site_name}】测试邮件标题', 'public' => false, 'max' => 200],
            'template_test_body'    => ['type' => 'string', 'default' => '【{site_name}】当您看到这封邮件说明邮件配置正确了！感谢支持开源程序！', 'public' => false, 'max' => 2000],
        ],

        // 阶段 10「通知体系」计划任务包 10D「Web Push」：VAPID 密钥与批次
        // 投递参数。`vapid_private_key` 是 PEM 格式的 EC（prime256v1）私钥，
        // 标记 `secret`——`getForAdmin()` 掩码回显、占位串回写不覆盖真实值
        // （同 `provide.token_*` 既有口径）。`vapid_public_key` 是配套公钥的
        // 原始未压缩点（65 字节）base64url 编码，用于 VAPID JWT 的 `k` 头与
        // 未来前端 `PushManager.subscribe()` 的 `applicationServerKey`（本批
        // 不接前端，仅经 `GET /admin/config/webpush` 回显）。两把钥匙由站长
        // 用标准工具（如 `openssl ecparam -genkey -name prime256v1 -noout`）
        // 生成后配对填入，本类不做"私钥/公钥是否匹配"的交叉校验——同 mail/sms
        // 驱动凭据的既定口径，站长自己保证配对正确。
        // `enabled`：推送总开关，照 v10 `push.enable`（出厂 0，`install/controller/Index.php:349-353`）。
        // 推送就绪 = 开关打开且公钥非空（v10 `PushDispatcher::isReady()`）；关闭时订阅接口拒绝、批次不派发，密钥保留。
        'webpush' => [
            'enabled'               => ['type' => 'bool', 'default' => false, 'public' => false],
            'vapid_public_key'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'vapid_private_key'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 1000, 'secret' => true],
            'vapid_subject'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'batch_size'            => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 500],
            'stuck_timeout_seconds' => ['type' => 'int', 'default' => 1800, 'public' => false, 'min' => 60, 'max' => 86400],
            // 独立审核第二轮 P1 返工：POST /api/push/subscribe 不需要登录，
            // 同一来源 IP 固定窗口内只放行 1 次订阅请求（`SocialRateLimiter`，
            // 域 `push_subscribe`），同 `gbook.timespan`/`chatroom.timespan`
            // 既定口径——0 表示不限制。
            'subscribe_timespan' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 86400],
        ],
        // 阶段 10「通知体系」计划任务包 10C「短信通道」新增，均不对外公开，
        // 结构照抄同阶段 10B `mail` scope 的既定分工。
        //
        // `driver`：`SmsDriverRegistry` 显式登记的驱动代码，当前有 `aliyun`/
        // `tencent`/`tencent_v5`；未登记的值 422 `sms_driver_invalid`（`update()` 里跨字段
        // 校验，见 `assertSmsDriverRegistered()`）。不在这里另开一份 `options`
        // 列表——同 `mail.driver` 的理由，唯一权威是
        // `SmsDriverRegistry::isRegistered()`。
        // `access_key_id`/`access_key_secret`：两个驱动共用同一套凭据字段形状
        // （阿里云 `AccessKeyId`+`AccessKeySecret`、腾讯云 `SecretId`+
        // `SecretKey`，结构上是同一种"公钥+私钥"凭据对），`access_key_secret`
        // 标记 `secret`（`SecretMask`，8C/8E/10B 既定口径）。
        // `app_id`：仅腾讯云用到（`SmsSdkAppId`），阿里云驱动忽略该字段；不是
        // 密钥，不标记 `secret`。
        // `sign_name`：短信签名（两个驱动都要求，控制台侧需报备）。
        // `template_code_register`/`template_code_bind`/`template_code_find_password`：
        // 三类场景各自的服务商模板 code（对齐 v10 `tpl_code_reg`/`tpl_code_bind`/
        // `tpl_code_findpass`）——短信模板正文本身登记在服务商控制台，这里只存
        // 模板 code，不像 `mail` scope 那样在本地存 subject/body 全文。
        // `verify_code_rate_max`/`verify_code_rate_window`：同一收件手机号请求
        // 验证码的限频（`SocialRateLimiter` 域 `sms_verify_code`）。
        // `verify_code_ttl_seconds`：验证码有效期。`verify_code_max_attempts`：
        // 错误尝试上限，达到即作废（`SmsService::verifyCode()`）。
        // `hourly_limit`：全站每小时发短信量上限（`SocialRateLimiter` 域
        // `sms_hourly`，身份固定 `global`）。
        // `test_rate_max`/`test_rate_window`：阶段 13 任务包 13C 新增，
        // `POST /admin/config/sms/test` 连通性测试限频（`SocialRateLimiter`
        // 域 `sms_config_test`，身份按管理员 id）——`admin-sms.md` 原先记录
        // 的"范围取舍：不做连通性测试端点"由本包补齐，直接复用
        // `SmsService::deliver()` 同款驱动解析与凭据组装逻辑，只是不入队、
        // 同步返回结果，见 `SmsService::testConnection()`。
        'sms' => [
            // ：空串 = 未启用（v10 出厂 `sms.type=''`，`mac_send_sms()` 直接返回 9005）。
            'driver'            => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 20],
            'access_key_id'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'access_key_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'app_id'            => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 32],
            // ：腾讯云旧版接口（`tencent_v5`）的 AppKey，与 `app_id` 配对签名（v10 `sms.qcloud.appkey`）。
            'tencent_v5_appkey' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'sign_name'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 20],

            'template_code_register'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'template_code_bind'          => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'template_code_find_password' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],

            'verify_code_rate_max'     => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1],
            'verify_code_rate_window'  => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'verify_code_ttl_seconds'  => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 60, 'max' => 3600],
            'verify_code_max_attempts' => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 20],

            'hourly_limit' => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1],

            // 阶段 13「系统设置与外部整合」任务包 13C 新增：
            // `POST /admin/config/sms/test` 连通性测试限频（`SocialRateLimiter`
            // 域 `sms_config_test`，身份按管理员 id），字段语义与作用位置
            // 均同 `mail.test_rate_max`/`test_rate_window`。
            'test_rate_max'    => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1],
            'test_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
        ],

        // 阶段 16「AI 与数据分析」计划任务包 16C「AI 基础设施」新增，均不
        // 对外公开。字段覆盖驱动选择、端点、密钥、模型、超时、三重上限
        // （v11 取舍 2）、提示词模板与版本（v11 取舍 3）。
        //
        // `driver`：`AiDriverRegistry` 显式登记的驱动代码，当前只有
        // `openai_compatible`；未登记的值 422 `ai_driver_invalid`（`update()`
        // 里的跨字段校验，见 `assertAiDriverRegistered()`）——同
        // `mail.driver`/`sms.driver` 的既定思路，`type=>string` 而非
        // `enum`，唯一权威是 `AiDriverRegistry::isRegistered()`，不在这里
        // 另开一份 `options` 列表。
        // `endpoint`：AI 服务商的 HTTP 接口地址，保存前经 SSRF 静态校验
        // （`SafeHttpClient::assertNotObviouslyBlocked()`，字面量私网/回环/
        // 保留地址一律拒绝；域名解析到私网属于运行期变化，交给真正调用时
        // 的 `SafeHttpClient::validateForSend()` 复检，同 `mail.host` 的
        // 既定分工）。
        // `secret`：AI 服务商 API 密钥，`secret=>true`（`SecretMask`，
        // 8C/8E/10B 既定口径），非空时 `getForAdmin()` 回显固定占位串。
        // `model`：服务商模型名（如 `gpt-4o-mini`），纯字符串透传，不做
        // 白名单——模型清单由服务商决定，不该由本仓库维护一份随时过期的
        // 镜像。
        // `timeout_seconds`：单次调用总超时（v11 取舍 2「单次超时」），
        // 直接喂给 `AiOutboundTransportInterface::send()` 的 `totalTimeout`
        // 参数。
        // `max_output_tokens`：单次输出 token 上限（v11 取舍 2），钳制式，
        // 见 `AiBudgetGuard::clampOutputTokens()`。
        // `daily_call_limit`/`daily_spend_limit_cents`：按日调用次数/花费
        // 上限（v11 取舍 2），`min=>1`——**刻意不支持 0＝不限**，与
        // `open_app.daily_quota` 等其它按天配额字段的既定惯例不同：这两个
        // 字段是"防止一次循环 bug 烧钱"的最后防线，不应该存在一个可以把它
        // 整体关掉的开关，见 `AiBudgetGuard` 类文档。
        // `cost_per_1k_output_tokens_cents`：折算花费用的单价（分/千
        // token），默认 0（未配置定价时花费恒为 0，按日调用次数上限仍然
        // 独立生效，两条防线不因一条未配置而同时失效）。
        // `prompt_template`/`prompt_version`：通用提示词模板与版本号
        // （v11 取舍 3「提示词存 config scope ai，带版本号」）。本包
        // （16C）只提供这一个占位模板+版本字段，保证"版本字段存在且可读"；
        // 具体业务（如 SEO 标题/摘要各自的提示词）由阶段 16D 按同一版本化
        // 约定在本 scope 下新增各自的字段，不在本包引入尚无使用方的业务
        // 专用模板。
        'ai' => [
            'driver'                          => ['type' => 'string', 'default' => AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE, 'public' => false, 'max' => 20],
            'endpoint'                        => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'secret'                          => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'model'                           => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'timeout_seconds'                 => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 120],
            'max_output_tokens'               => ['type' => 'int', 'default' => 1024, 'public' => false, 'min' => 1, 'max' => 32000],
            'daily_call_limit'                => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 1000000],
            'daily_spend_limit_cents'         => ['type' => 'int', 'default' => 5000, 'public' => false, 'min' => 1, 'max' => 100000000],
            'cost_per_1k_output_tokens_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
            'prompt_template'                 => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            'prompt_version'                  => ['type' => 'string', 'default' => 'v1', 'public' => false, 'max' => 40],
            // ：会员 AI 用量（`AiMemberQuotaService`）。v10 无此能力，出厂关闭 = 不限、不扣。`member_quota_daily` 是每个会员组
            // 的缺省每日额度；`member_quota_groups` 按组覆盖，每项 `<组 id>:<额度>`，会员属于多个有效组时取其中最大的额度。
            'member_quota_enabled' => ['type' => 'bool', 'default' => false, 'public' => false],
            'member_quota_daily'   => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 0, 'max' => 1000000],
            'member_quota_groups'  => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 100, 'item_pattern' => '/^[0-9]{1,10}:[0-9]{1,7}$/'],
            // ：会员文生图（`MemberAiImageService`）与语音转写（`MemberAsrService`）。v10 无此能力，出厂关闭：
            // 文生图开关关、ASR 端点与密钥为空 = 未配置。
            'member_image_enabled'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'member_image_prompt_max'  => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 1, 'max' => 2000],
            'member_image_concurrency' => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 1, 'max' => 20],
            'asr_endpoint'             => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'asr_secret'               => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'asr_model'                => ['type' => 'string', 'default' => 'whisper-1', 'public' => false, 'max' => 100],
            'asr_max_bytes'            => ['type' => 'int', 'default' => 10485760, 'public' => false, 'min' => 1024, 'max' => 26214400],
            'asr_max_seconds'          => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 600],
            // ：同一会员同时在途的语音转写数上限（`MemberAsrConcurrencyGate`，Valkey 计数）。
            // 出厂 2 是安全偏离（类别 2）：v10 无语音转写；没有闸门时同一账号并发上传会按 `asr_max_bytes` 成倍吃内存。
            'asr_concurrency' => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 1, 'max' => 20],
            // ：每次**成功**转写折算的花费（分），默认 0 = 不计量（与 theme_ai.image_cost_cents 的「0=不计」口径一致）；
            // 只做「每次固定分」，不按秒/按分钟计价。
            'asr_cost_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
            // ：AI 片单生成（`MemberPlaylistService`）。v10 无此能力，出厂关闭；视觉模型为空 = 图片模式不可用。
            'playlist_enabled'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'playlist_max_items'    => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 50],
            'playlist_concurrency'  => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1, 'max' => 10],
            'playlist_vision_model' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
        ],

        // v10 的 AI SEO 配置独立保留，运行时由 #59 接入；本 scope 只负责
        // 配置契约与迁移后的出厂值，避免与全局 `ai` 凭据混用。
        'ai_seo' => [
            'enabled'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'auto_generate'   => ['type' => 'bool', 'default' => false, 'public' => false],
            'template_inject' => ['type' => 'bool', 'default' => false, 'public' => false],
            'provider'        => ['type' => 'enum', 'default' => 'openai', 'public' => false, 'options' => ['openai', 'claude']],
            'model'           => ['type' => 'string', 'default' => 'gpt-4o-mini', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            'api_base'        => ['type' => 'url', 'default' => 'https://api.openai.com/v1', 'public' => false, 'max' => 255],
            'api_key'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'         => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 5, 'max' => 600],
        ],

        // v10 AI 封面配置；provider 固定为 openai，不保存一个可变字段。
        'ai_cover' => [
            'enabled'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'model'         => ['type' => 'string', 'default' => 'gpt-image-1', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            'api_base'      => ['type' => 'url', 'default' => 'https://api.openai.com/v1', 'public' => false, 'max' => 255],
            'api_key'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'       => ['type' => 'int', 'default' => 120, 'public' => false, 'min' => 30, 'max' => 600],
            'size'          => ['type' => 'enum', 'default' => '1024x1536', 'public' => false, 'options' => ['1024x1024', '1024x1536', '1536x1024', '512x512', '256x256', 'auto']],
            'quality'       => ['type' => 'enum', 'default' => 'medium', 'public' => false, 'options' => ['hd', 'standard', 'low', 'medium', 'high', 'auto']],
            'prompt_suffix' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],
        ],

        // v10 后台助手配置，实际问答能力由 #59 接入。
        'admin_assistant' => [
            'enabled'                   => ['type' => 'bool', 'default' => false, 'public' => false],
            'access_scope'              => ['type' => 'enum', 'default' => 'all', 'public' => false, 'options' => ['all', 'super']],
            'use_ai_search_credentials' => ['type' => 'bool', 'default' => true, 'public' => false],
            'provider'                  => ['type' => 'enum', 'default' => 'openai', 'public' => false, 'options' => ['openai', 'claude']],
            'model'                     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            'api_base'                  => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'api_key'                   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'                   => ['type' => 'int', 'default' => 45, 'public' => false, 'min' => 8, 'max' => 300],
            'max_tokens'                => ['type' => 'int', 'default' => 1200, 'public' => false, 'min' => 256, 'max' => 4096],
            'include_env_snapshot'      => ['type' => 'bool', 'default' => true, 'public' => false],
            'rate_per_minute'           => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 120],
            'retrieve_chunks'           => ['type' => 'int', 'default' => 8, 'public' => false, 'min' => 1, 'max' => 12],
        ],

        // 主题设计器配置由 #26/#27 消费；第三方代理地址默认留空。
        'theme_ai' => [
            // 出厂默认 false：v10 出厂配置文件与安装脚本里都没有 themeai
            // 键，调用方读不到时按 '0' 处理（v10 ThemeGenerator::themeAiChat）
            // ——#39 建本 scope 时把默认写成 true，偏离了 v10 口径，
            // 修正回 false（配置页表单预填 enabled=1 只是页面默认，站长
            // 保存后才生效，与 v10 同）。
            'enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'provider'       => ['type' => 'enum', 'default' => 'openai', 'public' => false, 'options' => ['openai', 'claude']],
            'model'          => ['type' => 'string', 'default' => 'claude-haiku-4-5-20251001', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            'api_base'       => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'api_key'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'        => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 10, 'max' => 300],
            'max_tokens'     => ['type' => 'int', 'default' => 4000, 'public' => false, 'min' => 500, 'max' => 8000],
            'image_api_base' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'image_api_key'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'image_model'    => ['type' => 'string', 'default' => 'gpt-image-1', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            // （TPL-6）：每成功生成一张图折算的花费（分）。v10 图片生成没有
            // 花费概念，默认 0 = 不折算，只让调用次数上限生效，与 v10 结果一致。
            'image_cost_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
            // 预算三字段：v10 无此概念，按
            // 「增量可选」给保守出厂值（口径同 ai scope：不支持 0＝不限）。
            'daily_call_limit'                => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 1, 'max' => 1000000],
            'daily_spend_limit_cents'         => ['type' => 'int', 'default' => 5000, 'public' => false, 'min' => 1, 'max' => 100000000],
            'cost_per_1k_output_tokens_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
        ],

        // 阶段 11「会员变现」计划任务包 11B「签到 + 任务 + 里程碑」新增。
        // `checkin_points`：每日签到基础奖励积分，由 `SignInService::checkin()`
        // 读取后经 `PointsLedgerService::record()` 唯一入口发放；连续签到的
        // 额外奖励不走这里，由站长在后台维护的 `sign_milestone` 表各自配置
        // `points`（见 admin-points.md「签到里程碑」一节），本组不重复一份
        // 递增公式。不对外公开。
        'sign' => [
            'checkin_points' => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 0],
        ],

        // 阶段 11「会员变现」计划任务包 11C「储值订单 + 支付方式 + 卡密」
        // 新增：储值下单与支付网关驱动配置，均不对外公开。
        //
        // `driver`：当前启用的支付驱动（同 10B `mail.driver` 单驱动生效
        // 模型——同一时刻只有一个网关对外开放，不支持按订单请求任选网关）。
        // enum 只挡"拼字符串拼出未知值"，`alipay`/`weixin` 之外的四个是
        // 阶段 15 前的预留位——即使被选中，`PaymentDriverRegistry` 也会在
        // 创建订单/收到回调时判定为未实现并返回 422 `pay_driver_not_supported`
        // （v11 取舍 4）。
        // `min`：最低充值金额（元，最多两位小数，0 表示不限制，与 v10
        // `!empty($min)` 一致）。`scale`：充值兑换比例，1 元兑换 `scale` 积分。
        // `alipay_*`/`weixin_*`：两个网关各自的应用标识与密钥；`*_private_key`/
        // `*_public_key`/`*_api_key` 标记 `secret`，后台读取接口回显掩码
        // （`ConfigService::getForAdmin()`，见 `SecretMask`）。`*_gateway_url`
        // 是出站目标，`type=url` 只校验格式，真正的 SSRF 拦截发生在驱动
        // 实际发起请求时（`app\common\service\http\SafeHttpClient`）。
        'pay' => [
            'enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            'driver'  => ['type' => 'enum', 'default' => 'alipay', 'public' => false, 'options' => ['alipay', 'weixin', 'codepay', 'epay', 'jeepay', 'zhapay']],
            'min'     => ['type' => 'decimal', 'default' => 10, 'public' => false, 'min' => 0],
            'scale'   => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1],

            // THM-1：v10 `pay.card.url`（外部卡密购买页链接，前台充值弹层的
            // 「购买卡密」入口）。非空即视为启用，`GET /api/trade/pay-config`
            // 原样回显；仅是一条跳转链接，不参与核销（核销仍走站内
            // `POST /api/trade/cards/redeem`）。
            'card_url' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],

            // 阶段 19「支付驱动对齐 v10」计划任务包 19B：`alipay_mode` 选择
            // 支付宝走哪一套协议——`openapi`（RSA2 当面付
            // `alipay.trade.precreate`，v11 首版即有，默认值，保持现有
            // 行为不变）或 `mapi`（v10 `Alipay.php` 的即时到账
            // `create_direct_pay_by_user`，MD5 签名）。`alipay_app_id`
            // 在两种模式下复用同一个配置项，但含义不同：openapi 模式是
            // 开放平台 APPID；mapi 模式是 mapi 的数字合作者身份 `partner`
            // （v10 配置项原名 `appid`，同一个"商户在支付宝侧的身份标识"
            // 语义，只是命名空间不同，不新开一个字段）。mapi 模式还需要
            // `alipay_mapi_account`（收款支付宝账号，v10 `account`）与
            // `alipay_mapi_key`（MD5 签名密钥，v10 `appkey`，与 RSA2 的
            // `alipay_private_key`/`alipay_public_key` 是两套不同的密钥
            // 体系，不能共用）。`alipay_gateway_url` 默认值是 openapi 网关；
            // 切到 mapi 模式时需要站长把它改成 mapi 网关地址（v10 默认
            // `https://mapi.alipay.com/gateway.do`），本类不按模式自动切换
            // 默认值——切模式本身就意味着站长要重新核对整组密钥，一并核对
            // 网关地址不算额外负担，双默认值反而会掩盖"没配对"的错误。
            'alipay_mode' => ['type' => 'enum', 'default' => 'openapi', 'public' => false, 'options' => ['openapi', 'mapi']],

            'alipay_app_id' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            // PEM 格式 RSA 密钥天然是多行文本，用 multiline_string（允许
            // 换行/回车），不能用 string（FormatCharGuard::hasDisallowedChar()
            // 会把 PEM 里的换行当控制字符拦下）。
            'alipay_private_key' => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4096, 'secret' => true],
            'alipay_public_key'  => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4096, 'secret' => true],
            'alipay_gateway_url' => ['type' => 'url', 'default' => 'https://openapi.alipay.com/gateway.do', 'public' => false, 'max' => 255],

            'alipay_mapi_account' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128],
            'alipay_mapi_key'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],

            'weixin_app_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'weixin_mch_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'weixin_api_key'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'weixin_gateway_url' => ['type' => 'url', 'default' => 'https://api.mch.weixin.qq.com/pay/unifiedorder', 'public' => false, 'max' => 255],

            // 阶段 19「支付驱动对齐 v10」计划任务包 19B：四个 v10 遗留的
            // 第三方聚合支付驱动配置，照 v10 `application/extra/maccms.php`
            // `pay.{codepay,epay,jeepay,zhapay}` 对应键改名进本 scope
            // （`appid`→`_app_id`、`appkey`→`_secret`，与本 scope 既有
            // `alipay_app_id` 等字段的命名风格对齐，不是协议本身要求）。
            //
            // Codepay（码支付）：`_pay_type`（v10 `type`，逗号分隔的"允许
            // 子渠道列表"，如 `1,2`；1=支付宝 2=QQ钱包 3=微信）——阶段 19B
            // 验收返工：`POST /api/trade/orders` 的可选请求参数 `pay_type`
            // 传了就必须在这个列表内（否则 422，见 `PayTypeSelector`），
            // 未传时取列表第一项（v10 `$param['paytype']` 同一概念，此处
            // 用配置显式声明允许范围而非照抄 v10 的"任意数字都接受"，
            // 见 `PayTypeSelector` 类文档「与 v10 的一处刻意不同」）、
            // `_act`（v10 `act`，0=即时到账 1=代收款，代收款需要单独向
            // 码支付申请）。网关地址是码支付官方域名（v10 硬编码值，
            // 协议常量）。
            'codepay_app_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'codepay_secret'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'codepay_gateway_url' => ['type' => 'url', 'default' => 'https://api.xiuxiu888.com/creat_order/', 'public' => false, 'max' => 255],
            // ：每项可写 `编号=语言包key`，20 字放不下两项，上限同 jeepay_way_codes。
            'codepay_pay_type' => ['type' => 'string', 'default' => '1,2', 'public' => false, 'max' => 255],
            'codepay_act'      => ['type' => 'string', 'default' => '0', 'public' => false, 'max' => 4],

            // Epay（易支付/彩虹易支付协议）：自托管网关，不存在统一的
            // 官方域名，`_gateway_url` 无默认值，必须由站长按自己接入的
            // 易支付实例填写（v10 `api_url`，驱动会在其后直接拼接字符串
            // `submit.php`，**必须以 `/` 结尾**，照抄 v10 `Epay.php`
            // 的拼接方式，如 `https://pay.example.com/`）。`_pay_type`
            // 同 Codepay 的"允许子渠道列表"语义（v10 `type`，1=支付宝
            // 2=QQ钱包 3=微信，留空时跳转到网关自带的收银台选择页——v10
            // 原生支持，`EpayDriver` 保留这个"留空"语义：允许列表为空
            // 数组时不传 `pay_type` 请求参数就用空字符串，不额外报错）。
            'epay_app_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'epay_secret'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'epay_gateway_url' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'epay_pay_type'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 20],

            // JeePay：同样自托管网关，`_gateway_url` 无默认值。`_mch_no`
            // 是 JeePay 的商户号（v10 `mch_no`，与 `_app_id` 对应的
            // 应用 ID 是两个不同的标识，JeePay 协议要求同时提供）。
            // `_way_codes`：逗号分隔的"允许支付方式代码列表"（v10
            // `way_codes`，如 `ALI_QR,WX_NATIVE`），语义同 Codepay
            // `_pay_type`——请求 `pay_type` 传了就必须在列表内（匹配前会
            // strtoupper()，同 v10 `Jeepay.php::submit()`），未传取第一项。
            //
            // `_verify_ssl`：v10 `Jeepay.php:243-248` 的 `verify_ssl`，false 时调用 JeePay 网关不校验 TLS 证书
            // （peer 与 host 都关，用于自签名证书的自建 JeePay），出厂 true = v10 出厂 1。只影响 JeePay 统一下单，
            // SSRF 校验与其它出站请求不变（见 `PaymentDriverRegistry::make()`、`SafeHttpClient::withoutTlsVerification()`）。
            'jeepay_app_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'jeepay_mch_no'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'jeepay_secret'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'jeepay_gateway_url' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'jeepay_way_codes'   => ['type' => 'string', 'default' => 'ALI_WAP', 'public' => false, 'max' => 255],
            'jeepay_verify_ssl'  => ['type' => 'bool', 'default' => true, 'public' => false],

            // Zhapay（幻兮支付）：`_pay_type`（v10 `type`，1=微信 2=支付宝，
            // 阶段 19B 验收返工前是单值配置，返工后同 Codepay 改为逗号
            // 分隔"允许子渠道列表"语义，`max` 相应从 4 放宽到 20）、
            // `_settle_mode`（v10 `act`，1=代收需要申请 2=即时到账）。网关
            // 地址是幻兮支付官方域名（v10 硬编码值，协议常量）。
            'zhapay_app_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 64],
            'zhapay_secret'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'zhapay_gateway_url' => ['type' => 'url', 'default' => 'https://www.zhapay.com/mapay.html', 'public' => false, 'max' => 255],
            'zhapay_pay_type'    => ['type' => 'string', 'default' => '1,2', 'public' => false, 'max' => 255], // ，同 codepay_pay_type
            'zhapay_settle_mode' => ['type' => 'string', 'default' => '2', 'public' => false, 'max' => 4],

            // 回调入口不挂鉴权中间件（v11 取舍 5），靠限频兜底滥用：
            // `notify_rate_max`/`notify_rate_window` 复用 `SocialRateLimiter`
            // （domain `pay_notify`，identity 来源 IP）。`notify_rate_max`/`card_redeem_rate_max`
            // 设 0 表示不限（v10 没有这两条限频，见设计文档 §18 D91/D92）。任务包 PS：
            // 出厂默认都改为 0（= v10），要防滥用/防枚举的站长自行调大。
            'notify_rate_max'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'notify_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],

            // 独立审核 11C 返工 P2-3：`POST /api/trade/cards/redeem` 虽然挂了
            // 鉴权中间件，但卡号/口令合并成同一个 `card_invalid` 错误码
            // （防探测卡号），如果不限频，同一账号可以无限次线上枚举卡密——
            // 同样复用 `SocialRateLimiter`（domain `card_redeem`，identity
            // 按 `user_id`，同账号枚举与来源 IP 无关，换 IP 不该绕开限制）。
            'card_redeem_rate_max'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'card_redeem_rate_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
        ],

        // 阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」新增：提现
        // 功能总开关与门槛，均不对外公开。`cash_ratio` 同 `pay.scale` 的
        // 记法——1 元 = `cash_ratio` 积分，`CashService::apply()` 用它把
        // 申请提现的积分数换算成 `cash.money`（`round(points /
        // cash_ratio, 2)`）。`cash_min` 的单位是积分（不是钱），因为
        // `PointsLedgerService::freeze()` 直接按积分冻结，用积分表达
        // 门槛不需要在校验时再做一次货币换算。
        'cash' => [
            'cash_status' => ['type' => 'bool', 'default' => true, 'public' => false],
            'cash_min'    => ['type' => 'decimal', 'default' => 100, 'public' => false, 'min' => 0],
            'cash_ratio'  => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 1],
        ],

        // 阶段 12「后台管理全集」计划任务包 12G「模板与页面配置」新增
        // （只出契约 + 最小后端支撑，边界声明见
        // `docs/contracts/admin-template.md`）。不对外公开——前台 Twig
        // 渲染是否读取、如何应用这项配置，完全是前端 `theme/` 的范围，
        // 本类只负责存这个字符串，不经 `GET /api/site` 暴露。
        //
        // `active`：当前选用的模板名，空串表示未选择（前端可自行回退到
        // 内置默认外观）。写入非空值时经 `assertTemplateActiveValid()`
        // 两段校验：格式必须匹配 `TemplateListService::isValidName()`
        // 的白名单（`^[A-Za-z0-9_-]{1,60}$`，否则复用通用
        // `validation_failed`——同 `player.code` 等既有"进 URL/配置的
        // 标识符"格式校验口径，不单独开码）；格式合法但不在
        // `TemplateListService::list()` 当前返回的清单内时 422
        // `template_invalid`（同 `mail.driver`/`sms.driver` 的注册表
        // 校验思路，只是这里的"注册表"是运行时扫描 `theme/` 的结果而非
        // 静态代码清单）。
        // `mobile_active`（阶段 18W「多站（站群）能力」计划任务包 18W-3
        // 「请求识别与站点模板落地」新增，设计见
        //  第 4、5 节）：
        // 默认站点（`site_id=null`）的独立手机模板包名，校验规则、空串
        // 语义与 `active` 完全一致（两者共用 `assertTemplateActiveValid()`
        // 里同一个 `TemplateListService::assertValidOrEmpty()` 调用）。
        // 空串表示默认站点不启用独立手机模板——PC/WAP 是否切换、切换到
        // 哪个域名，具体规则见 `app\common\service\SitePresentationResolver`
        // 类文档。
        // `html_dir`（阶段 18W-5）：对齐 v10 默认 `html`；内建 `default`
        // 包使用 `theme/default/html/`（spike 式目录）。空串仍表示包根目录
        // （动态扁平包、测试夹具 `hello.twig` 等）。
        // `design_preview_secret`：主题设计预览令牌的
        // HMAC 签名密钥，`secret` 字段（读取掩码、占位串回写不覆盖），默认空串，首次签发预览
        // 令牌时随机生成（`ThemePreviewService`，做法同 `mail.unsubscribe_secret`）。v10 没有
        // 对应配置键（`ThemePreviewAuth::secret()` 用 JWT 密钥或数据库口令派生），v11 不能读
        // 本地配置文件，且设计文档要求不复用登录令牌密钥，所以单独存一个。
        'template' => [
            // ：出厂照 v10 `maccms.php:71` `template_dir = 'default'`；空串会让前台回退输出 JSON。
            'active'                => ['type' => 'string', 'default' => 'default', 'public' => false, 'max' => 60],
            'mobile_active'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 60],
            'html_dir'              => ['type' => 'string', 'default' => 'html', 'public' => false, 'max' => 60],
            'ads_dir'               => ['type' => 'string', 'default' => 'ads', 'public' => false, 'max' => 60],
            'mobile_html_dir'       => ['type' => 'string', 'default' => 'html', 'public' => false, 'max' => 60], // ：v10 site.mob_html_dir，渲染手机模板时用
            'mobile_ads_dir'        => ['type' => 'string', 'default' => 'ads', 'public' => false, 'max' => 60],  // ：v10 site.mob_ads_dir
            'design_preview_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            // ：动态模板包版本保留份数（v10 无对应项：v10 模板在磁盘 `template/` 下直接覆盖）。出厂值同插件市场的设计取舍：
            // 本地缓存保留「当前 + 上一份」共 2 份（并发渲染读旧版本的保护，见 `DynamicTemplatePackCache` 类文档 R3，所以下限 2）；
            // 对象存储 10 份，下限 3 保证回滚目标存在。当前 `current.json` 指向的版本不计入份数、永远保留。
            'cache_keep_versions'   => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 2, 'max' => 20],
            'storage_keep_versions' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 3, 'max' => 100],
            // ：v10 `app.page_404`（出厂 '404'）——详情类页面取不到内容时用主题的 `public/<page_404>` 模板出 404 页，
            // 空串用 `jump`（v10 `All.php:214-231`）。模板名只允许字母数字下划线连字符（拼进模板路径）。读取方：`app\ExceptionHandle`。
            'page_404' => ['type' => 'string', 'default' => '404', 'public' => false, 'max' => 60, 'pattern' => '/^[A-Za-z0-9_-]*$/'],
        ],

        // 阶段 13「系统设置与外部整合」计划任务包 13A「通用上传与附件
        // 台账」新增（v11 取舍 1-4）。不对外公开——上传限制是后台/编辑器
        // 自己读取的运维参数，不是前台展示信息。
        //
        // ：附件出厂扩展名 = v10 `Upload.php:53` 的文件清单；媒体（`type=media`）= v10 `:54` 的媒体清单。
        // v10 不单独限制媒体大小（只受 PHP `upload_max_filesize`），`media_max_size` 出厂取部署镜像的 100M
        // （`docker/common/php/php.ini`）。
        //
        // 五种上传类型（`image`/`video_cover`/`subtitle`/`attachment`/`media`）
        // 各自的扩展名白名单只能是代码内「安全上限清单」的子集
        // （`assertUploadConsistent()`，同 `lang.enabled` 的既有"配置值是
        // 上限清单的子集，不是自由文本"口径）——**这份上限清单本身不含
        // `svg`**，站长无法通过配置把 `svg` 配置回可上传状态（取舍 3：
        // svg 一律拒绝，不提供开关）。
        //
        // `*_quality`：图片重编码质量参数（取舍 3：重编码本身不提供关闭
        // 选项，只暴露这一个可调参数）。
        //
        // `presign_enabled`：取舍 2 的预签名直传开关，默认 `false`
        // （首选服务端代传）；打开后 `POST /admin/uploads/presign` 才可用，
        // 签发的预签名 URL 有效期固定 5 分钟（不做成可配置项——取舍 2
        // 明确写了"不超过 5 分钟"这个硬上限，可配置等于站长能把它调大到
        // 失去意义）。
        'upload' => [
            'image_exts'           => ['type' => 'string_list', 'default' => ['jpg', 'jpeg', 'png', 'gif', 'webp'], 'public' => false],
            'image_max_size'       => ['type' => 'int', 'default' => 5 * 1024 * 1024, 'public' => false, 'min' => 1, 'max' => 104857600],
            'video_cover_exts'     => ['type' => 'string_list', 'default' => ['jpg', 'jpeg', 'png', 'webp'], 'public' => false],
            'video_cover_max_size' => ['type' => 'int', 'default' => 5 * 1024 * 1024, 'public' => false, 'min' => 1, 'max' => 104857600],
            'subtitle_exts'        => ['type' => 'string_list', 'default' => ['srt', 'vtt', 'ass'], 'public' => false],
            'subtitle_max_size'    => ['type' => 'int', 'default' => 2 * 1024 * 1024, 'public' => false, 'min' => 1, 'max' => 104857600],
            'attachment_exts'      => ['type' => 'string_list', 'default' => ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'wps', 'txt', 'rar', 'zip', 'torrent'], 'public' => false],
            'attachment_max_size'  => ['type' => 'int', 'default' => 20 * 1024 * 1024, 'public' => false, 'min' => 1, 'max' => 104857600],
            'media_exts'           => ['type' => 'string_list', 'default' => ['rm', 'rmvb', 'avi', 'mkv', 'mp4', 'mp3'], 'public' => false],
            'media_max_size'       => ['type' => 'int', 'default' => 104857600, 'public' => false, 'min' => 1, 'max' => 104857600],
            'presign_enabled'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'presign_max_size'     => ['type' => 'int', 'default' => 5 * 1024 * 1024, 'public' => false, 'min' => 1, 'max' => 104857600],
            'retain_days'          => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 3650],
            'image_quality'        => ['type' => 'int', 'default' => 85, 'public' => false, 'min' => 1, 'max' => 100],
            // （对齐总表 P2-5）：缩略图（v10 `upload.thumb / thumb_size / thumb_type`，出厂 0 / 300x300 / 1）与外链图代理前缀
            // （v10 `upload.img_key / img_api`，出厂 `baidu|douban|tvmao` / `/img.php?url=`，只在前台输出图片地址时生效）。
            // `thumb_size` 多组用逗号分隔、最多 5 组、每边 1~4000；`img_key` 保存时试编译并拒绝嵌套量词（防 ReDoS）；`img_api` 只允许 `/` 或 http(s):// 开头。
            'thumb'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'thumb_size' => ['type' => 'string', 'default' => '300x300', 'public' => false, 'max' => 100],
            'thumb_type' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1, 'max' => 6],
            'img_key'    => ['type' => 'string', 'default' => 'baidu|douban|tvmao', 'public' => false, 'max' => 200],
            'img_api'    => ['type' => 'string', 'default' => '/img.php?url=', 'public' => false, 'max' => 200],
            // ：v10 `upload.mode`（local|remote）与 `upload.remoteurl`（`maccms.php:233-235`，出厂 `local` / `http://img.test.com/`）。
            // `remote` 时前台输出的相对路径图片地址 = `remoteurl` + 路径（v10 `mac_url_img()`）；`local` 不变。`remoteurl` 校验口径同 `img_api`
            // （空串或 `/`、`http(s)://` 开头，无空白/引号/尖括号），防止 `javascript:` 等协议拼进 `<img src>`。
            // ：其余取值是 v10 上传驱动（`common/model/Upload.php:8-36`），上传写完对象存储后再推给驱动（`UploadService::publish()`）；
            // 驱动未实现（`UploadDriverRegistry` 没有该名字）时照 v10「类不存在原样返回」回落对象存储。
            'mode'      => ['type' => 'enum', 'default' => 'local', 'public' => false, 'options' => ['local', 'remote', 'ftp', 'qiniu', 'upyun', 's3', 'weibo', 'uomg', 'alibaba']],
            'remoteurl' => ['type' => 'string', 'default' => 'http://img.test.com/', 'public' => false, 'max' => 200],
            // ：v10 `upload.keep_local`（出厂没有该键，各驱动 `empty($this->config['keep_local'])` 判为删本机副本 → 出厂 false）。
            // 驱动推送成功后 false 删对象存储副本、true 保留。
            'keep_local' => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：v10 `upload.api.<驱动>.<字段>` → `api_<驱动>_<字段>`，出厂值 = v10 `maccms.php:236-275`（s3 出厂没有该组，全空）。
            // 密钥类字段 `secret`：读接口回显掩码。驱动各自的校验与用法见各驱动 issue。
            'api_ftp_host'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_ftp_port'        => ['type' => 'int', 'default' => 21, 'public' => false, 'min' => 1, 'max' => 65535],
            'api_ftp_user'        => ['type' => 'string', 'default' => 'test', 'public' => false, 'max' => 255],
            'api_ftp_pwd'         => ['type' => 'string', 'default' => 'test', 'public' => false, 'max' => 255, 'secret' => true],
            'api_ftp_path'        => ['type' => 'string', 'default' => '/', 'public' => false, 'max' => 255],
            'api_ftp_url'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_qiniu_bucket'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_qiniu_accesskey' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_qiniu_secretkey' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'api_qiniu_url'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_upyun_bucket'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_upyun_username'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_upyun_pwd'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'api_upyun_url'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_s3_bucket'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_s3_accesskey'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_s3_secretkey'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'api_s3_region'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'api_s3_endpoint'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_s3_basepath'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_s3_domain'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_weibo_user'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_weibo_pwd'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'api_weibo_size'      => ['type' => 'string', 'default' => 'large', 'public' => false, 'max' => 50],
            'api_weibo_cookie'    => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4096, 'secret' => true],
            'api_weibo_time'      => ['type' => 'string', 'default' => '1546239694', 'public' => false, 'max' => 20],
            'api_uomg_openid'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'api_uomg_key'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'api_uomg_type'       => ['type' => 'string', 'default' => 'sogou', 'public' => false, 'max' => 50],
            // ：v10 `upload.protocol`（`maccms.php:233`，出厂 `http`）：图片与正文里 `mac:` 前缀换成的协议（`mac_url_img()`/
            // `mac_url_content_img()`）。只接受 http/https（值拼进 `<img src>`，偏离类 2）。读取统一经 `ImageProtocol::fromConfig()`。
            'protocol' => ['type' => 'enum', 'default' => 'http', 'public' => false, 'options' => ['http', 'https']],
        ],
        // 阶段 13「系统设置与外部整合」计划任务包 13D「社交登录」新增：
        // `OAuthProviderRegistry` 首批实现的两个驱动（`github`/`gitee`）各自
        // 的应用凭据，均不对外公开。`*_client_secret` 标记 `secret`（8C/8E
        // 既定口径的第三次落地，见 `SecretMask` 类文档），非空时读取回显
        // `********`，回写占位串视为未修改。回调地址不是本 scope 的字段——
        // 复用既有 `site.url` + 固定路径 `/api/oauth/{provider}/callback`
        // 现算（同 `OrderService::notifyUrl()` 的既定写法），避免为"本站
        // 公网基址"这同一份数据在两个 scope 里各存一份、将来漂移。
        'oauth' => [
            'github_client_id'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'github_client_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'gitee_client_id'      => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'gitee_client_secret'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            // （对齐总表 P2-2）：v10 的 QQ 互联 / 微信开放平台扫码登录（`connect.qq|weixin.{status,key,secret}`）。
            // `*_client_id` 对应 v10 的 key（QQ 的 APP ID / 微信的 AppID），`*_client_secret` 对应 secret（secret 掩码）。
            // `*_status` 只决定 `GET /api/oauth/providers` 是否把它列给前台（等价 v10 前台按 `connect.*.status` 显示按钮），
            // 服务端授权流程本身不检查它（v10 同）；出厂 false = v10 出厂 `status=0`。
            'qq_client_id'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'qq_client_secret'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'qq_status'            => ['type' => 'bool', 'default' => false, 'public' => false],
            'weixin_client_id'     => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'weixin_client_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'weixin_status'        => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 阶段 13「系统设置与外部整合」计划任务包 13E「SEO 推送」新增，均
        // 不对外公开。**注意**：13C「邮件／短信／社交登录」并行任务包同样
        // 会往 `SCOPES` 加一个 `seo` 键（计划执行编排原文预期的机械冲突，
        // 按"两侧全保留"合并，见计划正文与 13E 提交信息）——本组只包含
        // 13E 自己需要的键，13C 那边的键与本组各自独立，合并时把两组字段
        // 并进同一个 `seo` 数组即可，互不覆盖。
        //
        // `auto_push_enabled`：内容发布后是否自动推送（v11 取舍 9）。
        // **默认关闭**——测试站/新站默认不该把草稿或刚建好还没审校完的
        // 内容推给搜索引擎，站长需要显式打开。本包只定义这个开关位，
        // 不在这里把它接进任何内容发布流程（`VodService`/`ArtService` 等
        // 各自的"发布"语义、要不要对每种内容类型都触发推送，13E 计划
        // 原文没有给出可执行的判定标准，接哪些内容类型、在哪个状态迁移
        // 点触发，属于会牵涉多个既有大型 Service 的产品判断，留给之后
        // 明确了范围的任务包决定，不在本包擅自选一种接法）。
        // `daily_quota`：每日推送配额（`SeoPushService::register()` 现查
        // 当天 `seo_push_task` 行数强制，耗尽返回 429）。
        // `baidu_site`/`baidu_token`：百度搜索资源平台实时推送用的站点
        // 地址与 token（控制台申请），`token` 是 secret 字段。
        // `bing_key`：Bing/IndexNow 协议用的 key（站长自行生成，通常还
        // 需要在站点根目录放一个同名 key 文件供 Bing 校验所有权，这一步
        // 是站长的静态文件配置，不属于本类职责），secret 字段。
        // 阶段 14「SEO、静态化、多域名」计划任务包 14C 在既有 `seo` scope
        // （13E「SEO 推送」新建）基础上追加字段，不新开 scope——派单原文
        // 假设"seo 名字未被占用、加了之后变成 31 个"，实测已被 13E 占用
        // （`auto_push_enabled`/`daily_quota`/`baidu_site`/`baidu_token`/
        // `bing_key`，均围绕"把内容 URL 推给搜索引擎"），与本包"SEO 元
        // 数据模板 + sitemap 分片上限"同属 SEO 这一个运营主题、字段名不
        // 冲突，扩展同一个 scope 比另开一个语义高度重叠的新 scope 更清晰，
        // `ConfigScope` enum 与三处同步表**都不变化**（仍是 30 个 scope）。
        //
        // 新增两类字段：
        // - `*_template_{home,type,detail}`：`GET /api/seo/meta` 用的
        //   title/description/keywords 模板（取舍 6，占位符白名单校验见
        //   `SeoTemplateValidator`，`type=seo_template` 是本包新增的
        //   ConfigService 字段类型，校验逻辑见 `isValidSeoTemplate()`）。
        //   独立审核第一轮 P1 返工指出初版把 art/manga/actor/role/topic/
        //   website/live 七种内容类型统一退化成 home 模板不算交付；返工
        //   时查了 v10 真实源码，**第二轮审核又指出第一轮的归因写错了**，
        //   这里改成准确的版本：
        //   v10 `application/extra/maccms.php:607-636` 的
        //   `config['seo']` 是 `vod`/`art`/`actor`/`role`/`plot` **五组
        //   互相独立、值也不同**的 `name`/`key`/`des`（对应后台
        //   `application/admin/controller/System.php::configseo()` 表单
        //   `application/admin/view_new/system/configseo.html` 的六个
        //   Tab，`website` 一并算上），不是"一组字段大家共用"，是"每个
        //   内容类型的频道首页各自一份配置、字段形状相同但值独立"；核心
        //   `application/common/controller/All.php::
        //   mergeDetailSeoIntoMaccms()`（346-397 行）覆盖的是 vod/manga/
        //   art 三种详情页，且**根本不是可配置模板**——优先用 AI 生成
        //   结果（`seo_ai_result` 表，`SeoAiResult` 模型），没有时才退回
        //   硬编码拼接（"实体名+站点名"/"标签+分类"/"简介或截断正文"），
        //   整套逻辑还挂在 `config['ai_seo']['template_inject']` 开关
        //   后面。
        //   即：v10 既没有"三个通用桶"，详情页也没有站长可配置的模板。
        //   v11 这里的 `home`/`type`/`detail` 三桶 + 白名单占位符模板是
        //   **参考 v10"单实体详情页共用同一套合成规则、各自查询自身字段
        //   拼值"这个思路后的有意再设计**，不是对齐 v10 已有结构——比 v10
        //   硬编码默认拼接更灵活、且不依赖 AI 结果表，代价是放弃了 v10
        //   五组频道首页"各自独立配置"的能力（这类"内容类型全部内容首页"
        //   路由 v11 本身也没有，见
        //   
        //   "范围外"一节）。把原来的 `_vod` 桶重命名为 `_detail` 并扩大
        //   覆盖到全部 8 种单实体详情页（`vod`/`art`/`manga`/`actor`/
        //   `role`/`topic`/`website`/`live`，见
        //   `SeoMetaService::DETAIL_TABLES`），`_type` 桶覆盖列表/分类页
        //   （当前只有 `type/:en` 命中）。字段数仍是 9 个（3 桶 × 3
        //   字段），不随内容类型数量增长。
        // - `sitemap_chunk_url_limit`/`sitemap_chunk_byte_limit`：sitemap
        //   单个分片的 URL 条数/字节数上限（取舍 4：搜索引擎硬限制各是
        //   50000 条/50MB，`max` 就设成这两个硬限制，站长可以调小但不能
        //   调大；测试用较小的上限验证分片逻辑，见
        //   `tests/Feature/Seo/SitemapBuildShardingTest.php`）。
        'seo' => [
            'auto_push_enabled' => ['type' => 'bool', 'default' => false, 'public' => false],
            'daily_quota'       => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 1, 'max' => 100000],
            'baidu_site'        => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'baidu_token'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            // 百度「快速收录」独立 token（v10 `urlsend.baidufast.token`，）；站点沿用 `baidu_site`。
            'baidufast_token' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],
            'bing_key'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true],

            // `keywords`/`description`（阶段 18W「多站（站群）能力」计划
            // 任务包 18W-5「多站 SEO 集成、预热与推送按站点扇出」新增
            // 占位符）：命中具体站点时取该 `site` 行的 `keywords`/
            // `description` 列（空值同样覆盖全局，照 v10 `Init::
            // resolveSite()` 的 `array_merge($site, $hit['entry'])`
            // 语义核实——array_merge 对条目里出现的键一律整体覆盖，不管
            // 取值是否为空串，`html_dir`/`ads_dir`/`map_dir` 之外的字段
            // v10 没有做任何"为空则回落全局"的特判，本包同样不为
            // `keywords`/`description`/`site_name` 加这一层特判，只有
            // `template_dir`/`mob_template_dir` 因为 18W-3 已经落地的
            // "空串跟随全局"既定语义继续保留，两者不是同一类字段）；未命中
            // 具体站点（默认站点）时取全局 `ConfigService` `site` scope
            // 同名键，与新增前 `{site_name}` 占位符的取值来源完全一致。
            // 新增这两个占位符是纯additive——默认模板都不引用它们，未
            // 显式在 SEO 模板里写 `{keywords}`/`{description}` 的安装
            // 输出不受影响。
            'title_template_home'       => ['type' => 'seo_template', 'default' => '{site_name}', 'public' => false, 'max' => 200, 'placeholders' => ['site_name', 'keywords', 'description']],
            'description_template_home' => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 500, 'placeholders' => ['site_name', 'keywords', 'description']],
            'keywords_template_home'    => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 300, 'placeholders' => ['site_name', 'keywords', 'description']],

            'title_template_type'       => ['type' => 'seo_template', 'default' => '{type_name} - {site_name}', 'public' => false, 'max' => 200, 'placeholders' => ['site_name', 'type_name', 'keywords', 'description']],
            'description_template_type' => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 500, 'placeholders' => ['site_name', 'type_name', 'keywords', 'description']],
            'keywords_template_type'    => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 300, 'placeholders' => ['site_name', 'type_name', 'keywords', 'description']],

            'title_template_detail'       => ['type' => 'seo_template', 'default' => '{name} - {site_name}', 'public' => false, 'max' => 200, 'placeholders' => ['site_name', 'name', 'type_name', 'year', 'keywords', 'description']],
            'description_template_detail' => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 500, 'placeholders' => ['site_name', 'name', 'type_name', 'year', 'keywords', 'description']],
            'keywords_template_detail'    => ['type' => 'seo_template', 'default' => '', 'public' => false, 'max' => 300, 'placeholders' => ['site_name', 'name', 'type_name', 'year', 'keywords', 'description']],

            // ：影片、文章、演员、角色、剧情五个模块首页的标题、关键词、描述（v10 `seo.<模块>.name/key/des`，
            // `All.php:193` 整组注入模板 `$maccms.seo`）。纯文本，不是占位符模板；出厂值照 v10 `maccms.php` 的 `seo` 段。
            // 主题经全局变量 `maccms.seo.<模块>.name/key/des` 读取（`ThemeExtension::getGlobals()`）。
            'vod_name'   => ['type' => 'string', 'default' => '视频首页', 'public' => false, 'max' => 200],
            'vod_key'    => ['type' => 'string', 'default' => '短视频,搞笑视频,视频分享,免费视频,在线视频,预告片', 'public' => false, 'max' => 300],
            'vod_des'    => ['type' => 'string', 'default' => '提供最新最快的视频分享数据', 'public' => false, 'max' => 500],
            'art_name'   => ['type' => 'string', 'default' => '文章首页', 'public' => false, 'max' => 200],
            'art_key'    => ['type' => 'string', 'default' => '新闻资讯,娱乐新闻,八卦娱乐,狗仔队,重大事件', 'public' => false, 'max' => 300],
            'art_des'    => ['type' => 'string', 'default' => '提供最新最快的新闻资讯', 'public' => false, 'max' => 500],
            'actor_name' => ['type' => 'string', 'default' => '演员首页', 'public' => false, 'max' => 200],
            'actor_key'  => ['type' => 'string', 'default' => '大陆明星,港台明星,日韩明星,欧美明星,最火明星', 'public' => false, 'max' => 300],
            'actor_des'  => ['type' => 'string', 'default' => '明星个人信息介绍', 'public' => false, 'max' => 500],
            'role_name'  => ['type' => 'string', 'default' => '角色首页', 'public' => false, 'max' => 200],
            'role_key'   => ['type' => 'string', 'default' => '电影角色,电视剧角色,动漫角色,综艺角色', 'public' => false, 'max' => 300],
            'role_des'   => ['type' => 'string', 'default' => '角色人物介绍', 'public' => false, 'max' => 500],
            'plot_name'  => ['type' => 'string', 'default' => '剧情首页', 'public' => false, 'max' => 200],
            'plot_key'   => ['type' => 'string', 'default' => '剧情连载,剧情更新,剧情前瞻,剧情完结', 'public' => false, 'max' => 300],
            'plot_des'   => ['type' => 'string', 'default' => '提供最新的剧情信息', 'public' => false, 'max' => 500],
            // 网址首页：v10 样例 `maccms.php` 没有这一组，但 v10 后台「SEO 设置」会写 `seo.website.*`
            // （`view_new/system/config_embed_seo.html:196`），出厂即空串。
            'website_name' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200],
            'website_key'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 300],
            'website_des'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],

            'sitemap_chunk_url_limit'  => ['type' => 'int', 'default' => 50000, 'public' => false, 'min' => 1, 'max' => 50000],
            'sitemap_chunk_byte_limit' => ['type' => 'int', 'default' => 52428800, 'public' => false, 'min' => 1024, 'max' => 52428800],
        ],
        // 阶段 13「系统设置与外部整合」计划任务包 13F「系统设置总集」新增，
        // 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」接上运行时
        // 消费方（`app\common\middleware\SecurityHeaders`/`XssInputFilter`）。
        // 对应 v10 `System.php` 的 `app.security_headers_base`/`security_csp`/
        // `security_csp_policy`/`security_xss_input`。均 `public => false`——
        // 这些是本站防护姿态的开关与阈值，公开等于把"我目前开了/没开什么
        // 防护"告诉潜在攻击者（v11 取舍口径，见派单验收标准第 6 条）。
        //
        // **19A 字段变更**：
        // - `csp_enabled`（布尔）改名为 `csp_mode`（三态枚举
        //   `off`/`enforce`/`report_only`，对应 v10 `security_csp` 的
        //   `0`/`1`/`2`，默认 `off`）——v10 本来就是三态，13F 当初简化成
        //   布尔是遗漏，19A 补齐。`PUT /admin/config/security` 过渡期仍接受
        //   旧键 `csp_enabled`（见 `update()` 的 `mapLegacyCspEnabledKey()`），
        //   `true`→`enforce`、`false`→`off`；同时提交两个键时以 `csp_mode`
        //   为准。既有库内数据由迁移
        //   `20260924000101_migrate_csp_enabled_to_csp_mode.php` 一次性搬迁。
        // - 新增 `csp_report_uri`（可空 URL）：非空时 `SecurityHeaders` 在
        //   策略末尾追加 `report-uri <值>`，对应 v10
        //   `security_csp_report_uri`。
        // - 新增 `xss_filter_admin`（默认 `false`）/`xss_skip_json`（默认
        //   `true`），对应 v10 `security_xss_admin`/`security_xss_skip_json`，
        //   语义见 `XssInputFilter` 类文档。
        //
        // **13F 遗留的跨字段校验已删除**：`csp_enabled=true` 时
        // `csp_policy` 不能为空串这条规则（`assertSecurityConsistent()`）
        // 与 v10「留空即使用内置默认策略」（`SecurityHeaders::defaultCspPolicy()`）
        // 冲突，19A 起 `csp_policy` 留空在任何 `csp_mode` 下都合法。
        //
        // **v10 `app.security_*`/`anti_scrape_*`/`admin_login_verify`/
        // `api_jwt_*`/`admin_audit_*` 里没纳入本 scope 的字段与原因**（逐项
        // 核实，不是漏项）：
        // - `security_csrf_admin`/`security_csrf_admin_exempt`/
        //   `security_csrf_http_code`：CSRF 依赖"浏览器自动带上 cookie 里的
        //   会话凭据"这个前提，v11 admin 走 `Authorization: Bearer` 头由前端
        //   显式携带（见 `docs/contracts/conventions.md`"前端适配要点"），
        //   浏览器不会替第三方站点自动带这个头，经典 CSRF 攻击面在这个鉴权
        //   模型下不成立，不是"没做"，是架构已经绕开了这个问题。
        // - `api_jwt_enabled`/`api_jwt_secret`/`api_jwt_ttl`/`api_jwt_iss`：
        //   v10 用 JWT 做 API 鉴权；v11 全仓库没有 JWT 依赖（`composer.json`
        //   不含任何 jwt 包），鉴权走既有的不透明 Bearer token（`UserAuthService`/
        //   `AdminAuthService`，已各自测试覆盖），概念已被取代，不是同一个
        //   东西的配置化。
        // - `admin_login_verify`（登录验证码）：v11 目前没有 CAPTCHA 依赖或
        //   服务，定义一个"是否要求验证码"的开关而没有验证码本身可实现，
        //   会是一个打开后什么都不会发生的死开关，比 §11 警告的"定义了但
        //   没消费"更糟（那是站长看不出来，这个是站长打开后网站行为完全
        //   不变但配置项名字明确承诺了"验证码"），不定义。
        // - `admin_audit_*`： 起已纳入本 scope（见下方字段注释）。
        // - `anti_scrape_api_*`/`anti_scrape_index_*`（反爬虫限频）：v11 已有
        //   多处限频实现范式（`AdminAuthService`/`UserAuthService` 的固定
        //   窗口限流、`SocialRateLimiter`），但都是"服务内部按需读取自己的
        //   Valkey 计数器"这种专用实现，没有一个能直接套用到"任意前台路由
        //   的通用反爬"这个更泛化的场景——真要做需要一个新的全局限流中间件
        //   （覆盖 `web`/`api` 两个应用的路由分发点），是独立的基础设施
        //   工作，不是加几个配置字段就能完工，不在本包内顺手做。
        // - `security_headers_base`/`security_csp`/`security_csp_policy`：
        //   13F 当时只定义配置项与校验，真正生效需要的全局响应头中间件
        //   留给后续任务包——**阶段 19A 起已接入**（`SecurityHeaders`
        //   中间件，见上方「19A 字段变更」与该类文档），不再是"当前不
        //   生效"的占位配置。
        // 阶段 17「监控与安全」计划任务包 17D「异常访问与封禁」新增（扩充
        // 既有 `security` scope，不新建 scope——13F 已经占用了这个 scope
        // 名，`tests/Pest.php` 的 `DELETE FROM config WHERE scope IN (...)`
        // 里也已经有 `security`，不是新增取值）。均 `public => false`
        // （封禁阈值/白名单是本站防护姿态，同 13F 已有字段"公开等于告诉
        // 攻击者目前的防护参数"的口径）。
        //
        // 取舍 5 三件套在字段层面的落点：
        // - `anomaly_auto_block_enabled`：自动封禁总开关，默认开，
        //   `IpAccessGuard`/`AnomalyDetector` 只在打开时才会真的创建
        //   `ip_block` 行或拒绝写入类请求（仅作用于写入类端点，读取类
        //   超阈值走 `anomaly_throttle_duration_seconds` 降速，不受本
        //   开关影响——降速不是"封禁"）。
        // - `anomaly_ip_whitelist`：白名单，默认照 v10 `IpBanRepository::isProtected()`
        //   含回环（`127.0.0.0/8`/`::1/128`）与私网段（`10.0.0.0/8`/
        //   `172.16.0.0/12`/`192.168.0.0/16`/`fc00::/7`，），覆盖典型内网健康
        //   检查来源；对接具体 CDN 回源/外部健康检查探测源 IP 由站长
        //   按自己的部署拓扑追加）。**不仅约束自动封禁，也约束手动创建**
        //   （`IpBlockService::create()` 统一检查，见该类文档）——见交付
        //   报告"取舍 5 的更强解读"一节：手动封禁自己当前所在的回环/
        //   内网地址与自动封禁造成的后果（把站长自己锁在外面）完全相同，
        //   放开手动通道形同留了一个后门绕过取舍 5。
        // - 封禁原因：`ip_block.reason` 列（迁移
        //   `20260921000402_create_ip_block_table.php`），非空校验见
        //   `IpBlockCreateValidate`/`AnomalyDetector::disposeAnomaly()`。
        //
        // 各类型阈值/窗口：`high_freq`/`sensitive_path` 数据源是
        // `access_log`（阶段 17E，抽样后的 PV 级记录，按 `ip` 分组计数，
        // 窗口越长越接近真实流量但新鲜度越低）；`login_bruteforce` 复用
        // `AdminAuthService` 既有登录限流器按 IP 维度的 Valkey 计数器
        // （固定 15 分钟窗口，不需要单独的 `window_minutes` 字段——窗口
        // 由被复用的限流器自身决定，见 `AnomalyDetector` 类文档）；
        // `ua_anomaly` 数据源是 `admin_audit`（阶段 17A，只覆盖后台写入
        // 类请求，天然与"自动封禁只作用于写入类端点"同一人群，按
        // `ip_truncated`+`ua_category` 分组）。
        'security' => [
            // ：v10 顶层 `trusted_proxies`（AI 搜索配置页保存，`System.php:1490`；`mac_get_client_ip()` 消费），逗号分隔 IP/CIDR。
            // 与 env `TRUSTED_PROXIES`（`config('app.trusted_proxies')`）取并集，见 `ClientIp`。出厂空 = v10 缺省。
            'trusted_proxies'          => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 1000],
            'headers_baseline_enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            'csp_mode'                 => ['type' => 'enum', 'default' => 'off', 'public' => false, 'options' => ['off', 'enforce', 'report_only']],
            'csp_policy'               => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 2000],
            'csp_report_uri'           => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'xss_input_filter_enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            'xss_filter_admin'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'xss_skip_json'            => ['type' => 'bool', 'default' => true, 'public' => false],
            // 防爬虫限频：
            // `api_*` 按 IP 限制 API 应用（原生 `/api/*` 与旧入口 `api.php/*`）的请求频率，`api_search_*` 额外限制
            // 带搜索参数的请求，`api_exempt` 是逗号分隔的豁免路由（`controller/action` 小写）；`index_*` 限制前台搜索类
            // XHR 接口（`/api/search`、`/suggest`、`/hot`、`/history`，v10 `ajax/data|suggest|search_hot|search_history`）。
            'anti_scrape_api_enabled'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'anti_scrape_api_window_sec'        => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 5, 'max' => 86400],
            'anti_scrape_api_max'               => ['type' => 'int', 'default' => 120, 'public' => false, 'min' => 1, 'max' => 1000000],
            'anti_scrape_api_search_window_sec' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 5, 'max' => 86400],
            'anti_scrape_api_search_max'        => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 1, 'max' => 1000000],
            'anti_scrape_api_exempt'            => ['type' => 'string', 'default' => 'timming/index', 'public' => false, 'max' => 500],
            'anti_scrape_index_enabled'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'anti_scrape_index_window_sec'      => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 5, 'max' => 86400],
            'anti_scrape_index_max'             => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 1, 'max' => 1000000],

            // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
            // `app.admin_login_verify`，`Admin::login()` 消费，v10 出厂
            // 默认开启）。P4 起本字段默认 `true`，与 v10 出厂值一致（此前
            // 默认 `false` 是 19C 为避免发布当下现网站点突然要求验证码而
            // 刻意维持的现状，不属于「平滑迁移」允许的偏离）。开启时
            // `POST /admin/auth/login` 强制校验 `captcha_id`/`captcha_code`，
            // 校验失败 422 `captcha_invalid`；站长可手动关闭。
            'admin_login_verify' => ['type' => 'bool', 'default' => true, 'public' => false],

            // ：后台操作审计照 v10（`application/extra/maccms.php:160-164`，出厂全关；作者 2026-10-08 确认总开关照 v10
            // 默认关）。读取方 `AdminAuditRecorder`（开关、GET、追加脱敏、加密）与 `AdminAuditService`（解密查看）。
            // `admin_audit_crypto_secret` 为空时首次加密随机生成并写回（v11 没有 v10 派生用的 `cache_flag`）。
            'admin_audit_enabled'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'admin_audit_get'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'admin_audit_encrypt'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'admin_audit_crypto_secret' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'admin_audit_extra_redact'  => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 1000],

            // 任务包 PS D4「访问密码校验频控照 v10」：v10 只有「同一身份两次校验间隔
            // 不足 5 秒 -> 1003」（`mac_get_time_span("last_pwd")`），v11 早先自加的
            // 「同身份同内容 5 分钟最多 10 次」改为可选，默认关闭（= v10）。开启后
            // 在 5 秒间隔之外再叠加该计数限制。读取方 `?? false` 兜底。
            'password_attempt_limit' => ['type' => 'bool', 'default' => false, 'public' => false],

            'anomaly_auto_block_enabled'        => ['type' => 'bool', 'default' => true, 'public' => false],
            'anomaly_block_duration_seconds'    => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 60, 'max' => 2592000],
            'anomaly_throttle_duration_seconds' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 10, 'max' => 3600],
            'anomaly_ip_whitelist'              => ['type' => 'string_list', 'default' => [
                // ：照 v10 `IpBanRepository::isProtected()` 的 6 段（回环 127.0.0.0/8，不是只有 127.0.0.1）。
                '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7',
            ], 'public' => false],

            'anomaly_high_freq_threshold_count'      => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 1, 'max' => 1000000],
            'anomaly_high_freq_window_minutes'       => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 60],
            'anomaly_sensitive_path_threshold_count' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 1, 'max' => 100000],
            'anomaly_sensitive_path_window_minutes'  => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 60],
            'anomaly_sensitive_path_patterns'        => ['type' => 'string_list', 'default' => [
                '.env', '.git', 'wp-admin', 'wp-login', 'phpmyadmin', '.ssh', 'xmlrpc.php', 'id_rsa',
            ], 'public' => false],
            'anomaly_login_bruteforce_threshold_count' => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 1000],
            'anomaly_ua_threshold_count'               => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100000],
            'anomaly_ua_window_minutes'                => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 1, 'max' => 60],
            // ：照 v10 `monitor.access_track_enabled`/`access_err4_threshold`/`access_track_max_ip`/`retain_access_days`
            // （出厂值与钳制范围同 v10 `Monitor.php:280-289,770-774`）。`anomaly_track_enabled` 关闭时 `AnomalyDetector::run()`
            // 什么都不做（v10 `MonitorCron.php:77`），不影响既有封禁的执行（`IpAccessGuard`）与 `anti_scrape_*` 限频；
            // `anomaly_err4_threshold_count`：单 IP 1 分钟内 4xx 次数阈值；`anomaly_track_max_ip`：每类每轮最多处理的 IP 数；
            // `anomaly_retain_days`：`security:prune` 不传 `--days` 时 `access_anomaly` 的保留天数。
            'anomaly_track_enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'anomaly_err4_threshold_count' => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 5, 'max' => 100000],
            'anomaly_track_max_ip'         => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 50, 'max' => 2000],
            'anomaly_retain_days'          => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 1, 'max' => 365],
        ],
        // 阶段 13「系统设置与外部整合」计划任务包 13F 新增。对应 v10
        // `System.php` 的 `upload.watermark`/`watermark_location`/
        // `watermark_content`/`watermark_size`/`watermark_color`（v10
        // `application/common/model/Image.php::watermark()`）。均
        // `public => false`（后台运维参数，不对前台公开）。水印绘制由
        // `app\common\service\upload\WatermarkService` 统一消费，上传与
        // 采集图片链路均复用同一套重编码实现。
        // v10 `watermark_font`（水印字体文件路径）未纳入：v10 是站长可
        // 填的任意文件路径，v11 若照搬会是一个未经审校的服务端文件路径
        // 输入（路径穿越/任意文件读取的经典输入面），且 v10 本身也是
        // "留空则回退到内置字体文件"，站长基本不填；本包不引入这个输入面，
        // 真要支持自定义字体，字体文件应该走 13A 的 `annex` 上传台账
        // （校验后的对象存储 key）而不是裸文件路径字符串。
        'watermark' => [
            'mode'           => ['type' => 'enum', 'default' => 'text', 'public' => false, 'options' => ['text', 'image']],
            'image_annex_id' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0],
            'enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'location'       => ['type' => 'int', 'default' => 7, 'public' => false, 'min' => 1, 'max' => 9],
            'content'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 50],
            'size'           => ['type' => 'int', 'default' => 40, 'public' => false, 'min' => 1, 'max' => 500],
            'color'          => ['type' => 'string', 'default' => '#FF0000', 'public' => false, 'max' => 7],
        ],
        // 阶段 14「SEO、静态化、多域名」计划任务包 14E「URL 规则」新增。
        // 各内容类型的路由模板字符串，占位符白名单与语法规则见
        // `app\common\util\UrlRuleTemplate` 类文档（计划取舍 6：只接受
        // 8 个白名单占位符 `{id}`/`{en}`/`{type_id}`/`{type_en}`/`{year}`/
        // `{month}`/`{day}`/`{page}` 的纯字符串替换，不接受任意表达式，
        // 解析器不使用任何 eval 类机制）。内容类型清单固定为
        // `UrlRuleService::TYPES`，与 `ContentHitsFlusher::ALLOWED_TABLES`
        // 的既有白名单（vod/art/manga/actor/role/topic/website/live）
        // 保持一致，不新造一份。均 `public => false`（伪静态规则是后台
        // 运维参数，不对前台公开）、`required => true`（模板不允许被清空
        // 成空串——空模板无法生成任何路径，等同于把该内容类型的路由
        // 关掉，若真要关闭应在业务侧不暴露入口，不是靠清空模板）。
        // 结构性校验（占位符白名单/模板引擎语法/`..`／`//`／`?`／`#`／
        // 前后斜杠／同段多占位符／占位符重复）在 `assertUrlRuleConsistent()`
        // 里统一调用 `UrlRuleTemplate::isValidTemplate()`，不在 `type=string`
        // 的通用校验（`isValidString()`）里做——那一层只管长度/控制字符，
        // 与 `watermark.color` 的 `#RRGGBB` 格式校验同一分工先例。
        //
        // **当前未接入任何路由/渲染链路**：`UrlRuleService::build()`/
        // `parse()` 目前没有任何控制器或中间件调用，保存这些模板不会让
        // 前台路由或响应产生任何变化——实际的伪静态 rewrite 在 Caddy／
        // 前端路由层生效（计划取舍 6 原文），本包只交付「规则定义 + 反解
        // 能力」，见每个字段级 description 与 `docs/contracts/theme-seo.md`。
        //
        // 阶段 19「伪静态路由引擎」计划批次一 + 批次二
        // （）扩容：
        //
        // 1. **`<type>_id_mode`**（9 个新键，`int` 0/1/2，默认 `0`）：详情类
        //    页型的 `{en}`/`{type_en}` 占位符实际取值来源——`0` 数字主键转
        //    字符串（等价于 `{id}`）、`1` 该行既有 `en` 列（拼音/别名）、
        //    `2` `app\common\util\IdCodec`（移植 v10 `mac_alphaID()`）编码
        //    结果，对应 v10 `rewrite.<type>_id`（设计 §3.2/§3.3）。覆盖
        //    `vod`/`art`/`manga`/`actor`/`role`/`topic`/`website`/`live`
        //    （已有 8 个详情页型，`live_id_mode` 无 v10 先例，验收方决定
        //    第 3 条明确保留、标注 v11 原生新增）+ 新增的 `type_id_mode`
        //    （分类页，共 9 个）。**`play`/`down`/`manga_chapter` 不单独开
        //    `id_mode` 键**——这三个页型的主体内容分别是"某条视频"/
        //    "某部漫画"，其 `{en}` 呈现方式复用内容本身的 `vod_id_mode`／
        //    `manga_id_mode`，与 v10 `mac_url()` 的既有先例完全一致（设计
        //    §1.3 原文：`vod/detail`、`vod/play`、`vod/down` 几个 case 分支
        //    各自独立读同一个 `$config['rewrite']['vod_id']`，同一内容类型
        //    下全部页面的 id 呈现方式必须一致）——本批不为它们新增消费方，
        //    这条复用关系只在文档层面认领，留给接线批次（三/四）落地。
        // 2. **4 个新页型模板键**：`type`（分类页，路由 `type/:en`——注意该
        //    路由只携带 `en` 字符串参数、不含数字 `id`，因此默认模板用
        //    `{en}` 而不是 `{id}`，与其余 8 个默认用 `{id}` 不同，是路由
        //    形状本身决定的，不是本批引入的不一致）、`play`（播放页，路由
        //    `play/:id/:sid/:nid`）、`down`（下载页，路由
        //    `down/:id/:sid/:nid`）、`manga_chapter`（漫画章节页，路由
        //    `manga/:id/:sid/:nid`，对应 `Manga::chapter()`，与详情页
        //    `manga/:id` 分段数不同不冲突）。均 `required => true`、
        //    `max => 255`，默认值字面前缀取自各自路由的第一段，`play`/
        //    `down`/`manga_chapter` 默认模板含 `{sid}`/`{nid}`（新增占位符，
        //    见 `UrlRuleTemplate::PLACEHOLDERS`）——这是设计 §1.4 明确指出
        //    要修正的 v10 缺陷（v10 `path.vod_play` 默认模板不含
        //    `sid`/`nid`，同一视频不同集数/播放源会生成同一路径），v11
        //    默认模板从一开始就带上，不复刻这个缺陷。默认配置下这 4 个新
        //    模板与已有 8 个模板两两比较（含可选分页尾段展开）互不歧义，
        //    见 `assertUrlRuleConsistent()`。
        // 3. **`encode_key`/`encode_len`**：`IdCodec::encode()`/`decode()`
        //    的密钥与最短位宽，全类型共享一份（不按类型各开一份，与 v10
        //    `rewrite.encode_key`/`encode_len` 全局共享一致）。默认值照抄
        //    v10 `application/extra/maccms.php`
        //    （`encode_key => 'abcdefg'`、`encode_len => '6'`）。
        //    `encode_len` 的 `min:4,max:16` 是设计 §3.3 建议的工程量级
        //    （v10 本身不限制上下限，此处收紧是本批的选择：长度上限 16
        //    足够覆盖 `PHP_INT_MAX` 量级 id 的编码长度、下限 4 避免站长
        //    把它配成 1 这种几乎不起混淆作用的短位宽）。
        'url_rule' => [
            'vod'             => ['type' => 'string', 'default' => '/vod/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'art'             => ['type' => 'string', 'default' => '/art/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'manga'           => ['type' => 'string', 'default' => '/manga/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'actor'           => ['type' => 'string', 'default' => '/actor/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'role'            => ['type' => 'string', 'default' => '/role/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'topic'           => ['type' => 'string', 'default' => '/topic/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'website'         => ['type' => 'string', 'default' => '/website/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'live'            => ['type' => 'string', 'default' => '/live/{id}.html', 'public' => false, 'max' => 255, 'required' => true],
            'type'            => ['type' => 'string', 'default' => '/type/{en}.html', 'public' => false, 'max' => 255, 'required' => true],
            'play'            => ['type' => 'string', 'default' => '/play/{id}/{sid}/{nid}.html', 'public' => false, 'max' => 255, 'required' => true],
            'down'            => ['type' => 'string', 'default' => '/down/{id}/{sid}/{nid}.html', 'public' => false, 'max' => 255, 'required' => true],
            'manga_chapter'   => ['type' => 'string', 'default' => '/manga/{id}/{sid}/{nid}.html', 'public' => false, 'max' => 255, 'required' => true],
            'vod_id_mode'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'art_id_mode'     => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'manga_id_mode'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'actor_id_mode'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'role_id_mode'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'topic_id_mode'   => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'website_id_mode' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'live_id_mode'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'type_id_mode'    => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            'encode_key'      => ['type' => 'string', 'default' => 'abcdefg', 'public' => false, 'max' => 100],
            'encode_len'      => ['type' => 'int', 'default' => 6, 'public' => false, 'min' => 4, 'max' => 16],
        ],
        // 阶段 14「SEO、静态化、多域名」计划任务包 14B「页面缓存与失效」新增。
        // 均不对外公开（运维/安全参数）。`app\common\service\PageCacheService`
        // 是本组唯一消费方——它在 `get()`/`put()` 内部直接读这份配置，本组
        // 每个字段都会真实影响该 Service 的行为；但仓库内**当前没有任何
        // web/api 路由调用 `PageCacheService`**（页面渲染属于 `theme/`，本包
        // 明确不接线，见计划「前端不做」一节），因此在有路由/主题接入
        // `PageCacheService::get()`/`put()` 之前，改动本组任何字段都不会
        // 产生前台可观察的效果，只影响直接调用该 Service 的代码（本包测试、
        // 后续 14C/主题接入）——每个字段的 openapi 描述都按 §11 重复这一点，
        // 不指望读者从组级说明里推断。
        //
        // `disable_for_authenticated` 默认必须为 `true`：带个性化数据的响应
        // 进共享缓存是越权泄露（计划原文），这条默认值本身就是安全基线，
        // 不接受改成默认 `false`。
        //
        // `ttl_home`/`ttl_detail`/`ttl_category` 单位秒，只是兜底上限
        // （v11 取舍 2）——真正的失效手段是 `PageCacheInvalidator` 按标签
        // 精确失效，TTL 只保证"即使失效逻辑百密一疏，缓存也不会无限期
        // 陈旧"。上限统一定 86400（1 天），超过这个量级已经背离"页面缓存"
        // 的语义、更像离线静态归档。出厂 3600 = v10 `app.cache_time_page`
        // （`maccms.php:99`，v10 所有前台页共用这一个 TTL，）。
        'page_cache' => [
            // P4：v10 出厂 `cache_page=0`（application/extra/maccms.php），默认关闭。
            'enabled'                   => ['type' => 'bool', 'default' => false, 'public' => false],
            'disable_for_authenticated' => ['type' => 'bool', 'default' => true, 'public' => false],
            'ttl_home'                  => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 1, 'max' => 86400],
            'ttl_detail'                => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 1, 'max' => 86400],
            'ttl_category'              => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 1, 'max' => 86400],
            // ：数据缓存（v10 `app.cache_core` / `app.cache_time`，`maccms.php:96-97` 出厂 1 / 3600）。消费方是
            // `app\common\service\DataCache`（内容列表、详情、分类树、友链、搜索结果）；`data_ttl_seconds` 小于 1 时照 v10 `Init.php:124` 按 60。
            'core_enabled'     => ['type' => 'bool', 'default' => true, 'public' => false],
            'data_ttl_seconds' => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 0, 'max' => 31536000],
        ],
        // 阶段 14「SEO、静态化、多域名」计划任务包 14D「可选静态产物」新增，
        // 阶段 18「部署编排」计划任务包 18U「静态生成」扩充（见
        //  第 4.1 节，逐键
        // 对照 v10 `Make::opt()`/`maccms.php` `view`/`path` 两组配置，标注
        // 承载/不承载及理由）。均不对外公开。
        //
        // 前 4 键（`enabled`/`object_prefix`/`default_limit_type`/
        // `default_limit_vod`）是 14D 遗留，唯一消费方仍是
        // `php think static:build --scope=<home|type|vod> --limit=N`
        // （{@see \app\common\command\StaticBuild}），产物是 SEO 数据快照
        // JSON，落对象存储（取舍 1），本次不改动这条既有链路的行为。
        //
        // 后 4 键是 18U 新增，唯一消费方是
        // `app\common\service\seo\StaticWarmTaskService`/
        // `app\common\job\Static\WarmJob`——"生成"改为预热
        // `app\common\service\PageCacheService`（方案 B），产物是 Valkey
        // 页面缓存，不是文件，因此 18U **不新增**"路径/后缀规则"这一类
        // v10 `path` scope 风格的键（`url_rule` scope 已经承载了这类模板，
        // 见方案设计文档第 4.3 节，两处重复定义只会漂移）。`default_limit_
        // detail` 是新键，八个详情页型（vod/art/manga/actor/role/topic/
        // website/live）共用同一个上限，不按页型各开一键（验收方决定第 4
        // 条：键数量与精细度的取舍）；`default_limit_type`/`default_limit_
        // vod` 两个旧键继续只服务 14D 命令，18U 的 `type` 页型预热复用
        // `default_limit_type`（语义相同：一批要处理多少个分类行），
        // `vod` 详情页预热则并入新键 `default_limit_detail`，不再读旧的
        // `default_limit_vod`（该键因此只剩 14D 命令一个消费方，予以保留
        // 而不是删除/改名，因为 14D 命令的行为不在本次改动范围内）。
        'static' => [
            'enabled'            => ['type' => 'bool', 'default' => false, 'public' => false],
            'object_prefix'      => ['type' => 'string', 'default' => 'static', 'public' => false, 'max' => 100],
            'default_limit_type' => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 50000],
            'default_limit_vod'  => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 50000],
            // 18U 新增。取值域固定为 app/web 已支持的 10 个页型
            // （`StaticPageTypes::ALL`），逐个元素校验、去重、非空、不接受
            // 白名单外取值（`assertStaticConsistent()`，与 `lang.enabled`
            // 同一先例）。
            'page_types'            => ['type' => 'string_list', 'default' => ['home', 'type', 'vod'], 'public' => false],
            'default_limit_detail'  => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 50000],
            'force_refresh_default' => ['type' => 'bool', 'default' => false, 'public' => false],
            'warm_all_langs'        => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // 阶段 15「API 平台」计划任务包 15A「应用凭据」新增，不对外公开。
        // `log_retain_days`：`php think open-app-log:prune --days=N` 未显式
        // 传 `--days` 时的默认保留天数，`0`＝不自动清理，量级同
        // `notify.retain_days`（第三方应用调用流水，用于事后核对配额/
        // 排障，保留期不宜太短）。见迁移
        // `20260920000102_create_open_app_log_table.php`「分区 vs 定期归档」
        // 一节与 `docs/contracts/open-api.md`。
        // 阶段 15「API 平台」计划任务包 15C「配额与限流」扩充（延续 15A 已建的
        // `open_app` scope，不为本包另开新 scope——两批字段同属"第三方应用
        // 运行参数"这一主题，同 `seo` scope 13E/14C 两批字段共用一个 scope
        // 的既有先例）：`rate_limit_max`/`rate_limit_window_seconds` 是
        // `OpenApiQuotaService::assertWithinLimits()` 的限流阈值/窗口（取舍
        // 3，固定窗口，复用 `SocialRateLimiter`，`rate_limit_max=0` 时不限流，
        // 见该类文档），对全部应用统一生效（不是按应用可配置——当前只有
        // `daily_quota` 是按应用维度，落在 `open_app` 表本身，见迁移
        // `20260920000101_create_open_app_table.php`）。`quota_archive_days`
        // 是 `php think open-app-quota:archive --days=N` 未显式传 `--days`
        // 时的默认回溯天数，见该命令类文档。均不对外公开。
        'open_app' => [
            'log_retain_days'           => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 0, 'max' => 3650],
            'rate_limit_max'            => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 0, 'max' => 100000],
            'rate_limit_window_seconds' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 3600],
            'quota_archive_days'        => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 1, 'max' => 31],
        ],
        // 阶段 16「AI 与数据分析」计划任务包 16E「内容质量分」：
        // `ContentQualityService::computeBreakdown()` 六个分项的权重与两个
        // 打分门槛、CLI `quality:rebuild` 单批队列任务大小。权重是"分项
        // 在加权平均里的相对份额"，不要求总和为 100——服务层按
        // `分项分*权重 之和 / 权重之和` 归一化（权重之和为 0 时总分恒为
        // 0，避免除零），因此改单个权重也会让总分变化（`0` 表示该分项
        // 完全不计入总分，但分项分本身仍照常计算并在响应体里返回）。
        // `blurb_target_length`/`resource_target_count` 是"达到多少即
        // 该分项满分"的门槛，`duplicate_penalty` 是"同模块每多一条同名
        // 记录扣多少分"（下限 0，不会扣成负数）。均不对外公开。
        //  起存库的 `total_score` 是 v10 口径（权重在 `analytics.quality_weights`），这里的六个权重只影响
        // 六个诊断分项的加权平均（`computeBreakdown()` 返回的 `total_score`），不再写进存库总分。
        'content_quality' => [
            'weight_completeness'   => ['type' => 'int', 'default' => 25, 'public' => false, 'min' => 0, 'max' => 1000],
            'weight_blurb'          => ['type' => 'int', 'default' => 15, 'public' => false, 'min' => 0, 'max' => 1000],
            'weight_cover'          => ['type' => 'int', 'default' => 15, 'public' => false, 'min' => 0, 'max' => 1000],
            'weight_resource'       => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 0, 'max' => 1000],
            'weight_duplicate'      => ['type' => 'int', 'default' => 15, 'public' => false, 'min' => 0, 'max' => 1000],
            'weight_audit'          => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 1000],
            'blurb_target_length'   => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 2000],
            'resource_target_count' => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 1000],
            'duplicate_penalty'     => ['type' => 'int', 'default' => 34, 'public' => false, 'min' => 0, 'max' => 100],
            'rebuild_batch_size'    => ['type' => 'int', 'default' => 200, 'public' => false, 'min' => 1, 'max' => 2000],
        ],
        // 阶段 16「AI 与数据分析」计划任务包 16A「埋点收集与明细存储」新增，
        // 均不对外公开。`POST /api/pv`/`POST /api/events` 消费。
        //
        // `events`：事件名白名单（`app\common\service\analytics\
        // AnalyticsIngestService` 消费），开放任意值等于让前端把任意脏数据
        // 写进 `stat_event`、后续聚合无法建索引（派单原文）。默认列出的是
        // 一批有代表性的示例事件名，站长按站点实际前端埋点方案自行增删。
        // `event_prop_keys`：事件属性 JSON 的键白名单，跨全部事件名共用
        // 同一份（不按事件名分别定义——事件数量本来就不多，分别定义会让
        // 站长维护成本上升，且属性键本身的语义与具体事件强相关时前端自然
        // 只会传对应的键，白名单只负责"挡住完全不认识的键"这一层防线）。
        // `event_props_max_bytes`：单条事件属性 JSON（`json_encode()` 后）
        // 的字节数上限，超过 422（拒绝式，不做静默截断——截断 JSON 可能
        // 产生语法不完整的半截值）。
        // `batch_max_items`：`POST /api/events` 单批 `events` 数组元素个数
        // 上限，超过 422（拒绝式）。`batch_max_bytes`：单批 `events` 数组
        // 整体 `json_encode()` 后字节数上限，超过 422（拒绝式）——两者是
        // 两道独立防线，条数不多但单条属性很大、或条数很多但单条很小，都
        // 需要各自的上限单独拦。
        // `rate_window_sec`/`rate_limit_ip`/`rate_limit_visitor`（，作者
        // 2026-10-08 裁定照 v10）：v10 `api.analytics.*`，`Analytics::guardAnalyticsWrite()`
        // （`application/api/controller/Analytics.php:298-335`）先按来源 IP、请求带了
        // `session_id`（v10 `visitor_id`）再按访客限频，`/api/pv`、`/api/events` 各自计数；
        // `rate_limit_*` 为 0 表示不限。（作者 2026-11-10 给定容量口径：日活约 300 万、
        // 埋点峰值 1000 QPS）**有意偏离 v10 的 60/120/60**：`rate_limit_ip` 出厂 60000 =
        // 1000 QPS × 60 s，即使高峰大量请求挤进同一个 IP 桶（CDN 回源、CGNAT、误配）也吃得下整站
        // 峰值；`rate_limit_visitor` 出厂 600 = 单会话约 10 QPS 持续 60 秒，覆盖 `page_leave` 双触发
        // 与短时间连翻页。`rate_window_sec` 仍 60，窗口语义不变。v10 小站口径不再适合本产品面向的
        // 大规模站点；迁移只保留库里已有覆盖值，不改站长手工调过的数字。
        'analytics' => [
            'events' => ['type' => 'string_list', 'default' => [
                'vod_play_start', 'vod_play_complete', 'vod_favorite',
                'vod_share', 'search_submit', 'user_register', 'user_login', 'ad_click',
                // ：前台 beacon 的离开页事件与 v10 出厂即上报的广告曝光；打开白名单后这两项仍可用
                'page_leave', 'ad_impression',
            ], 'public' => false],
            'event_prop_keys' => ['type' => 'string_list', 'default' => ['mid', 'rid', 'type_id', 'keyword', 'duration', 'value', 'source', 'stay_ms', 'path'], 'public' => false],
            // （v10 `Analytics::isAllowedEventCode()` 只按正则 `/^[a-z0-9_:\-\.]{1,48}$/` 判定，属性不按键过滤）：打开后事件名只收
            // `events`、属性键只收 `event_prop_keys`（v11 原有的拒绝式白名单）。出厂关 = v10。
            'events_whitelist'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'event_props_max_bytes' => ['type' => 'int', 'default' => 2048, 'public' => false, 'min' => 1, 'max' => 65536],
            'batch_max_items'       => ['type' => 'int', 'default' => 50, 'public' => false, 'min' => 1, 'max' => 500],
            'batch_max_bytes'       => ['type' => 'int', 'default' => 65536, 'public' => false, 'min' => 1, 'max' => 1048576],
            'rate_window_sec'       => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1],
            'rate_limit_ip'         => ['type' => 'int', 'default' => 60000, 'public' => false, 'min' => 0],
            'rate_limit_visitor'    => ['type' => 'int', 'default' => 600, 'public' => false, 'min' => 0],
            // ：`POST /api/events` 的**独立**全站令牌预算（新 scope `events`，v11 运维增量）。
            // #1841 曾让 events 与搜索三条路由共用 `search.api_global_rate_*` 一个桶，生产 2026-11-10 埋点
            // 洪峰把桶顶到 8k–10k，连带把搜索卡在 3000/分钟；本组键只给 events 用，搜索仍读 `search` 组。
            // 出厂按 #1898 的容量口径（日活约 300 万、埋点峰值 1000 QPS）定 60000 / 60 s，
            // `global_rate_max=0` 关闭。读取方：ApiGlobalRateLimit（SCOPE_EVENTS）；挂载点 EventsGlobalRateLimit。
            'global_rate_max'        => ['type' => 'int', 'default' => 60000, 'public' => false, 'min' => 0, 'max' => 1000000],
            'global_rate_window_sec' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 86400],
            // （v10 `analytics.quality_rank_enabled`，`AiSearch::qualityRankEnabled()`）：AI 搜索站内资源的 SQL 兜底路径按内容质量分重排（仅影片、文章）。出厂关 = v10。
            'quality_rank_enabled' => ['type' => 'bool', 'default' => false, 'public' => false],
            // （v10 `analytics.track_region`，`AnalyticsServerTracker::regionEnabled()`）：埋点时按来源 IP 归属解析省份简码，写进 `stat_session.region_code`，供 `GET /admin/analytics/dimensions?dim_type=region` 聚合。出厂关 = v10 `'0'`；只存省份简码，不存原始 IP。
            'track_region' => ['type' => 'bool', 'default' => false, 'public' => false],
            // （v10 `analytics.server_track`，`AnalyticsServerTracker::isEnabled()`）：服务端在页面渲染时写 pageview
            // （`app\web\middleware\ServerPageviewTrack`），与前端 `POST /api/pv` 去重见 `AnalyticsIngestService::recordServerPv()`。出厂关 = v10 `'0'`。
            'server_track' => ['type' => 'bool', 'default' => false, 'public' => false],
            // （v10 `analytics.profile_window_days`，`Timming.php:339-343` + `UserProfileBuilder`）：会员画像统计窗口天数。
            // 出厂 30 = v10 `install/controller/Index.php:267-268`；读取方 `<1` 按 30 兜底（`UserProfileCalcService::windowDays()`）。
            'profile_window_days' => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 1],
            // （v10 `analytics.quality_weights`/`quality_fresh_halflife_days`，`ContentQualityScorer` + `Timming.php:242-248`）：
            // 内容质量总分四项权重与时效半衰期。出厂值 = v10 `install/controller/Index.php:256-268`；读取方按 v10 归一权重、半衰期 `<=0` 按 30
            // （`ContentQualityScorer::normalizeWeights()`/`freshness()`）。
            'quality_weights' => ['type' => 'decimal_map', 'keys' => ['behavior', 'interact', 'complete', 'fresh'], 'public' => false, 'min' => 0, 'max' => 1000,
                'default'                => ['behavior' => 0.35, 'interact' => 0.3, 'complete' => 0.2, 'fresh' => 0.15]],
            'quality_fresh_halflife_days' => ['type' => 'decimal', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 36500],
        ],

        // 阶段 16「AI 与数据分析」计划任务包 16D「AI 标注与 SEO 建议」新增。
        // 对应 v10 `configaicontent` 的 `enabled`/`batch_size`（16C 交接
        // 结论，见 「范围外与
        // 归属裁定」一节）。`auto_adopt_empty`（v10 "目标字段为空时自动落地"）
        // 16D 未实现， 照 v10 补上：生成完成后 tag/summary/type_id
        // 目标字段为空时自动采纳（`AiSuggestionService::autoAdoptEmpty()`）。
        //
        // `enabled`：批量入队总开关，关闭时 `POST /admin/ai/suggestions`
        // 422 `ai_content_disabled`（同 `search`/`comment` 等既定"功能
        // 开关"口径——功能被站长主动关闭，独立于通用 `forbidden`）。
        // `batch_size`：`POST /admin/ai/suggestions` 单批 `rids` 元素个数
        // 上限——批量入队直接决定当次消耗多少 AI 调用配额，需要一个独立于
        // `config.ai.daily_call_limit`（按天）的单批上限，防止一次请求就
        // 把当日配额打光。
        // `revoke_window_minutes`：接受后可撤销的时间窗口（分钟），v11
        // 取舍 1「可撤销窗口」，过期后 `POST /admin/ai/suggestions/{id}/
        // revoke` 返回 422 `ai_suggestion_revoke_window_closed`。
        // （v10 `System::configaisearch`，`System.php:1304-1683`）：v10 后台「AI 搜索配置」保存的
        // 一整套配置——模型与密钥、外部目录来源（TMDB/豆瓣/IMDb）、语义重排、限流与每日预算、熔断、登录门槛。
        // **本 scope 只存储配置，AI 搜索运行时能力（v10 的 `ai_chat`、`AiSearch`、外部目录同步）v11 尚未实现，
        // 当前没有任何读取方，改动不产生运行时效果**（同 `site.ads_dir` 先例）。独立于全局 `ai` scope：v10 的 AI
        // 搜索凭据与其它 AI 功能凭据是各自独立的一套，合并会改变迁移后的结果。出厂值 = v10（`AiSearch::getConfig()`
        // 默认值，`System.php:1497-1683` 回填一致；`require_login` 等反滥用键由 `Install::index` 补写，值相同）。
        //
        // `ConfigService` 的字段类型没有嵌套对象与浮点数，所以落成扁平键，键名规则：顶层标量键名与 v10 相同；
        // v10 `module.*`（八个开关）合并为 `module`（string_list，取值域 vod/art/manga/topic/actor/role/website，
        // v10 的 `plot` 开关不迁移——v11 没有剧情模块）；v10 `external_sources.*` 展平为 `ext_*`，三个来源为
        // `ext_tmdb_*`/`ext_douban_*`/`ext_imdb_*`；`semantic_weight`（浮点 0–1）改存整数百分比
        // `semantic_weight_percent`（0–100，迁移时 `round(v10值 × 100)`）；`external_domains` 是 string_list。
        // `api_key`、`google_books_api_key`、三个来源的 `api_key` 均 `secret => true`（`SecretMask`：回显掩码，
        // 提交占位串视为未修改；显式提交空串则清空，与其它 secret 字段一致）。
        //
        // 数值键的范围沿用 v10 保存时的钳制范围；v10 只有下界的键（`timeout`、`max_terms`、`min_query_len`、
        // `internal_result_limit`、`ext_cache_ttl`、`ext_sync_interval`）v11 补一个宽松的上界（类别 1：v10 是静默钳制，
        // v11 对越界输入 422）。`api_base`/`embedding_model` v10 留空时回默认值，v11 `required => true`（拒绝空串）。
        // 所有 URL 类字段（`api_base`、各来源的 `*_url`）是站长可写的出站目标，属 SSRF 面：保存前经
        // `SafeHttpClient::assertNotObviouslyBlocked()` 静态校验（字面量私网/回环/链路本地/保留地址拒绝，
        // 422 `ai_endpoint_blocked`），将来的消费者出站一律走 `SafeHttpClient::validateForSend()` 复检。
        'ai_search' => [
            'enabled'                 => ['type' => 'bool', 'default' => false, 'public' => false],
            'provider'                => ['type' => 'string', 'default' => 'openai', 'public' => false, 'max' => 40],
            'model'                   => ['type' => 'string', 'default' => 'gpt-4o-mini', 'public' => false, 'max' => 100],
            'response_language'       => ['type' => 'enum', 'default' => 'auto', 'public' => false, 'options' => ['auto', 'zh', 'en', 'ja', 'ko', 'fr', 'es', 'de', 'pt']],
            'api_base'                => ['type' => 'url', 'default' => 'https://api.openai.com/v1', 'public' => false, 'max' => 255, 'required' => true],
            'api_key'                 => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'                 => ['type' => 'int', 'default' => 12, 'public' => false, 'min' => 3, 'max' => 300],
            'max_terms'               => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 1, 'max' => 20],
            'min_query_len'           => ['type' => 'int', 'default' => 2, 'public' => false, 'min' => 1, 'max' => 100],
            'debug_log'               => ['type' => 'bool', 'default' => false, 'public' => false],
            'external_enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'external_domains'        => ['type' => 'string_list', 'default' => ['wikipedia.org', 'imdb.com', 'douban.com'], 'public' => false, 'max_items' => 50, 'item_max_len' => 255, 'item_required' => true],
            'external_max_links'      => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 10],
            'semantic_enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            'embedding_model'         => ['type' => 'string', 'default' => 'text-embedding-3-small', 'public' => false, 'max' => 100, 'required' => true],
            'semantic_weight_percent' => ['type' => 'int', 'default' => 45, 'public' => false, 'min' => 0, 'max' => 100],
            'semantic_candidates'     => ['type' => 'int', 'default' => 40, 'public' => false, 'min' => 8, 'max' => 64],
            'rate_limit_enabled'      => ['type' => 'bool', 'default' => true, 'public' => false],
            'rate_limit_window'       => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 10, 'max' => 3600],
            'rate_limit_max'          => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 500],
            'max_question_chars'      => ['type' => 'int', 'default' => 800, 'public' => false, 'min' => 0, 'max' => 8000],
            'require_login'           => ['type' => 'bool', 'default' => true, 'public' => false],
            'anon_captcha_after'      => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 500],
            'daily_budget'            => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 0, 'max' => 100000],
            'llm_call_cap'            => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 10],
            // ：AI 找片会话与流式响应（`/api/ai/responses`、`/api/ai/threads`、`/api/ai/suggest`）的开关。v10 只有一次性
            // `ai_chat`，新端点出厂关闭；`POST /api/ai/chat` 不受影响。还要 `enabled` 同时打开才生效。
            'responses_enabled'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'circuit_fail_threshold' => ['type' => 'int', 'default' => 8, 'public' => false, 'min' => 1, 'max' => 100],
            'circuit_hold_seconds'   => ['type' => 'int', 'default' => 1800, 'public' => false, 'min' => 30, 'max' => 86400],
            'anilist_enabled'        => ['type' => 'bool', 'default' => false, 'public' => false],
            // ：会员 AI **写**接口（`POST /api/ai/images`、`/api/ai/voice/transcriptions`、`/api/ai/playlists`）
            // 按会员与真实客户端 IP 双键限流。v11 增量（v10 无这三项能力），安全类偏离，
            // 出厂开启：不设限流时单个会员 / 同一来源的批量账号可以把站点级日预算打光。`member_write_rate_max=0` 关闭。
            // 读取方：`app\common\service\ai\MemberWriteRateLimit`；挂载点：`app\api\middleware\MemberWriteRateLimit`。
            'member_write_rate_window'   => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 10, 'max' => 3600],
            'member_write_rate_max'      => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 0, 'max' => 500],
            'google_books_enabled'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'google_books_api_key'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'catalog_per_source'         => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 8],
            'internal_result_limit'      => ['type' => 'int', 'default' => 8, 'public' => false, 'min' => 1, 'max' => 100],
            'module'                     => ['type' => 'string_list', 'default' => ['vod', 'art', 'manga'], 'public' => false, 'max_items' => 7, 'item_max_len' => 20, 'item_required' => true],
            'ext_enabled'                => ['type' => 'bool', 'default' => false, 'public' => false],
            'ext_use_live'               => ['type' => 'bool', 'default' => true, 'public' => false],
            'ext_use_cache'              => ['type' => 'bool', 'default' => true, 'public' => false],
            'ext_cache_ttl'              => ['type' => 'int', 'default' => 21600, 'public' => false, 'min' => 60, 'max' => 31536000],
            'ext_merge_limit'            => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 1, 'max' => 12],
            'ext_sync_interval'          => ['type' => 'int', 'default' => 21600, 'public' => false, 'min' => 300, 'max' => 31536000],
            'ext_tmdb_enabled'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'ext_tmdb_api_key'           => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'ext_tmdb_base_url'          => ['type' => 'url', 'default' => 'https://api.themoviedb.org/3', 'public' => false, 'max' => 255],
            'ext_tmdb_image_base_url'    => ['type' => 'url', 'default' => 'https://image.tmdb.org/t/p/w500', 'public' => false, 'max' => 255],
            'ext_tmdb_language'          => ['type' => 'string', 'default' => 'zh-CN', 'public' => false, 'max' => 20],
            'ext_tmdb_region'            => ['type' => 'string', 'default' => 'CN', 'public' => false, 'max' => 10],
            'ext_douban_enabled'         => ['type' => 'bool', 'default' => false, 'public' => false],
            'ext_douban_api_key'         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'ext_douban_search_url'      => ['type' => 'url', 'default' => 'https://movie.douban.com/j/subject_suggest?q=__query__', 'public' => false, 'max' => 500],
            'ext_douban_recent_url'      => ['type' => 'url', 'default' => 'https://movie.douban.com/j/search_subjects?type=movie&tag=%E7%83%AD%E9%97%A8&page_limit=__limit__&page_start=0', 'public' => false, 'max' => 500],
            'ext_douban_referer'         => ['type' => 'url', 'default' => 'https://movie.douban.com/', 'public' => false, 'max' => 255],
            'ext_douban_user_agent'      => ['type' => 'string', 'default' => 'Mozilla/5.0', 'public' => false, 'max' => 255],
            'ext_imdb_enabled'           => ['type' => 'bool', 'default' => false, 'public' => false],
            'ext_imdb_api_key'           => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'ext_imdb_search_url'        => ['type' => 'url', 'default' => 'https://v3.sg.media-imdb.com/suggestion/__prefix__/__query__.json', 'public' => false, 'max' => 500],
            'ext_imdb_recent_seed_query' => ['type' => 'string', 'default' => 'popular', 'public' => false, 'max' => 100],
            'ext_imdb_user_agent'        => ['type' => 'string', 'default' => 'Mozilla/5.0', 'public' => false, 'max' => 255],
        ],

        // 19J-2 内容翻译代理（，
        // 4.3、「验收方决定」第 1 条）：编辑页「翻译」按钮同步调用的翻译服务配置，
        // **独立于 `ai` scope**，不与 AI 标注/SEO 建议共用预算池（预算守卫按 scope 取
        // 配置与计数 key，见 `AiBudgetGuard`）。字段含义同 `ai` scope（`endpoint` 过 SSRF
        // 静态校验、`secret` 掩码回显、两个按日上限 `min=>1` 不支持 0＝不限）。
        // 出厂预算按 issue 建议值：`daily_call_limit=5000`（远高于人工编辑量的有限值）、
        // `daily_spend_limit_cents=1000000`（与单价 0 配套的大值）。
        // `rate_per_minute`/`rate_per_hour`：每管理员限频，出厂值即 v10
        // `mac_content_translate_rate_limit`（40 次/分钟、600 次/小时）；0 表示不限。
        'translate' => [
            'driver'                          => ['type' => 'string', 'default' => AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE, 'public' => false, 'max' => 20],
            'endpoint'                        => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'secret'                          => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'model'                           => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'timeout_seconds'                 => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 120],
            'max_output_tokens'               => ['type' => 'int', 'default' => 1024, 'public' => false, 'min' => 1, 'max' => 32000],
            'daily_call_limit'                => ['type' => 'int', 'default' => 5000, 'public' => false, 'min' => 1, 'max' => 1000000],
            'daily_spend_limit_cents'         => ['type' => 'int', 'default' => 1000000, 'public' => false, 'min' => 1, 'max' => 100000000],
            'cost_per_1k_output_tokens_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
            'rate_per_minute'                 => ['type' => 'int', 'default' => 40, 'public' => false, 'min' => 0, 'max' => 100000],
            'rate_per_hour'                   => ['type' => 'int', 'default' => 600, 'public' => false, 'min' => 0, 'max' => 1000000],
        ],

        'ai_content' => [
            'enabled'                         => ['type' => 'bool', 'default' => false, 'public' => false],
            'use_ai_search_credentials'       => ['type' => 'bool', 'default' => false, 'public' => false],
            'provider'                        => ['type' => 'enum', 'default' => 'openai', 'public' => false, 'options' => ['openai', 'claude', 'gemini', 'deepseek', 'qwen', 'glm']],
            'api_base'                        => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'api_key'                         => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'timeout'                         => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 5, 'max' => 300],
            'max_tokens'                      => ['type' => 'int', 'default' => 800, 'public' => false, 'min' => 256, 'max' => 32000],
            'auto_adopt_empty'                => ['type' => 'bool', 'default' => false, 'public' => false],
            'batch_size'                      => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 100],
            'revoke_window_minutes'           => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 10080],
            'driver'                          => ['type' => 'string', 'default' => AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE, 'public' => false, 'max' => 20],
            'endpoint'                        => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'secret'                          => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true],
            'model'                           => ['type' => 'string', 'default' => 'gpt-4o-mini', 'public' => false, 'max' => 100, 'pattern' => '/^[^<>{};]*$/u'],
            'timeout_seconds'                 => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 1, 'max' => 120],
            'max_output_tokens'               => ['type' => 'int', 'default' => 1024, 'public' => false, 'min' => 1, 'max' => 32000],
            'daily_call_limit'                => ['type' => 'int', 'default' => 500, 'public' => false, 'min' => 1, 'max' => 1000000],
            'daily_spend_limit_cents'         => ['type' => 'int', 'default' => 5000, 'public' => false, 'min' => 1, 'max' => 100000000],
            'cost_per_1k_output_tokens_cents' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1000000],
            'prompt_template'                 => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            'prompt_version'                  => ['type' => 'string', 'default' => 'v1', 'public' => false, 'max' => 40],
            // ：v10 插件 `addons/aicontent/config.php:150-172` 的输出语言，与 `ContentGenerator::buildPrompt()`
            // 读取的分类型提示词模板（空 = 回退 prompt_video，再回退 v10 内置默认）。读取方：`AiContentGenerateService`。
            'language'       => ['type' => 'enum', 'default' => 'zh-cn', 'public' => false, 'options' => AiContentGenerateService::LANGUAGES],
            'prompt_video'   => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            'prompt_article' => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
            'prompt_topic'   => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 4000],
        ],

        // 阶段 17「监控与安全」计划任务包 17E「访问日志」（取舍 7：
        // 「默认按比例抽样（可配），但错误响应与管理后台请求一律全量
        // 记录」）。`ConfigService` 的 `type` 枚举没有浮点数（{@see self::SCOPES}
        // 类文档），比例用百分比整数表达而不是 0-1 浮点数，`sample_rate=0`
        // 是合法取值（含义是"非错误、非后台请求一律不抽样，只记全量项"），
        // 不受取舍 8「保留期下限不可为 0」约束——那条约束管的是
        // `access-log:prune --days`，与抽样率是两个独立参数。见
        // `app\common\middleware\AccessLogSampler`。
        'access_log' => [
            'sample_rate' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 100],
        ],

        // 阶段 18「部署编排」计划任务包 18S「快捷菜单」（前端缺口 #1）：
        // 对应 v10 `application/extra/quickmenu.php`（后台首页/侧栏的自定义
        // 快捷入口）。`items` 每项沿用 v10 "名称,地址" 格式的单行字符串，
        // **后端只存不解析**——地址段是 v10 时代的后台内部路由/外部链接
        // 混合写法（如 `system/config`、`//www.baidu.com/`），与 v11 的
        // 路由/权限体系无关，解析、校验目标是否可达是前端（`admin-ui`）
        // 的职责，不在本组定义范围内。`max_items`/`item_max_len`/
        // `item_required` 是 `string_list` 类型新增的可选约束键（见
        // `assertType()`/`isStringList()`），本组是第一个使用方：最多 100
        // 项、单项去首尾空白后非空、不超过 255 字符、不允许换行（复用
        // `isValidString()` 已有的单行文本字符集校验，即
        // `FormatCharGuard::hasDisallowedChar()`）。
        //
        // 阶段 18「部署编排」计划任务包 18V「配置逐组评估与对齐」改口：
        // 默认值改为**空数组**（不再取 v10 出厂的 5 条演示条目——那是
        // v10 安装向导写死的示例菜单"测试系统模块菜单"/"测试远程地址
        // 菜单"/…，对新站长没有实际意义，见
        //  第 5 节）。
        'quickmenu' => [
            'items' => ['type' => 'string_list', 'default' => [], 'public' => false, 'max_items' => 100, 'item_max_len' => 255, 'item_required' => true],
        ],

        // 阶段 18「部署编排」计划任务包 18S「监控设置」（前端缺口 #13）：
        // v10 `monitor` 组 15 个键逐一对照阶段 17（指标/告警/访问日志/
        // 安全）已交付能力后的评估结果见
        // 
        // 「评估结果」小节与 `docs/contracts/admin-monitor.md`。本组只
        // 保留一个键——其余键或已由其它 scope/告警规则承载、或 v11 没有
        // 对应能力，均不重复建键（不允许"只加键不接线"）。
        //
        // `metric_retain_days`：对应 v10 `retain_hour_days`（v10 分钟粒度
        // `retain_min_days` 在 v11 没有对应存储——v11 的分钟粒度指标只存在
        // Valkey、TTL 固定 2 小时，是衔接每小时 rollup 的实现细节，不是
        // 可配置的按天留存策略，见 `MetricsService` 类文档「数据模型」
        // 一节）。v11 已有对应运行时行为：`php think metric:prune` 清理
        // `metric_hour`，但保留天数此前写死在
        // `MetricPruneService::DEFAULT_DAYS`（未显式传 `--days` 时，
        // scheduler 的 `metric_prune` 定时项也从不传参，见
        // `ScheduleRegistry`），本包把它接成"未传 `--days` 时读本配置"
        // （`app\common\command\MetricPrune::execute()`），默认值与原
        // 常量保持一致（90），不改变现有默认行为。
        //
        // （访问风控日志配置，v10 `System::configuseraccess`，
        // `System.php:505-573`）：v10 把下面六个键同样存放在 `monitor` 段，v11 沿用
        // 键名与所在 scope、出厂值 = v10（`Install::index` 写入）。`user_access_log_enabled`
        // 日志总开关（缺省视为开，风控不能靠站长记得手动开）；`user_access_throttle_min`
        // 写入节流分钟数（0 = 不节流）；`retain_user_access_days`/`user_access_anonymize_days`
        // 保留与匿名化期限（0 = 不匿名化；`anonymize >= retain` 时 v10 静默钳成
        // `retain - 1`，v11 对非法输入收紧为 422，见 `assertMonitorConsistent()`）；
        // `user_access_fail_ip_window`/`user_access_fail_ip_cap` 是 v10 的两个隐藏键
        // （后台无表单，但 `UserAccessLog::record()` 读取）：同一 IP 在窗口内可写入的
        // `login_fail` 上限（0 = 不封顶）。读取方：`UserAccessLogWriter`（写入三道门）、
        // `UserAccessPurgeAction`（未传参时的保留/匿名化期限）。
        // （在线升级检查，v10 页眉更新提示）：`check_url` 是版本清单地址（出厂空串 = 未配置，
        // 不发出站请求；官方发布渠道待作者提供，见 issue「待确认」1）。只接受空串或 http(s) 绝对地址。
        // 读取方：`app\common\service\update\UpdateCheckService`。
        'update' => [
            'check_url' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            // （协议 §8、§13.1）：通道、通知开关、站点安装授权、普通检查间隔。
            // （作者 2026-11-05 决定）：`auto_install_security` 出厂 **true**，缺键读取方也兜底 true
            // （旧站点没有这一行同样生效）。仍然只有「官方验签通过 + security 补丁 + 兼容性通过」才自动安装，
            // 普通更新必须管理员确认；站长可在后台一键关闭（`setPolicy()` 同时写配置与本列）。
            'channel'               => ['type' => 'enum', 'default' => 'stable', 'public' => false, 'options' => ['stable', 'security']],
            'auto_install_security' => ['type' => 'bool', 'default' => true, 'public' => false],
            // 普通检查间隔（分钟）：不得低于协议 §8 的 15；security 通道始终 900 s，不受此键影响。
            'check_interval_minutes' => ['type' => 'int', 'default' => 360, 'public' => false, 'min' => 15, 'max' => 1440],
            // （协议 §18）：公开「唤醒检查」触发器 `POST /api/update/wake` 的开关。
            // 默认开启，缺键兜底开启（旧站点没有这一行也生效）；关闭时该端点 404。
            // 打开它**不等于**允许自动安装：安装仍由 `auto_install_security`、签名、时效与兼容性共同决定。
            // 读取方：`app\common\service\update\UpdateWakeService::enabled()`。
            'wake_enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
        ],
        'monitor' => [
            // ：照 v10 `monitor.enabled`/`req_metrics_enabled`/`req_sample_rate`/`slow_ms`/`retain_min_days`，出厂值 = v10 安装默认
            // （`install/controller/Index.php:300-306`），范围 = v10 后台钳制（`admin/controller/Monitor.php:290-298`）。`enabled`：监控总开关，
            // 关闭时监控类计划任务与 `api.php/monitor/cron` 不跑（`MonitorSwitch`）；`req_metrics_enabled`/`req_sample_rate`/`slow_ms`：
            // `RequestMetricsMiddleware` 的请求指标开关、采样百分比、慢请求阈值毫秒；`retain_min_days`：分钟粒度指标 `metric_minute` 保留天数。
            'enabled'             => ['type' => 'bool', 'default' => true, 'public' => false],
            'req_metrics_enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            'req_sample_rate'     => ['type' => 'int', 'default' => 100, 'public' => false, 'min' => 1, 'max' => 100],
            'slow_ms'             => ['type' => 'int', 'default' => 1000, 'public' => false, 'min' => 50, 'max' => 60000],
            'retain_min_days'     => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 14],
            'metric_retain_days'  => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 1, 'max' => 3650],
            'resource_scope'      => ['type' => 'enum', 'default' => 'auto', 'public' => false, 'options' => ['auto', 'container', 'host']],
            'resource_disk_paths' => ['type' => 'string_list', 'default' => [], 'public' => false],
            // （HM-2）：资源采样总开关，默认开；关闭后 `metric:sample-resources` 直接退出、不写任何 Valkey 键。
            'resource_sample_enabled' => ['type' => 'bool', 'default' => true, 'public' => false],
            // （对齐总表 P2-10）：告警外部推送渠道的全局凭据。出厂全空。
            'webhook_url' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            // ：外部心跳地址（v10 `monitor.heartbeat_url`，出厂空 = 不发）。读取方：`MonitorHeartbeatPinger`。
            'heartbeat_url'    => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 500],
            'webhook_secret'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'telegram_token'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'telegram_chat_id' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'dingtalk_token'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'dingtalk_secret'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'wecom_key'        => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            'serverchan_key'   => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 200, 'secret' => true],
            // ：照 v10 `AlertNotifier.php:177-230`、`PushHttp.php:111-113`，出厂值 = v10（`Monitor.php:758-762`）。
            // `notify_user_ids`：告警站内信收件会员（前台会员 ID，逗号分隔；空 = 不发）。`alert_emails`：mail 渠道规则没填收件人时的收件人
            // （逗号分隔；空时回退 `site.email`）。`webhook_allow_private`：告警外部渠道与外部心跳放行私网/回环/链路本地地址（照 v10 不再做 IP 判定）。
            'notify_user_ids'            => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'alert_emails'               => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255],
            'webhook_allow_private'      => ['type' => 'bool', 'default' => false, 'public' => false],
            'notify_max_per_run'         => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 1000],
            'notify_time_budget_ms'      => ['type' => 'int', 'default' => 8000, 'public' => false, 'min' => 500, 'max' => 600000],
            'notify_budget_hour'         => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 0, 'max' => 100000],
            'user_access_log_enabled'    => ['type' => 'bool', 'default' => true, 'public' => false],
            'user_access_throttle_min'   => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 1440],
            'retain_user_access_days'    => ['type' => 'int', 'default' => 90, 'public' => false, 'min' => 1, 'max' => 365],
            'user_access_anonymize_days' => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 365],
            'user_access_fail_ip_window' => ['type' => 'int', 'default' => 3600, 'public' => false, 'min' => 60, 'max' => 86400],
            'user_access_fail_ip_cap'    => ['type' => 'int', 'default' => 200, 'public' => false, 'min' => 0, 'max' => 100000],
        ],

        // 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1：对应 v10
        // `user` scope 邀请奖励整组（ 第 3 节）。独立成 scope 而不塞进 `user`——理由与
        // `cash` 一致：邀请/分佣是独立产品域，`user` 只管账号本身的开关。
        // 保留 v10 键名前缀（`invite_reg_points` 等），仅去掉与本 scope
        // 语义重复的 `invite_` 前缀（`invite_reward_status`→`milestone_status`，
        // 避免与 `reward_status`——三级分佣总开关——混淆，v10 这两个词本身
        // 就容易读混）。全部字段默认值取 v10 出厂值（P4 对齐，迁移后结果
        // 与 v10 一致）。19I-1 接线 `invite_reg_points`/`invite_visit_points`/
        // `invite_visit_daily_limit`/`milestone_status`/`milestone_tiers`；
        // `reward_status`/`reward_ratio*`（三级消费分佣）由 19I-2 接线
        // （`GroupUpgradeService::upgrade()`/`ContentUnlockService::
        // unlock()`，见 `app\common\service\trade\InviteCommissionService`），
        // 这里一次性建好整组字段（设计文档取舍：两批都要碰同一处 SCOPES
        // 数组，必须串行，不拆两次改）。
        'invite' => [
            // 被邀请人注册成功时，邀请人得到的积分。0=关闭。对应 v10
            // user.invite_reg_points（默认 10，P4 起 v11 默认同 v10）。
            'invite_reg_points' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0],

            // 邀请人从下线访问推广链接得到的积分，每次触发额度。0=关闭。
            // 对应 v10 user.invite_visit_points（默认 1，P4 起 v11 默认同 v10）。
            'invite_visit_points' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 0],

            // 同一 (邀请人, 访客 IP) 组合每日最多计奖励的次数上限，仅在
            // invite_visit_points>0 时生效。对应 v10 user.invite_visit_num
            // （默认 1）。
            'invite_visit_daily_limit' => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1],

            // 三级消费分佣总开关。对应 v10 user.reward_status（默认 1，
            // P4 起 v11 默认同 v10）。19I-2：InviteCommissionService 接线点。
            'reward_status' => ['type' => 'bool', 'default' => true, 'public' => false],

            // 一/二/三级分佣比例，单位百分比整数（10 表示 10%）。对应 v10
            // user.reward_ratio/reward_ratio_2/reward_ratio_3
            // （默认 10/30/50）。19I-2：InviteCommissionService 接线点。
            'reward_ratio'   => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 100],
            'reward_ratio_2' => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 100],
            'reward_ratio_3' => ['type' => 'int', 'default' => 50, 'public' => false, 'min' => 0, 'max' => 100],

            // 邀请人数里程碑总开关。对应 v10 user.invite_reward_status
            // （无默认值声明，视为关）。
            'milestone_status' => ['type' => 'bool', 'default' => false, 'public' => false],

            // 里程碑梯度表，JSON 字符串：[{"count":int>0,"group_id":int,
            // "duration":"day"|"week"|"month"|"year","points":int>=0}, ...]，
            // count 必须为正整数且互不相同；group_id=0 表示该档不提权、
            // 只发积分。写入时只做格式合理性校验（见
            // `assertInviteMilestoneTiersValid()`），不校验 group_id 是否
            // 指向一个当前存在/启用的组——组状态运行时可变，那属于发放
            // 时（`InviteMilestoneService::applyIfEligible()`）的应用侧
            // 兜底判断，不是配置写入时的强约束。对应 v10 user.invite_reward
            // （数组，无默认值，需站长手工配置）。
            'milestone_tiers' => ['type' => 'string', 'default' => '[]', 'public' => false, 'max' => 4000],
        ],
        // 阶段 19「微信公众号对接」计划（）：v10 `weixin.*` 25 键的 1:1 映射（设计 §3），
        // `duijie`（对接域名提示）改为只读派生值、不落库（见
        // `app\admin\controller\Config::show()` 对 `scope=weixin` 的特判，
        // 值取 `DomainResolver::canonicalDomain() . '/api/wechat'`），因此
        // 这里是 24 个 v10 映射字段 + 1 个 v11 新增的
        // `timestamp_tolerance_seconds`（验收方决定 2：POST 验签时间戳
        // 容差做成可调键，默认 300 秒，见设计 §5.4/§13 问题 2）。P4 起
        // `status`/`guanzhu`/`wuziyuan` 默认取 v10 出厂值（`token` 仍为空，
        // 验签必败，见 `WechatSignatureService::verifySignature()`）；其余
        // 字段默认空值/0，示例数据（`gjc*` 等）不照抄。真正的签名校验/消息分发见
        // `app\common\service\wechat\WechatSignatureService`/
        // `WechatMessageDispatchService`，本组只是配置定义。
        //
        // `sousuo`/`wuziyuanlink`/`gjci*`/`gjcl*` 用既有 `url` 类型——这比
        // v10「不是 http 开头就自动补 http://」更严格（`url` 类型的写入
        // 校验只接受空串/`http(s)://...`/单斜杠开头的站内相对路径，裸域名
        // 如 `example.com` 会在保存时就被拒绝），v10 那处运行时补全逻辑
        // 因此在 v11 变成永远不可达的死代码，不迁移（同 §1.8「架构升级
        // 带来的免费加强」的既定口径），`WechatMessageDispatchService`
        // 直接使用配置值拼接，不做运行时归一化。
        'weixin' => [
            'status' => ['type' => 'bool', 'default' => true, 'public' => false],
            'token'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100, 'secret' => true],

            // POST 消息推送验签的时间戳容差（秒）。验收方决定 2：默认 300
            // 秒，覆盖微信官方文档「5 秒超时、最多重试 3 次」的失败重试
            // 窗口并留出余量（设计 §5.4）。v10 无对应键——v10 POST 完全
            // 不验签（设计 §0/§5.3），这是 v11 新增的防线。
            'timestamp_tolerance_seconds' => ['type' => 'int', 'default' => 300, 'public' => false, 'min' => 60, 'max' => 3600],

            // POST 消息推送限频阈值（设计 §5.4，本包 WX-4 把原先硬编码在
            // `WechatSignatureService::RATE_LIMIT_MAX`/`RATE_LIMIT_WINDOW_SECONDS`
            // 的两个常量做成可调配置键，默认值不变（120/60），min/max 同
            // 其它整数类配置键的通用防御性钳制，不是本设计新发明的规则）。
            // v10 无对应键——v10 完全没有限频（设计 §0）。
            //
            // **读取方兜底**（`app\api\controller\Wechat::verify()`/
            // `receive()`）：直接下标访问 `$config['rate_limit_max']` 曾在
            // 计划 19A-2 事故里证明是危险写法（发布新增字段但旧缓存未随之
            // 失效时触发 `Undefined array key`）——`ConfigService::get()`
            // 的两道防线（指纹失效 + `reconcileWithDefinition()`）已经在
            // scope 级别保证返回的键集合与当前定义一致，但消费方仍用
            // `?? self::DEFAULT_*` 做第二层防御，双保险，不单独依赖上游
            // 承诺（同 「类文档承诺失败必然可感知，要逐个核对
            // 覆盖了哪几种失败形态」的谨慎口径）。
            'rate_limit_max'            => ['type' => 'int', 'default' => 120, 'public' => false, 'min' => 1, 'max' => 100000],
            'rate_limit_window_seconds' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 1, 'max' => 3600],

            // 搜索兜底分支生成链接时的域名前缀，允许留空——留空时生成的
            // 链接不加域名前缀，直接是相对路径（设计 §7.2，与 v10 同构）。
            'sousuo' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],

            // 关注欢迎语／搜索无结果提示文案，允许换行。
            'guanzhu'      => ['type' => 'multiline_string', 'default' => '欢迎关注', 'public' => false, 'max' => 600],
            'wuziyuan'     => ['type' => 'multiline_string', 'default' => '没找到资源，请更换关键词或等待更新', 'public' => false, 'max' => 600],
            'wuziyuanlink' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],

            // 搜索结果链接类型：0=详情页 1=播放页 2=搜索结果页（单条）。
            'bofang' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 2],
            // 回复消息形态：0=图文（单条卡片） 1=纯文字（编号列表）。
            'msgtype' => ['type' => 'int', 'default' => 0, 'public' => false, 'min' => 0, 'max' => 1],

            // 4 个固定关键词位——v10 写死的 `elseif` 链，不是循环，没有第
            // 5 位，v11 照抄 4 个，不擅自扩展成可变长数组（设计 §12
            // 「范围外」）。`gjc*` 是匹配子串，`gjcm*` 是命中后的展示
            // 文案，`gjci*` 是配图 URL，`gjcl*` 是跳转链接（管理员直接
            // 填绝对 URL，不经过任何 URL 生成逻辑）。
            'gjc1' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 50],
            'gjc2' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 50],
            'gjc3' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 50],
            'gjc4' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 50],

            'gjcm1' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'gjcm2' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'gjcm3' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],
            'gjcm4' => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100],

            'gjci1' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjci2' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjci3' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjci4' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],

            'gjcl1' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjcl2' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjcl3' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
            'gjcl4' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255],
        ],

        // 阶段 19 任务包 P1-8「主题呈现层配置」（对齐总表 P1-8，设计
        //  §1.9/§3.7、
        // 验收方决定第 1 条）：v10 `application/extra/maccms.php` 的
        // `play` 组（播放器嵌入组件外观参数，15 键），存储/消费路径是
        // `application/admin/controller/System.php::configplay()`——
        // 该方法类文档已核实"参数的唯一数据源是 `static/js/
        // playerconfig.js`，`extra/maccms.php` 的 `play` 节点从未被读取"，
        // 即 v10 自己已经放弃"写配置文件"这条路径，改为把 15 个键序列化
        // 后用字符串替换写进静态 `.js` 文件供前台 `<script>` 直接引用——
        // 这属于本地文件写入，与无状态铁律冲突，v11 换成"配置入库 + 公开
        // 端点下发"（`GET /api/site` 的 `play` 子对象，见
        // `publicSite()`），不写任何本地文件。
        //
        // **与 `mctheme.php` 的 `theme.play`（`height`/`notice` 两键）是
        // 完全独立、互不重叠的两个配置面**，不要混淆——那两键随
        // `theme_display_config` 表走（`ThemeDisplayConfigService`），
        // 不在本 scope。
        //
        // v10 `System::configplay()` 对提交内容只做 CSRF 校验，不对任何
        // 单个字段做格式/长度/类型校验（`input('','','htmlentities')`
        // 后整包序列化写入）。v11 不照抄"零校验"，沿用本类对全部 scope
        // 一视同仁的通用类型系统（字符串长度上限、URL 格式、整数范围、
        // 布尔类型）——这不是新发明一套针对 `play` 的专门规则，只是把
        // 已经套在其它 43 个 scope 上的同一套约束照常应用一遍。
        //
        // 全部字段 `public => true`：v10 里这 15 个键最终去向是打包进
        // 一份任何访客都能直接读取的静态 `.js` 文件，本来就是 100% 公开
        // 数据，标 `public` 没有信息泄露风险（与 `mctheme.php`/
        // `theme_display_config` 同一处置原则）。
        //
        // `prestrain`/`buffer` 默认值：v10 出厂默认指向 v10 官方 CDN
        // （`union.maccms.la`），v11 改为空串——不照抄具体第三方域名
        // （同 §1.6「不沿用具体默认渠道地址」的既定处理原则），空值时
        // 的兜底文案/资源由 `theme/` 自行决定（不在本包范围）。
        //
        // `colors` 默认值原样保留 v10 出厂值（含其中一段 `FFFFF` 只有
        // 5 位十六进制、并非合法颜色值的历史数据瑕疵）——默认值不经过
        // `assertType()`（见 `defaultsFor()`），只有站长以后主动 PUT 改
        // 这个字段时才会按 `type=string` 的通用长度/控制字符规则校验，
        // 不强行"顺手修正"这个与本次任务无关的历史瑕疵，保持"默认值与
        // v10 逐键一致"这条验收口径。
        'play' => [
            'width'     => ['type' => 'string', 'default' => '100%', 'public' => true, 'max' => 20],
            'height'    => ['type' => 'string', 'default' => '100%', 'public' => true, 'max' => 20],
            'widthmob'  => ['type' => 'string', 'default' => '100%', 'public' => true, 'max' => 20],
            'heightmob' => ['type' => 'string', 'default' => '100%', 'public' => true, 'max' => 20],
            'widthpop'  => ['type' => 'string', 'default' => '0', 'public' => true, 'max' => 20],
            'heightpop' => ['type' => 'string', 'default' => '600', 'public' => true, 'max' => 20],
            // 弹窗/预加载广告页倒计时秒数（v10 `second`），防御性上限
            // 10 分钟——v10 无上限，属于本类对全部 int 字段的通用约束
            // （同 `upload.image_quality` 等既有先例）。
            'second'    => ['type' => 'int', 'default' => 5, 'public' => true, 'min' => 0, 'max' => 600],
            'prestrain' => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 255],
            'buffer'    => ['type' => 'url', 'default' => '', 'public' => true, 'max' => 255],
            'parse'     => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 255],
            'autofull'  => ['type' => 'bool', 'default' => false, 'public' => true],
            'showtop'   => ['type' => 'bool', 'default' => true, 'public' => true],
            'showlist'  => ['type' => 'bool', 'default' => true, 'public' => true],
            'flag'      => ['type' => 'bool', 'default' => false, 'public' => true],
            'colors'    => [
                'type'    => 'string',
                'default' => '000000,F6F6F6,F6F6F6,333333,666666,FFFFF,FF0000,2c2c2c,ffffff,a3a3a3,2c2c2c,adadad,adadad,48486c,fcfcfc',
                'public'  => true,
                'max'     => 500,
            ],
        ],
        'plugin_market' => [
            'enabled'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'catalog_url' => ['type' => 'url', 'default' => 'https://api.maccms.ai/plugins/catalog.json', 'public' => false, 'max' => 255],
            'cache_ttl'   => ['type' => 'int', 'default' => 10800, 'public' => false, 'min' => 60, 'max' => 604800],
            'rate_limit'  => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 1, 'max' => 1000],
            'public_key'  => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000, 'secret' => true],
            // （PLG-5）：版本保留份数。v10 无对应项（v10 升级插件直接覆盖目录），出厂值取设计文档 3.3 节：本地缓存 3 份、对象存储 10 份。
            // `storage_keep_versions` 下限 3，保证回滚目标一定存在；当前 `plugin.market_version` 指向的版本不计入份数、永远保留。
            'cache_keep_versions'   => ['type' => 'int', 'default' => 3, 'public' => false, 'min' => 1, 'max' => 20],
            'storage_keep_versions' => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 3, 'max' => 100],
            // ：未签名包上传（`POST /admin/plugin-market/upload`）照 v10 `Addon::local()`（只要 `addon/local` 权限，无确认、无扫描），
            // v11 原有的三道收紧做成开关、出厂关闭。
            'upload_require_super_admin' => ['type' => 'bool', 'default' => false, 'public' => false],
            'upload_require_confirm'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'upload_code_scan'           => ['type' => 'bool', 'default' => false, 'public' => false],
            // v10 `maccms.addon.require_local_signature` / `local_public_key`（`AddonSecureInstaller.php:61-66`、`:469-489`）：
            // 包带 `package.sig` 就验（RS256），开关打开时不带签名拒绝。v10 出厂无此段 = 不要求、无公钥。
            'require_local_signature' => ['type' => 'bool', 'default' => false, 'public' => false],
            'local_public_key'        => ['type' => 'multiline_string', 'default' => '', 'public' => false, 'max' => 10000, 'secret' => true],
            // ：v10 `addon_cloud.legacy_catalog`（`Addon.php:163-170`，未配置即开、显式 '0' 关）：本地插件列表只读合并
            // 旧目录 api.maccms.com 的展示信息。
            'legacy_catalog' => ['type' => 'bool', 'default' => true, 'public' => false],
            // ：v10 `addon_cloud.mock`（`AddonCloudService.php:51`，出厂 0）：开时目录读仓库内 mock 骨架、不验签，禁止安装。
            'mock' => ['type' => 'bool', 'default' => false, 'public' => false],
        ],
        // ：v10 `maccms.db.part_size`/`compress`/`compress_level`（出厂 `maccms.php:15-17`），备份分卷与 gzip 压缩
        // （`application/common/util/Database.php:46-102`）。v10 无上下限；分卷下限 1024 字节防止每行一卷，上限为 int32。
        'database' => [
            'backup_part_size'      => ['type' => 'int', 'default' => 20971520, 'public' => false, 'min' => 1024, 'max' => 2147483647],
            'backup_compress'       => ['type' => 'bool', 'default' => true, 'public' => false],
            'backup_compress_level' => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 1, 'max' => 9],
        ],
        // （TPL-2）：v10 `maccms.template_cloud`（`TemplateCloudService.php:36-47` 的缺省值即出厂值；v10 出厂 `maccms.php` 不含该段）。
        // `cache_ttl` 下限 60 同 v10 `max(60, cache_ttl)`，上限与 `plugin_market` 同。
        'template_market' => [
            'enabled'     => ['type' => 'bool', 'default' => false, 'public' => false],
            'catalog_url' => ['type' => 'url', 'default' => 'https://api.maccms.ai/templates/catalog.json', 'public' => false, 'max' => 255],
            'cache_ttl'   => ['type' => 'int', 'default' => 10800, 'public' => false, 'min' => 60, 'max' => 604800],
        ],
    ];

    /** {@see uploadLimits()} 回给内容编辑页的 `upload` 键。 */
    private const UPLOAD_LIMIT_KEYS = [
        'image_exts', 'image_max_size', 'video_cover_exts', 'video_cover_max_size', 'subtitle_exts', 'subtitle_max_size',
        'attachment_exts', 'attachment_max_size', 'media_exts', 'media_max_size', 'presign_enabled', 'presign_max_size',
        'retain_days', 'image_quality',
    ];

    /**
     * `upload.{image,video_cover,subtitle,attachment}_exts` 的安全上限清单
     * （取舍 3：**不含 `svg`**，站长配置只能从这份清单里挑，无法把它配
     * 回可上传状态）。图片类只收录本仓库 GD 重编码链路
     * （{@see \app\common\service\upload\ImageRecoder}）实际支持解码/
     * 编码的格式——不支持的格式即使加入清单也无法完成"取舍 3 三件套"
     * 里的重编码步骤。
     *
     * @var array<int, string>
     */
    private const UPLOAD_IMAGE_EXT_CEILING = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** @var array<int, string> */
    private const UPLOAD_SUBTITLE_EXT_CEILING = ['srt', 'vtt', 'ass', 'ssa', 'sbv'];

    /** @var array<int, string> */
    private const UPLOAD_ATTACHMENT_EXT_CEILING = ['zip', 'rar', '7z', 'pdf', 'txt', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'json', 'xml', 'wps', 'torrent'];

    /**
     * ：媒体类型上限清单 = v10 `Upload.php:54`。
     *
     * @var array<int, string>
     */
    private const UPLOAD_MEDIA_EXT_CEILING = ['rm', 'rmvb', 'avi', 'mkv', 'mp4', 'mp3'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly MailHostGuard $mailHostGuard,
        private readonly TemplateListService $templateListService,
        private readonly SafeHttpClient $safeHttpClient,
    ) {
    }

    /**
     * 核心配置 scope（不含插件的 `plugin.<slug>`）。 权限点目录据此展开 `config.<scope>`。
     *
     * @return list<string>
     */
    public function coreScopes(): array
    {
        return array_keys(self::SCOPES);
    }

    /**
     * @return array<int, string>
     */
    public function scopes(): array
    {
        $marketSlugs = Db::name('plugin')->where('source', 'market')->whereIn('status', [1, 2])->master(true)->order('id')->column('slug');

        return array_merge(
            array_keys(self::SCOPES),
            array_map(static fn (string $slug): string => 'plugin.' . $slug, array_values(array_unique(array_merge(PluginRegistry::slugs(), $marketSlugs))))
        );
    }

    /**
     * 字段定义里的出厂默认值（不读库、不读缓存，与站点当前已保存的值无关）。`get()` 返回的是当前生效值，
     * 判断「某行是否只是站长保存过的出厂值」时必须用这里。
     *
     * @return array<string, mixed>
     */
    public function factoryDefaults(string $scope): array
    {
        $this->assertKnownScope($scope);

        return $this->defaultsFor($scope, $this->fieldsFor($scope) ?? []);
    }

    public function isKnownScope(string $scope): bool
    {
        return $this->fieldsFor($scope) !== null;
    }

    /**
     * 统一的字段定义查找入口。核心 scope 走 `self::SCOPES`；`plugin.<slug>`
     * 前缀的 scope 转发给 `PluginRegistry`（阶段 18「插件体系」计划任务
     * 包 18A 裁定：插件配置字段来自插件自己声明的 `configFields()`，
     * 不写进本类的 `SCOPES` 常量——插件随镜像发布，scope 集合在启动时
     * 仍然静态可知，不违反取舍 2）。未知 scope 返回 `null`，不抛异常，
     * 由调用方自行决定何时 `assertKnownScope()`。
     *
     * @return array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool, code?: bool}>|null
     */
    private function fieldsFor(string $scope): ?array
    {
        if (str_starts_with($scope, 'plugin.')) {
            $slug = substr($scope, strlen('plugin.'));

            return $slug === '' ? null : PluginRegistry::configFieldsFor($slug);
        }

        return self::SCOPES[$scope] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $scope): array
    {
        return $this->withPluginConfigContext($scope, fn (): array => $this->getValues($scope));
    }

    /** @return array<string, mixed> */
    private function getValues(string $scope): array
    {
        $this->assertKnownScope($scope);
        $fields = $this->fieldsFor($scope) ?? [];

        // `$key` 的计算本身也是一次 Valkey 读（`CacheKey::make()` 内部靠
        // `currentVersion()` 读整域版本号），必须跟下面的 `get()` 一起包在
        // 同一个 try 里——曾经把这一行放在 try 外面，Valkey 不可达时异常在
        // 进 try 块之前就抛出，下面的降级逻辑形同虚设（本包故障注入实测
        // 抓到，见交付报告）。`$key` 保持 `null` 表示"这次没能算出缓存
        // key"，后面写回缓存那步据此跳过，不重新再试一次注定失败的 Valkey
        // 调用。`scopeCacheKey()` 把这个 scope 当前字段定义的指纹拼进
        // key 的 `rest` 段（阶段 19A-2 事故复盘第一道防线，见该方法文档），
        // 指纹计算本身不产生额外 Valkey 往返，只是进程内的一次哈希。
        $key = null;

        try {
            $key = $this->scopeCacheKey($scope);

            // ：L0 请求内备忘（1 秒硬上限）。同一请求里同一个 scope
            // 被多个中间件/service 各读一次时，只留一次 Valkey 往返；未命中同样
            // 备忘。「config」域 `bumpDomain()` 会把 `bumpSeq` 自增，写入后
            // 下一次读取立即重新读 Valkey，不会读到旧值。
            /** @var array<string, mixed>|null $cached */
            $cached = $this->localCache()->remember(
                'cfg:' . $key,
                $this->cacheKey->bumpSeq('config'),
                static fn (): mixed => Cache::store('redis')->get($key),
            );
            if ($cached !== null) {
                // 第二道防线：即使缓存命中，仍按当前字段定义兜底一次——
                // 见 reconcileWithDefinition() 文档。两道防线缺一不可，
                // 单靠指纹（第一道）挡不住"定义没变但缓存里恰好是坏形状"
                // 之类的边缘情况，单靠这道兜底又会让旧缓存长期占着位置
                // 直到 TTL 自然过期，发布当下仍有短暂窗口读到旧值合并后
                // 的结果（键集合正确，但取值可能还是旧的，直到 TTL 过期
                // 或显式 bumpDomain）。
                return $this->reconcileWithDefinition($scope, $cached, $fields);
            }
        } catch (Throwable $e) {
            Log::warning("ConfigService::get() 读取 Valkey 缓存失败，降级为直接查库：scope={$scope}，" . $e->getMessage());
        }

        try {
            $result = $this->buildScope($scope);
        } catch (Throwable $e) {
            Log::error("ConfigService::get() 查库也失败，本次返回声明的默认值：scope={$scope}，" . $e->getMessage());

            return $this->defaultsFor($scope, $fields);
        }

        if ($key !== null) {
            try {
                if (Cache::store('redis')->set($key, $result, self::CACHE_TTL) !== false) {
                    // 回填成功后丢弃刚记录的未命中；失败时保留 L0 的真实缓存状态。
                    $this->localCache()->forget('cfg:' . $key);
                }
            } catch (Throwable $e) {
                Log::warning("ConfigService::get() 写回 Valkey 缓存失败，不影响本次返回结果：scope={$scope}，" . $e->getMessage());
            }
        }

        return $result;
    }

    /**
     * L0 请求内备忘，与 `CacheKey` 共用同一份容器单例。
     */
    private function localCache(): RequestLocalCache
    {
        return app(RequestLocalCache::class);
    }

    /**
     * `config` 域缓存 key：在 `CacheKey` 既定的 `<domain>:v<ver>:<lang>:<rest>`
     * 格式上，`rest` 段把 scope 名与该 scope **当前**字段定义的指纹拼在一起
     * （阶段 19A-2「配置缓存随定义失效」事故复盘第一道防线）。
     *
     * 事故经过：19A 发布给 `security` scope 新增 `csp_mode` 字段，但发布未
     * 触发缓存失效，线上继续命中发布前缓存下来的旧形状值（没有 `csp_mode`
     * 这个键）；`SecurityHeaders` 中间件对 `get('security')` 返回值做
     * `['csp_mode']` 下标访问，触发 `Undefined array key`，前台与存活探针
     * 全部 500 约 7 分钟，止血手段是手工执行
     * `CacheKey::bumpDomain('config')`。
     *
     * 字段定义（键集合/类型/默认值）一变，指纹随之变化，旧缓存 key 天然
     * 不会再被命中——不需要每次发布都记得手工失效。第二道防线见
     * `reconcileWithDefinition()`，两者同时保留：指纹防住"字段定义变了"，
     * 兜底合并防住"指纹没变但缓存里恰好是坏形状"（例如 TTL 内旧缓存与新
     * 指纹撞车这种理论上极小概率的场景），任一单独存在都不够，见交付
     * 报告「敏感性验证」。
     */
    private function scopeCacheKey(string $scope): string
    {
        $fields = $this->fieldsFor($scope) ?? [];

        return $this->cacheKey->make('config', '_', $scope . ':' . $this->definitionFingerprint($scope, $fields));
    }

    /**
     * 同一个 scope 在同一个 PHP 执行周期内（本仓库统一 classic 模式，见
     * `README.md`「worker 模式不启用」——每个请求重新 bootstrap，静态属性
     * 天然按请求归零，这里的"进程内"等价于"本次请求内"）只序列化/哈希一次
     * 这个 scope 自己的字段定义，不会每次 `get()` 调用都重算，也不会对
     * 整张 `SCOPES` 常量（或 `plugin.*` 的 `configFieldsFor()`）做序列化——
     * 本类是全站几乎每个请求都要碰的热路径依赖（见类文档），这里只挑
     * 当前这一个 scope 的字段表算指纹，其它 scope 的定义不参与本次计算。
     *
     * 指纹只覆盖「键集合 + 各键类型 + 各键默认值」三项（计划 19A-2 §2 明确
     * 口径），不含 `max`/`min`/`options`/`required`/`secret` 等校验性
     * 属性——这些属性只影响写入校验，不影响 `get()` 返回值的键集合与取值
     * 形状，混进指纹只会让缓存在这些属性变动时被无谓地整体失效。
     *
     * @var array<string, string>
     */
    private static array $definitionFingerprintCache = [];

    /**
     * @param array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool}> $fields
     */
    private function definitionFingerprint(string $scope, array $fields): string
    {
        if (isset(self::$definitionFingerprintCache[$scope])) {
            return self::$definitionFingerprintCache[$scope];
        }

        $shape = [];
        foreach ($fields as $name => $field) {
            $shape[$name] = [$field['type'], $field['default'] ?? null];
        }
        ksort($shape);

        $fingerprint = substr(hash('sha256', (string) json_encode($shape, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);

        self::$definitionFingerprintCache[$scope] = $fingerprint;

        return $fingerprint;
    }

    /**
     * 第二道防线：缓存命中时，仍然按**当前**字段定义把结果兜底一次——已删除
     * 的键（旧缓存里有、当前定义已经没有）丢弃，新增的键（当前定义有、旧
     * 缓存里没有）补上代码默认值，取值优先用缓存里的（未删除的键都保留旧
     * 值，不强制刷新，刷新靠 TTL 或显式 `bumpDomain`）。保证任何时候
     * `get()` 返回的键集合都跟当前 `fieldsFor($scope)` 完全一致，即使指纹
     * 因为某种原因没有变化（见 `scopeCacheKey()` 文档）。
     *
     * @param array<string, mixed>                                                                                                     $cached
     * @param array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, secret?: bool}> $fields
     *
     * @return array<string, mixed>
     */
    private function reconcileWithDefinition(string $scope, array $cached, array $fields): array
    {
        return array_merge($this->defaultsFor($scope, $fields), array_intersect_key($cached, $fields));
    }

    /**
     * `GET /admin/config/{scope}` 专用：在 `get()` 的基础上把标记了
     * `secret` 的字段掩码后再返回（阶段 8「采集与数据交换」计划任务包
     * 8C：`provide` 组的供应/接收 token 不回显明文给后台读取接口）。仓库内
     * 未查到既有的敏感配置掩码先例，本方法是这一处理方式的首次引入：非空
     * 值一律替换成固定占位串（不透出原始长度），空值原样返回空串——
     * 后台由此可以区分"已配置"与"未配置"，但看不到明文。`get()` 本身不受
     * 影响，内部消费方（如 `IngestService`/`ProvideService` 校验 `?key=`）
     * 仍然通过 `get()` 读到真实值。
     *
     * @return array<string, mixed>
     */
    public function getForAdmin(string $scope): array
    {
        return $this->withPluginConfigContext($scope, fn (): array => $this->getAdminValues($scope));
    }

    /**
     * `upload` scope 里上传控件要用的那几项限制。
     * 只回扩展名白名单、大小上限、预签名开关与上限、保留天数、重编码质量；上传驱动
     * （`mode`/`remoteurl`/`api_*`）与缩略图、外链代理设置一概不回——这个端点对内容编辑
     * 放开，不能借它读到 FTP 主机与账号这类部署信息。
     *
     * @return array<string, mixed>
     */
    public function uploadLimits(): array
    {
        $limits = array_intersect_key($this->get('upload'), array_flip(self::UPLOAD_LIMIT_KEYS));
        $disk   = (string) Config::get('filesystem.default');
        $prefix = rtrim((string) Config::get('filesystem.disks.' . $disk . '.url'), '/');
        // 后台缩略图拼 URL 用（与上传响应 `url`、前台 mac_url_img 同源），不含密钥。
        $limits['public_url_prefix'] = $prefix !== '' ? $prefix : '/storage';

        return $limits;
    }

    /** @return array<string, mixed> */
    private function getAdminValues(string $scope): array
    {
        $this->assertKnownScope($scope);

        $data = $this->get($scope);

        foreach ($this->fieldsFor($scope) ?? [] as $key => $field) {
            if (($field['secret'] ?? false) && (string) $data[$key] !== '') {
                $data[$key] = SecretMask::MASK;
            }
        }

        return $data;
    }

    /**
     * 只校验/写入请求体里出现的键；未出现的键保持库里原值（或默认值）不变。
     *
     * 独立审核第一轮 P3-6：读「当前生效值」再合并校验这一步，原来是读
     * `$this->get($scope)`（Valkey 缓存），跟真正落库的事务是两个独立的
     * 读写路径——两个并发的 `PUT /admin/config/lang` 都可能读到同一份（可能
     * 还没被上一次写入淘汰的）缓存快照，各自校验通过后先后落库，后写的会
     * 用一份不包含前一次改动的"生效值"去做一致性校验，产生「两次单独看都
     * 合法、合起来却不一致」的结果。改成整段读-校验-写都在同一个事务里，
     * 用 `SELECT ... FOR UPDATE` 锁住这个 scope 的现有行——并发请求会在这里
     * 排队，后进入事务的一定能读到前一个已提交事务的最新结果，不再各自用
     * 陈旧快照独立判断。
     *
     * `scope=security` 时先经 {@see mapLegacyCspEnabledKey()} 把过渡期的
     * 旧键 `csp_enabled` 翻译成 `csp_mode`（阶段 19A），再进入下面统一的
     * 校验/落库流程。
     *
     * @param array<int|string, mixed> $data 请求体解码后可能是 JSON 数组（int 键），
     *        `!is_string($key)` 这条防线正是用来拦截这种畸形请求
     *
     * `$keepLiteralSecrets`：迁移把源文件里的真实密钥写进来时为 true。
     * 后台表单回显的掩码在这条路径上仍是「未修改」，但源文件里恰好等于
     * 掩码的口令是真实值，不能丢掉。
     *
     * @return array<string, mixed>
     */
    public function update(string $scope, array $data, bool $keepLiteralSecrets = false): array
    {
        return $this->withPluginConfigContext($scope, fn (): array => $this->updateValues($scope, $data, $keepLiteralSecrets));
    }

    /**
     * ：`security.trusted_proxies` 每一项必须是合法 IP 或 `IP/掩码`（掩码在地址族范围内）。写错的一项（例如 `10.0.0.0/abc`）
     * 在 `ClientIp` 里只会被忽略，保存时就拒掉，免得站长以为生效了。
     */
    private static function assertTrustedProxiesValid(string $raw): void
    {
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $parts = explode('/', $entry, 2);
            $mask  = $parts[1] ?? null;
            $bin   = @inet_pton($parts[0]);
            if ($bin === false) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($mask !== null && (preg_match('/^\d{1,3}$/', $mask) !== 1 || (int) $mask > strlen($bin) * 8)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<string, mixed>
     */
    private function updateValues(string $scope, array $data, bool $keepLiteralSecrets = false): array
    {
        $this->assertKnownScope($scope);

        if ($scope === 'security') {
            $data = $this->mapLegacyCspEnabledKey($data);
        }

        $fields = $this->fieldsFor($scope) ?? [];

        foreach ($data as $key => $value) {
            if (!is_string($key) || !isset($fields[$key])) {
                throw new ApiException(ErrorCode::ValidationFailed, null, [], is_string($key) ? $scope . '.' . $key : null);
            }

            if ($scope === 'legacy' && str_starts_with($key, 'receive_type_map_') && is_string($value)) {
                $data[$key] = str_replace(["\r\n", "\r"], "\n", $value);
                $value      = $data[$key];
            }

            // ：贴第三方代码的字段（`code => true`）剔除复制带进来的零宽字符，存剔除后的值
            if (($fields[$key]['code'] ?? false) === true && is_string($value)) {
                $data[$key] = FormatCharGuard::stripCodeInvisibles($value);
                $value      = $data[$key];
            }

            try {
                $this->assertType($fields[$key], $value);
            } catch (ApiException $exception) {
                // ：失败信封带上 `<scope>.<key>`，后台能指出是哪一项
                throw $exception->field() === null ? $exception->withField($scope . '.' . $key) : $exception;
            }
            if ($fields[$key]['type'] === 'string_list' && isset($fields[$key]['options'])) {
                foreach ($value as $option) {
                    if (!in_array($option, $fields[$key]['options'], true)) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                }
                $data[$key] = array_values(array_unique($value));
            }
        }

        if ($scope === 'monitor' && array_key_exists('resource_disk_paths', $data)) {
            $paths = $data['resource_disk_paths'];
            if (count($paths) > 8) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($paths as $path) {
                if (!str_starts_with($path, '/')) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                if (str_contains($path, '..')) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        // 独立审核 8C P2-1：`getForAdmin()` 把非空 `secret` 字段回显为固定占位串
        // `SECRET_MASK`，后台表单原样提交回来时不能当成"把 token 改成这八个星号"
        // ——那会静默毁掉真实 token，且故障表现（所有带 key 的请求变 401）离原因
        // 很远。收到占位串即视为该字段未修改，从待写入集合里剔除。
        if (!$keepLiteralSecrets) {
            foreach ($data as $key => $value) {
                if (($fields[$key]['secret'] ?? false) && $value === SecretMask::MASK) {
                    unset($data[$key]);
                }
            }
        }

        $this->withDeadlockRetry(function () use ($scope, $fields, $data, $keepLiteralSecrets): void {
            Db::transaction(function () use ($scope, $fields, $data, $keepLiteralSecrets): void {
                /** @var \think\db\Query $query */
                $query = Db::name('config');
                $rows  = $query->where('scope', $scope)->lock(true)->select()->toArray();

                $current   = $this->applyRows($this->defaultsFor($scope, $fields), $fields, $rows);
                $effective = array_merge($current, $data);

                if ($scope === 'lang') {
                    $this->assertLangConsistent($effective);
                }

                if ($scope === 'comment') {
                    $this->assertCommentConsistent($effective);
                }

                if ($scope === 'danmaku') {
                    $this->assertMinMaxConsistent($effective, 'pull_limit_default', 'pull_limit_max');
                }

                if ($scope === 'chatroom') {
                    $this->assertMinMaxConsistent($effective, 'history_limit_default', 'history_limit_max');
                }

                if ($scope === 'update') {
                    $this->assertUpdateCheckUrlValid($effective);
                }

                if ($scope === 'site') {
                    $this->assertAnalyticsCodeValid($effective);
                    if (array_key_exists('install_dir', $data)) {
                        $installDir = InstallDir::normalize((string) $data['install_dir']);
                        if ($installDir === null) {
                            throw new ApiException(ErrorCode::ValidationFailed);
                        }
                        $data['install_dir'] = $installDir;
                    }
                }

                if ($scope === 'monitor') {
                    $this->assertMonitorConsistent($effective);
                }

                if ($scope === 'mail') {
                    $this->assertMailDriverRegistered($effective);
                    $this->assertMailHostAllowed($effective);
                }

                if ($scope === 'sms') {
                    $this->assertSmsDriverRegistered($effective);
                }

                if (in_array($scope, ['ai', 'ai_content', 'translate'], true)) {
                    $this->assertAiDriverRegistered($effective);
                    $this->assertAiEndpointAllowed($effective);
                }

                if ($scope === 'theme_ai' || $scope === 'ai_cover') {
                    $this->assertThemeAiEndpointsAllowed($effective);
                }

                if ($scope === 'monitor') {
                    $this->assertMonitorWebhookAllowed($effective);
                }

                if ($scope === 'ai_search') {
                    $this->assertAiSearchConsistent($effective);
                }

                if ($scope === 'template') {
                    $this->assertTemplateActiveValid($effective);
                }

                if ($scope === 'collect') {
                    $this->assertCollectWordListsValid($effective);
                }

                if ($scope === 'security' && array_key_exists('trusted_proxies', $data)) {
                    self::assertTrustedProxiesValid((string) $data['trusted_proxies']);
                }

                // ：v10 `System::configinterface()`（`:939`）开启接收时口令不足 16 位不让保存。迁移写入不校验
                // （v10 文件里手改出的短口令照迁，运行期仍按 `LegacyReceive` 既有逻辑拒绝），不让升级停在这一步。
                if ($scope === 'legacy' && !$keepLiteralSecrets && (bool) $effective['receive_status'] && strlen((string) $effective['receive_pass']) < 16) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }

                if ($scope === 'upload') {
                    $this->assertUploadConsistent($effective);
                }

                if ($scope === 'security') {
                    $this->assertSecurityConsistent($effective);
                }

                if ($scope === 'watermark') {
                    $this->assertWatermarkConsistent($effective);
                }

                if ($scope === 'url_rule') {
                    $this->assertUrlRuleConsistent($effective);
                    $this->recordUrlRuleHistory($current, $data);
                }

                if ($scope === 'static') {
                    $this->assertStaticConsistent($effective);
                }

                if ($scope === 'legacy') {
                    $this->assertLegacyImgurlValid($effective);
                    $this->assertLegacyDatafilterValid($effective);
                    $this->assertLegacyRewriteRoutesValid($effective);
                    $this->assertLegacyStaticPathsValid($effective);
                }

                if ($scope === 'provide') {
                    $this->assertProvideIngestRulesValid($data);
                }

                if ($scope === 'site' && array_key_exists('publish_groups', $data)) {
                    // 只在本次请求确实提交了 publish_groups 时才校验+归一化
                    // 并写回（同 milestone_tiers 既定写法），未提交时
                    // $effective['publish_groups'] 来自库里已经校验/归一化
                    // 过的旧值（或代码默认值 '[]'，同样合法）。
                    $data['publish_groups']      = $this->assertPublishGroupsValid((string) $effective['publish_groups']);
                    $effective['publish_groups'] = $data['publish_groups'];
                }

                if ($scope === 'site') {
                    // 与上面的 if 分开、恒执行（不管本次是否提交了
                    // publish_status/publish_groups）：v10 每次保存都会
                    // 用当前生效的整份配置重新校验一遍"门闸开启时必须至少
                    // 一组有效域名组"，同 assertLangConsistent() 的既定写法
                    // ——一致性检查天然要看合并后的全貌，不能只看本次
                    // 提交的增量。
                    $this->assertPublishConsistent($effective);
                }

                if ($scope === 'invite' && array_key_exists('milestone_tiers', $data)) {
                    // 只在本次请求确实提交了 milestone_tiers 时才校验+归一化并
                    // 写回——未提交时 $effective['milestone_tiers'] 来自库里已经
                    // 校验/归一化过的旧值（或代码默认值 '[]'，同样合法），不需要
                    // 重新处理，也不应该把它塞进 $data 变成一次无意义的写入。
                    $data['milestone_tiers'] = $this->assertInviteMilestoneTiersValid((string) $effective['milestone_tiers']);
                }

                foreach ($data as $key => $value) {
                    if (($fields[$key]['type'] ?? '') === 'decimal' && (is_int($value) || is_float($value) || is_string($value))) {
                        $value = $this->decimalValue($value);
                    }
                    if (($fields[$key]['type'] ?? '') === 'decimal_map' && is_array($value)) {
                        $value = array_map(static fn (int|float|string $v): float => YuanAmount::toCents($v) / 100, $value);
                    }
                    $row = [
                        'scope'      => $scope,
                        'name'       => $key,
                        'value'      => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];

                    /** @var \think\db\Query $insertQuery */
                    $insertQuery = Db::name('config');
                    $insertQuery->duplicate(['value', 'updated_at'])->insert($row);
                }
            });
        });

        $this->cacheKey->bumpDomain('config');

        if ($scope === 'legacy' && array_key_exists('player_sort', $data)) {
            // ：`legacy.player_sort` 同时决定原生详情里播放 / 下载线路的顺序，排序后的结果在
            // `vod` 域详情缓存里，开关变更要立即生效。
            $this->cacheKey->bumpDomain('vod');
        }

        if ($scope === 'lang') {
            // 独立审核第一轮 P2-4：`TypeService::allowedLangs()`/`defaultLang()`
            // 读的是 `ConfigService::get('lang')`，但它们自己缓存 key（`type`
            // 域，见 `TypeService::publicTree()`/`webPage()`）不含 lang 的具体
            // 取值，只 bump `config` 域挡不住 `type` 域里已经缓存好的旧结果——
            // 改了 `lang.default` 后，公开分类树/web 分类页会继续用旧的默认
            // 语言渲染，直到 TTL（300s）自然过期。`lang` 组写入额外让 `type`
            // 域整体失效，跟改 `type` 本身效果一样，立即生效。
            $this->cacheKey->bumpDomain('type');
        }

        // 18I：返回值直接喂给 `PUT /admin/config/{scope}` 的响应体（`Config::update()`/
        // `Plugin::updateConfig()`，仓库内 `update()` 返回值仅这两处消费，且都是原样
        // 透传给 HTTP 响应——`MailUnsubscribeTokenService::secret()` 是唯一的内部调用方，
        // 它完全丢弃返回值，不受影响）。原先这里返回 `get($scope)` 是原始值，与
        // `getForAdmin()` 特意把非空 `secret` 字段掩码的意图矛盾：读路径（`show()`）
        // 掩码、写路径（`update()`）明文回显，导致刚写入的 secret 明文进入响应体。
        // 改为跟 `show()` 一样调用 `getForAdmin()`，两条路径口径统一。
        return $this->getForAdmin($scope);
    }

    /**
     * 删除一个 scope 的全部配置行，之后读到的是出厂值。
     * 同时删掉本 scope 当前的 Valkey 缓存条目并让 `config` 域整体失效，其它节点不会再读到旧值。
     */
    public function deleteScope(string $scope): void
    {
        $key = null;
        try {
            $key = $this->scopeCacheKey($scope);
        } catch (Throwable $e) {
            Log::warning("ConfigService::deleteScope() 计算缓存 key 失败：scope={$scope}，" . $e->getMessage());
        }

        Db::name('config')->where('scope', $scope)->delete();

        if ($key !== null) {
            Cache::store('redis')->delete($key);
        }
        $this->cacheKey->bumpDomain('config');
    }

    /**
     * `/api/site` 的公开数据：`site` 组标记 `public` 的字段 + 已启用语言集合/
     * 默认语言（不含任何敏感项，见计划 K1 验收）。
     *
     * @return array<string, mixed>
     */
    public function publicSite(): array
    {
        $lang = $this->get('lang');

        $result = $this->publicFieldsFor('site');

        $result['default_lang']  = $lang['default'];
        $result['enabled_langs'] = $lang['enabled'];

        // 阶段 19 任务包 P1-8：`play` scope 全部字段 `public => true`
        // （见该 scope 定义处说明），按 v10 `System::configplay()` 的既有
        // 消费面（前台任何访客都能读取的静态 JS）并入本响应体的 `play`
        // 子对象，不另开端点（对齐总表「不另起新端点，除非 v10 就是独立
        // 端点」——v10 这 15 键本来就没有独立 API 端点）。
        $result['play'] = $this->publicFieldsFor('play');

        return $result;
    }

    /**
     * 按 scope 定义里的 `public` 标记收敛可对外公开的字段——`site`/`play`
     * 两处公开消费面共用同一份过滤逻辑，不各写一份循环。
     *
     * `$scope` 是运行时字符串参数（不是像 `self::SCOPES['play']` 那样的
     * 字面量数组下标），`fieldsFor()` 的返回类型是 `?array` 而非某个
     * scope 专属的精确 shape，phpstan 因此不会把 `$field['public']` 收窄
     * 成字面量 `true`——避免了"某个 scope 恰好全部字段都公开"时
     * `if ($field['public'])` 被静态推断成恒真的假阳性（`play` scope
     * 当前 15 个字段确实全部 `public => true`，但这是数据事实，不是这段
     * 代码的逻辑保证；`play` 一旦新增非公开字段，这里天然继续正确过滤，
     * 不需要跟着改）。
     *
     * @return array<string, mixed>
     */
    private function publicFieldsFor(string $scope): array
    {
        $data   = $this->get($scope);
        $fields = $this->fieldsFor($scope) ?? [];

        $result = [];
        foreach ($fields as $key => $field) {
            if ($field['public']) {
                $result[$key] = $data[$key];
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildScope(string $scope): array
    {
        $fields = $this->fieldsFor($scope) ?? [];
        $rows   = Db::name('config')->where('scope', $scope)->master(true)->select()->toArray();

        return $this->applyRows($this->defaultsFor($scope, $fields), $fields, $rows);
    }

    /**
     * @param array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool}> $fields
     *
     * @return array<string, mixed>
     */
    private function defaultsFor(string $scope, array $fields): array
    {
        $result = [];
        foreach ($fields as $key => $field) {
            $result[$key] = $field['default'] ?? $this->langCeilingDefault($scope, $key);
        }

        return $result;
    }

    /**
     * @param array<string, mixed>                                                                        $result
     * @param array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, keys?: list<string>}> $fields
     * @param array<int, array<string, mixed>>                                                                                $rows
     *
     * @return array<string, mixed>
     */
    private function applyRows(array $result, array $fields, array $rows): array
    {
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (isset($fields[$name])) {
                $result[$name] = json_decode((string) $row['value'], true);
                // `decimal_map`：MySQL JSON 列会按键长重排对象、把 `1.0` 存成 `1`，读出后按 `keys` 顺序还原成浮点数。
                if ($fields[$name]['type'] === 'decimal_map' && is_array($result[$name])) {
                    $map = [];
                    foreach ($fields[$name]['keys'] ?? [] as $mapKey) {
                        $map[$mapKey] = (float) ($result[$name][$mapKey] ?? 0);
                    }
                    $result[$name] = $map;
                }
            }
        }

        return $result;
    }

    /**
     * `lang` 组两个字段的代码默认值取自 `config/lang.php`（系统支持的语言
     * 上限），不写死在 SCOPES 定义表里，避免两处维护九语言清单。
     */
    private function langCeilingDefault(string $scope, string $key): mixed
    {
        if ($scope === 'lang' && $key === 'enabled') {
            return (array) Config::get('lang.allow_lang_list', []);
        }

        if ($scope === 'lang' && $key === 'default') {
            return (string) Config::get('lang.default_lang', 'zh-Hans');
        }

        return null;
    }

    /**
     * 整元保持 int（既有读取方对 `10` 的严格比较不变），带小数存两位
     * 小数字符串，避免 2.99 收成二进制浮点后再被 `(int)` 截成 2。
     */
    public function decimalValue(int|float|string $value): int|string
    {
        $cents = YuanAmount::toCents($value);
        if ($cents % 100 === 0) {
            return intdiv($cents, 100);
        }

        $frac = abs($cents % 100);

        return intdiv($cents, 100) . '.' . str_pad((string) $frac, 2, '0', STR_PAD_LEFT);
    }

    /**
     * `decimal_map`：键集必须与 `keys` 完全相同（不多不少），每项按 `decimal` 校验。
     *
     * @param array{keys?: list<string>, min?: int, max?: int} $field
     */
    private function isDecimalMap(mixed $value, array $field): bool
    {
        if (!is_array($value) || array_is_list($value)) {
            return false;
        }
        $keys     = $field['keys'] ?? [];
        $provided = array_map('strval', array_keys($value));
        sort($keys);
        sort($provided);
        if ($provided !== $keys) {
            return false;
        }
        foreach ($value as $item) {
            if (!$this->isDecimal($item, $field)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{min?: int, max?: int} $field
     */
    private function isDecimal(mixed $value, array $field): bool
    {
        if (is_int($value)) {
            if ($value < 0) {
                return false;
            }
        } elseif (is_float($value)) {
            if (!is_finite($value) || $value < 0) {
                return false;
            }
            $scaled = $value * 100;
            if (abs($scaled - round($scaled)) > 1.0e-6) {
                return false;
            }
        } elseif (!is_string($value) || preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1) {
            return false;
        }

        $cents = YuanAmount::toCents($value);
        $min   = ($field['min'] ?? 0) * 100;
        if ($cents < $min) {
            return false;
        }
        if (array_key_exists('max', $field) && $cents > $field['max'] * 100) {
            return false;
        }

        return true;
    }

    /**
     * @param array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, pattern?: string, multiple?: bool, max_items?: int, item_max_len?: int, code?: bool} $field
     */
    private function assertType(array $field, mixed $value): void
    {
        $ok = match ($field['type']) {
            'string'           => is_string($value) && $this->isValidString($value, $field),
            'multiline_string' => is_string($value) && $this->isValidMultilineString($value, $field),
            'seo_template'     => is_string($value) && $this->isValidSeoTemplate($value, $field),
            'url'              => is_string($value) && $this->isValidString($value, $field) && preg_match(self::URL_OR_EMPTY, $value) === 1,
            'int'              => is_int($value)    && $value >= ($field['min'] ?? PHP_INT_MIN) && $value <= ($field['max'] ?? PHP_INT_MAX),
            'type_id'          => ($field['multiple'] ?? false) === true
                ? $this->isTypeIdList($value, $field)
                : is_int($value)
                && $value >= (int) ($field['min'] ?? 0)
                && $value <= (int) ($field['max'] ?? PHP_INT_MAX),
            'decimal'     => $this->isDecimal($value, $field),
            'decimal_map' => $this->isDecimalMap($value, $field),
            'bool'        => is_bool($value),
            'string_list' => is_array($value)  && array_is_list($value) && $this->isStringList($value, $field),
            'enum'        => is_string($value) && in_array($value, $field['options'] ?? [], true),
            'media_rows'  => $this->isMediaRows($value, $field),
            default       => false,
        };

        if (!$ok) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param array{max_items?: int, item_max_len?: int} $field
     */
    private function isMediaRows(mixed $value, array $field): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        if (count($value) > (int) ($field['max_items'] ?? 12)) {
            return false;
        }
        $maxLen = (int) ($field['item_max_len'] ?? 500);
        foreach ($value as $row) {
            if (!is_array($row) || array_is_list($row) || array_diff(array_keys($row), ['image', 'link', 'text', 'note']) !== []) {
                return false;
            }
            $image = $row['image'] ?? null;
            $link  = $row['link']  ?? null;
            $text  = $row['text']  ?? '';
            $note  = $row['note']  ?? '';
            if (!is_string($image) || !is_string($link) || strlen($image) > $maxLen || strlen($link) > $maxLen) {
                return false;
            }
            if (!is_string($text) || !is_string($note) || strlen($text) > $maxLen || strlen($note) > $maxLen) {
                return false;
            }
            if (preg_match(self::URL_OR_EMPTY, $image) !== 1 || preg_match(self::URL_OR_EMPTY, $link) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * 多选分类：逗号分隔的正整数，空串表示未选。条数上限默认 20。
     *
     * @param array{max_items?: int} $field
     */
    private function isTypeIdList(mixed $value, array $field): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if ($value === '') {
            return true;
        }
        if (preg_match('/^\d+(,\d+)*$/', $value) !== 1) {
            return false;
        }
        $ids = explode(',', $value);
        if (count($ids) > (int) ($field['max_items'] ?? 20)) {
            return false;
        }
        foreach ($ids as $id) {
            if ((int) $id <= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{type: string, default: mixed, public: bool, max?: int, required?: bool, pattern?: string} $field
     */
    private function isValidString(string $value, array $field): bool
    {
        if (($field['required'] ?? false) && trim($value) === '') {
            return false;
        }

        $max = $field['max'] ?? null;
        if ($max !== null && mb_strlen($value) > $max) {
            return false;
        }

        // 独立审核第一轮 P2-6：这几个字段都是单行文本（站点名/URL/备案号/版权/
        // 维护提示），不需要也不应该允许控制字符（含换行/NUL）——挡掉能塞进
        // 日志注入、把 `/api/site` 的 JSON 输出弄乱这类输入。
        //
        // 独立审核第二轮 P3-4、第三轮 P3-8：Unicode 双向覆盖/格式控制字符
        // （U+202A-202E、U+2066-2069、U+200B、U+200E/U+200F、U+FEFF、
        // U+061C 等）同属不该出现在这类单行展示字段里的「看不见的控制
        // 信号」，一并拒绝；第四轮 P3-1：其中 U+200C/U+200D/U+00AD 属于
        // 误伤（多语言书写系统与 emoji ZWJ 序列离不开它们，且没有安全
        // 风险），需要放行。具体规则统一收在 `FormatCharGuard`（与
        // `OptionsService::update()`、`TagService` 的标签名校验共用同一处，
        // 避免三份规则各改各的、迟早漏改）。
        if (isset($field['pattern']) && preg_match($field['pattern'], $value) !== 1) {
            return false;
        }

        return !FormatCharGuard::hasDisallowedChar($value);
    }

    /**
     * `type=seo_template` 字段（阶段 14C，v11 取舍 6）：先套用与普通单行
     * 字符串相同的长度/控制字符规则（`isValidString()`——SEO 标题/描述/
     * 关键词本来就是单行展示文本，同样不允许换行等格式控制字符），再交给
     * `SeoTemplateValidator` 做占位符白名单与模板引擎语法校验。字段定义
     * 表里的 `placeholders` 键就是这个字段允许使用的占位符集合，见
     * `SCOPES['seo']` 里 `title_template_*`/`description_template_*`/
     * `keywords_template_*` 的定义。
     *
     * @param array{type: string, default: mixed, public: bool, max?: int, required?: bool, placeholders?: array<int, string>} $field
     */
    private function isValidSeoTemplate(string $value, array $field): bool
    {
        if (!$this->isValidString($value, $field)) {
            return false;
        }

        /** @var array<int, string> $placeholders */
        $placeholders = $field['placeholders'] ?? [];

        return SeoTemplateValidator::isValid($value, $placeholders);
    }

    /**
     * 同 `isValidString()`，但允许换行/回车（阶段 11「会员变现」计划任务包
     * 11C：`config.pay.alipay_private_key`/`alipay_public_key` 是 PEM 格式
     * RSA 密钥，天然是多行文本，不能套用"单行文本"那条规则），见
     * `FormatCharGuard::hasDisallowedMultilineChar()` 的类文档。
     *
     * @param array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, options?: array<int, string>, code?: bool} $field
     */
    private function isValidMultilineString(string $value, array $field): bool
    {
        if (($field['required'] ?? false) && trim($value) === '') {
            return false;
        }

        $max = $field['max'] ?? null;
        if ($max !== null && mb_strlen($value) > $max) {
            return false;
        }

        return ($field['code'] ?? false) === true
            ? !FormatCharGuard::hasDisallowedCodeChar($value)
            : !FormatCharGuard::hasDisallowedMultilineChar($value);
    }

    /**
     * `type=string_list` 字段的通用校验。基础规则（一直存在）：必须是
     * 纯字符串数组。阶段 18「部署编排」计划任务包 18S 新增三个**可选**
     * 字段定义键——`max_items`（数组长度上限）、`item_max_len`/
     * `item_required`（复用 `isValidString()` 的单行文本规则逐项校验，
     * 因此顺带拦掉换行/控制字符）——三者均不设置时行为与此前完全一致
     * （只检查"是字符串数组"），不影响本组新增之前就已存在的其它
     * `string_list` 字段（如 `security.anomaly_ip_whitelist`）。
     *
     * 阶段 19「运维支撑与合规收尾」计划任务包 19Q 新增第四个**可选**字段
     * 定义键——`item_url`：为真时每个元素还须满足 `type=url` 同一条
     * `URL_OR_EMPTY` 正则（空串｜`https?://` 绝对地址｜单个 `/` 开头的
     * 站内绝对路径），供 `site.site_banner`（图片 URL 列表）使用。与
     * `item_required` 搭配时空字符串已经在上面被拒绝，这里实际只会
     * 收紧"非空但不像 URL"的元素（如 `javascript:` 伪协议）。不影响
     * 未设置该键的既有 `string_list` 字段。
     *
     * @param array<int, mixed>                                                    $value
     * @param array{type: string, default: mixed, public: bool, max_items?: int, item_max_len?: int, item_required?: bool, item_url?: bool, item_digits?: bool, item_pattern?: string} $field
     */
    private function isStringList(array $value, array $field): bool
    {
        $maxItems = $field['max_items'] ?? null;
        if ($maxItems !== null && count($value) > $maxItems) {
            return false;
        }

        $itemMaxLen   = $field['item_max_len']  ?? null;
        $itemRequired = $field['item_required'] ?? false;
        $itemUrl      = $field['item_url']      ?? false;
        $itemDigits   = $field['item_digits']   ?? false;
        $itemPattern  = $field['item_pattern']  ?? null;
        $checkPerItem = $itemMaxLen !== null || $itemRequired;

        /** @var array{type: string, default: mixed, public: bool, max?: int, required?: bool} $itemFieldSpec */
        $itemFieldSpec = ['type' => 'string', 'default' => '', 'public' => false, 'required' => $itemRequired];
        if ($itemMaxLen !== null) {
            $itemFieldSpec['max'] = $itemMaxLen;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
            if ($checkPerItem && !$this->isValidString($item, $itemFieldSpec)) {
                return false;
            }
            if ($itemUrl && preg_match(self::URL_OR_EMPTY, $item) !== 1) {
                return false;
            }
            // ：元素必须是十进制整数串（分类 id 白名单）。
            if ($itemDigits && preg_match('/^[0-9]{1,10}$/', $item) !== 1) {
                return false;
            }
            // ：元素必须匹配给定正则（如 `ai.member_quota_groups` 的 `<组 id>:<额度>`）。
            if (is_string($itemPattern) && preg_match($itemPattern, $item) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * ：`legacy.rewrite_routes` 每项都必须是 {@see LegacyRewriteRoute::parse()} 认得的 v10 规则。
     *
     * @param array<string, mixed> $effective
     */
    private function assertLegacyRewriteRoutesValid(array $effective): void
    {
        foreach ((array) ($effective['rewrite_routes'] ?? []) as $line) {
            if (!is_string($line) || LegacyRewriteRoute::parse($line) === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * ：`legacy.static_paths` 每项都必须是 {@see LegacyStaticPath::parseEntry()} 认得的写法、页型键不重复；分页分隔符与
     * 后缀只允许字母数字与 `_` `-`（它们会拼进路径、编进匹配正则）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertLegacyStaticPathsValid(array $effective): void
    {
        $keys = [];
        foreach ((array) ($effective['static_paths'] ?? []) as $line) {
            $entry = is_string($line) ? LegacyStaticPath::parseEntry($line) : null;
            if ($entry === null || isset($keys[$entry['key']])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $keys[$entry['key']] = true;
        }
        if (preg_match('/\A[A-Za-z0-9_\-]{1,5}\z/', (string) ($effective['static_page_sp'] ?? '')) !== 1
            || preg_match('/\A[A-Za-z0-9]{1,10}\z/', (string) ($effective['static_suffix'] ?? '')) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `lang.enabled` 每个元素、`lang.default` 本身都必须在系统支持的 9 语言集合内
     * （`config/lang.php` 的 `allow_lang_list`），`enabled` 不能有重复元素
     * （独立审核第一轮 P3-5），且最终生效的 `default` 必须出现在最终生效的
     * `enabled` 里。
     *
     * @param array<string, mixed> $effective
     */
    private function assertLangConsistent(array $effective): void
    {
        $ceiling = (array) Config::get('lang.allow_lang_list', []);

        /** @var array<int, mixed> $enabled */
        $enabled = (array) $effective['enabled'];
        $default = (string) $effective['default'];

        if ($enabled === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($enabled as $lang) {
            if (!is_string($lang) || !in_array($lang, $ceiling, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        /** @var array<int, string> $enabled 上面的循环已保证元素全是字符串 */

        if (count($enabled) !== count(array_unique($enabled))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!in_array($default, $ceiling, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!in_array($default, $enabled, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 独立审核 9B 返工 P2-1：`updown_start >= updown_end` 视为站长配置错误
     * （`[start, end)` 左闭右开的区间，起点不小于终点即空区间，效果等同于
     * 全天关闭顶踩，但站长大概率是笔误而非本意），同 `assertLangConsistent()`
     * 先例——跨字段校验放在 `update()` 里、基于"最终生效值"（当前库里已生效
     * 的值 ⊕ 本次提交的值）判断，不新开错误码，复用既有 `ValidationFailed`
     * （通用入参/跨字段校验失败）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertCommentConsistent(array $effective): void
    {
        if ((int) $effective['updown_start'] >= (int) $effective['updown_end']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 9D 独立审核 P3-1 返工：`danmaku`/`chatroom` 两个 scope 各自的
     * "默认拉取/保留条数" 与 "硬上限" 之间此前没有跨字段校验，站长能配出
     * `pull_limit_default > pull_limit_max`（或 `history_limit_default >
     * history_limit_max`）这种自相矛盾的组合——运行时 `min($limit,
     * $max)` 兜底不产生功能错误，但配置本身应该被拦（同
     * `assertCommentConsistent()` 先例：跨字段校验放在 `update()` 里、
     * 基于"最终生效值"判断，不新开错误码，复用既有 `ValidationFailed`）。
     * `default === max` 视为合法（区间非空，`min()` 恒等于该值）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertMinMaxConsistent(array $effective, string $defaultKey, string $maxKey): void
    {
        if ((int) $effective[$defaultKey] > (int) $effective[$maxKey]) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `site.analytics_code` 必须符合统计片段文法。
     *
     * @param array<string, mixed> $effective
     */
    private function assertAnalyticsCodeValid(array $effective): void
    {
        if (!AnalyticsCode::isValid((string) ($effective['analytics_code'] ?? ''))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `update.check_url` 只能是空串或 http(s) 绝对地址（通用 `url` 类型还放行站内 `/path`，对出站检查没有意义）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertUpdateCheckUrlValid(array $effective): void
    {
        $url = (string) ($effective['check_url'] ?? '');
        if ($url !== '' && preg_match('#\Ahttps?://[^\s/]+\S*\z#i', $url) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * ：`monitor.user_access_anonymize_days` 与 `retain_user_access_days` 的跨字段校验。匿名化窗口
     * 是 `[保留线, 匿名线)`，`anonymize >= retain`（且 `anonymize > 0`）时窗口恒为空集；v10 保存时静默钳成
     * `retain - 1`，v11 对这种非法输入收紧为 422（站长在后台表单里看不到差别）。`anonymize = 0`（不匿名化）合法。
     *
     * @param array<string, mixed> $effective
     */
    private function assertMonitorConsistent(array $effective): void
    {
        $anonymize = (int) $effective['user_access_anonymize_days'];

        if ($anonymize > 0 && $anonymize >= (int) $effective['retain_user_access_days']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 阶段 10「通知体系」计划任务包 10B：`config.mail.driver` 必须是
     * `MailDriverRegistry` 显式登记过的驱动代码，未登记一律 422
     * `mail_driver_invalid`——不由调用方/配置值拼类名（同
     * `NotifyTypeRegistry`/`notify_type_invalid` 思路）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertMailDriverRegistered(array $effective): void
    {
        // ：空串 = 未启用（v10 `email.type` 为空），合法。
        $driver = (string) $effective['driver'];
        if ($driver !== '' && !MailDriverRegistry::isRegistered($driver)) {
            throw new ApiException(ErrorCode::MailDriverInvalid);
        }
    }

    /**
     * 阶段 10「通知体系」计划任务包 10B v11 取舍 6：SMTP 主机必须过同一套
     * SSRF 地址校验——站长把 `config.mail.host` 配成 `127.0.0.1`/
     * `169.254.169.254`/解析到私网的域名，都必须在**保存配置这一步**就被
     * 拒绝（而不是等到真正发信才发现），复用 `MailHostGuard`（内部转调
     * `SsrfGuard`，与 `SafeHttpClient` 同一份 CIDR 判定，不重复维护）。
     * `host` 为空串（尚未配置）时跳过校验——空配置本来就发不出信，不该
     * 在这一步报错。
     *
     * @param array<string, mixed> $effective
     */
    private function assertMailHostAllowed(array $effective): void
    {
        $host = (string) $effective['host'];
        if ($host === '') {
            return;
        }

        $this->mailHostGuard->assertAllowed($host);
    }

    /**
     * 阶段 10「通知体系」计划任务包 10C：`config.sms.driver` 必须是
     * `SmsDriverRegistry` 显式登记过的驱动代码，未登记一律 422
     * `sms_driver_invalid`——不由调用方/配置值拼类名（同
     * `assertMailDriverRegistered()` 思路）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertSmsDriverRegistered(array $effective): void
    {
        // ：空串 = 未启用（v10 出厂 `sms.type=''`），合法。
        $driver = (string) $effective['driver'];
        if ($driver !== '' && !SmsDriverRegistry::isRegistered($driver)) {
            throw new ApiException(ErrorCode::SmsDriverInvalid);
        }
    }

    /**
     * 阶段 16「AI 与数据分析」计划任务包 16C：`config.ai.driver` 必须是
     * `AiDriverRegistry` 显式登记过的驱动代码，未登记一律 422
     * `ai_driver_invalid`——不由调用方/配置值拼类名（同
     * `assertMailDriverRegistered()`/`assertSmsDriverRegistered()` 思路）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertAiDriverRegistered(array $effective): void
    {
        if (!AiDriverRegistry::isRegistered((string) $effective['driver'])) {
            throw new ApiException(ErrorCode::AiDriverInvalid);
        }
    }

    /**
     * 阶段 16「AI 与数据分析」计划任务包 16C，v11 取舍 4：`config.ai.endpoint`
     * 保存前必须过 SSRF 静态校验——站长把 AI 接口地址配成
     * `127.0.0.1`/`169.254.169.254` 等私网/回环/链路本地/保留地址字面量，
     * 必须在**保存配置这一步**就被拒绝，不等到真正调用才发现（同
     * `assertMailHostAllowed()`/`MailHostGuard` 的既定思路）。这里只做
     * `SafeHttpClient::assertNotObviouslyBlocked()`（不需要网络的静态判定：
     * 协议白名单 + 字面量 IP 黑名单，域名一律放行不做 DNS 解析）——真正
     * 发起调用时 `AiClient::complete()` 会经
     * `SafeHttpClient::validateForSend()` 做完整复检（含 DNS 解析结果），
     * 这是纵深防御的两层，不是重复劳动。空字符串（尚未配置）跳过校验——
     * 空配置本来就调不出去，不该在这一步报错。 起 `ai_content.api_base` 是出站基址（{@see \app\common\service\ai\AiContentChannel}），一并校验。
     *
     * @param array<string, mixed> $effective
     *
     * @throws ApiException ai_endpoint_blocked（`endpoint`/`api_base` 命中 SSRF 静态判定）
     */
    private function assertAiEndpointAllowed(array $effective): void
    {
        foreach (['endpoint', 'api_base'] as $key) {
            $url = (string) ($effective[$key] ?? '');
            if ($url === '') {
                continue;
            }

            try {
                $this->safeHttpClient->assertNotObviouslyBlocked($url);
            } catch (BlockedUrlException) {
                throw new ApiException(ErrorCode::AiEndpointBlocked);
            }
        }
    }

    /**
     * （TPL-5）：`theme_ai.api_base`/`image_api_base` 是站长可写
     * 的出站目标，属 SSRF 面：保存前过 `SafeHttpClient::
     * assertNotObviouslyBlocked()`（同 `assertAiEndpointAllowed()`，错误
     * 码同为 `ai_endpoint_blocked`）；空串（尚未配置）跳过。 起
     * `ai_cover.api_base` 同样是 gen-image 第一级凭据的出站目标，一并校验
     * （`ai_cover` 无 `image_api_base` 键，按 `?? ''` 跳过）。
     *
     * @param array<string, mixed> $effective
     *
     * @throws ApiException ai_endpoint_blocked
     */
    private function assertThemeAiEndpointsAllowed(array $effective): void
    {
        foreach (['api_base', 'image_api_base'] as $key) {
            $url = (string) ($effective[$key] ?? '');
            if ($url === '') {
                continue;
            }

            try {
                $this->safeHttpClient->assertNotObviouslyBlocked($url);
            } catch (BlockedUrlException) {
                throw new ApiException(ErrorCode::AiEndpointBlocked);
            }
        }
    }

    /**
     * ：`config.monitor.webhook_url` 保存前必须过 SSRF 静态校验——站长把 Webhook 地址配成
     * `127.0.0.1` / `169.254.169.254` 等私网 / 回环 / 链路本地字面量（或非 http(s) 协议），必须在**保存这一步**就被拒绝，
     * 不等到告警触发才发现（同 `assertAiEndpointAllowed()` / `assertMailHostAllowed()` 的既定思路）。这里只做
     * `SafeHttpClient::assertNotObviouslyBlocked()`（不需要网络的静态判定，域名一律放行不做 DNS 解析）；真正发请求时
     * `SafeHttpClient::post()` 会做含 DNS 结果的完整复检，这是纵深防御的两层。空串（尚未配置）跳过。
     *
     * ：`heartbeat_url`（外部心跳，每分钟被主动请求）走同一套判定，照 v10 `Monitor.php:311-326` 保存时同样拦私网；
     * 值先 trim（v10 保存时 trim），空串跳过。错误码分开，后台才能指出是哪个字段。
     *
     * @param array<string, mixed> $effective
     *
     * @throws ApiException alert_webhook_url_blocked、monitor_heartbeat_url_blocked
     */
    private function assertMonitorWebhookAllowed(array $effective): void
    {
        // ：照 v10 `Monitor.php:259-273,311-326`，按本次保存后的开关值判定；放行开启时 v10 `guardUrl()` 不做 IP 判定。
        if (($effective['webhook_allow_private'] ?? false) === true) {
            return;
        }
        $this->assertMonitorUrlAllowed((string) $effective['webhook_url'], ErrorCode::AlertWebhookUrlBlocked);
        $this->assertMonitorUrlAllowed((string) $effective['heartbeat_url'], ErrorCode::MonitorHeartbeatUrlBlocked);
    }

    /**
     * @throws ApiException $code
     */
    private function assertMonitorUrlAllowed(string $url, ErrorCode $code): void
    {
        $url = trim($url);
        if ($url === '') {
            return;
        }

        try {
            $this->safeHttpClient->assertNotObviouslyBlocked($url);
        } catch (BlockedUrlException) {
            throw new ApiException($code);
        }
    }

    /**
     * ：`ai_search` scope 的落库前校验。
     * - `module` 取值域是 {@see AI_SEARCH_MODULES}，且不许重复（`string_list` 类型本身只管「是字符串数组」）；
     * - 所有 URL 类字段（`api_base` 与各来源的 `*_url`）过 SSRF 静态校验（`SafeHttpClient::assertNotObviouslyBlocked()`，
     *   同 `assertAiEndpointAllowed()`），422 `ai_endpoint_blocked`；空串（未配置）跳过。`ext_douban_referer` 只是请求头
     *   里的 Referer 值、不是出站目标，不校验。
     *
     * @param array<string, mixed> $effective
     *
     * @throws ApiException validation_failed（`module` 取值域/重复）、ai_endpoint_blocked
     */
    private function assertAiSearchConsistent(array $effective): void
    {
        /** @var array<int, mixed> $modules */
        $modules = (array) $effective['module'];
        if (array_diff($modules, self::AI_SEARCH_MODULES) !== [] || count($modules) !== count(array_unique($modules))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach (self::AI_SEARCH_OUTBOUND_URL_KEYS as $key) {
            $url = (string) $effective[$key];
            if ($url === '') {
                continue;
            }

            try {
                $this->safeHttpClient->assertNotObviouslyBlocked($url);
            } catch (BlockedUrlException) {
                throw new ApiException(ErrorCode::AiEndpointBlocked);
            }
        }
    }

    /**
     * 阶段 12「后台管理全集」计划任务包 12G：`config.template.active` 的
     * 落库前校验，两段判定见 `SCOPES['template']` 字段注释。空串（未选择）
     * 直接放行——留空本来就不应该报错。
     *
     * `html_dir`（阶段 18W-5 新增）只做**格式**校验（`TemplateListService::
     * isValidName()` 的同一份白名单正则，防路径穿越），不做"是否在
     * `theme/` 现存清单内"这层存在性校验——`html_dir` 是模板包内的一个
     * 子目录，不是模板包本身，允许暂时不存在（见 `SCOPES['template']`
     * 字段注释）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertTemplateActiveValid(array $effective): void
    {
        $this->templateListService->assertValidOrEmpty((string) $effective['active']);
        $this->templateListService->assertValidOrEmpty((string) $effective['mobile_active']);

        foreach (['html_dir', 'mobile_html_dir'] as $key) {
            $htmlDir = (string) $effective[$key];
            if ($htmlDir !== '' && !TemplateListService::isValidName($htmlDir)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        foreach (['ads_dir', 'mobile_ads_dir'] as $key) {
            if (!TemplateListService::isValidName((string) $effective[$key])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * ：采集加工词表的条数上限。总长度由字段的 `max`（5000 字符）限制，这里再限制 `旧=新` 对数 ≤ 500、随机词条数 ≤ 500，
     * 防止超大词表拖慢每条入库（`str_replace` 的数组替换是 O(词数 × 文本长度)）。
     *
     * @param array<string, mixed> $effective
     *
     * @throws ApiException validation_failed
     */
    private function assertCollectWordListsValid(array $effective): void
    {
        foreach (['namewords_vod', 'thesaurus_vod', 'playerwords_vod', 'areawords_vod', 'langwords_vod', 'thesaurus_art', 'thesaurus_comment', 'thesaurus_actor', 'thesaurus_role', 'thesaurus_website'] as $key) {
            if (substr_count((string) ($effective[$key] ?? ''), '=') > 500) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        foreach (['words_vod', 'words_art', 'words_comment', 'words_actor', 'words_role', 'words_website'] as $key) {
            if (substr_count((string) ($effective[$key] ?? ''), '#') >= 500) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * 取舍 3：`*_exts` 只能是安全上限清单的子集（不含 `svg`，见
     * `UPLOAD_*_EXT_CEILING` 类文档），且不允许空清单（空清单等于该类型
     * 彻底不能上传，站长如果真要关闭某类型上传，应该在业务侧不暴露入口，
     * 不是靠把扩展名清单清空这种容易被误当成"临时状态"的方式）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertUploadConsistent(array $effective): void
    {
        $this->assertExtSubset((array) $effective['image_exts'], self::UPLOAD_IMAGE_EXT_CEILING);
        $this->assertExtSubset((array) $effective['video_cover_exts'], self::UPLOAD_IMAGE_EXT_CEILING);
        $this->assertExtSubset((array) $effective['subtitle_exts'], self::UPLOAD_SUBTITLE_EXT_CEILING);
        $this->assertExtSubset((array) $effective['attachment_exts'], self::UPLOAD_ATTACHMENT_EXT_CEILING);
        $this->assertExtSubset((array) $effective['media_exts'], self::UPLOAD_MEDIA_EXT_CEILING);

        $this->assertThumbSizeValid((string) $effective['thumb_size']);
        if (!ExternalImageProxy::isValidKey((string) $effective['img_key']) || !ExternalImageProxy::isValidApi((string) $effective['img_api'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!ExternalImageProxy::isValidApi((string) $effective['remoteurl'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * ：`thumb_size` 形如 `300x200,600x400`（只写一个数字或 `300x` 时高 = 宽）；空串合法（不生成），非空最多 5 组、每边 1~4000。
     *
     * @throws ApiException validation_failed
     */
    private function assertThumbSizeValid(string $spec): void
    {
        if ($spec === '') {
            return;
        }
        if (preg_match('/^\d+x?\d*(,\d+x?\d*)*$/', $spec) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $groups = explode(',', $spec);
        if (count($groups) > 5) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($groups as $group) {
            foreach (explode('x', $group) as $side) {
                if ($side !== '' && ((int) $side < 1 || (int) $side > 4000)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }
    }

    /**
     * 阶段 19A：`csp_enabled`（布尔）改名为 `csp_mode`（三态枚举）后，过渡期
     * `PUT /admin/config/security` 请求体仍可能带着旧键——契约已标注弃用，
     * 但不能让存量前端调用方直接收到 422。这里把旧键在校验/落库之前翻译
     * 成新键：`true`→`enforce`、`false`→`off`；请求体里同时出现新键
     * `csp_mode` 时以新键为准（出现新键即视为调用方已经升级，不需要再猜）。
     * 翻译后的键交给下面既有的 `assertType()`/落库流程统一处理，不重复一遍
     * 类型/落库逻辑。
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<int|string, mixed>
     */
    private function mapLegacyCspEnabledKey(array $data): array
    {
        if (!array_key_exists('csp_enabled', $data)) {
            return $data;
        }

        // 旧键必须仍然是合法布尔值才能翻译；不是的话直接拒绝（同
        // assertType() 对 bool 字段的判定），不能静默丢弃一个格式错误的
        // 输入——那会让调用方以为自己的修改已经生效。
        if (!is_bool($data['csp_enabled'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!array_key_exists('csp_mode', $data)) {
            $data['csp_mode'] = $data['csp_enabled'] ? 'enforce' : 'off';
        }

        unset($data['csp_enabled']);

        return $data;
    }

    /**
     * @param array<int, mixed> $exts
     * @param array<int, string> $ceiling
     */
    private function assertExtSubset(array $exts, array $ceiling): void
    {
        if ($exts === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($exts as $ext) {
            if (!is_string($ext) || !in_array($ext, $ceiling, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($exts) !== count(array_unique($exts))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 阶段 19A：13F 原有的「`csp_enabled=true` 却 `csp_policy` 为空串视为
     * 自相矛盾」这条跨字段校验已删除——v10 `csp_policy` 留空的语义是"使用
     * 内置默认策略"（`SecurityHeaders::defaultCspPolicy()`），不是错误，
     * 19A 起 `csp_mode` 无论取哪一态，`csp_policy` 留空都合法。
     *
     * @param array<string, mixed> $effective
     */
    private function assertSecurityConsistent(array $effective): void
    {
        // 阶段 17「监控与安全」计划任务包 17D：白名单每一项必须是合法 IP
        // 或 CIDR（`app\common\util\ClientIp::ipMatches()` 在遇到畸形网段
        // 时只是记一条 warning 后按"不匹配"处理——那是运行时对不可信输入
        // （请求方 IP）的宽容降级，但**配置写入时**是站长自己在编辑白名单，
        // 一条写错的网段（如 `10.0.0.0/abc`）如果放行落库，会让白名单在
        // 匹配阶段悄悄失效而没有任何提示，站长会以为自己已经把某个来源
        // 加入白名单、实际上完全没生效——这里改成写入时就 422 拒绝，把
        // 错误暴露在填错的那一刻。
        /** @var array<int, string> $whitelist */
        $whitelist = $effective['anomaly_ip_whitelist'];
        foreach ($whitelist as $entry) {
            if (!self::isValidIpOrCidr($entry)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        /** @var array<int, string> $patterns */
        $patterns = $effective['anomaly_sensitive_path_patterns'];
        foreach ($patterns as $pattern) {
            if (trim($pattern) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * 格式校验，不做匹配（匹配统一走 `ClientIp::ipMatches()`，见
     * `assertSecurityConsistent()` 上方注释——两者职责不同，这里只挡掉
     * 明显写错的输入，不重新实现一遍匹配算法）。
     */
    private static function isValidIpOrCidr(string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return @inet_pton($entry) !== false;
        }

        [$subnet, $maskBits] = explode('/', $entry, 2);
        $subnetBin           = @inet_pton($subnet);

        if ($subnetBin === false || !preg_match('/^\d+$/', $maskBits)) {
            return false;
        }

        return (int) $maskBits <= strlen($subnetBin) * 8;
    }

    /**
     * 阶段 13 任务包 13F：`enabled=true` 却 `content` 为空串同样是自相矛盾
     * 的组合——打开文字水印但没有任何水印文字内容，同上一条先例。另外
     * `color` 必须是 `#RRGGBB` 格式的十六进制颜色（`isValidString()` 的通用
     * 校验只管长度与控制字符，颜色格式是本组特有的取值约束，收在这里而
     * 不是新增一个 `type`，避免为一个字段单独扩展类型系统）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertWatermarkConsistent(array $effective): void
    {
        if ((bool) $effective['enabled'] && $effective['mode'] === 'text' && trim((string) $effective['content']) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ((bool) $effective['enabled'] && $effective['mode'] === 'image') {
            (new \app\common\service\upload\WatermarkAssetService())->load((int) $effective['image_annex_id']);
        }

        if (preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $effective['color']) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 阶段 14 任务包 14E：12 个页型模板键（8 个既有详情页型 + 阶段 19
     * 批次二新增的 `type`/`play`/`down`/`manga_chapter`）逐一过
     * `UrlRuleTemplate::isValidTemplate()`（占位符白名单/模板引擎语法/
     * `..`／`//`／`?`／`#`／首尾斜杠／同段多占位符／占位符重复，见该类
     * 文档）。任一模板不合法一律 422，复用既有 `ValidationFailed`——同
     * `assertWatermarkConsistent()` 先例，跨字段/结构校验不新开错误码。
     *
     * **跨页型歧义检测**（阶段 19 伪静态路由引擎设计批次一，设计 §4.2，
     * 本批新增）：单个模板各自合法之后，再对 12 个模板键做
     * `C(12,2)=66` 次两两比较（{@see UrlRuleConflictDetector::conflicts()}），
     * 判定是否存在"同一个真实请求路径可能同时匹配两个页型"的歧义——
     * v10 的 `path.*`（生成）与 `rewrite.route`（反解）是两份独立配置，
     * 站长手工书写、v10 从不校验是否一致；v11 让生成与反解读同一份模板，
     * 但仍需要防止两个不同页型的模板本身长得太像而无法确定归属。命中
     * 冲突时错误信息**指出具体冲突的两个页型**（`error.url_rule_conflict`
     * 语言包 key，`{:a}`/`{:b}` 具名占位符，9 语言均已登记）——错误码仍是
     * 既有 `ValidationFailed`（不新开错误码），只是通过 `ApiException` 的
     * `$override` 参数覆盖展示文案，见方法体注释。
     *
     * @param array<string, mixed> $effective
     */
    private function assertUrlRuleConsistent(array $effective): void
    {
        foreach (UrlRuleService::TYPES as $type) {
            if (!UrlRuleTemplate::isValidTemplate((string) $effective[$type])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $types = UrlRuleService::TYPES;
        $count = count($types);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $templateA = (string) $effective[$types[$i]];
                $templateB = (string) $effective[$types[$j]];

                if (UrlRuleConflictDetector::conflicts($templateA, $templateB)) {
                    // 错误码仍是既有的 ValidationFailed（不新增错误码），
                    // 用 `$override` 参数（`app\ExceptionHandle::render()`
                    // 优先取它而不是 `lang($code->messageKey())`）给出一条
                    // 指出具体冲突页型的文案；`{:a}`/`{:b}` 是 ThinkPHP
                    // `lang()` 关联数组变量解析语法，9 语言包均已登记
                    // `error.url_rule_conflict`。
                    throw new ApiException(
                        ErrorCode::ValidationFailed,
                        (string) lang('error.url_rule_conflict', ['a' => $types[$i], 'b' => $types[$j]])
                    );
                }
            }
        }
    }

    /**
     * 阶段 19「伪静态路由引擎」设计批次四（旧链接 301，设计 §7.2，验收方
     * 决定第 2 条）：每次保存 `url_rule` 时，对本次请求实际提交、且取值
     * 与变更前不同的页型模板键（{@see UrlRuleService::TYPES} 12 个），把
     * **变更前**的模板字符串连同变更时间追加写入 `url_rule_history`——
     * **追加而非覆盖**：同一页型可能累积多条历史行，对应"连续改两次规则，
     * 两次的旧地址都要能被反解"这条验收要求（不能只存"上一版"）。**不设
     * 保留期，永久保留**（验收方决定第 2 条原文）。
     *
     * 只追踪 12 个页型模板键，不追踪 `<type>_id_mode`/`encode_key`/
     * `encode_len`——这几个键改变的是"呈现方式"而不是"路径形状"，设计
     * §7.2 原文只提"每次保存 url_rule 时记录一版"对应模板变更；反解历史
     * 版本时复用**当前**生效的 `id_mode`，不追加第二个需要版本化的维度
     * （见 `UrlRuleService::resolveOldLink()` 类文档，属已知简化，不在本
     * 批处理 `id_mode` 变更的历史场景）。
     *
     * **必须在调用方已经开启的事务内调用**——与写入 `config` 表新值同一个
     * 事务（见 `update()` 方法体），保证"新值生效"与"旧值归档"具备原子性，
     * 不会出现"写了新值但没归档旧值"或反过来的中间状态。
     *
     * @param array<string, mixed> $current 本次更新前的 effective 值（已含默认值回填，即 `update()` 里的 `$current`）
     * @param array<string, mixed> $data    本次请求实际提交的键值（只有出现在这里的键才可能发生变化）
     */
    private function recordUrlRuleHistory(array $current, array $data): void
    {
        $now = date('Y-m-d H:i:s');

        foreach (UrlRuleService::TYPES as $type) {
            if (!array_key_exists($type, $data)) {
                continue;
            }

            $oldValue = (string) ($current[$type] ?? '');
            $newValue = (string) $data[$type];
            if ($oldValue === $newValue) {
                continue;
            }

            Db::name('url_rule_history')->insert([
                'type'         => $type,
                'old_template' => $oldValue,
                'replaced_at'  => $now,
            ]);
        }
    }

    /**
     * 阶段 18「部署编排」计划任务包 18U「静态生成」：`page_types` 每个元素
     * 必须在 `StaticPageTypes::ALL`（`app/web` 当前真实支持的 10 个页型）
     * 之内、不能重复、不能为空——同 `assertLangConsistent()` 先例（`lang.
     * enabled` 每个元素必须在系统支持的 9 语言集合内、不能有重复元素、
     * 不能为空）。空 `page_types` 会让 `POST /admin/static/build` 未显式
     * 传 `page_types` 时无任何默认可用页型，视为配置错误而不是"什么都不
     * 生成"的合法状态。
     *
     * @param array<string, mixed> $effective
     */
    private function assertStaticConsistent(array $effective): void
    {
        /** @var array<int, mixed> $pageTypes */
        $pageTypes = (array) $effective['page_types'];

        if ($pageTypes === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($pageTypes as $pageType) {
            if (!is_string($pageType) || !StaticPageTypes::isDefaultable($pageType)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        /** @var array<int, string> $pageTypes 上面的循环已保证元素全是字符串 */

        if (count($pageTypes) !== count(array_unique($pageTypes))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `legacy.datafilter_<type>`（阶段 19L 批次二，设计 §3.2.1）：保存时对
     * 六种类型的有效值各跑一遍受限解析器（`LegacyDataFilterParser`），空
     * 字符串视为"未配置过滤条件"、跳过解析。解析失败时 `ApiException` 的
     * `$override` 消息（解析器内部已按 `assertUrlRuleConsistent()` 的既有
     * 先例格式化为"第 N 个字符处解析失败：原因"）直接透传，不重新包装—— 这
     * 就是"错误信息指出具体位置"这条验收要求的落点。列名白名单按内容类型
     * 对应的表当前真实列（`Db::name($table)->getTableFields()`）现取，不
     * 写死一份可能与 schema 漂移的常量列表。
     *
     * `site.publish_groups`（阶段 18W「多站（站群）能力」计划任务包
     * 18W-4）：JSON 数组，每项 `{id,title,hint,urls[]}`，规则逐条照抄 v10
     * `PublishPage::parseGroups()`——`id` 必须匹配 `^[a-z0-9_-]{1,32}$`、
     * 最多 20 组，`title` 非空且不超过 80 字（UTF-8），`hint` 超过 500 字
     * 截断（不拒绝，同 v10），`urls` 每项过 `PublishGate::sanitizeUrl()`
     * 且单组最多 30 条，一组一条有效 URL 都没有则整组丢弃。
     *
     * **与 v10 的一处有意加严（非遗漏）**：v10 `System.php` 保存逻辑对
     * "提交的原始字符串不是合法 JSON 语法"这种情况完全不报错——直接
     * 把这段无法解析的原始文本存进 `maccms.php`，只有"语法合法但过滤后
     * 零个有效组"才会拒绝（`json_decode($gRaw, true) !== null &&
     * count($groupsParsed) < 1` 那条判断，语法错误时 `json_decode()`
     * 本身返回 `null`，绕过了这条检查）。这是 v10 的一处校验漏洞（脏
     * 配置能被静默存入，渲染时才表现为"什么都不显示"），不是有意为之的
     * 宽松设计。v11 统一按"语法错误"与"语法合法但零个有效组"两种情况
     * 都拒绝——**这两种情况在下面只用同一条"过滤后零个有效组"判断覆盖，
     * 不需要额外单独解析一次 JSON 语法**：`PublishGate::parseGroups()`
     * 内部对语法错误的 JSON（`json_decode()` 返回 `null`）与合法但非
     * 数组的 JSON（`is_array()` 为假）都统一回落到"返回空数组"，与
     * "语法合法但全部条目都不合规"这三种情况在本方法看来是同一件事：
     * 过滤结果是空数组就拒绝。取消了两段各自独立的解析逻辑，只保留一份
     * 判断，不会有"两处解析结果不一致"的风险。
     *
     * 校验通过后返回**重新编码**的规范化 JSON（同 `assertInviteMilestoneTiersValid()`
     * 的既定写法），调用方据此覆盖待写入的 `$data['publish_groups']`——
     * 好处是库里存的永远是"已按 20 组/30 条上限过滤、title/hint 已裁剪"
     * 过的干净数据，读侧 `PublishGate::parseGroups()` 不需要每次读都
     * 重新跑一遍过滤。
     *
     * @throws ApiException validation_failed
     */
    private function assertPublishGroupsValid(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '[]') {
            return '[]';
        }

        $groups = PublishGate::parseGroups($trimmed);
        if ($groups === []) {
            // 语法错误的 JSON、语法合法但非数组的 JSON、语法合法但过滤后
            // 零个有效组——三种情况在 parseGroups() 里都归一成空数组，
            // 这里统一拒绝（类文档「与 v10 的一处有意加严」）。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (string) json_encode($groups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * `site.publish_status` 与 `site.publish_groups` 的跨字段一致性
     * （阶段 18W「多站（站群）能力」计划任务包 18W-4，v10
     * `System.php:216-219`：`$config['site']['site_publish_status'] ===
     * '1' && !$hasGroups` 拒绝保存）——**开启门闸时必须至少配置一组有效
     * 域名组**，`publish_links`（旧式纯文本域名组）不计入这条判断，与
     * v10 完全一致：v10 校验的变量名虽然是
     * `site_publish_err_links_or_groups`，但实际判断条件只看
     * `$hasGroups`，`site_publish_links` 从未参与这条校验（已读源码
     * 核实，不是本类的臆测）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertPublishConsistent(array $effective): void
    {
        if (!(bool) $effective['publish_status']) {
            return;
        }

        if (PublishGate::parseGroups((string) $effective['publish_groups']) === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `provide` scope 的 `ingest_inrule_<t>`/`ingest_uprule_<t>` 必须落在该内容类型
     * 的字母表内。只校验**本次提交**
     * 的键，不校验库里的旧值——旧值若是旧字母表遗留，不应让无关键的保存失败。
     *
     * @param array<string, mixed> $submitted 本次请求提交的键值
     */
    private function assertProvideIngestRulesValid(array $submitted): void
    {
        $mids = [
            'vod'     => CollectIngestService::MID_VOD,
            'art'     => CollectIngestService::MID_ART,
            'manga'   => CollectIngestService::MID_MANGA,
            'actor'   => CollectIngestService::MID_ACTOR,
            'role'    => CollectIngestService::MID_ROLE,
            'website' => CollectIngestService::MID_WEBSITE,
            'comment' => CollectRuleLetters::MID_COMMENT,
        ];

        foreach ($mids as $type => $mid) {
            foreach (['inrule' => CollectRuleLetters::inrule($mid), 'uprule' => CollectRuleLetters::uprule($mid)] as $rule => $allowed) {
                $key = 'ingest_' . $rule . '_' . $type;
                if (!array_key_exists($key, $submitted)) {
                    continue;
                }
                foreach ((array) $submitted[$key] as $letter) {
                    if (!in_array($letter, $allowed, true)) {
                        throw new ApiException(ErrorCode::ValidationFailed);
                    }
                }
            }
        }
    }

    /**
     * ：`imgurl_<t>` 拼在供应接口输出的图片地址前，校验口径同 `upload.remoteurl`（空串，或 `/`、`http(s)://` 开头，无空白、引号、尖括号）。
     *
     * @param array<string, mixed> $effective
     */
    private function assertLegacyImgurlValid(array $effective): void
    {
        foreach (['vod', 'art', 'actor', 'role', 'website', 'manga'] as $type) {
            if (!ExternalImageProxy::isValidApi((string) $effective['imgurl_' . $type])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @param array<string, mixed> $effective
     */
    private function assertLegacyDatafilterValid(array $effective): void
    {
        foreach (['vod', 'art', 'actor', 'role', 'website', 'manga'] as $type) {
            $expr = (string) $effective['datafilter_' . $type];
            if (trim($expr) === '') {
                continue;
            }

            /** @var \think\db\Query $query */
            $query   = Db::name($type);
            $columns = $query->getTableFields();
            $parser  = new \app\common\util\LegacyDataFilterParser($columns);
            $parser->parse($expr);
        }
    }

    /**
     * `invite.milestone_tiers`（阶段 19「邀请奖励与多级分佣体系」计划任务
     * 包 19I-1，设计文档第 4.1 节）：JSON 数组，每项
     * `{count, group_id, duration, points}` 四个键必须齐全、不接受未知键；
     * `count` 正整数且互不相同（重复一律 422，不是静默去重）、`duration`
     * 必须是 `day/week/month/year` 之一、`points`/`group_id` 均为非负整数
     * （`group_id=0` 合法，表示该档不提权只发积分）。**不校验 `group_id`
     * 是否指向一个当前存在/启用的组**——组状态运行时可变，写入时只做
     * 格式合理性校验，运行时兜底见 `InviteMilestoneService`。
     *
     * 校验通过后按 `count` 升序重新编码返回（与提交顺序无关，保证消费方
     * 读到的永远是有序表），调用方（`update()`）据此覆盖待写入的
     * `$data['milestone_tiers']`。
     *
     * @throws ApiException validation_failed
     */
    private function assertInviteMilestoneTiersValid(string $json): string
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $counts = [];
        $tiers  = [];

        foreach ($decoded as $tier) {
            if (!is_array($tier) || array_keys($tier) !== ['count', 'group_id', 'duration', 'points']) {
                // 键集合必须恰好是这四个、且顺序固定——比"只检查存在"更严格，
                // 与仓库其它「未知键一律拒绝」的既定口径一致（见
                // `UserInviteService::assertNoUnknownKeys()`），同时避免
                // 漏写某个键时被 `??` 默认值悄悄放过。
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            [$count, $groupId, $duration, $points] = array_values($tier);

            if (!is_int($count) || $count <= 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_int($groupId) || $groupId < 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_string($duration) || !in_array($duration, ['day', 'week', 'month', 'year'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (!is_int($points) || $points < 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (in_array($count, $counts, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $counts[] = $count;
            $tiers[]  = ['count' => $count, 'group_id' => $groupId, 'duration' => $duration, 'points' => $points];
        }

        usort($tiers, static fn (array $a, array $b): int => $a['count'] <=> $b['count']);

        return (string) json_encode($tiers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function withPluginConfigContext(string $scope, Closure $work): mixed
    {
        if (str_starts_with($scope, 'plugin.')) {
            return PluginRegistry::withConfigContext(substr($scope, strlen('plugin.')), $work);
        }

        return $work();
    }

    private function assertKnownScope(string $scope): void
    {
        if (!$this->isKnownScope($scope)) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * 对 InnoDB 1213 死锁/40001 序列化失败做有上限的重试（小退避），其他异常
     * 原样抛出——同 `TagService::withDeadlockRetry()` 的思路（独立审核第二轮
     * P3-2）。
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function withDeadlockRetry(Closure $work): mixed
    {
        for ($attempt = 1; $attempt <= self::DEADLOCK_RETRY_LIMIT; $attempt++) {
            try {
                return $work();
            } catch (PDOException $e) {
                if (!self::isDeadlock($e) || $attempt === self::DEADLOCK_RETRY_LIMIT) {
                    throw $e;
                }

                usleep(random_int(5000, 20000) * $attempt);
            }
        }

        // 理论不可达（循环体要么 return 要么 throw），只是让 PHPStan 满意。
        throw new ApiException(ErrorCode::InternalError);
    }

    /**
     * 第三轮独立审核 P3-9：不再用字符串匹配 `getMessage()`，改读结构化的 PDO
     * 错误信息——同 `TagService::isDeadlock()` 的思路，见该方法 PHPDoc。
     */
    private static function isDeadlock(PDOException $e): bool
    {
        $info = $e->getData()['PDO Error Info'] ?? null;
        if (!is_array($info)) {
            return false;
        }

        return ($info['SQLSTATE'] ?? null) === '40001' || (int) ($info['Driver Error Code'] ?? 0) === 1213;
    }
}
