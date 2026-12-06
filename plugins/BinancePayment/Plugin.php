<?php

namespace Plugin\BinancePayment;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Plugin\BinancePayment\Services\BinancePayApiException;
use Plugin\BinancePayment\Services\BinancePayClient;
use Plugin\BinancePayment\Services\WebhookVerifier;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public const METHOD = 'BinancePay';
    private const DEFAULT_EXPIRE_MINUTES = 60;
    private const MIN_EXPIRE_MINUTES = 5;
    private const MAX_EXPIRE_MINUTES = 1440;
    private const ACK = '{"returnCode":"SUCCESS","returnMessage":null}';
    /** Stablecoins priced 1:1 with the site currency are sent as currency/orderAmount instead of fiat. */
    private const CRYPTO_ORDER_CURRENCIES = ['USDT', 'USDC'];
    private const REUSE_MARGIN_SECONDS = 120;
    private const HANDOFF_TTL_SECONDS = 30;

    /**
     * The payment.notify.before hook fully verifies a webhook (signature + Query API). The core
     * PaymentController then calls notify() again for the same request; this one-shot handoff lets
     * that second call reuse the result instead of hitting the certificate/query APIs twice.
     */
    private static ?array $handoff = null;
    private ?array $lastInspection = null;

    public function boot(): void
    {
        $this->filter('available_payment_methods', function (array $methods): array {
            if ($this->getConfig('enabled', true)) {
                $methods[self::METHOD] = [
                    'name' => $this->getConfig('display_name', 'Binance Pay'),
                    'icon' => $this->getConfig('icon', 'Binance Pay'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin',
                ];
            }

            return $methods;
        });

        $this->listen('payment.notify.before', function ($payload): void {
            if (!is_array($payload) || count($payload) < 3) {
                return;
            }

            [$method, $uuid, $request] = $payload;
            if ($method !== self::METHOD) {
                return;
            }

            $payment = Payment::where('uuid', $uuid)
                ->where('payment', self::METHOD)
                ->first();

            if (!$payment || !$payment->enable) {
                $this->intercept(response('gate is not enable', 400));
            }

            $originalConfig = $this->getConfig();
            $this->setConfig($this->normalizePaymentConfig($payment));

            try {
                $params = is_object($request) ? $request->input() : [];
                if (is_object($request)) {
                    $params['__request_content'] = (string) $request->getContent();
                    $params['__request_headers'] = $this->flattenHeaders($request->headers->all());
                }

                $verify = $this->notify($params);
                if (!$verify) {
                    HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                    $this->intercept(response('verify error', 422));
                }

                if (!is_array($verify)) {
                    $this->intercept($verify);
                }

                $tradeNo = trim((string) ($verify['trade_no'] ?? ''));
                $order = $tradeNo !== ''
                    ? Order::where('trade_no', $tradeNo)->first()
                    : null;

                if (!$order) {
                    $this->intercept($verify['custom_result'] ?? self::ACK);
                }

                self::$handoff = $this->lastInspection !== null
                    ? $this->lastInspection + ['at' => time()]
                    : null;
            } catch (\App\Services\Plugin\InterceptResponseException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::error($e);
                $this->intercept(response('fail', 500));
            } finally {
                $this->setConfig($originalConfig);
            }
        }, 5);
    }

    public function form(): array
    {
        return [
            'api_key' => [
                'label' => 'API Key (Certificate SN)',
                'type' => 'string',
                'required' => true,
                'description' => 'API identity key created in the Binance Merchant Admin Portal (Developers > API Management).',
            ],
            'secret_key' => [
                'label' => 'API Secret Key',
                'type' => 'string',
                'required' => true,
                'description' => 'API secret key paired with the API key. Used for HMAC-SHA512 request signing.',
            ],
            'fiat_currency' => [
                'label' => 'Fiat Currency',
                'type' => 'string',
                'required' => true,
                'default' => strtoupper((string) admin_setting('currency', 'USD')),
                'description' => 'Currency of your site prices (ISO code, e.g. USD). Binance converts it to USDT/USDC at checkout. Use USDT or USDC to bill 1:1 in that stablecoin.',
            ],
            'support_pay_currency' => [
                'label' => 'Allowed Pay Currencies',
                'type' => 'string',
                'default' => '',
                'description' => 'Optional comma separated crypto whitelist, for example USDT,USDC. Empty allows all.',
            ],
            'order_name' => [
                'label' => 'Order Name',
                'type' => 'string',
                'default' => (string) admin_setting('app_name', 'Xboard') . ' Subscription',
                'description' => 'Goods name shown on the Binance checkout page (no emoji or special characters).',
            ],
            'goods_category' => [
                'label' => 'Goods Category Code',
                'type' => 'string',
                'default' => 'Z000',
                'description' => 'Binance goods category code. Z000 = Others, 6000 = Game & Recharge.',
            ],
            'expire_minutes' => [
                'label' => 'Order Expiry (minutes)',
                'type' => 'string',
                'default' => (string) self::DEFAULT_EXPIRE_MINUTES,
                'description' => 'How long the Binance order stays payable (5 - 1440).',
            ],
            'verify_with_query' => [
                'label' => 'Confirm Paid via Query API (yes/no)',
                'type' => 'string',
                'default' => 'yes',
                'description' => 'Recommended. After a verified webhook, also call the Query Order API before crediting the order.',
            ],
            'api_host' => [
                'label' => 'API Host',
                'type' => 'string',
                'default' => BinancePayClient::DEFAULT_HOST,
                'description' => 'Binance Pay API host. Keep the default unless Binance instructs otherwise.',
            ],
        ];
    }

    public function pay($order): array
    {
        $tradeNo = trim((string) ($order['trade_no'] ?? ''));
        $totalAmount = (int) ($order['total_amount'] ?? 0);
        $returnUrl = trim((string) ($order['return_url'] ?? ''));
        $notifyUrl = trim((string) ($order['notify_url'] ?? ''));

        if (!preg_match('/^[A-Za-z0-9]{1,32}$/', $tradeNo) || $totalAmount <= 0) {
            throw new ApiException('Invalid Binance Pay order payload');
        }

        if ($returnUrl === '' || $notifyUrl === '') {
            throw new ApiException('Missing Binance Pay callback url');
        }

        $fiat = $this->getFiat();
        $amountKey = $totalAmount . ':' . $fiat;
        $cacheKey = $this->checkoutCacheKey($tradeNo);
        $cached = Cache::get($cacheKey);
        $cached = is_array($cached) ? $cached : null;

        // Re-clicking "pay" reuses the open checkout instead of creating a second payable Binance order.
        if (
            $cached
            && ($cached['amount_key'] ?? '') === $amountKey
            && (int) ($cached['expires_at'] ?? 0) > time() + self::REUSE_MARGIN_SECONDS
            && is_string($cached['url'] ?? null)
        ) {
            return ['type' => 1, 'data' => $cached['url']];
        }

        // Binance rejects a reused merchantTradeNo (400201), so later attempts get a unique suffix and
        // the previous attempt is closed so it can no longer be paid.
        $merchantTradeNo = $tradeNo;
        if ($cached) {
            $this->closeQuietly((string) ($cached['merchant_trade_no'] ?? ''));
            $merchantTradeNo = $this->attemptTradeNo($tradeNo);
        }

        $expireMinutes = $this->resolveExpireMinutes();
        $goodsName = $this->resolveOrderName($order['product_name'] ?? null);
        $safeReturn = $this->limitUrl($returnUrl, 'return');
        $payload = [
            'env' => ['terminalType' => 'WEB'],
            'merchantTradeNo' => $merchantTradeNo,
            'description' => $goodsName,
            'goodsDetails' => [[
                'goodsType' => '02',
                'goodsCategory' => $this->getGoodsCategory(),
                'referenceGoodsId' => $tradeNo,
                'goodsName' => $goodsName,
            ]],
            'orderExpireTime' => ((int) round(microtime(true) * 1000)) + $expireMinutes * 60000,
            'webhookUrl' => $this->limitUrl($notifyUrl, 'notify'),
            'returnUrl' => $safeReturn,
            'cancelUrl' => $safeReturn,
            // Echoed back verbatim (and signed) in webhooks and the query API: amount in cents, currency, Xboard trade_no.
            'passThroughInfo' => $amountKey . ':' . $tradeNo,
        ];

        if (in_array($fiat, self::CRYPTO_ORDER_CURRENCIES, true)) {
            $payload['currency'] = $fiat;
            $payload['orderAmount'] = $this->toFiatAmount($totalAmount);
        } else {
            $payload['fiatCurrency'] = $fiat;
            $payload['fiatAmount'] = $this->toFiatAmount($totalAmount);
        }

        $supportPay = $this->getSupportPayCurrency();
        if ($supportPay !== null) {
            $payload['supportPayCurrency'] = $supportPay;
        }

        try {
            $response = $this->client()->createOrder($payload);
        } catch (BinancePayApiException $exception) {
            if ($exception->errorCode !== BinancePayClient::ERROR_DUPLICATE_TRADE_NO || $merchantTradeNo !== $tradeNo) {
                throw $exception;
            }
            // trade_no was used by an attempt we no longer have cached (cache flush, other node): close it, retry once.
            $this->closeQuietly($tradeNo);
            $merchantTradeNo = $this->attemptTradeNo($tradeNo);
            $payload['merchantTradeNo'] = $merchantTradeNo;
            $response = $this->client()->createOrder($payload);
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $checkoutUrl = (string) ($data['checkoutUrl'] ?? $data['universalUrl'] ?? '');
        if (!preg_match('#^https://#i', $checkoutUrl)) {
            throw new ApiException('Binance Pay checkout url is missing');
        }

        Cache::put($cacheKey, [
            'amount_key' => $amountKey,
            'url' => $checkoutUrl,
            'merchant_trade_no' => $merchantTradeNo,
            'expires_at' => time() + $expireMinutes * 60,
        ], $expireMinutes * 60);

        return [
            'type' => 1,
            'data' => $checkoutUrl,
        ];
    }

    public function inspectNotification($params = []): array
    {
        $params = is_array($params) ? $params : [];
        [$body, $headers] = $this->extractRawRequest($params);

        $key = hash('sha256', implode("\n", [
            trim((string) $this->getConfig('api_key')),
            $headers['binancepay-timestamp'] ?? '',
            $headers['binancepay-nonce'] ?? '',
            $headers['binancepay-signature-new'] ?? '',
            $headers['binancepay-signature'] ?? '',
            $body,
        ]));

        $handoff = self::$handoff;
        self::$handoff = null;
        if (is_array($handoff) && ($handoff['key'] ?? null) === $key && time() - (int) ($handoff['at'] ?? 0) <= self::HANDOFF_TTL_SECONDS) {
            $this->lastInspection = $handoff;
            unset($this->lastInspection['at']);

            return $handoff['result'];
        }

        $result = $this->inspectRaw($body, $headers);
        $this->lastInspection = ['key' => $key, 'result' => $result];

        return $result;
    }

    private function inspectRaw(string $body, array $headers): array
    {
        try {
            if ($body === '') {
                return ['ok' => false, 'outcome' => 'invalid', 'error' => 'Empty Binance Pay webhook', 'http_status' => 400];
            }

            if (!$this->verifier()->verify($body, $headers)) {
                return [
                    'ok' => false,
                    'outcome' => 'invalid',
                    'error' => 'Invalid Binance Pay signature',
                    'http_status' => 400,
                ];
            }

            $envelope = json_decode($body, true);
            if (!is_array($envelope) || ($envelope['bizType'] ?? '') !== 'PAY') {
                return ['ok' => true, 'outcome' => 'ignored'];
            }

            $data = $envelope['data'] ?? [];
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            $data = is_array($data) ? $data : [];

            $bizStatus = (string) ($envelope['bizStatus'] ?? '');
            $outcome = match ($bizStatus) {
                'PAY_SUCCESS' => 'paid',
                'PAY_CLOSED' => 'expired',
                default => 'ignored',
            };

            $merchantTradeNo = trim((string) ($data['merchantTradeNo'] ?? ''));
            $prepayId = trim((string) ($envelope['bizIdStr'] ?? $envelope['bizId'] ?? ''));
            $callbackNo = trim((string) ($data['transactionId'] ?? ''));
            $passThrough = (string) ($data['passThroughInfo'] ?? '');
            [$cents, $fiat, $passTradeNo] = $this->parsePassThrough($passThrough);

            // Retry attempts use "<trade_no>R<suffix>" as merchantTradeNo; the Xboard trade_no travels in passThroughInfo.
            $tradeNo = $merchantTradeNo;
            if ($passTradeNo !== null) {
                if ($merchantTradeNo !== $passTradeNo && !preg_match('/^' . preg_quote($passTradeNo, '/') . 'R[0-9A-F]{3,6}$/', $merchantTradeNo)) {
                    return [
                        'ok' => false,
                        'outcome' => 'invalid',
                        'error' => 'Binance Pay trade number mismatch',
                        'http_status' => 400,
                    ];
                }
                $tradeNo = $passTradeNo;
            }

            if ($outcome === 'paid') {
                if ($merchantTradeNo === '' || !$this->confirmPaidByQuery($merchantTradeNo, $prepayId, $passThrough)) {
                    return [
                        'ok' => false,
                        'outcome' => 'invalid',
                        'error' => 'Binance Pay payment could not be confirmed',
                        'http_status' => 422,
                        'trade_no' => $tradeNo !== '' ? $tradeNo : null,
                    ];
                }
            }

            return [
                'ok' => true,
                'outcome' => $outcome,
                'trade_no' => $tradeNo !== '' ? $tradeNo : null,
                'callback_no' => $callbackNo !== '' ? $callbackNo : ($prepayId !== '' ? $prepayId : null),
                'amount' => $cents,
                'currency' => $fiat ?? strtoupper((string) ($data['currency'] ?? '')),
                'event_type' => $bizStatus,
                'meta' => [
                    'gateway' => self::METHOD,
                    'prepay_id' => $prepayId !== '' ? $prepayId : null,
                    'merchant_trade_no' => $merchantTradeNo !== '' ? $merchantTradeNo : null,
                    'pay_currency' => $data['currency'] ?? null,
                    'pay_total_fee' => $data['totalFee'] ?? null,
                ],
            ];
        } catch (ApiException $exception) {
            return [
                'ok' => false,
                'outcome' => 'invalid',
                'error' => $exception->getMessage(),
                'http_status' => 400,
            ];
        } catch (\Throwable $exception) {
            Log::error($exception);

            return [
                'ok' => false,
                'outcome' => 'invalid',
                'error' => 'fail',
                'http_status' => 500,
            ];
        }
    }

    public function notify($params)
    {
        $inspection = $this->inspectNotification($params);
        if (!$inspection['ok']) {
            Log::warning('Binance Pay notify rejected', [
                'uuid' => $this->getConfig('uuid'),
                'message' => $inspection['error'] ?? 'invalid',
            ]);

            return response((string) ($inspection['error'] ?? 'verify error'), (int) ($inspection['http_status'] ?? 400));
        }

        if (($inspection['outcome'] ?? '') !== 'paid') {
            return self::ACK;
        }

        $tradeNo = trim((string) ($inspection['trade_no'] ?? ''));
        $callbackNo = trim((string) ($inspection['callback_no'] ?? ''));
        if ($tradeNo === '' || $callbackNo === '') {
            return false;
        }

        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            Log::warning('Binance Pay webhook ignored because order does not exist', ['trade_no' => $tradeNo]);

            return self::ACK;
        }

        if ($order->status !== Order::STATUS_PENDING) {
            if ((string) ($order->callback_no ?? '') !== $callbackNo) {
                // e.g. the buyer paid an older checkout after the order was settled: needs a manual refund.
                Log::warning('Binance Pay payment received for an order that is no longer pending', [
                    'trade_no' => $tradeNo,
                    'callback_no' => $callbackNo,
                    'order_status' => $order->status,
                ]);
            }

            return self::ACK;
        }

        $expectedAmount = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
        $callbackAmount = $inspection['amount'] ?? null;
        if ($callbackAmount === null || (int) $callbackAmount !== $expectedAmount) {
            Log::warning('Binance Pay webhook amount mismatch', [
                'trade_no' => $tradeNo,
                'expected_amount' => $expectedAmount,
                'callback_amount' => $callbackAmount,
            ]);

            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => $callbackNo,
            'custom_result' => self::ACK,
        ];
    }

    private function confirmPaidByQuery(string $tradeNo, string $prepayId, string $passThrough): bool
    {
        if (!$this->shouldQuery()) {
            return true;
        }

        try {
            $result = $this->client()->queryOrder($tradeNo);
        } catch (\Throwable $exception) {
            Log::warning('Binance Pay query failed', ['trade_no' => $tradeNo, 'message' => $exception->getMessage()]);

            return false;
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        if (($data['status'] ?? '') !== 'PAID' || ($data['merchantTradeNo'] ?? $tradeNo) !== $tradeNo) {
            Log::warning('Binance Pay query did not confirm payment', ['trade_no' => $tradeNo, 'status' => $data['status'] ?? null]);

            return false;
        }

        if ($prepayId !== '' && ($data['prepayId'] ?? $prepayId) !== $prepayId) {
            return false;
        }

        return !isset($data['passThroughInfo']) || $passThrough === '' || (string) $data['passThroughInfo'] === $passThrough;
    }

    /**
     * "<cents>:<CUR>" (1.0.0) or "<cents>:<CUR>:<trade_no>".
     * @return array{0:?int,1:?string,2:?string}
     */
    private function parsePassThrough(string $value): array
    {
        if (!preg_match('/^(\d{1,12}):([A-Z]{3,5})(?::([A-Za-z0-9]{1,32}))?$/', $value, $m)) {
            return [null, null, null];
        }

        return [(int) $m[1], $m[2], isset($m[3]) && $m[3] !== '' ? $m[3] : null];
    }

    /** @return array{0:string,1:array<string,string>} */
    private function extractRawRequest(array $params): array
    {
        // Prefer the live HTTP request: the core controller passes $request->input(), where "__request_*"
        // keys could be supplied by the caller. Explicit params are only a fallback (CLI, queued replays).
        try {
            $live = request();
            $body = (string) $live->getContent();
            if ($body !== '') {
                return [$body, $this->flattenHeaders($live->headers->all())];
            }
        } catch (\Throwable) {
        }

        $body = (string) ($params['__request_content'] ?? '');
        // WalletCenter passes Symfony's header bag (name => [values]); flattenHeaders accepts both shapes.
        $headers = is_array($params['__request_headers'] ?? null) ? $this->flattenHeaders($params['__request_headers']) : [];

        return [$body, $headers];
    }

    private function flattenHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $value) {
            $flat[strtolower((string) $name)] = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
        }

        return $flat;
    }

    protected function client(): BinancePayClient
    {
        return new BinancePayClient(
            trim((string) $this->getConfig('api_key')),
            trim((string) $this->getConfig('secret_key')),
            $this->getHost()
        );
    }

    private function verifier(): WebhookVerifier
    {
        return new WebhookVerifier($this->client(), sha1(trim((string) $this->getConfig('api_key'))));
    }

    private function getHost(): string
    {
        $host = rtrim(trim((string) $this->getConfig('api_host', BinancePayClient::DEFAULT_HOST)), '/');
        if ($host === '') {
            return BinancePayClient::DEFAULT_HOST;
        }

        if (!preg_match('#^https://#i', $host)) {
            throw new ApiException('Binance Pay API host must use https');
        }

        return $host;
    }

    private function getFiat(): string
    {
        $fiat = strtoupper(trim((string) $this->getConfig('fiat_currency', admin_setting('currency', 'USD'))));
        if (!preg_match('/^[A-Z]{3}$/', $fiat) && !in_array($fiat, self::CRYPTO_ORDER_CURRENCIES, true)) {
            throw new ApiException('Binance Pay fiat currency is invalid');
        }

        return $fiat;
    }

    private function getGoodsCategory(): string
    {
        $category = strtoupper(trim((string) $this->getConfig('goods_category', 'Z000')));

        return preg_match('/^[0-9A-F]000$|^Z000$/', $category) ? $category : 'Z000';
    }

    private function getSupportPayCurrency(): ?string
    {
        $value = strtoupper(preg_replace('/[^A-Za-z,]/', '', (string) $this->getConfig('support_pay_currency')) ?? '');

        return $value !== '' ? $value : null;
    }

    private function resolveOrderName(mixed $override): string
    {
        $name = trim((string) $override);
        if ($name === '') {
            $name = trim((string) $this->getConfig('order_name', (string) admin_setting('app_name', 'Xboard') . ' Subscription'));
        }

        // Binance rejects quotes, backslashes and emoji in goods names.
        $name = preg_replace('/[^\p{L}\p{N} \-_.,()]/u', '', $name) ?? '';
        $name = trim(mb_substr($name, 0, 120));

        return $name !== '' ? $name : 'Subscription';
    }

    private function resolveExpireMinutes(): int
    {
        $minutes = (int) ($this->getConfig('expire_minutes') ?: self::DEFAULT_EXPIRE_MINUTES);

        return max(self::MIN_EXPIRE_MINUTES, min(self::MAX_EXPIRE_MINUTES, $minutes));
    }

    private function shouldQuery(): bool
    {
        return !in_array(strtolower(trim((string) $this->getConfig('verify_with_query', 'yes'))), ['no', 'false', '0', 'off'], true);
    }

    private function checkoutCacheKey(string $tradeNo): string
    {
        return 'binance_pay:checkout:' . sha1(trim((string) $this->getConfig('api_key'))) . ':' . $tradeNo;
    }

    private function attemptTradeNo(string $tradeNo): string
    {
        $room = 32 - strlen($tradeNo) - 1;
        if ($room < 4) {
            throw new ApiException('Binance Pay order number is too long to create another checkout');
        }

        return $tradeNo . 'R' . substr(strtoupper(bin2hex(random_bytes(8))), 0, min(6, $room));
    }

    private function closeQuietly(string $merchantTradeNo): void
    {
        if ($merchantTradeNo === '') {
            return;
        }

        try {
            $this->client()->closeOrder($merchantTradeNo);
        } catch (\Throwable $exception) {
            // Already paid/expired/closed orders cannot be closed; that is fine here.
            Log::info('Binance Pay close order skipped', ['merchant_trade_no' => $merchantTradeNo, 'message' => $exception->getMessage()]);
        }
    }

    private function limitUrl(string $url, string $label): string
    {
        if (!preg_match('#^https?://#i', $url) || strlen($url) > 256) {
            throw new ApiException("Binance Pay {$label} url is invalid or longer than 256 characters");
        }

        return $url;
    }

    private function toFiatAmount(int $amountInCents): float
    {
        return round($amountInCents / 100, 2);
    }

    private function normalizePaymentConfig(Payment $payment): array
    {
        $config = is_string($payment->config) ? json_decode($payment->config, true) : $payment->config;
        if (!is_array($config)) {
            $config = [];
        }

        $config['enable'] = $payment->enable;
        $config['id'] = $payment->id;
        $config['uuid'] = $payment->uuid;
        $config['notify_domain'] = $payment->notify_domain ?? '';

        return $config;
    }
}
