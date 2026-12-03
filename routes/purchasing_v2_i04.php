<?php

declare(strict_types=1);

// INCLUDED ONLY inside existing api/v1 auth:sanctum + outlet_scope group.
// Read-only launcher context. No payment, approval or request write endpoints.
use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2LauncherController;
use Illuminate\Support\Facades\Route;

Route::get('purchasing-v2/launcher/{chamberSlug}', [FundRequestV2LauncherController::class, 'show'])
    ->where('chamberSlug', '[a-z-]+')
    ->name('purchasing-v2.i04.launcher');
