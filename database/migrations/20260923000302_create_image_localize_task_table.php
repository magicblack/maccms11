<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 图片本地化异步任务表（阶段 18T「图片本地化与附件台账工具」计划 §1.2，
 * 对应 v10 `Images::sync`）：`POST /admin/images/localize` 登记一行、
 * 投递队列 `image.localize`（{@see \app\common\job\Image\LocalizeJob}）
 * 异步分批执行，`GET /admin/images/localize(/{id})` 只读查询——与
 * 18K-A/18K-B 同一种「登记 + 异步执行 + 只读查询」状态机写法，`status`
 * 语义同样是 0=queued/1=running/2=done/3=failed。
 *
 * 请求参数（`mid`/`field`/`scope`/`scope_date`/`mode`）原样落库，供
 * `GET /admin/images/localize` 列表回显本次任务的筛选条件；范围/模式的
 * 校验与白名单见 `app\common\service\image\ImageFieldScope`/
 * `AdminImageLocalizeValidate`，本迁移只建结构。
 *
 * 不加外键（同仓库既有任务表风格）。
 */
final class CreateImageLocalizeTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('image_localize_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '图片本地化异步任务（状态机）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块 -> app\\common\\enum\\AnnexMid，取值限 ImageFieldScope::LOCALIZE_TABLES 白名单'])
            ->addColumn('field', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => 'pic=封面字段 content=正文内嵌远程图片'])
            ->addColumn('scope', 'string', ['limit' => 10, 'null' => false, 'default' => 'all', 'comment' => 'all=全部 date=仅某一天更新的记录（见 scope_date）'])
            ->addColumn('scope_date', 'date', ['null' => true, 'default' => null, 'comment' => 'scope=date 时的目标日期'])
            ->addColumn('mode', 'string', ['limit' => 20, 'null' => false, 'default' => 'skip_failed', 'comment' => 'skip_failed=跳过已有失败记录的 retry_failed=只处理已有失败记录的 all=不过滤失败记录'])
            ->addColumn('total', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '候选记录总数'])
            ->addColumn('processed', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '已处理记录数，分块执行时每块提交后立即累加'])
            ->addColumn('succeeded', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '本地化成功的记录数'])
            ->addColumn('failed', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '本地化失败/写回被跳过的记录数'])
            ->addColumn('skipped_images', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'field=content 时，单条正文命中图片数超过上限（50）被跳过未处理的图片数量累计'])
            ->addColumn('requested_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起任务的管理员 ID -> admin.id（审计用途，软引用，不加外键）'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }
}
