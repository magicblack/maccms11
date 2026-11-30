<?php

declare(strict_types=1);

namespace app\common\model;

use think\Model;

/**
 * 后台管理员。
 *
 * @property int                $id
 * @property string             $name
 * @property string             $password
 * @property int                $status       0=禁用 1=正常
 * @property array<int, string> $auth         权限点数组，`*` 表示全部
 * @property string             $lang         后台界面语言，空串表示随站点默认
 * @property string             $login_ip
 * @property int                $login_count
 * @property string             $random       密码盐（历史字段，本阶段仅建号时写入）
 */
final class Admin extends Model
{
    /** @var string */
    protected $name = 'admin';

    /** @var array<int, string> */
    protected $json = ['auth'];

    /** @var bool */
    protected $jsonAssoc = true;

    /**
     * 显式声明字段类型，避免 think-orm 在没有 schema 时对每次属性读写都发起
     * `SHOW FULL COLUMNS` 查询（config/database.php 的 fields_cache=false 使得
     * 那种隐式查询完全不缓存）——既是性能问题，也让单纯构造模型对象、
     * 不落库的用法（如中间件里检查权限点）平白多出一次数据库依赖。
     *
     * @return array<string, mixed>
     */
    protected function getBaseOptions(): array
    {
        return [
            'pk'     => 'id',
            'schema' => [
                'id'            => 'int',
                'name'          => 'string',
                'password'      => 'string',
                'random'        => 'string',
                'status'        => 'int',
                'auth'          => 'json',
                'lang'          => 'string',
                'login_at'      => 'datetime',
                'login_ip'      => 'string',
                'login_count'   => 'int',
                'last_login_at' => 'datetime',
                'last_login_ip' => 'string',
                'created_at'    => 'datetime',
                'updated_at'    => 'datetime',
            ],
        ];
    }

    /**
     * 是否拥有指定权限点（`*` 表示全部）。
     */
    public function hasPermission(string $point): bool
    {
        $auth = $this->auth ?? [];

        return in_array('*', $auth, true) || in_array($point, $auth, true);
    }

    /** 超级管理员：权限点含 `*`（同 {@see hasPermission()} 的判定，`AdminBootstrapService` 建出的账号就是这种）。 */
    public function isSuperAdmin(): bool
    {
        return in_array('*', $this->auth ?? [], true);
    }
}
