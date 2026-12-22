<p align="center">
  <img src="public/brand/payyearth-logo.svg" width="260" alt="PayYearth"/>
</p>

<h3 align="center">Self-hosted UPI payment infrastructure for Indian merchants</h3>

<p align="center">
  Dynamic UPI QR checkout · automated payment verification · signed webhooks · multi-merchant dashboard · developer API
</p>

<p align="center">
  <img src="https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square&logo=laravel&logoColor=white" alt="Laravel 12"/>
  <img src="https://img.shields.io/badge/PHP-8.2+-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.2+"/>
  <img src="https://img.shields.io/badge/MySQL-8-4479A1?style=flat-square&logo=mysql&logoColor=white" alt="MySQL 8"/>
  <img src="https://img.shields.io/badge/License-MIT-16A34A?style=flat-square" alt="MIT"/>
</p>

<p align="center"><img src="screenshots/1-home.png" width="100%" alt="PayYearth homepage"/></p>

---

## Overview

PayYearth lets a business collect UPI payments straight into the UPI or payment-gateway accounts it already owns. Each order gets a hosted checkout with a dynamic UPI QR (or a hand-off to an official payment-gateway checkout), PayYearth checks the payment with the connected provider, and the merchant's backend receives a signed webhook.

**PayYearth is software, not a bank or payment aggregator.** It never holds, pools or settles funds.

### Features

- **Multi-merchant** — isolated merchant workspaces, admin-provisioned onboarding (**Admin → Merchants → Add merchant**), optional public sign-up.
- **Checkout** — dynamic UPI QR per order, UPI app deep links on mobile, countdown, payment links, allowed redirect domains.
- **Verification** — Paytm PG and PhonePe PG (official APIs), Paytm for Business (unofficial, opt-in), manual UTR review; background scheduler checks and a late-payment recovery window.
- **Verification assurance** — every paid order states *how* it was confirmed (`provider_official`, `provider_unofficial`, `manual_review`, `admin_override`, `sandbox`). See [docs/PAYMENT-PROVIDERS.md](docs/PAYMENT-PROVIDERS.md).
- **UPI account rotation** — multiple accounts per merchant, default account, daily limits.
- **Live and Sandbox** — separate API keys, webhook URLs, signing secrets and data; Sandbox simulator for paid/failed/pending/timeout events.
- **Webhooks** — durable outbox, HMAC-SHA256 signatures over `timestamp.body`, event IDs and sequence numbers, retries.
- **Admin** — all merchants and orders, audited payment overrides, transaction debugger.
- **Security** — encrypted provider credentials and webhook secrets, per-key / per-IP / failed-auth rate limits, CSP with nonces, SSRF-safe webhook delivery, encrypted sessions, password re-confirmation for admin actions.

## Screenshots

| Merchant dashboard | API & Webhooks |
|---|---|
| <img src="screenshots/2-dashboard.png" alt="Dashboard"/> | <img src="screenshots/3-api-webhooks.png" alt="API and webhooks"/> |
| **API documentation** | **Customer checkout** |
| <img src="screenshots/4-api-docs.png" alt="API docs"/> | <img src="screenshots/5-checkout.png" alt="Checkout"/> |
| **Add merchant (admin)** | |
| <img src="screenshots/6-add-merchant.png" alt="Add merchant"/> | |

## Quick start (local development)

Requirements: PHP 8.2+ with `pdo_mysql`, `pdo_sqlite`, `mbstring`, `xml`, `curl`, `bcmath`, `fileinfo`; Composer; Node.js 20+; MySQL 8 (SQLite works for local development only).

```bash
git clone <your-payyearth-repository> PayYearth && cd PayYearth
composer install
cp .env.example .env && php artisan key:generate
# For local dev you may set: APP_ENV=local APP_DEBUG=true APP_URL=http://127.0.0.1:8000
#   DB_CONNECTION=sqlite DB_DATABASE=/absolute/path/database/database.sqlite SESSION_SECURE_COOKIE=false
php artisan migrate
php artisan app:create-admin you@example.com --name="Your Name"
touch storage/installed
npm ci && npm run build
composer run dev            # server + queue worker + logs + scheduler
```

Open `http://127.0.0.1:8000`, sign in, generate Sandbox keys under **API & Webhooks**, and create a Sandbox order.

## Production deployment

| Guide | Use it for |
|---|---|
| [docs/PRODUCTION-DEPLOYMENT.md](docs/PRODUCTION-DEPLOYMENT.md) | Ubuntu VPS from the command line: Nginx + HTTPS, PHP-FPM, MySQL, Supervisor queue worker, cron scheduler, caching, updates, backups, go-live checklist |
| [docs/SUBDOMAIN-DEPLOYMENT.md](docs/SUBDOMAIN-DEPLOYMENT.md) | Separate hostnames for the API, merchant dashboard, operations, checkout and docs: DNS, proxy, certificates, Nginx, switch-over, smoke test, rollback |
| [docs/VPS.md](docs/VPS.md) / [docs/INSTALLATION.md](docs/INSTALLATION.md) | VPS with the browser installer (`/install`) |
| [docs/CPANEL.md](docs/CPANEL.md) | Shared hosting with cPanel |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | Subdomain and subdirectory deployments, panel-specific notes |
| [docs/WEBHOOK-OUTBOX.md](docs/WEBHOOK-OUTBOX.md) | Webhook outbox internals and operations |
| [docs/PAYMENT-PROVIDERS.md](docs/PAYMENT-PROVIDERS.md) | Provider capabilities, credentials and the Paytm for Business limitations |

