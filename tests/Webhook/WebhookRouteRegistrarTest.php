<?php

use Monek\Checkout\Infrastructure\WordPress\Webhook\WebhookRouteRegistrar;
use PHPUnit\Framework\TestCase;

final class WebhookRouteRegistrarTest extends TestCase
{
    private const SIGNING_SECRET = 'test-signing-secret';
    private const ORDER_ID = 101;
    private const PAYMENT_REFERENCE = 'WOO-ORDER-101';
    private const SALE_CROSS_REFERENCE = 'SALE-XREF-1';

    private WebhookRouteRegistrar $registrar;
    private int $deliveryCounter = 0;

    protected function setUp(): void
    {
        TestState::reset();
        TestState::$options['woocommerce_monek-checkout_settings'] = [
            'svix_signing_secret' => 'whsec_' . base64_encode(self::SIGNING_SECRET),
        ];
        $this->registrar = new WebhookRouteRegistrar();
    }

    public function testSaleSuccessConfirmsPendingOrderAndStoresCrossReference(): void
    {
        $order = $this->createOrder('pending', ['_monek_transaction_id' => '']);

        $this->deliver($this->saleSuccess());

        $this->assertSame('payment-confirmed', $order->get_status());
        $this->assertSame(self::SALE_CROSS_REFERENCE, $order->get_meta('_monek_transaction_id'));
    }

