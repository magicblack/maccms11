<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 多域名绑定表（阶段 14「SEO、静态化、多域名」计划任务包 14A「多域名绑定」，
 * v11 取舍 3：`Host` 头不可信）。
 *
 * `domain`：后台可维护的域名白名单，`app\common\service\DomainResolver`
 * 只信任本表的行，绝不直接采信请求 `Host` 头。
 *
 * `domain` 列存储**归一化后**的域名（小写、去末尾点、去端口、IDN 转
 * punycode ASCII），归一化规则见 `app\common\util\DomainNormalizer`；
 * 唯一索引 `uk_domain` 保证同一逻辑域名不会重复绑定（`EXAMPLE.COM`、
 * `example.com.`、`example.com:8080` 归一化后都落到同一行，插入第二条会
 * 撞唯一索引）。
 *
 * `bind_type`：绑定类型，`site`=站点整体（对应主域名，作为其它未匹配
 * 域名的兜底）、`type`=分类（-> `type.id`）、`topic`=专题（-> `topic.id`）、
 * `mobile`=移动端独立域名（同一套数据，`DomainResolver` 据此返回
 * `is_mobile=true`，不新增字段）。用字符串而非 tinyint——同 `seo_push_task
 * .endpoint`/`schedule_run.status` 既定风格，字符串枚举比数字枚举更可读，
 * 且不同 case 之间没有大小顺序语义可利用。
 *
 * `bind_id`：绑定目标 id。`site`/`mobile` 不指向具体分类/专题，恒为
 * `NULL`；`type`/`topic` 必须是正整数。**不建外键**（与全仓库既有风格
 * 一致，`grep -rl addForeignKey database/migrations` 为空）：绑定到不存在
 * 的 `type.id`/`topic.id` 由 `app\common\service\DomainService` 在写入前
 * 显式查存在性校验，返回 `domain_bind_target_not_found`（422），不依赖
 * 数据库约束报错。
 *
 * `status`：0=禁用 1=启用，`DomainResolver` 只把 `status=1` 的行纳入白名单
 * 缓存，禁用的域名一律回落主域。
 *
 * `sort`：排序值，越小越靠前（同 `topic.sort`/`live_category.sort` 既定
 * 语义）。
 *
 * up/down 幂等可逆：`change()` 由 phinx 自动生成对称的逆向 `drop()`。
 */
final class CreateDomainTable extends Migrator
{
    public function change(): void
    {
        $this->table('domain', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => '多域名绑定白名单（阶段 14A，v11 取舍 3）',
        ])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '绑定记录 ID'])
            ->addColumn('domain', 'string', ['limit' => 255, 'null' => false, 'comment' => '归一化后的域名（小写/去末尾点/去端口/IDN 转 ASCII），见 DomainNormalizer'])
            ->addColumn('bind_type', 'string', ['limit' => 10, 'null' => false, 'comment' => '绑定类型 site=站点(主域兜底) type=分类 topic=专题 mobile=移动端独立域名'])
            ->addColumn('bind_id', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '绑定目标 id -> type.id 或 topic.id；bind_type=site/mobile 时恒为 NULL，不建外键'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用，仅启用行进入 DomainResolver 白名单缓存'])
            ->addColumn('sort', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '排序值，越小越靠前'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['domain'], ['name' => 'uk_domain', 'unique' => true])
            ->addIndex(['status', 'sort'], ['name' => 'idx_status_sort'])
            ->addIndex(['bind_type', 'bind_id'], ['name' => 'idx_bind'])
            ->create();
    }
}
