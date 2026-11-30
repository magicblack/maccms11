<?php

declare(strict_types=1);

namespace app;

use app\common\cache\RequestLocalCache;
use app\common\service\ai\AiClient;
use app\common\service\ai\AiDriverInterface;
use app\common\service\ai\AiStreamingDriverInterface;
use app\common\service\mail\MailerInterface;
use app\common\service\mail\SmtpMailer;
use app\common\service\monitor\BoundedProcFileReader;
use app\common\service\monitor\DatabaseServiceStatusSource;
use app\common\service\monitor\MonitorProbeRuntime;
use app\common\service\monitor\ProcFileReader;
use app\common\service\monitor\ResourceRuntime;
use app\common\service\monitor\ServiceStatusSource;
use app\common\service\monitor\SystemMonitorProbeRuntime;
use app\common\service\monitor\SystemResourceRuntime;
use app\common\service\plugin\market\PluginMarketAutoloader;
use app\common\service\sse\EchoFrameSink;
use app\common\service\sse\FrameSink;
use app\common\service\sse\SubscriptionSourceFactory;
use app\common\service\sse\ValkeySubscriptionSourceFactory;
use app\common\util\Clock;
use app\common\util\NodeIdentity;
use app\common\util\RandomPercent;
use app\common\util\RandomSource;
use app\common\util\SystemClock;
use app\common\util\SystemNodeIdentity;
use app\common\util\SystemRandomPercent;
use app\common\util\SystemRandomSource;
use think\Service;

/**
 * 应用服务类
 */
class AppService extends Service
{
    public function register(): void
    {
        $this->app->bind(ProcFileReader::class, BoundedProcFileReader::class);
        $this->app->bind(ResourceRuntime::class, SystemResourceRuntime::class);
        $this->app->bind(ServiceStatusSource::class, DatabaseServiceStatusSource::class);
        $this->app->bind(MonitorProbeRuntime::class, SystemMonitorProbeRuntime::class);
        // 阶段 9 任务包 9A「SSE 基础设施」：接口 → 生产实现的默认绑定。
        // 测试用 dispatchRequest() 的 onRouteLoaded 回调在真正处理请求的
        // 那个新容器上覆盖成假实现（同仓库既有的 SafeHttpClient 假 transport
        // 绑定手法），不影响这里的生产默认值。
        $this->app->bind(Clock::class, SystemClock::class);
        $this->app->bind(SubscriptionSourceFactory::class, ValkeySubscriptionSourceFactory::class);
        $this->app->bind(FrameSink::class, EchoFrameSink::class);
        // 独立审核 P1-2 返工：SseConnectionLimiter 的单节点并发连接上限按
        // 节点标识隔离，见 NodeIdentity 类文档。
        $this->app->bind(NodeIdentity::class, SystemNodeIdentity::class);
        // 阶段 10「通知体系」计划任务包 10B「邮件通道」：接口 → 生产实现
        // （SMTP）的默认绑定。测试用 `$app->bind(MailerInterface::class, ...)`
        // 换成假实现前记得先 `$app->delete(MailerInterface::class)` 清缓存
        // （同上面 SSE 绑定注释、`SafeHttpClient` 既有换绑手法）；未注入假
        // 实现时，`SmtpMailer` 自身在测试环境（`app_env=testing`）也会拒绝
        // 真实出站，见该类文档。
        $this->app->bind(MailerInterface::class, SmtpMailer::class);
        // 阶段 15 任务包 15A「应用凭据」返工：`app_key`/`app_secret` 的
        // 生成必须走可注入的 CSPRNG 接口，见 RandomSource 类文档——独立
        // 审核指出把 random_bytes() 换成弱 PRNG 时套件毫无反应，属于安全
        // 风险。测试对 SystemRandomSource 做源码级断言即可锁死这条默认绑定。
        $this->app->bind(RandomSource::class, SystemRandomSource::class);
        // ：L0 请求内备忘，容器内单例——classic 模式每请求新建 `App`，
        // 容器重建即清空，不落盘、不跨请求（规范第四章）。
        $this->app->instance(RequestLocalCache::class, new RequestLocalCache());
        // 阶段 16「AI 与数据分析」计划任务包 16C「AI 基础设施」：接口 →
        // 生产实现的默认绑定，同上面 MailerInterface 的既定绑定手法。
        // 测试用 `$app->bind(AiDriverInterface::class, ...)` 换成假实现前
        // 记得先 `$app->delete(AiDriverInterface::class)` 清缓存；未注入
        // 假实现时，`AiClient` 自身在测试环境（`app_env=testing`）也会
        // 拒绝真实出站，见 `app\common\service\ai\CurlAiTransport` 类文档。
        $this->app->bind(AiDriverInterface::class, AiClient::class);
        // ：流式驱动（`AiStreamService` 依赖它），同一生产实现。
        $this->app->bind(AiStreamingDriverInterface::class, AiClient::class);
        // 阶段 17「监控与安全」计划任务包 17E 返工：`AccessLogSampler` 的
        // 抽样判定改走可注入的 `RandomPercent`，见该接口类文档——原因是
        // 统计区间断言的 Z 值为了不偶发假红必须取宽，取宽后又测不出
        // `sample_rate` 本身被读错的情况。测试改绑脚本化的假实现，把
        // 断言从概率区间换成精确值，同上面 SSE 相关绑定的既定换绑手法。
        $this->app->bind(RandomPercent::class, SystemRandomPercent::class);
    }

    public function boot(): void
    {
        // 阶段 19「插件在线安装」计划任务包 PLG-1：市场插件运行时自动
        // 加载器，独立于 Composer 静态 PSR-4 映射，见该类文档。
        PluginMarketAutoloader::register($this->app);
    }
}
