<?php

declare(strict_types=1);

namespace app\common\service\security;

use RuntimeException;
use think\facade\Db;

/**
 * 应用级随机密钥：存 `app_secret` 表，按用途名取；第一次取时生成 32 字节随机值。
 *
 * 多节点并发第一次取：各自生成一个值，`INSERT IGNORE` 只有一行能进（`name` 是主键），之后统一读回表里那一行，
 * 所以所有节点拿到同一个密钥，不会出现「先发的密文用了另一把钥匙」。不进 `config`：后台配置页能改那里的密钥，
 * 改了就解不开已经存下的密文。同一请求内缓存，不重复查库。
 */
final class AppSecretService
{
    /** @var array<string, string> */
    private array $cache = [];

    public function get(string $name): string
    {
        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $value = $this->read($name);
        if ($value === null) {
            /** @var \think\db\PDOConnection $connection */
            $connection = Db::connect();
            $connection->execute(
                'INSERT IGNORE INTO `app_secret` (`name`, `value`, `created_at`) VALUES (:name, :value, :created_at)',
                ['name' => $name, 'value' => bin2hex(random_bytes(32)), 'created_at' => date('Y-m-d H:i:s')],
            );
            $value = $this->read($name);
        }
        if ($value === null || $value === '') {
            throw new RuntimeException('app_secret 写入后仍读不到：' . $name);
        }

        return $this->cache[$name] = $value;
    }

    private function read(string $name): ?string
    {
        /** @var string|null $value */
        $value = Db::name('app_secret')->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }
}
