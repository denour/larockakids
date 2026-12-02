<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\QueryController;
use Illuminate\Support\Facades\Route;

// Cada ruta pide su permiso; `api.auth` sin permiso exige '*' (ver ApiKeyAuth).
Route::prefix('v1')->group(function () {
    Route::get('/kids', [QueryController::class, 'kids'])->middleware('api.auth:kids:read');
    Route::patch('/kids/{id}', [QueryController::class, 'updateKid'])->middleware('api.auth:kids:write');
    Route::post('/admin/fix-genders', [QueryController::class, 'fixGenders'])->middleware('api.auth');
    Route::get('/attendance', [QueryController::class, 'attendance'])->middleware('api.auth:attendance:read');
    Route::get('/export/kids', [QueryController::class, 'exportKids'])->middleware('api.auth:export');
});

// Login de usuarios de la app de escritorio (docs/API-V1-AUTH.md). Los límites
// están en AppServiceProvider.
Route::prefix('v1/auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:api-login');
    Route::post('/two-factor', [AuthController::class, 'twoFactor'])->middleware('throttle:api-two-factor');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('api.auth');
    Route::get('/me', [AuthController::class, 'me'])->middleware('api.auth');
});
