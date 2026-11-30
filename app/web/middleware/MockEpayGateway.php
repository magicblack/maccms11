<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\service\ConfigService;
use app\common\service\trade\OrderService;
use app\Request;
use Closure;
use think\Response;

/**
 * 本地易支付模拟收银台（仅供 theme-lulu 开发测试）。
 *
 * 不走真实第三方；只在 config.pay.epay_gateway_url 指向本站
 * `/index.php/mockpay/` 时生效。确认付款后按彩虹易支付协议验签入账。
 */
final class MockEpayGateway
{
    private const PATH_SUFFIX  = 'index.php/mockpay/submit.php';
    private const GATEWAY_MARK = '/index.php/mockpay/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly OrderService $orderService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        if ($path !== self::PATH_SUFFIX && !str_ends_with($path, '/' . self::PATH_SUFFIX)) {
            return $next($request);
        }

        $pay     = $this->configService->get('pay');
        $gateway = rtrim((string) ($pay['epay_gateway_url'] ?? ''), '/');
        if (!str_contains($gateway . '/', self::GATEWAY_MARK)) {
            return Response::create('模拟支付未启用。', 'html', 404);
        }

        $params = $this->incoming($request);
        $action = (string) ($params['_mock_action'] ?? 'show');
        unset($params['_mock_action']);

        $error = $this->validateCheckout($params, $pay);
        if ($error !== null) {
            return $this->page('参数无效', $this->escape($error), null, 400);
        }

        if ($action === 'cancel') {
            $back = $this->luluUrl('/user/buy');

            return redirect($back);
        }

        if ($action === 'confirm' && $request->method() === 'POST') {
            return $this->confirm($params);
        }

        return $this->checkoutPage($params);
    }

    /**
     * @param array<string, string> $params
     */
    private function confirm(array $params): Response
    {
        $notify = [
            'pid'          => $params['pid'],
            'trade_no'     => 'MOCK' . date('YmdHis') . substr(md5($params['out_trade_no']), 0, 8),
            'out_trade_no' => $params['out_trade_no'],
            'name'         => $params['name'],
            'money'        => $params['money'],
            'trade_status' => 'TRADE_SUCCESS',
        ];
        if (($params['type'] ?? '') !== '') {
            $notify['type'] = $params['type'];
        }

        $pay                 = $this->configService->get('pay');
        $notify['sign']      = $this->sign($notify, (string) $pay['epay_secret']);
        $notify['sign_type'] = 'MD5';
        $raw                 = http_build_query($notify);

        $ack      = $this->deliverNotify((string) $params['notify_url'], $raw);
        $credited = strtolower(trim($ack)) === 'success';
        if (!$credited) {
            $direct   = $this->orderService->handleNotify('epay', $raw, '127.0.0.1');
            $ack      = (string) $direct['ack'];
            $credited = strtolower(trim($ack)) === 'success';
        }

        if (!$credited) {
            return $this->page(
                '模拟支付未入账',
                '网关回调没有返回 success。回执：' . $this->escape($ack !== '' ? $ack : '空'),
                $this->luluUrl('/user/buy'),
                502,
            );
        }

        $orders = $this->luluUrl('/user/orders');

        return $this->page(
            '模拟支付已完成',
            '金币已按回调写入当前订单对应的会员账号。这是本地测试通道，不是真实付款。',
            $orders,
            200,
            $orders,
        );
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $pay
     */
    private function validateCheckout(array $params, array $pay): ?string
    {
        foreach (['pid', 'notify_url', 'out_trade_no', 'name', 'money', 'sign'] as $key) {
            if (!isset($params[$key]) || $params[$key] === '') {
                return '缺少字段 ' . $key;
            }
        }
        if ($params['pid'] !== (string) $pay['epay_app_id']) {
            return '商户号不匹配';
        }
        if (!$this->verify($params, (string) $pay['epay_secret'])) {
            return '签名无效';
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function incoming(Request $request): array
    {
        $merged = array_merge((array) $request->get(), (array) $request->post());
        $out    = [];
        foreach ($merged as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value) || is_float($value))) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    private function deliverNotify(string $notifyUrl, string $raw): string
    {
        $host = (string) (parse_url($notifyUrl, PHP_URL_HOST) ?? '');
        if ($host !== '' && !str_ends_with($host, '.localhost') && $host !== '127.0.0.1' && $host !== 'localhost') {
            return 'blocked-remote-notify';
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => $raw,
                'timeout'       => 10,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
            ],
        ]);
        $body = @file_get_contents($notifyUrl, false, $ctx);
        if (!is_string($body)) {
            return '';
        }

        return $body;
    }

    /**
     * @param array<string, string> $params
     */
    private function checkoutPage(array $params): Response
    {
        $money  = $this->escape($params['money']);
        $order  = $this->escape($params['out_trade_no']);
        $name   = $this->escape($params['name']);
        $hidden = '';
        foreach ($params as $key => $value) {
            $hidden .= '<input type="hidden" name="' . $this->escape($key) . '" value="' . $this->escape($value) . '">';
        }

        $body = <<<HTML
<p class="hint">这是本地模拟收银台，确认后会给订单对应的会员入账金币，不会产生真实付款。</p>
<dl>
<dt>订单号</dt><dd>{$order}</dd>
<dt>商品</dt><dd>{$name}</dd>
<dt>金额</dt><dd>{$money} 元</dd>
</dl>
<form method="post">
{$hidden}
<button type="submit" name="_mock_action" value="confirm">确认付款</button>
<button type="submit" name="_mock_action" value="cancel" formnovalidate>取消</button>
</form>
HTML;

        return $this->page('模拟支付（本地测试）', $body, null, 200);
    }

    private function page(string $title, string $body, ?string $next, int $status, ?string $redirect = null): Response
    {
        $safeTitle = $this->escape($title);
        $link      = '';
        if ($next !== null) {
            $href = $this->escape($next);
            $link = '<p><a href="' . $href . '">返回订单页</a></p>';
        }
        $meta = $redirect !== null
            ? '<meta http-equiv="refresh" content="2;url=' . $this->escape($redirect) . '">'
            : '';
        $html = <<<HTML
<!DOCTYPE html>
<html lang="zh-Hans">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
{$meta}
<title>{$safeTitle}</title>
<style>
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Helvetica Neue",sans-serif;background:#0c0e15;color:#f3f4f6;}
main{max-width:26rem;margin:12vh auto 0;padding:1.5rem 1.25rem;background:#161a24;border-radius:16px;}
h1{margin:0 0 .75rem;font-size:1.15rem;}
.hint,.sub{color:#9ca3af;font-size:.9rem;line-height:1.55;}
dl{margin:1rem 0;display:grid;grid-template-columns:4.5rem 1fr;gap:.4rem 0;}
dt{color:#9ca3af;}dd{margin:0;word-break:break-all;}
form{display:flex;gap:.75rem;margin-top:1.25rem;}
button{flex:1;height:2.6rem;border:0;border-radius:999px;font-size:.95rem;cursor:pointer;}
button[value="confirm"]{background:#f43f5e;color:#fff;}
button[value="cancel"]{background:#2a3040;color:#e5e7eb;}
a{color:#93c5fd;}
</style>
</head>
<body>
<main>
<h1>{$safeTitle}</h1>
{$body}
{$link}
</main>
</body>
</html>
HTML;

        return Response::create($html, 'html', $status);
    }

    private function luluUrl(string $path): string
    {
        // 跟当前请求同源，禁止写死预览主机名
        $req  = request();
        $root = rtrim($req->domain() . $req->rootUrl(), '/');

        return $root . $path;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, string> $params
     */
    private function sign(array $params, string $secret): string
    {
        return md5($this->signContent($params) . $secret);
    }

    /**
     * @param array<string, string> $params
     */
    private function verify(array $params, string $secret): bool
    {
        $sign = $params['sign'] ?? '';
        if ($sign === '' || $secret === '') {
            return false;
        }

        return hash_equals($this->sign($params, $secret), $sign);
    }

    /**
     * @param array<string, string> $params
     */
    private function signContent(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === '') {
                continue;
            }
            $pairs[] = $key . '=' . $value;
        }

        return implode('&', $pairs);
    }
}
