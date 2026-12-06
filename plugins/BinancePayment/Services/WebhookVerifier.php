<?php

namespace Plugin\BinancePayment\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Verifies Binance Pay webhook signatures (SHA256withRSA over timestamp\nnonce\nbody\n).
 * Public keys are fetched from the certificate API, cached by serial, refreshed daily,
 * and an unknown serial can trigger at most one refresh per minute.
 */
class WebhookVerifier
{
    private const CACHE_TTL_SECONDS = 172800;
    private const MAX_AGE_SECONDS = 86400;
    private const UNKNOWN_SERIAL_COOLDOWN_SECONDS = 60;

    public function __construct(private readonly BinancePayClient $client, private readonly string $scope)
    {
    }

    /** @param array<string,string> $headers lower-cased header name => value */
    public function verify(string $body, array $headers): bool
    {
        $timestamp = trim((string) ($headers['binancepay-timestamp'] ?? ''));
        $nonce = trim((string) ($headers['binancepay-nonce'] ?? ''));
        if ($timestamp === '' || $nonce === '' || $body === '') {
            return false;
        }

        $payload = $timestamp . "\n" . $nonce . "\n" . $body . "\n";

        $signatureNew = trim((string) ($headers['binancepay-signature-new'] ?? ''));
        if ($signatureNew !== '') {
            // A present-but-invalid new signature must never fall back to the legacy one.
            return $this->check($payload, $signatureNew, trim((string) ($headers['binancepay-certificate-sn-new'] ?? '')), false);
        }

        $signature = trim((string) ($headers['binancepay-signature'] ?? ''));
        if ($signature === '') {
            return false;
        }

        return $this->check($payload, $signature, trim((string) ($headers['binancepay-certificate-sn'] ?? '')), true);
    }

    private function check(string $payload, string $signature, string $serial, bool $legacy): bool
    {
        $decoded = base64_decode($signature, true);
        if ($decoded === false || $serial === '') {
            return false;
        }

        $publicKey = $this->findPublicKey($serial, $legacy);
        if ($publicKey === null) {
            return false;
        }

        return openssl_verify($payload, $decoded, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private function findPublicKey(string $serial, bool $legacy): ?string
    {
        $key = 'binance_pay:certs:' . ($legacy ? 'legacy:' : 'new:') . $this->scope;
        $entry = Cache::get($key);
        $entry = is_array($entry) ? $entry : ['at' => 0, 'certs' => []];
        $age = time() - (int) ($entry['at'] ?? 0);

        if ($age > self::MAX_AGE_SECONDS) {
            $entry = $this->refresh($key, $entry, $legacy);
            $age = time() - (int) ($entry['at'] ?? 0);
        }

        if (isset($entry['certs'][$serial])) {
            return $entry['certs'][$serial];
        }

        if ($age < self::UNKNOWN_SERIAL_COOLDOWN_SECONDS) {
            return null;
        }

        $entry = $this->refresh($key, $entry, $legacy);

        return $entry['certs'][$serial] ?? null;
    }

    private function refresh(string $key, array $previous, bool $legacy): array
    {
        try {
            $entry = ['at' => time(), 'certs' => $this->client->fetchCertificates($legacy)];
        } catch (\Throwable $exception) {
            Log::warning('Binance Pay certificate refresh failed', ['message' => $exception->getMessage()]);
            // Keep serving stale keys, but back off so failures cannot be amplified by webhook traffic.
            $entry = ['at' => time(), 'certs' => $previous['certs'] ?? []];
        }

        Cache::put($key, $entry, self::CACHE_TTL_SECONDS);

        return $entry;
    }
}
