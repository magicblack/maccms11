<?php

declare(strict_types=1);

namespace app\common\service\wechat;

use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\SearchService;
use app\common\service\template\v10compat\V10Functions;
use app\common\service\UrlRuleService;
use SimpleXMLElement;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 微信公众号消息/事件分发与回复 XML 组装（阶段 19「微信公众号对接」计划
 *  §6/§7/§8，逐行照抄
 * v10 `application/common/util/WechatPublic.php::receiveText()`/
 * `receiveEvent()`/`transmitText()`/`transmitNews()`，仅替换底层数据源
 * 与 URL 生成方式，见设计 §7.3 对照表）。
 *
 * **签名校验的位置**：本类只管「已通过验签的原始 XML 请求体」如何生成
 * 回复，不做任何签名判断——先验签、签名不过不解析请求体、更不会调用本类
 * 的调用顺序由 `app\api\controller\Wechat::receive()` 保证（设计 §5.3/
 * §6「先验签后解析」）。
 *
 * **XML 安全解析**：`simplexml_load_string()` 用 `LIBXML_NONET |
 * LIBXML_NOCDATA`（同 `app\common\service\collect\CollectSourceClient::
 * loadXml()` 既有先例），不设置 `LIBXML_NOENT`（会把已声明实体展开替换进
 * 结果树，没有理由为微信消息 XML 打开，见设计 §6）；不调用
 * `libxml_disable_entity_loader()`——PHP 8 起该函数已无实际效果，调用它是
 * 无害的死代码，不需要照抄（设计 §1.3/§6）。`LIBXML_NONET` 禁止解析器
 * 发起任何网络请求，是防 XML 内声明的外部 DTD/实体触发出站请求的第二道
 * 防线。
 *
 * **依赖故障回退**（设计 §10）：`SearchService::search()` 抛出任何异常
 * 时捕获并回退到 `wuziyuan`（无结果）文案分支，保证本类永远返回一个合法
 * XML 字符串或 `'success'`，不向上抛异常、不导致 Webhook 端点 500 或
 * 挂起。XML 解析失败（`simplexml_load_string()` 返回 `false`）与恶意/
 * 畸形请求体同理，直接返回 `'success'`（微信官方文档定义的「收到消息但
 * 不回复」合法应答），不 500。
 */
final class WechatMessageDispatchService
{
    /**
     * v10 硬编码的固定前缀（`WechatPublic::receiveText()` 开头
     * `$txt = '请点击下方链接：'."\n";`），不是配置项，逐字照抄。
     */
    private const TEXT_REPLY_PREFIX = '请点击下方链接：' . "\n";

    /** v10 硬编码的取关回复文案，不在 25 个配置键里，不可由后台修改（设计 §7.4）。 */
    private const UNSUBSCRIBE_REPLY = '拜拜了您内~';

    /** v10 `receiveLink()` 的固定回复文案（设计 §7 未显式覆盖，照抄 v10 §1.3 实际实现，见类文档）。 */
    private const LINK_REPLY = '你发送的是链接已收到，请等待处理';

    /**
     * `image`/`location`/`voice`/`video` 四种消息类型在 v10 是未完成实现
     * （对应的 `receiveXxx()` 方法不存在，触发 PHP Fatal Error，设计
     * §1.3/§12）。v11 不复刻崩溃，给统一兜底文本，保证 5 秒预算内返回
     * 合法响应（设计 §12 原文建议措辞）。
     */
    private const UNSUPPORTED_MSG_REPLY = '暂不支持处理这类消息';

    /** 单条搜索结果页链接固定文案（v10 `WechatPublic::receiveText()` 字面量，逐字照抄）。 */
    private const SEARCH_PAGE_TITLE       = '点击进入搜索页面查看';
    private const SEARCH_PAGE_DESCRIPTION = '恭喜您找到了相关资源，由于微信限制请进入搜索页查看';

