<?php

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Vormkracht10\TwoFactorAuth\Enums\TwoFactorType;
use Vormkracht10\TwoFactorAuth\Notifications\SendOTP;

// Contrato: docs/API-V1-AUTH.md §3 — login con 2FA y POST /two-factor.
// El código por correo de filament-2fa v2.1.7 es el TOTP vigente del mismo
// `two_factor_secret` (GenerateOTP), enviado con la notificación SendOTP.

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Inicia sesión con un usuario con 2FA y devuelve el reto.
 */
function challengeFor(\Tests\TestCase $test, User $user, string $deviceName = API_TEST_DEVICE): string
{
    $challenge = apiLogin($test, $user->email, 'password', $deviceName)->assertOk()->json('challenge');
    expect($challenge)->toBeString()->not->toBe('');

    return $challenge;
}

// =============================================================
// El cast de two_factor_type: del que depende SendOTP::via()
// =============================================================

test('two_factor_type del usuario se lee como el enum de filament-2fa', function () {
    [$user] = userWithTwoFactor('email');

    expect($user->fresh()->two_factor_type)->toBe(TwoFactorType::email);
});

// =============================================================
// POST /login con 2FA confirmado: reto, sin token
// =============================================================

test('login con 2FA por app autenticadora devuelve un reto y ningún token', function () {
    [$user] = userWithTwoFactor('authenticator');

    $response = apiLogin($this, $user->email)
        ->assertOk()
        ->assertExactJsonStructure(['two_factor', 'method', 'challenge'])
        ->assertJsonPath('two_factor', true)
        ->assertJsonPath('method', 'authenticator');

    expect($response->json('challenge'))->toBeString()->not->toBe('');
    expect(ApiToken::count())->toBe(0);
});

test('cada login con 2FA entrega un reto distinto', function () {
    [$user] = userWithTwoFactor('authenticator');

    expect(challengeFor($this, $user))->not->toBe(challengeFor($this, $user));
});

test('login con 2FA por correo devuelve el reto y envía el código por correo como el panel', function () {
    Notification::fake();
    [$user] = userWithTwoFactor('email');

    apiLogin($this, $user->email)
        ->assertOk()
        ->assertExactJsonStructure(['two_factor', 'method', 'challenge'])
        ->assertJsonPath('two_factor', true)
        ->assertJsonPath('method', 'email');

    Notification::assertSentToTimes($user, SendOTP::class, 1);
    Notification::assertSentTo($user, SendOTP::class, function (SendOTP $notification, array $channels, $notifiable) use ($user) {
        return $channels === ['mail'] && $notification->toMail($notifiable)->hasTo($user->email);
    });
    expect(ApiToken::count())->toBe(0);
});

test('con contraseña incorrecta no se envía ningún código por correo', function () {
    Notification::fake();
    [$user] = userWithTwoFactor('email');

    apiLogin($this, $user->email, 'no-es-la-contraseña')->assertUnprocessable();

    Notification::assertNothingSent();
});

// =============================================================
// POST /two-factor — app autenticadora (TOTP como Fortify)
// =============================================================

test('un código TOTP válido canjea el reto por un token personal', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user, 'Laptop de Ana');

    $response = apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]);
    assertPersonalTokenIssued($response, $user, 'Laptop de Ana');

    $this->withToken($response->json('token'))->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('token.name', 'Laptop de Ana');
});

test('un código incorrecto da 422 Código incorrecto y no crea token', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Código incorrecto.']);

    expect(ApiToken::count())->toBe(0);
});

test('el código de otro usuario no sirve para mi reto', function () {
    [$user] = userWithTwoFactor('authenticator');
    [, $otherSecret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    apiTwoFactor($this, $challenge, ['code' => currentTotp($otherSecret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Código incorrecto.']);
});

test('tras 4 fallos el código correcto todavía entra', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    foreach (range(1, 4) as $attempt) {
        apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)])
            ->assertExactJson(['message' => 'Código incorrecto.']);
    }

    assertPersonalTokenIssued(apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]), $user);
});

test('tras 5 fallos el reto queda invalidado aunque luego llegue el código correcto', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    foreach (range(1, 5) as $attempt) {
        apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Código incorrecto.']);
    }

    // Libera el límite de 5/min por IP; el reto (5 min) seguiría vivo por tiempo.
    $this->travel(61)->seconds();

    apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
    expect(ApiToken::count())->toBe(0);
});

test('el reto sigue vivo a los 4 min 59 s', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    $this->travel(299)->seconds();

    assertPersonalTokenIssued(apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]), $user);
});

test('el reto vence a los 5 minutos', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    $this->travel(301)->seconds();

    apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
    expect(ApiToken::count())->toBe(0);
});

test('el reto es de un solo uso y el segundo intento no consume el código de recuperación', function () {
    [$user, $secret, $recoveryCodes] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)])->assertCreated();

    apiTwoFactor($this, $challenge, ['recovery_code' => $recoveryCodes[0]])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);

    expect($user->fresh()->recoveryCodes())->toContain($recoveryCodes[0]);
    expect(ApiToken::count())->toBe(1);
});

