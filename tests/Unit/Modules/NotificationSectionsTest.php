<?php
// tests/Unit/Modules/NotificationSectionsTest.php
namespace Tests\Unit\Modules;

use Modules\Notifications\Services\DeliverySettings;
use PHPUnit\Framework\TestCase;

/** A module can put its own section on Settings → Notifications; a site without one shows no dead controls. */
final class NotificationSectionsTest extends TestCase
{
    public function test_a_module_adds_a_section_and_gets_the_post_back(): void
    {
        require_once dirname(__DIR__, 3) . '/modules/notifications/Services/DeliverySettings.php';
        $before = DeliverySettings::sections();
        $saved = null;
        DeliverySettings::registerSection('t', fn (int $uid): string => "<b>$uid</b>", function (int $uid, array $post) use (&$saved): void { $saved = [$uid, $post]; });
        $s = DeliverySettings::sections();
        $this->assertCount(count($before) + 1, $s);
        $this->assertSame('<b>7</b>', ($s['t']['render'])(7));
        ($s['t']['save'])(7, ['t' => ['on' => '1']]);
        $this->assertSame([7, ['t' => ['on' => '1']]], $saved);
    }

    /** The old picker offered "each task" and "digest" on every site, including those with nothing that reads it. */
    public function test_the_page_shows_and_saves_only_what_modules_registered(): void
    {
        $root = dirname(__DIR__, 3) . '/modules/profile/';
        $view = file_get_contents($root . 'Views/notification_preferences.php');
        $ctl  = file_get_contents($root . 'Controllers/NotificationPreferencesController.php');
        $this->assertStringContainsString('foreach ($sections ?? [] as $sectionHtml) echo $sectionHtml;', $view);
        $this->assertStringNotContainsString('delivery_mode', $view . $ctl);
        $this->assertStringContainsString("(\$sec['save'])(\$uid", $ctl);
        $this->assertStringContainsString("(\$sec['render'])(", $ctl);
    }
}