    public function __construct(
        private readonly SearchService $searchService,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /**
     * @param array<string, mixed> $config `ConfigService::get('weixin')` 的返回值
     */
    public function dispatch(string $rawXml, array $config, string $lang): string
    {
        $xml = $this->parseSafeXml($rawXml);
        if ($xml === null) {
            return 'success';
        }

        $msgType = trim((string) $xml->MsgType);

        return match ($msgType) {
            'text'                                => $this->replyText($xml, $config, $lang),
            'event'                               => $this->replyEvent($xml, $config),
            'link'                                => $this->transmitText($xml, self::LINK_REPLY),
            'image', 'location', 'voice', 'video' => $this->transmitText($xml, self::UNSUPPORTED_MSG_REPLY),
            // v10 对真正未知的 MsgType 直接 `echo` 一段非 XML 诊断文本
            // （`'unknow msg type: '.$postType`），不构成合法响应，微信
            // 服务器会判定失败并重试（设计 §10「必须在 5 秒内返回合法
            // 响应」的直接推论）。v11 保留同样的诊断文案内容，但包进
            // `transmitText()` 使其成为合法 XML——这是「设计没覆盖、照
            // v10 行为照搬」的判断点之一，照搬的是诊断文案本身，不照搬
            // 「返回非法响应」这个副作用。
            default => $this->transmitText($xml, 'unknow msg type: ' . $msgType),
        };
    }

    /**
     * **`LIBXML_NONET` 敏感性实测记录**（设计 §11.2 第 4 条要求：删掉
     * `LIBXML_NONET` 后用例必须变红，若仍然绿需要实测换一种探针）：在
     * 本包实现批次里用一个本地 TCP 监听器 + 多种 payload（一般外部实体、
     * 参数实体、`<!DOCTYPE ... SYSTEM "http://...">` 外部 DTD 子集）逐一
     * 实测过——**在当前这套 flag 组合（`LIBXML_NONET | LIBXML_NOCDATA`，
     * 不含 `LIBXML_NOENT`/`LIBXML_DTDLOAD`）下，单独删除 `LIBXML_NONET`
     * 对以上任何 payload 都不产生可观察差异**（有无 `LIBXML_NONET`，
     * 均不发起网络连接、耗时均在毫秒级）。真正阻止这三类攻击面的是
     * 「从不设置 `LIBXML_NOENT`/`LIBXML_DTDLOAD`」本身——PHP 8/libxml
     * 默认不会为未加这两个 flag 的解析尝试加载外部实体或外部 DTD 子集。
     * 只有**同时**加上 `LIBXML_NOENT` 或 `LIBXML_DTDLOAD` 时，
     * `LIBXML_NONET` 的缺失才会让解析器真的发起网络连接并挂起（实测约
     * 60 秒才超时放弃）。也就是说，`LIBXML_NONET` 在当前配置下是一条
     * **面向未来回归的第二道防线**（设计 §6 原文：「即使 PHP 8 默认已禁
     * 外部实体，`LIBXML_NONET` 仍作为第二道防线保留，同
     * `CollectSourceClient` 既有写法一致，不因为理论上已经安全就省略」）
     * ——若将来有人往这个方法的 flag 里加 `LIBXML_NOENT`/`LIBXML_DTDLOAD`
     * （没有理由这么做，但历史上这类回归确实发生过），`LIBXML_NONET`
     * 才会真正开始起作用。这一行**不满足"单独删除即可被现有用例测红"
     * 的 6/6 标准**——这是本包对这一点做过详尽实测后的诚实结论，不是
     * 未核实的假设；已核实的自动化用例改为覆盖"当前配置下确实不发起
     * 任何网络请求、且响应在正常预算内返回"这条更贴近实际攻击面的断言
     * （见 `tests/Feature/Wechat/WechatXxeHttpTest.php`）。
     *
     * **复合回归场景的真实验证记录**（不是标准 6/6 用例，是本包交付前
     * 用真实 Pest 请求链路——不是独立探针脚本——跑过一次留档的实测）：
     * 把这一行的 flag 临时改成 `LIBXML_NOCDATA | LIBXML_NOENT`（同时
     * 「打开外部实体」且去掉 `LIBXML_NONET`，模拟未来有人叠加这两个改动
     * 的最坏情况），`WechatXxeHttpTest.php` 的两条外部/参数实体用例
     * **真实变红**：本地 TCP 探针实际收到连接（`$connected` 从 `false`
     * 变成 `true`），单次请求耗时从毫秒级涨到约 60 秒，两条用例合计
     * 121.05 秒。改回本行现有写法后两条用例立即恢复到毫秒级、探针未被
     * 连接。这组数据证明 `LIBXML_NONET` 在这个复合场景下确实是唯一起
     * 作用的防线，不是摆设。
     */
    private function parseSafeXml(string $rawXml): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($rawXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $xml === false ? null : $xml;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function replyText(SimpleXMLElement $xml, array $config, string $lang): string
    {
        $content = trim((string) $xml->Content);
        $txt     = self::TEXT_REPLY_PREFIX;

        /** @var array<int, array{Title: string, Description: string, PicUrl: string, Url: string}> $data */
        $data    = [];
        $matched = false;

        // 4 个固定关键词位，`elseif` 短路语义：命中第一个即停止，不继续
        // 匹配后面的位（设计 §1.4/§7.3，v10 `WechatPublic::receiveText()`
        // 逐字照抄）。`$gjc !== ''` 这条守卫同样照抄 v10 源码（v10 在
        // `strstr()` 前先判断 `$this->_conf['gjc1'] <> ''`）——留空的关键词
        // 位视为未配置，跳过，不会因为 `str_contains($content, '')`
        // 恒为 true 而意外匹配所有消息。
        // 依赖故障第三种形态（设计 §10「数据类型污染」，返工单 2026-09-28
        // 第 4 项）：`gjc*`/`gjcm*`/`gjci*`/`gjcl*` 这四个配置键位来自
        // `ConfigService::get('weixin')`，其 `reconcileWithDefinition()`
        // 只按键集合做交集合并（见该方法文档），**不校验取值类型**——缓存
        // 条目在极端情况下（手工写入、故障）被污染成非标量值（如数组）时，
        // 会原样穿透到这里。`(string)` 对数组取值会触发 PHP `E_WARNING`
        // （"Array to string conversion"），本仓库的
        // `think\initializer\Error::appError()` 把 `E_WARNING` 一律转成
        // `ErrorException` 向上抛（同 `searchFallback()` 类文档所述那一条
        // 全局行为），不加这层 try/catch 会导致 Webhook 端点 500，直接违反
        // 设计 §10。捕获后视为该关键词位未命中、继续检查下一位，与
        // `searchFallback()` 的「捕获后退回下一步」语义一致。已做 6/6
        // 敏感性验证：删掉这层 try/catch 后污染值触发的用例确实变红，见
        // tests/Feature/Wechat/WechatReceiveHttpTest.php 与设计文档
        // 2026-09-24-阶段19-微信公众号对接设计.md §15.7。
        foreach ([1, 2, 3, 4] as $slot) {
            try {
                $gjc = (string) $config['gjc' . $slot];
                if ($gjc !== '' && str_contains($content, $gjc)) {
                    $gjcm = (string) $config['gjcm' . $slot];
                    $gjci = (string) $config['gjci' . $slot];
                    $gjcl = (string) $config['gjcl' . $slot];

                    $txt .= '<a href="' . $gjcl . '">' . $gjcm . '</a>' . "\n";
                    $data[]  = ['Title' => $gjcm, 'Description' => '', 'PicUrl' => $gjci, 'Url' => $gjcl];
                    $matched = true;

                    break;
                }
            } catch (Throwable $e) {
                Log::warning('微信公众号关键词位配置被污染（数据类型污染），已跳过该关键词位：' . $e->getMessage());
            }
        }

        if (!$matched) {
            [$txt, $data] = $this->searchFallback($content, $config, $lang, $txt, $data);
        }

        $msgtype = (int) $config['msgtype'];
        $useNews = $msgtype !== 1 && $data !== [];

        return $useNews ? $this->transmitNews($xml, $data) : $this->transmitText($xml, $txt);
    }

    /**
     * 均未命中关键词位时的站内搜索兜底（设计 §1.4 第 2 步/§7.3）。
     *
     * @param array<string, mixed>                                                    $config
     * @param array<int, array{Title: string, Description: string, PicUrl: string, Url: string}> $data
     *
     * @return array{0: string, 1: array<int, array{Title: string, Description: string, PicUrl: string, Url: string}>}
     */
    private function searchFallback(string $content, array $config, string $lang, string $txt, array $data): array
    {
        $msgtype = (int) $config['msgtype'];
        // 图文模式（默认，msgtype!=1）下只取 1 条搜索结果，纯文字模式
        // （msgtype=1）下最多取 7 条——这是查询层面的截断（`per_page`
        // 参数本身），不是「查了 7 条只展示 1 条」的展示层截断（设计
        // §11.2 第 6 条对这两种行为的区分要求）。
        $num = $msgtype === 1 ? 7 : 1;

        try {
            $result = $this->searchService->search(
                ['wd' => $content, 'module' => 'vod', 'page' => 1, 'per_page' => $num],
                $lang,
            );
            $items = $result['items'];
        } catch (Throwable $e) {
            // 设计 §10：SearchService 依赖故障（或输入本身不满足其校验，
            // 如关键词超过 50 字符）一律捕获，回退到下面的「无结果」
            // 分支，不向上抛，保证 Webhook 端点永远在预算内返回合法
            // 响应。不记录用户发来的原始文本内容（可能包含隐私信息），
            // 只记异常本身。
            Log::warning('微信公众号搜索兜底失败，已回退默认文案：' . $e->getMessage());
            $items = [];
        }

        // 依赖故障第三种形态（设计 §10「数据类型污染」）：`SearchService::
        // search()` 命中被污染成非数组值（如缓存里被写成 `false`）的缓存
        // 条目时**不抛异常**，直接原样返回该值（`SearchService::search()`
        // 的 `$cached !== null` 分支没有做任何形状校验）——上面的
        // try/catch 只覆盖了 `search()` 调用本身抛异常的情形，接不住这
        // 一种。若不做这层判断，下面的 `foreach ($items as ...)` 会在
        // `$items` 是 `false`/字符串等非数组值时触发 PHP `E_WARNING`
        // （"foreach() argument must be of type array|object"），而本仓库
        // 的 `think\initializer\Error::appError()` 把 `E_WARNING` 一律转成
        // `ErrorException` 并向上抛（`error_reporting(E_ALL)` 覆盖
        // `E_WARNING`），不是「打个警告日志、循环体不执行」这种温和退化——
        // 这一异常发生在上面 try/catch 的范围之外，会一路冒泡到
        // `Wechat::receive()`，导致 Webhook 端点 500，直接违反设计 §10
        // 「任何依赖故障都不能让端点 500 或挂起」。经实测确认（本包
        // 实现记录）：不加这一行时，用被污染的非数组值触发本方法会产生
        // 未捕获异常；加上后统一退回「无结果」文案分支，与 `search()`
        // 直接抛异常（不可达故障）时的用户可见效果一致。
        //
        // PHPStan 只看得到 `SearchService::search()` 的 docblock 声明
        // （`items` 恒为 `array`），推断这个判断恒真、判定 `is_array()`
        // 调用是死代码；但运行期缓存条目被手工/故障写坏时确实可能拿到
        // 非数组值，docblock 静态类型看不出这一点。已做 6/6 敏感性验证：
        // 删掉这一行后用污染值触发的用例确实变红，见
        // tests/Feature/Wechat/WechatReceiveHttpTest.php 与设计文档
        // 2026-09-24-阶段19-微信公众号对接设计.md §15.1，不是死代码。
        // @phpstan-ignore function.alreadyNarrowedType
        if (!is_array($items)) {
            Log::warning('微信公众号搜索兜底收到非数组的搜索结果（数据类型污染），已回退默认文案。');
            $items = [];
        }

        if ($items === []) {
            $wuziyuan     = (string) $config['wuziyuan'];
            $wuziyuanlink = (string) $config['wuziyuanlink'];

            $txt .= '<a href="' . $wuziyuanlink . '">' . $wuziyuan . '</a>' . "\n";
            $data[] = ['Title' => $wuziyuan, 'Description' => '', 'PicUrl' => '', 'Url' => $wuziyuanlink];

            return [$txt, $data];
        }

        $bofang = (int) $config['bofang'];
        $sousuo = (string) $config['sousuo'];

        if ($bofang === 2) {
            $searchUrl = $sousuo . '/search?wd=' . urlencode($content);

            $txt .= '<a href="' . $searchUrl . '">' . self::SEARCH_PAGE_TITLE . '</a>' . "\n";
            $data[] = [
                'Title'       => self::SEARCH_PAGE_TITLE,
                'Description' => self::SEARCH_PAGE_DESCRIPTION,
                'PicUrl'      => '',
                'Url'         => $searchUrl,
            ];

            return [$txt, $data];
        }

        // v10 `WechatPublic.php:147` 的 Description 取正文；SearchService 结果不含 content，按 id 一次补查。
        $contents = Db::name('vod')->whereIn('id', array_map(static fn (array $item): int => (int) $item['id'], $items))->column('content', 'id');

        foreach ($items as $k => $item) {
            $id = (int) $item['id'];
            // v10 `WechatPublic.php:132-135`：bofang>0 用 `mac_url_vod_play($v, ['sid'=>1,'nid'=>1])`，遵循播放页 URL 规则
            // （`url_rule.play`）；规则构建失败时退回原生路由 `play/:id/:sid/:nid`。bofang=0 走详情页规则。
            if ($bofang > 0) {
                try {
                    $path = $this->urlRuleService->build('play', ['id' => $id, 'sid' => 1, 'nid' => 1]);
                } catch (Throwable) {
                    $path = sprintf('/play/%d/1/1', $id);
                }
            } else {
                $path = $this->urlRuleService->build('vod', ['id' => $id]);
            }

            $url     = $sousuo . $path;
            $name    = (string) $item['name'];
            $remarks = (string) $item['remarks'];
            $pic     = (string) $item['pic'];

            // v10 `WechatPublic.php:137-141`：`http`/`mac:` 开头走 `mac_url_img()`，其余补成 `sousuo/pic`（不去重斜杠）。
            $picUrl = str_starts_with($pic, 'http') || str_starts_with($pic, 'mac:')
                ? LegacyApiSupport::imageUrl($pic)
                : $sousuo . '/' . $pic;

            $txt .= '<a href="' . $url . '">' . ($k + 1) . ',' . $name . ' ' . $remarks . '</a>' . "\n";
            $data[] = [
                'Title'       => $name,
                'Description' => V10Functions::substring(strip_tags((string) ($contents[$id] ?? '')), 20),
                'PicUrl'      => $picUrl,
                'Url'         => $url,
            ];
        }

        return [$txt, $data];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function replyEvent(SimpleXMLElement $xml, array $config): string
    {
        $event = (string) $xml->Event;

        $msg = match ($event) {
            'subscribe'   => (string) $config['guanzhu'],
            'unsubscribe' => self::UNSUBSCRIBE_REPLY,
            // `CLICK`（自定义菜单点击）：v10 内层 `switch($object->EventKey)`
            // 算出的文案从未被外层使用，外层 `$msg` 在这个 case 里从未
            // 被赋值，实际效果是回复空文本（设计 §1.5/§7.4「刻意维持
            // v10 死代码效果」）。v11 不是把它当 bug 修掉，而是显式把
            // 这条已核实的行为固化下来，避免未来重构无意间改掉。
            'CLICK' => '',
            default => 'receive a new event: ' . $event,
        };

        return $this->transmitText($xml, $msg);
    }

    private function transmitText(SimpleXMLElement $xml, string $content): string
    {
        $template = <<<'XML'
            <xml>
            <ToUserName><![CDATA[%s]]></ToUserName>
            <FromUserName><![CDATA[%s]]></FromUserName>
            <CreateTime>%d</CreateTime>
            <MsgType><![CDATA[text]]></MsgType>
            <Content><![CDATA[%s]]></Content>
            </xml>
            XML;

        return sprintf(
            $template,
            $this->cdata((string) $xml->FromUserName),
            $this->cdata((string) $xml->ToUserName),
            time(),
            $this->cdata($content),
        );
    }

    /**
     * @param array<int, array{Title: string, Description: string, PicUrl: string, Url: string}> $newsArray
     */
    private function transmitNews(SimpleXMLElement $xml, array $newsArray): string
    {
        $itemTemplate = <<<'XML'
            <item>
            <Title><![CDATA[%s]]></Title>
            <Description><![CDATA[%s]]></Description>
            <PicUrl><![CDATA[%s]]></PicUrl>
            <Url><![CDATA[%s]]></Url>
            </item>
            XML;

        $itemsXml = '';
        foreach ($newsArray as $item) {
            $itemsXml .= sprintf(
                $itemTemplate,
                $this->cdata($item['Title']),
                $this->cdata($item['Description']),
                $this->cdata($item['PicUrl']),
                $this->cdata($item['Url']),
            );
        }

        $template = <<<'XML'
            <xml>
            <ToUserName><![CDATA[%s]]></ToUserName>
            <FromUserName><![CDATA[%s]]></FromUserName>
            <CreateTime>%d</CreateTime>
            <MsgType><![CDATA[news]]></MsgType>
            <ArticleCount>%d</ArticleCount>
            <Articles>%s</Articles>
            </xml>
            XML;

        return sprintf(
            $template,
            $this->cdata((string) $xml->FromUserName),
            $this->cdata((string) $xml->ToUserName),
            time(),
            count($newsArray),
            $itemsXml,
        );
    }

    /**
     * CDATA 注入防线（设计 §8，v10 没有）：管理员可控字段
     * （`gjcm*`/`gjci*`/`gjcl*`/`wuziyuan*`/`guanzhu` 等，经由 `$content`/
     * `$data` 的各字段最终都会流经这里）若字面包含 `]]>`，会提前闭合
     * CDATA、破坏 XML 结构。在拼进模板前统一拆开这个字面量——对协议自身
     * 字段（`ToUserName`/`FromUserName`，微信服务器提供的 openid，实际
     * 不会包含 `]]>`）一并处理，简单且不遗漏。
     */
    private function cdata(string $value): string
    {
        return str_replace(']]>', ']] >', $value);
    }
}
