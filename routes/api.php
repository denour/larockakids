<?php

use App\Http\Controllers\Api\AllergyController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\KidController;
use App\Http\Controllers\Api\QueryController;
use Illuminate\Support\Facades\Route;

// Cada ruta pide su permiso; `api.auth` sin permiso exige '*' (ver ApiKeyAuth).
Route::prefix('v1')->group(function () {
    // Niños y contactos (docs/API-V1.md).
    Route::get('/kids', [KidController::class, 'index'])->middleware('api.auth:kids:read');
    Route::get('/kids/{id}', [KidController::class, 'show'])->whereNumber('id')->middleware('api.auth:kids:read');
    Route::post('/kids', [KidController::class, 'store'])->middleware('api.auth:kids:write');
    Route::patch('/kids/{id}', [KidController::class, 'update'])->whereNumber('id')->middleware('api.auth:kids:write');
    Route::put('/kids/{kid}/contacts/{contact}', [KidController::class, 'linkContact'])->whereNumber(['kid', 'contact'])->middleware('api.auth:kids:write');
    Route::get('/allergies', [AllergyController::class, 'index'])->middleware('api.auth:kids:read');
    Route::get('/contacts', [ContactController::class, 'index'])->middleware('api.auth:kids:read');
    Route::get('/contacts/{id}', [ContactController::class, 'show'])->whereNumber('id')->middleware('api.auth:kids:read');
    Route::post('/contacts', [ContactController::class, 'store'])->middleware('api.auth:kids:write');
    Route::patch('/contacts/{id}', [ContactController::class, 'update'])->whereNumber('id')->middleware('api.auth:kids:write');

    Route::post('/admin/fix-genders', [QueryController::class, 'fixGenders'])->middleware('api.auth');

    // Asistencias (docs/API-V1.md).
    Route::get('/attendance', [QueryController::class, 'attendance'])->middleware('api.auth:attendance:read');
    Route::post('/attendance', [AttendanceController::class, 'store'])->middleware('api.auth:attendance:write');
    Route::patch('/attendance/{id}', [AttendanceController::class, 'update'])->whereNumber('id')->middleware('api.auth:attendance:write');
    Route::post('/attendance/{id}/assistance', [AttendanceController::class, 'assistance'])->whereNumber('id')->middleware('api.auth:attendance:write');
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
