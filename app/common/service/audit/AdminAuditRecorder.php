<?php

declare(strict_types=1);

namespace app\common\service\audit;

use app\common\model\Admin;
use app\common\service\ConfigService;
use app\common\util\AuditFieldMasker;
use app\common\util\AuditPayloadCrypto;
use app\common\util\ClientIp;
use app\common\util\DeviceCategoryClassifier;
use app\common\util\IpTruncator;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * 管理员审计的写入端（阶段 17「监控与安全」计划任务包 17A）。
 *
 * 由 `app\admin\middleware\AdminAuditLogger` 在后台写入类请求
 * （POST/PUT/PATCH/DELETE，见 {@see self::LOGGED_METHODS}）拿到最终 `Response`
 * 之后调用。**本类只负责"记什么、怎么脱敏"，不负责"记录失败要不要影响
 * 主流程"**——那是调用方 `AdminAuditLogger::handle()` 的职责（外层
 * try/catch，验收标准 11），本类方法允许直接抛出底层异常。
 *
 * 未识别出管理员身份（`$request->authUser` 不是 `Admin` 实例，如
 * token 缺失/无效导致的 401）时不记录——审计的前提是"知道是谁做的"，
 * 匿名/鉴权失败的尝试不在本包范围内。
 *
 * **开关照 v10**：`security.admin_audit_enabled` 关（出厂）时
 * 不记任何请求；`admin_audit_get` 开时 GET 也记（载荷为查询参数，审计页本身不记）；`admin_audit_extra_redact` 的片段
 * 包含在参数名里（不分大小写）即遮蔽；`admin_audit_encrypt` 开时载荷加密存储（{@see AuditPayloadCrypto}）。
 * 判定在 {@see shouldRecord()}，调用方（`AdminAuditLogger`、`BulkIoAudit`）先问它再调 {@see recordFromRequest()}。
 */
final class AdminAuditRecorder
{
    /** @var array<int, string> */
    public const LOGGED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public static function shouldLog(string $method): bool
    {
        return in_array(strtoupper($method), self::LOGGED_METHODS, true);
    }

    /**
     * 中间件用：总开关开，且是写请求，或开了「记录 GET」的 GET 请求（审计页 `Audit` 控制器除外，同 v10 跳过 `adminaudit`）。
     */
    public function shouldRecord(Request $request): bool
    {
        // 上传未签名插件包（会执行任意代码）不受总开关控制，恒留痕（v10 无此功能；偏离类别 2 安全，见  计划偏离表 #2）。
        if (self::isPluginUpload($request)) {
            return true;
        }
        $security = $this->configService->get('security');
        if (!(bool) $security['admin_audit_enabled']) {
            return false;
        }
        if (self::shouldLog($request->method())) {
            return true;
        }

        return strtoupper($request->method()) === 'GET' && (bool) $security['admin_audit_get'] && $request->controller() !== 'Audit';
    }

    /**
     * 批量导出（GET）显式审计用：总开关开时记；开了「记录 GET」时中间件已经记过，这里不重复。
     */
    public function shouldRecordExport(): bool
    {
        $security = $this->configService->get('security');

        return (bool) $security['admin_audit_enabled'] && !(bool) $security['admin_audit_get'];
    }

