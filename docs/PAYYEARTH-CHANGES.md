# PayYearth changes from the upstream UPI Gateway codebase

PayYearth is based on [mynkdev-21/upi-gateway](https://github.com/mynkdev-21/upi-gateway) (MIT) at commit `1c221cf`. Architecture, stack (Laravel 12, Blade, Tailwind 4, MySQL) and all internal pages were kept. This file records what changed.

## Branding
- Product name, `APP_NAME` default, installer, error pages, release scripts, CI workflows, package names and probe identifiers renamed to PayYearth / `payyearth`.
- New logo mark (gradient “P” with orbiting dot) in `resources/views/components/logo.blade.php`, `public/brand/`, installer screens.
- New favicon set: `favicon.svg`, `favicon.ico`, `apple-touch-icon.png`, `site.webmanifest`; meta description, Open Graph and theme-color tags in `layouts/base.blade.php`.
- Upstream author contact links, WhatsApp support numbers, demo site credentials, donation QR and upstream screenshots removed. Original copyright retained in `LICENSE` as MIT requires.

## Homepage
- `resources/views/welcome.blade.php` rebuilt as a fintech landing page: navigation with mobile menu, hero, product introduction, how it works, UPI QR features, automated payment detection (with honest provider status), merchant dashboard overview, developer API with code tabs, integration information, get-started band, footer.
- Removed from the old homepage: fabricated testimonials, an unbacked “99.9% uptime SLA” stat, a pricing section with no billing behind it, and a comparison table claiming no RBI registration is needed.
- “Get Started” opens registration when `ALLOW_REGISTRATION=true`; otherwise it explains admin onboarding and, if `SUPPORT_EMAIL` is set, offers a “Request merchant access” email link.

## Fixes to upstream regressions
- Upstream commit `243225c` (“Sync production gateway folder…”) reverted the dedicated per-merchant order-creation rate limit (`GATEWAY_ORDER_CREATE_API_KEY_RATE_LIMIT`) even though its config and tests remained. Restored `AuthenticateApiKey` and `routes/api.php`.
- The same commit broke the admin transaction-debugger timeline (`Carbon::compare` does not exist). Fixed.
- Registration form placeholder said “Min 8 chars” while the rule is 10.

## New functionality
- **Add merchant (admin):** `Admin → Merchants → Add merchant` creates a merchant with Live API credentials, validates input, enforces the password policy, and writes a `merchant_created` audit log entry. Previously the only ways to create merchants were public registration (disabled by default) or the CLI.
- **Verification assurance:** `Order::verificationAssurance()` and a new `verification_assurance` field in API responses and webhook payloads (`provider_official`, `provider_unofficial`, `manual_review`, `admin_override`, `sandbox`). Orders paid via Paytm for Business show an “Unofficial payment detection” warning in the dashboard.

## Production hardening
- Paytm for Business (unofficial endpoint) is now **disabled by default** (`GATEWAY_ENABLE_PAYTM_BUSINESS=false`), labelled “unofficial auto-check” in the UI, and documented in [PAYMENT-PROVIDERS.md](PAYMENT-PROVIDERS.md).
- `DatabaseSeeder` no longer creates a `test@example.com` / `password` account.
- `app:create-admin` validates the email, asks for confirmation of the password, refuses to silently promote an existing merchant, and returns non-zero exit codes on failure.
- `.env.example`: dedicated DB user instead of root, daily log rotation, `SUPPORT_EMAIL`, documented Paytm Business flag.
- Test suite blocks all outbound HTTP (`Http::preventStrayRequests()`), so tests never reach real providers.
- Installer default database username changed from `root` to `payyearth`.

## Documentation
- New: [PRODUCTION-DEPLOYMENT.md](PRODUCTION-DEPLOYMENT.md) (CLI VPS deployment, Nginx + TLS, Supervisor, cron, caching, updates, backups, checklist) and [PAYMENT-PROVIDERS.md](PAYMENT-PROVIDERS.md).
- README rewritten for PayYearth.

## Not changed
- Dashboard, orders, accounts, settings/API credentials, API docs (apart from the new field), checkout, QR modal, payment status screens, sandbox checkout and admin pages keep their original layouts and behaviour.
- Database schema: no migrations were added or altered.

---

# Second review (stabilization)

## Issue #16 — checkout UTR submission returned 429

**Upstream report:** [mynkdev-21/upi-gateway#16](https://github.com/mynkdev-21/upi-gateway/issues/16), opened 26 Nov 2026, still open upstream with no fix.

**Root cause.** The public checkout routes used `throttle:N,1` without a prefix. Laravel's `ThrottleRequests` then keys the counter only by `domain|client IP`, so every unprefixed throttled route shares one counter per visitor. The checkout page polls `GET /pay/{order}/status` every 4 seconds (15/min). After about 40 seconds the shared counter passes 10, the limit of `POST /pay/{order}/utr`, and the customer's first UTR submission gets `429 Too Many Requests`. Every manual-verification (plain UPI ID) payment was affected, because finding and typing a 12-digit UTR takes longer than 40 seconds.

**Fix (`routes/web.php`).** Each throttled route now has its own counter prefix. Limits are unchanged:

| Route | Limit / min | Prefix |
|---|---|---|
| `GET /pay/{order}/status` | 40 | `pay-status` |
| `POST /pay/{order}/start` | 20 | `pay-start` |
| `GET/POST /pay/{order}/return` | 30 | `pay-return` |
| `POST /pay/{order}/utr` | 10 | `pay-utr` |
| `GET /sandbox/pay/{order}` | 60 | `sandbox-pay-show` |
| `POST /sandbox/pay/{order}/simulate` | 20 | `sandbox-pay-simulate` |
| `POST /login` | 10 | `auth-login` |
| `POST /register` | 10 | `auth-register` |
| `POST /admin/merchants` | 20 | `admin-merchant-store` |

Login and register shared the same counter as each other and as checkout traffic from the same IP (e.g. a shop's NAT). The API is unaffected: it uses explicit, separately keyed limiters in `AuthenticateApiKey`.

**Tests (`tests/Feature/CheckoutRateLimitIsolationTest.php`).** Run against the old unprefixed routes, 5 of the 7 tests fail with 429 (A, both B tests, D and the guard). The 2 that pass on both are the Test C checks that the UTR limit is still enforced, which must hold before and after. All 7 pass with the fix.
- A: 20 status polls, then a UTR submission succeeds and the order moves to review.
- B: status, start and return each reach their own limit while UTR keeps its full allowance; sandbox show and simulate are independent of each other and of live checkout.
- C: the UTR endpoint still returns 429 on the 11th request per minute, resets after a minute, and is tracked per client IP.
- D: the page still polls every 4 s; ten minutes of polling followed by a UTR submission succeeds, and the page reports the review state.
- Guard: every throttled web route must have a prefix, and no prefix may be shared by different routes.

## Upstream commit 1c221cf

`fix: clarify and test checkout redirect domains in settings` changes only `resources/views/settings.blade.php` (field relabelled “Allowed hostnames”, help text, `aria-describedby`/`aria-invalid`) and adds `test_merchant_can_manage_checkout_redirect_domains_from_settings`. It is **not related to Issue #16** and touches no throttling code. PayYearth was cloned at this commit, so its changes are already present unchanged and its test passes. Nothing was cherry-picked.

Its CI run on GitHub failed in 6 of 26 checks. Neither failure comes from that commit:
- **SQLite · PHP 8.2/8.3/8.4 — Tests, Audit & Style:** the `Security audit` step (`composer audit`) exited 1, so the Pint and test steps were skipped. The locked dependencies have published security advisories (see below). These jobs were already failing at `1debe94`, before the redirect-domain work.
- **MySQL 8.0 · PHP 8.2/8.3/8.4 — Concurrency & Feature Tests:** the `Run tests on MySQL 8` step failed. Reproduced locally with the same command (`php artisan test --stop-on-failure` on MySQL 8.0): it stops at `ApiRateLimitAndProductionDefaultsTest::test_valid_authentication_succeeds_and_enforces_merchant_limits` (expected 429, got 201). That is the order-creation rate limiter that upstream commit `243225c` accidentally reverted. MySQL jobs passed at `1debe94` and started failing at `243225c`. PayYearth restored the limiter in the first review.

Upstream at `1c221cf` has 6 failing tests on SQLite. All 6 pass in PayYearth.

## Other changes in this review
- Paytm for Business flag read through one helper, `PaymentAccount::paytmBusinessEnabled()`, which defaults to **disabled** if the setting is missing (previous inline fallbacks defaulted to enabled).
- `docs/PAYMENT-PROVIDERS.md` now states that the integration is a MID + order-status lookup and **not** a Paytm Business/UMP QR-login session.
- Pint style fix in `2026_11_23_000001_restrict_payment_account_deletion.php` (formatting only), so `pint --test` passes.
- Tracked `vendor/` restored byte-for-byte to the upstream commit (an earlier Composer run had regenerated two autoload files).
- Git remote `upstream` keeps fetch access but its push URL is disabled.
- `/screenshots` excluded from release archives.

---

# PHP compatibility stabilization (Dec 2026)

**Problem.** A `composer update` run on PHP 8.4 locked Symfony 8.x components (`symfony/clock`, `css-selector`, `event-dispatcher`, `string`, `translation`, `yaml`), which require PHP ≥ 8.4.1. With that lock, `composer install` fails on PHP 8.2/8.3, including the production VPS (Ubuntu 24.04, PHP 8.3.6).

**Fix.**
- `composer.json`: added `"platform": { "php": "8.2.0" }` under `config` (the only change to that file).
- `composer.lock`: regenerated with `composer update --with-all-dependencies` (no `--ignore-platform-reqs`). The six Symfony packages are now on the 7.4 LTS line, `laravel/pint` (dev) is 1.30.7 (1.31+ requires PHP 8.3), and seven dev tools received patch/minor updates. Laravel stays on 12.77.0. All 114 locked packages accept PHP 8.2.0 and 8.3.6; the lock records `platform-overrides: {"php": "8.2.0"}`.
- `vendor/`: rebuilt with `composer install --no-dev --optimize-autoloader` from the new lock (79 production packages, all dist installs, Composer platform check now requires PHP ≥ 8.2.0).
- `package.json`: Vite floor raised to `^7.3.8` so a fresh resolution can never select a version affected by GHSA-p4f5-76q4-ffq7 (critical; Vite dev server RCE, 7.0.0–7.3.7). The lock already had 7.3.8; no locked npm package changed.
- `database/.gitignore`: removed `!database.sqlite`, which explicitly un-ignored `database/database.sqlite`. All SQLite files under `database/` are now ignored.

---

# Release build fix: stale package manifest (Dec 2026)

**Failure.** The "Build Production Package" workflow on `main` (run 50877977482) stopped at "Running explicit Laravel package discovery in staging" with `Class "Laravel\Pail\PailServiceProvider" not found`.

**Root cause.** `bootstrap/cache/packages.php` was tracked in Git (upstream whitelisted it with `!packages.php` in `bootstrap/cache/.gitignore`), and the committed copy came from a development install, so it listed Pail, Sail and Collision. The release script exports the commit with `git archive`, runs `composer install --no-dev --no-scripts`, then `php artisan package:discover`. Laravel loads the existing manifest while booting artisan, before discovery can rebuild it, and the dev-only provider class is not installed.

The same commit also tracked `vendor/composer/*` metadata from a development install (`installed.json` `dev: true`, autoload files for PHPUnit, Mockery, DeepCopy and Collision) while the dev packages themselves are git-ignored, so a GitHub `main` archive failed on the first `require` in `vendor/autoload.php`.

**Fix.**
- Stopped tracking `bootstrap/cache/packages.php`; `/bootstrap/cache/*.php` is ignored and `bootstrap/cache/.gitignore` is `*` / `!.gitignore`.
- `scripts/lib/laravel-package-discovery.sh` (used by `scripts/build-release.sh`): deletes every generated manifest in `bootstrap/cache`, runs `package:discover` against the production `vendor/`, and fails if any `packages-dev` package from `composer.lock` appears in the manifest.
- Restored the six `vendor/composer/*` metadata files from `composer install --no-dev --optimize-autoloader` (no package code changed).
- Workflow: runs `tests/Release/package-discovery-regression.sh` before packaging, also runs on pull requests to `main` (publishing stays main/tag-only), checks that the `main` archive has no generated manifests and production-only `vendor/` metadata, and no longer copies `packages.php` back into `main`.
- `tests/Hosting/check_package.py`: release ZIPs must contain a dev-provider-free `packages.php` and no other cache files; Git archives must contain none; `vendor/composer/installed.json` must be a production install with no dev package directories.
- `league/commonmark` 2.10.15 → 2.11.1 (targeted `composer update league/commonmark`): advisory PKSA-pfdn-kcbw-n4m7, published 22 Dec 2026, made `composer audit` fail (CI security-audit step). PayYearth does not render Markdown itself; Laravel's `Str::markdown()` uses this package. No other locked package changed.

---

# Separate hostnames per portal (Dec 2026)

**BREAKING CHANGE: the API can no longer be called from browsers by default.** Earlier releases sent `Access-Control-Allow-Origin: *` on `/api/*`, the framework's default. This release sends no CORS headers, in single-host mode too. Server-to-server integrations are not affected. A browser-based integration must move its API calls to a server, because an API secret in browser code is readable by everyone. Only an individually reviewed integration that exposes no secret may be allowed, by its exact origin in `PAYYEARTH_CORS_ALLOWED_ORIGINS`. `*` and partial wildcards stop the application.

**HSTS.** Setting `TRUSTED_PROXIES` behind an HTTPS proxy activates the existing `Strict-Transport-Security: max-age=31536000; includeSubDomains` header: HTTPS only, for one year, for the domain and every subdomain. Verify all certificates first.

One application can serve the public site, API, merchant dashboard, operations, checkout and documentation on their own hostnames. Runbook: [SUBDOMAIN-DEPLOYMENT.md](SUBDOMAIN-DEPLOYMENT.md).

- **Opt-in.** With the `PAYYEARTH_*_DOMAIN` values empty the route table is identical to the previous release (72 routes; same methods, URIs, names and middleware).
- **New:** `config/domains.php`, `config/cors.php`, `App\Support\Domains`, `EnforcePortalHost` middleware, `php artisan payyearth:domains`, operations overview page, `routes/api_v1.php` (moved from `routes/api.php`, unchanged) and `routes/legacy.php`.
- **Route names** are all kept. The operations portal adds `ops.login`, `ops.logout`, `ops.dashboard`, `ops.password.confirm`, `ops.password.change` and `ops.password.change.show`.
- **Changed in both modes:** CORS as described above; pagination links in production use https behind a TLS-terminating proxy; the Guzzle example in the API reference used a `base_uri` that dropped `/api/v1`.
- **Trusted proxy.** `TrustConfiguredProxies` now also trusts `X-Forwarded-Host`, still only from the addresses in `TRUSTED_PROXIES` (production: `10.10.10.1`, confirmed by AIC). It runs before `EnforcePortalHost`, which requires the value to agree with `Host`. In single-host mode a differing value is discarded, so behaviour is as before.
- **Route cache check.** The cached routes record all seven origins they were built for. If any hostname changes and only the configuration cache is rebuilt, every request gets a 503 until `route:cache` has run.
- **Trusted hosts.** Laravel's `TrustHosts` is enabled with exactly the configured hostnames and without subdomains. It has no effect in single-host mode.
- **Unchanged:** payment verification, provider integrations, webhook signatures, CSRF exceptions, proxy address validation, the database schema and all dependencies.
