<?php

declare(strict_types=1);

namespace app\common\service\cj;

use RuntimeException;

/**
 * 规则引擎运行期抽取失败（阶段 8「采集与数据交换」计划 8D）：与
 * `CjRuleEngine::assertValidHtmlRule()` 的保存期校验不同——保存期已经用
 * 探测串验证过正则合法且未命中回溯上限，这里覆盖的是"保存时通过校验、
 * 但真实抓到的网页内容恰好触发 `pcre.backtrack_limit`"这种运行期个例。
 * Job 捕获后按"这一个字段抽取失败"处理（记日志、该字段留空），不影响
 * 同一条记录其它字段，也不让整个 Job 崩掉（`app\common\job\Cj\*` 类文档）。
 */
final class CjExtractionException extends RuntimeException
{
}
