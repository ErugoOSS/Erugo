<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\SharesController;
use App\Http\Controllers\ReverseSharesController;
use App\Http\Middleware\ApiTokenAuth;
use App\Support\ApiTokens;
use Illuminate\Support\Facades\Route;

// /api/v1: a small API for scripts and tools (a CLI, ShareX, CI jobs),
// signed in with a personal API token. See docs/api_tokens.md.
//
// ApiTokenAuth takes API tokens only, checks the account, and limits how
// often one token can call. Each route names the scope it needs.

Route::get('/me', [AccountController::class, 'me'])
    ->middleware(ApiTokenAuth::class)
    ->name('v1.me');

Route::middleware(ApiTokenAuth::class . ':' . ApiTokens::SHARES_READ)->group(function () {
    Route::get('/shares', [SharesController::class, 'index'])->name('v1.shares.index');
    Route::get('/shares/{id}', [SharesController::class, 'show'])->whereNumber('id')->name('v1.shares.show');
});

Route::post('/shares', [SharesController::class, 'store'])
    ->middleware(ApiTokenAuth::class . ':' . ApiTokens::SHARES_CREATE)
    ->name('v1.shares.store');

Route::middleware(ApiTokenAuth::class . ':' . ApiTokens::SHARES_MANAGE)->group(function () {
    Route::post('/shares/{id}/expire', [SharesController::class, 'expire'])->whereNumber('id')->name('v1.shares.expire');
    Route::post('/shares/{id}/extend', [SharesController::class, 'extend'])->whereNumber('id')->name('v1.shares.extend');
    Route::post('/shares/{id}/download-limit', [SharesController::class, 'downloadLimit'])->whereNumber('id')->name('v1.shares.downloadLimit');
    Route::delete('/shares/{id}', [SharesController::class, 'destroy'])->whereNumber('id')->name('v1.shares.destroy');
});

// The web app's own invite code. It refuses guests and restricted users and
// checks that reverse shares are turned on.
Route::post('/reverse-shares/invites', [ReverseSharesController::class, 'createInvite'])
    ->middleware(ApiTokenAuth::class . ':' . ApiTokens::REVERSE_SHARES_CREATE)
    ->name('v1.reverseShares.invite');