A prebuilt hosting package (with `vendor/` and `public/build/`) can be produced with `scripts/build-release.sh` or the *Build Production Package* GitHub Actions workflow.

### Environment

`.env.example` contains production-safe defaults and no secrets. Key settings:

| Variable | Purpose |
|---|---|
| `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…` | Required for production |
| `DB_*` | MySQL connection (dedicated user, not root) |
| `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` | Encrypted, HTTPS-only sessions |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `CACHE_LIMITER` | Shared `database` or `redis` stores |
| `GATEWAY_VERIFICATION_NODE_ID` | Unique per server/container |
| `TRUSTED_PROXIES` | Exact load balancer / CDN addresses (never `*`). Behind HTTPS this enables one-year HSTS including all subdomains |
| `PAYYEARTH_CORS_ALLOWED_ORIGINS` | Exact browser origins allowed to call the API. Empty by default: browsers cannot call it (changed from earlier releases, which allowed all) |
| `ALLOW_REGISTRATION` | Public merchant sign-up (default `false`) |
| `GATEWAY_ENABLE_PAYTM_BUSINESS` | Unofficial Paytm for Business checks (default `false`) |
| `SUPPORT_EMAIL` | Optional onboarding address shown on the homepage |

## Payment providers

| Provider | Checkout | Verification | Status |
|---|---|---|---|
| Paytm PG | Hosted | Official API, signed checksums | Official |
| PhonePe PG | Hosted | Official API, OAuth | Official |
| Paytm for Business | UPI QR | Polls an undocumented endpoint; unsigned; **not bank-verified** | Unofficial / experimental — disabled by default |
| Any UPI ID | UPI QR | Customer UTR + merchant review | Manual |

The official PG integrations require your own merchant credentials from Paytm / PhonePe and must be certified in each provider's sandbox before going live. Details and limitations: [docs/PAYMENT-PROVIDERS.md](docs/PAYMENT-PROVIDERS.md).

## API

```http
X-Api-Key: key_xxx
X-Api-Secret: sec_xxx
```

| Method | Endpoint | Description |
|---|---|---|
| POST | `/api/v1/orders` | Create a payment order |
| GET | `/api/v1/orders/{order_id}` | Retrieve an order |
| GET | `/api/v1/accounts` | List UPI accounts |

```bash
curl -X POST https://pay.example.com/api/v1/orders \
  -H "X-Api-Key: key_xxx" -H "X-Api-Secret: sec_xxx" \
  -H "Content-Type: application/json" \
  -d '{"amount": 199, "client_order_id": "INV1001", "redirect_url": "https://shop.example.com/done"}'
```

Full reference, including webhook verification examples, is served at `/docs`. With separate hostnames the API base URL is `https://api.<your-domain>/v1` and the reference is at `https://docs.<your-domain>`; `/api/v1` on the main domain keeps working.

### Webhooks

Events: `order.paid`, `order.expired`, `order.under_review`, and Sandbox `order.failed`, `order.pending`, `order.timeout`. Each request carries `X-Signature: t=<unix>,v1=<hex>` (HMAC-SHA256 of `t + "." + raw body` with the Live or Sandbox signing secret), `X-Event` and `X-Event-Id`. Reject timestamps older than five minutes, deduplicate on `event_id`, and use `event_sequence` to ignore stale updates. Delivery is at-least-once.

## Testing

```bash
composer run test       # PHPUnit feature suite (SQLite in memory)
```

The suite blocks all outbound HTTP; provider responses are mocked.

## Project structure

```text
app/
  Http/Controllers/        web, admin and API controllers
  Http/Middleware/         API key auth + rate limits, security headers, installer guards
  Models/                  User (merchant/admin), Order, PaymentAccount, webhook + audit models
  Services/                OrderService, webhook outbox, verification leasing
  Services/Verifiers/      PaytmPg, PhonePePg, PaytmBusiness, Manual
  Support/                 installer, SafeUrl (SSRF), webhook signatures
config/gateway.php         payment, verification, webhook and rate-limit settings
database/migrations/       schema
docs/                      deployment and provider documentation
public/brand/              PayYearth logo and icons
resources/views/           Blade views (welcome.blade.php is the marketing homepage)
routes/                    web, api and console (scheduler) routes
scripts/build-release.sh   production package builder
tests/Feature/             automated tests
```

## Security

Report vulnerabilities privately — see [SECURITY.md](SECURITY.md). Never commit `.env`, provider credentials or API secrets.

## License

MIT. PayYearth is derived from the open-source *UPI Gateway* project by Mayank Singh (MIT); see [LICENSE](LICENSE).
