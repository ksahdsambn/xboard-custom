const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const read = (p) => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');

test('dashboard.blade.php emits settings through hex-escaped @json, not raw quotes', () => {
  const src = read('theme/XboardCustom/dashboard.blade.php');
  assert.doesNotMatch(src, /title: '\{\{/);
  assert.doesNotMatch(src, /background_url: '\{\{/);
  assert.match(src, /@json\(\$title, \$jsonFlags\)/);
  assert.match(src, /JSON_HEX_TAG/);
  assert.doesNotMatch(src, /user-scalable=no/);
});

test('i18n bundle is deferred and wallet assets load on demand', () => {
  const src = read('theme/XboardCustom/dashboard.blade.php');
  assert.match(src, /<script defer src="[^"]*i18n-extra\.js/);
  assert.doesNotMatch(src, /<script defer src="[^"]*wallet-center\.js/);
  assert.match(src, /document\.createElement\('script'\)/);
  assert.match(src, /pushState/);
});

test('precompressed assets are in sync with their sources', () => {
  const r = spawnSync(process.execPath, [path.join(__dirname, '..', 'scripts', 'optimize-assets.mjs'), '--check'], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
});

test('wallet center guards: in-flight lock, bounded polling, csv formula escaping', () => {
  const src = read('theme/XboardCustom/assets/wallet-center.js');
  assert.match(src, /function once\(/);
  assert.match(src, /TOPUP_POLL_MAX/);
  assert.match(src, /FIND_LOOP_MAX_TICKS/);
  assert.match(src, /formula injection/);
});

test('modern CSS respects reduced motion and dark mode', () => {
  const wallet = read('theme/XboardCustom/assets/wallet-center.css');
  const polish = read('theme/XboardCustom/assets/theme-polish.css');
  for (const css of [wallet, polish]) assert.match(css, /prefers-reduced-motion: reduce/);
  assert.match(wallet, /html\.dark \.xc-wallet-panel/);
  assert.doesNotMatch(polish, /color-scheme:\s*light dark/);
  // text fields match :focus-visible on mouse click; Naive UI already styles their focus
  assert.match(polish, /:focus-visible:not\(input\):not\(textarea\)/);
});

test('deploy regenerates (or drops) precompressed assets so gzip_static never serves stale files', () => {
  const deploy = read('scripts/deploy-overlay.sh');
  assert.match(deploy, /^prepare_theme_assets$/m);
  assert.match(deploy, /optimize-assets\.mjs/);
  const opt = read('scripts/optimize-assets.mjs');
  assert.match(opt, /function inflatesTo\(/);
});

test('BinancePayment plugin follows the payment plugin contract', () => {
  const plugin = read('plugins/BinancePayment/Plugin.php');
  const cfg = JSON.parse(read('plugins/BinancePayment/config.json'));
  assert.equal(cfg.code, 'binance_payment');
  assert.equal(cfg.type, 'payment');
  assert.match(plugin, /implements PaymentInterface/);
  for (const fn of ['form', 'pay', 'notify', 'inspectNotification']) assert.match(plugin, new RegExp('function ' + fn + '\\('));
  assert.match(plugin, /payment\.notify\.before/);
  assert.match(read('scripts/deploy-overlay.sh'), /ALLOWED_PLUGINS=\(StripePayment BepusdtPayment BinancePayment WalletCenter MobileApp\)/);
});

test('BinancePayment PHP harness passes (signing, RSA webhook verification, amount checks)', (t) => {
  const probe = spawnSync('php', ['-v']);
  if (probe.status !== 0) return t.skip('php not available');
  const r = spawnSync('php', [path.join(__dirname, 'binance-payment', 'run.php')], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.doesNotMatch(r.stdout, /^FAIL/m);
});
