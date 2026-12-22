<?php

/*
| Single-host URLs on the main domain, from before host separation.
|
| Loaded without the `web` group: these routes read no session and no database,
| and forward to a hostname taken from configuration. Redirects are temporary
| (302/307) on purpose, so browsers do not cache them across a rollback.
|
| /admin/* is deliberately absent: the public site must not point at the
| operations portal.
*/

use App\Support\Domains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::domain(Domains::host(Domains::MAIN))->name('legacy.')->group(function (): void {
    $forward = fn (Request $request, string $portal, string $path, int $status = 302) => redirect()->away(
        Domains::origin($portal).$path.(($query = $request->server('QUERY_STRING')) ? "?{$query}" : ''),
        $status,
    );
    $order = '[A-Za-z0-9_-]+';

    Route::get('/docs', fn () => redirect()->away(Domains::origin(Domains::DOCS)))->name('docs');

    // Payment links already sent to customers.
    Route::get('/pay/{order}', fn (Request $request, string $order) => $forward($request, Domains::CHECKOUT, "/pay/{$order}"))
        ->where('order', $order)->name('pay.show');
    Route::get('/sandbox/pay/{order}', fn (Request $request, string $order) => $forward($request, Domains::CHECKOUT, "/sandbox/pay/{$order}"))
        ->where('order', $order)->name('sandbox.pay.show');

    // Checkout pages open during the switch poll this URL. Any status other than
    // their own makes them follow `redirect`, which moves them to the new host.
    Route::get('/pay/{order}/status', fn (string $order) => response()->json([
        'status' => 'moved',
        'redirect' => Domains::origin(Domains::CHECKOUT)."/pay/{$order}",
    ])->header('Cache-Control', 'no-store'))->where('order', $order)->name('pay.status');

    // Return address held by payment providers for checkouts started before the
    // switch. 307 keeps the provider's method and body; the checkout host then
    // confirms the payment with the provider exactly as it always has.
    Route::match(['get', 'post'], '/pay/{order}/return', fn (Request $request, string $order) => $forward($request, Domains::CHECKOUT, "/pay/{$order}/return", 307))
        ->where('order', $order)->name('pay.return');

    // Merchant bookmarks. GET only: forms and credentials are never forwarded.
    Route::get('/{page}', fn (Request $request, string $page) => $forward($request, Domains::MERCHANT, "/{$page}"))
        ->where('page', '(?:login|register|dashboard|orders|accounts|settings)(?:/[A-Za-z0-9_/-]*)?')->name('merchant');
});
