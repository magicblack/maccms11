<?php

declare(strict_types=1);

namespace migration;

/**
 * 可调分块大小的迁移步骤（阶段 2E2 计划做法第 2 条：`--chunk` 可调，上限
 * 2000）。`Step` 接口本身不加这个方法——`precheck()/run()/name()` 是全部步骤
 * 共用的最小契约，2E1 的字典步骤不分块，不需要跟着改接口签名。只有真正分块
 * 处理的步骤（`vod`）实现本接口，`app\common\command\V10Migrate::execute()`
 * 用 `instanceof` 判断是否要把 `--chunk` 传下去。
 */
interface ChunkConfigurable
{
    /** 上限、下限由实现类自己夹紧（vod 步骤：1-2000，默认 500）。 */
    public function setChunkSize(int $chunkSize): void;
}
