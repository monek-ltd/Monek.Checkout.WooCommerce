<?php

namespace Monek\Checkout\Tests\Unit;

use Monek\Checkout\Application\Checkout\ExpressSingleUseGuard;
use Monek\Checkout\Tests\InMemoryLockStore;
use PHPUnit\Framework\TestCase;
use WpStubState;

final class ExpressSingleUseGuardTest extends TestCase
{
    private InMemoryLockStore $locks;
    private ExpressSingleUseGuard $guard;

    protected function setUp(): void
    {
        WpStubState::reset();
        $this->locks = new InMemoryLockStore();
        $this->guard = new ExpressSingleUseGuard($this->locks);
    }

    public function testTokenIsAcceptedOnce(): void
    {
        self::assertTrue($this->guard->claimToken('jti-1', time() + 600));
        self::assertFalse($this->guard->claimToken('jti-1', time() + 600));
    }

    public function testDifferentTokensAreIndependent(): void
    {
        self::assertTrue($this->guard->claimToken('jti-1', time() + 600));
        self::assertTrue($this->guard->claimToken('jti-2', time() + 600));
    }

    public function testEmptyTokenIdIsNeverAccepted(): void
    {
        self::assertFalse($this->guard->claimToken('', time() + 600));
        self::assertFalse($this->guard->claimToken('   ', time() + 600));
    }

    public function testTokenIsRememberedUntilAfterItExpires(): void
    {
        $this->guard->claimToken('jti-1', time() + 600);

        $ttl = array_values($this->locks->locks)[0]['ttl'];
        self::assertGreaterThan(600, $ttl);
        self::assertLessThanOrEqual(3600, $ttl);
    }

    /**
     * @dataProvider unusualExpiries
     */
    public function testTokenLifetimeIsBounded(int $expiresInSeconds, int $expectedTtl): void
    {
        $this->guard->claimToken('jti-1', time() + $expiresInSeconds);

        self::assertSame($expectedTtl, array_values($this->locks->locks)[0]['ttl']);
    }

    public static function unusualExpiries(): array
    {
        return [
            'already expired' => [-500, 120],
            'far in the future' => [86400 * 30, 3600],
        ];
    }

    public function testTokenIsRefusedWhenTheLockStoreIsUnavailable(): void
    {
        $this->locks->available = false;

        self::assertFalse($this->guard->claimToken('jti-1', time() + 600));
    }

    public function testReferenceIsClaimedByOneOrder(): void
    {
        self::assertTrue($this->guard->claimReference('ref-1', 10));
        self::assertFalse($this->guard->claimReference('ref-1', 11));
    }

    public function testSameOrderCanClaimItsReferenceAgain(): void
    {
        self::assertTrue($this->guard->claimReference('ref-1', 10));
        self::assertTrue($this->guard->claimReference('ref-1', 10));
    }

    public function testReferenceOnASavedOrderIsRefusedAfterTheLockHasLapsed(): void
    {
        $this->guard->claimReference('ref-1', 10);
        WpStubState::$orderReferences[10] = 'ref-1';
        $this->locks->now += 86400 * 2;

        self::assertFalse($this->guard->claimReference('ref-1', 11));
        self::assertTrue($this->guard->claimReference('ref-1', 10));
    }

    public function testReferenceWithoutAnOrderCanBeClaimedOnceTheLockHasLapsed(): void
    {
        $this->guard->claimReference('ref-1', 10);
        $this->locks->now += 86400 * 2;

        self::assertTrue($this->guard->claimReference('ref-1', 11));
    }

    public function testReferenceIsRefusedWithoutAnOrderId(): void
    {
        self::assertFalse($this->guard->claimReference('ref-1', 0));
        self::assertFalse($this->guard->claimReference('', 10));
    }

    public function testReferenceIsRefusedWhenTheLockStoreIsUnavailable(): void
    {
        $this->locks->available = false;

        self::assertFalse($this->guard->claimReference('ref-1', 10));
    }

    public function testIsReferenceUsed(): void
    {
        self::assertFalse($this->guard->isReferenceUsed('ref-1'));

        $this->guard->claimReference('ref-1', 10);

        self::assertTrue($this->guard->isReferenceUsed('ref-1'));
        self::assertFalse($this->guard->isReferenceUsed('ref-1', 10));
        self::assertTrue($this->guard->isReferenceUsed('ref-1', 11));
        self::assertFalse($this->guard->isReferenceUsed('ref-2'));
    }

    public function testIsReferenceUsedSeesSavedOrders(): void
    {
        WpStubState::$orderReferences[10] = 'ref-1';

        self::assertTrue($this->guard->isReferenceUsed('ref-1'));
        self::assertFalse($this->guard->isReferenceUsed('ref-1', 10));
    }

    public function testEmptyReferenceCountsAsUsed(): void
    {
        self::assertTrue($this->guard->isReferenceUsed(''));
    }
}
