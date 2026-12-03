<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * Autoriza la tablet del kiosco para las rutas de scanner.
 */
function authorizeKiosk(\Illuminate\Testing\TestCase|\Tests\TestCase $test): void
{
    config(['kiosk.token' => 'kiosk-testing-token']);

    // withCredentials: las peticiones JSON de los tests no mandan cookies sin él,
    // aunque el fetch del navegador sí las manda (credentials same-origin).
    $test->withCredentials()->withCookie(config('kiosk.cookie'), 'kiosk-testing-token');
}

function createKidWithContact(array $kidData = [], array $contactData = [], string $relationship = 'parent'): array
{
    $contact = \App\Models\Contact::factory()->create($contactData);
    $kid = \App\Models\Kid::factory()->create($kidData);
    $kid->contacts()->sync([]);
    $kid->contacts()->attach($contact->id, ['relationship_type' => $relationship]);

    return ['kid' => $kid, 'contact' => $contact];
}

function createAssignedQr(\App\Models\Kid $kid, string $code = 'TEST-0001'): \App\Models\QrCode
{
    return \App\Models\QrCode::factory()->create([
        'code' => $code,
        'kid_id' => $kid->id,
        'status' => \App\Enums\QrCodeStatus::Assigned,
        'assigned_at' => now(),
    ]);
}

/*
|--------------------------------------------------------------------------
| API v1 — login y tokens personales (docs/API-V1-AUTH.md)
|--------------------------------------------------------------------------
*/

const API_TEST_DEVICE = 'Escritorio de la recepción';

const API_CHALLENGE_EXPIRED = 'El reto expiró. Vuelve a iniciar sesión.';

/**
 * POST /api/v1/auth/login. La contraseña por defecto es la de UserFactory.
 */
function apiLogin(\Tests\TestCase $test, string $email, string $password = 'password', string $deviceName = API_TEST_DEVICE): \Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => $password,
        'device_name' => $deviceName,
    ]);
}

/**
 * POST /api/v1/auth/two-factor con el reto y el código (o código de recuperación).
 *
 * @param  array<string, string>  $proof  ['code' => …] o ['recovery_code' => …]
 */
function apiTwoFactor(\Tests\TestCase $test, string $challenge, array $proof): \Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, ...$proof]);
}

/**
 * Token personal en claro, obtenido por la puerta de entrada real (el login).
 */
function personalTokenFor(\Tests\TestCase $test, \App\Models\User $user, string $deviceName = API_TEST_DEVICE): string
{
    $response = apiLogin($test, $user->email, 'password', $deviceName);
    $response->assertCreated();

    return $response->json('token');
}

/**
 * Usuario con 2FA configurado como lo deja Fortify + filament-2fa: secreto y
 * códigos de recuperación cifrados, `two_factor_type` con el nombre del caso.
 *
 * Se escribe con DB::table a propósito: así la preparación no depende del cast
 * de `two_factor_type` en User (ese cast tiene su propia prueba).
 *
 * @return array{0: \App\Models\User, 1: string, 2: array<int, string>}
 */
function userWithTwoFactor(?string $type = 'authenticator', bool $confirmed = true): array
{
    $user = \App\Models\User::factory()->create();
    $secret = app(\Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $recoveryCodes = array_map(fn () => \Laravel\Fortify\RecoveryCode::generate(), range(1, 8));

    \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->update([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode($recoveryCodes)),
        'two_factor_confirmed_at' => $confirmed ? now() : null,
        'two_factor_type' => $type,
    ]);

    return [$user->fresh(), $secret, $recoveryCodes];
}

/**
 * Código TOTP vigente, con el mismo motor que usan Fortify y filament-2fa.
 */
function currentTotp(string $secret): string
{
    return app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($secret);
}

/**
 * Un código de 6 dígitos que NO es válido para el secreto en ninguna ventana
 * cercana (±2 periodos), para que "código incorrecto" nunca sea flaky.
 */