test('un reto que nunca existió da 422 El reto expiró', function () {
    [, $secret] = userWithTwoFactor('authenticator');

    apiTwoFactor($this, 'reto-inventado', ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
});

test('two-factor sin reto es un error de validación', function () {
    [, $secret] = userWithTwoFactor('authenticator');

    $this->postJson('/api/v1/auth/two-factor', ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('challenge');
});

test('two-factor sin código ni código de recuperación da 422 y no crea token', function () {
    [$user] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);

    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge])->assertUnprocessable();

    expect(ApiToken::count())->toBe(0);
});

// =============================================================
// POST /two-factor — códigos de recuperación (como Fortify)
// =============================================================

test('un código de recuperación válido entra y se consume', function () {
    [$user, , $recoveryCodes] = userWithTwoFactor('authenticator');

    assertPersonalTokenIssued(
        apiTwoFactor($this, challengeFor($this, $user), ['recovery_code' => $recoveryCodes[0]]),
        $user,
    );

    $remaining = $user->fresh()->recoveryCodes();
    expect($remaining)->not->toContain($recoveryCodes[0]);
    expect($remaining)->toContain($recoveryCodes[1]);

    apiTwoFactor($this, challengeFor($this, $user), ['recovery_code' => $recoveryCodes[0]])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Código incorrecto.']);
    expect(ApiToken::count())->toBe(1);
});

test('un código de recuperación inventado da 422 Código incorrecto', function () {
    [$user] = userWithTwoFactor('authenticator');

    apiTwoFactor($this, challengeFor($this, $user), ['recovery_code' => 'no-existe-este-codigo'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Código incorrecto.']);

    expect(ApiToken::count())->toBe(0);
});

// =============================================================
// POST /two-factor — método email
// =============================================================

test('el código que llegó por correo canjea el reto por un token', function () {
    Notification::fake();
    [$user] = userWithTwoFactor('email');
    $challenge = challengeFor($this, $user, 'PC de la entrada');

    $mailedCode = null;
    Notification::assertSentTo($user, SendOTP::class, function (SendOTP $notification, array $channels, $notifiable) use (&$mailedCode) {
        $mailedCode = $notification->toMail($notifiable)->code;

        return true;
    });

    assertPersonalTokenIssued(
        apiTwoFactor($this, $challenge, ['code' => $mailedCode]),
        $user,
        'PC de la entrada',
    );
});

test('método email con código incorrecto da 422 Código incorrecto', function () {
    Notification::fake();
    [$user, $secret] = userWithTwoFactor('email');
    $challenge = challengeFor($this, $user);

    apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Código incorrecto.']);

    expect(ApiToken::count())->toBe(0);
});

// =============================================================
// Límite: 5 por minuto por IP
// =============================================================

test('el sexto intento de two-factor en un minuto desde la misma IP recibe 429', function () {
    foreach (range(1, 5) as $attempt) {
        apiTwoFactor($this, 'reto-inventado-'.$attempt, ['code' => '123456'])
            ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
    }

    apiTwoFactor($this, 'reto-inventado-6', ['code' => '123456'])->assertStatus(429);
});

test('el límite de two-factor es por IP y se libera al pasar el minuto', function () {
    foreach (range(1, 5) as $attempt) {
        apiTwoFactor($this, 'reto-inventado', ['code' => '123456'])->assertUnprocessable();
    }

    $this->travel(61)->seconds();
    apiTwoFactor($this, 'reto-inventado', ['code' => '123456'])->assertUnprocessable();

    foreach (range(1, 4) as $attempt) {
        apiTwoFactor($this, 'reto-inventado', ['code' => '123456'])->assertUnprocessable();
    }
    apiTwoFactor($this, 'reto-inventado', ['code' => '123456'])->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40']);
    apiTwoFactor($this, 'reto-inventado', ['code' => '123456'])->assertUnprocessable();
});

// =============================================================
// POST /two-factor — el usuario apagó el 2FA mientras tenía un reto abierto
// =============================================================

// Así deja Fortify al usuario al desactivar el 2FA (DisableTwoFactorAuthentication).
// Sin secreto ni códigos no hay nada contra qué validar: el reto murió con el 2FA.
test('si el 2FA se apagó después del login, el reto expiró y no se emite token', function (string $proofKind) {
    [$user, $secret, $recoveryCodes] = userWithTwoFactor('authenticator');
    $challenge = challengeFor($this, $user);
    $proof = match ($proofKind) {
        'totp-que-era-valido' => ['code' => currentTotp($secret)],
        'codigo-cualquiera' => ['code' => wrongTotp($secret)],
        'recuperacion-que-era-valida' => ['recovery_code' => $recoveryCodes[0]],
    };

    $user->forceFill([
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
    ])->save();

    apiTwoFactor($this, $challenge, $proof)
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);

    expect(ApiToken::count())->toBe(0);
})->with([
    'el código TOTP que era válido' => ['totp-que-era-valido'],
    'un código cualquiera' => ['codigo-cualquiera'],
    'un código de recuperación que era válido' => ['recuperacion-que-era-valida'],
]);
