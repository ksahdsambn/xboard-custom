<?php
// Standalone harness: stubs the Xboard core so the plugin can be exercised without Laravel.
namespace App\Contracts { interface PaymentInterface {} }
namespace App\Exceptions { class ApiException extends \Exception {} }
namespace App\Services\Plugin {
    class InterceptResponseException extends \Exception {}
    class HookManager { public static function call($n, $p = null) {} }
    abstract class AbstractPlugin {
        protected array $config = [];
        public function __construct(protected string $code = 'binance_payment') {}
        public function getPluginCode() { return $this->code; }
        public function getConfig(?string $k = null, $d = null) { return $k === null ? $this->config : ($this->config[$k] ?? $d); }
        public function setConfig(array $c) { $this->config = $c; }
        protected function filter($n, $c, $p = 10) {}
        protected function listen($n, $c, $p = 10) {}
        protected function intercept($r) { throw new InterceptResponseException(); }
    }
}
namespace App\Models {
    class Order {
        public const STATUS_PENDING = 0;
        public static array $rows = [];
        public $status = 0; public $total_amount = 0; public $handling_amount = 0;
        public static function where($c, $v) { return new class($v) { function __construct(private $v) {} function first() { return Order::$rows[$this->v] ?? null; } }; }
    }
    class Payment {}
}
namespace Illuminate\Support\Facades {
    class Cache {
        public static array $s = [];
        public static function get($k) { return self::$s[$k] ?? null; }
        public static function put($k, $v, $t = 0) { self::$s[$k] = $v; }
    }
    class Log { public static function warning(...$a) {} public static function error(...$a) {} }
}
namespace {
    function admin_setting($k, $d = null) { return $d; }
    function response($b, $c = 200) { return [$b, $c]; }
    function request() { return new class { public $headers; function __construct() { $this->headers = new class { function all() { return []; } }; } function getContent() { return ''; } }; }
    foreach (['Services/BinancePayClient', 'Services/WebhookVerifier', 'Plugin'] as $f) require __DIR__ . '/../../plugins/BinancePayment/' . $f . '.php';
}
