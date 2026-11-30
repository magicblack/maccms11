<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\model\Admin;
use app\common\util\PasswordPolicy;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 命令行建管理员账号（阶段 18O「首个管理员与后台界面入口」计划）。
 *
 * 服务器上 `admin` 表 0 行时，后台唯一能建号的入口
 * `AdminManageService::create()` 要求调用方已经带着有效 token（先登录），
 * 而 v11 没有安装向导——先有鸡还是先有蛋。本类是唯一绕过这个死锁的入口
 * （`php think admin:create <name> [--generate]`，见
 * `app\common\command\AdminCreate`），**只能在 CLI 侧调用，不暴露任何
 * HTTP 路由**。
 *
 * 建出的账号固定是**超级管理员**：`status=1` 且 `auth` 含 `'*'`——判定
 * 口径与 `AdminManageService`（`lockEnabledSuperAdminRows()` 的
 * `JSON_CONTAINS(auth, '"*"')` + `status=1`）、旧版
 * `app\common\command\AdminCreate`（阶段 7B `admin:create`）完全一致，
 * 不是新发明一套判定。
 *
 * **口令不接受命令行参数**（2026-09-23 返工：验收阶段发现派单要求的
 * `--password` 选项与阶段 7B 的既有安全假设冲突，已撤回）：命令行参数会
 * 进入进程列表（`ps aux`）与 shell 历史，服务器上是实打实的泄露面。本类
 * 的 `$password` 形参只接受调用方（`AdminCreate` 命令）已经从 TTY 交互
 * 提示或 STDIN 读到的明文，或者 `null`（命令行 `--generate` 触发，走
 * {@see self::generatePassword()} 自动生成）——本类不关心口令具体怎么
 * 采集来的，只负责"拿到明文之后怎么处理"。
 *
 * 口令处理复用既有逻辑，不另起一套：
 * - 哈希 `password_hash($password, PASSWORD_DEFAULT)`，与
 *   `AdminAuthService::login()`（`password_verify()`）、
 *   `AdminManageService::create()`/`updatePassword()` 同一套。
 * - 强度校验复用 `PasswordPolicy::validate()`（长度 8-72、至少一个字母
 *   一个数字），与后台 `POST /admin/admins`/`PUT .../password` 同一把尺子
 *   ——交互式输入的明文口令也不例外。
 * - `random` 列写 `bin2hex(random_bytes(16))`，与
 *   `AdminManageService::create()`/`UserAuthService::register()`/
 *   `OAuthLoginService` 三处既有建号路径同一口径（历史字段，登录校验不
 *   读它，见 `app\common\model\Admin` 类文档）。
 *
 * `$password === null`（对应命令行 `--generate`）时自动生成一个
 * {@see self::GENERATED_PASSWORD_LENGTH} 位随机强口令（字母+数字，天然
 * 满足 `PasswordPolicy`）。**生成的明文口令只通过返回值交给调用方，在
 * 命令行输出里显示这一次**：本类不落任何日志、不写文件；
 * `recordAudit()` 写入 `admin_audit.request_summary` 时只含用户名，
 * 不含明文口令或哈希。
 *
 * 审计：`admin_audit.admin_id` 是 NOT NULL 整数列（见
 * `20260921000101_create_admin_audit_table.php`），而本命令走 CLI，没有
 * 真实登录的操作者、也没有 HTTP 请求上下文可供
 * `app\common\service\audit\AdminAuditRecorder::recordFromRequest()`
 * 复用。既有先例是
 * `app\common\service\audit\AdminAuditPruneService::prune()`
 * （`audit:prune` 命令）：固定写 `admin_id=0`、`admin_username='system'`
 * 标识"系统操作"，本类原样沿用同一口径，不新发明写法。
 */
final class AdminBootstrapService
{
    private const GENERATED_PASSWORD_LENGTH   = 24;
    private const GENERATED_PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /**
     * @return array{id: int, password: string, generated: bool}
     *
     * @throws InvalidArgumentException 账号为空 / 账号已存在
     * @throws \app\common\exception\ApiException password_too_weak（口令强度不足，含交互式输入的明文口令）
     */
    public function createSuperAdmin(string $name, ?string $password): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('账号不能为空');
        }

        // 唯一性判定必须在写入前现查——建号无并发场景（CLI 单进程手工执行），
        // 不需要像 AdminManageService 那样加锁防 TOCTOU。
        if (Admin::where('name', $name)->find() !== null) {
            throw new InvalidArgumentException('账号已存在：' . $name . '（不覆盖，请改用其它账号名或先删除旧账号）');
        }

        $generated     = $password === null;
        $plainPassword = $generated ? self::generatePassword() : $password;

        if ($plainPassword === '') {
            throw new InvalidArgumentException('口令不能为空');
        }

        PasswordPolicy::validate($plainPassword);

        // 用 Db::insertGetId() 而不是 `new Admin()->save()`：已实测确认
        // `Admin` 模型（`getBaseOptions()` 显式声明 `schema` 那份，避免
        // 隐式 `SHOW FULL COLUMNS`，见该类文档）保存新记录后 `$model->id`
        // 不会被回填成真实自增值（读到的是 null），行确实插入成功、只是
        // 内存里的对象拿不到刚生成的主键——与 `AdminManageService::create()`
        // 同一写法（原生 `Db` 插入），避免复用同一个坑。
        $now = date('Y-m-d H:i:s');
        $id  = Db::name('admin')->insertGetId([
            'name'       => $name,
            'password'   => password_hash($plainPassword, PASSWORD_DEFAULT),
            'random'     => bin2hex(random_bytes(16)),
            'status'     => 1,
            'auth'       => json_encode(['*'], JSON_UNESCAPED_UNICODE),
            'lang'       => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->recordAudit((int) $id, $name);

        return ['id' => (int) $id, 'password' => $plainPassword, 'generated' => $generated];
    }

    private function recordAudit(int $adminId, string $name): void
    {
        Db::name('admin_audit')->insert([
            'admin_id'        => 0,
            'admin_username'  => 'system',
            'action'          => 'admin:create',
            'target_mid'      => null,
            'target_rid'      => null,
            'target_resource' => 'admin',
            'target_id'       => $adminId,
            'request_summary' => json_encode(['name' => $name], JSON_UNESCAPED_UNICODE),
            'success'         => 1,
            'error_code'      => null,
            'ip_truncated'    => '',
            'ua_category'     => 'unknown',
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 字母表同时含大小写字母与数字（去掉易混淆的 `I`/`O`/`l`/`0`/`1`），
     * 24 位输出天然满足 `PasswordPolicy`（长度 8-72、至少一个字母一个
     * 数字）；`do/while` 只是防御性兜底，不是实际会走到的分支。
     */
    private static function generatePassword(): string
    {
        $alphabet = self::GENERATED_PASSWORD_ALPHABET;
        $max      = strlen($alphabet) - 1;

        do {
            $password = '';
            for ($i = 0; $i < self::GENERATED_PASSWORD_LENGTH; $i++) {
                $password .= $alphabet[random_int(0, $max)];
            }
        } while (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1);

        return $password;
    }
}
