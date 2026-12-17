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
 * Runs the verification route and the checkout handler together, sharing one
 * verification store and one single-use guard, as they do in a real request cycle.
 */
final class ExpressSingleUseFlowTest extends TestCase
{
    private const REFERENCE = 'MNK-wc-1-00000000-0000-0000-0000-000000000000';

    private InMemoryLockStore $locks;
    private ExpressSingleUseGuard $guard;

    protected function setUp(): void
    {
        WpStubState::reset();
        WpStubState::$options['woocommerce_monek-checkout_settings'] = ['secret_key' => TokenMint::SECRET];
        $this->locks = new InMemoryLockStore();
        $this->guard = new ExpressSingleUseGuard($this->locks);
    }

    private function claims(array $overrides = [], array $remove = []): array
    {
        return TokenMint::claims($overrides + ['paymentReference' => self::REFERENCE, 'jti' => 'jti-1'], $remove);
    }

    private function authorise(array $claims, string $reference = self::REFERENCE): WP_REST_Response
    {
        $route = new ExpressVerificationRouteRegistrar(null, null, $this->guard);

        return $route->handleAuthorise(new WP_REST_Request([
            'verification' => TokenMint::mint($claims),
            'sessionId' => 'sess1',
            'paymentReference' => $reference,
        ]));
    }

    private function checkout(WC_Order $order, string $reference = self::REFERENCE): array
    {
        $handler = new ExpressCheckoutHandler(
            new Logger(),
            new ExpressVerificationStore(),
            new ExpressPaymentVerifier(),
            new CurrencyFormatter(),
            $this->guard
        );

        return $handler->process(new CheckoutRequest('monek-checkout', 'express', '', 'sess1', '', $reference), $order);
    }

    public function testOnePaymentCompletesOneOrder(): void
    {
        self::assertSame(200, $this->authorise($this->claims())->status);
        $order = new WC_Order('49.99', 'GBP', 10);

        $outcome = $this->checkout($order);

        self::assertTrue($outcome['success']);
        self::assertTrue($order->paymentCompleted);
        self::assertSame(self::REFERENCE, $order->meta['_monek_payment_reference']);
    }

    public function testSameTokenIsRejectedTheSecondTime(): void
    {
        $this->authorise($this->claims());

        $response = $this->authorise($this->claims());

        self::assertSame(409, $response->status);
        self::assertSame(['verified' => false, 'error' => 'token_used'], $response->data);
    }

    public function testRejectedRepeatDoesNotDisturbTheFirstVerification(): void
    {
        $this->authorise($this->claims());
        $this->authorise($this->claims());

        self::assertTrue($this->checkout(new WC_Order('49.99', 'GBP', 10))['success']);
    }

    public function testTokenCannotBeUsedAgainAfterItsOrderIsPlaced(): void
    {
        $this->authorise($this->claims());
        $this->checkout(new WC_Order('49.99', 'GBP', 10));

        $response = $this->authorise($this->claims());

        self::assertSame(409, $response->status);
        self::assertSame('reference_used', $response->data['error']);
        self::assertSame([], WpStubState::$transients);
    }

    public function testSecondOrderOfTheSameValueIsRefused(): void
    {
        $this->authorise($this->claims());
        $first = new WC_Order('49.99', 'GBP', 10);
        $this->checkout($first);

        $this->authorise($this->claims());
        $second = new WC_Order('49.99', 'GBP', 11);
        $outcome = $this->checkout($second);

        self::assertTrue($first->paymentCompleted);
        self::assertFalse($outcome['success']);
        self::assertFalse($second->paymentCompleted);
        self::assertFalse($second->saved);
    }

    /**
     * The handler does not rely on the route: even with a verification marker
     * in place, a reference that already belongs to an order is refused.
     */
    public function testHandlerRefusesAUsedReferenceEvenWithAStoredVerification(): void
    {
        $this->authorise($this->claims());
        $this->checkout(new WC_Order('49.99', 'GBP', 10));
        (new ExpressVerificationStore())->remember(self::REFERENCE, $this->claims());

        $second = new WC_Order('49.99', 'GBP', 11);
        $outcome = $this->checkout($second);

        self::assertFalse($outcome['success']);
        self::assertSame('This payment has already been used for an order.', $outcome['message']);
        self::assertFalse($second->paymentCompleted);
    }

    public function testUsedReferenceIsStillRefusedAfterTheLockHasLapsed(): void
    {
        $this->authorise($this->claims());
        $this->checkout(new WC_Order('49.99', 'GBP', 10));
        $this->locks->now += 86400 * 7;
        (new ExpressVerificationStore())->remember(self::REFERENCE, $this->claims());

        $second = new WC_Order('49.99', 'GBP', 11);

        self::assertFalse($this->checkout($second)['success']);
        self::assertFalse($second->paymentCompleted);
    }

    public function testTwoOrdersHoldingTheSameVerificationCannotBothComplete(): void
    {
        // Both requests have got past verification before either completes.
        $this->authorise($this->claims());
        self::assertTrue($this->guard->claimReference(self::REFERENCE, 10));

        $other = new WC_Order('49.99', 'GBP', 11);

        self::assertFalse($this->checkout($other)['success']);
        self::assertFalse($other->paymentCompleted);
    }

    public function testADifferentPaymentIsUnaffected(): void
    {
        $this->authorise($this->claims());
        $this->checkout(new WC_Order('49.99', 'GBP', 10));

        $otherReference = 'MNK-wc-2-00000000-0000-0000-0000-000000000000';
        $response = $this->authorise($this->claims(['paymentReference' => $otherReference, 'jti' => 'jti-2']), $otherReference);
        $order = new WC_Order('49.99', 'GBP', 11);

        self::assertSame(200, $response->status);
        self::assertTrue($this->checkout($order, $otherReference)['success']);
    }

    public function testTokenWithoutAnIdIsRejected(): void
    {
        $response = $this->authorise($this->claims([], ['jti']));

        self::assertSame(401, $response->status);
        self::assertSame('missing_token_id', $response->data['error']);
        self::assertSame([], WpStubState::$transients);
    }

    public function testNonceIsAcceptedAsTheTokenId(): void
    {
        $claims = $this->claims(['nonce' => 'nonce-1'], ['jti']);

        self::assertSame(200, $this->authorise($claims)->status);
        self::assertSame(409, $this->authorise($claims)->status);
    }

    public function testInvalidTokenDoesNotUseUpTheTokenId(): void
    {
        $this->authorise($this->claims(['result' => 'Declined']));

        self::assertSame([], $this->locks->locks);
        self::assertSame(200, $this->authorise($this->claims())->status);
    }

    public function testNothingIsAcceptedWhenTheLockStoreIsUnavailable(): void
    {
        $this->locks->available = false;

        self::assertSame(409, $this->authorise($this->claims())->status);
        self::assertSame([], WpStubState::$transients);

        (new ExpressVerificationStore())->remember(self::REFERENCE, $this->claims());
        $order = new WC_Order('49.99', 'GBP', 10);

        self::assertFalse($this->checkout($order)['success']);
        self::assertFalse($order->paymentCompleted);
    }

    public function testRejectionsAreLogged(): void
    {
        $this->authorise($this->claims());
        $this->authorise($this->claims());

        $reasons = array_column(array_column(
            array_filter(WpStubState::$logs, static fn (array $l): bool => $l['level'] === 'warning'),
            'context'
        ), 'reason');

        self::assertSame(['token_used'], $reasons);
    }
}
