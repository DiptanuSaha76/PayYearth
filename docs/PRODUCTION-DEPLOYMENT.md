# PayYearth — Production Deployment on an Ubuntu VPS

This guide deploys PayYearth from source on a single Ubuntu 22.04/24.04 VPS with Nginx, PHP-FPM, MySQL, a queue worker and the Laravel scheduler. It uses the command line end to end, so you do **not** need the browser installer. (If you prefer the browser wizard, see [VPS.md](VPS.md) and [INSTALLATION.md](INSTALLATION.md).)

To give the API, merchant dashboard, operations, checkout and documentation their own hostnames, first deploy with this guide, then follow [SUBDOMAIN-DEPLOYMENT.md](SUBDOMAIN-DEPLOYMENT.md).

Replace `pay.example.com`, `/var/www/payyearth` and the database credentials with your own values throughout.

---

## 0. Dependencies and PHP compatibility

PayYearth supports **PHP 8.2 and newer** (tested on PHP 8.3.6 with MySQL 8.0.46, the reference production stack). `composer.json` pins Composer's platform to PHP 8.2.0:

```json
"config": { "platform": { "php": "8.2.0" } }
```

Because of this, `composer update` resolves dependencies for PHP 8.2 even when you run it on PHP 8.4 or 8.5, so it cannot select packages (such as Symfony 8.x) that would fail on an 8.2/8.3 server. Never run `composer update --ignore-platform-reqs` for this project.

To update dependencies later, on any machine with PHP 8.2+, Composer and internet access:

```bash
composer update --with-all-dependencies
composer audit                                     # must report no advisories
php artisan test
composer install --no-dev --optimize-autoloader    # refresh the committed production vendor/
git add composer.lock vendor
```

`vendor/` is committed for shared-hosting deployments, so commit the refreshed production `vendor/` together with `composer.lock`. Always run `composer install --no-dev` immediately before committing: committing `vendor/` after a plain `composer install` records development packages in `vendor/composer/` (their code is git-ignored), and the GitHub `main` archive then fails to boot. The build workflow rejects such commits.

Generated Laravel caches in `bootstrap/cache/*.php` (`packages.php`, `services.php`, `config.php`, `events.php`, `routes-v7.php`) are git-ignored and must never be committed. Laravel rebuilds `packages.php` from `vendor/composer/installed.json` on first boot; the release build (`scripts/build-release.sh`) deletes any stale copies and runs `php artisan package:discover` against the production-only `vendor/`. Front-end dependencies are separate: run `npm audit` and `npm run build`, and commit `package-lock.json` and `public/build/`.

## 1. Server packages

```bash
sudo apt update
sudo apt install -y nginx mysql-server unzip git supervisor \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl
# Composer
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
# Node.js 20+ is only needed if you build front-end assets on the server
```

Required PHP extensions: PDO, pdo_mysql, OpenSSL, mbstring, tokenizer, JSON, cURL, fileinfo, XML and **BCMath** (used for currency arithmetic).

## 2. Database

```sql
CREATE DATABASE payyearth CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'payyearth'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL PRIVILEGES ON payyearth.* TO 'payyearth'@'localhost';
FLUSH PRIVILEGES;
```

MySQL 8.x or MariaDB 10.6+/11.x is required in production. SQLite is used only by the automated tests.

## 3. Application code and dependencies

```bash
sudo mkdir -p /var/www/payyearth && sudo chown $USER:www-data /var/www/payyearth
git clone <your-payyearth-repository> /var/www/payyearth
cd /var/www/payyearth

composer install --no-dev --prefer-dist --optimize-autoloader
npm ci && npm run build          # produces public/build (skip if you deploy a prebuilt package)
```

`public/build/manifest.json` must exist before the site is served.

## 4. Environment configuration

```bash
cp .env.example .env
php artisan key:generate
chmod 600 .env
```

Edit `.env` and set at least:

