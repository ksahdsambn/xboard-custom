<?php
// Standalone harness: stubs the Xboard core so the plugin can be exercised without Laravel.
namespace App\Contracts { interface PaymentInterface {} }
namespace App\Exceptions {
    // mirrors cedar2025/Xboard app/Exceptions/ApiException.php
    class ApiException extends \Exception {
        protected $errors;
        public function __construct($message = null, $code = 400, $errors = null) { $this->message = $message; $this->code = $code; $this->errors = $errors; }
    }
}
namespace App\Services\Plugin {
    class InterceptResponseException extends \Exception {
        public function __construct(public $response = null) { parent::__construct('intercepted'); }
    }
    class HookManager { public static function call($n, $p = null) {} }
    abstract class AbstractPlugin {
        public static array $listeners = [];
        protected array $config = [];
        public function __construct(protected string $code = 'binance_payment') {}
        public function getPluginCode() { return $this->code; }
        public function getConfig(?string $k = null, $d = null) { return $k === null ? $this->config : ($this->config[$k] ?? $d); }
        public function setConfig(array $c) { $this->config = $c; }
        protected function filter($n, $c, $p = 10) {}
        protected function listen($n, $c, $p = 10) { self::$listeners[$n] = $c; }
        protected function intercept($r) { throw new InterceptResponseException($r); }
    }
}
namespace App\Models {
    class Order {
        public const STATUS_PENDING = 0;
        public static array $rows = [];
        public $status = 0; public $total_amount = 0; public $handling_amount = 0; public $callback_no = null;
        public static function where($c, $v) { return new class($v) { function __construct(private $v) {} function first() { return Order::$rows[$this->v] ?? null; } }; }
    }
    class Payment {
        public static ?Payment $row = null;
        public $enable = 1; public $id = 1; public $uuid = 'uuid-1'; public $notify_domain = ''; public $config = [];
        public static function where($c, $v) { return new class { function where($c, $v) { return $this; } function first() { return Payment::$row; } }; }
    }
}
namespace Illuminate\Support\Facades {
    class Cache {
        public static array $s = [];
        public static function get($k) { return self::$s[$k] ?? null; }
        public static function put($k, $v, $t = 0) { self::$s[$k] = $v; }
    }
    class Log { public static function warning(...$a) {} public static function error(...$a) {} public static function info(...$a) {} }
}
namespace {
    // fake HTTP request; tests set $GLOBALS['__live_request'] to simulate the live Laravel request
    function make_request(string $body = '', array $headers = [], array $input = []) {
        return new class($body, $headers, $input) {
            public $headers;
            function __construct(private string $body, array $headers, private array $input) {
                $this->headers = new class($headers) { function __construct(private array $h) {} function all() { return $this->h; } };
            }
            function getContent() { return $this->body; }
            function input() { return $this->input; }
        };
    }
    function admin_setting($k, $d = null) { return $d; }
    function response($b, $c = 200) { return [$b, $c]; }
    function request() { return $GLOBALS['__live_request'] ?? make_request(); }
    foreach (['Services/BinancePayApiException', 'Services/BinancePayClient', 'Services/WebhookVerifier', 'Plugin'] as $f) require __DIR__ . '/../../plugins/BinancePayment/' . $f . '.php';
}
