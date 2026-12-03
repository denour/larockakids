<?php

use Illuminate\Support\Facades\Lang;

// La app corre en locale 'es' (config/app.php). Cada mensaje que el usuario
// puede ver tiene que existir en lang/es/ — si falta, Laravel devuelve la
// llave cruda ("validation.required") y eso llega tal cual a la pantalla.
//
// Las llaves son las de las reglas y flujos que la app usa de verdad:
//   validation.* → AuthController, QrScannerController, QueryController,
//                  Mcp/Tools/createAttendance, Actions/Fortify, formularios de Filament
//   auth.*       → login de Fortify (rutas registradas) y su límite de intentos
//   passwords.*  → restablecer contraseña del panel (Filament muestra __($status))

test('la llave de traducción existe en español y no se devuelve a sí misma', function (string $key) {
    expect(Lang::hasForLocale($key, 'es'))->toBeTrue("falta {$key} en lang/es");
    expect(__($key))->toBeString()->not->toBe($key);
})->with([
    'validation.required',
    'validation.required_without',
    'validation.string',
    'validation.email',
    'validation.max.string',
    'validation.min.string',
    'validation.numeric',
    'validation.in',
    'validation.date',
    'validation.unique',
    'validation.confirmed',
    'validation.current_password',
    'auth.failed',
    'auth.throttle',
    'passwords.reset',
    'passwords.sent',
    'passwords.throttled',
    'passwords.token',
    'passwords.user',
]);
