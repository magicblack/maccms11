<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\service\collect\PlayListCodec;
use XMLWriter;

/**
 * `api.php/provide/{vod|manga}?at=xml` 的 v10 协议 XML 渲染（阶段 19L
 * 「v10 旧入口兼容」计划批次二，设计文档 §2.2/§3.2）。与
 * `app\common\service\provide\ProvideXmlRenderer`（`/api/provide/*` 原生
 * v11 协议）是两个独立实现，字段集与条目标签均不同，不共用。
 *
 * **只支持 vod/manga**：v10 `application/api/controller/Provide.php`
 * 逐个核对后确认 `art()`/`actor()`/`role()`/`website()` 四个方法从未检查
 * `$this->_param['at']`，恒定输出 JSON——`at=xml` 对这四种类型没有意义，
 * `LegacyProvideService::handle()` 已经在调用本类之前做了这层
 * `in_array($type, ['vod','manga'])` 的过滤，本类不需要再处理其它类型。
 *
 * **条目标签统一 `<video>`**：v10 `vod_xml()`/`manga_xml()` 均用
 * `$xml .= '<video>';`（逐行核实源码），manga 也不例外——这是本批次要
 * 修正的一处具体缺陷（此前 v11 `ProvideXmlRenderer` 给 manga 用的是
 * `<manga>`），条目标签常量固定为 `video`，不按类型分支。
 *
 * **manga 的 `<actor>`/`<director>`/`<lang>`/`<area>` 恒为空**：v10
 * `manga_xml()` 的 `ac=detail` 分支整段复制自 `vod_xml()`，但 `mac_manga`
 * 表根本没有 `manga_lang`/`manga_area`/`manga_actor`/`manga_director` 这
 * 四列（v10 install.sql 逐字核实）——v10 自己的这几个数组访问永远命中
 * 未定义键、恒为空。这是 v10 的既有实现瑕疵，不是本类的缺陷；为了让
 * 兼容层"逐字段对齐 v10 真实可观察行为"，本类照抄这个结果（四个标签
 * 照常输出、内容恒为空），不擅自补全数据或去掉标签。
 */
final class LegacyProvideXmlRenderer
{
    private const ITEM_TAG = 'video';

    /**
     * @param array<int, array<string, mixed>>                                    $items
     * @param array<int, array{type_id: int, type_pid: int, type_name: string}>   $classList v10 `<class><ty id=.. >..</ty></class>`
     *        节点数据，非 rich（`ac` 不是 `videolist`/`detail`）模式才会输出；
     *        rich 模式忽略该参数（v10 `vod_xml()`/`manga_xml()` 均只在非
     *        detail/videolist 分支才拼 `<class>`）。
     * @param string $fromOverride `from` 过滤持久默认值/请求参数二选一后
     *        本次请求实际生效的值（`LegacyProvideService::handle()` 统一
     *        算好，空串表示未生效），只影响 vod 非 rich 分支的 `<dt>`：
     *        v10 `vod_xml()` 非 detail 分支里，这个值非空时 `<dt>` 直接
     *        原样输出这个配置值本身（不是按值过滤后的 `vod_play_from`
     *        字段——两者在个别源不在该 vod 实际可用来源集合内时会不同），
     *        为空时才回退到未过滤的 `vod_play_from` 字段（`application/
     *        api/controller/Provide.php:304-309` 逐行核实）。manga 不支持
     *        `from`，恒传空串。
     */
    public static function render(string $type, bool $rich, array $items, int $page, int $perPage, int $total, array $classList = [], string $fromOverride = ''): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(false);
        $writer->startDocument('1.0', 'utf-8');

        $writer->startElement('rss');
        $writer->writeAttribute('version', '5.1');

        $writer->startElement('list');
        $writer->writeAttribute('page', (string) $page);
        $writer->writeAttribute('pagecount', (string) ($perPage > 0 ? (int) ceil($total / $perPage) : 0));
        $writer->writeAttribute('pagesize', (string) $perPage);
        $writer->writeAttribute('recordcount', (string) $total);

