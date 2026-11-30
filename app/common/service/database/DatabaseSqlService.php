<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\service\social\SocialRateLimiter;
use think\db\exception\DbException;
use think\facade\Db;

/**
 * 后台「执行 SQL 语句」（，对齐总表 D-3，作者裁定 14；v10 `application/admin/controller/Database.php:287-320` `sql()`）。
 *
 * 作者裁定：照 v10 提供，**限超级管理员，执行前二次输入密码确认，全文写审计日志**。超级管理员判定在控制器
 * （`hasPermission('*')`，不新增权限点，避免子管理员被授予），本类负责其余全部流程：
 *
 * 1. 二次密码：按管理员 id 固定窗口限流（15 分钟 5 次，与 `AdminAuthService::changePassword()` 同口径、独立计数键，
 *    超限 429），`password_verify()` 失败抛 `db_sql_password_incorrect`。限流计数走 {@see SocialRateLimiter::assert()}，
 *    Valkey 不可用时 fail-closed（视为超限，不放行）。**每次请求都计数**（含成功的），所以一个管理员 15 分钟内最多提交 5 次。
 * 2. 语句为空 / 命中危险关键字黑名单 → 422，并记一行 `rejected`。
 * 3. **先写审计再执行**：执行前先插入 `db_sql_log`（`pending`，`statement` 为请求原文逐字节，不脱敏不截断），
 *    进程在执行中崩溃也留有证据；日志插入失败则整个请求失败、语句不执行。
 * 4. 照 v10：规范化后以 `select` 开头的语句**不执行**（只提示成功，`executed=false`）；其余用 `Db::execute()` 执行，
 *    DDL、DML 都可，不开事务、不强制单语句、不返回结果集。
 * 5. 执行报错 → 日志记 `failed` 与 MySQL 错误摘要（≤ 300 字符），422 `db_sql_execution_failed`。
 *
 * **关键字黑名单只是尽力而为**：v10 用 `stripos` 对原文做子串匹配，`into  outfile`（两个空格）、`into/**\/outfile`
 * 这类写法可以绕过。本类在匹配前先做规范化（安全收紧，类别 2），见 {@see self::containsForbiddenKeyword()}。
 * 但真正的防线是数据库账号权限——应用账号不应有 `FILE` 权限、MySQL 应设置 `secure_file_priv`，见
 * `docs/contracts/admin-database.md`。
 *
 * 被限流（429）的请求不写 `db_sql_log`：限流之后继续写会让暴力尝试者无限制地往本表灌最长 256 KiB 的行；
 * 这类请求仍会在 `admin_audit` 留一行通用审计（不含 SQL 与密码）。超过 256 KiB 的语句在控制器入口直接 422，同样不落本表。
 */
final class DatabaseSqlService
{
    /** 语句长度上限（字节）。超过直接 422，不落库。 */
    public const MAX_STATEMENT_BYTES = 262144;

    /** 二次密码限流：独立计数域，窗口与上限同 `AdminAuthService::changePassword()`。 */
    private const PASSWORD_RATE_DOMAIN = 'admin_db_sql_password';
    private const PASSWORD_RATE_MAX    = 5;
    private const PASSWORD_RATE_WINDOW = 900;

    private const ERROR_MESSAGE_MAX = 300;

    /**
     * 危险关键字（v10 `Database.php` 的四个）：`into dumpfile`、`into outfile`、`char(`、`load_file`。
     * `\s+` / `\s*` 让两词之间的任意空白（含换行、制表）也命中。
     */
    private const FORBIDDEN_PATTERNS = ['/into\s+dumpfile/', '/into\s+outfile/', '/char\s*\(/', '/load_file/'];

    public function __construct(private readonly SocialRateLimiter $limiter)
    {
    }

