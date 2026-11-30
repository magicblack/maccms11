<?php

declare(strict_types=1);

namespace app\common\util;

use think\Request;
use think\Response;

/**
 * v10 前台控制器的 `$this->error($msg)`（ThinkPHP 5.0 `traits/controller/Jump.php::error()`，）：HTTP 200；
 * AJAX 请求（`X-Requested-With: XMLHttpRequest`，或参数 `_ajax` 为真，`Request::isAjax()`）输出
 * JSON `{"code":0,"msg":…,"data":"","url":"","wait":3}`，否则输出 `thinkphp/tpl/dispatch_jump.tpl` 跳转页（`url` = `javascript:history.back(-1);`）。
 * 跳转页正文照抄 v10 模板（标题与「页面自动跳转」文案 v10 本来就没有多语言）；`msg` 经 `strip_tags()`，同模板。
 */
final class LegacyJumpPage
{
    private const WAIT = 3;

    private function __construct()
    {
    }

    /** `$url` 为空时同 v10 `error($msg)`：JSON `url` 为空、跳转页回到上一页；给出时同 `error($msg, $url)`。 */
    public static function error(Request $request, string $msg, string $url = ''): Response
    {
        if (self::isAjax($request)) {
            return Response::create(['code' => 0, 'msg' => $msg, 'data' => '', 'url' => $url, 'wait' => self::WAIT], 'json');
        }

        return Response::create(self::html(false, $msg, $url === '' ? 'javascript:history.back(-1);' : $url), 'html');
    }

    /**
     * v10 `$this->success($msg)`（`Jump::success()`，）：`url` 取 `Referer`，没有则为空串；AJAX 输出
     * JSON `{"code":1,…}`，否则同一张跳转页，图标 `:)`。
     */
    public static function success(Request $request, string $msg): Response
    {
        $referer = $request->server('HTTP_REFERER');
        $url     = is_string($referer) ? $referer : '';
        if (self::isAjax($request)) {
            return Response::create(['code' => 1, 'msg' => $msg, 'data' => '', 'url' => $url, 'wait' => self::WAIT], 'json');
        }

        return Response::create(self::html(true, $msg, $url), 'html');
    }

    /** ThinkPHP 5.0 `Request::isAjax()`：请求头，或 `var_ajax`（出厂 `_ajax`）参数为真。 */
    public static function isAjax(Request $request): bool
    {
        $header = $request->server('HTTP_X_REQUESTED_WITH', '');

        return (is_string($header) && strtolower($header) === 'xmlhttprequest') || (bool) $request->param('_ajax');
    }

    private static function html(bool $success, string $msg, string $url): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">' . "\n"
            . '<html xmlns="http://www.w3.org/1999/xhtml">' . "\n<head>\n"
            . '    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />' . "\n"
            . '    <meta name="viewport" content="width=device-width,initial-scale=1.0,minimum-scale=1.0,maximum-scale=1.0,user-scalable=no"/>' . "\n"
            . "    <title>跳转提示</title>\n"
            . '    <style type="text/css">' . "\n"
            . "        *{ padding: 0; margin: 0; }\n"
            . '        body{ background: #fff; font-family: "Microsoft Yahei","Helvetica Neue",Helvetica,Arial,sans-serif; color: #333; font-size: 16px; }' . "\n"
            . "        .system-message{ padding: 24px 48px; }\n"
            . "        .system-message h1{ font-size: 100px; font-weight: normal; line-height: 120px; margin-bottom: 12px; }\n"
            . "        .system-message .jump{ padding-top: 10px; }\n"
            . "        .system-message .jump a{ color: #333; }\n"
            . "        .system-message .success,.system-message .error{ line-height: 1.8em; font-size: 36px; }\n"
            . "        .system-message .detail{ font-size: 12px; line-height: 20px; margin-top: 12px; display: none; }\n"
            . "    </style>\n</head>\n<body>\n"
            . '    <div class="system-message">' . "\n"
            . '            <h1>' . ($success ? ':)' : ':(') . "</h1>\n"
            . '            <p class="' . ($success ? 'success' : 'error') . '">' . $e(strip_tags($msg)) . "</p>\n"
            . '        <p class="detail"></p>' . "\n"
            . '        <p class="jump">' . "\n"
            . '            页面自动 <a id="href" href="' . $e($url) . '">跳转</a> 等待时间： <b id="wait">' . self::WAIT . "</b>\n"
            . "        </p>\n    </div>\n"
            . '    <script type="text/javascript">' . "\n"
            . "        (function(){\n"
            . "            var wait = document.getElementById('wait'),\n"
            . "                href = document.getElementById('href').href;\n"
            . "            var interval = setInterval(function(){\n"
            . "                var time = --wait.innerHTML;\n"
            . "                if(time <= 0) {\n"
            . "                    location.href = href;\n"
            . "                    clearInterval(interval);\n"
            . "                };\n"
            . "            }, 1000);\n"
            . "        })();\n"
            . "    </script>\n</body>\n</html>";
    }
}
