<?php

declare(strict_types=1);

namespace app\common\util;

use Overtrue\Pinyin\Pinyin as OvertruePinyin;
use Transliterator;

/**
 * 任意语言文本转别名。`get()` 是 v10 `Pinyin::get()` 的无分隔拼音（读 v10 字表 `resources/pinyin/pinyin.dat`）；
 * `slug()` 仍是带连字符的小写形式。
 *
 * `slug()` 用 `overtrue/pinyin`（计划「实施修订」记录选型理由：MIT 许可、纯 PHP、维护活跃）处理
 * 汉字，`intl` 扩展的 `Transliterator`（`Any-Latin; Latin-ASCII; Lower`）兜底处理其余
 * 文字（重音拉丁字母、日文假名、西里尔字母、希腊字母等）——独立审核第二轮 P2-2：
 * 标签名没有「手填 en/slug」这个入口（不同于分类切片的 `type.en`），9 种语言的名称
 * 都必须能生成一个非空 slug，不能像分类切片 P2.10 那样直接 422 拒绝（那是为「用户
 * 本可以手填一个合法值」的场景设计的，标签没有这个退路）。
 *
 * 处理顺序：
 * 1. NFKC 规范化——把兼容字符（如全角 `ＮＢＡ`）折叠成标准形式（`NBA`），供后续
 *    判断/转写使用同一个规范化后的输入。
 * 2. 按「是否汉字」切成连续的段（`\p{Han}+` 或 `[^\p{Han}]+`），逐段决定走哪条
 *    转写路径，再用 `-` 拼接每段结果——第三轮独立审核 P3-1 修复：之前是整串
 *    「二选一」（含汉字就整段走 `overtrue/pinyin`、否则整段走
 *    `Transliterator`），混合文字时把非汉字部分丢给 `overtrue/pinyin`（它不认识
 *    的字符直接剔除，见下），信息丢失——`好アニメ` 会变成 `hao`（丢了「アニメ」）、
 *    `中文café` 会变成 `zhong-wen-caf`（`é` 被剔除成 `caf`）。改成分段后：
 *    - 汉字段：`overtrue/pinyin` 的 `permalink()`。
 *    - 非汉字段：`intl` 的 `Transliterator('Any-Latin; Latin-ASCII; Lower')`
 *      （日文假名→罗马字、西里尔/希腊字母→拉丁转写、重音字母→去重音，如
 *      café→cafe、アニメ→anime、Москва→moskva、Ελλάδα→ellada）。
 *    段内选择二选一（不先后串联）的原因不变：实测 `overtrue/pinyin` 的
 *    `permalink()` 会把它不认识的非汉字非 ASCII 字符（重音字母、西里尔、希腊
 *    字母等）直接剔除而不是原样保留，这一步做完再喂给 `Transliterator` 时信息
 *    已经丢了，救不回来；反过来 `Transliterator` 的 `Any-Latin` 本身也认识汉字
 *    （ICU 内置的 Han-Latin 转写），但用的是它自己的转写表，不是项目选定的
 *    `overtrue/pinyin`，汉字段必须优先交给 `overtrue/pinyin`——分段只是把「二选
 *    一」的粒度从「整串」缩小到「每个连续同类字符的子串」，两条转写路径本身不变。
 *    示例：`好アニメ`→`hao-anime`、`東京オリンピック`→`dong-jing-orinpikku`、
 *    `中文café`→`zhong-wen-cafe`（三段都保留，不再互相吞掉）。
 * 3. 每段转写结果各自剔除仍然不是 `a-z0-9-` 的字符（表情符号等 `Any-Latin` 无法
 *    转写的文字，转写后仍非拉丁字符集）并去首尾 `-`，空段丢弃，非空段用 `-`
 *    拼接。
 * 4. 结果为空（纯表情符号等 `Transliterator` 也转不出拉丁字符的极端输入，所有段
 *    都被剔除成空）时，调用方（`TagService::slugFor()`）负责生成 `t-<hash>`
 *    兜底 slug——这个类只管「能转出什么就转出什么」，不管兜底策略（兜底涉及跟
 *    原始名称做哈希，不是纯文本转写逻辑，放在调用方更合适）。
 *
 * `intl` 扩展在测试镜像（`docker/test/compose.yml` 的 `cmsai-frankenphp:php8.3`）与
 * 生产镜像（`deploy/Dockerfile` 的 `install-php-extensions ... intl ...`）都已安装
 * （确认于独立审核第二轮 P2-2），`Transliterator`/`Normalizer` 恒可用，这里不做
 * `class_exists()` 防御性降级——两个镜像不一致会是构建配置问题，不是这个类该兜底
 * 的运行时状况。
 *
 * 独立审核第一轮 P1-1：中文转拼音会显著放大字符数（一个汉字通常展开成 2-6 个
 * 拼音字母 + 连字符），调用方对「原始名称」的长度校验（如 `tag.name` 60 字）
 * 挡不住「生成出来的 slug」超过它自己列宽（如 `tag.slug varchar(60)`）——20 个
 * 汉字的合法标签名就能生成远超 60 字符的 slug，插库时 MySQL 直接抛
 * `1406 Data too long`（未捕获异常，500）。`$maxLength` 让调用方按自己列宽传入
 * 上限，在连字符边界截断（不切碎某个词中间的拼音音节），而不是硬截断到任意
 * 字节位置。
 */
