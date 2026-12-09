<?php
declare(strict_types=1);

namespace Tests\Unit\Http;

use Core\Container\Container;
use Core\Services\SettingsService;
use PHPUnit\Framework\TestCase;

/**
 * site_link_base() — the base of every link that goes out in an email and must come back to THIS site
 * (password reset, email verification, new-device notice, group invites, owner removal).
 *
 * Found 9 Dec 2026: those links were built from APP_URL. On a multi-tenant install APP_URL is the operator's
 * own address, so a hosted site's reset email pointed at a host where the token does not exist.
 */
final class SiteLinkBaseTest extends TestCase
{
    private array $server;
    private array $env;
    private Container $container;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->env = $_ENV;
        $this->container = Container::global();
        $_ENV['APP_URL'] = 'https://www.example.com';
        $_ENV['APP_TRUSTED_HOSTS'] = '*.tenants.example.com';
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;
        Container::setGlobal($this->container);
    }

    /** Bind a settings service that answers site_url with $value, so the no-argument call can be tested. */
    private function withSiteUrlSetting(string $value): void
    {
        $fake = new class ($value) extends SettingsService {
            public function __construct(private string $siteUrl) {}
            public function get(string $key, mixed $default = null, string $scope = 'site', ?string $scopeKey = null): mixed
            {
                return $key === 'site_url' ? $this->siteUrl : $default;
            }
        };
        $c = new Container();
        $c->instance(SettingsService::class, $fake);
        Container::setGlobal($c);
    }

    public function test_a_hosted_site_gets_its_own_host_not_app_url(): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.tenants.example.com';
        $_SERVER['HTTPS'] = 'on';
        $this->assertSame('https://acme.tenants.example.com', site_link_base(''));
    }

    public function test_the_scheme_follows_the_request(): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.tenants.example.com';
        $this->assertSame('http://acme.tenants.example.com', site_link_base(''));
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $this->assertSame('https://acme.tenants.example.com', site_link_base(''));
    }

    public function test_a_spoofed_host_never_reaches_the_link(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $_SERVER['HTTPS'] = 'on';
        $base = site_link_base('');
        $this->assertStringNotContainsString('evil.example', $base);
        $this->assertSame(rtrim((string) config('app.url', ''), '/'), $base);
    }

    public function test_the_canonical_site_url_setting_wins(): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.tenants.example.com';
        $_SERVER['HTTPS'] = 'on';
        $this->assertSame('https://www.acme.com', site_link_base('https://www.acme.com/'));
        $this->assertSame('https://acme.com/app', site_link_base('  https://acme.com/app/  '));
        $this->assertSame('http://localhost:8080', site_link_base('http://localhost:8080'));
    }

    public function test_a_site_url_that_is_not_a_plain_http_url_is_ignored(): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.tenants.example.com';
        $_SERVER['HTTPS'] = 'on';
        foreach ([
            'javascript:alert(1)',
            'ftp://acme.com',
            'acme.com',
            'https://acme.com/"><script>',
            'https://acme.com/a b',
            'https://acme.com/?next=evil',
            'https://user@evil.example',
        ] as $bad) {
            $this->assertSame('https://acme.tenants.example.com', site_link_base($bad), $bad);
        }
    }

    public function test_with_no_argument_the_site_url_setting_is_read(): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.tenants.example.com';
        $_SERVER['HTTPS'] = 'on';
        $this->withSiteUrlSetting('https://shop.acme.com');
        $this->assertSame('https://shop.acme.com', site_link_base());

        $this->withSiteUrlSetting('');
        $this->assertSame('https://acme.tenants.example.com', site_link_base());
    }

    /** Every email link that must come back to the site is built from site_link_base(), never from APP_URL. */
    public function test_the_email_links_use_site_link_base(): void
    {
        $root = dirname(__DIR__, 3);
        $expect = [
            'app/Controllers/AuthController.php'         => 'site_link_base() . "/password/reset?token="',
            'core/Services/EmailVerificationService.php' => 'site_link_base() . "/verify-email?token="',
            'core/Auth/Auth.php'                         => '$appUrl  = site_link_base();',
        ];
        foreach ($expect as $file => $needle) {
            $src = (string) file_get_contents($root . '/' . $file);
            $this->assertStringContainsString($needle, $src, $file);
            $this->assertDoesNotMatchRegularExpression(
                '#config\(\'app\.url\'\)[^;]*(/password/reset|/verify-email)#',
                $src,
                "$file still builds an email link from APP_URL"
            );
        }
    }
}
