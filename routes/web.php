<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\OpsDashboardController;
use App\Http\Controllers\Admin\TransactionDebuggerController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChangePasswordController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ConfirmPasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentAccountController;
use App\Http\Controllers\PublicStorageController;
use App\Http\Controllers\SandboxCheckoutController;
use App\Http\Controllers\SettingsController;
use App\Http\Middleware\RedirectIfInstalled;
use App\Support\DeploymentUrl;
use App\Support\Domains;
use App\Support\InstallationManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Portals
|--------------------------------------------------------------------------
|
| Routes are grouped by the audience they serve. In single-host mode every
| group is registered without a domain, exactly as before host separation.
| With PAYYEARTH_*_DOMAIN configured each group is bound to its own hostname,
| so a page simply does not exist (404) on any other host.
|
*/

// ── Installer and deployment diagnostics (main host) ──────────────────────────
$system = function (): void {
    // Public diagnostic metadata only; POST proves a session-bound CSRF round trip.
    Route::get('/__upi_deployment_check', function (Request $request, InstallationManager $installer) {
        $probe = bin2hex(random_bytes(16));
        $diagnosticToken = bin2hex(random_bytes(16));
        $request->session()->put('deployment.probe', $probe);
        $request->session()->put('deployment.diagnostic', $diagnosticToken);

        $isInstalled = $installer->isInstalled();
        $basePath = $isInstalled
            ? rtrim((string) parse_url(config('app.url'), PHP_URL_PATH), '/')
            : DeploymentUrl::basePath($request->server->all());

        return response()->json([
            'application' => 'payyearth', 'routing' => true, 'runtime' => 'laravel',
            'base_path' => $basePath,
            'cookie_path' => config('session.path'), 'csrf_token' => csrf_token(), 'probe' => $probe, 'diagnostic_token' => $diagnosticToken,
            'secure' => $request->isSecure(),
            'php_fpm' => PHP_SAPI === 'fpm-fcgi',
            'php_handler' => $installer->detectPhpHandler($request->server('PHP_SAPI') ?: $request->server('HTTP_PHP_SAPI')),
            'login_url' => route('login'), 'dashboard_url' => route('dashboard'), 'installed' => $isInstalled,
        ])->header('Cache-Control', 'no-store');
    });
    Route::post('/__upi_deployment_check', function (Request $request, InstallationManager $installer) {
        if ($request->boolean('diagnostic_report')) {
            if ($installer->isInstalled()) {
                abort(403, 'Application is already installed.');
            }

            abort_unless(is_string($request->input('diagnostic_token'))
                && hash_equals((string) $request->session()->pull('deployment.diagnostic'), $request->input('diagnostic_token')), 403);
            $data = $request->validate([
                'stage' => ['required', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
                'message' => ['required', 'string', 'max:500'],
            ]);
            $sanitizedMessage = preg_replace('/(?:\x1b\[[0-9;]*[a-zA-Z]|[\x00-\x1f\x7f])/', ' ', $data['message']);
            $sanitizedMessage = trim(preg_replace('/\s+/', ' ', (string) $sanitizedMessage));
            Log::warning('Installer browser readiness check failed', [
                'stage' => $data['stage'],
                'message' => mb_substr($sanitizedMessage, 0, 500),
                'url_prefix' => rtrim((string) parse_url(config('app.url'), PHP_URL_PATH), '/'),
            ]);

            return response()->json(['logged' => true])->header('Cache-Control', 'no-store');
        }

        abort_unless(is_string($request->input('probe')) && hash_equals((string) $request->session()->pull('deployment.probe'), $request->input('probe')), 403);

        return response()->json(['session' => true, 'csrf' => true])->header('Cache-Control', 'no-store');
    });

    // ── Installer ─────────────────────────────────────────────────────────────────
    Route::any('/install.php', function () {
        http_response_code(200);
        $GLOBALS['__installer_location'] = null;
        @header_remove();
        ob_start();
        try {
            require base_path('install.php');
        } finally {
            $content = (string) ob_get_clean();
        }
        $code = http_response_code() ?: 200;
        if (! empty($GLOBALS['__installer_location'])) {
            return redirect($GLOBALS['__installer_location'], $code === 200 ? 302 : $code);
        }
        $response = response($content, $code);
        foreach (headers_list() as $header) {
            if (str_contains($header, ': ')) {
                [$name, $value] = explode(': ', $header, 2);
                if (in_array(strtolower($name), ['location', 'content-type', 'cache-control'], true)) {
                    $response->header($name, $value);
                }
            }
        }
        @header_remove();

        return $response;
    })->name('install.php');

    Route::middleware(RedirectIfInstalled::class)->prefix('install')->name('install.')->group(function () {
        Route::get('/', [InstallController::class, 'index'])->name('index');
        Route::post('/recheck', [InstallController::class, 'recheck'])->name('recheck');
        Route::get('/database', [InstallController::class, 'database'])->name('database');
        Route::post('/database', [InstallController::class, 'databaseSave'])->name('database.save');
        Route::get('/migrate', [InstallController::class, 'migrate'])->name('migrate');
        Route::post('/migrate', [InstallController::class, 'migrateRun'])->name('migrate.run');
        Route::get('/admin', [InstallController::class, 'admin'])->name('admin');
        Route::post('/admin', [InstallController::class, 'adminSave'])->name('admin.save');
        Route::get('/done', [InstallController::class, 'done'])->name('done');
    });
};

$checkout = function (): void {
    // ── Public checkout pages ─────────────────────────────────────────────────────
    // Every throttle carries its own prefix (third argument). Without one, Laravel
    // keys the counter only by domain|IP, so all unprefixed routes share a single
    // budget per visitor: the 4-second status poll would exhaust the 10/min UTR
    // limit after ~40 s and customers got 429 on their first UTR (upstream issue #16).
    Route::get('/pay/{order}', [CheckoutController::class, 'show'])->name('pay.show');
    Route::get('/pay/{order}/status', [CheckoutController::class, 'status'])->middleware('throttle:40,1,pay-status')->name('pay.status');
    Route::post('/pay/{order}/start', [CheckoutController::class, 'start'])->middleware('throttle:20,1,pay-start')->name('pay.start');
    Route::match(['get', 'post'], '/pay/{order}/return', [CheckoutController::class, 'return'])->middleware('throttle:30,1,pay-return')->name('pay.return');
    Route::post('/pay/{order}/utr', [CheckoutController::class, 'submitUtr'])->middleware('throttle:10,1,pay-utr')->name('pay.utr');
    Route::get('/pay/{order}/qr.svg', [CheckoutController::class, 'qr'])->name('pay.qr');

    Route::get('/sandbox/pay/{order}', [SandboxCheckoutController::class, 'show'])
        ->middleware('throttle:60,1,sandbox-pay-show')->name('sandbox.pay.show');
    Route::post('/sandbox/pay/{order}/simulate', [SandboxCheckoutController::class, 'simulate'])
        ->middleware('throttle:20,1,sandbox-pay-simulate')->name('sandbox.pay.simulate');
};

$merchant = function (): void {
    // ── Guest auth ────────────────────────────────────────────────────────────────
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1,auth-login');
        Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1,auth-register');
    });

    // ── Password confirmation (requires auth, no active check — even disabled accounts
    //    should be able to confirm before being bounced by EnsureActive) ────────────
    Route::middleware('auth')->group(function () {
        Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
        Route::post('/confirm-password', [ConfirmPasswordController::class, 'confirm']);
    });

    // ── Authenticated routes ──────────────────────────────────────────────────────
    Route::middleware(['auth', 'active'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/dashboard', DashboardController::class)->name('dashboard');

        Route::get('/accounts', [PaymentAccountController::class, 'index'])->name('accounts.index');
        Route::get('/accounts/create', [PaymentAccountController::class, 'create'])->name('accounts.create');
        Route::post('/accounts', [PaymentAccountController::class, 'store'])->name('accounts.store');
        // Scope account bindings to the authenticated user so Merchant B cannot
        // reach Merchant A's accounts even if they guess the numeric ID.
        Route::post('/accounts/{account}/limit', [PaymentAccountController::class, 'updateLimit'])->name('accounts.limit')->can('update', 'account');
        Route::post('/accounts/{account}/toggle', [PaymentAccountController::class, 'toggle'])->name('accounts.toggle')->can('update', 'account');
        Route::post('/accounts/{account}/default', [PaymentAccountController::class, 'makeDefault'])->name('accounts.default')->can('update', 'account');
        Route::delete('/accounts/{account}', [PaymentAccountController::class, 'destroy'])->name('accounts.destroy')->can('delete', 'account');

        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/recheck', [OrderController::class, 'recheck'])->name('orders.recheck');
        Route::post('/orders/{order}/approve-utr', [OrderController::class, 'approveUtr'])->name('orders.approve-utr');
        Route::post('/orders/{order}/reject-utr', [OrderController::class, 'rejectUtr'])->name('orders.reject-utr');
        Route::post('/orders/{order}/mark-paid', [OrderController::class, 'markPaid'])->name('orders.mark-paid');

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
        Route::post('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');
        Route::post('/settings/webhook', [SettingsController::class, 'updateWebhook'])->name('settings.webhook');
        Route::post('/settings/sandbox/webhook', [SettingsController::class, 'updateSandboxWebhook'])->name('settings.sandbox.webhook');
        Route::post('/settings/sandbox/regenerate-keys', [SettingsController::class, 'regenerateSandboxKeys'])->name('settings.sandbox.regenerate');
        Route::post('/settings/sandbox/revoke-keys', [SettingsController::class, 'revokeSandboxKeys'])->name('settings.sandbox.revoke');
        Route::post('/settings/rotation', [SettingsController::class, 'updateRotation'])->name('settings.rotation');
        Route::post('/settings/redirect-domains', [SettingsController::class, 'updateRedirectDomains'])->name('settings.redirect-domains');
        Route::post('/settings/regenerate-keys', [SettingsController::class, 'regenerateKeys'])->name('settings.regenerate');
        Route::post('/settings/regenerate-webhook-secret', [SettingsController::class, 'regenerateWebhookSecret'])->name('settings.regenerate-webhook-secret');
        Route::post('/settings/sandbox/regenerate-webhook-secret', [SettingsController::class, 'regenerateSandboxWebhookSecret'])->name('settings.sandbox.regenerate-webhook-secret');

        // Password change — uses Auth::logoutOtherDevices to sign out other sessions.
        Route::get('/settings/password', [ChangePasswordController::class, 'show'])->name('password.change.show');
        Route::put('/settings/password', [ChangePasswordController::class, 'update'])->name('password.change');
    });
};

