<?php
declare(strict_types=1);

namespace Tests\Unit\Auth;

use Core\Auth\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * The sign-in page tells the truth about the lock (9 Dec 2026 click-through).
 *
 * Before: from the 5th failure it said "Too many failed attempts. Please try again later." although the 6th-9th
 * attempts were still checked (the lock starts at 10), and a 2FA user's failures were never cleared by a correct
 * password, so they locked out sooner.
 */
final class LoginLockoutMessageTest extends TestCase
{
    private function controller(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/Controllers/AuthController.php'));
    }

    public function test_attempts_count_down_to_the_real_lock(): void
    {
        $this->assertSame(10, RateLimiter::LOCKOUT_THRESHOLD);
        $this->assertSame(10, RateLimiter::remainingFor(0));
        $this->assertSame(5, RateLimiter::remainingFor(5), 'the 6th attempt is still checked');
        $this->assertSame(1, RateLimiter::remainingFor(9));
        $this->assertSame(0, RateLimiter::remainingFor(10));
        $this->assertSame(0, RateLimiter::remainingFor(14));
    }

    public function test_the_message_while_attempts_remain(): void
    {
        $this->assertSame('Invalid email or password.', RateLimiter::failureMessage(9, '15 minutes'));
        $this->assertSame('Invalid email or password.', RateLimiter::failureMessage(6, '15 minutes'));
        $this->assertSame('Invalid email or password. 5 attempts left before sign-in is paused for 15 minutes.',
            RateLimiter::failureMessage(5, '15 minutes'));
        $this->assertSame('Invalid email or password. 1 attempt left before sign-in is paused for 15 minutes.',
            RateLimiter::failureMessage(1, '15 minutes'));
    }

    public function test_the_message_when_the_lock_lands(): void
    {
        $this->assertSame('Too many failed attempts. Please wait 14 minutes, 59 seconds before trying again.',
            RateLimiter::failureMessage(0, '14 minutes, 59 seconds'));
    }

    /**
     * The failure that triggers the lock: one key (here the IP) has just reached 10 and its rows are marked locked,
     * so they no longer count, while the email key sits at 9. Seen locally 9 Dec 2026: the page said "1 attempt
     * left" although sign-in was already paused.
     */
    public function test_a_locked_key_leaves_no_attempts(): void
    {
        $fake = new class extends \Core\Database\Database {
            public function __construct() {}
            public function fetchOne(string $sql, array $bindings = []): ?array
            {
                // isLockedOut(): only the ip key holds an active lock row.
                return (str_contains($sql, 'locked_until > NOW()') && str_starts_with((string) $bindings[0], 'ip:')) ? ['id' => 1] : null;
            }
            public function fetchColumn(string $sql, array $bindings = [], int $col = 0): mixed
            {
                return str_starts_with((string) $bindings[0], 'email:') ? 9 : 0; // countRecent(): unlocked rows
            }
        };
        $prop = new \ReflectionProperty(\Core\Database\Database::class, 'instance');
        $old = $prop->getValue();
        $prop->setValue(null, $fake);
        try {
            $this->assertSame(0, (new RateLimiter())->remainingAttempts('member@example.test', '203.0.113.9'));
        } finally {
            $prop->setValue(null, $old);
        }
    }

    public function test_sending_a_2fa_code_does_not_spend_a_failed_login(): void
    {
        $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/core/Auth/TwoFactorService.php'));
        $this->assertMatchesRegularExpression("/^\h+\\\$ip = '2fasend-ip:' \. \(string\) \(\\\$_SERVER\['REMOTE_ADDR'\] \?\? '0\.0\.0\.0'\);\$/m", $src,
            'code sends must not share the login IP counter');
    }

    public function test_the_login_page_uses_it(): void
    {
        $src = $this->controller();
        $this->assertStringContainsString('$message   = \Core\Auth\RateLimiter::failureMessage(', $src);
        $this->assertStringNotContainsString('Please try again later.', $src);
    }

    public function test_a_correct_password_clears_failures_on_the_2fa_path_too(): void
    {
        $src = $this->controller();
        $i = strpos($src, "if (\$result === '2fa_required') {");
        $this->assertNotFalse($i);
        $branch = substr($src, $i, strpos($src, "return Response::redirect('/auth/2fa/challenge');", $i) - $i);
        $this->assertMatchesRegularExpression('/^\h+\$this->limiter->clear\(\$email, \$ip\);$/m', $branch);
    }
}
