<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 11「会员变现」计划任务包 11C「储值订单 + 支付方式 + 卡密」。
 *
 * 1. `card.password` 由明文口令改为哈希存储（同 10B 验证码口径：
 *    `hash('sha256', $password)`，64 位十六进制），原列宽 32 装不下，
 *    改为 `char(64)`（同 `migration_ledger.hash` 的既有写法）。
 * 2. 新增 `content_unlock`：内容权限购买记录（阶段 7A `VodPublicService`/
 *    `ArtPublicService`/`MangaPublicService` 的 `points`/`points_play`/
 *    `points_down`/`points_detail` 维度此前恒不解锁，本迁移配合
 *    `app\common\service\trade\ContentUnlockService` 落地真实解锁路径）。
 *    一旦购买永久生效（不是密码解锁那种 TTL 会话证据），故用持久表而非
 *    Valkey，唯一键 `(user_id, mid, dimension, target_id)` 防重复购买/
 *    防并发重复扣分。
 *
 * 用 `up()`/`down()` 而非 `change()`：`changeColumn` 不能被 phinx 自动
 * 逆向（`Cannot reverse a "ChangeColumn" command`），同
 * `20260916000001_add_comment_vote_mid.php` 的既定写法。
 */
final class AddCardPasswordHashAndContentUnlock extends Migrator
{
    public function up(): void
    {
        $this->table('card')
            ->changeColumn('password', 'char', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '卡密口令哈希 hash(sha256)，v11 改为哈希存储'])
            ->update();

        $this->table('content_unlock', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容权限购买记录（积分解锁）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID -> user.id'])
            ->addColumn('mid', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '内容模型 vod/art/manga'])
            ->addColumn('dimension', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '解锁维度 view/play/down'])
            ->addColumn('target_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID，随 mid 解释'])
            ->addColumn('points', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '实付积分快照'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '购买时间'])
            ->addIndex(['user_id', 'mid', 'dimension', 'target_id'], ['name' => 'uk_user_content', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('content_unlock')->drop()->save();

        $this->table('card')
            ->changeColumn('password', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '卡密口令'])
            ->update();
    }
}
