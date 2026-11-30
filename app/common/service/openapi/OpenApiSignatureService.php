<?php

declare(strict_types=1);

namespace app\common\service\openapi;

/**
 * 签名鉴权（阶段 15「API 平台」计划任务包 15B，v11 取舍 1）算法的纯计算部分：
 * 查询串规范化、请求体哈希、签名串拼装、HMAC-SHA256 签名与校验。
 *
 * 不依赖 HTTP 请求对象/容器，方便独立的固定测试向量（验收标准第 5 条：
 * `docs/contracts/open-api.md`「签名鉴权」小节写死的十六进制串必须与本类
 * 的输出逐字节相等）单元测试，也方便 `OpenApiAuthMiddleware` 复用。
 *
 * **签名串构造**（详见 `docs/contracts/open-api.md`「签名鉴权」小节，
 * 该文档与本类互为校验，任何一处改动都要同步核对测试向量）：
 *
 * `
 * StringToSign = METHOD "\n" PATH "\n" CanonicalQuery "\n" BodyHashHex "\n" Timestamp "\n" Nonce
 * `
 *
 * 取舍 1 原文只列了「HTTP 方法、路径、规范化后的查询串、请求体哈希」四项，
 * 本实现额外把 `X-Timestamp`/`X-Nonce` 两个请求头也编进签名串——理由：
 * 如果这两个头不参与签名计算，攻击者
 * 截获一个合法请求后，可以保留原始 `X-Signature` 不变、自行替换成新的
 * `X-Timestamp`/`X-Nonce`（这两个值不需要知道密钥就能编造），从而绕开
 * 时间窗与 nonce 两道防线——签名会显示"仍然合法"，因为它压根没覆盖这两个
 * 头。这不是对取舍 1 的偏离，而是"签名串不能只签部分字段"这条原则本身
 * 要求的：时间戳与 nonce 既然是请求的一部分、且直接决定这次请求是否会被
 * 重放防线拦截，就必须被签名覆盖，否则"不能只签部分字段"这条铁律本身就
 * 被违反了。
 *
 * **隐式假设（独立审核指出，写明以免将来被无意破坏）**：用单个 `"\n"`
 * 拼接六个字段存在函数级碰撞——`buildStringToSign('GET','a\nb','c','d','e','f')`
 * 与 `buildStringToSign('GET','a','b\nc','d','e','f')` 拼出完全相同的
 * `StringToSign`。本方案能安全忽略这一点，是因为在标准 HTTP 传输下六个
 * 字段都塞不进裸换行：`CanonicalQuery` 出自 `canonicalizeQuery()`，非
 * 未保留字符（含 `\n`）一律被百分号编码；`BodyHashHex` 恒定是 64 位十六
 * 进制；`Method`/`Path` 受请求行语法约束；`Timestamp`/`Nonce` 是请求头
 * 取值，RFC 7230 禁止 header field-value 出现裸 CR/LF。这与 AWS SigV4
 * 的 CanonicalRequest 同处境，业界认为可接受，不必改成长度前缀或转义。
 * **但这个安全性结论依赖"传输层是标准 HTTP"这个前提**——如果未来把这套
 * 签名方案套到非标准传输通道（内部 RPC、消息队列桥接等，值可能不经过
 * HTTP 头/请求行语法校验就直接拼进来），必须重新评估这条隐式假设是否
 * 仍然成立，或者改用长度前缀/显式转义消除歧义。
 */
