<?php

use App\Support\Domains;
use Illuminate\Support\Facades\Route;

// Laravel adds the /api prefix and the `api` middleware group to this file.
if (! Domains::enabled()) {
    Route::group([], __DIR__.'/api_v1.php');

    return;
}

// /api/v1/... stays available on the main host for integrations created before
// api.* existed, and on the API host so that only the hostname has to change.
// The canonical https://api.<domain>/v1/... is registered in bootstrap/app.php.
foreach ([Domains::API, Domains::MAIN] as $portal) {
    Route::domain(Domains::host($portal))->group(__DIR__.'/api_v1.php');
}
