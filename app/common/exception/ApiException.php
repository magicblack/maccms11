<?php

declare(strict_types=1);

namespace app\common\exception;

use app\common\enum\ErrorCode;
use RuntimeException;

/**
 * 业务侧可预期的失败（鉴权失败、权限不足、限流等）。
 * app\ExceptionHandle::render() 据此直接组装失败信封，不当作系统异常上报。
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, string> $headers 需要附加到响应上的额外响应头
     *        （如 429 时的 `Retry-After`），由 app\ExceptionHandle 读取。
     * @param string|null           $field   校验失败的字段（点分路径，如 `ads.vod_w.content`，），
     *        失败信封据此输出可选键 `field`；未知时为 null。
     */
    public function __construct(
        private readonly ErrorCode $errorCode,
        private readonly ?string $override = null,
        private readonly array $headers = [],
        private readonly ?string $field = null,
    ) {
        parent::__construct($override ?? $errorCode->value);
    }

    public function code(): ErrorCode
    {
        return $this->errorCode;
    }

    /**
     * 显式指定的、已本地化的展示文案；未指定时返回 null，
     * 调用方应回退到 `lang($code->messageKey())`。
     */
    public function overrideMessage(): ?string
    {
        return $this->override;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function field(): ?string
    {
        return $this->field;
    }

    /** 同一异常补上字段（保留错误码、文案与响应头），用于外层在出错时才知道字段路径的场景。 */
    public function withField(string $field): self
    {
        return new self($this->errorCode, $this->override, $this->headers, $field);
    }
}
