<?php

use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnforcePortalHost;
use App\Http\Middleware\EnsureActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\RedirectToInstall;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetDeploymentBasePath;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Support\DeploymentFilesystem;
use App\Support\Domains;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

// Create missing runtime directories without following an external symlink or
// changing the permissions or contents of an existing directory.
DeploymentFilesystem::prepare(dirname(__DIR__));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            if (Domains::enabled()) {
                // Canonical API URL: https://api.example.com/v1/...
                Route::middleware('api')->domain(Domains::host(Domains::API))->group(base_path('routes/api_v1.php'));
                Route::group([], base_path('routes/legacy.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Exact hostnames only; `subdomains: false` because the framework would
        // otherwise trust every subdomain of APP_URL. Empty in single-host mode.
        $middleware->trustHosts(at: fn (): array => Domains::trustedHostPatterns(), subdomains: false);

        // Order matters. The proxy is identified before the host gate, which has
        // to know whether X-Forwarded-Host is trusted, and the gate runs before
        // CORS, sessions and routing.
        $middleware->prepend([
            SetDeploymentBasePath::class,
            TrustHosts::class,
            TrustConfiguredProxies::class,
            EnforcePortalHost::class,
        ]);
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'active' => EnsureActive::class,
            'api.key' => AuthenticateApiKey::class,
        ]);

        // AuthenticateSession invalidates sessions when the user's password hash
        // changes, covering password changes AND API-key regeneration (which
        // touches the password column to bump the hash seen by the middleware).
        // It must come AFTER StartSession and AFTER Auth middleware.
        $middleware->web(prepend: [
            RedirectToInstall::class,
        ], append: [
            AuthenticateSession::class,
            SecurityHeaders::class,
        ]);

        $middleware->api(prepend: [
            RedirectToInstall::class,
        ]);

        $middleware->redirectGuestsTo(fn () => Domains::route('login'));
        $middleware->redirectUsersTo(fn () => Domains::route('dashboard'));

        // Paytm PG POSTs the customer back here from its own domain.
        // install.php manages its own session CSRF validation independently.
        $middleware->validateCsrfTokens(except: ['pay/*/return', 'install.php', '*/install.php']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || Domains::is(Domains::API) || $request->expectsJson()
        );
    })->create();
