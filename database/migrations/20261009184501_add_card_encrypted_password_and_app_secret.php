<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：会员要能随时查看商城兑换到的卡密（v10 `card_pwd` 明文、兑换记录页可见）。
 *
 * - `card.encrypted_password`：口令的 AES-256-GCM 密文（`MACENC1:` 格式，见 `app\common\util\AuditPayloadCrypto`）。`password` 仍是
 *   sha256，核销照旧比对哈希；密文只用于把口令交给拿到这张卡的会员（商城 `card_mode=assign` 过户）。NULL = 没有可解密的口令
 *   （本列出现前生成的卡），商城分配时跳过。
 * - `app_secret`：应用级随机密钥（`app\common\service\security\AppSecretService`），`name` 主键保证多节点并发首次生成只留一份。
 *   不放 `config`：后台配置页能改 `config` 里的密钥，改了就解不开已存的密文。
 *
 * **幂等**：`up()` 先判断列/表是否存在；`down()` 同样判断后再删，重复执行不报错。
 */
final class AddCardEncryptedPasswordAndAppSecret extends Migrator
{
    public function up(): void
    {
        $card = $this->table('card');
        if (!$card->hasColumn('encrypted_password')) {
            $card->addColumn('encrypted_password', 'string', ['limit' => 255, 'null' => true, 'default' => null, 'after' => 'password', 'comment' => '口令密文（AES-256-GCM，密钥 app_secret.card），NULL=无可解密口令'])
                ->update();
        }

        if (!$this->hasTable('app_secret')) {
            $this->table('app_secret', ['id' => false, 'primary_key' => 'name', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '应用级随机密钥（首次使用时生成，不经后台配置）'])
                ->addColumn('name', 'string', ['limit' => 64, 'null' => false, 'comment' => '密钥用途名，如 card'])
                ->addColumn('value', 'string', ['limit' => 255, 'null' => false, 'comment' => '密钥（十六进制）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '生成时间'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('app_secret')) {
            $this->table('app_secret')->drop()->save();
        }

        $card = $this->table('card');
        if ($card->hasColumn('encrypted_password')) {
            $card->removeColumn('encrypted_password')->update();
        }
    }
}
