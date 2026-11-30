<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use Throwable;

final class BoundedProcFileReader implements ProcFileReader
{
    private const MAX_BYTES = 4194304;

    public function read(string $path): ?string
    {
        $stream = null;
        try {
            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                return null;
            }
            $content = stream_get_contents($stream, self::MAX_BYTES + 1);
            if ($content === false || strlen($content) > self::MAX_BYTES
                                   || preg_match('//u', $content) !== 1
                                   || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $content) === 1) {
                return null;
            }

            return $content;
        } catch (Throwable) {
            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
