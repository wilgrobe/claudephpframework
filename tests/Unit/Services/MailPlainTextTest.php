<?php
// tests/Unit/Services/MailPlainTextTest.php
namespace Tests\Unit\Services;

use Core\Services\MailService;
use Tests\TestCase;

/**
 * The plain-text part of an HTML email (StoriesDen first-use walk-through, 30 Nov 2026): strip_tags() kept the text
 * of the template's <style> block, so the verify email's plain-text part opened with a paragraph of raw CSS.
 */
final class MailPlainTextTest extends TestCase
{
    public function test_styles_head_and_scripts_never_reach_the_text(): void
    {
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title><style>body{margin:0}.btn{color:red}</style></head>'
              . '<body><script>var x=1;</script><p>Hello Ann,</p><p>Thanks.</p></body></html>';
        $t = MailService::plainText($html);
        $this->assertStringNotContainsString('margin', $t);
        $this->assertStringNotContainsString('var x', $t);
        $this->assertStringNotContainsString('<', $t);
        $this->assertSame("Hello Ann,\n\nThanks.", $t);
    }

    public function test_a_link_keeps_its_address(): void
    {
        $t = MailService::plainText('<p><a href="https://example.com/verify?token=a&amp;b=1">Confirm my email address</a></p>');
        $this->assertSame('Confirm my email address: https://example.com/verify?token=a&b=1', $t);
        $this->assertSame('https://x.test/a', MailService::plainText('<a href="https://x.test/a">https://x.test/a</a>'), 'not said twice');
    }

    public function test_line_breaks_survive_and_entities_decode(): void
    {
        $this->assertSame("One\nTwo &amp; three — four", MailService::plainText("<div>One<br>Two &amp;amp; three &mdash; four</div>"));
    }

    public function test_the_verify_email_has_no_stylesheet_and_says_what_confirming_is_for(): void
    {
        $v = (string) file_get_contents(BASE_PATH . '/app/Views/emails/verify_email.php');
        $this->assertStringNotContainsString('<style', $v, 'inline styles only: mail clients drop or show stylesheets');
        $this->assertStringNotContainsString('var(--', $v, 'no mail client resolves CSS variables');
        $this->assertStringNotContainsString('activate all features', $v);
        $this->assertStringContainsString("setting('require_email_verify'", $v);
        $this->assertStringContainsString("before you can sign in again", $v);
    }
}
