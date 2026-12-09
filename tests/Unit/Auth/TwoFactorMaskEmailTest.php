<?php
declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Controllers\TwoFactorController;
use PHPUnit\Framework\TestCase;

/**
 * The email-code sign-in step showed the address as "me*****@example.test@" (9 Dec 2026 click-through):
 * maskEmail() split $email . '@', so the domain kept the extra @.
 */
final class TwoFactorMaskEmailTest extends TestCase
{
    public function test_the_masked_address_has_one_at_sign(): void
    {
        if (!class_exists(TwoFactorController::class)) {
            require_once dirname(__DIR__, 3) . '/app/Controllers/TwoFactorController.php';
        }
        $this->assertSame('me*****@example.test', TwoFactorController::maskEmail('member1@example.test'));
        $this->assertSame('ab@x.io', TwoFactorController::maskEmail('ab@x.io'));
        $this->assertSame('a@x.io', TwoFactorController::maskEmail('a@x.io'));
        $this->assertSame('no******', TwoFactorController::maskEmail('noatsign'), 'no @: no trailing @ either');
        $this->assertSame('', TwoFactorController::maskEmail(''));
    }
}