$admin = function (string $confirmRoute = ''): void {
    // Admin routes — require password re-confirmation within the last 15 minutes.
    Route::prefix('admin')->name('admin.')
        ->middleware(['auth', 'active', 'admin', "password.confirm:{$confirmRoute},900"])->group(function () {
            Route::get('/merchants', [AdminController::class, 'merchants'])->name('merchants');
            Route::get('/merchants/create', [AdminController::class, 'createMerchant'])->name('merchants.create');
            Route::post('/merchants', [AdminController::class, 'storeMerchant'])->middleware('throttle:20,1,admin-merchant-store')->name('merchants.store');
            Route::post('/merchants/{user}/toggle', [AdminController::class, 'toggleMerchant'])->name('merchants.toggle');
            Route::get('/orders', [AdminController::class, 'orders'])->name('orders');
            Route::get('/orders/{order}', [AdminController::class, 'showOrder'])->name('order.show');
            Route::post('/orders/{order}/manual-payment-override', [AdminController::class, 'manualPaymentOverride'])
                ->can('manual-payment-override')->name('orders.manual-payment-override');
            Route::get('/transaction-debugger', [TransactionDebuggerController::class, 'index'])->name('transactions.index');
            Route::get('/transaction-debugger/{order}', [TransactionDebuggerController::class, 'show'])->name('transactions.show');
        });
};

