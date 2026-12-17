<?php

namespace Monek\Checkout\Tests\Unit;

use Monek\Checkout\Application\Checkout\ExpressPaymentVerifier;
use Monek\Checkout\Tests\TokenMint;
use PHPUnit\Framework\TestCase;

/**
 * Covers which tokens the verifier accepts and the reason given for each
 * rejection.
 */
final class ExpressPaymentVerifierTest extends TestCase
{
    private const EXPECTATIONS = [
        'paymentReference' => 'ref1',
        'sessionId' => 'sess1',
    ];

    private function verify(array $claims, array $expectations = self::EXPECTATIONS, string $signedWith = TokenMint::SECRET): array
    {
        return (new ExpressPaymentVerifier())->verify(
            TokenMint::mint($claims, $signedWith),
            TokenMint::SECRET,
            $expectations
        );
    }

    public function testFullTokenIsVerified(): void
    {
        $result = $this->verify(TokenMint::claims());

        self::assertTrue($result['verified']);
        self::assertSame('verified', $result['reason']);
        self::assertSame(4999, $result['claims']['minorAmount']);
    }

    /**
     * @dataProvider rejectedTokens
     */
    public function testTokenIsRejected(array $claims, string $expectedReason): void
    {
        $result = $this->verify($claims);

        self::assertFalse($result['verified']);
        self::assertSame($expectedReason, $result['reason']);
    }

    public static function rejectedTokens(): array
    {
        return [
            'no amount' => [TokenMint::claims([], ['minorAmount']), 'missing_amount'],
            'null amount' => [TokenMint::claims(['minorAmount' => null]), 'missing_amount'],
            'non-numeric amount' => [TokenMint::claims(['minorAmount' => 'lots']), 'missing_amount'],
            'empty-string amount' => [TokenMint::claims(['minorAmount' => '']), 'missing_amount'],
            'array amount' => [TokenMint::claims(['minorAmount' => [4999]]), 'missing_amount'],

            'no currency' => [TokenMint::claims([], ['currencyCode']), 'missing_currency'],
            'empty currency' => [TokenMint::claims(['currencyCode' => '']), 'missing_currency'],
            'array currency' => [TokenMint::claims(['currencyCode' => ['826']]), 'missing_currency'],

            'no exp' => [TokenMint::claims([], ['exp']), 'expired'],
            'expired beyond leeway' => [TokenMint::claims(['exp' => time() - 120]), 'expired'],
            'not approved' => [TokenMint::claims(['result' => 'Declined']), 'not_approved'],
            'reference mismatch' => [TokenMint::claims(['paymentReference' => 'other']), 'reference_mismatch'],
            'session mismatch' => [TokenMint::claims(['sessionId' => 'other']), 'session_mismatch'],
        ];
    }

    public function testAmountAliasIsAccepted(): void
    {
        $result = $this->verify(TokenMint::claims(['amount' => 4999], ['minorAmount']));

        self::assertTrue($result['verified']);
    }

    public function testExpiryWithinLeewayIsAccepted(): void
    {
        self::assertTrue($this->verify(TokenMint::claims(['exp' => time() - 30]))['verified']);
    }

    public function testTokenSignedWithAnotherSecretIsRejected(): void
    {
        $result = $this->verify(TokenMint::claims(), self::EXPECTATIONS, 'another-secret');

        self::assertSame('signature_mismatch', $result['reason']);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        [$header, , $signature] = explode('.', TokenMint::mint(TokenMint::claims()));
        $alteredPayload = TokenMint::b64(json_encode(TokenMint::claims(['minorAmount' => 1])));

        $result = (new ExpressPaymentVerifier())->verify(
            $header . '.' . $alteredPayload . '.' . $signature,
            TokenMint::SECRET,
            self::EXPECTATIONS
        );

        self::assertSame('signature_mismatch', $result['reason']);
    }

    public function testAlgNoneIsRejected(): void
    {
        $token = TokenMint::mint(TokenMint::claims(), TokenMint::SECRET, ['alg' => 'none', 'typ' => 'JWT']);

        $result = (new ExpressPaymentVerifier())->verify($token, TokenMint::SECRET, self::EXPECTATIONS);

        self::assertSame('unsupported_algorithm', $result['reason']);
    }

    public function testCurrencyAliasIsAccepted(): void
    {
        $result = $this->verify(TokenMint::claims(['currency' => '826'], ['currencyCode']));

        self::assertTrue($result['verified']);
    }
}
