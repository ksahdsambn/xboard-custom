<?php

namespace Plugin\BinancePayment\Services;

use App\Models\Payment;
use App\Models\Plugin as PluginModel;
use Plugin\BinancePayment\Plugin;

class AdminOverviewService
{
    private const PLUGIN_CODE = 'binance_payment';
    private const PAYMENT_METHOD = 'BinancePay';

    public function getOverview(): array
    {
        $instances = Payment::query()
            ->where('payment', self::PAYMENT_METHOD)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->map(fn (Payment $payment): array => $this->formatInstance($payment))
            ->values()
            ->all();

        $summary = [
            'total_instances' => count($instances),
            'enabled_instances' => count(array_filter($instances, fn (array $instance): bool => $instance['enabled'])),
            'ready_instances' => count(array_filter($instances, fn (array $instance): bool => $instance['status'] === 'ready')),
            'incomplete_instances' => count(array_filter($instances, fn (array $instance): bool => $instance['status'] === 'config_incomplete')),
        ];

        return [
            'phase' => 'binance-payment',
            'plugin_code' => self::PLUGIN_CODE,
            'plugin_enabled' => $this->isPluginEnabled(),
            'payment_method' => self::PAYMENT_METHOD,
            'fund_activity_type' => 'subscription_payment',
            'admin_endpoints' => [
                'overview' => '/api/v1/binance-payment/admin/overview',
                'core_payment_list' => $this->buildAdminPath('payment/fetch'),
                'core_payment_config' => $this->buildAdminPath('payment/getPaymentForm'),
                'core_payment_save' => $this->buildAdminPath('payment/save'),
                'core_payment_toggle' => $this->buildAdminPath('payment/show'),
            ],
            'capabilities' => [
                'one_time_checkout' => true,
                'recurring_billing' => false,
                'saved_wallet_authorization' => false,
                'automatic_onchain_renewal' => false,
            ],
            'required_config' => $this->getConfigDefinition(),
            'summary' => $summary,
            'instances' => $instances,
        ];
    }

    protected function formatInstance(Payment $payment): array
    {
        $config = is_array($payment->config) ? $payment->config : [];
        $missingFields = $this->resolveMissingFields($config);
        $enabled = (bool) $payment->enable;

        return [
            'id' => $payment->id,
            'name' => $payment->name,
            'enabled' => $enabled,
            'status' => !$enabled
                ? 'disabled'
                : (empty($missingFields) ? 'ready' : 'config_incomplete'),
            'status_message' => !$enabled
                ? 'Payment instance is disabled.'
                : (empty($missingFields) ? 'Binance Pay instance is ready.' : 'Binance Pay instance is missing required configuration.'),
            'uuid' => $payment->uuid,
            'notify_url' => $this->buildNotifyUrl($payment),
            'notify_domain' => $payment->notify_domain,
            'sort' => $payment->sort,
            'handling_fee_fixed' => (int) ($payment->handling_fee_fixed ?? 0),
            'handling_fee_percent' => (float) ($payment->handling_fee_percent ?? 0),
            'runtime_mode' => 'hosted_checkout',
            'missing_fields' => $missingFields,
            'config_snapshot' => [
                'api_host' => rtrim((string) ($config['api_host'] ?? ''), '/'),
                'fiat_currency' => strtoupper((string) ($config['fiat_currency'] ?? '')),
                'support_pay_currency' => trim((string) ($config['support_pay_currency'] ?? '')) ?: null,
                'order_name' => $config['order_name'] ?? null,
                'expire_minutes' => (int) ($config['expire_minutes'] ?? 0),
                'verify_with_query' => (string) ($config['verify_with_query'] ?? 'yes'),
                'api_key' => $this->maskSecret((string) ($config['api_key'] ?? '')),
                'secret_key' => trim((string) ($config['secret_key'] ?? '')) !== '' ? '********' : null,
            ],
        ];
    }

    protected function getConfigDefinition(): array
    {
        $plugin = new Plugin(self::PLUGIN_CODE);
        $fields = [];

        foreach ($plugin->form() as $key => $field) {
            $fields[$key] = [
                'label' => $field['label'] ?? $key,
                'type' => $field['type'] ?? 'string',
                'required' => (bool) ($field['required'] ?? false),
            ];
        }

        return $fields;
    }

    protected function resolveMissingFields(array $config): array
    {
        $requiredFields = array_filter(
            $this->getConfigDefinition(),
            fn (array $field): bool => $field['required']
        );

        $missing = [];
        foreach ($requiredFields as $key => $field) {
            $value = $config[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                $missing[] = [
                    'key' => $key,
                    'label' => $field['label'],
                ];
            }
        }

        return $missing;
    }

    protected function buildNotifyUrl(Payment $payment): string
    {
        $notifyUrl = url('/api/v1/guest/payment/notify/' . self::PAYMENT_METHOD . '/' . $payment->uuid);
        if (!empty($payment->notify_domain)) {
            $parsed = parse_url($notifyUrl);
            $notifyUrl = rtrim((string) $payment->notify_domain, '/') . ($parsed['path'] ?? '');
        }

        return $notifyUrl;
    }

    protected function buildAdminPath(string $suffix): string
    {
        $securePath = admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', (string) config('app.key')))
        );

        return '/api/v2/' . trim((string) $securePath, '/') . '/' . ltrim($suffix, '/');
    }

    protected function isPluginEnabled(): bool
    {
        return (bool) optional(
            PluginModel::query()->where('code', self::PLUGIN_CODE)->first()
        )->is_enabled;
    }

    protected function maskSecret(string $value): ?string
    {
        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }

        if (strlen($normalized) <= 8) {
            return str_repeat('*', strlen($normalized));
        }

        return substr($normalized, 0, 4) . str_repeat('*', max(strlen($normalized) - 8, 4)) . substr($normalized, -4);
    }
}
