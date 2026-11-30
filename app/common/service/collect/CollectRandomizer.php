<?php

declare(strict_types=1);

namespace app\common\service\collect;

/**
 * 采集入库用的随机源：随机初始热度、顶踩、评分，以及伪原创正文为空时的选词。独立成类只为了让测试能替换成确定值
 * （绑定一个子类）；生产实现就是 PHP 的 `mt_rand()`，区间两端顺序不限（`min > max` 时自动交换，v10 的 `rand()` 同样容忍）。
 */
class CollectRandomizer
{
    public function between(int $a, int $b): int
    {
        return mt_rand(min($a, $b), max($a, $b));
    }
}
