<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 13「系统设置与外部整合」计划任务包 13D「社交登录」：会员第三方
 * 登录绑定表。`(provider, openid)` 唯一索引兜底「同一 provider 的同一
 * openid 不得绑定到两个账号」（服务层
 * `app\common\service\oauth\OAuthBindingService` 同样判定，唯一索引是
 * 并发下的最终防线，不是唯一防线）。
 *
 * 没有 `updated_at`——绑定关系一旦建立不可修改，只能删除重建，
 * `created_at` 即绑定时间，与「解绑保护」判定所需的信息完备（见
 * `ErrorCode::OauthLastBindingProtected`）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表），本迁移
 * 新建的表此前不存在，不需要额外的内容比对保护（同
 * `20260917000001_create_chat_mute_table.php` 的既定写法）。
 */
final class CreateUserOauthTable extends Migrator
{
    public function change(): void
    {
        $this->table('user_oauth', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '会员第三方登录绑定（阶段13D）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '绑定记录 ID'])
            ->addColumn('uid', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID -> user.id'])
            ->addColumn('provider', 'string', ['limit' => 20, 'null' => false, 'comment' => '第三方平台标识 -> OAuthProviderRegistry 登记的 key'])
            ->addColumn('openid', 'string', ['limit' => 128, 'null' => false, 'comment' => '第三方平台返回的用户唯一标识'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '绑定时间'])
            ->addIndex(['provider', 'openid'], ['name' => 'uk_provider_openid', 'unique' => true])
            ->addIndex(['uid'], ['name' => 'idx_uid'])
            ->create();
    }
}
