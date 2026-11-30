<?php

declare(strict_types=1);

namespace app\common\job\Notify;

use app\common\service\ConfigService;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\webpush\PushSubscriptionGoneException;
use app\common\service\webpush\WebPushSender;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use think\queue\Job;
use Throwable;

/**
 * Web Push 批次投递（队列 `notify.push`，阶段 10「通知体系」计划任务包
 * 10D，重试口径同 8B 定案）：一次 `fire()` 最多处理 `batch_size` 个订阅，
 * 逐个发送、逐个提交游标——不是"整批发完再一次性提交"，理由见下文
 * 「幂等设计」。
 *
 * payload：`{queue_id: int, batch_size: int}`——**不携带起始游标**，
 * `push_queue.last_id` 才是权威进度，每次 `fire()` 都从库里现读，见下文。
 *
 * ## 幂等设计（独立于 payload 是否被重复投递）
 *
 * 每处理完一个订阅（无论成功、订阅失效、还是不可重试的客户端错误），立刻
 * 用条件更新提交这一步的进度：
 *
 * `sql
 * UPDATE push_queue SET last_id=?, sent=sent+?, failed=failed+?
 * WHERE id=? AND status=1 AND last_id=<处理前读到的值>
 * `
 *
 * `WHERE ... AND last_id=<处理前的值>` 是乐观锁守卫（同 8B
 * `CollectRunService::completePage()` 的条件更新范式）：只有当前这一步的
 * 前提（"游标还停在我开始处理这个订阅之前的位置"）仍然成立才会生效。
 * 这样设计带来两个效果：
 *
 * 1. **同一批次 Job 被重复投递不会重复推送**——不管是这条消息本身被
 *    Redis 重新投递，还是先前一次 `fire()` 已经把游标推过了某个订阅，
 *    重新执行时都会先看到 `push_queue.last_id` 已经不小于该订阅 id，
 *    从而跳过它、只处理更靠后的订阅（或者发现已经处理完，直接判定
 *    完成）——不存在"整批重发"的窗口。
 * 2. **可重试网络错误只重试卡住的那一个订阅**——`Timeout`/`ServerError`/
 *    `ConnectionFailed` 命中时本次 `fire()` 直接 `release()`；游标还停在
 *    上一个成功订阅之后，下一次执行会先跳过已提交的那些，从卡住的这个
 *    继续，不会对已经成功的订阅重复推送。
 *
 * 已知取舍：如果同一条订阅在真正并发（而不是"先后重试"）的两次 `fire()`
 * 里同时被读到、同时发出推送请求，条件更新只保证 DB 计数不会重复计入，
 * 不保证浏览器端不会收到两条完全相同的推送——单消费者队列模型下这个窗口
 * 极窄，同 8B 对 `collect.fetch`/`buffer.flush` 的既有取舍一致，未额外加锁。
 *
 * ## 故障隔离（独立审核 P0 返工）
 *
 * `POST /api/push/subscribe` 不需要登录、只做入参形状校验，任何人都能
 * 提交一条 `endpoint=http://127.0.0.1/x` 之类的订阅写进库里。旧版实现只
 * 在 per-item 捕获里处理 `PushSubscriptionGoneException`/`NetworkException`
 * 两种异常，`WebPushSender::send()` 内部 `SafeHttpClient::validateForSend()`
 * 对私网/回环地址抛出的 `BlockedUrlException`、`WebPushEncryptor`/
 * `VapidTokenBuilder` 对畸形数据抛出的 `RuntimeException` 都会穿透
 * `process()`，被 `fire()` 顶层 `catch(Throwable)` 兜底成"整批
 * `status=-1`"——`failed` 不 +1，毒药订阅也不删除，且因为处理顺序恒是
 * `id > last_id ORDER BY id ASC`，此后每个新批次都会立刻撞上它、整批
 * 失败，构成可被匿名触发的永久性、站点级拒绝服务。
 *
 * 现在 per-item 循环把 `BlockedUrlException`/`RuntimeException`
 * （`PushSubscriptionGoneException`/`NetworkException` 除外，它们各自已有
 * 专门的 catch 分支，顺序在前）当作"订阅级不可重试错误"处理：`failed+1`、
 * 删除该订阅行（它既不可达又可能是攻击载荷，留着就是下一次的地雷）、
 * 记日志、继续处理批次剩余订阅——同 410 的处理口径。
 *
 * 这要求 `WebPushSender::send()` 抛出的 `RuntimeException` 必须只代表
 * "这一条订阅本身的问题"，不能包含"整批共用的 VAPID 配置有问题"（否则
 * 配置问题会被误判成"这条订阅有问题"，逐条错误删除合法订阅）。为此 VAPID
 * 密钥的配置性校验（未配置/格式无效）被抽成
 * {@see \app\common\service\webpush\WebPushSender::assertVapidConfigured()}，
 * 本类在循环**开始前**单独调一次——配置性错误在这里直接抛出，不落进
 * per-item 的 try/catch 范围内，照旧穿透到 `fire()` 顶层判定整批失败。
 */
final class PushJob
{
    /** 可重试网络错误的最大尝试次数（含首次），第 3 次仍失败即放弃这一个订阅（不重试、不删除订阅、计入 failed）。 */
    private const MAX_ATTEMPTS = 3;

