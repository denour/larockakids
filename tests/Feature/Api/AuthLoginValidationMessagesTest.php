<?php

use App\Models\ApiToken;

// Los errores de validación del API llegan en español, como oraciones que se
// pueden mostrar tal cual — nunca la llave de traducción cruda.
//
// Medido en piedritas.mx: el login con `email` como lista respondía
// {"message":"validation.string (and 1 more error)","errors":{"email":["validation.string","validation.email"]}}
// porque config/app.php fija locale 'es' y lang/es/ no trae validation.php.
//
// Contrato (redacción de Laravel-Lang `es`, con nombres de campo en español):
//   string   → «El campo :attribute debe ser una cadena de texto.»
//   required → «El campo :attribute es obligatorio.»
//   attributes: email → «correo electrónico», password → «contraseña»,
//               device_name → «nombre del dispositivo»

const API_VALIDATION_EMAIL_NOT_STRING = 'El campo correo electrónico debe ser una cadena de texto.';

test('un correo que no es texto responde con oraciones en español, no con llaves de traducción', function () {
    $response = $this->postJson('/api/v1/auth/login', [
        'email' => ['a@b.c'],
        'password' => 'x',
        'device_name' => 'd',
    ])
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors('email');

    $messages = $response->json('errors.email');

    // Dos reglas fallan sobre el mismo campo: `string` y `email`.
    expect($messages)->toBeArray()->toHaveCount(2);
    foreach ($messages as $message) {
        expect($message)->toBeString()->not->toStartWith('validation.');
    }

    expect($messages[0])->toBe(API_VALIDATION_EMAIL_NOT_STRING);

    // El resumen de Laravel arranca con el primer error: tampoco puede ser la llave.
    expect($response->json('message'))
        ->toBeString()
        ->not->toStartWith('validation.')
        ->toStartWith(API_VALIDATION_EMAIL_NOT_STRING);

    expect(ApiToken::count())->toBe(0);
});

test('un campo obligatorio que falta se reporta en español con su nombre en español', function (string $missing, string $expected) {
    $payload = [
        'email' => 'ana@example.com',
        'password' => 'password',
        'device_name' => API_TEST_DEVICE,
    ];
    unset($payload[$missing]);

    $this->postJson('/api/v1/auth/login', $payload)
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => $expected,
            'errors' => [$missing => [$expected]],
        ]);

    expect(ApiToken::count())->toBe(0);
})->with([
    'sin nombre de dispositivo' => ['device_name', 'El campo nombre del dispositivo es obligatorio.'],
    'sin correo' => ['email', 'El campo correo electrónico es obligatorio.'],
    'sin contraseña' => ['password', 'El campo contraseña es obligatorio.'],
]);