final class OpenApiSignatureService
{
    /**
     * 查询串规范化（验收标准第 4(c) 条：改动查询串顺序后仍通过，改动值后
     * 失败）。精确规则（写进 `docs/contracts/open-api.md`，第三方按此实现）：
     *
     * 1. 输入是 URL 中 `?` 之后、`#` 之前的原始字节串（不含 `?` 本身）；
     *    没有查询串或查询串为空字符串，规范化结果都是空字符串。
     * 2. 按 `&` 切分成参数项（不识别 `;` 分隔符）；切分出的空字符串项
     *    （连续 `&&`、结尾多余的 `&`）直接丢弃，不参与签名。
     * 3. 每个参数项按第一个 `=` 切分 key/value；没有 `=` 的参数项，value
     *    视为空字符串（等价于 `key=`）。
     * 4. key 与 value 各自先做一次百分号解码（`rawurldecode()`——`+` 是
     *    字面量，不当空格解码），再按 RFC 3986 未保留字符集
     *    （`A-Z a-z 0-9 - . _ ~`）逐字节重新编码：未保留字符原样输出，
     *    其余字节一律编码成 `%` + 两位**大写**十六进制。这一步同时解决
     *    「原始请求里编码大小写不一致」与「同一字节多种编码写法」两个
     *    问题——只要解码后的字节相同，规范化结果就相同。
     * 5. 数组参数（`a[]=1&a[]=2`）：`[`/`]` 不在未保留字符集内，会被编码成
     *    `%5B`/`%5D`，键的字面量是 `a%5B%5D`，出现几次就是几条独立的
     *    (key, value) 元组，不去重、不合并。
     * 6. 得到元组列表后，先按 key 做**字节序**（`strcmp`，不是 PHP `<=>`
     *    默认的"两个数字型字符串按数值比较"！`"10" <=> "9"` 在 PHP 里是
     *    数值比较得到 10>9，但字节序是 "10" < "9"——键/值恰好是纯数字
     *    字符串时两者会给出相反的结果，因此必须显式用 `strcmp()`）升序
     *    排序，key 相同再按 value 同样用 `strcmp()` 升序排序；相等的元组
     *    重复出现也各自保留，不去重。
     * 7. 排序后的元组用 `key=value` 拼接，元组之间用 `&` 连接。
     */
    public function canonicalizeQuery(string $rawQuery): string
    {
        if ($rawQuery === '') {
            return '';
        }

        $pairs = [];
        foreach (explode('&', $rawQuery) as $segment) {
            if ($segment === '') {
                continue;
            }

            $eqPos = strpos($segment, '=');
            if ($eqPos === false) {
                $key   = $segment;
                $value = '';
            } else {
                $key   = substr($segment, 0, $eqPos);
                $value = substr($segment, $eqPos + 1);
            }

            $pairs[] = [self::canonicalizeComponent($key), self::canonicalizeComponent($value)];
        }

        if ($pairs === []) {
            return '';
        }

        usort($pairs, static function (array $a, array $b): int {
            $keyCmp = strcmp($a[0], $b[0]);

            return $keyCmp !== 0 ? $keyCmp : strcmp($a[1], $b[1]);
        });

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }

    /**
     * 请求体哈希：对原始请求体字节串（`think\Request::getContent()`，
     * 本框架在构造请求对象时已把 `php://input`整体读进内存，不存在需要
     * 边读边验签的流式场景）取 SHA-256，十六进制小写编码。空体（GET 请求，
     * 或 POST/PUT 请求体确实为空字符串）等价于对空字符串取哈希：
     * `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`。
     */
    public function hashBody(string $body): string
    {
        return hash('sha256', $body);
    }

    /**
     * 拼装待签名串。`$method` 由调用方保证已是大写；本方法不再转换，
     * 避免"调用方传小写、这里又转大写"的双重来源。
     */
    public function buildStringToSign(
        string $method,
        string $path,
        string $canonicalQuery,
        string $bodyHash,
        string $timestamp,
        string $nonce,
    ): string {
        return implode("\n", [$method, $path, $canonicalQuery, $bodyHash, $timestamp, $nonce]);
    }

    /**
     * HMAC-SHA256 签名，十六进制小写编码（与 `app_key`/`app_secret`、
     * 请求体哈希统一用十六进制的既有站内风格一致，不引入 base64 第二种
     * 编码形态）。
     */
    public function sign(string $secret, string $stringToSign): string
    {
        return hash_hmac('sha256', $stringToSign, $secret);
    }

    /**
     * 校验客户端提交的 `X-Signature`。**必须用 `hash_equals()`**（常数时间
     * 比较）而不是 `==`/`===`——后者遇到长度不同的字符串会提前短路返回，
     * 遇到长度相同但从左到右比较的实现（多数语言运行时的字符串相等判断）
     * 会在第一个不匹配字节处提前退出，两种情况都会让"匹配的前缀越长、
     * 响应耗时越长"这个时序侧信道成立，攻击者可以借此逐字节猜出正确签名，
     * 完全绕开需要知道 `app_secret` 这道门槛。
     *
     * 客户端提交的十六进制签名**必须是小写**——`hash_hmac()` 的默认输出
     * 就是小写十六进制，本校验不做大小写归一化（不接受宽松匹配，减少
     * 需要维护的等价形式）。
     */
    public function verify(string $secret, string $stringToSign, string $providedSignatureHex): bool
    {
        return hash_equals($this->sign($secret, $stringToSign), $providedSignatureHex);
    }

    private static function canonicalizeComponent(string $raw): string
    {
        $decoded = rawurldecode($raw);
        $length  = strlen($decoded);
        $out     = '';

        for ($i = 0; $i < $length; $i++) {
            $byte = $decoded[$i];

            if (($byte >= 'A' && $byte <= 'Z') || ($byte >= 'a' && $byte <= 'z') || ($byte >= '0' && $byte <= '9')
                                               || $byte === '-' || $byte === '.' || $byte === '_' || $byte === '~') {
                $out .= $byte;
            } else {
                $out .= '%' . strtoupper(bin2hex($byte));
            }
        }

        return $out;
    }
}