final class Pinyin
{
    /**
     * 解析后的 v10 字表（字 => 拼音），进程内只解析一次；只读，不写磁盘。
     *
     * @var array<string, string>|null
     */
    private static ?array $table = null;

    /**
     * v10 `Pinyin::get($str, $ret_format)` 等价：无分隔拼音，用于 `type_en` 等别名的自动生成
     * 。
     *
     * - 字表是 v10 原样的 `resources/pinyin/pinyin.dat`（见 {@see self::parseTable()}）；
     * - `trim` 后逐字符处理，**不做 NFKC 规范化、不改大小写**（v10 `NBA篮球` 得 `NBAlanqiu`）；
     * - ASCII 只保留字母、数字、空格，其余 ASCII 符号删除；
     * - 非 ASCII 字符查表，查到就拼接拼音（`first` 模式只取拼音首字母），查不到就丢弃（`Café` 得 `Caf`）；
     * - `one` 模式：结果一出现非空就返回它的第一个字节（v10 在删分隔符之前返回）；
     * - 最后删除 v10 那批分隔符（空格等）；
     * - `$maxLength` 只用于适配列宽（如 `type.en` 60），在删分隔符之后按字符直接截断。
     *
     * 结果可能是空串（如 `!!!`），空串怎么处理由调用方决定。
     *
     * @param 'all'|'first'|'one' $retFormat
     */
    public static function get(string $text, ?int $maxLength = null, string $retFormat = 'all'): string
    {
        $table = self::$table ??= self::parseTable((string) file_get_contents(dirname(__DIR__, 3) . '/resources/pinyin/pinyin.dat'));

        $out = '';
        foreach (preg_split('//u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($char) === 1) {
                if (preg_match('/[a-zA-Z\d ]/', $char) === 1) {
                    $out .= $char;
                }
            } elseif (isset($table[$char])) {
                $out .= $retFormat === 'first' ? $table[$char][0] : $table[$char];
            }

            if ($retFormat === 'one' && $out !== '') {
                return $out[0];
            }
        }

        $out = str_replace([' ', '+', '/', '\\', '|', "'", '?', '%', '#', '&', '=', '!', '(', ')', ';', ':', '<', '>'], '', $out);

        return $maxLength !== null ? mb_substr($out, 0, $maxLength) : $out;
    }

    /**
     * v10 字表格式 `拼音:字,字|拼音:字`。同一个字出现在多行时后出现的覆盖先出现的（v10 `foreach`
     * 依次赋值）；交付的 `pinyin.dat` 里实际没有重复的字，这条规则对它不可达，单独公开以便验证。
     *
     * @return array<string, string>
     */
    public static function parseTable(string $data): array
    {
        $table = [];
        foreach (explode('|', $data) as $row) {
            [$py, $chars] = explode(':', $row, 2) + [1 => ''];
            foreach (explode(',', $chars) as $char) {
                $table[$char] = $py;
            }
        }

        return $table;
    }

    public static function slug(string $text, ?int $maxLength = null): string
    {
        $normalized = (string) \Normalizer::normalize($text, \Normalizer::FORM_KC);

        preg_match_all('/\p{Han}+|[^\p{Han}]+/u', $normalized, $matches);

        $parts = [];
        foreach ($matches[0] as $run) {
            $part = self::sanitizeSegment(self::transliterateRun($run));
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        $slug = implode('-', $parts);

        if ($maxLength !== null && mb_strlen($slug) > $maxLength) {
            $slug = self::truncateAtHyphen($slug, $maxLength);
        }

        return $slug;
    }

    /**
     * 单个「连续同类字符」段的转写：含汉字的段（构造上整段要么全是 `\p{Han}`，
     * 要么完全不含，见 `slug()` 里的切分正则）走 `overtrue/pinyin`，否则走
     * `Transliterator`。
     */
    private static function transliterateRun(string $run): string
    {
        if (preg_match('/\p{Han}/u', $run) === 1) {
            return strtolower(OvertruePinyin::permalink($run, '-'));
        }

        $transliterator = Transliterator::create('Any-Latin; Latin-ASCII; Lower');
        if ($transliterator === null) {
            return $run;
        }

        $translit = $transliterator->transliterate($run);

        return $translit === false ? $run : $translit;
    }

    /**
     * 剔除不是 `a-z0-9-` 的字符、去首尾 `-`。每段单独做，避免某一段转写失败
     * 剔除成空之后，跟相邻段的内容被拼到了一起（连字符边界错位）。
     */
    private static function sanitizeSegment(string $segment): string
    {
        $segment = (string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($segment));

        return trim($segment, '-');
    }

    /**
     * 截到 `$maxLength` 以内；优先在这个范围内最后一个连字符处切开（保留完整的
     * 拼音音节），若这个范围内根本没有连字符（单个词本身就超过 `$maxLength`），
     * 才退化为硬截断。
     */
    private static function truncateAtHyphen(string $slug, int $maxLength): string
    {
        $truncated  = mb_substr($slug, 0, $maxLength);
        $lastHyphen = mb_strrpos($truncated, '-');

        if ($lastHyphen !== false && $lastHyphen > 0) {
            $truncated = mb_substr($truncated, 0, $lastHyphen);
        }

        return trim($truncated, '-');
    }
}
