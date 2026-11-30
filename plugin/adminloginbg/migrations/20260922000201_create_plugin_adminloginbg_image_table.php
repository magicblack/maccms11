<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `adminloginbg`（后台登录背景）插件的背景图集合表（阶段 18「插件体系」
 * 计划任务包 18B，迁移版本号段 `20260922000201`，已在计划「18B–18E
 * 派单前的范围裁定」里预先分配，不与其它任务包撞号）。
 *
 * 图片本体不落这张表——`annex_id` 引用阶段 13A `annex` 台账里的一行
 * （图片字节必须先经 `POST /admin/uploads`（`type=image`）落对象存储，
 * 见 `app\common\service\plugin\adminloginbg\AdminLoginBgImageService` 类文档），本表
 * 只登记「哪些已上传的图片被选为后台登录背景、各自的版权文案、排序、
 * 启用状态」。
 *
 * `sort`/`status` 与 `link` 表同一惯例（阶段 12C `LinkService`）：排序与
 * 启用/禁用都通过 `PUT` 局部字段更新完成，不单独开端点。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreatePluginAdminloginbgImageTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_adminloginbg_image', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'adminloginbg 插件：后台登录背景图集合'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('annex_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '引用 annex.id（图片必须先经 13A 上传落对象存储）'])
            ->addColumn('copyright', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '版权/来源文案'])
            ->addColumn('sort', 'integer', ['signed' => true, 'null' => false, 'default' => 0, 'comment' => '展示顺序，越小越靠前'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '0=禁用 1=启用'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['annex_id'], ['name' => 'uk_adminloginbg_image_annex_id', 'unique' => true])
            ->addIndex(['status', 'sort'], ['name' => 'idx_adminloginbg_image_status_sort'])
            ->create();
    }
}
