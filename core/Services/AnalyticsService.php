<?php
// core/Services/AnalyticsService.php
namespace Core\Services;

/**
 * Renders the configured analytics provider's tracking snippet for
 * injection into the <head>. Providers:
 *
 *   plausible — Plausible Analytics (plausible.io or self-hosted)
 *   ga        — Google Analytics 4 (gtag.js)
 *   umami     — Umami (self-hosted by default)
 *
 * When ANALYTICS_PROVIDER=none (or required vars are missing) the
 * snippet() method returns '' so the layout renders nothing.
 */
class AnalyticsService
{
    /**
     * HTML to paste into the document <head>. Returns '' when disabled
     * or misconfigured.
     */
    public static function snippet(): string
    {
        if (!self::consentAllows()) return '';
        return self::renderConfig(self::activeConfig());
    }

    /** The snippet for a config, without the consent check (the admin "Test connection" uses this). */
    public static function renderConfig(?array $cfg): string
    {
        if ($cfg === null) return '';
        $provider = (string) ($cfg['driver'] ?? 'none');

        switch ($provider) {
            case 'plausible':
                return self::plausible($cfg);
            case 'ga':
                return self::ga($cfg);
            case 'umami':
                return self::umami($cfg);
        }
        return '';
    }

    /**
     * The analytics config in force: the operator's (ANALYTICS_* env, or a hosted site's builder.integrations.*)
     * first, else the site's own setting from Settings → Integrations / wizard step 6 (analytics_provider +
     * analytics_site_id). Before 9 Dec 2026 only the first was read, so choosing Plausible / GA / Umami in either
     * form saved and did nothing.
     */
    public static function activeConfig(): ?array
    {
        if (IntegrationConfig::enabled('analytics')) {
            return IntegrationConfig::config('analytics');
        }
        try {
            return self::fromSiteSettings(
                (string) (setting('analytics_provider', '') ?? ''),
                (string) (setting('analytics_site_id', '') ?? '')
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Map the site's two settings onto a provider config. 'none', 'builtin' (the site's own Analytics module,
     * no third-party script) and an empty ID give null. Umami's cloud host is used, as the form has no host field.
     */
    public static function fromSiteSettings(string $provider, string $id): ?array
    {
        $provider = strtolower(trim($provider));
        $id = trim($id);
        if ($id === '') return null;
        return match ($provider) {
            'plausible' => ['driver' => 'plausible', 'domain' => $id],
            'ga'        => ['driver' => 'ga', 'measurement_id' => $id],
            'umami'     => ['driver' => 'umami', 'website_id' => $id, 'host' => 'https://cloud.umami.is'],
            default     => null,
        };
    }

    /**
     * When the site's cookie banner is on, a third-party tracker waits for the visitor's "analytics" consent (the
     * wizard promises the snippet is "gated through the cookie-consent banner"). No consent module, or the banner
     * switched off: nothing to wait for.
     */
    public static function consentAllows(): bool
    {
        if (!class_exists('\\Modules\\Cookieconsent\\Services\\CookieConsentService')) return true;
        try {
            // Same setting and default as CookieConsentService::isEnabled(); an error counts as "banner on".
            if (!(bool) setting('cookieconsent_enabled', true)) return true;
        } catch (\Throwable) {
        }
        return function_exists('consent_allowed') && consent_allowed('analytics');
    }

    private static function plausible(array $cfg): string
    {
        $domain = (string) ($cfg['domain'] ?? '');
        if ($domain === '') return '';
        // host is optional — defaults to plausible.io. Self-hosters set it
        // to their own deployment URL.
        $host = trim((string) ($cfg['host'] ?? '')) ?: 'https://plausible.io';
        $host = rtrim($host, '/');
        return sprintf(
            '<script defer data-domain="%s" src="%s/js/script.js"></script>',
            htmlspecialchars($domain, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($host,   ENT_QUOTES, 'UTF-8')
        );
    }

    private static function ga(array $cfg): string
    {
        $id = (string) ($cfg['measurement_id'] ?? '');
        if ($id === '') return '';
        $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        return <<<HTML
<script async src="https://www.googletagmanager.com/gtag/js?id=$id"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', '$id');
</script>
HTML;
    }

    private static function umami(array $cfg): string
    {
        $id   = (string) ($cfg['website_id'] ?? '');
        $host = rtrim((string) ($cfg['host'] ?? ''), '/');
        if ($id === '' || $host === '') return '';
        return sprintf(
            '<script defer src="%s/script.js" data-website-id="%s"></script>',
            htmlspecialchars($host, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($id,   ENT_QUOTES, 'UTF-8')
        );
    }
}
