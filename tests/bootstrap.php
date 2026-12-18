<?php

/**
 * Minimal WordPress / WooCommerce stand-ins so plugin classes can be exercised without a WordPress install.
 * Only the functions and classes the tested code touches are defined.
 */

require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/../monek-checkout/trunk/src/Autoloader.php';
\Monek\Checkout\Autoloader::register();

require_once __DIR__ . '/Fakes/FakeOrder.php';

final class TestState
{
    /** @var array<int, FakeOrder> */
    public static array $orders = [];
    public static array $options = [];

    public static function reset(): void
    {
        self::$orders = [];
        self::$options = [];
    }
}

class WP_REST_Server
{
    public const CREATABLE = 'POST';
}

class WP_REST_Response
{
    public function __construct(public $data = null, public int $status = 200)
    {
    }

    public function get_data()
    {
        return $this->data;
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

class WP_REST_Request
{
    public function __construct(private string $body, private array $headers = [])
    {
    }

    public function get_header(string $name)
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function get_body(): string
    {
        return $this->body;
    }

    public function get_json_params()
    {
        return json_decode($this->body, true);
    }
}

function wp_json_encode($value)
{
    return json_encode($value);
}

function apply_filters(string $hook, $value, ...$args)
{
    return $value;
}

function get_option(string $name, $default = false)
{
    return TestState::$options[$name] ?? $default;
}

function wc_get_order($id)
{
    return TestState::$orders[$id] ?? false;
}

function wc_get_order_statuses(): array
{
    return [
        'wc-pending' => 'Pending', 'wc-processing' => 'Processing', 'wc-payment-confirmed' => 'Payment Confirmed',
        'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled',
        'wc-refunded' => 'Refunded', 'wc-failed' => 'Failed',
    ];
}

function wc_get_orders(array $args): array
{
    $matches = [];
    foreach (TestState::$orders as $id => $order) {
        if ((string) $order->get_meta($args['meta_key']) === (string) $args['meta_value']) {
            $matches[] = $id;
        }
    }

    return array_slice($matches, 0, $args['limit'] ?? 1);
}

function wc_get_price_decimals(): int
{
    return 2;
}

function wc_get_logger()
{
    return new class {
        public array $entries = [];

        public function log($level, $message, $context = []): void
        {
            $this->entries[] = [$level, $message, $context];
        }
    };
}
