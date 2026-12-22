<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use RuntimeException;

/**
 * The single source of truth for which hostname serves what.
 *
 * Every URL and decision here is derived from configuration, never from the
 * Host header, so a spoofed header cannot influence links or redirects.
 */
final class Domains
{
    public const MAIN = 'main';

    public const WWW = 'www';

    public const API = 'api';

    public const MERCHANT = 'merchant';

    public const OPS = 'ops';

    public const CHECKOUT = 'checkout';

    public const DOCS = 'docs';

    /** Request attribute set by EnforcePortalHost. */
    public const ATTRIBUTE = 'payyearth.portal';

    /**
     * Pages that exist on both the merchant and the ops portal. The original
     * names stay on the merchant portal; ops has its own `ops.` routes.
     */
    private const OPS_ROUTES = [
        'login', 'logout', 'dashboard', 'password.confirm', 'password.change', 'password.change.show',
    ];

    public static function enabled(): bool
    {
        return (bool) config('domains.enabled', false);
    }

    public static function host(string $portal): string
    {
        return (string) config("domains.hosts.{$portal}");
    }

    /** Exact, case-insensitive match against the allowlist; null when unknown. */
    public static function portalFor(string $host): ?string
    {
        $portal = array_search(strtolower($host), array_filter((array) config('domains.hosts')), true);

        return $portal === false ? null : $portal;
    }

    /**
     * The same allowlist in the form Laravel's TrustHosts expects. Empty, and
     * therefore without effect, in single-host mode.
     *
     * @return list<string>
     */
    public static function trustedHostPatterns(): array
    {
        return self::enabled()
            ? array_map(fn (string $host): string => '^'.preg_quote($host).'$', array_values((array) config('domains.hosts')))
            : [];
    }

    /** The portal serving the current request, or null in single-host mode and in the console. */
    public static function current(): ?string
    {
        return self::enabled() ? request()->attributes->get(self::ATTRIBUTE) : null;
    }

    public static function is(string $portal): bool
    {
        return self::current() === $portal;
    }

    /** scheme://host[:port], with the scheme and port of APP_URL. */
    public static function origin(string $portal): string
    {
        return self::scheme().'://'.self::host($portal).(($port = self::port()) ? ":{$port}" : '');
    }

    public static function scheme(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) === 'http' ? 'http' : 'https';
    }

    public static function port(): ?int
    {
        return parse_url((string) config('app.url'), PHP_URL_PORT) ?: null;
    }

    /** Canonical base URL of API v1, for documentation and examples. */
    public static function apiBase(): string
    {
        return self::enabled() ? self::origin(self::API).'/v1' : url('/api/v1');
    }

    /** Base URL of hosted checkout pages, for documentation and examples. */
    public static function checkoutBase(): string
    {
        return self::enabled() ? self::origin(self::CHECKOUT).'/pay' : url('/pay');
    }

    /** Name of a shared page's route on the portal serving this request. */
    public static function routeName(string $name): string
    {
        return self::is(self::OPS) && in_array($name, self::OPS_ROUTES, true) ? "ops.{$name}" : $name;
    }

    public static function route(string $name, mixed $parameters = []): string
    {
        return route(self::routeName($name), $parameters);
    }

    /**
     * redirect()->intended() that stays on the current portal. Only the path
     * and query of the stored URL are reused; scheme and host come from config.
     */
    public static function intended(Request $request): RedirectResponse
    {
        $default = self::route('dashboard');
        if (! self::enabled()) {
            return redirect()->intended($default);
        }

        $url = parse_url((string) $request->session()->pull('url.intended'));
        $portal = self::current();
        if ($portal === null || ! is_array($url) || strtolower($url['host'] ?? '') !== self::host($portal)) {
            return redirect()->to($default);
        }

        return redirect()->away(self::origin($portal).($url['path'] ?? '/').(isset($url['query']) ? "?{$url['query']}" : ''));
    }

    /**
     * Session cookie name per portal. Laravel binds the encrypted value to the
     * cookie name, so a cookie issued by one portal is rejected by the others
     * even if someone copies it by hand. __Host- additionally makes browsers
     * refuse a copy planted from a sibling subdomain.
     */
    public static function sessionCookie(string $portal, string $base): string
    {
        $hostOnly = config('session.secure') === true && config('session.path') === '/';

        return ($hostOnly ? '__Host-' : '').$base.'-'.$portal;
    }

    /**
     * Marks the registered routes with the host configuration they were built
     * from. The mark is stored in the route cache together with the routes.
     */
    public static function stampRoutes(Route $route): void
    {
        $route->setAction($route->getAction() + ['portal_hosts' => self::fingerprint()]);
    }

    /**
     * False when the cached routes were built for another host configuration,
     * i.e. config:cache was run without route:cache. Such routes may carry no
     * hostname at all, which would expose every page on every portal.
     *
     * All routes are cached in one go, so one mark that covers all seven
     * origins vouches for every group: site, API, merchant, ops, checkout, docs
     * and legacy forwarding, including routes without a name.
     */
    public static function routesMatchConfiguration(): bool
    {
        $home = Router::getRoutes()->getByName('home');

        return $home !== null && $home->getAction('portal_hosts') === self::fingerprint();
    }

    /** Null in single-host mode, where routes carry no hostname and no mark. */
    private static function fingerprint(): ?string
    {
        return self::enabled()
            ? hash('sha256', json_encode(array_map(self::origin(...), array_keys((array) config('domains.hosts'))), JSON_THROW_ON_ERROR))
            : null;
    }

    /** @throws RuntimeException when host separation is configured but unsafe. */
    public static function assertValid(): void
    {
        foreach ((array) config('cors.allowed_origins') as $origin) {
            // A partial wildcard such as https://*.example.com would be honoured
            // by the framework, so only complete origins pass.
            if (! preg_match('~^(?:https://[a-z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?::\d{1,5})?$~D', (string) $origin)) {
                throw new RuntimeException('PAYYEARTH_CORS_ALLOWED_ORIGINS must list exact origins such as https://app.example.com, without wildcard, path or trailing slash.');
            }
        }
        if (! self::enabled()) {
            return;
        }

        $hosts = (array) config('domains.hosts');
        foreach ($hosts as $portal => $host) {
            $variable = 'PAYYEARTH_'.strtoupper($portal).'_DOMAIN';
            if ($host === '') {
                throw new RuntimeException("{$variable} is empty. Set every PAYYEARTH_*_DOMAIN value, or leave all of them empty for single-host mode.");
            }
            if (! preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host)
                || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                throw new RuntimeException("{$variable} must be one exact hostname without wildcard, scheme, port or path.");
            }
        }
        if (count(array_unique($hosts)) !== count($hosts)) {
            throw new RuntimeException('Every PAYYEARTH_*_DOMAIN value must be a different hostname.');
        }

        $url = parse_url((string) config('app.url')) ?: [];
        if (strtolower($url['host'] ?? '') !== $hosts[self::MAIN]) {
            throw new RuntimeException('APP_URL must use PAYYEARTH_MAIN_DOMAIN as its hostname.');
        }
        if (trim($url['path'] ?? '', '/') !== '') {
            throw new RuntimeException('Host separation does not support an APP_URL with a subdirectory.');
        }
        if (app()->isProduction() && strtolower($url['scheme'] ?? '') !== 'https') {
            throw new RuntimeException('Host separation requires an https:// APP_URL in production.');
        }
        if (filled(config('session.domain'))) {
            throw new RuntimeException('SESSION_DOMAIN must stay empty: a shared cookie would join merchant, operations and checkout sessions.');
        }
    }
}
