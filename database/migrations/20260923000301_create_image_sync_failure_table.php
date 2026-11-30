<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 图片同步（本地化）失败台账（阶段 18T「图片本地化与附件台账工具」计划
 * §1.1，解决「同步失败」筛选没数据的问题）。
 *
 * v11 既有的 `collect.image` 队列（{@see \app\common\job\Collect\ImageJob}）
 * 下载失败时只记日志、保留远程 URL，不写任何标记——v11 有意不在内容字段里
 * 写 v10 的 `#err` 标记（不污染内容字段，见计划文档「范围外」）。但这样
 * 后台「同步失败」筛选就永远没有数据来源，本表补上这个缺口：失败时
 * upsert 一行（`attempts+1`），成功时删除该行，`ImageJob` 与本包新增的
 * `image.localize` 任务共用同一个记录器
 * {@see \app\common\service\collect\ImageSyncFailureRecorder}。
 *
 * `唯一键 (mid, rid, field)`：同一条记录同一个字段只保留最新一次失败，
 * 不是失败历史流水——台账的作用是「当前哪些字段还处于失败态，供筛选/
 * 重试」，不是审计日志（审计已有 `admin_audit`/系统日志覆盖）。
 *
 * `reason` 只存归类词（`app\common\enum\ImageSyncFailureReason`），不存
 * 原始异常 message——同 `CollectCheckError` 的既定口径：远程地址常带
 * query 串，异常 message 里可能原样带出，写进一个会被列表/详情接口回显
 * 的列等于泄露信息。
 *
 * 不加外键（同仓库既有任务表风格，`mid`/`rid` 是软引用，取值空间跨多张
 * 内容表）。
 */
final class CreateImageSyncFailureTable extends Migrator
{
    public function change(): void
    {
        $this->table('image_sync_failure', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '图片同步失败台账（当前失败态，非历史流水）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块 -> app\\common\\enum\\AnnexMid（vod/art/topic/actor/role/website/manga 同一取值空间）'])
            ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容记录 ID（含义随 mid，对应模块主表的 id）'])
            ->addColumn('field', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '失败字段：pic=封面字段 content=正文内嵌图片'])
            ->addColumn('url', 'string', ['limit' => 1024, 'null' => false, 'default' => '', 'comment' => '失败时的远程地址（content 字段可能有多个候选，仅记最近一次失败的那个）'])
            ->addColumn('reason', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '失败归类词 -> app\\common\\enum\\ImageSyncFailureReason，不存原始异常文本'])
            ->addColumn('attempts', 'integer', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '累计失败次数（同一 mid+rid+field 重复失败时 +1）'])
            ->addColumn('failed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次失败时间'])
            ->addIndex(['mid', 'rid', 'field'], ['name' => 'uk_mid_rid_field', 'unique' => true])
            ->create();
    }
}
