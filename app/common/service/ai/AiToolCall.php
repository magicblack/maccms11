<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * 模型发起的一次工具调用：`arguments` 是模型给出的 JSON 字符串原文，不在驱动层解码——
 * 是否合法、按哪个 schema 校验由工具实现方决定（模型偶尔会给出不完整的 JSON，驱动层不替调用方做取舍）。
 */
final class AiToolCall
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $arguments,
    ) {
    }

    /** @return array{id: string, name: string, arguments: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'arguments' => $this->arguments];
    }
}
