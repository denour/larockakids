<?php

use App\Models\ApiToken;
use App\Models\User;

// Contrato: docs/API-V1-AUTH.md §3 — POST /login, POST /logout, GET /me.

beforeEach(function () {
    $this->freezeSecond();
});

// =============================================================
// POST /api/v1/auth/login — usuario sin 2FA
// =============================================================

test('login sin 2FA devuelve 201 con un token personal de 30 días', function () {
    $user = User::factory()->create();

    $token = assertPersonalTokenIssued(apiLogin($this, $user->email), $user);

    expect(ApiToken::count())->toBe(1);
    expect($token->user->is($user))->toBeTrue();
});

test('el token devuelto por el login autentica al dueño', function () {
    $user = User::factory()->create();
    $plain = apiLogin($this, $user->email)->assertCreated()->json('token');

    $this->withToken($plain)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id);
});

test('cada login crea un token distinto con el nombre de su dispositivo', function () {
    $user = User::factory()->create();

    $first = apiLogin($this, $user->email, 'password', 'Laptop de Ana')->assertCreated()->json('token');
    $second = apiLogin($this, $user->email, 'password', 'PC de la entrada')->assertCreated()->json('token');

    expect($first)->not->toBe($second);
    expect(ApiToken::where('user_id', $user->id)->orderBy('id')->pluck('name')->all())
        ->toBe(['Laptop de Ana', 'PC de la entrada']);
});

test('un usuario con 2FA sin confirmar inicia sesión como si no tuviera 2FA', function () {
    [$user] = userWithTwoFactor('authenticator', confirmed: false);

    assertPersonalTokenIssued(apiLogin($this, $user->email), $user);
});

test('el token personal sirve justo antes de cumplir 30 días y deja de servir al pasarlos', function () {
    $user = User::factory()->create();
    $plain = personalTokenFor($this, $user);
    $expiresAt = now()->addDays(30);

    $this->travelTo($expiresAt->copy()->subSecond());
    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertOk();

    $this->travelTo($expiresAt->copy()->addSecond());
    $this->withToken($plain)->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'Token expired']);
});

// =============================================================
// Credenciales incorrectas: misma respuesta exista o no la cuenta
// =============================================================

test('una contraseña incorrecta da 422 Credenciales incorrectas y no crea token', function () {
    $user = User::factory()->create();

    apiLogin($this, $user->email, 'no-es-la-contraseña')
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Credenciales incorrectas.']);

    expect(ApiToken::count())->toBe(0);
});

test('un correo que no existe da exactamente la misma respuesta que una contraseña incorrecta', function () {
    $user = User::factory()->create();

    $wrongPassword = apiLogin($this, $user->email, 'no-es-la-contraseña');
    $unknownEmail = apiLogin($this, 'nadie-registrado@example.com', 'password');

    $unknownEmail->assertUnprocessable()
        ->assertExactJson(['message' => 'Credenciales incorrectas.']);
    expect($unknownEmail->status())->toBe($wrongPassword->status());
    expect($unknownEmail->json())->toBe($wrongPassword->json());
    expect(ApiToken::count())->toBe(0);
});

test('un usuario con 2FA y contraseña incorrecta no recibe reto', function () {
    [$user] = userWithTwoFactor('authenticator');

    apiLogin($this, $user->email, 'no-es-la-contraseña')
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Credenciales incorrectas.']);
});

// =============================================================
// Validación de formato
// =============================================================

test('el login rechaza datos con formato inválido', function (array $overrides, string $field) {
    $user = User::factory()->create();

    $payload = array_filter(
        array_merge(['email' => $user->email, 'password' => 'password', 'device_name' => API_TEST_DEVICE], $overrides),
        fn ($value) => $value !== null,
    );

    $this->postJson('/api/v1/auth/login', $payload)
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors($field);

    expect(ApiToken::count())->toBe(0);
})->with([
    'sin correo' => [['email' => null], 'email'],
    'correo sin formato de correo' => [['email' => 'no-es-un-correo'], 'email'],
    'sin contraseña' => [['password' => null], 'password'],
    'sin nombre de dispositivo' => [['device_name' => null], 'device_name'],
    'nombre de dispositivo vacío' => [['device_name' => ''], 'device_name'],
    'nombre de dispositivo de 101 caracteres' => [['device_name' => str_repeat('a', 101)], 'device_name'],
]);

test('un nombre de dispositivo de exactamente 100 caracteres se acepta', function () {
    $user = User::factory()->create();
    $deviceName = str_repeat('a', 100);

    assertPersonalTokenIssued(apiLogin($this, $user->email, 'password', $deviceName), $user, $deviceName);
});

