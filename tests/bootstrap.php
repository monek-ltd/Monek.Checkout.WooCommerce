<?php

/**
 * Offline test bootstrap: loads the plugin's trunk classes through its own
 * autoloader and provides minimal in-memory stand-ins for the WordPress and
 * WooCommerce functions/classes the express checkout path touches.
 *
 * Nothing here talks to a network, a database, or a real WordPress install.
 */

namespace {
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../monek-checkout/trunk/src/Autoloader.php';

    \Monek\Checkout\Autoloader::register();

    /** Mutable state behind the WordPress stubs. Reset between tests. */
    final class WpStubState
    {
        /** @var array<string,mixed> */
        public static array $options = [];
        /** @var array<string,mixed> */
        public static array $transients = [];
        /** @var array<string,callable> */
        public static array $filters = [];
        /** @var array<int,array{level:string,message:string,context:array}> */
        public static array $logs = [];

        public static function reset(): void
        {
            self::$options = [];
            self::$transients = [];
            self::$filters = [];
            self::$logs = [];
        }
    }

    function esc_html__($text, $domain = 'default')
    {
        return $text;
    }

    function apply_filters($hook, $value, ...$args)
    {
        return isset(WpStubState::$filters[$hook])
            ? (WpStubState::$filters[$hook])($value, ...$args)
            : $value;
    }

    function get_option($name, $default = false)
    {
        return array_key_exists($name, WpStubState::$options) ? WpStubState::$options[$name] : $default;
    }

    function set_transient($key, $value, $ttl = 0)
    {
        WpStubState::$transients[$key] = $value;

        return true;
    }

    function get_transient($key)
    {
        return array_key_exists($key, WpStubState::$transients) ? WpStubState::$transients[$key] : false;
    }

    function delete_transient($key)
    {
        unset(WpStubState::$transients[$key]);

        return true;
    }

    function wp_json_encode($data, $flags = 0)
    {
        return json_encode($data, $flags);
    }

    class WC_Logger
    {
        public function log($level, $message, $context = [])
        {
            WpStubState::$logs[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => (array) $context];
        }
    }

    function wc_get_logger()
    {
        return new WC_Logger();
    }

    class WC_Order
    {
        public string $total;
        public string $currency;
        public bool $paymentCompleted = false;
        public bool $saved = false;
        /** @var array<string,mixed> */
        public array $meta = [];
        /** @var string[] */
        public array $notes = [];
        public string $paymentMethod = '';

        public function __construct(string $total = '49.99', string $currency = 'GBP')
        {
            $this->total = $total;
            $this->currency = $currency;
        }

        public function get_id()
        {
            return 1001;
        }

        public function get_total()
        {
            return $this->total;
        }

        public function get_currency()
        {
            return $this->currency;
        }

        public function set_payment_method($method)
        {
            $this->paymentMethod = (string) $method;
        }

        public function set_payment_method_title($title)
        {
        }

        public function update_meta_data($key, $value)
        {
            $this->meta[$key] = $value;
        }

        public function add_order_note($note)
        {
            $this->notes[] = (string) $note;
        }

        public function payment_complete()
        {
            $this->paymentCompleted = true;
        }

        public function save()
        {
            $this->saved = true;
        }

        public function get_checkout_order_received_url()
        {
            return 'https://shop.test/order-received/1001';
        }
    }

    class WP_REST_Server
    {
        const CREATABLE = 'POST';
    }

    class WP_REST_Request
    {
        /** @var mixed */
        private $json;

        public function __construct($json)
        {
            $this->json = $json;
        }

        public function get_json_params()
        {
            return $this->json;
        }
    }

    class WP_REST_Response
    {
        /** @var mixed */
        public $data;
        public int $status;

        public function __construct($data = null, $status = 200)
        {
            $this->data = $data;
            $this->status = (int) $status;
        }
    }
}

namespace Automattic\WooCommerce\Blocks\Payments {
    class PaymentResult
    {
        public string $status = '';
        public string $redirectUrl = '';

        public function set_status($status)
        {
            $this->status = (string) $status;
        }

        public function set_redirect_url($url)
        {
            $this->redirectUrl = (string) $url;
        }
    }
}

namespace Monek\Checkout\Infrastructure\WordPress\Gateway {
    /**
     * The real gateway extends WC_Payment_Gateway and lives outside the
     * autoloaded src/ tree; the handler only needs this constant from it.
     */
    class MonekCheckoutGateway
    {
        const ID = 'monek-checkout';
        const EXPRESS_ID = 'monek-express';
    }
}

namespace Monek\Checkout\Tests {
    /** Mints compact HS256 JWTs the same way the Monek backend does. */
    final class TokenMint
    {
        public const SECRET = 'stored-secret';

        /** Claims of a token as the Monek backend issues it. */
        public static function claims(array $overrides = [], array $remove = []): array
        {
            $claims = $overrides + [
                'result' => 'Success',
                'sessionId' => 'sess1',
                'paymentReference' => 'ref1',
                'transactionId' => 'tx1',
                'minorAmount' => 4999,
                'currencyCode' => '826',
                'exp' => time() + 300,
                'jti' => 'n1',
            ];

            foreach ($remove as $key) {
                unset($claims[$key]);
            }

            return $claims;
        }

        public static function mint(array $claims, string $secret = self::SECRET, array $header = ['alg' => 'HS256', 'typ' => 'JWT']): string
        {
            $h = self::b64(json_encode($header));
            $p = self::b64(json_encode($claims));

            return $h . '.' . $p . '.' . self::b64(hash_hmac('sha256', $h . '.' . $p, $secret, true));
        }

        public static function b64(string $data): string
        {
            return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        }
    }
}
