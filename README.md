# claudephpframework

A modular PHP MVC framework built around an explicit module system, opinionated
defaults for security and compliance, and a runtime designed to make adding
features feel like editing a folder rather than rewiring an application.

This repository is the **open-source core**. A separate, paid repository ships 
additional modules (commerce, social, scheduling, etc.) that can be loaded 
alongside core when present. Core is fully self-contained — every install boots 
cleanly without the premium repo.

## What ships in core

30 modules covering the surfaces every web application eventually needs:

- **Compliance** — GDPR DSARs, CCPA opt-outs, COPPA age-gates, cookie consent,
  versioned Terms/Privacy with required acceptance, time-based retention sweeps,
  email suppressions and unsubscribe handling, WCAG 2.1 AA static linting.
- **Security** — HMAC-sealed audit log with read-only viewer, login anomaly
  detection (IP geolocation), HIBP password breach checking, scoped API keys.
- **Site management** — administrable Pages with SEO metadata, drag-and-drop
  Menus over hierarchical link sources, FAQ, taxonomies (multi-vocabulary
  classification with adjacency + closure-table hybrid), feature flags, runtime
  settings, third-party integration credential vault, CSV/JSON import-export,
  user profiles.
- **UI primitives** — Site Blocks (HTML, hero, image, video, CTA, login,
  register, newsletter forms) and Core Blocks (admin observability tiles) for
  the page composer.
- **Notifications** — per-user inbox with bell endpoint, email + in-app
  channels.

Plus the framework runtime: container, router, migrations, queue, scheduler,
cache, mail, SMS, file storage, search, payments-gateway interface, sessions
(file or DB), themes (color palettes, dark mode), CSRF, RBAC, 2FA
(email / SMS / TOTP), OAuth (Google / Microsoft / Apple / Facebook / LinkedIn).

## How it compares

What you get in the box with this open-source core, compared with other popular PHP frameworks.
**✓** = built in · **+** = an add-on or separate package (often first-party) · **–** = not included.

| Capability | ClaudePHPFramework | Laravel | Symfony | CodeIgniter | Yii |
|---|:-:|:-:|:-:|:-:|:-:|
| User auth (password + reset) | ✓ | ✓ | ✓ | + | ✓ |
| OAuth login (Google, Microsoft, Apple, Facebook, LinkedIn) | ✓ | + | + | + | + |
| Two-factor auth (TOTP + recovery codes) | ✓ | + | + | + | + |
| Email and SMS sign-in codes | ✓ | – | – | + (email) | – |
| Roles and permissions (RBAC) | ✓ | + | + | + | ✓ |
| Scoped API keys | ✓ | + | + | – | – |
| Login anomaly detection | ✓ | – | – | – | – |
| Tamper-evident audit log | ✓ | + | + | – | – |
| GDPR data export and erasure | ✓ | – | – | – | – |
| CCPA "Do Not Sell" flow | ✓ | – | – | – | – |
| COPPA age gate | ✓ | – | – | – | – |
| Cookie consent banner | ✓ | – | – | – | – |
| Policy pages with acceptance tracking | ✓ | – | – | – | – |
| Data retention sweeps | ✓ | – | – | – | – |
| Mail through several providers | ✓ | + | + | + | + |
| Bounce and complaint handling | ✓ | – | – | – | – |
| SMS through several providers | ✓ | – | – | – | – |
| In-app notifications with per-user preferences | ✓ | ✓ (no preferences) | + | – | – |
| Admin area | ✓ | + | + | – | + |
| Settings UI | ✓ | – | – | – | – |
| Page composer (drag-and-drop blocks, 18 blocks) | ✓ | – | – | – | – |
| Themes (presets, dark mode) | ✓ | – | – | – | – |
| Menu builder | ✓ | – | – | – | – |
| Feature flags | ✓ | + | + | – | – |
| Import and export | ✓ | + | + | – | – |
| Taxonomy (tags and categories) | ✓ | + | – | – | – |
| System status (database, queue, scheduler) | ✓ | + | – | – | – |
| Queue worker and scheduler | ✓ | ✓ | ✓ | + | ✓ |
| ORM / query builder | ✓ | ✓ | ✓ | ✓ | ✓ |
| Migrations | ✓ | ✓ | ✓ | ✓ | ✓ |

