<?php

declare(strict_types=1);

namespace app\common\service\audit;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\AuditPayloadCrypto;
use think\facade\Db;

/**
 * `GET /admin/audits`/`GET /admin/audits/{id}` 只读服务（阶段 17「监控与
 * 安全」计划任务包 17A，权限点 `audit.read`）。
 *
 * **本类不提供、也不会提供任何 update/delete 方法**（取舍 1：审计只追加，
 * 唯一的清理入口是 `AdminAuditPruneService::prune()`）。
 *
 * ：开了审计加密的行，`request_summary` 列存的是 `"MACENC1:…"`，读取时用当前密钥解密（同 v10 后台查看审计时解密）；
 * 解不开（换过密钥）时 `request_summary=null`、`request_summary_encrypted=true`。
 */
final class AdminAuditService
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('admin_audit');

        if (array_key_exists('admin_id', $filters)) {
            $builder->where('admin_id', (int) $filters['admin_id']);
        }
        if (array_key_exists('action', $filters) && (string) $filters['action'] !== '') {
            $builder->where('action', (string) $filters['action']);
        }
        if (array_key_exists('success', $filters)) {
            $builder->where('success', (int) $filters['success']);
        }
        if (array_key_exists('target_resource', $filters) && (string) $filters['target_resource'] !== '') {
            $builder->where('target_resource', (string) $filters['target_resource']);
        }
        // ：照 v10 `Adminaudit::index()`——`keyword` 同时匹配动作、账号、URI（`%`、`_` 与转义符本身按字面匹配），`method` 精确匹配。
        $keyword = array_key_exists('keyword', $filters) ? trim((string) $filters['keyword']) : '';
        if ($keyword !== '') {
            $builder->whereLike('action|admin_username|uri', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword) . '%');
        }
        if (array_key_exists('method', $filters) && trim((string) $filters['method']) !== '') {
            $builder->where('method', strtoupper(trim((string) $filters['method'])));
        }

        $hasFrom = array_key_exists('from', $filters) && (string) $filters['from'] !== '';
        $hasTo   = array_key_exists('to', $filters)   && (string) $filters['to']   !== '';

        if ($hasFrom) {
            $builder->where('created_at', '>=', (string) $filters['from']);
        }
        if ($hasTo) {
            $builder->where('created_at', '<=', (string) $filters['to']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->formatRow(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminShow(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('admin_audit')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->formatRow($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        [$summary, $undecryptable] = $this->summary($row['request_summary']);

        return [
            'id'                        => (int) $row['id'],
            'admin_id'                  => (int) $row['admin_id'],
            'admin_username'            => (string) $row['admin_username'],
            'action'                    => (string) $row['action'],
            'method'                    => $row['method'],
            'uri'                       => $row['uri'],
            'http_code'                 => $row['http_code']  !== null ? (int) $row['http_code'] : null,
            'target_mid'                => $row['target_mid'] !== null ? (int) $row['target_mid'] : null,
            'target_rid'                => $row['target_rid'] !== null ? (int) $row['target_rid'] : null,
            'target_resource'           => $row['target_resource'],
            'target_id'                 => $row['target_id'] !== null ? (int) $row['target_id'] : null,
            'request_summary'           => $summary,
            'request_summary_encrypted' => $undecryptable,
            'success'                   => (bool) $row['success'],
            'error_code'                => $row['error_code'],
            'ip_truncated'              => (string) $row['ip_truncated'],
            'ua_category'               => (string) $row['ua_category'],
            'created_at'                => $row['created_at'],
        ];
    }

    /**
     * @return array{0: mixed, 1: bool} [解码后的摘要, 是否为解不开的密文]
     */
    private function summary(mixed $stored): array
    {
        if ($stored === null) {
            return [null, false];
        }
        $decoded = json_decode((string) $stored, true);
        if (!is_string($decoded) || !AuditPayloadCrypto::isEncrypted($decoded)) {
            return [$decoded, false];
        }

        $plain = AuditPayloadCrypto::decrypt($decoded, (string) $this->configService->get('security')['admin_audit_crypto_secret']);

        return $plain === null ? [null, true] : [json_decode($plain, true), false];
    }
}