    public function testFirstSaleSuccessMovesProcessingOrderToPaymentConfirmed(): void
    {
        $order = $this->createOrder('processing', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        $this->deliver($this->saleSuccess());

        $this->assertSame('payment-confirmed', $order->get_status());
    }

    public function testSaleSuccessDoesNotOverwriteExistingTransactionId(): void
    {
        $order = $this->createOrder('pending', ['_monek_transaction_id' => 'FROM-API-RESPONSE']);

        $this->deliver($this->saleSuccess());

        $this->assertSame('FROM-API-RESPONSE', $order->get_meta('_monek_transaction_id'));
    }

    public function testLateSaleSuccessLeavesCompletedOrderUnchanged(): void
    {
        $order = $this->createOrder('completed');

        $this->deliver($this->saleSuccess());

        $this->assertSame('completed', $order->get_status());
    }

    public function testSecondSaleSuccessLeavesOrderUnchangedAfterMerchantMovedIt(): void
    {
        $order = $this->createOrder('pending');
        $this->deliver($this->saleSuccess());
        $order->set_status_directly('processing');

        $this->deliver($this->saleSuccess());

        $this->assertSame('processing', $order->get_status());
        $this->assertNoteContains('already confirmed', $order);
    }

    public function testSaleSuccessWithMismatchedAmountHoldsPendingOrder(): void
    {
        $order = $this->createOrder('pending');

        $this->deliver($this->saleSuccess(['Amount' => '999']));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertNoteContains('does not match order total', $order);
        $this->assertNotSame('yes', $order->get_meta('_monek_sale_confirmed'));
    }

    public function testSaleSuccessWithMismatchedCurrencyHoldsPendingOrder(): void
    {
        $order = $this->createOrder('pending');

        $this->deliver($this->saleSuccess(['CurrencyCode' => '978']));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertNoteContains('does not match order currency', $order);
    }

    public function testSaleSuccessWithMismatchLeavesProcessingOrderUnchanged(): void
    {
        $order = $this->createOrder('processing');

        $this->deliver($this->saleSuccess(['Amount' => '999']));

        $this->assertSame('processing', $order->get_status());
        $this->assertNoteContains('does not match order total', $order);
    }

    public function testRefundWithoutCrossReferenceIsNotApplied(): void
    {
        $order = $this->createOrder('payment-confirmed', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        $this->deliver($this->refundSuccess('', '1000'));

        $this->assertSame('payment-confirmed', $order->get_status());
        $this->assertSame('', $order->get_meta('_monek_refund_amounts'));
        $this->assertNoteContains('no CrossReference', $order);
    }

    public function testRefundInAnotherCurrencyIsNotApplied(): void
    {
        $order = $this->createOrder('payment-confirmed', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        $this->deliver($this->refundSuccess('REFUND-1', '1000', '978'));

        $this->assertSame('payment-confirmed', $order->get_status());
        $this->assertSame('', $order->get_meta('_monek_refund_amounts'));
    }

    public function testRedeliveredPartialRefundIsNotCountedTwice(): void
    {
        $order = $this->createOrder('payment-confirmed', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        $this->deliver($this->refundSuccess('REFUND-1', '500'));
        $this->deliver($this->refundSuccess('REFUND-1', '500'));

        $this->assertSame('payment-confirmed', $order->get_status());
        $this->assertSame(['REFUND-1' => 500], $order->get_meta('_monek_refund_amounts'));
    }

    public function testDistinctPartialRefundsReachingTotalMarkOrderRefunded(): void
    {
        $order = $this->createOrder('payment-confirmed', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        $this->deliver($this->refundSuccess('REFUND-1', '400'));
        $this->deliver($this->refundSuccess('REFUND-2', '600'));

        $this->assertSame('refunded', $order->get_status());
    }

    public function testRefundReconcilesForOrderWhoseCheckoutTimedOut(): void
    {
        $order = $this->createOrder('pending', ['_monek_transaction_id' => '']);

        $this->deliver($this->saleSuccess());
        $this->deliver($this->refundSuccess('REFUND-1', '1000'));

        $this->assertSame('refunded', $order->get_status());
    }

    public function testNonConsecutiveReplayIsIgnored(): void
    {
        $order = $this->createOrder('pending');
        $eventA = $this->saleSuccess();

        $this->deliver($eventA, 'msg_A');
        $this->deliver($this->refundSuccess('REFUND-1', '400'), 'msg_B');
        $response = $this->deliver($eventA, 'msg_A');

        $this->assertSame('duplicate', $response->get_data()['status']);
        $this->assertSame(['msg_A', 'msg_B'], $order->get_meta('_monek_processed_svix_ids'));
    }

    public function testDeliveryRecordedByOlderPluginVersionIsIgnored(): void
    {
        $this->createOrder('pending', ['_monek_last_svix_id' => 'msg_legacy']);

        $response = $this->deliver($this->saleSuccess(), 'msg_legacy');

        $this->assertSame('duplicate', $response->get_data()['status']);
    }

    public function testProcessedDeliveryIdsAreCapped(): void
    {
        $order = $this->createOrder('payment-confirmed', ['_monek_transaction_id' => self::SALE_CROSS_REFERENCE]);

        for ($i = 0; $i < 60; $i++) {
            $this->deliver($this->refundSuccess('REFUND-' . $i, '1'), 'msg_' . $i);
        }

        $processed = $order->get_meta('_monek_processed_svix_ids');
        $this->assertCount(50, $processed);
        $this->assertSame('msg_59', end($processed));
    }

    public function testUnsignedWebhookIsRejected(): void
    {
        $this->createOrder('pending');
        $request = new WP_REST_Request(json_encode($this->saleSuccess()), []);

        $response = $this->registrar->handleWebhook($request);

        $this->assertSame(401, $response->get_status());
    }

    private function assertNoteContains(string $needle, FakeOrder $order): void
    {
        $this->assertStringContainsString($needle, implode("\n", $order->notes));
    }

    private function createOrder(string $status, array $meta = []): FakeOrder
    {
        $order = new FakeOrder(self::ORDER_ID, $status, '10.00', 'GBP');
        $order->meta = $meta + [
            '_monek_payment_reference' => self::PAYMENT_REFERENCE,
            '_monek_transaction_id' => self::SALE_CROSS_REFERENCE,
        ];
        TestState::$orders[self::ORDER_ID] = $order;

        return $order;
    }

    private function saleSuccess(array $overrides = []): array
    {
        return [
            'EventType' => 'sale.success',
            'Data' => $overrides + [
                'Amount' => '1000',
                'CurrencyCode' => '826',
                'CrossReference' => self::SALE_CROSS_REFERENCE,
                'PaymentReference' => self::PAYMENT_REFERENCE,
                'ResponseCode' => '00',
            ],
        ];
    }

    private function refundSuccess(string $crossReference, string $amount, string $currency = '826'): array
    {
        return [
            'EventType' => 'refund.success',
            'Data' => [
                'Amount' => $amount,
                'CurrencyCode' => $currency,
                'CrossReference' => $crossReference,
                'ParentReference' => self::SALE_CROSS_REFERENCE,
                'ResponseCode' => '00',
            ],
        ];
    }

    // Signs the payload the way Svix does and passes it to the handler
    private function deliver(array $event, ?string $svixId = null): WP_REST_Response
    {
        $svixId ??= 'msg_' . (++$this->deliveryCounter);
        $timestamp = (string) time();
        $body = json_encode($event);
        $signature = base64_encode(hash_hmac('sha256', $svixId . '.' . $timestamp . '.' . $body, self::SIGNING_SECRET, true));

        $request = new WP_REST_Request($body, [
            'svix-id' => $svixId,
            'svix-timestamp' => $timestamp,
            'svix-signature' => 'v1,' . $signature,
        ]);

        return $this->registrar->handleWebhook($request);
    }
}
