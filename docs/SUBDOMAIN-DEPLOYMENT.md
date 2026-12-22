# Subdomain deployment (yrtpay.in)

> **HSTS: one year, all subdomains.** As soon as `TRUSTED_PROXIES` is set, the application sends `Strict-Transport-Security: max-age=31536000; includeSubDomains`. Every browser that sees it refuses plain HTTP, and offers no way past a certificate error, on `yrtpay.in` **and every `*.yrtpay.in` name for one year**. Removing the setting does not undo this for browsers that have already seen it. For that reason `TRUSTED_PROXIES` is set only in **stage 3**, after the certificate of every hostname has been verified. Do not set it earlier unless the HSTS header has been deliberately changed in a separate, reviewed release.

> **Breaking change for browser-based API clients.** From stage 1 on, the API no longer sends `Access-Control-Allow-Origin: *`. JavaScript on other websites can no longer call it. Server-to-server integrations are not affected. See section 3.

One application, one codebase and one database serve seven hostnames. Every hostname reaches the **same** Nginx listener (port 8080) through the AIC Cloud reverse proxy, and Laravel decides what each one may serve.

## 0. Confirmed by AIC, and what still needs checking

**Confirmed by AIC Cloud Support** for VPS `vps-lliq` and all seven hostnames (22 December 2026):

| Topic | Confirmed value |
|---|---|
| Reverse proxy address seen by the VPS | `10.10.10.1`, the only proxy, one hop, no IPv6 hop. It changes only if AIC moves the VPS, with your approval |
| Application port | `8080` for every hostname |
| `Host` | Passed on unchanged: a visit to `merchant.yrtpay.in` arrives with `Host: merchant.yrtpay.in` |
| `X-Forwarded-For`, `X-Real-IP` | Exactly one address, the real visitor. Values sent by the visitor are discarded |
| `X-Forwarded-Proto` | Always `https`. Values sent by the visitor are discarded |
| `X-Forwarded-Host` | The hostname the visitor requested. Values sent by the visitor are discarded |
| `X-Forwarded-Port` | Not sent |
| Direct link | `148.113.10.121:50826` reaches the VPS **without** the proxy; the VPS sees the visitor's own address |

**Not confirmed. Check these yourself; each is marked CHECK below:**

- DNS record type and target for the six new hostnames
- A valid certificate for every hostname, and its renewal
- Which path and `Host` AIC's health check uses, if it has one
- That responses are not cached and `Set-Cookie` is not rewritten
- Which internal port the direct link leads to, and that its traffic really does not arrive from `10.10.10.1`
- Allowed callback domains at each payment provider

## 1. What each hostname serves

| Hostname | Serves | Everything else |
|---|---|---|
| `yrtpay.in` | Landing page, `/storage/*`, existing API clients on `/api/v1/*`, forwarding of old links (section 8) | 404 |
| `www.yrtpay.in` | Nothing. 308 to `https://yrtpay.in`, same path and query | – |
| `api.yrtpay.in` | `/v1/*` (canonical) and `/api/v1/*`. Errors are always JSON | 404 |
| `merchant.yrtpay.in` | Merchant login, dashboard, orders, UPI accounts, API keys, webhooks, settings | 404 |
| `ops.yrtpay.in` | Administrator login, overview, merchants, all orders, manual override, Transaction Debugger | 404 |
| `checkout.yrtpay.in` | `/pay/*`, `/sandbox/pay/*`, provider return `/pay/{order}/return` | 404 |
| `docs.yrtpay.in` | Documentation at `/` | 404 |

`/up` (health check, no data) answers on all of them except `www`, which redirects. Any hostname not in this table gets an empty 404 before routing, sessions or the database are touched.

## 2. Order of work

Do it in three stages, in this order. Each can be reversed, with one exception: the HSTS header sent in stage 3 stays in visitors' browsers (section 7).

