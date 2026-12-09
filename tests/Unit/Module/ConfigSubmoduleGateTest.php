<?php
// tests/Unit/Module/ConfigSubmoduleGateTest.php
namespace Tests\Unit\Module;

use Core\Module\ConfigSubmoduleGate;
use PHPUnit\Framework\TestCase;

/**
 * The default submodule gate (9 Dec 2026): a module listed in config/submodule_gate.php runs only the submodules named
 * there; any other module runs all of them. A builder writes the file into a generated site from the choices made when
 * it was built — before this, a generated site ran every submodule whatever was chosen.
 */
final class ConfigSubmoduleGateTest extends TestCase
{
    public function test_a_listed_module_runs_only_its_listed_submodules(): void
    {
        $g = new ConfigSubmoduleGate(['referral' => ['referral-codes', 'referral-rewards']]);
        $this->assertSame(['referral-codes', 'referral-rewards'], $g->enabledFor('referral'));
    }

    public function test_a_module_not_listed_is_not_gated(): void
    {
        $g = new ConfigSubmoduleGate(['referral' => ['referral-codes']]);
        $this->assertNull($g->enabledFor('blog'));
        $this->assertNull((new ConfigSubmoduleGate([]))->enabledFor('referral'));
    }

    public function test_an_empty_list_switches_every_submodule_off(): void
    {
        $this->assertSame([], (new ConfigSubmoduleGate(['tipping-only' => []]))->enabledFor('tipping-only'));
    }

    public function test_odd_values_are_cleaned_not_trusted(): void
    {
        $g = new ConfigSubmoduleGate([
            'a'  => [' x ', 'x', '', 7, null, 'y'],
            'b'  => 'not-a-list',
            0    => ['z'],
        ]);
        $this->assertSame(['x', 'y'], $g->enabledFor('a'));
        $this->assertNull($g->enabledFor('b'), 'a non-list value leaves the module ungated');
        $this->assertSame([], $g->settingsFor('a', 'x'));
    }

    public function test_the_framework_binds_it_as_the_default_gate(): void
    {
        $boot = (string) file_get_contents(dirname(__DIR__, 3) . '/core/bootstrap.php');
        $this->assertStringContainsString('\Core\Module\SubmoduleGate::class   => fn() => new \Core\Module\ConfigSubmoduleGate(),', $boot);
    }
}
