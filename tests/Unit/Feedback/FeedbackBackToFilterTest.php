<?php
// tests/Unit/Feedback/FeedbackBackToFilterTest.php
namespace Tests\Unit\Feedback;

use Modules\Feedback\Controllers\Admin\FeedbackAdminController as C;
use Tests\TestCase;

/** 3 Dec 2026: acting on a feedback row returns to the filter you were on, and only to a known filter. */
final class FeedbackBackToFilterTest extends TestCase
{
    public function test_known_filters_come_back(): void
    {
        foreach (['?kind=issue', '?kind=abuse', '?kind=feedback', '?kind=testimonial',
                  '?status=new', '?status=reviewed', '?status=published', '?status=archived'] as $qs) {
            $this->assertSame($qs, C::backQuery($qs), $qs);
        }
    }

    public function test_anything_else_returns_to_the_plain_list(): void
    {
        foreach (['', null, 42, ['?kind=issue'], '?kind=spam', '?status=deleted', 'kind=issue',
                  '?kind=issue&x=1', '?kind=issue/../../x', '//evil.example', '?KIND=issue',
                  "?kind=issue\r\nX: y", "?kind=issue\n", '?kind=issue#', '?id=3'] as $raw) {
            $this->assertSame('', C::backQuery($raw), var_export($raw, true));
        }
    }

    public function test_every_row_action_posts_and_reads_the_filter(): void
    {
        $view = (string) file_get_contents(BASE_PATH . '/modules/feedback/Views/admin/index.php');
        $this->assertSame(5, substr_count($view, '<input type="hidden" name="back" value="<?= $e($curQs) ?>">'),
            'take offline, reviewed, publish, archive and delete all send the filter');
        $ctl = (string) file_get_contents(BASE_PATH . '/modules/feedback/Controllers/Admin/FeedbackAdminController.php');
        $this->assertSame(3, substr_count($ctl, "'/admin/site-feedback' . self::backQuery(\$request->post('back'))"),
            'status, take offline and delete return to it');
        $this->assertStringNotContainsString("(string) \$request->post('back')", $ctl, 'the raw field is never appended');
    }
}
