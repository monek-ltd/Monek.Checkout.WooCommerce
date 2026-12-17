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
use Monek\Checkout\Tests\InMemoryLockStore;
use Monek\Checkout\Tests\TokenMint;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WpStubState;

/**
 * The handler only completes an order when the verified claims carry an amount
 * and currency that match the order.
 */
final class ExpressCheckoutHandlerTest extends TestCase
{
    private ExpressVerificationStore $store;
    private ExpressCheckoutHandler $handler;

    protected function setUp(): void
    {
        WpStubState::reset();
        $this->store = new ExpressVerificationStore();
        $this->handler = new ExpressCheckoutHandler(
            new Logger(),
            $this->store,
            new ExpressPaymentVerifier(),
            new CurrencyFormatter(),
            new ExpressSingleUseGuard(new InMemoryLockStore())
        );
    }

    private function request(string $reference = 'ref1'): CheckoutRequest
    {
        return new CheckoutRequest('monek-checkout-express', 'express', '', 'sess1', '', $reference);
    }

    private function assertOrderUntouched(WC_Order $order): void
    {
        self::assertFalse($order->paymentCompleted, 'payment_complete() must not be called');
        self::assertFalse($order->saved, 'order must not be saved');
        self::assertArrayNotHasKey('_monek_payment_reference', $order->meta);
    }

    public function testMatchingClaimsCompleteTheOrder(): void
    {
        $this->store->remember('ref1', TokenMint::claims());
        $order = new WC_Order('49.99', 'GBP');
        $result = new PaymentResult();

        $this->handler->handle($this->request(), $order, $result);

        self::assertTrue($order->paymentCompleted);
        self::assertSame('success', $result->status);
        self::assertSame('tx1', $order->meta['_monek_transaction_id']);
    }

    /**
     * @dataProvider refusedClaims
     */
    public function testOrderIsRefused(array $claims, string $expectedMessage): void
    {
        $this->store->remember('ref1', $claims);
        $order = new WC_Order('49.99', 'GBP');

        try {
            $this->handler->handle($this->request(), $order, new PaymentResult());
            self::fail('Expected the handler to throw');
        } catch (\Exception $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
        }

        $this->assertOrderUntouched($order);
    }

    public static function refusedClaims(): array
    {
        return [
            'no amount' => [
                TokenMint::claims([], ['minorAmount']),
                'Payment amount could not be verified. Please try again.',
            ],
            'no currency' => [
                TokenMint::claims([], ['currencyCode']),
                'Payment currency could not be verified. Please try again.',
            ],
            'empty currency' => [
                TokenMint::claims(['currencyCode' => '']),
                'Payment currency could not be verified. Please try again.',
            ],
            'amount lower than order' => [
                TokenMint::claims(['minorAmount' => 1]),
                'Payment amount did not match the order. Please try again.',
            ],
            'wrong currency' => [
                TokenMint::claims(['currencyCode' => '840']),
                'Payment currency did not match the order. Please try again.',
            ],
        ];
    }

    public function testMissingAmountIsLoggedAsError(): void
    {
        $this->store->remember('ref1', TokenMint::claims([], ['minorAmount']));

        $this->handler->process($this->request(), new WC_Order());

        $errors = array_values(array_filter(WpStubState::$logs, static fn (array $l): bool => $l['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertStringContainsString('missing verified amount', $errors[0]['message']);
    }

    public function testLegacyProcessReportsFailureInsteadOfThrowing(): void
    {
        $this->store->remember('ref1', TokenMint::claims([], ['minorAmount']));
        $order = new WC_Order();

        $outcome = $this->handler->process($this->request(), $order);

        self::assertFalse($outcome['success']);
        self::assertSame('Payment amount could not be verified. Please try again.', $outcome['message']);
        $this->assertOrderUntouched($order);
    }

    public function testNoStoredVerificationIsRefused(): void
    {
        $order = new WC_Order();

        $outcome = $this->handler->process($this->request(), $order);

        self::assertFalse($outcome['success']);
        $this->assertOrderUntouched($order);
    }

    public function testRefusedVerificationIsNotKept(): void
    {
        $this->store->remember('ref1', TokenMint::claims([], ['minorAmount']));

        $this->handler->process($this->request(), new WC_Order());

        self::assertSame([], WpStubState::$transients, 'the marker is consumed even when the order is refused');
    }
}
