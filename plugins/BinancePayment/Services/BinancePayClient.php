<?php

namespace Plugin\BinancePayment\Services;

use App\Exceptions\ApiException;

/**
 * Minimal signed client for the Binance Pay merchant (C2B) OpenAPI.
 * Request signature: HEX(HMAC-SHA512(timestamp \n nonce \n body \n, secret)) upper-case.
 */
class BinancePayClient
{
    public const DEFAULT_HOST = 'https://bpay.binanceapi.com';
    public const PATH_CREATE_ORDER = '/binancepay/openapi/v3/order';
    public const PATH_QUERY_ORDER = '/binancepay/openapi/v2/order/query';
    public const PATH_CLOSE_ORDER = '/binancepay/openapi/order/close';
    public const PATH_CERTIFICATES_NEW = '/binancepay/openapi/certificates-new';
    public const PATH_CERTIFICATES_LEGACY = '/binancepay/openapi/certificates';
    /** "merchantTradeNo is invalid or duplicated" */
    public const ERROR_DUPLICATE_TRADE_NO = '400201';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $secretKey,
        private readonly string $host = self::DEFAULT_HOST,
        private readonly ?\Closure $transport = null
    ) {
        if (trim($apiKey) === '' || trim($secretKey) === '') {
            throw new ApiException('Binance Pay API key and secret key are required');
        }
    }

    public static function nonce(int $length = 32): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $max = strlen($alphabet) - 1;
        $nonce = '';
        for ($i = 0; $i < $length; $i++) {
            $nonce .= $alphabet[random_int(0, $max)];
        }

        return $nonce;
    }

    public static function sign(string $timestamp, string $nonce, string $body, string $secret): string
    {
        return strtoupper(hash_hmac('sha512', $timestamp . "\n" . $nonce . "\n" . $body . "\n", $secret));
    }

    public function createOrder(array $payload): array
    {
        return $this->post(self::PATH_CREATE_ORDER, $payload);
    }

    public function queryOrder(string $merchantTradeNo): array
    {
        return $this->post(self::PATH_QUERY_ORDER, ['merchantTradeNo' => $merchantTradeNo]);
    }

    public function closeOrder(string $merchantTradeNo): array
    {
        return $this->post(self::PATH_CLOSE_ORDER, ['merchantTradeNo' => $merchantTradeNo]);
    }

    /** @return array<string,string> certSerial => PEM public key */
    public function fetchCertificates(bool $legacy = false): array
    {
        $response = $this->post($legacy ? self::PATH_CERTIFICATES_LEGACY : self::PATH_CERTIFICATES_NEW, []);
        $data = $response['data'] ?? [];
        if (!is_array($data)) {
            return [];
        }
        if (isset($data['certSerial'])) {
            $data = [$data];
        }

        $map = [];
        foreach ($data as $item) {
            if (is_array($item) && !empty($item['certSerial']) && !empty($item['certPublic'])) {
                $map[(string) $item['certSerial']] = (string) $item['certPublic'];
            }
        }

        return $map;
    }

    public function post(string $path, array $payload): array
    {
        $body = $payload === []
            ? '{}'
            : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new ApiException('Unable to encode Binance Pay payload');
        }

        $timestamp = (string) ((int) round(microtime(true) * 1000));
        $nonce = self::nonce();
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'BinancePay-Timestamp: ' . $timestamp,
            'BinancePay-Nonce: ' . $nonce,
            'BinancePay-Certificate-SN: ' . $this->apiKey,
            'BinancePay-Signature: ' . self::sign($timestamp, $nonce, $body, $this->secretKey),
        ];
        $url = rtrim($this->host, '/') . '/' . ltrim($path, '/');

        [$statusCode, $raw] = $this->transport
            ? ($this->transport)($url, $headers, $body)
            : $this->curl($url, $headers, $body);

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new ApiException('Invalid Binance Pay response payload');
        }

        if ($statusCode < 200 || $statusCode >= 300 || ($decoded['status'] ?? '') !== 'SUCCESS') {
            $message = trim((string) ($decoded['errorMessage'] ?? ''));
            $code = trim((string) ($decoded['code'] ?? ''));
            throw new BinancePayApiException(
                'Binance Pay request failed' . ($code !== '' ? " ({$code})" : '') . ($message !== '' ? ': ' . $message : ''),
                $code
            );
        }

        return $decoded;
    }

    private function curl(string $url, array $headers, string $body): array
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $response = curl_exec($curl);
        if ($response === false) {
            $message = curl_error($curl) ?: 'Binance Pay request failed';
            curl_close($curl);
            throw new ApiException($message);
        }

        $statusCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return [$statusCode, $response];
    }
}
