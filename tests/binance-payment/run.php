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

exit($fail ? 1 : 0);
