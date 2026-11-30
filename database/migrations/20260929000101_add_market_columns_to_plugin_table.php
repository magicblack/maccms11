<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `plugin` 表新增市场插件相关列（阶段 19「插件在线安装」计划任务包
 * PLG-1，设计文档第 3.8 节）。
 *
 * 现有 7 个内建插件（`app\common\plugin\PluginRegistry::PLUGINS`）随镜像
 * 发布、走编译期静态注册；本批次引入的市场插件代码不随镜像发布，运行
 * 时从对象存储懒拉取（见 `PluginPackageCache`/市场自动加载器）。`plugin`
 * 表本身已经是安装状态的强一致零缓存台账（`PluginManager`/
 * `HookDispatcher::activeListeners()` 都直接查本表，没有 Valkey 缓存），
 * 本迁移只是给它加六列，用来同时容纳「内建」与「市场」两种来源的插件，
 * 不引入新的缓存域。
 *
 * 新增列（逐字对应设计文档 3.8 节表格）：
 * - `source`：`enum('builtin','market')`，默认 `builtin`——现有行迁移时
 *   全部视为内建。
 * - `market_version`：仅 `source=market` 有值，对应对象存储 key 结构里
 *   的 `{version}`（`date('YmdHis')`）。
 * - `package_hash`：`sha256:` 前缀 + 64 位十六进制，仅市场插件。
 * - `entry_class`：来自 manifest 的入口类全限定名；内建插件走
 *   `PluginRegistry::PLUGINS` 编译期常量，此列留空。
 * - `signature_verified`：默认 `1`——内建插件视为等同「已随镜像发布、
 *   经代码评审」，市场插件按实际安装来源写入 0/1（PLG-2+ 范围）。
 * - `catalog_item_id`：来自目录安装时的 catalog `id`；本地上传/无此值
 *   时留空。
 *
 * **显式 `up()`/`down()`（不用 `change()`）**：本迁移除了加列，还要对
 * 现有行做一次幂等回填（虽然列默认值本身在 `ALTER TABLE ADD COLUMN`
 * 时也会应用到已有行，但按派单要求显式回填一遍作为纵深防御，同时便于
 * `down()` 精确对称地只删本迁移新增的六列）。
 *
 * **幂等**：`up()` 逐列用 `hasColumn()` 判断，已存在的列不再添加（含
 * 只加了一部分列的半成品状态）；`UPDATE` 只把 `source` 为 NULL 或空字符串的行回填
 * 成 `builtin`（正常情况下加列后不会出现这种行，这里是防御性写法），
 * 重复执行不产生副作用；`down()` 用 `hasColumn()` 逐列判断存在性再删，
 * 重复执行同样不报错。
 */
final class AddMarketColumnsToPluginTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('plugin');

        /** @var array<string, array{type: string, options: array<string, mixed>}> $columns */
        $columns = [
            'source' => ['type' => 'enum', 'options' => [
                'values'  => ['builtin', 'market'],
                'default' => 'builtin',
                'null'    => false,
                'comment' => '插件来源：builtin 随镜像发布，market 对象存储懒拉取',
            ]],
            'market_version' => ['type' => 'string', 'options' => [
                'limit'   => 20,
                'null'    => true,
                'default' => null,
                'comment' => '市场插件当前版本号（YmdHis），仅 source=market 有值',
            ]],
            'package_hash' => ['type' => 'string', 'options' => [
                'limit'   => 71,
                'null'    => true,
                'default' => null,
                'comment' => '包完整性哈希，sha256:+64位十六进制，仅市场插件',
            ]],
            'entry_class' => ['type' => 'string', 'options' => [
                'limit'   => 191,
                'null'    => true,
                'default' => null,
                'comment' => '市场插件入口类全限定名，来自 manifest；内建插件走编译期常量，此列为空',
            ]],
            'signature_verified' => ['type' => 'boolean', 'options' => [
                'default' => true,
                'null'    => false,
                'comment' => '是否已验证签名；内建插件默认视为已验证',
            ]],
            'catalog_item_id' => ['type' => 'string', 'options' => [
                'limit'   => 64,
                'null'    => true,
                'default' => null,
                'comment' => '目录安装来源的 catalog id；本地上传/无此值时留空',
            ]],
        ];

        // 每列先判存在再加：半途失败（例如加了几列后连接断开）之后重跑
        // 不会报 Duplicate column name。
        foreach ($columns as $name => $definition) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $definition['type'], $definition['options']);
            }
        }
        $table->update();

        // 幂等回填：正常情况下列默认值已经让现有行的 source=builtin，这里
        // 再显式回填一遍，防止个别历史行 source 为 NULL/空字符串。
        $this->execute("UPDATE `plugin` SET `source` = 'builtin' WHERE `source` IS NULL OR `source` = ''");
    }

    public function down(): void
    {
        $table   = $this->table('plugin');
        $columns = ['source', 'market_version', 'package_hash', 'entry_class', 'signature_verified', 'catalog_item_id'];
        foreach ($columns as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }
        $table->update();
    }
}
