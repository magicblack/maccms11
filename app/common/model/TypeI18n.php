<?php

declare(strict_types=1);

namespace app\common\model;

use think\facade\Db;
use think\Model;

/**
 * 分类译文（复合主键 `(type_id, lang)`，v10 `mac_content_lang` 中
 * `content_type=type` 的 JSON 展开）。
 *
 * ThinkORM 对复合主键的 `save()`/`update()` 支持不完整，写入一律走
 * `think\facade\Db` 显式按 `(type_id, lang)` 定位，不依赖模型的隐式主键推断；
 * 读取用普通 `where()` 查询即可，同样不涉及隐式主键。
 *
 * @property int    $type_id
 * @property string $lang
 * @property string $name
 * @property string $seo_key
 * @property string $seo_des
 * @property string $seo_title
 * @property int    $status  0=机翻未校对 1=人工已校对
 * @property string $source  manual|mt
 */
final class TypeI18n extends Model
{
    /** @var string */
    protected $name = 'type_i18n';

    /** @var string|false */
    protected $createTime = false;

    /** @var string */
    protected $updateTime = 'updated_at';

    /** @var array<int, string> */
    protected $json = ['extend'];

    /** @var bool */
    protected $jsonAssoc = true;

    /**
     * @return array<string, mixed>
     */
    protected function getBaseOptions(): array
    {
        return [
            'schema' => [
                'type_id'    => 'int',
                'lang'       => 'string',
                'name'       => 'string',
                'seo_key'    => 'string',
                'seo_des'    => 'string',
                'seo_title'  => 'string',
                'extend'     => 'json',
                'status'     => 'int',
                'source'     => 'string',
                'updated_at' => 'datetime',
            ],
        ];
    }

    /**
     * 某分类全部已存在译文，按语言码索引。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function forType(int $typeId): array
    {
        $rows = self::where('type_id', $typeId)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['lang']] = $row;
        }

        return $result;
    }

    /**
     * 批量取一批分类在指定语言下的译文，按 type_id 索引（前台树形/列表用，
     * 避免逐行查询）。
     *
     * @param array<int, int> $typeIds
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forTypesInLang(array $typeIds, string $lang): array
    {
        if ($typeIds === []) {
            return [];
        }

        $rows = self::whereIn('type_id', $typeIds)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['type_id']] = $row;
        }

        return $result;
    }

    /**
     * 写入/覆盖一条译文，固定 `source=manual`、`status=1`
     * （后台人工编辑，区别于阶段 16 机翻任务写入的 `source=mt`）。
     *
     * 独立审核第一轮 P3.16：原来「先 SELECT 判断存在与否，再决定 UPDATE 还是
     * INSERT」不是原子操作，两个并发请求都可能在 SELECT 时判断为「不存在」，
     * 都各自尝试 INSERT，后一个会因为 `(type_id, lang)` 复合主键冲突直接报错。
     * 改成单条 `INSERT ... ON DUPLICATE KEY UPDATE`（think-orm 的
     * `duplicate()`），一条 SQL 内原子完成插入或覆盖，不给并发窗口。
     *
     * @param array{name?: string, seo_key?: string, seo_des?: string, seo_title?: string, extend?: array<string, string|array<int, string>>|null} $fields
     */
    public static function upsert(int $typeId, string $lang, array $fields): void
    {
        if (array_key_exists('extend', $fields) && $fields['extend'] !== null) {
            $fields['extend'] = json_encode($fields['extend'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $updateFields = array_merge($fields, [
            'source'     => 'manual',
            'status'     => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $data = $updateFields + ['type_id' => $typeId, 'lang' => $lang];

        // Db::name() 的声明返回类型是 think\db\BaseQuery（无 duplicate()），实际
        // 运行时是 think\db\Query；用 @var 显式标注给 PHPStan，不改变运行时行为。
        /** @var \think\db\Query $query */
        $query = Db::name('type_i18n');
        $query->duplicate(array_keys($updateFields))->insert($data);
    }

    /**
     * @param array<int, int> $typeIds
     */
    public static function deleteForTypes(array $typeIds): void
    {
        if ($typeIds === []) {
            return;
        }

        self::whereIn('type_id', $typeIds)->delete();
    }
}