    public function recordFromRequest(Request $request, Response $response): void
    {
        $admin = $request->authUser;

        if (!$admin instanceof Admin) {
            return;
        }

        $method = strtoupper($request->method());
        /** @var array<int|string, mixed> $body */
        // GET（「记录 GET」与批量导出的显式审计）没有请求体，载荷为查询参数（同 v10 `param()`）；`put()` 对 GET 请求会因输入为 null 抛 TypeError。
        $body = match ($method) {
            'POST'  => (array) $request->post(),
            'GET'   => (array) $request->get(),
            default => (array) $request->put(),
        };

        $target       = self::resolveTarget($request, $body);
        $pluginUpload = self::isPluginUpload($request);

        $userAgent = $request->header('User-Agent');
        $userAgent = is_string($userAgent) ? $userAgent : '';

        $httpStatus = $response->getCode();
        $success    = $httpStatus < 400;
        $errorCode  = null;

        if (!$success) {
            $decoded   = json_decode((string) $response->getContent(), true);
            $errorCode = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : null;
        }

        // ：method/uri/http_code 照 v10 `AdminAudit.php` 记方法、完整 URL（截 2048）与状态码；查询串里的密钥参数打码。
        Db::name('admin_audit')->insert([
            'admin_id'        => (int) $admin->id,
            'admin_username'  => (string) $admin->name,
            'action'          => $pluginUpload ? 'plugin_market.upload' : $request->controller() . '/' . $request->action(),
            'method'          => $method,
            'uri'             => mb_strcut(AuditFieldMasker::maskUri($request->url(true), $this->extraRedact()), 0, 2048),
            'http_code'       => $httpStatus >= 100 && $httpStatus <= 599 ? $httpStatus : null,
            'target_mid'      => $target['mid'],
            'target_rid'      => $target['rid'],
            'target_resource' => $target['resource'],
            'target_id'       => $target['id'],
            'request_summary' => $this->storedSummary($pluginUpload ? $request->pluginUploadAudit : AuditFieldMasker::mask($body, $this->extraRedact())),
            'success'         => $success ? 1 : 0,
            'error_code'      => $errorCode,
            'ip_truncated'    => IpTruncator::truncate(ClientIp::resolve($request)),
            'ua_category'     => DeviceCategoryClassifier::classify($userAgent),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    private static function isPluginUpload(Request $request): bool
    {
        return strtolower($request->controller()) === 'plugin' && strtolower($request->action()) === 'uploadunsigned';
    }

    /**
     * v10 `AdminAudit::buildDenyContainsList()` 的追加部分：按空白、逗号、竖线切分，转小写，单片段 ≤ 64 字节。
     * 公开给 v10 审计日志迁移复用同一份片段。
     *
     * @return array<int, string>
     */
    public function extraRedact(): array
    {
        $words = [];
        foreach (preg_split('/[\s,|]+/', (string) $this->configService->get('security')['admin_audit_extra_redact'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = strtolower(trim($word));
            if ($word !== '' && strlen($word) <= 64) {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * 写入 `request_summary`（JSON 列）的值：开了加密时是 `"MACENC1:…"` 这个 JSON 字符串。
     * v10 审计日志迁移（`migration\step\AdminAuditStep`，）也经这里写，加密口径与新写入一致。
     *
     * @param array<int|string, mixed>|null $summary
     */
    public function storedSummary(?array $summary): string
    {
        $json     = (string) json_encode($summary, JSON_UNESCAPED_UNICODE);
        $security = $this->configService->get('security');
        if (!(bool) $security['admin_audit_encrypt']) {
            return $json;
        }

        $secret = (string) $security['admin_audit_crypto_secret'];
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
            $this->configService->update('security', ['admin_audit_crypto_secret' => $secret]);
        }

        return (string) json_encode(AuditPayloadCrypto::encrypt($json, $secret), JSON_UNESCAPED_UNICODE);
    }

    /**
     * 目标资源寻址：请求里同时带 `mid`+`rid`（本仓库既有的"内容类型 id +
     * 该类型下的行 id"通用寻址方式，见
     * `app\admin\controller\Upload`/`AiSuggestion` 等既有用法）时优先使用；
     * 否则退化为控制器名 + 路由 `:id` 参数。两组字段互斥。
     *
     * @param array<int|string, mixed> $body
     *
     * @return array{mid: ?int, rid: ?int, resource: ?string, id: ?int}
     */
    private static function resolveTarget(Request $request, array $body): array
    {
        $merged = array_merge($request->get(), $body);

        if (array_key_exists('mid', $merged) && array_key_exists('rid', $merged) && $merged['mid'] !== '' && $merged['rid'] !== '') {
            return ['mid' => (int) $merged['mid'], 'rid' => (int) $merged['rid'], 'resource' => null, 'id' => null];
        }

        $routeId  = $request->param('id');
        $resource = $request->controller();

        return [
            'mid'      => null,
            'rid'      => null,
            'resource' => $resource === '' ? null : $resource,
            'id'       => $routeId  === null || $routeId === '' ? null : (int) $routeId,
        ];
    }
}
