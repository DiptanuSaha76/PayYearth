# PayYearth — Production Deployment on an Ubuntu VPS

This guide deploys PayYearth from source on a single Ubuntu 22.04/24.04 VPS with Nginx, PHP-FPM, MySQL, a queue worker and the Laravel scheduler. It uses the command line end to end, so you do **not** need the browser installer. (If you prefer the browser wizard, see [VPS.md](VPS.md) and [INSTALLATION.md](INSTALLATION.md).)

Replace `pay.example.com`, `/var/www/payyearth` and the database credentials with your own values throughout.

---

## 0. Before the first production release: update dependencies

The locked Composer dependencies (inherited from upstream) have published security advisories. The CI `composer audit` step fails until they are updated, and they should be updated before handling live payments. Checked against Packagist's advisory database on 18 Dec 2026:

| Package | Locked | Advisories | Fixed in (at least) |
|---|---|---|---|
| laravel/framework | 12.69.2 | 29 (2 high) | 12.77.0 |
| symfony/http-foundation | 7.4.23 | 8 (3 high) | 7.4.27 |
| symfony/http-kernel | 7.4.23 | 7 (2 high) | 7.4.27 |
| symfony/mime | 7.4.22 | 5 (3 high) | 7.4.27 |
| symfony/mailer | 7.4.22 | 4 | 7.4.27 |
| symfony/routing | 7.4.23 | 5 | 7.4.27 |
| symfony/error-handler | 7.4.22 | 1 | 7.4.27 |
| guzzlehttp/guzzle | 7.15.5 | 6 (1 high) | 7.19.1 |
| guzzlehttp/psr7 | 2.13.1 | 1 | 2.13.4 |
| league/commonmark | 2.10.3 | 3 | 2.10.9 |
| nesbot/carbon | 3.14.0 | 2 | 3.15.2 |
| vlucas/phpdotenv | 5.7.0 | 2 | 5.8.1 |
| laravel/pint (dev only) | 1.30.4 | 1 | 1.30.7 |

On a machine with PHP 8.2+, Composer and internet access, from the project root:

```bash
composer update laravel/framework "symfony/*" "guzzlehttp/*" league/commonmark nesbot/carbon vlucas/phpdotenv laravel/pint --with-all-dependencies
composer audit                       # must report no advisories
php artisan test                     # full suite (SQLite)
composer install --no-dev --optimize-autoloader   # refresh the committed production vendor/
git add composer.lock vendor bootstrap/cache/packages.php
```

`vendor/` is committed for shared-hosting deployments, so commit the refreshed production `vendor/` together with `composer.lock`.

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
| `TRUSTED_PROXIES` | IPs/CIDRs of your load balancer or CDN, if any. Never `*` |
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
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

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
php artisan config:cache && php artisan route:cache && php artisan view:cache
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
- [ ] Queue worker running; cron installed and executing
- [ ] Strong administrator password; installer locked (`storage/installed` exists)
- [ ] Provider credentials tested in **sandbox**, then real low-value live payments tested end to end with each UPI app you support
- [ ] Merchants' webhook endpoints verify `X-Signature` and deduplicate by `event_id`
- [ ] Database backups scheduled and a restore tested
- [ ] Paytm for Business left disabled, or its limitations accepted and communicated to merchants
