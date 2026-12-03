<?php
// tests/Unit/Services/StripeWebhookSecretsTest.php
namespace Tests\Unit\Services;

use Core\Services\StripeService;
use Tests\TestCase;

/**
 * 3 Dec 2026: Stripe gives every webhook endpoint its own signing secret, but the site kept one and checked every
 * endpoint against it — a site with two endpoints (say tips and the store) silently rejected one endpoint's events.
 * The setting may now hold several secrets; a signature is accepted when it matches any of them.
 */
final class StripeWebhookSecretsTest extends TestCase
{
    private const PAYLOAD = '{"id":"evt_1","type":"checkout.session.expired"}';
    private const NOW = 1_800_000_000;

    private static function header(string $secret, int $t = self::NOW, string $payload = self::PAYLOAD): string
    {
        return "t=$t,v1=" . hash_hmac('sha256', "$t.$payload", $secret);
    }

    public function test_the_setting_splits_into_secrets(): void
    {
        $this->assertSame(['whsec_a'], StripeService::webhookSecrets('whsec_a'));
        $this->assertSame(['whsec_a', 'whsec_b', 'whsec_c'], StripeService::webhookSecrets(" whsec_a, whsec_b\nwhsec_c  whsec_a "));
        $this->assertSame([], StripeService::webhookSecrets('  '));
    }

    public function test_a_signature_by_any_listed_secret_is_accepted(): void
    {
        $secrets = ['whsec_tips', 'whsec_store'];
        $this->assertTrue(StripeService::signatureValid(self::PAYLOAD, self::header('whsec_tips'), $secrets, 300, self::NOW));
        $this->assertTrue(StripeService::signatureValid(self::PAYLOAD, self::header('whsec_store'), $secrets, 300, self::NOW),
            'the second endpoint must verify too — that is the bug this fixes');
    }

    public function test_anything_else_is_refused(): void
    {
        $secrets = ['whsec_tips', 'whsec_store'];
        $this->assertFalse(StripeService::signatureValid(self::PAYLOAD, self::header('whsec_other'), $secrets, 300, self::NOW), 'unknown secret');
        $this->assertFalse(StripeService::signatureValid(self::PAYLOAD . ' ', self::header('whsec_tips'), $secrets, 300, self::NOW), 'payload changed');
        $this->assertFalse(StripeService::signatureValid(self::PAYLOAD, self::header('whsec_tips', self::NOW - 301), $secrets, 300, self::NOW), 'too old');
        $this->assertFalse(StripeService::signatureValid(self::PAYLOAD, self::header('whsec_tips'), [], 300, self::NOW), 'no secret set');
        $this->assertFalse(StripeService::signatureValid(self::PAYLOAD, 'v1=abc', $secrets, 300, self::NOW), 'no timestamp');
        $this->assertFalse(StripeService::signatureValid('', self::header('whsec_tips', self::NOW, ''), $secrets, 300, self::NOW), 'empty payload');
    }
}
