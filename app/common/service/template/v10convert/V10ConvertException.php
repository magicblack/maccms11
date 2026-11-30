<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

use RuntimeException;

/**
 * v10 模板里遇到转换器不支持（或出于安全不允许）的写法。消息是给站长看的中文原因，会进转换报告。
 */
final class V10ConvertException extends RuntimeException
{
    /** 因为调用了名单外函数而失败时的函数名（小写），报告据此给替代写法。 */
    public ?string $function = null;

    public static function forbiddenFunction(string $name): self
    {
        $e           = new self('函数 ' . $name . '() 不在允许名单内（v11 模板不能调用任意 PHP 函数）');
        $e->function = strtolower(ltrim($name, '\\'));

        return $e;
    }

    /**
     * 报告里这一处的手改指引。
     *
     * @return list<string>
     */
    public function guide(): array
    {
        return $this->function !== null ? [V10ManualGuide::forFunction($this->function)] : [V10ManualGuide::OTHER_GENERAL];
    }
}
