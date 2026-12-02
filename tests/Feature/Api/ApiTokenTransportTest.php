<?php

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

// Contrato: docs/API-V1-AUTH.md §1 (el token ya no viaja en la URL) y §2
// (tokens personales con dueño; los de app siguen igual).

// =============================================================
// §1 — El token solo se acepta en X-API-Key o Authorization: Bearer
// =============================================================

test('un token válido en ?api_key= ya no se acepta', function () {
    $plain = ApiToken::generate('Integración', ['*'])['plain_token'];

    $this->getJson('/api/v1/kids?api_key='.$plain)
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
});

test('?api_key= tampoco se acepta para un token personal', function () {
    $plain = personalTokenFor($this, User::factory()->create());

    $this->getJson('/api/v1/auth/me?api_key='.$plain)
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
});

test('el token se acepta en el header X-API-Key', function () {
    $plain = ApiToken::generate('Integración', ['kids:read'])['plain_token'];

    $this->withHeader('X-API-Key', $plain)->getJson('/api/v1/kids')->assertOk();
});

test('el token se acepta como Authorization: Bearer', function () {
    $plain = ApiToken::generate('Integración', ['kids:read'])['plain_token'];

    $this->withToken($plain)->getJson('/api/v1/kids')->assertOk();
});

// =============================================================
// §2 — Tokens de app (sin usuario): siguen funcionando igual
// =============================================================

test('un token de app no tiene dueño', function () {
    $token = ApiToken::generate('Integración', ['kids:read'])['token'];

    $this->assertDatabaseHas('api_tokens', ['id' => $token->id, 'user_id' => null]);
    expect($token->fresh()->user)->toBeNull();
});

test('un token de app sigue registrando last_used_at', function () {
    $this->freezeSecond();
    ['token' => $token, 'plain_token' => $plain] = ApiToken::generate('Integración', ['kids:read']);

    $this->withToken($plain)->getJson('/api/v1/kids')->assertOk();

    expect($token->fresh()->last_used_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

test('un token de app sigue respetando su vencimiento', function () {
    $this->freezeSecond();
    $expiresAt = now()->addDay();
    $plain = ApiToken::generate('Integración', ['kids:read'], $expiresAt)['plain_token'];

    $this->travelTo($expiresAt->copy()->subSecond());
    $this->withToken($plain)->getJson('/api/v1/kids')->assertOk();

    $this->travelTo($expiresAt->copy()->addSecond());
    $this->withToken($plain)->getJson('/api/v1/kids')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'Token expired']);
});

test('un token de app sigue respetando sus permisos', function () {
    $plain = ApiToken::generate('Integración', ['kids:read'])['plain_token'];

    $this->withToken($plain)->getJson('/api/v1/attendance')->assertForbidden();
});

// =============================================================
// §2 — Tokens personales
// =============================================================

test('ApiToken::user() es un belongsTo al dueño del token personal', function () {
    $user = User::factory()->create();
    $token = ApiToken::findByPlainToken(personalTokenFor($this, $user));

    expect($token->user())->toBeInstanceOf(BelongsTo::class);
    expect($token->user)->toBeInstanceOf(User::class);
    expect($token->user->is($user))->toBeTrue();
});

test('un token personal sirve en las rutas existentes porque lleva acceso total', function () {
    $plain = personalTokenFor($this, User::factory()->create());

    $this->withToken($plain)->getJson('/api/v1/kids')->assertOk();
    $this->withToken($plain)->getJson('/api/v1/attendance')->assertOk();
    $this->withToken($plain)->getJson('/api/v1/export/kids')->assertOk();
});

test('al borrar al usuario se borran sus tokens y el token deja de servir', function () {
    $user = User::factory()->create();
    $plain = personalTokenFor($this, $user);
    $appToken = ApiToken::generate('Integración', ['kids:read'])['token'];

    $user->delete();

    expect(ApiToken::where('user_id', $user->id)->count())->toBe(0);
    $this->assertDatabaseHas('api_tokens', ['id' => $appToken->id]);
    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->withToken($plain)->getJson('/api/v1/kids')->assertUnauthorized();
});

test('un token personal cuyo usuario ya no existe da 401 aunque la fila siga ahí', function () {
    $plain = personalTokenFor($this, User::factory()->create());

    // La cascada hace esto inalcanzable en operación normal; aquí se fuerza el
    // huérfano para probar la rama de ApiKeyAuth. defer_foreign_keys aplaza la
    // revisión de la FK al COMMIT, que nunca llega (RefreshDatabase hace rollback).
    DB::statement('PRAGMA defer_foreign_keys = ON');
    ApiToken::findByPlainToken($plain)->forceFill(['user_id' => 999_999])->save();

    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->withToken($plain)->getJson('/api/v1/kids')->assertUnauthorized();
});