    /** 每次重试的延迟秒数按尝试次数线性增长（30/60/90...），同 8B 既有口径。 */
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WebPushSender $sender,
    ) {
    }

    /**
     * @param array{queue_id: int, batch_size: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $queueId = (int) $data['queue_id'];

        try {
            $this->process($job, $queueId, (int) $data['batch_size']);
        } catch (Throwable $e) {
            // 顶层兜底（8B 遗留 P2 的教训）：任何未预期异常（配置性错误、
            // 加密失败等）都不能让批次永远停在 status=1；直接判定这个批次
            // 失败，恢复靠站长重新建一个批次。
            Log::record(sprintf('notify.push queue_id=%d 未预期异常，批次判定失败：%s', $queueId, $e->getMessage()), 'error');
            Db::name('push_queue')->where(['id' => $queueId, 'status' => 1])->update([
                'status'     => -1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $job->delete();
        }
    }

    private function process(Job $job, int $queueId, int $batchSize): void
    {
        $queue = Db::name('push_queue')->where('id', $queueId)->find();
        if ($queue === null || (int) $queue['status'] !== 1) {
            // 不是"待本 Job 推进"的状态（已完成/已失败/尚未被 dispatch-due
            // 认领）：不做任何事，直接丢弃这条消息。
            $job->delete();

            return;
        }

        $payload = [
            'title' => (string) $queue['title'],
            'body'  => (string) $queue['body'],
            'url'   => (string) $queue['url'],
            'icon'  => (string) $queue['icon'],
        ];
        $vapidConfig = $this->configService->get('webpush');
        // 独立审核 P0 返工：配置性校验在循环外单独做一次，不能让"整批共用
        // 的 VAPID 密钥没配好"落进下面 per-item 的 try/catch 范围内被误判
        // 成"这条订阅有问题"（见类文档「故障隔离」）。抛出后穿透到 fire()
        // 顶层 catch(Throwable)，整批判定失败，行为与返工前完全一致。
        $this->sender->assertVapidConfigured($vapidConfig);

        $lastId = (int) $queue['last_id'];

        for ($processed = 0; $processed < $batchSize; ++$processed) {
            $sub = Db::name('push_subscription')->where('id', '>', $lastId)->order('id', 'asc')->find();

            if ($sub === null) {
                // 没有更多订阅了：条件标记完成。
                Db::name('push_queue')->where(['id' => $queueId, 'status' => 1, 'last_id' => $lastId])->update([
                    'status'     => 2,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $job->delete();

                return;
            }

            $subId  = (int) $sub['id'];
            $sent   = 0;
            $failed = 0;
            $gone   = false;

            try {
                $this->sender->send($sub, $payload, $vapidConfig);
                $sent = 1;
            } catch (PushSubscriptionGoneException $e) {
                $gone   = true;
                $failed = 1;
            } catch (NetworkException $e) {
                $retryable = in_array($e->kind, [
                    NetworkErrorKind::Timeout,
                    NetworkErrorKind::ServerError,
                    NetworkErrorKind::ConnectionFailed,
                ], true);

                if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                    Log::record(sprintf(
                        'notify.push queue_id=%d subscription_id=%d 网络错误将重试（第 %d 次尝试）：%s',
                        $queueId,
                        $subId,
                        $job->attempts(),
                        $e->getMessage(),
                    ), 'warning');
                    $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                    return;
                }

                Log::record(sprintf('notify.push queue_id=%d subscription_id=%d 推送失败：%s', $queueId, $subId, $e->getMessage()), 'warning');
                $failed = 1;
            } catch (RuntimeException $e) {
                // 订阅级不可重试错误（独立审核 P0 返工，见类文档「故障
                // 隔离」）：`BlockedUrlException`（`endpoint` 命中 SSRF
                // 拦截，恶意/伪造订阅的常见形态）或 `WebPushEncryptor`/
                // `VapidTokenBuilder` 对畸形 `p256dh`/`auth` 抛出的
                // `RuntimeException`——这一条订阅永远推不通，且很可能是
                // 攻击载荷，同 410 一样删除，不留作下一批次的地雷。
                // VAPID 配置本身的问题已经在循环开始前被
                // `assertVapidConfigured()` 拦下并整批失败，不会走到这里。
                Log::record(sprintf('notify.push queue_id=%d subscription_id=%d 订阅不可用，已删除：%s', $queueId, $subId, $e->getMessage()), 'warning');
                $gone   = true;
                $failed = 1;
            }

            if ($gone) {
                Db::name('push_subscription')->where('id', $subId)->delete();
            }

            $updated = Db::name('push_queue')->where(['id' => $queueId, 'status' => 1, 'last_id' => $lastId])->update([
                'last_id'    => $subId,
                'sent'       => Db::raw('sent + ' . $sent),
                'failed'     => Db::raw('failed + ' . $failed),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            if ($updated === 0) {
                // 游标被别的执行抢先推进过（同一批次的并发/重复投递）：
                // 已经有人在处理这个批次，不再继续。
                $job->delete();

                return;
            }

            $lastId = $subId;
        }

        // 这一次 fire() 已经处理满 batch_size 个，可能还有更多订阅，
        // 投递下一批（新的一条消息，同样不带起始游标，下次执行现读
        // `push_queue.last_id`）。
        Queue::push(self::class, ['queue_id' => $queueId, 'batch_size' => $batchSize], 'notify.push');
        $job->delete();
    }
}
