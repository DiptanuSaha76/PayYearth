<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxyConfiguration;
use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Trusts forwarded headers only when the connection itself comes from an
 * address in TRUSTED_PROXIES. Everybody else's are ignored.
 *
 * X-Forwarded-Host may confirm the Host header but never replace it: see
 * EnforcePortalHost, which must run directly after this middleware.
 */
class TrustConfiguredProxies extends TrustProxies
{
    public function handle(Request $request, Closure $next)
    {
        $request::setTrustedProxies(
            TrustedProxyConfiguration::addresses(config('proxy.trusted_proxies')),
            Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        return $next($request);
    }
}
