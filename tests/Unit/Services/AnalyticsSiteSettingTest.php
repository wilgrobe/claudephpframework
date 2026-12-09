<?php
declare(strict_types=1);

namespace Tests\Unit\Services;

use Core\Container\Container;
use Core\Services\AnalyticsService;
use Core\Services\SettingsService;
use PHPUnit\Framework\TestCase;

/**
 * The analytics provider chosen in Settings → Integrations or wizard step 6 reaches the page (9 Dec 2026).
 *
 * Both forms save analytics_provider + analytics_site_id; the snippet read only ANALYTICS_* env, so picking
 * Plausible / GA / Umami saved and emitted nothing. When the cookie banner is on, the tracker now also waits for
 * the visitor's analytics consent, as the wizard promises.
 */
final class AnalyticsSiteSettingTest extends TestCase
{
    private array $env;
    private array $cookie;
    private Container $container;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->cookie = $_COOKIE;
        $this->container = Container::global();
        $_ENV['ANALYTICS_PROVIDER'] = 'none';
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_COOKIE = $this->cookie;
        Container::setGlobal($this->container);
    }

    /** @param array<string,mixed> $values site settings the fake answers */
    private function settings(array $values): void
    {
        $fake = new class ($values) extends SettingsService {
            public function __construct(private array $values) {}
            public function get(string $key, mixed $default = null, string $scope = 'site', ?string $scopeKey = null): mixed
            {
                return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
            }
        };
        $c = new Container();
        $c->instance(SettingsService::class, $fake);
        Container::setGlobal($c);
    }

    public function test_the_site_settings_map_to_a_provider(): void
    {
        $this->assertSame(['driver' => 'plausible', 'domain' => 'acme.com'], AnalyticsService::fromSiteSettings('plausible', ' acme.com '));
        $this->assertSame(['driver' => 'ga', 'measurement_id' => 'G-ABC123'], AnalyticsService::fromSiteSettings('GA', 'G-ABC123'));
        $this->assertSame(['driver' => 'umami', 'website_id' => 'u-1', 'host' => 'https://cloud.umami.is'], AnalyticsService::fromSiteSettings('umami', 'u-1'));
        $this->assertNull(AnalyticsService::fromSiteSettings('builtin', 'x'), 'built-in = the Analytics module, no third-party script');
        $this->assertNull(AnalyticsService::fromSiteSettings('none', 'x'));
        $this->assertNull(AnalyticsService::fromSiteSettings('plausible', '  '), 'no ID, no snippet');
    }

    public function test_a_site_setting_emits_its_snippet_when_the_banner_is_off(): void
    {
        $this->settings(['analytics_provider' => 'plausible', 'analytics_site_id' => 'acme.com', 'cookieconsent_enabled' => false]);
        $html = AnalyticsService::snippet();
        $this->assertStringContainsString('data-domain="acme.com"', $html);
        $this->assertStringContainsString('src="https://plausible.io/js/script.js"', $html);
    }

    /** CookieConsentService opens the DB in its constructor; give it a connection-less stand-in. */
    private function withFakeDb(callable $fn): void
    {
        $prop = new \ReflectionProperty(\Core\Database\Database::class, 'instance');
        $old = $prop->getValue();
        $prop->setValue(null, new class extends \Core\Database\Database { public function __construct() {} });
        try { $fn(); } finally { $prop->setValue(null, $old); }
    }

    /** A consent cookie signed the way CookieConsentService::readCookie() checks it. */
    private function consentCookie(bool $analytics): void
    {
        $_ENV['APP_KEY'] = 'test-app-key-for-analytics-consent';
        $b64 = base64_encode((string) json_encode(['a' => 'x', 'v' => '1', 't' => time(),
            'c' => ['necessary' => true, 'preferences' => false, 'analytics' => $analytics, 'marketing' => false]]));
        $_COOKIE['cookie_consent'] = $b64 . '.' . hash_hmac('sha256', $b64, $_ENV['APP_KEY']);
    }

    public function test_with_the_banner_on_the_tracker_waits_for_consent(): void
    {
        if (!class_exists(\Modules\Cookieconsent\Services\CookieConsentService::class)) {
            $this->markTestSkipped('cookie-consent module not on this install');
        }
        $this->settings(['analytics_provider' => 'ga', 'analytics_site_id' => 'G-ABC123', 'cookieconsent_enabled' => true]);
        $this->withFakeDb(function () {
            $this->assertSame('', AnalyticsService::snippet(), 'no consent cookie yet');
            $this->consentCookie(false);
            $this->assertSame('', AnalyticsService::snippet(), 'analytics declined');
            $this->consentCookie(true);
            $this->assertStringContainsString('gtag/js?id=G-ABC123', AnalyticsService::snippet(), 'analytics accepted');
        });
        $_COOKIE = [];
        $this->assertStringContainsString('G-ABC123', AnalyticsService::renderConfig(AnalyticsService::activeConfig()),
            'the admin check still sees the configured snippet');
    }

    public function test_the_operators_env_config_wins(): void
    {
        $_ENV['ANALYTICS_PROVIDER'] = 'plausible';
        $_ENV['ANALYTICS_PLAUSIBLE_DOMAIN'] = 'operator.example';
        $this->settings(['analytics_provider' => 'plausible', 'analytics_site_id' => 'acme.com', 'cookieconsent_enabled' => false]);
        $this->assertStringContainsString('data-domain="operator.example"', AnalyticsService::snippet());
    }

    public function test_nothing_is_emitted_without_a_choice(): void
    {
        $this->settings(['cookieconsent_enabled' => false]);
        $this->assertSame('', AnalyticsService::snippet());
        $this->settings(['analytics_provider' => 'builtin', 'analytics_site_id' => '', 'cookieconsent_enabled' => false]);
        $this->assertSame('', AnalyticsService::snippet());
    }

    public function test_values_are_escaped(): void
    {
        $html = AnalyticsService::renderConfig(AnalyticsService::fromSiteSettings('plausible', 'a.com"><script>x</script>'));
        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    public function test_the_admin_check_ignores_the_admins_own_consent(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/modules/integrations/Controllers/IntegrationController.php');
        $this->assertStringContainsString('AnalyticsService::renderConfig(\Core\Services\AnalyticsService::activeConfig())', $src);
    }
}
