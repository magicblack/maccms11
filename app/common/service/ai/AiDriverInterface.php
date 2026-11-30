<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;

/**
 * AI 驱动接口（阶段 16「AI 与数据分析」计划任务包 16C，v11 取舍 3/4，
 * 可注入假实现——测试永远不注入生产的 `AiClient`，改用实现本接口的
 * fake，从根上保证测试绝不真实出站）。
 *
 * `AiJobService` 只依赖本接口，不知道也不关心具体驱动怎么发请求；容器
 * 默认绑定见 `app\AppService::register()`（`AiDriverInterface::class
 * => AiClient::class`，同 `MailerInterface::class => SmtpMailer::class`
 * 的既定绑定手法），测试用 `$app->bind(AiDriverInterface::class,
 * fn () => new FakeAiDriver(...))` 覆盖（先 `$app->delete()` 清缓存，
 * 同仓库既有换绑手法）。
 *
 * 当前只有一个注册驱动代码（`AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE`），
 * 因此本接口只有一个生产实现；`config.ai.driver` 是否登记过由调用方
 * （`AiJobService::enqueue()`）在真正发起调用前显式校验（取舍 3：不由
 * 配置值拼类名），本接口方法签名不需要感知"选了哪个驱动"。
 */
interface AiDriverInterface
{
    /**
     * @throws BlockedUrlException
     * @throws NetworkException 连接/协议层错误，按 `NetworkErrorKind` 分类
     *                          （`Timeout`/`ServerError`/`ConnectionFailed`
     *                          可重试；`ClientError` 不可重试），供调用方
     *                          （`app\common\job\Ai\TaskJob`）决定是否重试
     * @throws AiResponseInvalidException 响应体不是合法 JSON，或缺少期望字段
     * @throws AiTestEnvironmentBlockedException 测试环境护栏（生产实现
     *                          `AiClient` 在 `app_env=testing` 时的最后
     *                          一道防线；本接口在此声明，是为了让任何驱动
     *                          都可以实现同样的护栏，也让 `TaskJob` 侧的
     *                          `catch` 分支对 `AiDriverInterface` 这个抽象
     *                          类型本身就是可达的，不依赖具体实现）
     */
    public function complete(AiCompletionRequest $request): AiCompletionResult;
}
