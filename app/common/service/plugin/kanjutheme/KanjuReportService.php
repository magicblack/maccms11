<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ClientIp;
use think\facade\Db;

/** 反馈 batch 落库（§2.9）。 */
final class KanjuReportService
{
    private const TABLE = 'plugin_kanjutheme_report_event';

    private const TYPES = ['playback_feedback', 'bug_report', 'user_feedback'];

    /** 单批条数、单条字数上限：游客也能提交，不设上限等于开放灌库。 */
    public const BATCH_MAX = 20;

    public const MESSAGE_MAX = 2000;

    /** 每来源 IP 每分钟最多提交几批（游客与会员共用 IP 桶）。 */
    private const RATE_MAX = 30;

    private const RATE_WINDOW = 60;

    public function __construct(private readonly SocialRateLimiter $rateLimiter)
    {
    }

    /**
     * @param array<mixed> $events 客户端原样提交的数组，非数组元素跳过
     *
     * @return array{accepted: int}
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function batch(int $userId, string $clientId, string $ip, array $events): array
    {
        if ($events === [] || count($events) > self::BATCH_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->rateLimiter->assert('kanju_report', 'ip:' . ClientIp::rateLimitBucket($ip), self::RATE_MAX, self::RATE_WINDOW);
        // 先整批校验再写库：中途抛 422 不能留下前几条半截数据
        $now  = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $type = $event['type'] ?? 'user_feedback';
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $message = is_string($event['message'] ?? null) ? trim($event['message']) : '';
            if ($message === '' || mb_strlen($message) > self::MESSAGE_MAX) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $rows[] = [
                'user_id'    => $userId,
                'client_id'  => mb_substr($clientId, 0, 64),
                'event_type' => $type,
                'vod_id'     => max(0, (int) ($event['vod_id'] ?? 0)),
                'message'    => $message,
                'client_at'  => self::clientAt($event['client_at'] ?? null),
                'created_at' => $now,
            ];
        }
        if ($rows !== []) {
            Db::name(self::TABLE)->insertAll($rows);
        }
        $accepted = count($rows);

        return ['accepted' => $accepted];
    }

    /** 客户端时间只接受 `Y-m-d H:i:s` 或 `Y-m-d`，其它一律存 NULL（不存在的日期写进 DATETIME 列会报错）。 */
    private static function clientAt(mixed $raw): ?string
    {
        $raw = is_string($raw) ? trim($raw) : '';
        foreach (['!Y-m-d H:i:s', '!Y-m-d'] as $format) {
            $at = \DateTimeImmutable::createFromFormat($format, $raw);
            if ($at !== false && $at->format(ltrim($format, '!')) === $raw) {
                return $at->format('Y-m-d H:i:s');
            }
        }

        return null;
    }
}