function wrongTotp(string $secret): string
{
    $engine = app(\PragmaRX\Google2FA\Google2FA::class);
    $now = $engine->getTimestamp();
    $valid = array_map(fn (int $offset) => $engine->oathTotp($secret, $now + $offset), range(-2, 2));

    $candidate = 0;
    while (in_array($code = str_pad((string) $candidate, 6, '0', STR_PAD_LEFT), $valid, true)) {
        $candidate++;
    }

    return $code;
}

/**
 * Verifica la respuesta 201 de login / two-factor (misma forma en ambos) y el
 * token que quedó en la base. Requiere el reloj congelado (freezeSecond).
 */
function assertPersonalTokenIssued(\Illuminate\Testing\TestResponse $response, \App\Models\User $user, string $deviceName = API_TEST_DEVICE): \App\Models\ApiToken
{
    $response->assertCreated()
        ->assertExactJsonStructure([
            'token',
            'token_type',
            'expires_at',
            'user' => ['id', 'name', 'email'],
        ])
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.name', $user->name)
        ->assertJsonPath('user.email', $user->email);

    $plain = $response->json('token');
    expect($plain)->toBeString()->not->toBe('');

    $expectedExpiry = now()->addDays(30)->utc()->toIso8601String();
    expect($response->json('expires_at'))
        ->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/');
    expect(\Illuminate\Support\Carbon::parse($response->json('expires_at'))->utc()->toIso8601String())
        ->toBe($expectedExpiry);

    $token = \App\Models\ApiToken::findByPlainToken($plain);
    expect($token)->not->toBeNull('el token devuelto no existe (hasheado) en api_tokens');
    expect($token->user_id)->toBe($user->id);
    expect($token->name)->toBe($deviceName);
    expect($token->abilities)->toBe(['*']);
    expect($token->expires_at->utc()->toIso8601String())->toBe($expectedExpiry);
    expect(\App\Models\ApiToken::where('token', $plain)->exists())->toBeFalse('el token se guardó en claro');

    return $token;
}

/*
|--------------------------------------------------------------------------
| API v1 — escritura de niños, contactos y asistencias
|--------------------------------------------------------------------------
*/

/**
 * Token de app (sin usuario) con los permisos dados, en claro.
 *
 * @param  array<int, string>  $abilities
 */
function apiTokenWith(array $abilities): string
{
    return \App\Models\ApiToken::generate('Escritorio', $abilities)['plain_token'];
}

/**
 * Niño sin contactos ni alergias. KidFactory::configure() le cuelga contactos y
 * alergias al azar al crear (y fabrica 5 de cada uno si no hay), lo que ensucia
 * listas, conteos y comparaciones exactas; make() + save() se salta ese gancho.
 */
function bareKid(array $attributes = []): \App\Models\Kid
{
    $kid = \App\Models\Kid::factory()->make($attributes);
    $kid->save();

    return $kid;
}

/**
 * Sustituye marcadores ('{kid}', '{contact}', …) por ids reales en rutas y cuerpos
 * de los datasets, que se definen antes de que exista la base.
 *
 * @param  array<string, int>  $ids
 */
function withIds(string|array $value, array $ids): string|array
{
    if (is_string($value)) {
        return strtr($value, array_map('strval', $ids));
    }

    array_walk_recursive($value, function (&$item) use ($ids) {
        if (is_string($item) && array_key_exists($item, $ids)) {
            $item = $ids[$item];
        }
    });

    return $value;
}

/**
 * Corre $concurrent completa justo después de la primera consulta que busca por
 * client_id en $table: el peor intercalado (las dos peticiones ya buscaron y no
 * encontraron nada antes de insertar).
 *
 * @return ArrayObject{armed: bool, response: \Illuminate\Testing\TestResponse|null}
 */
function runAfterClientIdLookup(string $table, callable $concurrent): ArrayObject
{
    $probe = new ArrayObject(['armed' => true, 'response' => null]);

    \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($probe, $table, $concurrent): void {
        if (! $probe['armed'] || ! str_starts_with(strtolower($query->sql), 'select')
            || ! str_contains($query->sql, '"'.$table.'"') || ! str_contains($query->sql, 'client_id')) {
            return;
        }

        $probe['armed'] = false;
        $probe['response'] = $concurrent();
    });

    return $probe;
}
