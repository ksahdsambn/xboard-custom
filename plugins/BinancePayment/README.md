# BinancePayment (Binance Pay merchant C2B)

One-time payment plugin for standard subscription orders and WalletCenter top-ups. Follows the
`BepusdtPayment` pattern (`Plugin.php`, `Controllers`, `Services`, `routes`, `config.json`).

## Setup

1. Register a Binance Pay merchant account and open the Merchant Admin Portal
   (<https://merchant.binance.com>). Create an **API key (Certificate SN)** and **secret key**
   under Developers > API Management. If Binance asks for an IP allow-list, add your server IP.
2. Deploy the plugin (`scripts/deploy-overlay.sh` already syncs `BinancePayment`) and enable
   `binance_payment` in the Xboard admin plugin page.
3. Admin > Payment > Add payment method > **BinancePay**, then fill in:

| Field | Meaning |
| --- | --- |
| API Key (Certificate SN) / API Secret Key | Credentials from the portal |
| Fiat Currency | Currency of your plan prices (ISO code, e.g. USD). Binance converts to USDT/USDC. Set `USDT` or `USDC` to bill 1:1 in that stablecoin (`currency`/`orderAmount`) |
| Allowed Pay Currencies | Optional, e.g. `USDT,USDC` |
| Order Name / Goods Category | Shown on the checkout page |
| Order Expiry (minutes) | 5 - 1440, default 60 |
| Confirm Paid via Query API | `yes` (default): re-check status with Query Order before crediting |
| API Host | Default `https://bpay.binanceapi.com` |

4. In the portal (Developers > Webhooks) set the webhook URL to the notify URL shown for the
   instance by `GET /api/v1/binance-payment/admin/overview` (admin only), i.e.
   `https://<site>/api/v1/guest/payment/notify/BinancePay/<uuid>`. Per-order `webhookUrl` is also
   sent on create, so this is a fallback. The site must be served over HTTPS.

## How it works

* **Create order** - `POST /binancepay/openapi/v3/order`, signed with
  `HEX(HMAC-SHA512(timestamp\nnonce\nbody\n, secret))` (upper case) plus `BinancePay-Timestamp`,
  `BinancePay-Nonce` (32 letters) and `BinancePay-Certificate-SN` headers. The order is created in fiat
  (`fiatAmount`/`fiatCurrency`, or `orderAmount`/`currency` for USDT/USDC) with the required `description`;
  the customer is redirected to `checkoutUrl`. `passThroughInfo` (`<cents>:<CUR>:<trade_no>`) is echoed back
  and signed in the webhook. The format `<cents>:<CUR>` from 1.0.0 is still accepted.
* **Retries** - Binance rejects a reused `merchantTradeNo` (`400201`). Clicking pay again within the expiry
  window reuses the cached checkout URL. A new attempt (amount changed, checkout expired, or cache lost)
  closes the previous Binance order and uses `<trade_no>R<6 hex>` (max 32 chars); the webhook maps it back to
  the Xboard `trade_no` through `passThroughInfo`. A payment arriving for an already-settled order is
  acknowledged and logged as a warning so it can be refunded manually.
* **Webhook** - signature is SHA256withRSA over `timestamp\nnonce\nbody\n`. Public keys come from
  `/binancepay/openapi/certificates-new` (selected by `BinancePay-Certificate-SN-New`, never by list
  position), cached per API key, refreshed daily, and an unknown serial can trigger at most one refresh per
  minute. If `BinancePay-Signature-New` is present and invalid the request is rejected (no legacy fallback);
  otherwise the deprecated `BinancePay-Signature` is verified against the legacy certificate endpoint.
* Only `PAY_SUCCESS` credits an order; `PAY_CLOSED` is acknowledged. A paid event is re-confirmed with
  `/binancepay/openapi/v2/order/query` (status `PAID`, matching `prepayId` and `passThroughInfo`), then the
  fiat amount is compared with the order total + handling fee. Repeated deliveries are idempotent (only
  `pending` orders are processed) and answered with `{"returnCode":"SUCCESS",...}`. The
  `payment.notify.before` hook verifies once and hands the result to the core `notify()` call of the same
  request, so each webhook costs one Query Order call. The raw body is always read from the live request;
  `__request_*` keys in the input are only a fallback outside HTTP.
* `merchantTradeNo` must be 1-32 alphanumeric characters. Xboard order numbers are 25 digits, which leaves
  room for the retry suffix.

## Limits / notes

* `returnUrl`/`cancelUrl`/`webhookUrl` must be http(s) and at most 256 characters; Binance allows only one
  query parameter in return URLs. Core orders return to `/#/order/<trade_no>` (no query). WalletCenter
  top-ups return to `/#/profile?section=topup&topup_trade_no=...`; the parameters sit in the fragment, but
  test one top-up on a live account before going live.
* The currencies available to you depend on your merchant account; the fiat list is Binance-defined.
* Tests: `php tests/binance-payment/run.php` (stubs the Xboard core; covers signing, RSA verification,
  certificate cache/cooldown, amount checks, query confirmation, idempotency, v3 create payload, checkout
  reuse, `400201` retry, suffixed trade numbers, and the hook-to-core handoff).
