<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\service\collect\CollectIngestService;
use app\common\service\collect\PlayListCodec;
use app\common\service\ReceiveTypeMapper;
use think\facade\Db;

/**
 * 把抽取结果（`cj_content.data`：`title`/`type`/`content`/`custom.*`）按
 * 节点 `program_config.map`/`convert` 映射成
 * `CollectIngestService::ingestItem()` 期望的条目形状，并把 `type` 解析成
 * 本站 `type_id`（阶段 8「采集与数据交换」计划 8D）。除 15 个基础键外，映射到的、属于节点
 * 所属模块（`CollectIngestService::ITEM_FIELDS`）的其余字段也放进条目。
 *
 * `type` 解析（v10 `content_into()` 的 `mac_interface_type()` 名称查表
 * 复用 `ReceiveTypeMapper` 的接收配置映射表）：映射后的值若
 * 是纯数字，当作本站 `type_id` 直接使用（必须存在且 `mid` 与节点一致）；
 * 否则按外部名查映射表，再定位同一 `mid` 的本站分类。两者都找不到时
 * `unresolved=true`，调用方（`PublishJob`）据此跳过入库、保留
 * `cj_content.status=2` 以便修好规则/新建分类后重新发布。
 *
 * `play_from`/`play_url`（阶段 8F）：`play_from` 按普通字段映射（来源
 * 字段抽取结果本身就是逗号分隔的播放源标识串）。`play_url` 的
 * `map` 值可以是单个来源字段名（一组播放源，值直接使用）或来源字段名
 * 列表（多组播放源，按顺序取各字段抽取结果——每个都应是
 * `name$url#name$url#...` 形态的单组剧集串——用
 * `PlayListCodec::joinGroups()` 拼成 `$$$` 分隔串，与 `play_from` 的
 * 逗号顺序一一对应）。来源字段不存在时该组解析为空字符串，交由
 * `CollectIngestService::buildPlaySources()` 按其既有逻辑丢弃（未映射
 * 不是错误，只是这条内容没有该组播放源）。
 */
final class CjPublishMapper
{
    /** 转换函数白名单实现，键与 `CjNodeService::ALLOWED_CONVERTS` 一致。 */
    private const CONVERTERS = ['trim', 'strip_tags', 'html_entity_decode', 'date'];

    public function __construct(private readonly ReceiveTypeMapper $receiveTypeMapper)
    {
    }

    /**
     * @param array<string, mixed> $node    `cj_node` 原始行（`mid`、`program_config` json 字符串）
     * @param array<string, mixed> $data    `cj_content.data` 解码结果
     *
     * @return array{item: array<string, string>, local_type_id: ?int, unresolved: bool, reason: ?string}
     */
    public function map(array $node, array $data): array
    {
        $config  = (array) json_decode((string) $node['program_config'], true);
        $map     = (array) ($config['map'] ?? []);
        $convert = (array) ($config['convert'] ?? []);

        $sources = $this->flattenSources($data);

        $mapped = [];
        foreach ($map as $target => $sourceKey) {
            $converterNames = [];
            foreach ((array) ($convert[$target] ?? []) as $converterName) {
                if (is_string($converterName)) {
                    $converterNames[] = $converterName;
                }
            }

            if ($target === 'play_url' && is_array($sourceKey)) {
                $groups = [];
                foreach ($sourceKey as $key) {
                    $raw      = (string) ($sources[(string) $key] ?? '');
                    $groups[] = $this->applyConverters($raw, $converterNames);
                }
                $mapped[$target] = PlayListCodec::joinGroups($groups);

                continue;
            }

            $raw             = (string) ($sources[(string) $sourceKey] ?? '');
            $mapped[$target] = $this->applyConverters($raw, $converterNames);
        }

        $item = [
            'remote_id'        => '',
            'remote_type_id'   => '0',
            'remote_type_name' => (string) ($mapped['type'] ?? ''),
            'name'             => (string) ($mapped['name'] ?? ''),
            'en'               => (string) ($mapped['en'] ?? ''),
            'pic'              => (string) ($mapped['pic'] ?? ''),
            'year'             => (string) ($mapped['year'] ?? ''),
            'area'             => (string) ($mapped['area'] ?? ''),
            'lang'             => (string) ($mapped['lang'] ?? ''),
            'remarks'          => (string) ($mapped['remarks'] ?? ''),
            'actor'            => (string) ($mapped['actor'] ?? ''),
            'director'         => (string) ($mapped['director'] ?? ''),
            'content'          => (string) ($mapped['content'] ?? ''),
            'play_from'        => (string) ($mapped['play_from'] ?? ''),
            'play_url'         => (string) ($mapped['play_url'] ?? ''),
        ];
        // ：其余映射到的、属于节点所属模块的入库字段（照 v10 `content_into()` 以列名组 `vod_data/art_data`）。
        foreach (CollectIngestService::ITEM_FIELDS[self::moduleOf((int) $node['mid'])] as $field) {
            if (!array_key_exists($field, $item) && array_key_exists($field, $mapped)) {
                $item[$field] = (string) $mapped[$field];
            }
        }

        if (trim($item['name']) === '') {
            return ['item' => $item, 'local_type_id' => null, 'unresolved' => true, 'reason' => '未能抽取到名称（program_config.map 未映射 name 或来源字段为空）'];
        }

        $mid    = (int) $node['mid'];
        $typeId = $this->resolveTypeId($mid, (string) ($mapped['type'] ?? ''));
        if ($typeId === null) {
            return ['item' => $item, 'local_type_id' => null, 'unresolved' => true, 'reason' => '分类无法解析为本站 type_id（' . ($mapped['type'] ?? '') . '）'];
        }

        return ['item' => $item, 'local_type_id' => $typeId, 'unresolved' => false, 'reason' => null];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function flattenSources(array $data): array
    {
        $sources = [
            'title'   => (string) ($data['title'] ?? ''),
            'type'    => (string) ($data['type'] ?? ''),
            'content' => (string) ($data['content'] ?? ''),
        ];

        foreach ((array) ($data['custom'] ?? []) as $key => $value) {
            $sources[(string) $key] = (string) $value;
        }

        return $sources;
    }

    /**
     * @param list<string> $converters
     */
    private function applyConverters(string $value, array $converters): string
    {
        foreach ($converters as $name) {
            if (!in_array($name, self::CONVERTERS, true)) {
                continue;
            }
            $value = match ($name) {
                'trim'               => trim($value),
                'strip_tags'         => strip_tags($value),
                'html_entity_decode' => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'date'               => $this->normalizeDate($value),
            };
        }

        return $value;
    }

    private function normalizeDate(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $timestamp = strtotime($trimmed);

        return $timestamp === false ? $trimmed : date('Y-m-d H:i:s', $timestamp);
    }

    private function resolveTypeId(int $mid, string $rawType): ?int
    {
        $trimmed = trim($rawType);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            $type = Db::name('type')->where('id', (int) $trimmed)->find();

            return ($type !== null && (int) $type['mid'] === $mid) ? (int) $type['id'] : null;
        }

        return $this->receiveTypeMapper->resolve(self::moduleOf($mid), $trimmed);
    }

    /** 节点 `mid` → 入库模块（v10 `content_into()`：`mid=2` 走 art，其余 vod；v11 另有漫画）。 */
    private static function moduleOf(int $mid): string
    {
        return match ($mid) {
            2       => 'art',
            12      => 'manga',
            default => 'vod',
        };
    }
}