The other frameworks are excellent, with far larger ecosystems; this table is about what arrives
ready on day one. It was checked in December 2026. If a row is wrong or out of date, please
[open an issue](https://github.com/wilgrobe/claudephpframework/issues) and we will fix it.
The longer version, with notes on each area, is at
[claudephpbuilder.com/core-features](https://www.claudephpbuilder.com/core-features).

## Requirements

| Dependency       | Minimum                      |
|------------------|------------------------------|
| PHP              | 8.2+                         |
| MySQL / MariaDB  | 8.0+ / 10.6+                 |
| Composer         | 2.x                          |
| Web server       | Apache or Nginx              |
| PHP extensions   | `dom` `json` `mbstring` `openssl` `pdo` `pdo_mysql` `sodium` `gd` |

## Quick start

Create an empty MySQL database first, then:

```bash
git clone https://github.com/wilgrobe/claudephpframework.git
cd claudephpframework

cp .env.example .env
# Edit .env: set DB_*, APP_URL=http://127.0.0.1:8000, and APP_KEY (32+ random characters).
# One way to make a key: php -r "echo bin2hex(random_bytes(24));"

composer install
php artisan migrate

# Try it without setting up a web server:
php -S 127.0.0.1:8000 -t public
```

Open http://127.0.0.1:8000/login. With `APP_ENV=local`, the install has three development accounts and the login page
has a one-click button for each; that shortcut is refused when `APP_ENV=production`.

With `APP_ENV=production`, `php artisan migrate` creates one super-admin with a random password and prints it once.
Sign in and change it, or set a new one with `php artisan admin:password --email=you@example.com`. Set `APP_ENV` before
the first migrate. A database created in development keeps its development accounts.

For a real server, point the document root at `/public/` (Apache, or nginx with `nginx.conf.example`).

## Architecture

```
claudephpframework/
├── app/                 controllers + views + middleware that ship with core
├── artisan              command-line tool
├── bin/                 helper scripts
├── config/              app, database, modules, payments, services, storage
├── core/                framework runtime — container, router, auth, queue,
│                        migrator, module registry, services, cache, mail
├── database/migrations/ schema migrations + seed migrations
├── docs/                developer documentation (start with modules.md)
├── modules/             30 core modules — each a self-contained provider
├── public/              web root (index.php, .htaccess, assets/)
├── routes/              web.php + api.php
├── storage/             logs, cache, uploads (gitignored)
└── tests/               PHPUnit Unit + Feature suites
```

The single most-important file to read before extending the framework is
[`docs/modules.md`](docs/modules.md). It documents the `ModuleProvider` hooks,
the three-form naming convention (folder vs `name()` vs URL), how
routes/views/migrations/blocks/permissions wire together, and the rules around
the core/premium tier split.

## Module system

Every feature in the framework is a module under `modules/<name>/`. A module
contributes a `module.php` file that returns a `Core\Module\ModuleProvider`
instance. The provider declares routes, views, migrations, blocks for the page
composer, link sources for the menu builder, GDPR handlers for the DSAR
pipeline, retention rules for time-based purging, and any other framework
hook the module needs.

`php artisan make:module Name` makes an empty one. The registry's filesystem
scan picks it up on the next request — no config edits, no service location.

## Core and premium

Modules declare their distribution tier:

```php
public function tier(): string { return 'core'; }     // default
public function tier(): string { return 'premium'; }  // proprietary repo
```

Premium modules pass through an `EntitlementCheck` contract during dependency
resolution. The default `AlwaysGrantEntitlement` grants everything that's
physically on disk — right for self-hosted installs. The hosted
[Claude PHP Builder](https://www.claudephpbuilder.com/) (in beta) binds its own
implementation and loads only the premium modules each site was built with.

The framework enforces one strict invariant: **core modules MUST NOT depend on
premium modules**. A unit test in `tests/Unit/Module/CorePremiumIntegrityTest.php`
fails CI if any core module's `requires()` references a known premium name —
catching the violation before it can break the open-source install.

## Running the test suite

```bash
vendor/bin/phpunit                              # everything
vendor/bin/phpunit --testsuite Unit             # fast unit tests only
vendor/bin/phpunit --filter CorePremium         # the tier-integrity gate
```

CI runs the suite on PHP 8.2, 8.3 and 8.4.

**Before pushing:** turn on the repo's hooks once per clone —

```bash
git config core.hooksPath .githooks
```

`.githooks/pre-push` runs `php artisan deploy:preflight` (the whole suite, every
migration parses, changed files lint) and refuses the push if anything fails.
The same checks run in CI on every push and pull request
(`.github/workflows/tests.yml`), so a pull request is tested whether or not the
hook is on.

## Built-in artisan commands

```bash
php artisan help                 # list every command
php artisan migrate              # run pending migrations
php artisan migrate:status       # show applied vs pending
php artisan module:cache         # write storage/cache/modules.php manifest
php artisan module:clear         # remove the manifest (forces filesystem scan)
php artisan schedule:run         # master cycle for scheduled tasks
php artisan queue:work           # consume the database-backed job queue
php artisan cleanup              # purge stale sessions / tokens / nonces
php artisan admin:password       # set a new super-admin password
```

## Pre-launch checklist

- `APP_KEY` is 32+ random characters
- `APP_ENV=production`, `APP_DEBUG=false`
- HTTPS configured; HSTS uncommented in `.htaccess`
- `TRUSTED_PROXY=` set only if behind a load balancer
- All migrations applied (`php artisan migrate:status` shows nothing pending)
- Cron job: `*/15 * * * * php /path/to/artisan cleanup` — **required, not optional.** Ubuntu/Debian
  ship `session.gc_probability = 0`, so PHP never clears the `sessions` table itself; without this
  line it grows forever (two of our own servers had 128k–157k dead sessions before it was added).
- Cron job: `* * * * * php /path/to/artisan schedule:run`
- Queue worker running under supervisord or systemd
- At least one email driver configured in `.env`
- `public/.well-known/security.txt` updated with your contact email

## Documentation

- [`docs/modules.md`](docs/modules.md) — How to build a module
- [`docs/payments-adding-a-gateway.md`](docs/payments-adding-a-gateway.md) — Payment gateway driver pattern
- [`SECURITY.md`](SECURITY.md) — Security policy and vulnerability reporting
- [`CHANGELOG.md`](CHANGELOG.md) — Release history

## Built with ClaudePHPFramework

- [StoriesDen](https://storiesden.com) — writing, formatting and publishing for indie authors.
- [MarketOtter](https://marketotter.com) — marketing planning and automation.

## Contributing

PRs welcome for bugs and core-tier features. New modules with a generic
audience also welcome — see `docs/modules.md` for conventions. Domain-specific
or commercial features tend to fit better in the premium repo.

If you're not sure whether a contribution belongs in core or premium, open an
issue first.

## License

[MIT](LICENSE) — copyright © 2026 Will Groberg.

The premium repository is proprietary and licensed separately. Nothing in this
core repository depends on the premium modules; running, modifying, and
redistributing this code under MIT terms does not require any premium licence.