    /**
     * @return array{executed: bool, affected_rows: int|null, log_id: int}
     *
     * @throws ApiException too_many_requests / db_sql_password_incorrect / validation_failed / db_sql_forbidden_keyword / db_sql_execution_failed
     */
    public function execute(Admin $admin, string $password, string $sql, string $ipTruncated): array
    {
        $this->limiter->assert(self::PASSWORD_RATE_DOMAIN, (string) $admin->id, self::PASSWORD_RATE_MAX, self::PASSWORD_RATE_WINDOW);

        // ：口令可能仍是 v10 旧形态，与登录同一个校验器。
        if (!LegacyPasswordVerifier::verify($password, (string) $admin->password)) {
            throw $this->reject($admin, $sql, $ipTruncated, ErrorCode::DbSqlPasswordIncorrect);
        }

        if (trim($sql) === '') {
            throw $this->reject($admin, $sql, $ipTruncated, ErrorCode::ValidationFailed);
        }

        if (self::containsForbiddenKeyword($sql)) {
            throw $this->reject($admin, $sql, $ipTruncated, ErrorCode::DbSqlForbiddenKeyword);
        }

        $logId = (int) Db::name('db_sql_log')->master(true)->insertGetId([
            'admin_id'       => (int) $admin->id,
            'admin_username' => (string) $admin->name,
            'statement'      => $sql,
            'status'         => 'pending',
            'ip_truncated'   => $ipTruncated,
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        if (self::isSelectLike($sql)) {
            $this->finish($logId, 'ok', null, null, null);

            return ['executed' => false, 'affected_rows' => null, 'log_id' => $logId];
        }

        try {
            /** @var \think\db\PDOConnection $master */
            $master   = Db::connect('mysql_master');
            $affected = (int) $master->execute(self::applyPrefix($sql, (string) $master->getConfig('prefix')));
        } catch (DbException|\PDOException $e) {
            $message = self::summarizeError($e->getMessage());
            $this->finish($logId, 'failed', null, ErrorCode::DbSqlExecutionFailed->value, $message);

            throw new ApiException(ErrorCode::DbSqlExecutionFailed, $message);
        }

        $this->finish($logId, 'ok', $affected, null, null);

        return ['executed' => true, 'affected_rows' => $affected, 'log_id' => $logId];
    }

    /**
     * 审计日志分页（按 id 倒序，含语句全文）。
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $total = (int) Db::name('db_sql_log')->master(true)->count();

        $rows = Db::name('db_sql_log')->master(true)->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'             => (int) $row['id'],
                'admin_id'       => (int) $row['admin_id'],
                'admin_username' => (string) $row['admin_username'],
                'statement'      => (string) $row['statement'],
                'status'         => (string) $row['status'],
                'affected_rows'  => $row['affected_rows'] === null ? null : (int) $row['affected_rows'],
                'error_code'     => $row['error_code']    === null ? null : (string) $row['error_code'],
                'error_message'  => $row['error_message'] === null ? null : (string) $row['error_message'],
                'created_at'     => (string) $row['created_at'],
                'finished_at'    => $row['finished_at'] === null ? null : (string) $row['finished_at'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * MySQL 错误摘要：截断到 300 字符（`db_sql_log.error_message` 是 varchar(300)，严格模式下超长会让「记录失败」本身抛错）。
     * 普通 MySQL 错误（语法错误等）本身不会超过 300 字符，所以这条截断只在少数长错误信息下起作用，由单测直接守住。
     */
    public static function summarizeError(string $message): string
    {
        return mb_substr($message, 0, self::ERROR_MESSAGE_MAX);
    }

    /**
     * `{pre}` 替换为表前缀（v10 `str_replace('{pre}', config('database.prefix'), $sql)`）。
     */
    public static function applyPrefix(string $sql, string $prefix): string
    {
        return str_replace('{pre}', $prefix, $sql);
    }

    /**
     * 是否命中危险关键字黑名单（规范化后匹配）。
     *
     * v10 对原文 `stripos` 子串匹配，以下写法能绕过：`into  outfile`（多个空格）、`into/**\/outfile`（块注释充当分隔符，
     * MySQL 视其为空白）、`into -- x\n outfile`（行注释）、`/*!50000 into outfile *\/`（版本条件注释，MySQL 会执行其中内容）、
     * `char (`。这里对三种文本变体都做匹配，命中任一即拒绝：
     * - 原文小写（至少与 v10 一样严格）；
     * - 去掉块注释（条件注释保留内容，注释换成空格）并折叠空白；
     * - 在上一步基础上再去掉 `-- ` / `#` 行注释。
     * 不直接只用最后一种，是因为行注释符号可能出现在字符串字面量里（`SET a='#', b=load_file(..)`），
     * 去掉它会把后面的 `load_file` 一并抹掉；保留行注释文本的那一种变体兜住这种写法。
     * 注释里恰好出现关键字会被误拒，这是安全方向上的代价，站长去掉注释重试即可。
     */
    public static function containsForbiddenKeyword(string $sql): bool
    {
        foreach (self::variants($sql) as $variant) {
            foreach (self::FORBIDDEN_PATTERNS as $pattern) {
                if (preg_match($pattern, $variant) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 照 v10：规范化（去注释、折叠空白、小写）后以 `select` 开头，或含 ` outfile` 的语句不执行。
     * （含 ` outfile` 的写法已被黑名单拦下，这里保留 v10 的判断是为了与 v10 的分支一致。）
     */
    public static function isSelectLike(string $sql): bool
    {
        $normalized = self::variants($sql)[2];

        return substr($normalized, 0, 6) === 'select' || str_contains($normalized, ' outfile');
    }

    /**
     * @return array{0: string, 1: string, 2: string} [原文小写, 去块注释, 再去行注释]
     */
    private static function variants(string $sql): array
    {
        $raw = strtolower($sql);

        // 版本条件注释 `/*!50000 ... */`：MySQL 会执行其中内容，先把它还原成普通文本。
        $unwrapped = preg_replace('~/\*!\d*(.*?)\*/~s', ' $1 ', $sql) ?? $sql;
        $noBlock   = preg_replace('~/\*.*?\*/~s', ' ', $unwrapped)    ?? $unwrapped;
        // MySQL 的 `--` 注释要求后面是空白或结尾；`#` 到行尾。
        $noLine = preg_replace('~(?:--(?=\s|$)|#)[^\n]*~', ' ', $noBlock) ?? $noBlock;

        return [
            $raw,
            self::collapse($noBlock),
            self::collapse($noLine),
        ];
    }

    private static function collapse(string $sql): string
    {
        return trim(preg_replace('/\s+/', ' ', strtolower($sql)) ?? $sql);
    }

    /**
     * 记一行 `rejected` 并返回要抛出的异常。
     */
    private function reject(Admin $admin, string $sql, string $ipTruncated, ErrorCode $code): ApiException
    {
        $now = date('Y-m-d H:i:s');

        Db::name('db_sql_log')->master(true)->insert([
            'admin_id'       => (int) $admin->id,
            'admin_username' => (string) $admin->name,
            'statement'      => $sql,
            'status'         => 'rejected',
            'error_code'     => $code->value,
            'ip_truncated'   => $ipTruncated,
            'created_at'     => $now,
            'finished_at'    => $now,
        ]);

        return new ApiException($code);
    }

    private function finish(int $logId, string $status, ?int $affectedRows, ?string $errorCode, ?string $errorMessage): void
    {
        Db::name('db_sql_log')->master(true)->where('id', $logId)->update([
            'status'        => $status,
            'affected_rows' => $affectedRows,
            'error_code'    => $errorCode,
            'error_message' => $errorMessage,
            'finished_at'   => date('Y-m-d H:i:s'),
        ]);
    }
}