// =============================================================
// Límite: 5 por minuto por IP + correo
// =============================================================

test('el sexto intento de login en un minuto recibe 429 aunque traiga la contraseña buena', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        apiLogin($this, $user->email, 'no-es-la-contraseña')->assertUnprocessable();
    }

    apiLogin($this, $user->email)->assertStatus(429);
    expect(ApiToken::count())->toBe(0);
});

test('el quinto intento de login en un minuto todavía se atiende', function () {
    $user = User::factory()->create();

    foreach (range(1, 4) as $attempt) {
        apiLogin($this, $user->email, 'no-es-la-contraseña')->assertUnprocessable();
    }

    assertPersonalTokenIssued(apiLogin($this, $user->email), $user);
});

test('el límite de login se libera al pasar el minuto', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        apiLogin($this, $user->email, 'no-es-la-contraseña')->assertUnprocessable();
    }

    $this->travel(61)->seconds();

    assertPersonalTokenIssued(apiLogin($this, $user->email), $user);
});

test('el límite de login es por correo: otro correo desde la misma IP no queda bloqueado', function () {
    $blocked = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        apiLogin($this, $blocked->email, 'no-es-la-contraseña')->assertUnprocessable();
    }

    assertPersonalTokenIssued(apiLogin($this, $other->email), $other);
});

test('el límite de login es por IP: el mismo correo desde otra IP no queda bloqueado', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        apiLogin($this, $user->email, 'no-es-la-contraseña')->assertUnprocessable();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40']);

    assertPersonalTokenIssued(apiLogin($this, $user->email), $user);
});

// =============================================================
// POST /api/v1/auth/logout
// =============================================================

test('logout revoca el token con que se hizo la petición', function () {
    $user = User::factory()->create();
    $plain = personalTokenFor($this, $user);
    $tokenId = ApiToken::findByPlainToken($plain)->id;

    $this->withToken($plain)->postJson('/api/v1/auth/logout')->assertNoContent();

    $this->assertDatabaseMissing('api_tokens', ['id' => $tokenId]);
    $this->withToken($plain)->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'Invalid API token']);
});

test('logout solo revoca ese token: los otros dispositivos del usuario siguen dentro', function () {
    $user = User::factory()->create();
    $laptop = personalTokenFor($this, $user, 'Laptop');
    $desktop = personalTokenFor($this, $user, 'Escritorio');

    $this->withToken($laptop)->postJson('/api/v1/auth/logout')->assertNoContent();

    $this->withToken($desktop)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('token.name', 'Escritorio');
    expect(ApiToken::where('user_id', $user->id)->pluck('name')->all())->toBe(['Escritorio']);
});

test('logout con un token de app da 403 y no lo borra', function () {
    ['token' => $token, 'plain_token' => $plain] = ApiToken::generate('Integración', ['*']);

    $this->withToken($plain)->postJson('/api/v1/auth/logout')->assertForbidden();

    $this->assertDatabaseHas('api_tokens', ['id' => $token->id]);
    $this->withToken($plain)->getJson('/api/v1/kids')->assertOk();
});

test('logout sin token da 401', function () {
    $this->postJson('/api/v1/auth/logout')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
});

// =============================================================
// GET /api/v1/auth/me
// =============================================================

test('me devuelve exactamente el usuario y el token de la petición', function () {
    $user = User::factory()->create();
    $plain = personalTokenFor($this, $user, 'Laptop de Ana');

    $response = $this->withToken($plain)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertExactJsonStructure([
            'user' => ['id', 'name', 'email'],
            'token' => ['name', 'abilities', 'expires_at'],
        ])
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.name', $user->name)
        ->assertJsonPath('user.email', $user->email)
        ->assertJsonPath('token.name', 'Laptop de Ana')
        ->assertJsonPath('token.abilities', ['*']);

    expect(\Illuminate\Support\Carbon::parse($response->json('token.expires_at'))->utc()->toIso8601String())
        ->toBe(now()->addDays(30)->utc()->toIso8601String());
});

test('me con el token de otro usuario devuelve a ese otro usuario', function () {
    $ana = User::factory()->create();
    $beto = User::factory()->create();
    personalTokenFor($this, $ana);
    $betoToken = personalTokenFor($this, $beto);

    $this->withToken($betoToken)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.id', $beto->id)
        ->assertJsonPath('user.email', $beto->email);
});

test('me con un token de app da 403', function () {
    $plain = ApiToken::generate('Integración', ['*'])['plain_token'];

    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertForbidden();
});

test('me sin token da 401', function () {
    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
});
