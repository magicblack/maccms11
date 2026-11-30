<?php

declare(strict_types=1);

namespace app\common\util;

use think\Response;

/**
 * v10 `PublicApi` 家族响应信封（阶段 19L「v10 旧入口兼容」计划批次四，
 * 设计文档  第 4.1
 * 节）：`{"code":1,"msg":"...","info":{...}}`，列表形态 `info` 内层是
 * `offset`/`limit`/`total`/`rows`，详情/操作形态 `info` 直接是一个对象或
 * 省略。与 (a) 类 `Provide` 家族（`page`/`pagecount`/`list`）是两套不同的
 * v10 协议方言，不能共用同一个渲染帮助类（第 4.1 节已核对形状差异）。
 * 错误 code 一律照 v10 字面量，不进 `ErrorCode` 枚举（同 19L-2 Receive 的
 * 既定豁免，设计文档批次三）。
 */
final class LegacyApiEnvelope
{
    /**
     * @param mixed $info
     */
    public static function ok(mixed $info = null, string $msg = ''): Response
    {
        $payload = ['code' => 1, 'msg' => $msg];
        if ($info !== null) {
            $payload['info'] = $info;
        }

        return self::json($payload);
    }

    public static function fail(int $code, string $msg): Response
    {
        return self::json(['code' => $code, 'msg' => $msg]);
    }

    /**
     * @param array<int, mixed> $rows
     */
    public static function paginated(int $offset, int $limit, int $total, array $rows, string $msg = ''): Response
    {
        return self::json([
            'code' => 1,
            'msg'  => $msg,
            'info' => [
                'offset' => $offset,
                'limit'  => $limit,
                'total'  => $total,
                'rows'   => $rows,
            ],
        ]);
    }

    /**
     * `api.publicapi.status` 关闭时的纯文本输出（同 v10
     * `PublicApi::check_config()` 第一段 `echo 'closed'; die;`）。
     */
    public static function closed(): Response
    {
        return Response::create('closed', 'html')->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * IP 白名单拒绝时的纯文本输出（同 v10 `checkDomainAuth()` 的
     * `echo lang('api/auth_err'); exit;`——v10 是给外部机器解析的协议
     * 常量文案，不是面向人的多语言 UI 文案，本类不接入 i18n，同批次二
     * `LegacyProvideService`/批次三 `LegacyReceiveService` 的既定处理）。
     */
    public static function authError(): Response
    {
        return Response::create('域名未授权', 'html')->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * `ajax_upgrade_data`/`upgrade_order_create` 两个动作专用（阶段 19L
     * 批次四返工核实）——v10 `application/api/controller/User.php` 这
     * 两个方法字面量是 `{"code":1,"msg":"...","data":{...}}`，键名是
     * `data` 不是 `info`，是 v10 `User` 控制器 30 个公开动作里仅有的两个
     * 例外（其余全部走 `info`，见 v10 源码逐行核对）。
     *
     * @param mixed $data
     */
    public static function dataEnvelope(int $code, string $msg, mixed $data = null): Response
    {
        $payload = ['code' => $code, 'msg' => $msg];
        if ($data !== null) {
            $payload['data'] = $data;
        }

        return self::json($payload);
    }

    /**
     * 原样输出一个 v10 响应数组（阶段 19L 批次五：G1 控制器除了
     * `{code,msg,info}` 还有 `{code,msg,data}`、`model->listData()` 的
     * `{code,msg,page,pagecount,limit,total,list}`、`Live::get_category()` 的
     * `{code,msg,list}` 等多种顶层形状，逐动作照抄，不强行归一）。
     * `$unescapedSlashes` 对应 v10 `Config` 控制器的
     * `->options(['json_encode_param' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE])`。
     *
     * @param array<string, mixed> $payload
     */
    public static function raw(array $payload, bool $unescapedSlashes = false): Response
    {
        $response = self::json($payload);
        if ($unescapedSlashes) {
            $response->options(['json_encode_param' => JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE]);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload): Response
    {
        return Response::create($payload, 'json');
    }
}
