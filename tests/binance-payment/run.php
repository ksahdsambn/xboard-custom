<?php
require __DIR__ . '/harness.php';

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Plugin\BinancePayment\Plugin;
use Plugin\BinancePayment\Services\BinancePayClient;
use Plugin\BinancePayment\Services\WebhookVerifier;

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }

// 1. request signature
$sig = BinancePayClient::sign('1700000000000', 'abc', '{"a":1}', 'secret');
check('hmac-sha512 upper hex', $sig === strtoupper(hash_hmac('sha512', "1700000000000\nabc\n{\"a\":1}\n", 'secret')) && strlen($sig) === 128);
check('nonce is 32 letters', (bool) preg_match('/^[A-Za-z]{32}$/', BinancePayClient::nonce()));

// 2. client headers + error handling via transport
$captured = null;
$client = new BinancePayClient('KEY', 'SECRET', 'https://bpay.binanceapi.com', function ($url, $headers, $body) use (&$captured) {
    $captured = compact('url', 'headers', 'body');
    return [200, json_encode(['status' => 'SUCCESS', 'code' => '000000', 'data' => ['checkoutUrl' => 'https://pay.binance.com/x']])];
});
$client->createOrder(['merchantTradeNo' => 'T1']);
check('create order path', $captured['url'] === 'https://bpay.binanceapi.com/binancepay/openapi/v3/order');
check('headers include certificate sn', in_array('BinancePay-Certificate-SN: KEY', $captured['headers'], true));
$bad = new BinancePayClient('KEY', 'SECRET', 'https://x', fn() => [200, json_encode(['status' => 'FAIL', 'code' => '400002', 'errorMessage' => 'bad sig'])]);
try { $bad->queryOrder('T1'); check('FAIL status throws', false); } catch (\Throwable $e) { check('FAIL status throws', str_contains($e->getMessage(), '400002')); }

// 3. RSA webhook verification
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($res, $priv);
$pub = openssl_pkey_get_details($res)['key'];
$serial = 'F31065629063153EF6476244DFB6872E';
$body = json_encode(['bizType' => 'PAY', 'bizId' => 29383937493038367, 'bizIdStr' => '29383937493038367', 'bizStatus' => 'PAY_SUCCESS',
    'data' => json_encode(['merchantTradeNo' => 'T20240101', 'totalFee' => 10.5, 'currency' => 'USDT', 'transactionId' => 'TX1', 'passThroughInfo' => '1050:USD'])]);
$ts = (string) (time() * 1000); $nonce = BinancePayClient::nonce();
openssl_sign("$ts\n$nonce\n$body\n", $raw, $priv, OPENSSL_ALGO_SHA256);
$headers = ['binancepay-timestamp' => $ts, 'binancepay-nonce' => $nonce, 'binancepay-signature-new' => base64_encode($raw), 'binancepay-certificate-sn-new' => $serial,
    'binancepay-signature' => 'bogus', 'binancepay-certificate-sn' => 'x'];

$fetches = 0;
$certClient = new BinancePayClient('KEY', 'SECRET', 'https://x', function () use (&$fetches, $serial, $pub) {
    $fetches++;
    return [200, json_encode(['status' => 'SUCCESS', 'code' => '000000', 'data' => [['certSerial' => $serial, 'certPublic' => $pub]]])];
});
$v = new WebhookVerifier($certClient, 'scope');
check('valid new signature accepted', $v->verify($body, $headers));
check('cert cached (1 fetch)', $fetches === 1 && $v->verify($body, $headers) && $fetches === 1);
check('tampered body rejected', !$v->verify($body . ' ', $headers));
$h2 = $headers; $h2['binancepay-signature-new'] = base64_encode('nope');
check('bad new signature rejected without legacy fallback', !$v->verify($body, $h2));
$h3 = $headers; $h3['binancepay-certificate-sn-new'] = 'UNKNOWN';
$before = $fetches;
check('unknown serial rejected', !$v->verify($body, $h3));
check('unknown serial cooldown prevents refetch', $fetches === $before);
check('missing signature rejected', !$v->verify($body, ['binancepay-timestamp' => $ts, 'binancepay-nonce' => $nonce]));

