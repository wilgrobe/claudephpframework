<?php
namespace Tests\Unit\Views;

use Tests\TestCase;

/**
 * The EventBus seams the layouts offer modules (9 Dec 2026): 'layout.head' in both <head>s, and
 * 'layout.content.before' / 'layout.content.after' around a page's body. The advertising module's Consent Mode,
 * network scripts and top/end placements depend on them; a merge that drops one silently removes ads.
 */
final class LayoutHooksTest extends TestCase
{
    private function src(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . $rel));
    }

    public function test_both_heads_print_what_layout_head_listeners_return(): void
    {
        $line = "echo implode('', array_filter(\\Core\\Events\\EventBus::emit('layout.head'), 'is_string'));";
        $header = $this->src('app/Views/layout/header.php');
        $this->assertStringContainsString($line, $header);
        $this->assertLessThan(strpos($header, '</head>'), strpos($header, $line), 'inside <head>');

        $page = $this->src('app/Views/public/page.php');
        $this->assertStringContainsString($line, $page);
        $this->assertLessThan(strpos($page, '</head>'), strpos($page, $line), 'inside the guest shell <head>');
    }

    public function test_every_page_body_is_wrapped_in_the_content_hooks(): void
    {
        $page = $this->src('app/Views/public/page.php');
        $this->assertSame(2, substr_count($page,
            "<?php \$__contentHook('layout.content.before'); \$__renderBody(); \$__contentHook('layout.content.after'); ?>"),
            'signed-in and guest shells');
        $this->assertSame(0, substr_count($page, '<?php $__renderBody(); ?>'), 'no unwrapped body render left');
        $this->assertStringContainsString("EventBus::emit(\$event, ['page_type' => 'page', 'page' => \$page])", $page);
    }

    public function test_the_cookie_banner_announces_a_decision(): void
    {
        $b = $this->src('modules/cookieconsent/Views/banner.php');
        $this->assertStringContainsString("if (r && r.ok) window.dispatchEvent(new CustomEvent('cookieconsent:changed', { detail: { action: action } }));", $b);
    }
}
