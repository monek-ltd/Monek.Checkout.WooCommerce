<?php

namespace Monek\Checkout\Tests\Unit;

use Automattic\WooCommerce\Blocks\Payments\PaymentResult;
use Monek\Checkout\Application\Checkout\CurrencyFormatter;
use Monek\Checkout\Application\Checkout\ExpressCheckoutHandler;
use Monek\Checkout\Application\Checkout\ExpressPaymentVerifier;
use Monek\Checkout\Application\Checkout\ExpressSingleUseGuard;
use Monek\Checkout\Application\Checkout\ExpressVerificationStore;
use Monek\Checkout\Domain\Checkout\CheckoutRequest;
use Monek\Checkout\Infrastructure\Logging\Logger;
use Monek\Checkout\Infrastructure\WordPress\RouteRegistrar\ExpressVerificationRouteRegistrar;
use Monek\Checkout\Tests\InMemoryLockStore;
use Monek\Checkout\Tests\TokenMint;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;
use WpStubState;

/**
 * Runs the express flow end to end: the verification route followed by the
 * checkout handler, sharing the same verification store.
 */
final class ExpressCheckoutFlowTest extends TestCase
{
    private const SESSION = 'sess-flow-1';
    private const REFERENCE = 'MNK-wc-1-00000000-0000-0000-0000-000000000000';

    private ExpressSingleUseGuard $guard;

    protected function setUp(): void
    {
        WpStubState::reset();
        $this->guard = new ExpressSingleUseGuard(new InMemoryLockStore());
        WpStubState::$options['woocommerce_monek-checkout_settings'] = [
            'secret_key' => TokenMint::SECRET,
        ];
    }

    private function claims(?int $minorAmount): array
    {
        $remove = $minorAmount === null ? ['minorAmount'] : [];

        return TokenMint::claims([
            'sessionId' => self::SESSION,
            'paymentReference' => self::REFERENCE,
            'minorAmount' => $minorAmount,
        ], $remove);
    }

    private function authorise(array $claims): WP_REST_Response
    {
        return (new ExpressVerificationRouteRegistrar(null, null, $this->guard))->handleAuthorise(new WP_REST_Request([
            'verification' => TokenMint::mint($claims),
            'sessionId' => self::SESSION,
            'paymentReference' => self::REFERENCE,
        ]));
    }

    private function checkout(WC_Order $order): PaymentResult
    {
        $handler = new ExpressCheckoutHandler(
            new Logger(),
            new ExpressVerificationStore(),
            new ExpressPaymentVerifier(),
            new CurrencyFormatter(),
            $this->guard
        );
        $result = new PaymentResult();
        $handler->handle(
            new CheckoutRequest('monek-checkout', 'express', '', self::SESSION, '', self::REFERENCE),
            $order,
            $result
        );

        return $result;
    }

    private function assertCheckoutRefused(WC_Order $order, string $expectedMessage): void
    {
        try {
            $this->checkout($order);
            self::fail('Checkout completed an order it should have refused');
        } catch (\Exception $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
        }

        self::assertFalse($order->paymentCompleted);
    }

    public function testTokenWithoutAmountIsNotStored(): void
    {
        $response = $this->authorise($this->claims(null));

        self::assertSame(401, $response->status);
        self::assertFalse($response->data['verified']);
        self::assertSame([], WpStubState::$transients);
    }

    public function testOrderIsRefusedAfterARejectedAuthorise(): void
    {
        $this->authorise($this->claims(null));

        $this->assertCheckoutRefused(
            new WC_Order('49.99', 'GBP'),
            'Payment could not be verified. Please try again.'
        );
    }

    /**
     * The handler checks the stored claims itself and does not rely on the
     * route having rejected them.
     */
    public function testOrderIsRefusedWhenStoredClaimsHaveNoAmount(): void
    {
        (new ExpressVerificationStore())->remember(self::REFERENCE, $this->claims(null));

        $this->assertCheckoutRefused(
            new WC_Order('49.99', 'GBP'),
            'Payment amount could not be verified. Please try again.'
        );
    }

    public function testOrderIsRefusedWhenAuthorisedAmountDiffersFromOrderTotal(): void
    {
        self::assertSame(200, $this->authorise($this->claims(1))->status);

        $this->assertCheckoutRefused(
            new WC_Order('49.99', 'GBP'),
            'Payment amount did not match the order. Please try again.'
        );
    }

    public function testOrderCompletesWhenAuthorisedAmountMatchesOrderTotal(): void
    {
        $this->authorise($this->claims(4999));
        $order = new WC_Order('49.99', 'GBP');

        self::assertSame('success', $this->checkout($order)->status);
        self::assertTrue($order->paymentCompleted);
    }
}
