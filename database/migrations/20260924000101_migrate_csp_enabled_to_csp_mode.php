<?php

declare(strict_types=1);

use think\facade\Db;
use think\migration\Migrator;

/**
 * 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」：`config` 表
 * `scope=security` 下的 `csp_enabled`（布尔）搬迁为 `csp_mode`（三态枚举
 * `off`/`enforce`/`report_only`），见 `app\common\service\ConfigService`
 * `'security' =>` 定义处「19A 字段变更」一节。
 *
 * 纯数据迁移（不改表结构），因此用显式 `up()`/`down()` 而不是 `change()`
 * ——phinx 无法从一次值改写自动推导出对称的反向值改写。
 *
 * 幂等：`up()` 只在存在旧键 `csp_enabled` 行时才动作，翻译完立即删除旧行，
 * 重复执行时旧行已不存在，直接跳过；`down()` 同理镜像判断 `csp_mode` 行。
 * 新装环境（两个键都不存在，站长从未保存过 `security` 组，读取时用代码
 * 默认值）`up()`/`down()` 均直接返回，不产生任何行。
 *
 * `down()` 的 `report_only` 没有 v10 对应值，按"仍然算作已开启"折算成
 * `csp_enabled=true`（回滚后至少不会静默丢失"曾经打开过 CSP"这个事实，
 * 代价是丢失"当时是强制还是仅报告"这个更细的区分，可接受——down 本来就
 * 是应急路径，不追求完全等价）。
 */
final class MigrateCspEnabledToCspMode extends Migrator
{
    public function up(): void
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('config')->where('scope', 'security')->where('name', 'csp_enabled')->find();
        if ($row === null) {
            return;
        }

        $enabled = (bool) json_decode((string) $row['value'], true);

        // duplicate() 只在 think\db\Query 上声明（think\db\BaseQuery 没有），
        // 同 ConfigService::update() 既有写法：显式标注具体类型，phpstan
        // 才能顺着 mixin 看到这个方法。
        /** @var \think\db\Query $insertQuery */
        $insertQuery = Db::name('config');
        $insertQuery->duplicate(['value', 'updated_at'])->insert([
            'scope'      => 'security',
            'name'       => 'csp_mode',
            'value'      => json_encode($enabled ? 'enforce' : 'off', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        Db::name('config')->where('scope', 'security')->where('name', 'csp_enabled')->delete();
    }

    public function down(): void
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('config')->where('scope', 'security')->where('name', 'csp_mode')->find();
        if ($row === null) {
            return;
        }

        $mode = (string) json_decode((string) $row['value'], true);

        /** @var \think\db\Query $insertQuery */
        $insertQuery = Db::name('config');
        $insertQuery->duplicate(['value', 'updated_at'])->insert([
            'scope'      => 'security',
            'name'       => 'csp_enabled',
            'value'      => json_encode($mode !== 'off', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        Db::name('config')->where('scope', 'security')->where('name', 'csp_mode')->delete();
    }
}
