<?php

namespace App\Http\Middleware;

use App\Support\Domains;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global gate that runs before routing, sessions and CORS.
 *
 * Unknown hosts get an empty 404, www is redirected, and for known hosts the
 * request is pinned to the configured hostname.
 *
 * The Host header decides. Once a proxy is trusted, Laravel's router and URL
 * generator prefer X-Forwarded-Host, so the two must agree: otherwise this gate
 * could admit one portal while the router serves another. A trusted proxy that
 * sends a different value is refused; from anybody else it is ignored.
 *
 * In single-host mode it only discards such a differing X-Forwarded-Host and
 * checks that the route cache is not left over from another configuration.
 */
class EnforcePortalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Domains::routesMatchConfiguration()) {
            Log::critical('Cached routes do not match the PAYYEARTH_*_DOMAIN configuration. Run: php artisan route:cache');

            return $this->plain('Service Unavailable', 503);
        }

        // May be empty rather than absent: Nginx does that when it is told to pass on
        // a header that the client did not send. An empty value never survives, since
        // for a trusted proxy it would erase the hostname.
        $forwardedHost = trim(implode(',', $request->headers->all('x-forwarded-host')));
        if (! Domains::enabled()) {
            if ($forwardedHost !== $request->headers->get('host')) {
                $this->removeForwardedHost($request);
            }

            return $next($request);
        }

        $host = $this->withoutPort((string) $request->headers->get('host'));
        $portal = Domains::portalFor($host);

        if ($portal === null) {
            return $this->plain('Not Found', 404);
        }

        if ($forwardedHost !== '' && $request->isFromTrustedProxy() && $this->withoutPort($forwardedHost) !== $host) {
            Log::warning('Rejected a request whose X-Forwarded-Host differs from Host. Check the reverse proxy.');

            return $this->plain('Not Found', 404);
        }

        if ($portal === Domains::WWW) {
            // The leading slash is forced so the target can never become
            // "https://main.example@evil.example".
            return new RedirectResponse(
                Domains::origin(Domains::MAIN).'/'.preg_replace('~^/~', '', $request->getRequestUri()),
                308,
            );
        }

        $this->pinRequest($request, $portal);
        $request->attributes->set(Domains::ATTRIBUTE, $portal);

        // url(), asset() and Vite follow the portal being visited: the CSP only
        // allows assets from 'self'. Named routes carry their own domain.
        $origin = Domains::origin($portal);
        URL::useOrigin($origin);
        URL::useAssetOrigin(config('app.asset_url') ?: $origin);
        URL::forceScheme(Domains::scheme());

        $this->useSessionCookie($portal);

        return $next($request);
    }

    private function plain(string $message, int $status): HttpResponse
    {
        return new HttpResponse($message, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Replace the Host header so a client-supplied port or casing cannot reach generated URLs. */
    private function pinRequest(Request $request, string $portal): void
    {
        $host = Domains::host($portal);
        $authority = $host.(($port = Domains::port()) ? ":{$port}" : '');
        $request->headers->set('host', $authority);
        $request->server->set('HTTP_HOST', $authority);
        $request->server->set('SERVER_NAME', $host);
        if ($request->headers->has('x-forwarded-host')) {
            $request->headers->set('x-forwarded-host', $authority);
            $request->server->set('HTTP_X_FORWARDED_HOST', $authority);
        }
    }

    private function removeForwardedHost(Request $request): void
    {
        $request->headers->remove('x-forwarded-host');
        $request->server->remove('HTTP_X_FORWARDED_HOST');
    }

    private function withoutPort(string $host): string
    {
        return strtolower((string) preg_replace('/:\d{1,5}$/D', '', trim($host)));
    }

    private function useSessionCookie(string $portal): void
    {
        $base = config('domains.session_cookie_base') ?? config('session.cookie');
        $name = Domains::sessionCookie($portal, $base);
        config(['domains.session_cookie_base' => $base, 'session.cookie' => $name]);

        if (app()->resolved('session')) {
            foreach (app('session')->getDrivers() as $store) {
                $store->setName($name);
            }
        }
    }
}
