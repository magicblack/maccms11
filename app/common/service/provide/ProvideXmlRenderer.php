<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\service\collect\PlayListCodec;
use XMLWriter;

/**
 * 对外供应 `at=xml` 输出（阶段 8「采集与数据交换」计划任务包 8C）：用
 * `XMLWriter` 生成、由它负责转义（元素文本走 `writeCdata()`/`text()`，
 * 属性走 `writeAttribute()`，均不手工拼接字符串），结构对齐 v10
 * `Provide::vod_xml()`——外层 `<rss><list page pagecount pagesize
 * recordcount>`，逐条 `<video>`/`<article>`/`<manga>`。manga 没有 v10 原文
 * 可对照，字段按 vod/art 同一模式类比。
 */
final class ProvideXmlRenderer
{
    private const ITEM_TAG = ['vod' => 'video', 'art' => 'article', 'manga' => 'manga'];

    /**
     * @param array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int} $result
     */
    public static function render(string $type, bool $rich, array $result): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(false);
        $writer->startDocument('1.0', 'utf-8');

        $writer->startElement('rss');
        $writer->writeAttribute('version', '5.1');

        $writer->startElement('list');
        $writer->writeAttribute('page', (string) $result['page']);
        $writer->writeAttribute('pagecount', (string) ($result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0));
        $writer->writeAttribute('pagesize', (string) $result['per_page']);
        $writer->writeAttribute('recordcount', (string) $result['total']);

        $itemTag = self::ITEM_TAG[$type] ?? 'item';
        foreach ($result['items'] as $item) {
            self::writeItem($writer, $type, $itemTag, $rich, $item);
        }

        $writer->endElement(); // list
        $writer->endElement(); // rss
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeItem(XMLWriter $writer, string $type, string $itemTag, bool $rich, array $item): void
    {
        $writer->startElement($itemTag);

        // 三种类型的字段前缀恒等于 `$type` 本身（`vod_id`/`art_id`/
        // `manga_id`，见 ProvideService 类文档的字段字典），不需要 match。
        $idField   = $type . '_id';
        $nameField = $type . '_name';
        $timeField = $type . '_time';

        self::writeText($writer, 'last', (string) $item[$timeField]);
        self::writeText($writer, 'id', (string) $item[$idField]);
        self::writeText($writer, 'tid', (string) $item['type_id']);
        self::writeCdata($writer, 'name', (string) $item[$nameField]);
        self::writeCdata($writer, 'type', (string) $item['type_name']);

        match ($type) {
            'vod'   => self::writeVodBody($writer, $rich, $item),
            'art'   => self::writeArtBody($writer, $rich, $item),
            'manga' => self::writeMangaBody($writer, $rich, $item),
            default => throw new \InvalidArgumentException('不支持的类型：' . $type),
        };

        $writer->endElement();
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeVodBody(XMLWriter $writer, bool $rich, array $item): void
    {
        if (!$rich) {
            self::writeCdata($writer, 'dt', (string) $item['vod_play_from']);
            self::writeCdata($writer, 'note', (string) $item['vod_remarks']);

            return;
        }

        self::writeText($writer, 'pic', (string) $item['vod_pic']);
        self::writeText($writer, 'lang', (string) $item['vod_lang']);
        self::writeText($writer, 'area', (string) $item['vod_area']);
        self::writeText($writer, 'year', (string) $item['vod_year']);
        self::writeText($writer, 'state', (string) $item['vod_state']);
        self::writeCdata($writer, 'note', (string) $item['vod_remarks']);
        self::writeCdata($writer, 'actor', (string) $item['vod_actor']);
        self::writeCdata($writer, 'director', (string) $item['vod_director']);

        $writer->startElement('dl');
        self::writeDdGroups($writer, (string) $item['vod_play_from'], (string) $item['vod_play_url']);
        $writer->endElement();

        self::writeCdata($writer, 'des', (string) $item['vod_content']);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeArtBody(XMLWriter $writer, bool $rich, array $item): void
    {
        self::writeCdata($writer, 'author', (string) $item['art_author']);
        self::writeCdata($writer, 'note', (string) $item['art_remarks']);

        if ($rich) {
            self::writeText($writer, 'pic', (string) $item['art_pic']);
            self::writeCdata($writer, 'des', (string) $item['art_content']);
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeMangaBody(XMLWriter $writer, bool $rich, array $item): void
    {
        self::writeCdata($writer, 'author', (string) $item['manga_author']);
        self::writeCdata($writer, 'note', (string) $item['manga_remarks']);

        if (!$rich) {
            return;
        }

        self::writeText($writer, 'pic', (string) $item['manga_pic']);
        self::writeCdata($writer, 'des', (string) $item['manga_content']);

        $writer->startElement('dl');
        self::writeDdGroups($writer, (string) $item['manga_chapter_from'], (string) $item['manga_chapter_url'], true);
        $writer->endElement();
    }

    private static function writeDdGroups(XMLWriter $writer, string $flagsCsv, string $playUrl, bool $manga = false): void
    {
        $flags  = $flagsCsv === '' ? [] : explode($manga ? '$$$' : ',', $flagsCsv);
        $groups = PlayListCodec::splitGroups($playUrl);

        foreach ($flags as $index => $flag) {
            $writer->startElement('dd');
            $writer->writeAttribute('flag', $flag);
            $writer->writeCdata($groups[$index] ?? '');
            $writer->endElement();
        }
    }

    private static function writeText(XMLWriter $writer, string $tag, string $value): void
    {
        $writer->startElement($tag);
        $writer->text($value);
        $writer->endElement();
    }

    private static function writeCdata(XMLWriter $writer, string $tag, string $value): void
    {
        $writer->startElement($tag);
        $writer->writeCdata($value);
        $writer->endElement();
    }
}