| Variable | Production value |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | `https://pay.example.com` (no trailing slash, no `/public`) |
| `DB_*` | the dedicated database user created above |
| `SESSION_DRIVER` / `SESSION_ENCRYPT` / `SESSION_SECURE_COOKIE` | `database` / `true` / `true` |
| `QUEUE_CONNECTION` | `database` (or `redis`) |
| `CACHE_STORE` / `CACHE_LIMITER` | `database` (or `redis`) — must be shared by all workers |
| `GATEWAY_VERIFICATION_NODE_ID` | a unique, stable name for this host, e.g. `pay-prod-1` |
| `TRUSTED_PROXIES` | Exact addresses of the proxies that connect to this server; empty if there are none. Never `*`. **On AIC Cloud (yrtpay.in): `10.10.10.1`, but only in stage 3 of [SUBDOMAIN-DEPLOYMENT.md](SUBDOMAIN-DEPLOYMENT.md#5-stage-3-switch-on)**. Behind an HTTPS proxy this setting turns on HSTS for one year for the domain and all its subdomains, so every certificate must be verified first |
| `PAYYEARTH_*_DOMAIN` | leave all empty, or set all seven ([SUBDOMAIN-DEPLOYMENT.md](SUBDOMAIN-DEPLOYMENT.md)) |
| `PAYYEARTH_CORS_ALLOWED_ORIGINS` | empty: no website may call the API from a browser (**breaking change**; earlier releases allowed all). Exact, individually reviewed origins only; `*` is refused. API secrets never belong in browser code |
| `SESSION_DOMAIN` | `null`. Never the parent domain |
| `ALLOW_REGISTRATION` | `false` unless you intentionally want public sign-up |
| `GATEWAY_ENABLE_PAYTM_BUSINESS` | `false` unless you accept the risks in [PAYMENT-PROVIDERS.md](PAYMENT-PROVIDERS.md) |
| `SUPPORT_EMAIL` | optional public onboarding address shown on the homepage |
| `LOG_LEVEL` / `LOG_STACK` | `error` (or `warning`) / `daily` |

Never commit `.env`. It contains `APP_KEY`, which encrypts provider credentials and webhook signing secrets stored in the database — losing it makes those unreadable, so back it up securely.

## 5. Migrations and first administrator

```bash
php artisan migrate --force
php artisan app:create-admin admin@example.com --name="Your Name"   # prompts for a password
touch storage/installed                                           # locks the browser installer
```

PayYearth does not seed demo merchants or sample transactions. Add merchants from **Admin → Merchants → Add merchant** (or enable `ALLOW_REGISTRATION`).

## 6. Storage and permissions

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod 775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
```

Public files are served from `storage/app/public` through the application's `/storage/{path}` route; no `storage:link` symlink is required. Private files (`storage/app/private`, logs, sessions) must never be web-accessible — that is guaranteed by serving only `public/`.

## 7. Cache configuration for performance

Run after every deployment or `.env` change:

```bash
php artisan route:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan payyearth:domains    # confirms that configuration and routes agree
```

Production reads only the cached configuration: a change in `.env`, including `TRUSTED_PROXIES`, has no effect until `config:cache` has run and PHP-FPM has picked it up (`sudo systemctl reload php8.3-fpm`). Routes contain the portal hostnames, so always rebuild the configuration and route caches together. If they disagree the application answers 503 instead of serving pages on the wrong host.

## 8. Nginx with HTTPS

```nginx
# /etc/nginx/sites-available/payyearth
server {
    listen 80;
    listen [::]:80;
    server_name pay.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name pay.example.com;

    root /var/www/payyearth/public;     # ONLY the public directory
    index index.php;
    charset utf-8;
    client_max_body_size 2m;

    ssl_certificate     /etc/letsencrypt/live/pay.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/pay.example.com/privkey.pem;

    # The application also sends CSP, X-Frame-Options, nosniff and HSTS headers.

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~* ^/build/.*\.(?:css|js|woff2?)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        try_files $uri =404;
    }

    location ~ ^/(index|install)\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ \.php$ { return 404; }       # no other PHP execution
    location ~ /\.(?!well-known).* { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/payyearth /etc/nginx/sites-enabled/
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d pay.example.com
sudo nginx -t && sudo systemctl reload nginx
```

**Behind AIC Cloud** TLS ends at AIC, and PayYearth's server block is a single plain-HTTP listener on port 8080 without the certificate lines or Certbot. Keep the locations above and add these lines to the PHP location:

```nginx
        fastcgi_param HTTP_X_FORWARDED_FOR $http_x_forwarded_for;
        fastcgi_param HTTP_X_FORWARDED_PROTO $http_x_forwarded_proto;
        fastcgi_param HTTP_X_FORWARDED_HOST $http_x_forwarded_host;
```

Never replace them with fixed values, and never override `REMOTE_ADDR` or `HTTP_HOST`. Details: [SUBDOMAIN-DEPLOYMENT.md](SUBDOMAIN-DEPLOYMENT.md#forwarded-headers-and-php-fpm).

For subdirectory installs (`https://example.com/payments`) follow [DEPLOYMENT.md](DEPLOYMENT.md).

## 9. Queue worker (Supervisor)

Webhook deliveries run on the queue. Keep at least one worker running:

```ini
; /etc/supervisor/conf.d/payyearth-worker.conf
[program:payyearth-worker]
command=/usr/bin/php /var/www/payyearth/artisan queue:work --sleep=3 --tries=3 --max-time=3600 --timeout=60
directory=/var/www/payyearth
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=70
redirect_stderr=true
stdout_logfile=/var/www/payyearth/storage/logs/worker.log
```

```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

## 10. Scheduler (cron)

The scheduler dispatches the webhook outbox and verifies pending/late orders every minute:

```cron
# sudo crontab -u www-data -e
* * * * * cd /var/www/payyearth && php artisan schedule:run >> /dev/null 2>&1
```

Scheduled commands: `webhooks:dispatch` and `orders:check-pending` (every minute), `webhooks:offload-payloads` and `webhooks:prune-logs` (daily).

## 11. Updating to a new release

```bash
cd /var/www/payyearth
php artisan down --retry=60
mysqldump --single-transaction payyearth > ~/backups/payyearth-$(date +%F-%H%M).sql
git pull
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan route:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
php artisan up
```

## 12. Backups and monitoring

- Back up the MySQL database daily and keep the `.env` file (especially `APP_KEY`) in a separate secure location. Test restores periodically.
- Watch `storage/logs/laravel-*.log` and `storage/logs/worker.log`; alert on errors.
- Monitor that the cron entry runs (stale pending orders or a growing `webhook_outbox` backlog indicate it does not).
- Keep Ubuntu, PHP and Composer dependencies patched (`composer audit`).

## 13. Go-live checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, HTTPS-only `APP_URL`
- [ ] Nginx serves only `public/`; `https://pay.example.com/.env` and `/storage/logs/laravel.log` return 404
- [ ] Behind a proxy: certificates of the domain and all its subdomains verified, then `TRUSTED_PROXIES` set to its exact address; the HTTPS site sends `Strict-Transport-Security`
- [ ] Queue worker running; cron installed and executing
- [ ] Strong administrator password; installer locked (`storage/installed` exists)
- [ ] Provider credentials tested in **sandbox**, then real low-value live payments tested end to end with each UPI app you support
- [ ] Merchants' webhook endpoints verify `X-Signature` and deduplicate by `event_id`
- [ ] Database backups scheduled and a restore tested
- [ ] Paytm for Business left disabled, or its limitations accepted and communicated to merchants
