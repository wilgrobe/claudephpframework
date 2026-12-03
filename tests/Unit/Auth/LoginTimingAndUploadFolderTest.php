<?php
// tests/Unit/Auth/LoginTimingAndUploadFolderTest.php
namespace Tests\Unit\Auth;

use Core\Auth\Auth;
use Core\Services\FileUploadService;
use Tests\TestCase;

/**
 * 3 Dec 2026, two small hardening fixes:
 *  - Auth::attempt skipped the password check when an email had no account, so an unknown email answered faster
 *    and anyone could test which emails are registered. It now checks against a dummy hash of the same cost.
 *  - FileUploadService built the storage key from the subfolder with only trim('/'), so a ".." would leave the
 *    storage root. It is refused now.
 */
final class LoginTimingAndUploadFolderTest extends TestCase
{
    public function test_the_dummy_hash_costs_the_same_as_a_real_password(): void
    {
        $hash = (new \ReflectionClassConstant(Auth::class, 'TIMING_HASH'))->getValue();
        $info = password_get_info($hash);
        $this->assertSame('bcrypt', $info['algoName']);
        $this->assertSame(12, $info['options']['cost'] ?? null, 'must match the cost real passwords are hashed with (User model: 12)');
        foreach (['', 'password', 'admin', '123456'] as $guess) $this->assertFalse(password_verify($guess, $hash));
    }

    public function test_an_unknown_email_still_runs_a_password_check(): void
    {
        $m = new \ReflectionMethod(Auth::class, 'attempt');
        $lines = array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1);
        $body = implode('', $lines);
        $this->assertMatchesRegularExpression(
            "/if \(!\\\$user \|\| empty\(\\\$user\['password'\]\)\) \{\s*(\/\/[^\n]*\n\s*)*password_verify\(\\\$password, self::TIMING_HASH\);\s*return false;/",
            $body, 'the no-account branch must verify against TIMING_HASH before returning');
    }

    public function test_upload_folders_cannot_leave_the_storage_root(): void
    {
        $this->assertSame('avatars', FileUploadService::safeSubfolder('avatars'));
        $this->assertSame('branding/logo', FileUploadService::safeSubfolder('/branding/logo/'));
        foreach (['..', '../etc', 'a/../../b', 'a/..', 'a\\b', "a\0b", "a\nb", '', '/'] as $bad) {
            try {
                FileUploadService::safeSubfolder($bad);
                $this->fail('should refuse: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('a..b', FileUploadService::safeSubfolder('a..b'), 'dots inside a name are fine');
    }

    public function test_both_upload_methods_use_the_check(): void
    {
        $src = (string) file_get_contents((new \ReflectionClass(FileUploadService::class))->getFileName());
        $this->assertSame(2, substr_count($src, 'self::safeSubfolder($subfolder)'), 'uploadImage and uploadFile must both build the key through safeSubfolder');
        $this->assertStringNotContainsString("trim(\$subfolder, '/') . '/'", $src, 'no unchecked key building left');
    }
}
