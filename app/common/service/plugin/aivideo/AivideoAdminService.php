<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * AI 短视频后台任务台与计划任务地址的业务入口，对应 v10 `addons/mpt/controller/Api.php` 的各动作：先按动作扣频率额度
 * （{@see AivideoRateLimiter}），再调 {@see AivideoTaskService} / {@see AivideoScriptBuilder}；v10 返回 `code=0` 的业务失败一律抛 422
 * `aivideo_failed`，`message` 是脱敏后的 v10 文案。会调用 MoneyPrinterTurbo 或推进任务的动作要求插件已启用（422 `plugin_not_enabled`）。
 */
final class AivideoAdminService
{
    public function __construct(
        private readonly AivideoTaskService $tasks,
        private readonly AivideoScriptBuilder $scripts,
        private readonly AivideoRateLimiter $limiter,
    ) {
    }

    /** @return list<array{id: int, name: string, year: int, class: string}> */
    public function searchVods(int $adminId, string $keyword): array
    {
        $this->limiter->consume('search', 'a:' . $adminId);
        $keyword = trim(strip_tags($keyword));
        if ($keyword === '') {
            throw new ApiException(ErrorCode::AivideoFailed, AivideoText::t('err_keyword_required'));
        }

        return $this->tasks->searchVods($keyword);
    }

    /** @return array<string, mixed> */
    public function preview(int $adminId, int $vodId): array
    {
        $this->limiter->consume('preview', 'a:' . $adminId);
        $res = $this->scripts->preview($vodId, (string) $this->tasks->config()['script_mode']);

        return self::unwrap($res) + ['message' => $res['msg']];
    }

    /**
     * @param string|array<int, mixed> $terms
     *
     * @return array<string, mixed>
     */
    public function submit(int $adminId, int $vodId, string $subject, string $script, string|array $terms): array
    {
        $this->limiter->consume('submit', 'a:' . $adminId);
        self::assertEnabled();

        return self::unwrap($this->tasks->create($vodId, $adminId, $subject, $script, $terms));
    }

    /** @return array<string, mixed> */
    public function retry(int $adminId, int $taskId): array
    {
        // 与提交共用 submit 桶（v10 `Api::retry()` 同）。
        $this->limiter->consume('submit', 'a:' . $adminId);
        self::assertEnabled();

        return self::unwrap($this->tasks->retry($taskId));
    }

    public function remove(int $adminId, int $taskId): void
    {
        $this->limiter->consume('remove', 'a:' . $adminId);
        self::unwrap($this->tasks->remove($taskId));
    }

    public function cleanup(int $adminId, int $days): int
    {
        $this->limiter->consume('cleanup', 'a:' . $adminId);

        return $this->tasks->cleanup($days);
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, page_count: int} */
    public function list(int $adminId, int $page, int $taskId, int $vodId): array
    {
        $this->limiter->consume('status', 'a:' . $adminId);

        return $this->tasks->list($page, $taskId, $vodId);
    }

    /** @return array<string, mixed> */
    public function advance(int $adminId): array
    {
        $this->limiter->consume('poll', 'a:' . $adminId);
        self::assertEnabled();

        return self::unwrap($this->tasks->advance());
    }

    public function ping(int $adminId): string
    {
        $this->limiter->consume('ping', 'a:' . $adminId);
        $res = $this->tasks->ping();
        self::unwrap($res);

        return $res['msg'];
    }

    /**
     * 影片编辑页「生成宣传片」按钮是否显示（v10 `Mpt::viewFilter()`：插件已启用且配好了服务地址与 Token）。
     *
     * @return array{enabled: bool, configured: bool}
     */
    public function status(): array
    {
        $cfg = $this->tasks->config();

        return ['enabled' => self::enabled(), 'configured' => $cfg['api_base'] !== '' && $cfg['api_key'] !== ''];
    }

    /**
     * 任务台底部的计划任务地址（v10 任务台 `section_cron`）。`cron_token` 在配置接口里按密钥打码，这里给出明文，权限同「推进一次」（`aivideo.create`）：
     * 拿到地址能做的事不超出该权限本来就能做的。`path` 为相对站点根的路径，token 未配置时为空串。
     *
     * @return array{token: string, path: string}
     */
    public function cronUrl(): array
    {
        $token = (string) $this->tasks->config()['cron_token'];

        return ['token' => $token, 'path' => $token === '' ? '' : '/api/plugins/aivideo/cron?token=' . rawurlencode($token)];
    }

    /**
     * 计划任务地址（v10 `Api::cron()`）：插件未启用 404；按 IP 限频；token 为空、短于 16 位或不一致 403（定长比较）。
     *
     * @return array<string, mixed>
     */
    public function cron(string $ip, string $token, int $limit): array
    {
        if (!self::enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $this->limiter->consume('cron', 'ip:' . $ip);
        $expected = (string) $this->tasks->config()['cron_token'];
        if ($expected === '' || strlen($expected) < 16 || !hash_equals($expected, $token)) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        return self::unwrap($this->tasks->advance(max(0, min(20, $limit))));
    }

    private static function enabled(): bool
    {
        return (int) Db::name('plugin')->where('slug', 'aivideo')->value('status') === 2;
    }

    private static function assertEnabled(): void
    {
        if (!self::enabled()) {
            throw new ApiException(ErrorCode::PluginNotEnabled);
        }
    }

    /**
     * @param array{ok: bool, msg: string, data: array<string, mixed>} $res
     *
     * @return array<string, mixed>
     */
    private static function unwrap(array $res): array
    {
        if (!$res['ok']) {
            throw new ApiException(ErrorCode::AivideoFailed, $res['msg']);
        }

        return $res['data'];
    }
}
