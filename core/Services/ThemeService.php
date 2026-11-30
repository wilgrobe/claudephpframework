<?php
// core/Services/ThemeService.php
namespace Core\Services;

/**
 * Single resolver for the site theme tokens (CSS variables).
 *
 * Handles three modes of rendering:
 *   - 'light' (default)              — admin's saved light values fall back
 *                                      to header.php's hardcoded :root
 *   - 'dark'                         — admin's saved dark values fall back
 *                                      to default_dark (shipped per token)
 *   - mixed render in renderOverrideStyle() — emits both light and dark
 *     blocks so the page handles both OS-pref dark mode (via media query)
 *     AND a future manual user toggle (via body.theme-dark) at once
 *
 * Settings keys: legacy seven flat snake_case keys for the brand colors,
 * namespaced dotted keys for everything else. Dark variant lives at
 * `<key>.dark` (so `theme.color.bg.page` has a dark sibling at
 * `theme.color.bg.page.dark`).
 */
class ThemeService
{
    /**
     * Each color token carries both `default` (light) and `default_dark`
     * (dark) shipped values. Admins can override each independently.
     * Length / unitless tokens (radius, layout, font_size) are mode-
     * agnostic — they don't have a dark variant since "8px" is the same
     * in either mode.
     */
    public const TOKEN_DEFINITIONS = [
        // ── Brand / Surfaces / Text / Borders / Accents ──
        // Theming v2 §14: the v1 flat keys (color_primary/_dark/_secondary,
        // color_success/warning/danger/info, theme.color.bg/text/border/accent.*)
        // are RETIRED. Their component CSS vars (--color-primary, --bg-page, …)
        // are now emitted by renderGenericLayerVars() from the v2 sources below
        // (theme.palette.primary.* + theme.palette.default.*), so these defs
        // were fully redundant. The default palette's TOKEN_DEFINITIONS defaults
        // (theme.palette.default.* + primary/secondary, further down) carry the
        // shipped look. Chrome keeps its theme.color.chrome.* namespace — it's
        // its own v2 role, not a v1↔v2 duality.

        // ── Chrome (sidebar + footer always-dark surfaces) ──
        // Defaults match the legacy hardcoded indigo palette so nothing
        // visibly shifts for sites that don't customize. light + dark
        // defaults are the SAME on purpose: chrome surfaces are designed
        // to stay dark in both modes (matches sidebar/footer's visual
        // role as a fixed dark band). Admins can split them per mode if
        // they want.
        'theme.color.chrome.sidebar_bg'   => ['css' => 'chrome-sidebar-bg',   'default' => '#1e1b4b', 'default_dark' => '#1e1b4b', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Sidebar background'],
        'theme.color.chrome.sidebar_text' => ['css' => 'chrome-sidebar-text', 'default' => '#c7d2fe', 'default_dark' => '#c7d2fe', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Sidebar text'],
        'theme.color.chrome.footer_bg'    => ['css' => 'chrome-footer-bg',    'default' => '#1e1b4b', 'default_dark' => '#1e1b4b', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Footer background'],
        'theme.color.chrome.footer_text'  => ['css' => 'chrome-footer-text',  'default' => '#c7d2fe', 'default_dark' => '#c7d2fe', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Footer text'],
        // Phase 43.13 — header bar (admin topbar + public site-header)
        // gets its own tokens so it can be styled independently of the
        // sidebar/footer pair. Defaults match the existing light topbar
        // look (white bg + near-black text) so installs that haven't
        // customized see zero change. a bound ThemeExtension overrides these
        // when a brand color is picked, producing a brand-tinted dark
        // header to match the rest of the chrome.
        'theme.color.chrome.header_bg'    => ['css' => 'chrome-header-bg',    'default' => '#ffffff', 'default_dark' => '#231e1b', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Header background'],
        'theme.color.chrome.header_text'  => ['css' => 'chrome-header-text',  'default' => '#111827', 'default_dark' => '#f9fafb', 'validator' => 'color', 'group' => 'chrome', 'label' => 'Header text'],

        // ── Radius ──
        // radius.sm/md/full removed (no consumer). Only --radius-lg is
        // referenced (in the branding layer's radius var).
        'theme.radius.lg'   => ['css' => 'radius-lg',   'default' => '12px',  'validator' => 'length', 'group' => 'radius', 'label' => 'Large radius'],

        // Removed groups (no consumers):
        //   border_width (border-width-default)
        //   layout (max-width-full/medium/narrow + gutter)
        //   font_size (font-size-h1/h2/h3/body/small/tiny)
        // Plus 3 of the 4 font_family tokens: only body has a consumer
        // (aliased to --font in renderOverrideStyle for the chrome's
        // hardcoded `var(--font)` ramp).
        'theme.font.family.body' => ['css' => 'font-family-body', 'default' => "'Inter', system-ui, sans-serif", 'validator' => 'font_family', 'group' => 'font_family', 'label' => 'Body / paragraph'],

        // ════════════════════════════════════════════════════════════════
        // Theming v2 — palette-slot source tokens (docs/theming-v2-spec.md).
        // These are the SOURCE palettes. The generic "active" layer
        // (renderGenericLayerVars) maps the legacy consumed var names
        // (--bg-page, --color-primary, --accent-subtle, --surface-*, …) onto
        // these, so existing components keep working unchanged. Phase 1 is
        // additive — the legacy tokens above still emit but are overridden
        // by the generic layer; Phase 3 removes them + migrates settings.
        // Default values reproduce the current coral/teal look exactly.
        // ════════════════════════════════════════════════════════════════

        // ── default palette (neutral base: 2 surfaces + text + borders + accent + line + semantics) ──
        'theme.palette.default.bg'              => ['css' => 'default-bg',              'default' => '#faf7f2', 'default_dark' => '#1c1917', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Page background'],
        'theme.palette.default.surface'         => ['css' => 'default-surface',         'default' => '#ffffff', 'default_dark' => '#292524', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Panel / card surface'],
        'theme.palette.default.text'            => ['css' => 'default-text',            'default' => '#1c1917', 'default_dark' => '#f5f5f4', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Body text'],
        'theme.palette.default.text-muted'      => ['css' => 'default-text-muted',      'default' => '#605a52', 'default_dark' => '#a8a29e', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Muted text'],
        'theme.palette.default.text-subtle'     => ['css' => 'default-text-subtle',     'default' => '#857d75', 'default_dark' => '#78716c', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Subtle text'],
        'theme.palette.default.border'          => ['css' => 'default-border',          'default' => '#e7e2da', 'default_dark' => '#44403c', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Border'],
        'theme.palette.default.border-strong'   => ['css' => 'default-border-strong',   'default' => '#d6d0c6', 'default_dark' => '#57534e', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Border (strong)'],
        'theme.palette.default.border-subtle'   => ['css' => 'default-border-subtle',   'default' => '#f2efe9', 'default_dark' => '#292524', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Border (subtle)'],
        'theme.palette.default.accent'          => ['css' => 'default-accent',          'default' => '#c2410c', 'default_dark' => '#d4521e', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Accent (links / focus)'],
        'theme.palette.default.accent-contrast' => ['css' => 'default-accent-contrast', 'default' => '#ffffff', 'default_dark' => '#ffffff', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Text on accent'],
        'theme.palette.default.accent-tint'     => ['css' => 'default-accent-tint',     'default' => '#fbeae2', 'default_dark' => '#3a241c', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Accent tint (hover / selection)'],
        'theme.palette.default.line'            => ['css' => 'default-line',            'default' => '#78716c24', 'default_dark' => '#e7e2da1a', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Hairline divider'],
        'theme.palette.default.success'         => ['css' => 'default-success',         'default' => '#15803d', 'default_dark' => '#4ade80', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Success'],
        'theme.palette.default.warning'         => ['css' => 'default-warning',         'default' => '#b45309', 'default_dark' => '#fbbf24', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Warning'],
        'theme.palette.default.danger'          => ['css' => 'default-danger',          'default' => '#dc2626', 'default_dark' => '#f87171', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Danger'],
        'theme.palette.default.info'            => ['css' => 'default-info',            'default' => '#0d9488', 'default_dark' => '#2dd4bf', 'validator' => 'color', 'group' => 'pal_default', 'label' => 'Info'],

        // ── hero role (its own surface, with gradient + CTA pair) ──
        // Solid colours first; the gradient pair (stop 2 + direction) renders
        // last in the section (cf. appearance + host layout UI).
        'theme.palette.hero.bg'         => ['css' => 'hero-bg',         'default' => '#c2410c', 'default_dark' => '#d4521e', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero background / stop 1'],
        'theme.palette.hero.text'       => ['css' => 'hero-text',       'default' => '#ffffff', 'default_dark' => '#ffffff', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero text'],
        'theme.palette.hero.text-muted' => ['css' => 'hero-text-muted', 'default' => '#ffffffe6', 'default_dark' => '#ffffffe6', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero subheading'],
        'theme.palette.hero.cta-bg'     => ['css' => 'hero-cta-bg',     'default' => '#ffffff', 'default_dark' => '#ffffff', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero CTA button bg'],
        'theme.palette.hero.cta-text'   => ['css' => 'hero-cta-text',   'default' => '#c2410c', 'default_dark' => '#d4521e', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero CTA button label'],
        'theme.palette.hero.grad'       => ['css' => 'hero-grad',       'default' => '#9a3412', 'default_dark' => '#b8431a', 'validator' => 'color', 'group' => 'pal_hero', 'label' => 'Hero gradient stop 2 (blank = solid)'],
        'theme.palette.hero.grad-dir'   => ['css' => 'hero-grad-dir',   'default' => '135deg',  'validator' => 'angle', 'group' => 'pal_hero', 'label' => 'Hero gradient direction'],

        // ── ordinal accent palettes (pickable per section): primary…quinary ──
        'theme.palette.primary.bg'          => ['css' => 'primary-bg',          'default' => '#c2410c', 'default_dark' => '#d4521e', 'validator' => 'color', 'group' => 'pal_primary', 'label' => 'Primary background / stop 1'],
        'theme.palette.primary.text'        => ['css' => 'primary-text',        'default' => '#ffffff', 'default_dark' => '#ffffff', 'validator' => 'color', 'group' => 'pal_primary', 'label' => 'Primary text'],
        'theme.palette.primary.text-muted'  => ['css' => 'primary-text-muted',  'default' => '#ffffffe6', 'default_dark' => '#ffffffe6', 'validator' => 'color', 'group' => 'pal_primary', 'label' => 'Primary text muted'],
        'theme.palette.primary.text-subtle' => ['css' => 'primary-text-subtle', 'default' => '#ffffffb3', 'default_dark' => '#ffffffb3', 'validator' => 'color', 'group' => 'pal_primary', 'label' => 'Primary text subtle'],
        'theme.palette.primary.grad'        => ['css' => 'primary-grad',        'default' => '#9a3412', 'default_dark' => '#b8431a', 'validator' => 'color', 'group' => 'pal_primary', 'label' => 'Primary gradient stop 2'],
        'theme.palette.primary.grad-dir'    => ['css' => 'primary-grad-dir',    'default' => '135deg',  'validator' => 'angle', 'group' => 'pal_primary', 'label' => 'Primary gradient direction'],

        'theme.palette.secondary.bg'          => ['css' => 'secondary-bg',          'default' => '#0d9488', 'default_dark' => '#0f766e', 'validator' => 'color', 'group' => 'pal_secondary', 'label' => 'Secondary background / stop 1'],
        'theme.palette.secondary.text'        => ['css' => 'secondary-text',        'default' => '#ffffff', 'default_dark' => '#ffffff', 'validator' => 'color', 'group' => 'pal_secondary', 'label' => 'Secondary text'],
        'theme.palette.secondary.text-muted'  => ['css' => 'secondary-text-muted',  'default' => '#ffffffe6', 'default_dark' => '#ffffffe6', 'validator' => 'color', 'group' => 'pal_secondary', 'label' => 'Secondary text muted'],
        'theme.palette.secondary.text-subtle' => ['css' => 'secondary-text-subtle', 'default' => '#ffffffb3', 'default_dark' => '#ffffffb3', 'validator' => 'color', 'group' => 'pal_secondary', 'label' => 'Secondary text subtle'],
        'theme.palette.secondary.grad'        => ['css' => 'secondary-grad',        'default' => '#0f766e', 'default_dark' => '#115e59', 'validator' => 'color', 'group' => 'pal_secondary', 'label' => 'Secondary gradient stop 2'],
        'theme.palette.secondary.grad-dir'    => ['css' => 'secondary-grad-dir',    'default' => '135deg',  'validator' => 'angle', 'group' => 'pal_secondary', 'label' => 'Secondary gradient direction'],

        'theme.palette.tertiary.bg'          => ['css' => 'tertiary-bg',          'default' => '#fbeae2', 'default_dark' => '#3a241c', 'validator' => 'color', 'group' => 'pal_tertiary', 'label' => 'Tertiary background / stop 1'],
        'theme.palette.tertiary.text'        => ['css' => 'tertiary-text',        'default' => '#1c1917', 'default_dark' => '#f5f5f4', 'validator' => 'color', 'group' => 'pal_tertiary', 'label' => 'Tertiary text'],
        'theme.palette.tertiary.text-muted'  => ['css' => 'tertiary-text-muted',  'default' => '#605a52', 'default_dark' => '#a8a29e', 'validator' => 'color', 'group' => 'pal_tertiary', 'label' => 'Tertiary text muted'],
        'theme.palette.tertiary.text-subtle' => ['css' => 'tertiary-text-subtle', 'default' => '#857d75', 'default_dark' => '#78716c', 'validator' => 'color', 'group' => 'pal_tertiary', 'label' => 'Tertiary text subtle'],
        'theme.palette.tertiary.grad'        => ['css' => 'tertiary-grad',        'default' => '#fdf4ee', 'default_dark' => '#2a201b', 'validator' => 'color', 'group' => 'pal_tertiary', 'label' => 'Tertiary gradient stop 2'],
        'theme.palette.tertiary.grad-dir'    => ['css' => 'tertiary-grad-dir',    'default' => '160deg',  'validator' => 'angle', 'group' => 'pal_tertiary', 'label' => 'Tertiary gradient direction'],

        'theme.palette.quaternary.bg'          => ['css' => 'quaternary-bg',          'default' => '#e2f3f1', 'default_dark' => '#173d3a', 'validator' => 'color', 'group' => 'pal_quaternary', 'label' => 'Quaternary background / stop 1'],
        'theme.palette.quaternary.text'        => ['css' => 'quaternary-text',        'default' => '#1c1917', 'default_dark' => '#f5f5f4', 'validator' => 'color', 'group' => 'pal_quaternary', 'label' => 'Quaternary text'],
        'theme.palette.quaternary.text-muted'  => ['css' => 'quaternary-text-muted',  'default' => '#605a52', 'default_dark' => '#a8a29e', 'validator' => 'color', 'group' => 'pal_quaternary', 'label' => 'Quaternary text muted'],
        'theme.palette.quaternary.text-subtle' => ['css' => 'quaternary-text-subtle', 'default' => '#857d75', 'default_dark' => '#78716c', 'validator' => 'color', 'group' => 'pal_quaternary', 'label' => 'Quaternary text subtle'],
        'theme.palette.quaternary.grad'        => ['css' => 'quaternary-grad',        'default' => '#f0faf8', 'default_dark' => '#16302e', 'validator' => 'color', 'group' => 'pal_quaternary', 'label' => 'Quaternary gradient stop 2'],
        'theme.palette.quaternary.grad-dir'    => ['css' => 'quaternary-grad-dir',    'default' => '160deg',  'validator' => 'angle', 'group' => 'pal_quaternary', 'label' => 'Quaternary gradient direction'],

        'theme.palette.quinary.bg'          => ['css' => 'quinary-bg',          'default' => '#f5f1ea', 'default_dark' => '#262220', 'validator' => 'color', 'group' => 'pal_quinary', 'label' => 'Quinary background / stop 1'],
        'theme.palette.quinary.text'        => ['css' => 'quinary-text',        'default' => '#1c1917', 'default_dark' => '#f5f5f4', 'validator' => 'color', 'group' => 'pal_quinary', 'label' => 'Quinary text'],
        'theme.palette.quinary.text-muted'  => ['css' => 'quinary-text-muted',  'default' => '#605a52', 'default_dark' => '#a8a29e', 'validator' => 'color', 'group' => 'pal_quinary', 'label' => 'Quinary text muted'],
        'theme.palette.quinary.text-subtle' => ['css' => 'quinary-text-subtle', 'default' => '#857d75', 'default_dark' => '#78716c', 'validator' => 'color', 'group' => 'pal_quinary', 'label' => 'Quinary text subtle'],
        'theme.palette.quinary.grad'        => ['css' => 'quinary-grad',        'default' => '#ece7df', 'default_dark' => '#211e1b', 'validator' => 'color', 'group' => 'pal_quinary', 'label' => 'Quinary gradient stop 2'],
        'theme.palette.quinary.grad-dir'    => ['css' => 'quinary-grad-dir',    'default' => '160deg',  'validator' => 'angle', 'group' => 'pal_quinary', 'label' => 'Quinary gradient direction'],
    ];

    /**
     * Theming v2 — v2-internal fallback (theming v2 §14: the v1 keys are
     * retired; this REPLACES the old v1-compat bridge). A v2 source token falls
     * back to another v2 token when its own setting is unset, so the brand
     * (theme.palette.primary.*) propagates to the hero + the default accent
     * without the user setting each. Everything else (default surfaces / text /
     * borders / semantics + the bold/secondary ordinals) resolves from its own
     * migrated setting or its shipped TOKEN_DEFINITIONS default — no fallback
     * needed. The const name is kept (callers reference self::LEGACY_FALLBACK);
     * its contents are now purely v2→v2.
     */
    public const LEGACY_FALLBACK = [
        'theme.palette.hero.bg'        => 'theme.palette.primary.bg',
        'theme.palette.hero.grad'      => 'theme.palette.primary.grad',
        'theme.palette.hero.cta-text'  => 'theme.palette.primary.bg',
        'theme.palette.default.accent' => 'theme.palette.primary.bg',
    ];

    /**
     * Implicit dark-mode overrides for the framework gray-* ramp declared
     * in app/Views/layout/header.php. These aren't theme tokens admins
     * can customize — they're the baseline grayscale used by the existing
     * chrome (sidebar, body, btn, card) which Batch F migrated only
     * partially. Until a Batch F2 sweep migrates the chrome to bg-* /
     * text-* / border-* tokens directly, flipping the gray ramp in dark
     * mode is the cheapest way to make existing chrome look right.
     */
    /* Batch F2 (done): the IMPLICIT_DARK_OVERRIDES / IMPLICIT_LIGHT_OVERRIDES
       gray-ramp shims were removed. The --color-gray-* ramp is now aliased
       onto the theme's settings-driven neutral tokens in app.css
       (--color-gray-50: var(--bg-page), … --color-gray-900: var(--text-default)),
       so it follows the configured palette and mode-flips through those
       tokens automatically — no hardcoded per-mode ramp values to maintain. */

    public const GROUP_ORDER = [
        // Theming v2 §14: the v1 Brand / Surfaces / Text / Borders / Accents
        // groups are gone (their flat keys were retired). The default palette
        // (theme.palette.default.* — surfaces, text, borders, accents + the
        // semantic colours) is now the editable base, followed by chrome, the
        // hero role, and the 5 ordinal accent palettes.
        'pal_default'    => 'Default palette (surfaces · text · borders · accents)',
        'chrome'         => 'Chrome (sidebar + footer)',
        'pal_hero'       => 'Hero (gradient + CTA)',
        'pal_primary'    => 'Palette · Primary',
        'pal_secondary'  => 'Palette · Secondary',
        'pal_tertiary'   => 'Palette · Tertiary',
        'pal_quaternary' => 'Palette · Quaternary',
        'pal_quinary'    => 'Palette · Quinary',
        // Non-colour groups sit at the bottom, below all the palettes.
        'radius'         => 'Corner radii',
        'font_family'    => 'Fonts',
    ];

    /**
     * Allowed gradient directions for the `*-grad-dir` (angle) tokens —
     * value => arrow label. Shared by the admin appearance page + a host build UI
     * step-6 customizer so both render the same dropdown. Anything outside this
     * set fails the 'angle' validator and falls back to the token default.
     */
    public const GRADIENT_DIRECTIONS = [
        '0deg'   => '↑ Up',
        '45deg'  => '↗ Up-right',
        '90deg'  => '→ Right',
        '135deg' => '↘ Down-right',
        '160deg' => '↘ Steep down-right',
        '180deg' => '↓ Down',
        '225deg' => '↙ Down-left',
        '270deg' => '← Left',
        '315deg' => '↖ Up-left',
    ];

    /**
     * Curated allowlist of Google Fonts shipped with the framework.
     *
     * Each entry holds the friendly label, the full CSS font-family value
     * (with system fallbacks at the tail in case Google Fonts is blocked),
     * a category for the admin grouping, and the pre-built <link> URL
     * with sensible weight ranges.
     *
     * Admins not satisfied with the allowlist can paste any value into
     * the per-slot text input (the validator accepts arbitrary
     * font-family strings minus injection chars), and supply matching
     * <link> tags via the per-site `theme.font.custom_links` textarea
     * which is emitted verbatim. Self-hosted faces work the same way -
     * paste the @font-face block as a <style> in custom_links.
     */
    public const FONT_LIBRARY = [
        // Sans-serif
        'inter'           => ['label' => 'Inter',           'family' => "'Inter', system-ui, sans-serif",        'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap'],
        'roboto'          => ['label' => 'Roboto',          'family' => "'Roboto', system-ui, sans-serif",       'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap'],
        'open-sans'       => ['label' => 'Open Sans',       'family' => "'Open Sans', system-ui, sans-serif",    'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;500;600;700&display=swap'],
        'lato'            => ['label' => 'Lato',            'family' => "'Lato', system-ui, sans-serif",         'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Lato:wght@400;700&display=swap'],
        'source-sans-3'   => ['label' => 'Source Sans 3',   'family' => "'Source Sans 3', system-ui, sans-serif",'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&display=swap'],
        'poppins'         => ['label' => 'Poppins',         'family' => "'Poppins', system-ui, sans-serif",      'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap'],
        'montserrat'      => ['label' => 'Montserrat',      'family' => "'Montserrat', system-ui, sans-serif",   'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&display=swap'],
        'nunito'          => ['label' => 'Nunito',          'family' => "'Nunito', system-ui, sans-serif",       'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700&display=swap'],
        'work-sans'       => ['label' => 'Work Sans',       'family' => "'Work Sans', system-ui, sans-serif",    'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Work+Sans:wght@400;500;600;700&display=swap'],
        'ibm-plex-sans'   => ['label' => 'IBM Plex Sans',   'family' => "'IBM Plex Sans', system-ui, sans-serif",'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap'],
        'manrope'         => ['label' => 'Manrope',         'family' => "'Manrope', system-ui, sans-serif",      'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700&display=swap'],
        'space-grotesk'   => ['label' => 'Space Grotesk',   'family' => "'Space Grotesk', system-ui, sans-serif",'category' => 'Sans-serif', 'link' => 'https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&display=swap'],
        // Serif
        'lora'            => ['label' => 'Lora',            'family' => "'Lora', Georgia, serif",                'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=Lora:wght@400;500;600;700&display=swap'],
        'merriweather'    => ['label' => 'Merriweather',    'family' => "'Merriweather', Georgia, serif",        'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=Merriweather:wght@400;700&display=swap'],
        'playfair'        => ['label' => 'Playfair Display','family' => "'Playfair Display', Georgia, serif",    'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700&display=swap'],
        'source-serif-4'  => ['label' => 'Source Serif 4',  'family' => "'Source Serif 4', Georgia, serif",      'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=Source+Serif+4:wght@400;500;600;700&display=swap'],
        'crimson-pro'     => ['label' => 'Crimson Pro',     'family' => "'Crimson Pro', Georgia, serif",         'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=Crimson+Pro:wght@400;500;600;700&display=swap'],
        'eb-garamond'     => ['label' => 'EB Garamond',     'family' => "'EB Garamond', Georgia, serif",         'category' => 'Serif',      'link' => 'https://fonts.googleapis.com/css2?family=EB+Garamond:wght@400;500;600;700&display=swap'],
        // Monospace
        'fira-code'       => ['label' => 'Fira Code',       'family' => "'Fira Code', ui-monospace, monospace",  'category' => 'Monospace',  'link' => 'https://fonts.googleapis.com/css2?family=Fira+Code:wght@400;500;700&display=swap'],
        'jetbrains-mono'  => ['label' => 'JetBrains Mono',  'family' => "'JetBrains Mono', ui-monospace, monospace",'category' => 'Monospace','link' => 'https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;700&display=swap'],
        // Display / decorative — Phase 43.30
        'archivo-black'   => ['label' => 'Archivo Black',   'family' => "'Archivo Black', Impact, sans-serif",   'category' => 'Display',    'link' => 'https://fonts.googleapis.com/css2?family=Archivo+Black&display=swap'],
        'bebas-neue'      => ['label' => 'Bebas Neue',      'family' => "'Bebas Neue', Impact, sans-serif",      'category' => 'Display',    'link' => 'https://fonts.googleapis.com/css2?family=Bebas+Neue&display=swap'],
        'pacifico'        => ['label' => 'Pacifico',        'family' => "'Pacifico', cursive",                   'category' => 'Display',    'link' => 'https://fonts.googleapis.com/css2?family=Pacifico&display=swap'],
    ];

    private SettingsService $settings;
    /** Memo for resolved token maps, keyed by mode + serialised context.
     *  renderFontLinks + renderOverrideStyle both ask for the light palette;
     *  without this memo each call re-iterates 44 settings reads. With it,
     *  the second call is a hash hit. */
    private array $tokenMemo = [];

    public function __construct(?SettingsService $settings = null)
    {
        $this->settings = $settings ?? SettingsService::shared();
    }

    public function definitionsByGroup(string $group): array
    {
        $out = [];
        foreach (self::TOKEN_DEFINITIONS as $key => $def) {
            if (($def['group'] ?? '') === $group) $out[$key] = $def;
        }
        return $out;
    }

    public function allKeys(): array
    {
        return array_keys(self::TOKEN_DEFINITIONS);
    }

    /**
     * @return array<int, string> color token keys only (have default_dark)
     */
    public function colorKeys(): array
    {
        $out = [];
        foreach (self::TOKEN_DEFINITIONS as $key => $def) {
            if (($def['validator'] ?? '') === 'color') $out[] = $key;
        }
        return $out;
    }

    /**
     * Resolve tokens for the requested mode.
     *
     * Light mode: returns ONLY admin-customized tokens (empty/invalid drop
     * to header.php's hardcoded :root fallback). This is the legacy v1 +
     * v2 behavior so the light render stays unchanged when admin hasn't
     * touched anything.
     *
     * Dark mode: returns EVERY color token, using either the admin's saved
     * `<key>.dark` value or the shipped `default_dark`. Always emits the
     * full dark palette so OS-preference dark mode flips correctly even
     * when the admin hasn't customized dark.
     *
     * @param string     $mode     'light' | 'dark'
     * @param array|null $context  reserved for future group/user cascade
     * @return array<string, string> CSS variable name (no leading --) => value
     */
    public function resolveTokens(string $mode = 'light', ?array $context = null): array
    {
        $memoKey = $mode . '|' . ($context === null ? '' : md5(serialize($context)));
        if (isset($this->tokenMemo[$memoKey])) {
            return $this->tokenMemo[$memoKey];
        }
        $out = [];
        // Tenant ordinal-tint derivation (tertiary/quaternary/quinary) from the
        // tenant's brand. Empty when no ThemeExtension is bound, so it only
        // overrides the 6 ordinal-tint defaults for tenant renders.
        $ordinalDerived = $this->resolveOrdinalDerived($mode);
        if ($mode === 'dark') {
            // Always emit a full dark palette. Color tokens use `<key>.dark`
            // (or default_dark); length/unitless tokens are mode-agnostic
            // so we don't include them in the dark block.
            // Hue source for a colourless light value that has to turn dark (a white header): the site's own
            // dark page background, so the surface sits in the same family as the page under it.
            $pageDark = $this->darkValueFor('theme.palette.default.bg', self::TOKEN_DEFINITIONS['theme.palette.default.bg'], $ordinalDerived, null);
            foreach (self::TOKEN_DEFINITIONS as $settingKey => $def) {
                if (($def['validator'] ?? '') !== 'color') continue;
                $out[(string) $def['css']] = $this->darkValueFor($settingKey, $def, $ordinalDerived, $pageDark);
            }
            // Batch F2 (done): the gray-* ramp is now aliased onto the theme
            // neutrals in app.css (--color-gray-N: var(--bg-page|--text-*|…)),
            // so it mode-flips through those tokens automatically — no implicit
            // dark ramp emitted here any more.
            $this->tokenMemo[$memoKey] = $out;
            return $out;
        }

        // Light mode: emit the FULL palette (defaults + admin overrides).
        // Symmetric with 'dark'. Originally light was emit-only-overrides
        // (Batches A + B) on the assumption the hardcoded :root in
        // header.php carried defaults - but it only carries the gray-*
        // ramp + the seven brand colors, NOT the new bg-* / text-* /
        // border-* / radius-* / font-size-* tokens. So for light mode
        // those would have resolved to undefined without admin
        // customization. Always emitting defaults makes both modes
        // self-consistent and lets var(--bg-page) etc. always resolve.
        foreach (self::TOKEN_DEFINITIONS as $settingKey => $def) {
            $raw = trim((string) $this->settings->get($settingKey, '', 'site'));
            if ($raw === '' && isset(self::LEGACY_FALLBACK[$settingKey])) {
                $raw = trim((string) $this->settings->get(self::LEGACY_FALLBACK[$settingKey], '', 'site'));
            }
            $css = (string) $def['css'];
            $value = ($raw !== '' && $this->validate($raw, (string) $def['validator']))
                ? $raw
                : ($ordinalDerived[$css] ?? (string) $def['default']);
            $out[$css] = $value;
        }
        // Batch F2 (done): gray-* ramp aliased onto the theme neutrals in
        // app.css, so it flips through --bg-page/--text-*/--border-* per mode.
        // No implicit light ramp needed — picking Light re-asserts those
        // neutral tokens, and the ramp follows.
        $this->tokenMemo[$memoKey] = $out;
        return $out;
    }

    /**
     * One colour token's dark value: the site's saved `<key>.dark`; else — when the site customised the LIGHT
     * value — a dark value derived from it; else the shipped `default_dark` (or the ordinal derivation).
     *
     * Why the middle step exists (StoriesDen, 2026-10-07, board #403): a site that set only light colours got
     * the STOCK dark palette for those tokens, which belongs to a different design — a warm brown sidebar
     * turned indigo (#1e1b4b), the white header turned slate (#111827) under a dark-text logo, and the brand
     * rust #a85632 became the stock coral. The site's own colour is a far better starting point.
     *
     * @param array{css:string, default:string, default_dark:string} $def
     * @param array<string,string> $ordinalDerived
     */
    private function darkValueFor(string $settingKey, array $def, array $ordinalDerived, ?string $pageDark): string
    {
        $css = (string) $def['css'];
        $raw = trim((string) $this->settings->get($settingKey . '.dark', '', 'site'));
        if ($raw === '' && isset(self::LEGACY_FALLBACK[$settingKey])) {
            $raw = trim((string) $this->settings->get(self::LEGACY_FALLBACK[$settingKey] . '.dark', '', 'site'));
        }
        if ($raw !== '' && $this->validate($raw, 'color')) return $raw;

        $light = trim((string) $this->settings->get($settingKey, '', 'site'));
        if ($light === '' && isset(self::LEGACY_FALLBACK[$settingKey])) {
            $light = trim((string) $this->settings->get(self::LEGACY_FALLBACK[$settingKey], '', 'site'));
        }
        if ($light !== '' && $this->validate($light, 'color')) {
            $derived = self::deriveDark($light, (string) $def['default'], (string) $def['default_dark'], $pageDark);
            if ($derived !== null) return $derived;
        }
        return $ordinalDerived[$css] ?? (string) $def['default_dark'];
    }

    /**
     * Turn a site's LIGHT-mode colour into its dark-mode counterpart, using the shipped light/dark defaults of
     * the same token to tell what role it plays:
     *
     *  - the defaults stay on the same side (a brand colour, a chrome surface that is dark in both modes, text
     *    on a brand fill): keep the site's hue and saturation and move its lightness by the same amount the
     *    defaults move. Rust stays rust, a little brighter; a dark brown sidebar stays that sidebar.
     *  - the defaults flip sides (a light surface that goes dark, dark text that goes light): if the site's
     *    colour is already on the dark-mode side, it was chosen for that and is kept. Otherwise it flips to the
     *    default's dark-mode lightness in the site's own hue (surfaces lose some saturation, so a cream panel
     *    becomes a deep warm brown, not a muddy orange). A colourless value — a white header — borrows the hue
     *    of the site's dark page background ($tint) so it does not go cold against a warm page.
     *
     * Only #rgb / #rgba / #rrggbb / #rrggbbaa are derived (alpha kept); anything else returns null and the
     * caller falls back to the shipped default, exactly as before.
     */
    public static function deriveDark(string $light, string $default, string $defaultDark, ?string $tint = null): ?string
    {
        $site = self::hexToRgba($light);
        $d    = self::hexToRgba($default);
        $dd   = self::hexToRgba($defaultDark);
        if ($site === null || $d === null || $dd === null) return null;

        [$h, $s, $l] = self::rgbToHsl($site[0], $site[1], $site[2]);
        $ld  = self::rgbToHsl($d[0], $d[1], $d[2])[2];
        $ldd = self::rgbToHsl($dd[0], $dd[1], $dd[2])[2];

        if (($ld < 0.5) === ($ldd < 0.5)) {
            $l = max(0.0, min(1.0, $l + ($ldd - $ld)));
        } elseif (($l < 0.5) === ($ldd < 0.5)) {
            return $light;   // already right for dark mode
        } else {
            if ($s < 0.08 && $tint !== null && ($t = self::hexToRgba($tint)) !== null) {
                [$h, $s] = self::rgbToHsl($t[0], $t[1], $t[2]);
            } elseif ($ldd < 0.5) {
                $s *= 0.6;   // a dark surface reads better a little quieter than the light one
            }
            $l = $ldd;
        }

        [$r, $g, $b] = self::hslToRgb($h, $s, $l);
        $hex = sprintf('#%02x%02x%02x', $r, $g, $b);
        return $site[3] < 255 ? $hex . sprintf('%02x', $site[3]) : $hex;
    }

    /** @return array{0:int,1:int,2:int,3:int}|null r,g,b,a 0–255 */
    private static function hexToRgba(string $hex): ?array
    {
        if (!preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', trim($hex), $m)) return null;
        $x = $m[1];
        if (strlen($x) <= 4) $x = implode('', array_map(static fn ($c) => $c . $c, str_split($x)));
        $p = array_map('hexdec', str_split($x, 2));
        return [$p[0], $p[1], $p[2], $p[3] ?? 255];
    }

    /** @return array{0:float,1:float,2:float} h 0–1, s 0–1, l 0–1 */
    private static function rgbToHsl(int $r, int $g, int $b): array
    {
        $r /= 255; $g /= 255; $b /= 255;
        $max = max($r, $g, $b); $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) return [0.0, 0.0, $l];
        $dlt = $max - $min;
        $s = $l > 0.5 ? $dlt / (2 - $max - $min) : $dlt / ($max + $min);
        $h = match (true) {
            $max === $r => ($g - $b) / $dlt + ($g < $b ? 6 : 0),
            $max === $g => ($b - $r) / $dlt + 2,
            default     => ($r - $g) / $dlt + 4,
        };
        return [$h / 6, $s, $l];
    }

    /** @return array{0:int,1:int,2:int} */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        if ($s <= 0.0) { $v = (int) round($l * 255); return [$v, $v, $v]; }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): int {
            if ($t < 0) $t += 1; if ($t > 1) $t -= 1;
            $v = $t < 1 / 6 ? $p + ($q - $p) * 6 * $t : ($t < 1 / 2 ? $q : ($t < 2 / 3 ? $p + ($q - $p) * (2 / 3 - $t) * 6 : $p));
            return (int) round(max(0, min(1, $v)) * 255);
        };
        return [$f($h + 1 / 3), $f($h), $f($h - 1 / 3)];
    }

    /**
     * Derive the tenant's ordinal LIGHT-TINT palettes (tertiary / quaternary /
     * quinary) from its brand so a tenant section set to one of those ordinals
     * harmonises with the site's own colors instead of the framework's hand-tuned
     * coral / mint / cream defaults.
     *
     * Gated on tenant context: the APEX (and framework-only / CLI installs,
     * where no theme extension is bound) gets
     * an empty map → the static TOKEN_DEFINITIONS defaults stand. The bold
     * ordinals (primary, secondary) are NOT here — they already track the brand
     * via the color_primary / color_secondary LEGACY_FALLBACK. An explicit
     * per-ordinal-tint setting still wins (this only fills the unset fallback).
     *
     * @return array<string,string> css-var-name => hex (6 ordinal-tint keys), or []
     */
    private function resolveOrdinalDerived(string $mode): array
    {
        // Brand-tint derivation is a host feature, surfaced via the
        // ThemeExtension hook. With no host bound (or the framework default
        // NullThemeExtension) this returns [] and the static TOKEN_DEFINITIONS
        // defaults stand.
        $ext = $this->themeExtension();
        if ($ext === null) return [];

        $dark   = $mode === 'dark';
        $defKey = $dark ? 'default_dark' : 'default';
        // The brand HUE is mode-independent (a teal brand is teal in both
        // modes; deriveOrdinalTints supplies the dark/light lightness band). So
        // in dark mode prefer an explicit color_primary.dark, then fall back to
        // the light color_primary the site actually set, then the default.
        $brandFor = function (string $base) use ($dark, $defKey): string {
            $v = $dark ? trim((string) $this->settings->get($base . '.dark', '', 'site')) : '';
            if ($v === '') $v = trim((string) $this->settings->get($base, '', 'site'));
            if ($v === '') $v = (string) self::TOKEN_DEFINITIONS[$base][$defKey];
            return $v;
        };
        return $ext->deriveOrdinalTints(
            $brandFor('theme.palette.primary.bg'),
            $brandFor('theme.palette.secondary.bg'),
            $dark
        ) ?? [];
    }

    /** Resolve the bound {@see \Core\Theme\ThemeExtension}, or null if none. */
    private function themeExtension(): ?\Core\Theme\ThemeExtension
    {
        try {
            if (class_exists(\Core\Container\Container::class)) {
                $c = \Core\Container\Container::global();
                if ($c->has(\Core\Theme\ThemeExtension::class)) {
                    $e = $c->get(\Core\Theme\ThemeExtension::class);
                    if ($e instanceof \Core\Theme\ThemeExtension) return $e;
                }
            }
        } catch (\Throwable) {
            // fall through
        }
        return null;
    }

    /**
     * Render BOTH a light :root override block (only when admin set things)
     * AND a dark block scoped to two selectors:
     *   @media (prefers-color-scheme: dark) :root  — OS preference
     *   body.theme-dark                            — manual toggle (Batch D)
     *
     * Same vars emitted under both selectors. Light fallbacks live in
     * header.php's hardcoded :root; dark always emits a full palette so
     * the swap is complete.
     */
    public function renderOverrideStyle(?array $context = null): string
    {
        $out = '';

        // ── Light palette ──
        // :root { ... }              — baseline for everyone
        // body.theme-light { ... }   — re-asserts light when user explicitly
        //                              chose light on a dark-OS device, so
        //                              they win over @media (prefers-color-scheme: dark)
        $light = $this->resolveTokens('light', $context);
        $lightVars = '';
        foreach ($light as $name => $value) {
            $lightVars .= "    --" . $this->cssEscape($name)
                        . ": " . $this->cssEscape($value) . ";\n";
        }
        // Theming v2 generic "active" layer — maps the legacy consumed var
        // names onto the v2 source palettes. Appended AFTER the token vars so
        // it overrides the legacy literals (Phase 1 keeps both). The values
        // are var() references that flip per mode, so the same block is added
        // to light + dark.
        $lightVars .= $this->renderGenericLayerVars();
        if ($lightVars !== '') {
            // Emit a --font alias so existing chrome that uses var(--font)
            // (header.php hardcoded font ramp) flips to the admin's body
            // font choice without a chrome-wide migration. Fonts are
            // mode-agnostic so this only needs to land in the light block;
            // dark inherits through cascade.
            $alias = "    --font: var(--font-family-body);\n";
            $out .= "<style>\n/* Theme - light (baseline + body.theme-light override) */\n"
                  . ":root {\n" . $lightVars . $alias . "}\n"
                  . "body.theme-light {\n" . $lightVars . $alias . "}\n"
                  . "</style>\n";
        }

        // ── Dark palette ──
        // @media (prefers-color-scheme: dark) :root { ... }   — OS preference
        // body.theme-dark { ... }                              — manual toggle
        $dark = $this->resolveTokens('dark', $context);
        $darkVars = '';
        foreach ($dark as $name => $value) {
            $darkVars .= "    --" . $this->cssEscape($name)
                       . ": " . $this->cssEscape($value) . ";\n";
        }
        $darkVars .= $this->renderGenericLayerVars();
        if ($darkVars !== '') {
            $out .= "<style>\n/* Theme - dark (OS preference + body.theme-dark) */\n"
                  . "@media (prefers-color-scheme: dark) {\n  :root {\n" . $darkVars . "  }\n}\n"
                  . "body.theme-dark {\n" . $darkVars . "}\n"
                  . "</style>\n";
        }

        return $out;
    }

    /**
     * Theming v2 — the generic "active" layer (docs/theming-v2-spec.md §2).
     *
     * Maps the variable names components already consume onto the v2 source
     * palettes. Because these are `var(--…)` references (not literals), the
     * same block is emitted under both the light and dark selectors and each
     * reference resolves to the active-mode value automatically — so a
     * section that later remaps, say, `--bg-page` to `var(--tertiary-bg)` is
     * correct in both modes with no dark-specific rule.
     *
     * Phase 1: appended after the legacy token vars so it overrides them
     * (the legacy `theme.color.*` tokens still emit but are now inert).
     * Phase 3 removes the legacy tokens + migrates settings to theme.palette.*.
     */
    private function renderGenericLayerVars(): string
    {
        static $map = [
            // neutral surfaces / text / borders / accent / line ← default palette
            'bg-page'        => 'default-bg',
            'bg-panel'       => 'default-surface',
            'text-default'   => 'default-text',
            'text-muted'     => 'default-text-muted',
            'text-subtle'    => 'default-text-subtle',
            'border-default' => 'default-border',
            'border-strong'  => 'default-border-strong',
            'border-subtle'  => 'default-border-subtle',
            'accent-subtle'  => 'default-accent-tint',
            'accent-contrast'=> 'default-accent-contrast',
            // brand color names ← primary/secondary ordinals + semantics ← default
            'color-primary'      => 'primary-bg',
            'color-primary-dark' => 'primary-grad',
            'color-secondary'    => 'secondary-bg',
            'color-success'      => 'default-success',
            'color-danger'       => 'default-danger',
            'color-warning'      => 'default-warning',
            'color-info'         => 'default-info',
            // Neutral gray ramp ← default palette. Emitted here (per-mode)
            // rather than as static :root aliases in app.css so they RE-RESOLVE
            // under body.theme-dark / @media dark — a plain `--x: var(--y)` at
            // :root freezes to :root's (light) value and never flips. Lightest
            // → surfaces, mid → borders/subtle text, darkest → ink.
            'color-gray-50'      => 'default-bg',
            'color-gray-100'     => 'default-border-subtle',
            'color-gray-200'     => 'default-border',
            'color-gray-300'     => 'default-border-strong',
            'color-gray-400'     => 'default-text-subtle',
            'color-gray-500'     => 'default-text-muted',
            // 600 and 800 were missing (UI/UX review 30 Nov): they stayed dark grey in dark mode, so text set in
            // them (module slugs, field help) measured 1.9 : 1 there.
            'color-gray-600'     => 'default-text-muted',
            'color-gray-700'     => 'default-text',
            'color-gray-800'     => 'default-text',
            'color-gray-900'     => 'default-text',
            // (legacy --surface-* helpers retired in Phase 4 — sections use
            //  data-palette now; no view references var(--surface-*) anymore.)
        ];
        $out = '';
        foreach ($map as $generic => $source) {
            $out .= "    --{$generic}: var(--{$source});\n";
        }
        return $out;
    }

    /**
     * CSS-context escape for emission inside <style>. HTML entities are
     * NOT decoded inside <style>, so htmlspecialchars produces literal
     * "&apos;" / "&quot;" tokens that break CSS parsers. Instead, strip
     * the only chars that can escape the style context or close a rule
     * early - "<", ">", and "}" - and trust the per-token validators
     * (which already reject ";" and "{") for everything else. Quotes and
     * parens stay intact because both are legitimate CSS.
     */
    private function cssEscape(string $v): string
    {
        // Phase 43.196b H2 — defense-in-depth. Pre-fix this stripped
        // ONLY `<>}` and relied on per-token validators rejecting `;`
        // and `{`. If any validator has a gap (or a new token type is
        // added without rejecting those chars), the cssEscape layer
        // was a no-op. Now also strip `;` (statement separator —
        // breaks out of any declaration) + CR/LF/TAB + `/*` (comment
        // opener can escape into adjacent rules). Keep `"`/`(`/`)`
        // since `url(...)` + quoted strings are legit in many token
        // types. The cleaner long-term shape is one allowlist
        // validator per token; this is the cheap belt-and-suspenders.
        return str_replace(['<', '>', '}', '{', ';', "\r", "\n", "\t", '/*'], '', $v);
    }

    public function validate(string $value, string $type): bool
    {
        $value = trim($value);
        return match ($type) {
            'color'       => $this->isValidCssColor($value),
            'length'      => $this->isValidCssLength($value),
            'unitless'    => $this->isValidUnitless($value),
            'font_family' => $this->isValidFontFamily($value),
            'font_style'  => $this->isValidFontStyle($value),
            'angle'       => $this->isValidAngle($value),
            default       => false,
        };
    }

    private function isValidCssColor(string $v): bool
    {
        $v = strtolower($v);
        if (preg_match('/^#[0-9a-f]{3,8}$/', $v)) return true;
        if (preg_match('/^(rgba?|hsla?)\(\s*[0-9.,%\s\/]+\)$/', $v)) return true;
        if (preg_match('/^[a-z]{3,30}$/', $v)) return true;
        return false;
    }

    private function isValidCssLength(string $v): bool
    {
        if (strlen($v) > 12) return false;
        return (bool) preg_match('/^\d{1,5}(\.\d{1,3})?(px|rem|em|%)$/i', $v);
    }

    private function isValidUnitless(string $v): bool
    {
        return (bool) preg_match('/^\d{1,6}$/', $v);
    }

    /**
     * Gradient-direction validator (theming v2 `*-grad-dir` tokens). Accepts
     * an angle like `135deg` / `.5turn` / `0.25rad` OR a `to <side>` keyword
     * phrase like `to bottom right`. Mode-agnostic (no dark variant).
     */
    private function isValidAngle(string $v): bool
    {
        $v = strtolower(trim($v));
        if (strlen($v) > 24) return false;
        if (preg_match('/^-?\d{1,3}(\.\d{1,3})?(deg|grad|rad|turn)$/', $v)) return true;
        if (preg_match('/^to (top|bottom|left|right)( (top|bottom|left|right))?$/', $v)) return true;
        return false;
    }

    /**
     * Permissive font-family validator. Accepts the tokens that legitimate
     * font-family values use (letters, digits, single + double quotes,
     * commas, hyphens, spaces, dots) and rejects everything that could
     * smuggle a CSS injection - semicolons, braces, parens, slashes,
     * backslashes, less/greater-than. Length capped at 200 chars.
     */
    private function isValidFontFamily(string $v): bool
    {
        if ($v === '' || strlen($v) > 200) return false;
        return (bool) preg_match("/^[A-Za-z0-9\s,'\".\-]+$/", $v);
    }

    /**
     * Phase 43.33 — restricted-keyword validator for font-style tokens.
     * Accepts only the three CSS keywords we want to expose; rejects
     * anything else (including the `oblique <angle>` form, which has
     * inconsistent rendering support across web fonts).
     */
    private function isValidFontStyle(string $v): bool
    {
        return in_array(strtolower(trim($v)), ['normal', 'italic', 'oblique'], true);
    }

    /**
     * Emit <link> tags for the curated Google Fonts in active use, plus
     * any extra <link> URLs the admin pasted into the custom_links
     * textarea. Returns a single HTML string ready for the <head>.
     *
     * The "in active use" rule: walk the four font-family slots, look up
     * each resolved family string in FONT_LIBRARY by exact match, dedupe
     * the matched entries by key, emit their links. Custom values that
     * don't match a library entry simply get no auto-link.
     */
    public function renderFontLinks(?array $context = null): string
    {
        $tokens = $this->resolveTokens('light', $context);
        $usedKeys = [];
        foreach (['font-family-heading','font-family-body','font-family-mono','font-family-button'] as $slot) {
            $family = $tokens[$slot] ?? null;
            if ($family === null) continue;
            foreach (self::FONT_LIBRARY as $key => $entry) {
                if ((string) $entry['family'] === $family) {
                    $usedKeys[$key] = true;
                    break;
                }
            }
        }

        $out = '';
        if (!empty($usedKeys)) {
            // One preconnect for the whole bundle, then the actual link tags.
            $out .= '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
            $out .= '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
            foreach (array_keys($usedKeys) as $key) {
                $href = (string) self::FONT_LIBRARY[$key]['link'];
                $href = htmlspecialchars($href, ENT_QUOTES | ENT_HTML5);
                $out .= '<link rel="stylesheet" href="' . $href . '">' . "\n";
            }
        }

        // Admin-pasted custom <link> URLs. Stored as a newline-separated
        // text blob; we emit one <link> per non-empty trimmed line that
        // Admin-pasted custom <link> URLs. Stored as a newline-separated
        // text blob; we emit one <link> per non-empty trimmed line that
        // looks like an http(s) URL. Anything else is dropped silently.
        $blob = (string) $this->settings->get('theme.font.custom_links', '', 'site');
        if ($blob !== '') {
            foreach (preg_split('/\r?\n/', $blob) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (!preg_match('#^https?://[^\s\"<>]+$#i', $line)) continue;
                if (strlen($line) > 500) continue;
                $line = htmlspecialchars($line, ENT_QUOTES | ENT_HTML5);
                $out .= '<link rel="stylesheet" href="' . $line . '">' . "\n";
            }
        }

        return $out;
    }
}
