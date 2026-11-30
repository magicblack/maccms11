<?php

declare(strict_types=1);

namespace app\common\job\Sms;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\sms\SmsService;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 短信发送队列任务（队列 `sms.send`，阶段 10「通知体系」计划任务包
 * 10C，照抄 `app\common\job\Mail\SendJob` 的既定重试口径与结构，8B 既定
 * 重试口径）：`SmsService::enqueueVerificationCode()` 只负责入队，真正
 * 调用 `SmsDriverInterface::send()` 在这里（经 `SmsService::deliver()`）。
 *
 * 重试分类严格照 8B `FetchJob`/10B `Mail\SendJob` 口径：`NetworkErrorKind`
 * 的 Timeout/ServerError/ConnectionFailed 且尝试次数未达上限（3 次）时
 * `release()` 延迟重试（`30 * attempts` 秒退避）；ClientError（含服务商
 * 返回的非 `OK`/`Ok` 业务错误码）与 `BlockedUrlException`（SSRF 拦截），
 * 以及可重试错误耗尽重试次数，一律标记失败并删除任务。`fire()` 顶层
 * `catch (Throwable)` 兜底（8B 遗留 P2 教训：任何未预料异常也必须让任务
 * 干净退出，不能让 think-queue 的 worker 因未捕获异常反复原样重投）。
 *
 * @phpstan-type SendJobData array{msg_id: int, to: string, template_code: string, params: array<int|string, string>}
 */
final class SendJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(private readonly SmsService $smsService)
    {
    }

    /**
     * @param SendJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->process($job, $data);
        } catch (Throwable $e) {
            Log::record('sms.send msg_id=' . $data['msg_id'] . ' 未预期异常：' . $e->getMessage(), 'error');
            $job->delete();
        }
    }

    /**
     * @param SendJobData $data
     */
    private function process(Job $job, array $data): void
    {
        $msgId = (int) $data['msg_id'];

        $row = Db::name('msg')->where('id', $msgId)->field(['id', 'status'])->find();
        if ($row === null || (int) $row['status'] === 1) {
            // 不存在（被清理）或已经成功发送过（重复投递）——直接结束，
            // 不重复发送。
            $job->delete();

            return;
        }

        $to           = (string) $data['to'];
        $templateCode = (string) $data['template_code'];
        $params       = $data['params'];

        try {
            $this->smsService->deliver($msgId, $to, $templateCode, $params);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("sms.send msg_id={$msgId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            $this->smsService->markFailed($msgId, $e->getMessage());
            $job->delete();

            return;
        } catch (BlockedUrlException $e) {
            $this->smsService->markFailed($msgId, $e->getMessage());
            $job->delete();

            return;
        }

        $job->delete();
    }
}