1. **Release the code** with all seven `PAYYEARTH_*_DOMAIN` values **and `TRUSTED_PROXIES`** empty. Verify that `yrtpay.in` works as before.
2. **Prepare the network**: AIC domains, DNS, Nginx, certificates for all seven names, and proof that `Host` and the forwarded headers arrive.
3. **Switch on** the hostnames and the trusted proxy together: back up `.env`, set the values, validate, rebuild both caches, run the smoke test.

Between stages 2 and 3 the new hostnames show the same complete site as `yrtpay.in`. Nothing new is exposed, but keep that interval short.

Until stage 3 the application sees every visitor as `10.10.10.1`, as it does today, so all visitors share one set of per-IP limits (checkout status 40/minute, UTR submission 10/minute, sign-in 10/minute). A few customers paying at the same time can use them up. That is a reason not to delay stages 2 and 3, not a reason to set `TRUSTED_PROXIES` early.

## 3. Stage 1: release the code

**Before releasing, find out whether any integration calls the API from a browser.** Previous releases allowed every website to do so (`Access-Control-Allow-Origin: *`, the framework's default); this one allows none. An affected integration fails with a CORS error in the browser console and nothing in the server log.

- The right fix is to move the call to that merchant's server. `X-Api-Secret` in browser code is readable by every visitor and lets them create orders in the merchant's name. If a secret has ever been shipped to a browser, regenerate it.
- Only if an integration has been reviewed individually and exposes no secret, list its exact origin: `PAYYEARTH_CORS_ALLOWED_ORIGINS=https://app.example.com` (comma-separated for several). No path and no trailing slash. `*` and partial wildcards such as `https://*.example.com` are refused at start-up.

Follow [PRODUCTION-DEPLOYMENT.md, section 11](PRODUCTION-DEPLOYMENT.md#11-updating-to-a-new-release). There are no database migrations and no new Composer or npm packages in this change. Take the usual database backup and keep a copy of the current `.env` and of the previous release. Leave the seven hostnames and `TRUSTED_PROXIES` empty.

Then verify the existing site: the homepage, merchant and administrator sign-in, a new payment link and its payment page, an API call from a server, and:

```bash
cd /var/www/payyearth
php artisan payyearth:domains      # Single-host mode … on https://yrtpay.in / Trusted proxies: none
curl -sI https://yrtpay.in/ | grep -i '^strict-transport-security'      # expected: prints nothing
```

If the last command does print a line, something else already sends HSTS (AIC or Nginx, for example). Find out what before stage 2, because the warning above then applies already.

## 4. Stage 2: DNS, AIC, certificates, Nginx

### DNS

Create one record each for `www`, `api`, `merchant`, `ops`, `checkout` and `docs`, pointing at the **same target as `yrtpay.in` today** (the AIC entry point, not the VPS address). Do not create a `*` wildcard record. Use a short TTL (300 s) until the switch is done.

**CHECK with AIC:** whether they want an A record or a CNAME, and the exact target.

```bash
for h in yrtpay.in www.yrtpay.in api.yrtpay.in merchant.yrtpay.in ops.yrtpay.in checkout.yrtpay.in docs.yrtpay.in; do echo "$h $(dig +short $h | tr '\n' ' ')"; done
```

### AIC domain registration

Register all seven individually in the AIC dashboard, as exact domains and not as a wildcard. They all lead to the same VPS and port:

| Domain | VPS | Port | HTTPS |
|---|---|---|---|
| `yrtpay.in` (exists) | `vps-lliq` | 8080 | on |
| `www.yrtpay.in` | `vps-lliq` | 8080 | on |
| `api.yrtpay.in` | `vps-lliq` | 8080 | on |
| `merchant.yrtpay.in` | `vps-lliq` | 8080 | on |
| `ops.yrtpay.in` | `vps-lliq` | 8080 | on |
| `checkout.yrtpay.in` | `vps-lliq` | 8080 | on |
| `docs.yrtpay.in` | `vps-lliq` | 8080 | on |

Port 8080 speaks plain HTTP, as today; AIC handles HTTPS. Do not touch the settings of other applications on the VPS.

**CHECK:**

- HTTP is redirected to HTTPS for each hostname.
- Responses are not cached, and `Set-Cookie` headers arrive unchanged.
- **Health check.** `/up` returns 200 without touching the database, but only for one of the official hostnames. Use path `/up` with `Host: yrtpay.in`. A check that sends the VPS's IP address as `Host` gets 404 once the hostnames are switched on, and AIC could take the site out of service. `www.yrtpay.in/up` answers 308, so do not use it. To imitate a check on the VPS:

  ```bash
  curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: yrtpay.in' http://127.0.0.1:8080/up      # 200
  ```

### Certificates

Each hostname needs a valid certificate at AIC, because AIC terminates TLS. A certificate for `yrtpay.in` alone does not cover subdomains. **CHECK:** whether they are issued and renewed automatically. Usually DNS must resolve first. **Do not go on to stage 3 until all seven pass.** Stage 3 turns on HSTS, and from then on browsers offer no way around a certificate error on any of these names for a year. If anything else is reached over plain `http://` on a `*.yrtpay.in` name (another application on this VPS, for example), give it HTTPS or another domain first.

```bash
for h in yrtpay.in www.yrtpay.in api.yrtpay.in merchant.yrtpay.in ops.yrtpay.in checkout.yrtpay.in docs.yrtpay.in; do
  echo "== $h"; echo | openssl s_client -connect $h:443 -servername $h 2>/dev/null | openssl x509 -noout -ext subjectAltName -enddate
  curl -s -o /dev/null -w 'verify %{ssl_verify_result} (0 = valid), HTTP %{http_code}\n' https://$h/up
done
```

### Nginx

Another application runs on this VPS. Change only PayYearth's file, and back it up **outside** `conf.d`:

```bash
sudo cp /etc/nginx/conf.d/payyearth.conf /root/payyearth.conf.$(date +%F-%H%M)
sudo nginx -T 2>/dev/null | grep -nE 'configuration file|listen|server_name'   # who listens where
```

In the PayYearth `server` block, keep `listen`, `root` and the PHP-FPM socket exactly as they are. Change `server_name`, add the installer rule, and add one `fastcgi_param` line to the existing PHP location:

```nginx
server {
    listen 8080;                                  # unchanged
    server_name yrtpay.in www.yrtpay.in api.yrtpay.in merchant.yrtpay.in
                ops.yrtpay.in checkout.yrtpay.in docs.yrtpay.in;

    root /var/www/payyearth/public;               # unchanged

    # The site is installed. public/install.php is a real file, so Nginx would
    # otherwise run it on every hostname without asking Laravel.
    location = /install.php { return 404; }

    # The existing PHP location. Keep all its other lines.
    location ~ \.php$ {                           # unchanged; yours may be written differently
        # ... existing include, fastcgi_pass and other fastcgi_param lines ...
        fastcgi_param HTTP_X_FORWARDED_FOR $http_x_forwarded_for;        # exists
        fastcgi_param HTTP_X_FORWARDED_PROTO $http_x_forwarded_proto;    # exists
        fastcgi_param HTTP_X_FORWARDED_HOST $http_x_forwarded_host;      # add this line
    }

    # ... every other location block stays as it is ...
}
```

- If the file has a separate `www` server block or a www redirect, remove it so that Laravel sends the 308.
- If PayYearth is the only application on port 8080, also refuse unknown names early with a separate block: `server { listen 8080 default_server; server_name _; return 444; }`. If the other application uses port 8080, or a `default_server` already exists, leave this out. Laravel rejects unknown hostnames in any case.

```bash
sudo nginx -t && sudo systemctl reload nginx      # reload, not restart
```

### Forwarded headers and PHP-FPM

All three forwarded headers are passed to PHP-FPM **explicitly**. The current configuration has the first two; `HTTP_X_FORWARDED_HOST` must be added beside them, in the same PHP location, as shown above. A `fastcgi_param` line in the `server` block would not work: a location that has `fastcgi_param` lines of its own ignores those of the outer level.

After reloading, check that all three are active:

```bash
sudo nginx -T 2>/dev/null | grep -nE 'fastcgi_param +HTTP_X_FORWARDED_(FOR|HOST|PROTO) '      # three lines for PayYearth
```

Each line copies the header of the current request and nothing else. If a direct visitor sends no such header, PHP receives an empty value, which the application treats as absent.

- Do not write fixed values: no `X-Forwarded-Proto https`, no hostname, no address. Direct visitors would get them too.
- Do not set `HTTP_HOST` to a fixed value or to `$http_x_forwarded_host`. The original `Host` header decides which portal is served. `X-Forwarded-Host` may only confirm it: if the trusted proxy sends a different value, the request is refused.
- Do not set `REMOTE_ADDR` to anything but `$remote_addr`, and do not enable `real_ip_header` or `set_real_ip_from` for this site. PHP must see `10.10.10.1` to recognise the proxy.

### Check that Host and the forwarded headers arrive

AIC confirmed the behaviour in section 0. Verify it once for **each** hostname before stage 3, since everything depends on it. While the hostnames are still off, open `https://<hostname>/up?hosttest=1` for all seven and see what Nginx received. If your access log format does not contain `$http_host`, add this temporarily (the `log_format` line above the `server` block, the `access_log` line inside it) and remove it afterwards:

```nginx
log_format payyearth_host '$remote_addr host=$http_host xfh=$http_x_forwarded_host xff=$http_x_forwarded_for proto=$http_x_forwarded_proto "$request" $status';
access_log /var/log/nginx/payyearth-host.log payyearth_host;
```

Expected for `ops.yrtpay.in`: `10.10.10.1 host=ops.yrtpay.in xfh=ops.yrtpay.in xff=<your own address> proto=https`.

Then open the direct link the same way, `http://148.113.10.121:50826/up?hosttest=direct`. The first field must be **your own address, not `10.10.10.1`**. Otherwise direct visitors could forge their address once the proxy is trusted.

If anything differs, stop and contact AIC.

### Payment provider dashboards

Return URLs change from `https://yrtpay.in/pay/…/return` to `https://checkout.yrtpay.in/pay/…/return`. **CHECK** for each merchant's Paytm PG, PhonePe, Razorpay or Cashfree account whether the provider restricts callback or website domains, and add `checkout.yrtpay.in` before the switch. Keep `yrtpay.in` listed for payments already under way.

## 5. Stage 3: switch on

Choose a quiet hour. **Everybody has to sign in again once**, because session cookies are renamed per hostname.

Before you start: all seven certificates verified, headers checked, and the HSTS warning at the top of this guide read.

Back up `.env` outside the web directory, readable by root only:

```bash
sudo install -m 600 /var/www/payyearth/.env /root/payyearth.env.$(date +%F-%H%M)
```

Set these values in `/var/www/payyearth/.env` and change nothing else:

```dotenv
PAYYEARTH_MAIN_DOMAIN=yrtpay.in
PAYYEARTH_WWW_DOMAIN=www.yrtpay.in
PAYYEARTH_API_DOMAIN=api.yrtpay.in
PAYYEARTH_MERCHANT_DOMAIN=merchant.yrtpay.in
PAYYEARTH_OPS_DOMAIN=ops.yrtpay.in
PAYYEARTH_CHECKOUT_DOMAIN=checkout.yrtpay.in
PAYYEARTH_DOCS_DOMAIN=docs.yrtpay.in
TRUSTED_PROXIES=10.10.10.1
# Empty, or the exact origins approved in section 3
PAYYEARTH_CORS_ALLOWED_ORIGINS=
```

`TRUSTED_PROXIES` is exactly this address: not `*`, not `10.10.10.0/24`, no private ranges. The seven names are the complete allowlist. No other name, and no other subdomain of `yrtpay.in`, is accepted.

These must already be true: `APP_URL=https://yrtpay.in`, `ASSET_URL` empty, `SESSION_SECURE_COOKIE=true`, `SESSION_PATH=/`, and `SESSION_DOMAIN=null`. Never set `SESSION_DOMAIN=.yrtpay.in`: the application refuses to start, because one shared cookie would join merchant, operations and checkout sessions.

Validate the complete configuration **before** rebuilding the caches. This reads the new `.env` but ignores the live caches:

```bash
cd /var/www/payyearth
APP_CONFIG_CACHE=/tmp/none-config.php APP_ROUTES_CACHE=/tmp/none-routes.php php artisan payyearth:domains
```

It prints the seven hostnames and the trusted proxy, or the exact reason why the setup is unsafe. If it reports an error, fix `.env` and repeat; the live site is still on its old cached configuration.

Then switch. The order matters:

```bash
php artisan route:clear
php artisan config:cache
php artisan route:cache
php artisan payyearth:domains            # must end with "Configuration and routes agree."
php artisan queue:restart
sudo systemctl reload php8.3-fpm         # drops old copies held by OPcache
```

Run `artisan` as the same user as usual, so file ownership in `bootstrap/cache` does not change. A PHP-FPM reload is graceful, but it covers every pool of that PHP version, including the other application's if it shares it. If that is a concern, skip it: with PHP's default OPcache settings the change is picked up within about two seconds.

**Always rebuild both caches together**, after every change to a `PAYYEARTH_*` value, `APP_URL` or `TRUSTED_PROXIES`. Routes contain the hostnames. The route cache records all seven hostnames it was built for. If only `config:cache` is run after any of them has changed, the application answers 503 on every hostname and logs the reason, rather than serve pages without host separation.

## 6. Smoke test

Read-only. Run from any computer:

```bash
D=yrtpay.in
t() { r=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "https://$1"); r=${r% }; [ "$r" = "$2" ] && echo "ok    $1" || echo "FAIL  $1: got '$r', expected '$2'"; }
t "$D/" "200"
t "$D/docs" "302 https://docs.$D/"
t "$D/login" "302 https://merchant.$D/login"
t "$D/pay/TEST1?a=1" "302 https://checkout.$D/pay/TEST1?a=1"
t "$D/admin/merchants" "404"
t "$D/api/v1/accounts" "401"
t "www.$D/docs?a=1" "308 https://$D/docs?a=1"
t "api.$D/v1/accounts" "401"
t "api.$D/api/v1/accounts" "401"
t "api.$D/login" "404"
t "merchant.$D/" "302 https://merchant.$D/dashboard"
t "merchant.$D/dashboard" "302 https://merchant.$D/login"
t "merchant.$D/login" "200"
t "merchant.$D/admin/merchants" "404"
t "ops.$D/" "302 https://ops.$D/login"
t "ops.$D/login" "200"
t "ops.$D/orders" "404"
t "checkout.$D/pay/TEST1" "404"
t "checkout.$D/login" "404"
t "docs.$D/" "200"
t "merchant.$D/install.php" "404"
```

On the VPS, check that unlisted names get nothing (404 from Laravel, or 000 from the 444 block), and that forged headers do not help:

```bash
for h in unknown.example admin.yrtpay.in 148.113.10.121; do
  curl -s -o /dev/null -w "%{http_code} $h\n" -H "Host: $h" -H 'X-Forwarded-Host: ops.yrtpay.in' http://127.0.0.1:8080/login
done
# Host decides, not X-Forwarded-Host: must print https://merchant.yrtpay.in/login
curl -s -o /dev/null -w '%{redirect_url}\n' -H 'Host: merchant.yrtpay.in' -H 'X-Forwarded-Host: ops.yrtpay.in' http://127.0.0.1:8080/dashboard
```

Then check both sides of the trust boundary from your own computer. The HSTS header shows whether the application trusted the forwarded headers:

```bash
# Through AIC: must print the strict-transport-security line
curl -sI https://yrtpay.in/ | grep -i '^strict-transport-security'
# Around AIC with forged headers: must print nothing
curl -sI -H 'Host: yrtpay.in' -H 'X-Forwarded-Proto: https' -H 'X-Forwarded-For: 10.10.10.1' http://148.113.10.121:50826/ | grep -i '^strict-transport-security'
```

If the first prints nothing, the proxy address is not what PHP sees: look at the first field in the Nginx access log. **If the second prints the line, set `TRUSTED_PROXIES=` again, rebuild both caches and contact AIC**: direct visitors are then arriving as `10.10.10.1` and could forge their address.

Then by hand:

- [ ] Merchant login works. The same browser is **not** signed in on `ops.yrtpay.in`.
- [ ] A merchant's email and password are refused on `ops.yrtpay.in`; an administrator's are accepted.
- [ ] A new payment link starts with `https://checkout.yrtpay.in/pay/`. The page has its styles, shows the QR code, and the browser console has no Content-Security-Policy errors.
- [ ] One low-value **real** payment per provider in use: start, pay, return to the result page, status *Paid*, webhook delivered.
- [ ] `storage/logs/laravel-*.log` shows no new errors.

## 7. Rollback

**Fast (configuration only).** Empty the seven `PAYYEARTH_*_DOMAIN` values in `.env` (or restore the backup), then:

```bash
php artisan route:clear && php artisan config:cache && php artisan route:cache
php artisan payyearth:domains            # Single-host mode
php artisan queue:restart
sudo systemctl reload php8.3-fpm
```

Everything runs on `yrtpay.in` again; people sign in once more. **Leave DNS, AIC and Nginx in place**, for at least a day: payment links and provider callbacks issued in the meantime point at `checkout.yrtpay.in`, and they keep working because single-host mode answers on every hostname that reaches it. The forwarding redirects are temporary (302/307), so browsers do not remember them. Only the `www` redirect is permanent, and it is correct in both modes.

**Full (previous release).** First do the fast rollback, then deploy the previous release as usual. The database schema is unchanged, so no database restore is needed. The older release ignores the extra `.env` keys.

**TRUSTED_PROXIES and HSTS.** Rolling back does **not** undo HSTS: browsers that visited during stage 3 insist on HTTPS for all `*.yrtpay.in` names for up to a year, whatever `.env` says. So keep all seven certificates valid even after a rollback. `TRUSTED_PROXIES=10.10.10.1` may stay; it is right for single-host mode and the previous release too. Empty it only if the address turns out to be wrong. If AIC ever moves the VPS and the address changes, the site keeps working, but visitors share limits again until you enter the new one.

**Nginx.** `sudo cp /root/payyearth.conf.<date> /etc/nginx/conf.d/payyearth.conf && sudo nginx -t && sudo systemctl reload nginx`. Do this only once no payment link on `checkout.yrtpay.in` is still in use, and remember that visitors with the HSTS record cannot use the other names over plain HTTP.

## 8. Old links

| Old URL on `yrtpay.in` | Now |
|---|---|
| `/api/v1/*` | Still answered directly: same keys, limits and responses. `payment_url` in responses uses the checkout host |
| `/docs` | 302 to `docs.yrtpay.in` |
| `/pay/{order}`, `/sandbox/pay/{order}` (GET) | 302 to `checkout.yrtpay.in` |
| `/pay/{order}/return` (GET and POST) | 307 to `checkout.yrtpay.in`. Method and body are kept, so providers that stored the old address still work |
| `/pay/{order}/status` | Tells payment pages already open in a browser to move to the new address |
| `/login`, `/register`, `/dashboard`, `/orders*`, `/accounts*`, `/settings*` (GET) | 302 to `merchant.yrtpay.in` |
| `/admin/*` | **404, no redirect.** Administrators must bookmark `https://ops.yrtpay.in`. The public site never reveals that address |
| Form submissions (POST) from pages open during the switch | Refused (404 or 405). Reload the page and submit again |

## 9. Security model

- **Allowlist.** `App\Http\Middleware\EnforcePortalHost` compares the `Host` header with the exact names in `.env`. No wildcards. Laravel's own `TrustHosts` runs with the same list and with subdomains switched off, as a second layer should the first ever be removed. Both do nothing while the hostnames are empty.
- **Proxy.** `App\Http\Middleware\TrustConfiguredProxies` accepts `X-Forwarded-For`, `X-Forwarded-Host` and `X-Forwarded-Proto` only on connections from `TRUSTED_PROXIES`. From any other address they are ignored.
- **Host and X-Forwarded-Host must agree.** `Host` decides. If the trusted proxy ever sends a different `X-Forwarded-Host`, the request gets a 404 and a warning is logged, because Laravel's router would otherwise prefer the forwarded name.
- **Routes.** Every route is bound to one hostname, except `/up`. A page does not exist on another host, whoever is signed in.
- **Sessions.** Cookies have no `Domain` attribute, so browsers never send them to a sibling hostname. Each portal has its own cookie name (`__Host-…-merchant`, `__Host-…-ops`, …), and Laravel ties the encrypted value to that name, so a session cookie copied by hand is rejected too. `SameSite`, CSRF protection and session encryption are unchanged.
- **Operations.** Only administrators can sign in; a merchant with a correct password sees the same message as for a wrong one. All pages also require the existing `auth`, `active` and `admin` checks, and a password confirmed in the last 15 minutes. Hiding the hostname is not relied upon.
- **Administrators on the merchant host** are ordinary merchants: no admin pages, and no access to other merchants' orders.
- **"Keep me logged in"** cookies are also host-only, but they carry a user's identity rather than a portal's. Someone who steals an administrator's cookie from the merchant host could present it to ops and would still need the password to open any admin page. Administrators should not tick the box.
- **CORS.** No browser origin may call the API by default. A reviewed integration can be allowed by its exact origin (section 3). `*` and partial wildcards are refused at start-up. CORS is not protection for a secret: API secrets must never be in browser code, whatever this setting says.
- **URLs** in pages and redirects come from configuration, never from the request.

## 10. Close the direct port (recommended, later)

`148.113.10.121:50826` lets anyone reach the application without AIC, over plain HTTP. This does not bypass any security check: forwarded headers from there are ignored, unknown hostnames are refused, sign-in and roles apply, and session cookies are only sent over HTTPS. It does bypass whatever protection AIC adds in front, so port 8080 should eventually accept only `10.10.10.1`.

Do this as a separate change, not during the switch. **CHECK first** with AIC that the direct link leads to port 8080 and that nothing else, such as monitoring, uses it.

**Option A, Nginx only.** Affects nothing but PayYearth. Inside its `server` block:

```nginx
allow 10.10.10.1;
allow 127.0.0.1;      # checks from the VPS itself
deny  all;
```

**Option B, firewall.** Applies to everything on port 8080, so not if the other application listens there too.

```bash
sudo ufw status numbered          # look before changing anything
sudo ss -tlnp                     # which ports are really in use, SSH included
sudo ufw allow from 10.10.10.1 to any port 8080 proto tcp
sudo ufw deny 8080/tcp            # must come after the allow rule; delete any older "8080 ALLOW Anywhere"
```

If `ufw` is **inactive, do not enable it** just for this: it would block everything not explicitly allowed, including SSH (`20026`) and the application on port `3000`. Public port numbers may be translated on the way in, so the port SSH uses *inside* the VPS can differ from `20026`; `ss` shows it. Keep a second SSH session open, or AIC's console ready.

Afterwards `https://yrtpay.in/up` must return 200, and `curl -m 5 http://148.113.10.121:50826/up` must fail or return 403. To undo: remove the three Nginx lines and reload, or delete the two `ufw` rules.
