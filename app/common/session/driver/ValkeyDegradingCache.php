<?php

declare(strict_types=1);

namespace app\common\session\driver;

use RedisException;
use think\facade\Log;
use think\session\driver\Cache;

/**
 * 给框架内置的 `think\session\driver\Cache` 补 Valkey 故障降级（阶段 19V
 * 「Valkey 挂起时前台会话中间件 500」，根因见
 *  第 14.3 节「结论 2」，
 * 由 18W-3b 真实网络级故障注入发现）。
 *
 * ## 问题
 *
 * `config/session.php` 固定 `type=cache`、`store=redis`（不提供 file 回退，
 * 无状态铁律见该文件注释）。框架自带的
 * `think\middleware\SessionInit::handle()` 在 `$this->session->init()` 里
 * 调用 `Store::init()` → `Cache::read()` → `Cache::store('redis')->get()`
 * （即 `app\common\cache\driver\TimeoutAwareRedis::get()`）——`docker pause`
 * Valkey 后这条调用抛 `RedisException`，`SessionInit::handle()` 与
 * `think\session\driver\Cache::read()`/`write()`/`delete()` 均未捕获，异常
 * 一路冒泡到框架异常处理器，渲染成 500。这条中间件排在
 * `app/web/middleware.php` 的最前面（仅次于 `LoadLangPack`，后者只读
 * Cookie/Header，不碰 Valkey），**任何依赖 session 的 web 页面**在 Valkey
 * 挂起时都会中招，而不是像 `ConfigService`/`DomainResolver`/`SiteResolver`
 * 那样降级（同一族问题，见这几个类的类文档「Valkey 降级语义」一节）。
 *
 * ## 修法：包装驱动而不是改中间件
 *
 * 本类整体继承 `think\session\driver\Cache`，只重写 `read()`/`write()`/
 * `delete()` 三个方法，各自包一层 `try/catch (RedisException)`：
 *
 * - **`read()` 失败 → 视为空会话（游客）**：返回空字符串，与"这个
 *   session id 在缓存里没有数据"完全同一种返回值（`Cache::read()` 原本
 *   就是 `(string) $this->handler->get(...)`，key 不存在时 phpredis 返回
 *   `false`、强转成 `''`）——`Store::init()` 对空字符串的处理是
 *   `if (!empty($data)) { 合并 }`，空串直接跳过合并，`$this->data` 保持
 *   构造时的初始值 `[]`。也就是说"读取失败"与"这个 session id 从未见过"
 *   在 `Store` 这一层被有意做成不可区分的同一种结果，请求按全新访客
 *   身份继续，不阻断。
 * - **`write()`/`delete()` 失败 → 丢弃，记一条警告日志，请求继续完成**：
 *   会话数据本来就只应该是"加速/状态便利"而不是权威数据源（本仓库无状态
 *   铁律下任何需要持久化的业务状态都必须落 MySQL/Valkey 的业务 key，不
 *   能靠 session），写失败的后果止步于"这次请求的会话状态没能持久化"，
 *   不应该让整个响应失败。日志**只记录发生了什么，不记录会话内容**
 *   （`$data`/`$sessionId` 均不写进日志——`$sessionId` 是可用于劫持会话
 *   的凭证，按处理认证令牌的谨慎度对待，见下面「安全影响评估」）。
 *
 * ## 与阶段 18H 请求内短路的联动（不需要额外代码，复用既有机制）
 *
 * 本类不直接持有到 Valkey 的连接，`parent::read()/write()/delete()` 内部
 * 调用的 `$this->handler`（`think\Cache $cache` 经容器注入，
 * `$cache->store(Arr::get($config,'store'))` 即 `Cache::store('redis')`）
 * 与全站其它读 `Cache::store('redis')` 的调用方（`ConfigService`/
 * `IpAccessGuard`/`RequestMetricsMiddleware` 等）取的是**同一个**
 * `TimeoutAwareRedis` 实例——`think\Cache` 是容器单例（
 * `think-container` 的 `Container::make()` 默认缓存解析结果，classic
 * 模式下每个请求有全新的 `App` 容器，实例不跨请求残留），`Cache` 管理器
 * 自己也把已创建的驱动缓存在 `$drivers['redis']` 里，`store('redis')`
 * 命中缓存直接返回同一个对象。
 *
 * 因此：`SessionInit` 排在 `app/web/middleware.php` 最前面，本请求内第一次
 * 触达 Valkey 的正是 session 读取——一旦这里抛过 `RedisException`，
 * `TimeoutAwareRedis::guarded()` 已经把 `$unavailableThisRequest` 标记为
 * `true`（阶段 18H H2），本请求内后续任何其它触达点（`ConfigService::get()`
 * 内部的 Valkey 读、`IpAccessGuard` 的限流计数器等）在真正碰 socket 之前
 * 就直接短路抛出，不再各自等满一次 `OPT_READ_TIMEOUT`。本类的
 * `read()`/`write()`/`delete()` 只是在这条既有短路链路的最外层再包一层
 * "转换成降级结果"，短路本身完全是复用，不是本类新增的能力。真实
 * `docker pause` 端到端实测数字见交付报告与设计文档 19V 小节——三个前台
 * 端点（首页/详情页/带会话写入的探针请求）耗时均落在"单次读超时"量级，
 * 不是随触达点数量叠加。
 *
 * ## 安全影响评估：前台会话里实际存了什么（全仓 grep 结论）
 *
 * `grep -rn "Session::\|session("` 全仓（排除 vendor）结果：**没有任何一处
 * 业务代码往 PHP 原生 session 写入或读取数据**。已核实的三个"看起来像会
 * 用 session"的场景都刻意绕开了它：
 *
 * - **图形验证码**（`app\common\service\captcha\CaptchaService`）：类文档
 *   明确写"v11 无状态铁律下禁止任何依赖单机 Session 的方案"，答案哈希走
 *   独立的 Valkey key（`captcha:<id>`），且 Valkey 不可用时**一律 fail
 *   closed**（抛 `captcha_service_unavailable` 503），不受本次改动影响——
 *   `verify()`/`generate()` 根本不经过 `think\Session`。
 * - **语言偏好**（`think\middleware\LoadLangPack`）：读写走 Cookie
 *   （`$request->cookie()`/`$cookie->set()`），不经过 session。
 * - **登录态**：前台 `app/web/controller` 当前没有任何会员登录/鉴权动作
 *   （唯一的 `User::inviteVisit()` 是匿名埋点接口），不存在"登录态存在
 *   session 里、读失败被当成未登录"这种场景。
 *
 * 结论：**本次把"读失败"降级为"空会话"，在当前代码库下没有任何业务后果
 * 需要 fail-closed**——因为压根没有安全相关的数据存在 session 里可供
 * "绕过"。这不是巧合，是架构上有意为之（`config/session.php`/
 * `CaptchaService` 类文档都在强调"v11 不用 session 存需要持久化或安全
 * 校验的数据"）。这里如实记录这个前提：**将来如果有人往 session 里塞了
 * 需要安全校验的数据（例如某种验证态标记），必须重新评估"读失败视为
 * 空会话"是否还安全**——本类现在的降级语义对"空会话"和"没有开始过
 * 会话"不做区分，任何要求"必须先验证过 A 才能继续 B"的逻辑如果状态存在
 * session 里，都会被这条降级绕过。当前代码库不存在这类逻辑，所以判定
 * 可以安全降级；这不是一个可以一劳永逸的结论。
 *
 * ## 补充发现：`write()`/`delete()` 的请求级"不 500"风险其实比 `read()` 小
 *
 * 交付测试时用真实端到端请求排查发现：`think\middleware\SessionInit::end()`
 * （调用 `session->save()`，也就是 `write()`/`delete()` 真正被触达的
 * 地方）只在 `think\Http::end()` 里执行，而 `Http::end()` 自己整段包了
 * `try { …触发 HttpEnd 事件、执行中间件 end() … } catch (Throwable $e) {
 * $this->app->log->error($e->getMessage()); }`——也就是说，就算
 * `write()`/`delete()` 完全不捕获异常，`Http::end()` 这层框架自带的
 * 兜底也不会让它们的异常反映成响应状态码的 500（`end()` 在
 * `$response` 已经生成之后才跑，异常再传上去也没有意义，框架选择直接
 * 吞掉记日志）。这与 `read()` 完全不同——`read()` 发生在
 * `SessionInit::handle()` 里，是响应生成之前的必经路径，没有任何框架
 * 级兜底，抛出就是真实 500。
 *
 * 这**不代表本类给 `write()`/`delete()` 加的 `try/catch` 是多余的**：
 * 1）本类是"会话降级"这件事的单一权威实现，不应该让一部分降级语义
 * （读）在这里、另一部分（写/删）隐式依赖调用方框架的通用兜底——那份
 * 通用兜底记的是无差别的 `$e->getMessage()`，不是"写失败丢弃"这句
 * 明确的业务语义；2）任何不经过 `think\Http::end()` 就直接调用
 * `Store::save()`/驱动方法的场景（例如单元测试、未来可能出现的 CLI 场景）
 * 不会有这层框架兜底；3）三个方法在同一个类里保持一致的保护形状，
 * 比"读有保护、写靠隐式的调用方兜底"更容易维护和推理。
 *
 * ## 为什么不改 `think\middleware\SessionInit` 或自定义 SessionInit
 *
 * 改中间件需要复制框架那段 `handle()`/`end()` 逻辑（session id 解析、
 * cookie 回写、`end()` 钩子）再包一层 try/catch，且框架版本升级时这份
 * 拷贝会跟不上原版变化。包装驱动只需要三个一行方法各包一层 try/catch，
 * 改动面最小，`think\Session`/`SessionInit` 全部原样复用（`Manager::
 * resolveClass()` 支持 `type` 传完整类名，`config/cache.php` 的
 * `TimeoutAwareRedis` 已经是这个手法的先例，见该配置文件注释）。
 */
final class ValkeyDegradingCache extends Cache
{
    public function read(string $sessionId): string
    {
        try {
            return parent::read($sessionId);
        } catch (RedisException $e) {
            Log::warning('ValkeyDegradingCache::read() 读取会话失败，本次请求按空会话（游客）继续：' . $e->getMessage());

            return '';
        }
    }

    public function write(string $sessionId, string $data): bool
    {
        try {
            return parent::write($sessionId, $data);
        } catch (RedisException $e) {
            Log::warning('ValkeyDegradingCache::write() 写入会话失败，本次会话状态丢弃，不阻断响应：' . $e->getMessage());

            return false;
        }
    }

    public function delete(string $sessionId): bool
    {
        try {
            return parent::delete($sessionId);
        } catch (RedisException $e) {
            Log::warning('ValkeyDegradingCache::delete() 删除会话失败，忽略，不阻断响应：' . $e->getMessage());

            return false;
        }
    }
}