        foreach ($items as $item) {
            self::writeItem($writer, $type, $rich, $item, $fromOverride);
        }

        $writer->endElement(); // list

        if (!$rich) {
            $writer->startElement('class');
            foreach ($classList as $class) {
                $writer->startElement('ty');
                $writer->writeAttribute('id', (string) $class['type_id']);
                $writer->text((string) $class['type_name']);
                $writer->endElement();
            }
            $writer->endElement(); // class
        }

        $writer->endElement(); // rss
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeItem(XMLWriter $writer, string $type, bool $rich, array $item, string $fromOverride): void
    {
        $writer->startElement(self::ITEM_TAG);

        $idField   = $type . '_id';
        $nameField = $type . '_name';
        $timeField = $type . '_time';

        self::writeText($writer, 'last', (string) $item[$timeField]);
        self::writeText($writer, 'id', (string) $item[$idField]);
        self::writeText($writer, 'tid', (string) $item['type_id']);
        self::writeCdata($writer, 'name', (string) $item[$nameField]);
        self::writeCdata($writer, 'type', (string) $item['type_name']);

        if ($type === 'vod') {
            self::writeVodBody($writer, $rich, $item, $fromOverride);
        } else {
            self::writeMangaBody($writer, $rich, $item);
        }

        $writer->endElement();
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function writeVodBody(XMLWriter $writer, bool $rich, array $item, string $fromOverride): void
    {
        if (!$rich) {
            $dt = $fromOverride !== '' ? $fromOverride : (string) $item['vod_play_from'];
            self::writeCdata($writer, 'dt', $dt);
            self::writeCdata($writer, 'note', (string) $item['vod_remarks']);

            return;
        }

        self::writeText($writer, 'pic', (string) $item['vod_pic']);
        self::writeText($writer, 'lang', (string) $item['vod_lang']);
        self::writeText($writer, 'area', (string) $item['vod_area']);
        self::writeText($writer, 'year', (string) $item['vod_year']);
        // v10 `<state>` 取的是 vod_serial（连载进度文本，如「更新至 12
        // 集」），不是 vod_state（资源状态，如「正片」）——两者是完全不同
        // 的字段，v11 迁移文件列注释已确认（设计 §0/§2.2 已指出这处具体
        // 的字段错位，本渲染器按修正后的取值实现）。
        self::writeText($writer, 'state', (string) $item['vod_serial']);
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
    private static function writeMangaBody(XMLWriter $writer, bool $rich, array $item): void
    {
        if (!$rich) {
            // v10 manga_xml() 非 detail 分支：`<dt>`（chapter_from 逗号
            // 拼接）+ `<note>`，不是 v11 `ProvideXmlRenderer` 那样的
            // `<author>`+`<note>`（设计 §0/§2.2 已指出的具体字段错位）。
            self::writeCdata($writer, 'dt', str_replace('$$$', ',', (string) $item['manga_chapter_from']));
            self::writeCdata($writer, 'note', (string) $item['manga_remarks']);

            return;
        }

        self::writeText($writer, 'pic', (string) $item['manga_pic']);
        // 类文档已说明：v10 manga_xml() 这四个字段在真实 mac_manga 表里
        // 从不存在，恒为空，本类照抄这个可观察结果。
        self::writeText($writer, 'lang', '');
        self::writeText($writer, 'area', '');
        self::writeText($writer, 'year', '');
        self::writeText($writer, 'state', (string) $item['manga_serial']);
        self::writeCdata($writer, 'note', (string) $item['manga_remarks']);
        self::writeCdata($writer, 'actor', '');
        self::writeCdata($writer, 'director', '');
        self::writeCdata($writer, 'des', (string) $item['manga_content']);
    }

    private static function writeDdGroups(XMLWriter $writer, string $flagsCsv, string $playUrl): void
    {
        // rich `vod_play_from` 是 `$$$` 原串，`from` 生效时是 `,` 串。
        $flags  = $flagsCsv === '' ? [] : explode(str_contains($flagsCsv, '$$$') ? '$$$' : ',', $flagsCsv);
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
