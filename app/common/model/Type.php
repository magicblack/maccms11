<?php

declare(strict_types=1);

namespace app\common\model;

use app\common\model\concern\InsertsWithId;
use think\Model;

/**
 * 内容分类（v10 `mac_type` → v11 `type`，见分类切片计划）。
 *
 * 只管持久化，树形构建/计数/校验/删除限制在 app\common\service\TypeService。
 *
 * @property int                  $id
 * @property string               $name
 * @property string               $en
 * @property int                  $sort
 * @property int                  $mid
 * @property int                  $pid
 * @property int                  $status
 * @property string               $tpl
 * @property string               $tpl_list
 * @property string               $tpl_detail
 * @property string               $tpl_play
 * @property string               $tpl_down
 * @property string               $seo_key
 * @property string               $seo_des
 * @property string               $seo_title
 * @property array<int, int>      $union_ids
 * @property array<string, mixed> $extend
 * @property string               $logo
 * @property string               $pic
 * @property string               $jump_url
 */
final class Type extends Model
{
    use InsertsWithId;

    /** @var string */
    protected $name = 'type';

    /** @var string */
    protected $createTime = 'created_at';

    /** @var string */
    protected $updateTime = 'updated_at';

    /** @var array<int, string> */
    protected $json = ['union_ids', 'extend'];

    /** @var bool */
    protected $jsonAssoc = true;

    /**
     * 新建一行并返回带自增 id 的模型实例。
     *
     * 独立审核第一轮 P2.12：早期实现用 `Model::save()` + 提前 `getAutoInc()` 预热
     * 字段缓存的 hack 规避一个 ThinkORM 坑——`getBaseOptions()` 显式声明 `schema`
     * 后，`save()` insert 成功后紧接着调用的 `getAutoInc()` 如果命中该表字段信息
     * 尚未缓存，会现场发一次 `SHOW FULL COLUMNS` 查询，这条查询变成该连接上
     * "最近一条"查询，而 MySQL/PDO 的 `lastInsertId()` 只反映最近一条查询而非
     * 最近一条 INSERT，于是取回 0，`$model->id` 回填失败。审核要求换成更稳的写
     * 法：直接用 `Db::name('type')->insertGetId()`——它的插入路径（见
     * `PDOConnection::insert()`）是先取 `lastInsertId()` 再调 `getAutoInc()`，
     * 顺序与 `Model::save()` 相反，天然不受这个坑影响，不需要任何预热 hack。
     * JSON 字段（`union_ids`/`extend`）改成自己 `json_encode()`——绕过模型层，
     * 拿到 id 后再用 `find()` 读回一条干净的模型实例，走模型的 json 类型转换。
     *
     * 9A 独立审核 P1：上述"insertGetId + find()"的写法已提炼成通用的
     * `app\common\model\concern\InsertsWithId::insertAndFind()`，本方法改为
     * 委托给它，行为不变（见 `docs/contracts/conventions.md` 第 8 节）。
     *
     * @param array<string, mixed> $attributes
     */
    public static function createRow(array $attributes): self
    {
        $row = $attributes;
        foreach (['union_ids', 'extend'] as $jsonField) {
            if (array_key_exists($jsonField, $row)) {
                $row[$jsonField] = json_encode($row[$jsonField], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $now               = date('Y-m-d H:i:s');
        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        return self::insertAndFind('type', $row);
    }

    /**
     * 显式声明字段类型，理由同 app\common\model\Admin：避免隐式 `SHOW FULL COLUMNS`。
     *
     * @return array<string, mixed>
     */
    protected function getBaseOptions(): array
    {
        return [
            'pk'     => 'id',
            'schema' => [
                'id'         => 'int',
                'name'       => 'string',
                'en'         => 'string',
                'sort'       => 'int',
                'mid'        => 'int',
                'pid'        => 'int',
                'status'     => 'int',
                'tpl'        => 'string',
                'tpl_list'   => 'string',
                'tpl_detail' => 'string',
                'tpl_play'   => 'string',
                'tpl_down'   => 'string',
                'seo_key'    => 'string',
                'seo_des'    => 'string',
                'seo_title'  => 'string',
                'union_ids'  => 'json',
                'extend'     => 'json',
                'logo'       => 'string',
                'pic'        => 'string',
                'jump_url'   => 'string',
                'created_at' => 'datetime',
                'updated_at' => 'datetime',
            ],
        ];
    }
}
