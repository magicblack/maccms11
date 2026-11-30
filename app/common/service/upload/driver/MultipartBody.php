<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

/**
 * 上传驱动用的 multipart/form-data 请求体：v10 驱动用 curl 的数组 POSTFIELDS / `CURLFile`，
 * v11 出站一律走 `SafeHttpClient`（只收字符串请求体），在这里拼好。
 */
final class MultipartBody
{
    /**
     * @param array<string, string>                                        $fields 普通字段
     * @param array<string, array{filename: string, mime: string, bytes: string}> $files  文件字段
     *
     * @return array{0: string, 1: string} [Content-Type 头的值, 请求体]
     */
    public static function build(array $fields, array $files = []): array
    {
        $boundary = 'cmsai' . bin2hex(random_bytes(12));
        $body     = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $name => $file) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"" . addcslashes($file['filename'], "\"\\") . "\"\r\n"
                . 'Content-Type: ' . ($file['mime'] === '' ? 'application/octet-stream' : $file['mime']) . "\r\n\r\n{$file['bytes']}\r\n";
        }

        return ['multipart/form-data; boundary=' . $boundary, $body . "--{$boundary}--\r\n"];
    }
}