// 4. Plugin end-to-end (cache pre-seeded so no network)
$plugin = new Plugin('binance_payment');
$plugin->setConfig(['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'USD', 'verify_with_query' => 'no']);
Cache::put('binance_pay:certs:new:' . sha1('KEY'), ['at' => time(), 'certs' => [$serial => $pub]]);
$params = ['__request_content' => $body, '__request_headers' => $headers];
$ins = $plugin->inspectNotification($params);
check('inspect paid outcome', $ins['ok'] && $ins['outcome'] === 'paid' && $ins['trade_no'] === 'T20240101' && $ins['callback_no'] === 'TX1');
check('inspect rejects forged', !$plugin->inspectNotification(['__request_content' => $body, '__request_headers' => array_merge($headers, ['binancepay-nonce' => 'zzz'])])['ok']);

$o = new Order(); $o->total_amount = 1000; $o->handling_amount = 50; Order::$rows['T20240101'] = $o;
$res = $plugin->notify($params);
check('notify returns trade_no/callback_no', is_array($res) && $res['trade_no'] === 'T20240101' && $res['callback_no'] === 'TX1' && str_contains($res['custom_result'], 'SUCCESS'));
check('inspect amount is fiat cents from passThroughInfo', $ins['amount'] === 1050 && $ins['currency'] === 'USD');
$o->total_amount = 2000;
check('notify rejects amount mismatch', $plugin->notify($params) === false);
$o->total_amount = 1000;

// query confirmation path
class QueryPlugin extends Plugin {
    public array $reply = [];
    protected function client(): BinancePayClient {
        return new BinancePayClient('KEY', 'SECRET', 'https://x', fn() => [200, json_encode(['status' => 'SUCCESS', 'code' => '000000', 'data' => $this->reply])]);
    }
}
$qp = new QueryPlugin('binance_payment');
$qp->setConfig(['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'USD', 'verify_with_query' => 'yes']);
$qp->reply = ['status' => 'PAID', 'merchantTradeNo' => 'T20240101', 'prepayId' => '29383937493038367', 'passThroughInfo' => '1050:USD'];
check('query PAID confirms', is_array($qp->notify($params)));
$qp->reply['status'] = 'PENDING';
$rej = $qp->notify($params);
check('query not PAID rejects with 422', is_array($rej) && ($rej[1] ?? 0) === 422);
$qp->reply = ['status' => 'PAID', 'merchantTradeNo' => 'T20240101', 'prepayId' => '999', 'passThroughInfo' => '1050:USD'];
check('query prepayId mismatch rejects', $qp->inspectNotification($params)['ok'] === false);
$qp->reply = ['status' => 'PAID', 'merchantTradeNo' => 'T20240101', 'prepayId' => '29383937493038367', 'passThroughInfo' => '1:USD'];
check('query passThrough mismatch rejects', $qp->inspectNotification($params)['ok'] === false);

$nested = array_map(fn($v) => [$v], $headers);
$insNested = $plugin->inspectNotification(['__request_content' => $body, '__request_headers' => $nested]);
check('symfony-style nested headers (WalletCenter path) verify', $insNested['ok'] === true && $insNested['outcome'] === 'paid');
$o->status = 3;
check('already-processed order acked idempotently', is_string($plugin->notify($params)));
$r = $plugin->notify(['__request_content' => '', '__request_headers' => []]);
check('empty webhook rejected with 400', is_array($r) && $r[1] === 400);

// 5. order creation (v3 contract), checkout reuse, duplicate merchantTradeNo, crypto pricing
class FakeApiPlugin extends Plugin {
    public array $calls = [];
    public array $replies = [];
    protected function client(): BinancePayClient {
        return new BinancePayClient('KEY', 'SECRET', 'https://x', function ($url, $headers, $body) {
            $path = parse_url($url, PHP_URL_PATH);
            $this->calls[] = [$path, json_decode($body, true)];
            $reply = array_shift($this->replies[$path]) ?? ['status' => 'SUCCESS', 'code' => '000000', 'data' => []];
            return [200, json_encode($reply)];
        });
    }
    public function paths(): array { return array_column($this->calls, 0); }
}
$okCreate = fn ($u) => ['status' => 'SUCCESS', 'code' => '000000', 'data' => ['checkoutUrl' => $u]];
$orderIn = ['trade_no' => '2026120618000012345612345', 'total_amount' => 1050, 'return_url' => 'https://s.example/#/order/2026120618000012345612345', 'notify_url' => 'https://s.example/api/v1/guest/payment/notify/BinancePay/u'];
Cache::$s = [];
$fp = new FakeApiPlugin('binance_payment');
$fp->setConfig(['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'USD']);
$fp->replies[BinancePayClient::PATH_CREATE_ORDER] = [$okCreate('https://pay.binance.com/c1')];
$r1 = $fp->pay($orderIn);
$sent = $fp->calls[0][1];
check('create order sends required description', is_string($sent['description'] ?? null) && $sent['description'] !== '');
check('create order uses fiatAmount/fiatCurrency for fiat sites', $sent['fiatCurrency'] === 'USD' && abs($sent['fiatAmount'] - 10.5) < 1e-9 && !isset($sent['currency']));
check('first attempt uses trade_no as merchantTradeNo', $sent['merchantTradeNo'] === $orderIn['trade_no']);
check('passThroughInfo carries cents, currency and trade_no', $sent['passThroughInfo'] === '1050:USD:' . $orderIn['trade_no']);
$r2 = $fp->pay($orderIn);
check('re-clicking pay reuses the open checkout (no 2nd create)', $r2['data'] === 'https://pay.binance.com/c1' && count($fp->calls) === 1);

$fp->replies[BinancePayClient::PATH_CREATE_ORDER] = [$okCreate('https://pay.binance.com/c2')];
$r3 = $fp->pay(array_merge($orderIn, ['total_amount' => 1100]));
$paths = $fp->paths();
$mtn = $fp->calls[count($fp->calls) - 1][1]['merchantTradeNo'];
check('amount change closes previous checkout', in_array(BinancePayClient::PATH_CLOSE_ORDER, $paths, true));
check('amount change creates suffixed merchantTradeNo <= 32 alnum', $r3['data'] === 'https://pay.binance.com/c2' && str_starts_with($mtn, $orderIn['trade_no'] . 'R') && preg_match('/^[A-Za-z0-9]{1,32}$/', $mtn) === 1);

Cache::$s = [];
$fp = new FakeApiPlugin('binance_payment');
$fp->setConfig(['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'USD']);
$fp->replies[BinancePayClient::PATH_CREATE_ORDER] = [
    ['status' => 'FAIL', 'code' => '400201', 'errorMessage' => 'merchantTradeNo is invalid or duplicated'],
    $okCreate('https://pay.binance.com/c3'),
];
$r4 = $fp->pay($orderIn);
check('400201 on first attempt: close old + retry with suffix', $r4['data'] === 'https://pay.binance.com/c3'
    && $fp->paths() === [BinancePayClient::PATH_CREATE_ORDER, BinancePayClient::PATH_CLOSE_ORDER, BinancePayClient::PATH_CREATE_ORDER]
    && $fp->calls[2][1]['merchantTradeNo'] !== $orderIn['trade_no']);
$fp->replies[BinancePayClient::PATH_CREATE_ORDER] = [['status' => 'FAIL', 'code' => '400002', 'errorMessage' => 'bad sig']];
Cache::$s = [];
try { $fp->pay($orderIn); check('other API errors still throw', false); } catch (\Throwable $e) { check('other API errors still throw', str_contains($e->getMessage(), '400002')); }

Cache::$s = [];
$fp = new FakeApiPlugin('binance_payment');
$fp->setConfig(['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'usdt']);
$fp->replies[BinancePayClient::PATH_CREATE_ORDER] = [$okCreate('https://pay.binance.com/c5')];
$fp->pay($orderIn);
$sent = $fp->calls[0][1];
check('USDT pricing uses currency/orderAmount', $sent['currency'] === 'USDT' && abs($sent['orderAmount'] - 10.5) < 1e-9 && !isset($sent['fiatCurrency']) && $sent['passThroughInfo'] === '1050:USDT:' . $orderIn['trade_no']);

// 6. webhook for a suffixed retry maps back to the Xboard trade_no; query uses Binance's merchantTradeNo
$signed = function (array $data) use ($priv, $serial) {
    $body = json_encode(['bizType' => 'PAY', 'bizIdStr' => '555', 'bizId' => 555, 'bizStatus' => 'PAY_SUCCESS', 'data' => json_encode($data)]);
    $ts = (string) (time() * 1000); $nonce = BinancePayClient::nonce();
    openssl_sign("$ts\n$nonce\n$body\n", $raw, $priv, OPENSSL_ALGO_SHA256);
    return ['__request_content' => $body, '__request_headers' => ['binancepay-timestamp' => $ts, 'binancepay-nonce' => $nonce, 'binancepay-signature-new' => base64_encode($raw), 'binancepay-certificate-sn-new' => $serial]];
};
Cache::put('binance_pay:certs:new:' . sha1('KEY'), ['at' => time(), 'certs' => [$serial => $pub]]);
$tn = '2026120618000012345612345';
$retryParams = $signed(['merchantTradeNo' => $tn . 'RABC123', 'transactionId' => 'TX9', 'passThroughInfo' => "1050:USD:$tn"]);
$o2 = new Order(); $o2->total_amount = 1050; Order::$rows[$tn] = $o2;
$qp->reply = ['status' => 'PAID', 'merchantTradeNo' => $tn . 'RABC123', 'prepayId' => '555', 'passThroughInfo' => "1050:USD:$tn"];
$res = $qp->notify($retryParams);
check('suffixed merchantTradeNo maps back to trade_no', is_array($res) && $res['trade_no'] === $tn && $res['callback_no'] === 'TX9');
$bad = $signed(['merchantTradeNo' => 'OTHER123RABC', 'transactionId' => 'TX9', 'passThroughInfo' => "1050:USD:$tn"]);
check('passThrough trade_no must prefix merchantTradeNo', $plugin->inspectNotification($bad)['ok'] === false);
$bad2 = $signed(['merchantTradeNo' => $tn . '9', 'transactionId' => 'TX9', 'passThroughInfo' => "1050:USD:$tn"]);
check('only the exact R<hex> retry suffix is accepted', $plugin->inspectNotification($bad2)['ok'] === false);

// 7. the live request body wins over caller-supplied __request_* keys
$GLOBALS['__live_request'] = make_request('{"bizType":"PAY"}', ['binancepay-timestamp' => ['1'], 'binancepay-nonce' => ['n']]);
check('injected __request_content is ignored when a live body exists', $plugin->inspectNotification($params)['ok'] === false);
unset($GLOBALS['__live_request']);

// 8. payment.notify.before hook verifies once and hands off to the core notify() call
class CountingPlugin extends QueryPlugin {
    public int $queries = 0;
    protected function client(): BinancePayClient {
        return new BinancePayClient('KEY', 'SECRET', 'https://x', function () { $this->queries++; return [200, json_encode(['status' => 'SUCCESS', 'code' => '000000', 'data' => $this->reply])]; });
    }
}
$cp = new CountingPlugin('binance_payment');
$cp->boot();
$cp->reply = ['status' => 'PAID', 'merchantTradeNo' => $tn . 'RABC123', 'prepayId' => '555', 'passThroughInfo' => "1050:USD:$tn"];
$pay = new App\Models\Payment(); $pay->config = ['api_key' => 'KEY', 'secret_key' => 'SECRET', 'fiat_currency' => 'USD', 'verify_with_query' => 'yes'];
App\Models\Payment::$row = $pay;
$live = make_request($retryParams['__request_content'], array_map(fn ($v) => [$v], $retryParams['__request_headers']), ['bizType' => 'PAY']);
$GLOBALS['__live_request'] = $live;
$o2->status = 0;
$hook = App\Services\Plugin\AbstractPlugin::$listeners['payment.notify.before'];
$intercepted = false;
try { $hook(['BinancePay', 'uuid-1', $live]); } catch (App\Services\Plugin\InterceptResponseException $e) { $intercepted = true; }
check('hook lets a verified paid webhook through to core', !$intercepted && $cp->queries === 1);
$core = clone $cp; // PaymentService clones the plugin and sets the same instance config
$core->setConfig($pay->config);
$res = $core->notify($live->input());
check('core notify reuses hook verification (no 2nd query)', is_array($res) && $res['trade_no'] === $tn && $cp->queries === 1 && $core->queries === 1);
$core->notify($live->input());
check('handoff is one-shot', $core->queries === 2);
App\Models\Payment::$row = null;
try { $hook(['BinancePay', 'uuid-1', $live]); $blocked = false; } catch (App\Services\Plugin\InterceptResponseException $e) { $blocked = $e->response[1] === 400; }
check('hook rejects unknown/disabled payment uuid', $blocked);
unset($GLOBALS['__live_request']);

exit($fail ? 1 : 0);
