<?php

namespace Monek\Checkout\Application\Checkout;

use Automattic\WooCommerce\Blocks\Payments\PaymentResult;
use Monek\Checkout\Infrastructure\WordPress\Gateway\MonekCheckoutGateway;
use Monek\Checkout\Domain\Checkout\CheckoutRequest;
use Monek\Checkout\Infrastructure\Logging\Logger;
use WC_Order;

class ExpressCheckoutHandler
{
    private Logger $logger;
    private ExpressVerificationStore $verificationStore;
    private ExpressPaymentVerifier $verifier;
    private CurrencyFormatter $currencyFormatter;
    private ExpressSingleUseGuard $singleUseGuard;

    public function __construct(
        Logger $logger,
        ExpressVerificationStore $verificationStore,
        ExpressPaymentVerifier $verifier,
        CurrencyFormatter $currencyFormatter,
        ?ExpressSingleUseGuard $singleUseGuard = null
    ) {
        $this->logger = $logger;
        $this->verificationStore = $verificationStore;
        $this->verifier = $verifier;
        $this->currencyFormatter = $currencyFormatter;
        $this->singleUseGuard = $singleUseGuard ?? new ExpressSingleUseGuard();
    }

    public function handle(CheckoutRequest $request, WC_Order $order, PaymentResult $result): void
    {
        $redirectUrl = $this->capture($request, $order);

        $result->set_status('success');
        $result->set_redirect_url($redirectUrl);
    }

    /**
     * Legacy (non-Blocks) entry point. Runs the same verify + order-completion core as
     * {@see handle()} but returns a plain array for WooCommerce's classic
     * process_payment() flow instead of mutating a Blocks PaymentResult.
     *
     * @return array{success:bool,message:?string,redirect:?string}
     */
    public function process(CheckoutRequest $request, WC_Order $order): array
    {
        try {
            $redirectUrl = $this->capture($request, $order);

            return [
                'success' => true,
                'message' => null,
                'redirect' => $redirectUrl,
            ];
        } catch (\Throwable $exception) {
            return [
                'success' => false,
                'message' => $exception->getMessage(),
                'redirect' => null,
            ];
        }
    }

    /**
     * Shared verify + order-completion core. Single source of truth for the express
     * order meta and payment_complete().
     *
     * @return string The order-received redirect URL.
     * @throws \Exception When the payment reference is missing or verification fails.
     */
    private function capture(CheckoutRequest $request, WC_Order $order): string
    {
        $paymentReference = $request->getPaymentReference();
        if ($paymentReference === '') {
            $this->logger->error('Express checkout missing payment reference');
            throw new \Exception(esc_html__('Missing payment reference.', 'monek-checkout'));
        }

        if ($this->isVerificationRequired()) {
            $this->assertVerified($paymentReference, $order);
        } else {
            $this->logger->warning('Express checkout verification disabled via filter', [
                'reference' => $paymentReference,
            ]);
        }

        $this->assertReferenceUnused($paymentReference, $order);

        $order->set_payment_method(MonekCheckoutGateway::EXPRESS_ID);
        // This needs to be set dynamically when Google Pay is supported
        $order->set_payment_method_title('Apple Pay'); 
        $order->update_meta_data('_monek_session', $request->getSessionIdentifier());
        $order->update_meta_data('_monek_payment_reference', $paymentReference);
        $order->add_order_note(sprintf('Express payment (Apple Pay) reference set: %s', $paymentReference));
        $order->payment_complete();
        $order->save();

        $redirectUrl = $order->get_checkout_order_received_url();

        $this->logger->info('Express checkout successful', [
            'order_id' => $order->get_id(),
            'redirect' => $redirectUrl,
        ]);

        return $redirectUrl;
    }

    /**
     * A payment reference completes one order only.
     */
    private function assertReferenceUnused(string $paymentReference, WC_Order $order): void
    {
        if ($this->singleUseGuard->claimReference($paymentReference, (int) $order->get_id())) {
            return;
        }

        $this->logger->error('Express checkout payment reference already used', [
            'reference' => $paymentReference,
            'order_id' => $order->get_id(),
        ]);
        throw new \Exception(esc_html__('This payment has already been used for an order.', 'monek-checkout'));
    }

    private function assertVerified(string $paymentReference, WC_Order $order): void
    {
        $claims = $this->verificationStore->consume($paymentReference);
        if ($claims === null) {
            $this->logger->error('Express checkout not verified', ['reference' => $paymentReference]);
            throw new \Exception(esc_html__('Payment could not be verified. Please try again.', 'monek-checkout'));
        }
    
        $this->assertAmountMatches($claims, $order, $paymentReference);

        $transactionId = $this->verifier->readTransactionId($claims);
        if ($transactionId !== '') {
            $order->update_meta_data('_monek_transaction_id', $transactionId);
            $order->add_order_note(sprintf('Express payment verified (txn: %s).', $transactionId));
        } else {
            $order->add_order_note('Express payment verified.');
        }

        $tokenTransactionId = $this->verifier->readTokenTransactionId($claims);
        if ($tokenTransactionId !== '') {
            $order->update_meta_data('_express_token_transaction_id', $tokenTransactionId);
            $order->add_order_note(sprintf('Express token transaction verified (txn: %s).', $tokenTransactionId));
        }
    }

    private function assertAmountMatches(array $claims, WC_Order $order, string $paymentReference): void
    {
        $expectedMinor = $this->verifier->readMinorAmount($claims);
        if ($expectedMinor === null) {
            $this->logger->error('Express checkout missing verified amount; refusing to complete order', [
                'reference' => $paymentReference,
            ]);
            throw new \Exception(esc_html__('Payment amount could not be verified. Please try again.', 'monek-checkout'));
        }

        $currencyCode = $order->get_currency();
        $orderMinor = $this->currencyFormatter->toMinorUnits($order->get_total(), $currencyCode);

        if ($expectedMinor !== $orderMinor) {
            $this->logger->error('Express checkout amount mismatch', [
                'reference' => $paymentReference,
                'verified_minor' => $expectedMinor,
                'order_minor' => $orderMinor,
            ]);
            throw new \Exception(esc_html__('Payment amount did not match the order. Please try again.', 'monek-checkout'));
        }

        $expectedCurrency = $this->verifier->readCurrencyCode($claims);
        if ($expectedCurrency === '') {
            $this->logger->error('Express checkout missing verified currency; refusing to complete order', [
                'reference' => $paymentReference,
            ]);
            throw new \Exception(esc_html__('Payment currency could not be verified. Please try again.', 'monek-checkout'));
        }

        $orderCurrency = $this->currencyFormatter->getNumericCurrencyCode($currencyCode);
        if (! hash_equals($orderCurrency, $expectedCurrency)) {
            $this->logger->error('Express checkout currency mismatch', [
                'reference' => $paymentReference,
                'verified_currency' => $expectedCurrency,
                'order_currency' => $orderCurrency,
            ]);
            throw new \Exception(esc_html__('Payment currency did not match the order. Please try again.', 'monek-checkout'));
        }
    }

    private function isVerificationRequired(): bool
    {
        $required = true;

        if (function_exists('apply_filters')) {
            $required = (bool) apply_filters('monek_express_require_verification', $required);
        }

        return $required;
    }
}