// ── Single-host mode ──────────────────────────────────────────────────────────
if (! Domains::enabled()) {
    $system();
    Route::view('/', 'welcome')->name('home');
    Route::view('/docs', 'docs')->name('docs');
    Route::get('/storage/{path}', PublicStorageController::class)->where('path', '.*')->name('storage.public');
    $checkout();
    $merchant();
    $admin();

    return;
}

// ── Host separation ───────────────────────────────────────────────────────────
// Redirects from the previous single-host URLs live in routes/legacy.php.
Route::domain(Domains::host(Domains::MAIN))->group(function () use ($system): void {
    $system();
    // The mark lets the host gate detect a route cache built for other hostnames.
    Domains::stampRoutes(Route::view('/', 'welcome')->name('home'));
    Route::get('/storage/{path}', PublicStorageController::class)->where('path', '.*')->name('storage.public');
});

Route::domain(Domains::host(Domains::DOCS))->group(function (): void {
    Route::view('/', 'docs')->name('docs');
    Route::redirect('/docs', Domains::origin(Domains::DOCS));
});

Route::domain(Domains::host(Domains::CHECKOUT))->group($checkout);

Route::domain(Domains::host(Domains::MERCHANT))->group(function () use ($merchant): void {
    Route::redirect('/', Domains::origin(Domains::MERCHANT).'/dashboard');
    $merchant();
});

Route::domain(Domains::host(Domains::OPS))->group(function () use ($admin): void {
    // Shared pages need their own names here; `login`, `dashboard` and the rest
    // keep pointing at the merchant portal. See Domains::routeName().
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [AuthController::class, 'showLogin'])->name('ops.login');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1,ops-login');
    });
    // Every signed-in page, including the confirmation prompt, is admin-only.
    Route::middleware(['auth', 'active', 'admin'])->group(function (): void {
        Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->name('ops.password.confirm');
        Route::post('/confirm-password', [ConfirmPasswordController::class, 'confirm']);
        Route::post('/logout', [AuthController::class, 'logout'])->name('ops.logout');
        Route::get('/settings/password', [ChangePasswordController::class, 'show'])->name('ops.password.change.show');
        Route::put('/settings/password', [ChangePasswordController::class, 'update'])->name('ops.password.change');
        Route::get('/', OpsDashboardController::class)
            ->middleware('password.confirm:ops.password.confirm,900')->name('ops.dashboard');
    });
    $admin('ops.password.confirm');
});
