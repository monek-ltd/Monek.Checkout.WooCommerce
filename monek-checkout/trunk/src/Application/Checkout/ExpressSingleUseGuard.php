<?php

namespace Monek\Checkout\Application\Checkout;

use Monek\Checkout\Infrastructure\WordPress\Persistence\OptionsTableLockStore;

/**
 * Makes an express payment authorisation single use.
 *
 *  - A verification token (identified by its jti) is accepted by the
 *    verification route once.
 *  - A payment reference completes one order. The order meta is the lasting
 *    record; a lock covers the window before that meta is saved.
 *
 * Every check fails closed: if the lock store is unavailable, nothing is
 * accepted.
 */
class ExpressSingleUseGuard
{
    private const PAYMENT_REFERENCE_META_KEY = '_monek_payment_reference';
    private const TOKEN_KEY_PREFIX = 'token_';
    private const REFERENCE_KEY_PREFIX = 'ref_';
    private const TOKEN_TTL_MARGIN_SECONDS = 120;
    private const TOKEN_TTL_MAX_SECONDS = 3600;
    private const REFERENCE_LOCK_TTL_SECONDS = 86400;

    private ExpressLockStore $locks;

    public function __construct(?ExpressLockStore $locks = null)
    {
        $this->locks = $locks ?? new OptionsTableLockStore();
    }

    /**
     * Records the first use of a token until after it has expired.
     *
     * @return bool False when the token has been presented before.
     */
    public function claimToken(string $tokenId, int $tokenExpiresAt): bool
    {
        $tokenId = trim($tokenId);
        if ($tokenId === '') {
            return false;
        }

        $ttl = $tokenExpiresAt - time() + self::TOKEN_TTL_MARGIN_SECONDS;
        $ttl = max(self::TOKEN_TTL_MARGIN_SECONDS, min(self::TOKEN_TTL_MAX_SECONDS, $ttl));

        return $this->locks->acquire(self::TOKEN_KEY_PREFIX . md5($tokenId), '1', $ttl);
    }

    /**
     * @return bool True when the reference already belongs to an order other than $exceptOrderId.
     */
    public function isReferenceUsed(string $paymentReference, int $exceptOrderId = 0): bool
    {
        $paymentReference = trim($paymentReference);
        if ($paymentReference === '') {
            return true;
        }

        $owner = $this->locks->owner($this->referenceKey($paymentReference));
        if ($owner !== null && ($exceptOrderId === 0 || $owner !== (string) $exceptOrderId)) {
            return true;
        }

        return $this->findOrderWithReference($paymentReference, $exceptOrderId) !== null;
    }

    /**
     * Reserves the reference for one order. Calling it again for the same order
     * succeeds, so a checkout that failed part-way can be retried.
     *
     * @return bool False when another order holds, or has already used, the reference.
     */
    public function claimReference(string $paymentReference, int $orderId): bool
    {
        $paymentReference = trim($paymentReference);
        if ($paymentReference === '' || $orderId <= 0) {
            return false;
        }

        if ($this->findOrderWithReference($paymentReference, $orderId) !== null) {
            return false;
        }

        $key = $this->referenceKey($paymentReference);
        $owner = (string) $orderId;

        if ($this->locks->acquire($key, $owner, self::REFERENCE_LOCK_TTL_SECONDS)) {
            return true;
        }

        return $this->locks->owner($key) === $owner;
    }

    private function referenceKey(string $paymentReference): string
    {
        return self::REFERENCE_KEY_PREFIX . md5($paymentReference);
    }

    private function findOrderWithReference(string $paymentReference, int $exceptOrderId): ?int
    {
        if (! function_exists('wc_get_orders') || ! function_exists('wc_get_order_statuses')) {
            return null;
        }

        $query = [
            'limit' => 1,
            'return' => 'ids',
            'meta_key' => self::PAYMENT_REFERENCE_META_KEY,
            'meta_value' => $paymentReference,
            'type' => 'shop_order',
            'status' => array_keys(wc_get_order_statuses()),
        ];

        if ($exceptOrderId > 0) {
            $query['exclude'] = [$exceptOrderId];
        }

        $orders = wc_get_orders($query);
        if (! is_array($orders) || $orders === []) {
            return null;
        }

        return (int) $orders[0];
    }
}
