<?php

declare(strict_types=1);

namespace app\common\model\concern;

use think\facade\Db;

/**
 * 集中的"插入并拿到可靠自增 id"入口（9A 独立审核 P1：`Model::save()` 插入后
 * 取不到自增主键 id）。
 *
 * 根因见 `docs/contracts/conventions.md`「插入后如何拿到可靠的自增 id」一节：
 * FrankenPHP classic 模式下每个请求全新 bootstrap，`config/database.php` 的
 * `fields_cache => false` 使得进程内 schema 缓存永远是冷的；`Model::save()`
 * insert 成功后紧接着调用的 `getAutoInc()`／`getLastInsID()` 如果命中该表字段
 * 信息尚未缓存，会现场发一次 `SHOW FULL COLUMNS` 查询，这条查询变成该连接上
 * "最近一条"查询，而 `PDO::lastInsertId()` 只反映最近一条查询而非最近一条
 * INSERT，于是取回空值，模型的自增 id 属性回填失败。
 *
 * `Db::name(...)->insertGetId()`（见 `PDOConnection::insert()`）的插入路径是
 * 先取 `lastInsertId()` 再调 `getAutoInc()`，顺序与 `Model::save()` 相反，
 * 天然不受这个坑影响，不需要任何预热缓存的 hack（`app\common\model\Type::
 * createRow()` 与 `UserAuthService::register()` 已验证过这条路径可靠）。
 *
 * 用法：`static::insertAndFind($table, $attributes)`——`$attributes` 必须是
 * 调用方已经组装好的"落库列名 => 值"原始数组（时间戳、JSON 编码等由调用方
 * 自己处理，本方法不做任何隐式转换），不经过模型的 setter / JSON 类型转换。
 */
trait InsertsWithId
{
    /**
     * @param array<string, mixed> $attributes 落库列名 => 值
     */
    public static function insertAndFind(string $table, array $attributes): static
    {
        $id = (int) Db::name($table)->insertGetId($attributes);

        $model = static::find($id);
        if ($model === null) {
            // 理论上到不了：insertGetId() 成功返回的 id 紧接着 find() 应该总能
            // 读到；真出现说明连接/事务状态有更深的问题，不静默吞掉。
            throw new \RuntimeException(static::class . ' row missing immediately after insert: id=' . $id);
        }

        return $model;
    }
}
