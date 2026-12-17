<?php

namespace Monek\Checkout\Tests\Unit;

use Monek\Checkout\Application\Checkout\ExpressSingleUseGuard;
use Monek\Checkout\Application\Checkout\ExpressVerificationStore;
use Monek\Checkout\Infrastructure\WordPress\RouteRegistrar\ExpressVerificationRouteRegistrar;
use Monek\Checkout\Tests\InMemoryLockStore;
use Monek\Checkout\Tests\TokenMint;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;
use WpStubState;

/**
 * The route stores a verification marker only for a token the verifier accepts.
 */
final class ExpressVerificationRouteRegistrarTest extends TestCase
{
    private const OPTION = 'woocommerce_monek-checkout_settings';

    protected function setUp(): void
    {
        WpStubState::reset();
        WpStubState::$options[self::OPTION] = [
            'secret_key' => TokenMint::SECRET,
        ];
    }

    private function post(array $claims, array $bodyOverrides = []): WP_REST_Response
    {
        $body = $bodyOverrides + [
            'verification' => TokenMint::mint($claims),
            'paymentReference' => 'ref1',
            'sessionId' => 'sess1',
        ];

        return (new ExpressVerificationRouteRegistrar(null, null, new ExpressSingleUseGuard(new InMemoryLockStore())))->handleAuthorise(new WP_REST_Request($body));
    }

    private function assertNothingStored(): void
    {
        self::assertSame([], WpStubState::$transients, 'no verification marker may be stored');
    }

    public function testValidTokenIsAcceptedAndStored(): void
    {
        $response = $this->post(TokenMint::claims());

        self::assertSame(200, $response->status);
        self::assertSame(['verified' => true], $response->data);

        $stored = (new ExpressVerificationStore())->consume('ref1');
        self::assertIsArray($stored);
        self::assertSame(4999, $stored['minorAmount']);
    }

    /**
     * @dataProvider rejectedTokens
     */
    public function testTokenIsRejectedWith401(array $claims, string $expectedError): void
    {
        $response = $this->post($claims);

        self::assertSame(401, $response->status);
        self::assertSame(['verified' => false, 'error' => $expectedError], $response->data);
        $this->assertNothingStored();
    }

    public static function rejectedTokens(): array
    {
        return [
            'no amount' => [TokenMint::claims([], ['minorAmount']), 'missing_amount'],
            'no currency' => [TokenMint::claims([], ['currencyCode']), 'missing_currency'],
        ];
    }

    public function testMissingSecretKeyFailsClosed(): void
    {
        WpStubState::$options[self::OPTION] = [];

        $response = $this->post(TokenMint::claims());

        self::assertSame(500, $response->status);
        $this->assertNothingStored();
    }

    public function testRejectionIsLoggedWithReason(): void
    {
        $this->post(TokenMint::claims([], ['minorAmount']));

        $warnings = array_values(array_filter(WpStubState::$logs, static fn (array $l): bool => $l['level'] === 'warning'));
        self::assertCount(1, $warnings);
        self::assertSame('missing_amount', $warnings[0]['context']['reason']);
    }
}
