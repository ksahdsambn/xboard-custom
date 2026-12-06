<!doctype html>
<html lang="zh-CN">

<head>
  @php
    $themeAsset = fn (string $file) => @filemtime(public_path("theme/{$theme}/assets/{$file}")) ?: $version;
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
    $walletCssUrl = "/theme/{$theme}/assets/wallet-center.css?v=" . $themeAsset('wallet-center.css');
    $walletJsUrl = "/theme/{$theme}/assets/wallet-center.js?v=" . $themeAsset('wallet-center.js');
  @endphp
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover" />
  <title>{{$title}}</title>
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/theme-polish.css?v={{ $themeAsset('theme-polish.css') }}">
  <script>
    window.routerBase = "/";
    window.settings = {
      title: @json($title, $jsonFlags),
      assets_path: @json("/theme/{$theme}/assets", $jsonFlags),
      theme: {
        color: @json($theme_config['theme_color'] ?? 'default', $jsonFlags),
      },
      version: @json($version, $jsonFlags),
      background_url: @json($theme_config['background_url'] ?? '', $jsonFlags),
      description: @json($description, $jsonFlags),
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR',
        'fr-FR',
        'de-DE',
        'es-ES',
        'it-IT',
        'pt-PT',
        'nl-NL',
        'pl-PL',
        'tr-TR',
        'ru-RU',
        'ar-SA',
        'nb-NO',
        'sv-SE',
        'fi-FI'
      ],
      logo: @json($logo, $jsonFlags)
    };
    window.xboardCustom = {
      theme: @json($theme, $jsonFlags),
      version: '1.1.0',
      walletHash: '#/profile'
    };
  </script>
  {{-- defer keeps document order with the module bundle, so i18n data is ready before umi.js runs, without blocking first paint --}}
  <script defer src="/theme/{{$theme}}/assets/i18n-extra.js?v={{ $themeAsset('i18n-extra.js') }}"></script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js?v={{ $themeAsset('umi.js') }}"></script>
</head>

<body>
  <div id="app"></div>
  {!! $theme_config['custom_html'] ?? '' !!}
  {{-- Wallet panel assets are only needed on the profile/wallet routes: load them on demand. --}}
  <script>
    (function () {
      var loaded = false;
      var css = @json($walletCssUrl, $jsonFlags);
      var js = @json($walletJsUrl, $jsonFlags);
      function wanted() {
        var hash = location.hash || '';
        if (/^#\/(profile|wallet)(\/|\?|$)/.test(hash)) return true;
        if (/(xc_wallet=1|topup_trade_no=|section=(checkin|topup|renew))/.test(hash)) return true;
        if (/^#\/404/.test(hash)) {
          try { return !!sessionStorage.getItem('xboardCustom.lastTopupTradeNo'); } catch (e) { return false; }
        }
        return false;
      }
      function load() {
        if (loaded || !wanted()) return;
        loaded = true;
        window.removeEventListener('hashchange', load);
        window.removeEventListener('popstate', load);
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = css;
        document.head.appendChild(link);
        var script = document.createElement('script');
        script.src = js;
        script.async = true;
        document.body.appendChild(script);
      }
      // vue-router hash mode navigates with history.pushState/replaceState, which fire no hashchange.
      ['pushState', 'replaceState'].forEach(function (method) {
        var original = history[method];
        if (typeof original !== 'function') return;
        history[method] = function () {
          var result = original.apply(this, arguments);
          if (!loaded) queueMicrotask(load);
          return result;
        };
      });
      window.addEventListener('hashchange', load);
      window.addEventListener('popstate', load);
      load();
    })();
  </script>
</body>

</html>
