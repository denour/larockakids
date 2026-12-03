<?php

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;

// Cada login crea un token personal de 30 días (docs/API-V1-AUTH.md §2). Sin
// limpieza, los vencidos se acumulan para siempre en api_tokens.
//
// Regla: `php artisan model:prune` borra los tokens PERSONALES (user_id no nulo)
// cuyo expires_at ya pasó (expires_at < ahora, igual que ApiToken::isExpired()).
// Los tokens de app (user_id nulo) nunca se borran solos, aunque hayan vencido:
// siguen respondiendo 401 "Token expired" (no "Invalid API token") y el panel
// los muestra vencidos hasta que alguien los borra a mano.

beforeEach(function () {
    $this->freezeSecond();
});

function personalTokenExpiringAt(User $user, ?\Carbon\CarbonInterface $expiresAt, string $deviceName = API_TEST_DEVICE): ApiToken
{
    $token = ApiToken::generateForUser($user, $deviceName)['token'];
    $token->forceFill(['expires_at' => $expiresAt])->save();

    return $token;
}

function pruneModels(\Tests\TestCase $test): void
{
    $test->artisan('model:prune')->assertSuccessful();
}

// =============================================================
// Tokens personales
// =============================================================

test('model:prune borra un token personal vencido', function () {
    $token = personalTokenExpiringAt(User::factory()->create(), now()->subDay());

    pruneModels($this);

    $this->assertDatabaseMissing('api_tokens', ['id' => $token->id]);
});

test('el borde del vencimiento: model:prune borra el token personal vencido hace un segundo y deja el que vence ahora o después', function () {
    $user = User::factory()->create();
    $expiredASecondAgo = personalTokenExpiringAt($user, now()->subSecond(), 'Vencido hace 1 s');
    $expiresNow = personalTokenExpiringAt($user, now(), 'Vence en este segundo');
    $expiresInASecond = personalTokenExpiringAt($user, now()->addSecond(), 'Vence en 1 s');

    // Sanidad: la regla del modelo coincide con la del borrado.
    expect($expiredASecondAgo->isExpired())->toBeTrue()
        ->and($expiresNow->isExpired())->toBeFalse()
        ->and($expiresInASecond->isExpired())->toBeFalse();

    pruneModels($this);

    expect(ApiToken::orderBy('id')->pluck('id')->all())->toBe([$expiresNow->id, $expiresInASecond->id]);
});

test('model:prune borra el token vencido del usuario y deja vivo el que acaba de emitir el login', function () {
    $user = User::factory()->create();
    $expired = personalTokenExpiringAt($user, now()->subDay(), 'Laptop vieja');
    $plain = personalTokenFor($this, $user);

    pruneModels($this);

    $this->assertDatabaseMissing('api_tokens', ['id' => $expired->id]);
    $this->withToken($plain)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.id', $user->id);
});

test('un token personal que vence por el paso del tiempo se borra en la siguiente limpieza', function () {
    $user = User::factory()->create();
    $plain = personalTokenFor($this, $user);
    $tokenId = ApiToken::findByPlainToken($plain)->id;

    $this->travel(ApiToken::PERSONAL_TOKEN_DAYS)->days();
    pruneModels($this);
    $this->assertDatabaseHas('api_tokens', ['id' => $tokenId]);

    $this->travel(1)->seconds();
    pruneModels($this);
    $this->assertDatabaseMissing('api_tokens', ['id' => $tokenId]);
});

test('model:prune solo borra los tokens personales vencidos, de cualquier usuario', function () {
    $ana = User::factory()->create();
    $beto = User::factory()->create();

    $anaExpired = personalTokenExpiringAt($ana, now()->subDays(40), 'Laptop vieja de Ana');
    $anaAlive = personalTokenExpiringAt($ana, now()->addDays(10), 'Laptop de Ana');
    $betoExpired = personalTokenExpiringAt($beto, now()->subMinute(), 'PC de Beto');
    $betoNoExpiry = personalTokenExpiringAt($beto, null, 'Token de Beto sin vencimiento');
    $appExpired = ApiToken::generate('Integración vencida', ['kids:read'], now()->subYear())['token'];
    $appAlive = ApiToken::generate('Integración', ['kids:read'])['token'];

    pruneModels($this);

    expect(ApiToken::orderBy('id')->pluck('id')->all())
        ->toBe([$anaAlive->id, $betoNoExpiry->id, $appExpired->id, $appAlive->id]);
    $this->assertDatabaseMissing('api_tokens', ['id' => $anaExpired->id]);
    $this->assertDatabaseMissing('api_tokens', ['id' => $betoExpired->id]);
    expect(User::whereKey([$ana->id, $beto->id])->count())->toBe(2);
});

// =============================================================
// Tokens de app: nunca se borran solos
// =============================================================

test('model:prune nunca borra un token de app, aunque lleve un año vencido', function () {
    ['token' => $token, 'plain_token' => $plain] = ApiToken::generate('Integración', ['kids:read'], now()->subYear());
    $expiredPersonal = personalTokenExpiringAt(User::factory()->create(), now()->subDay());

    pruneModels($this);

    $this->assertDatabaseMissing('api_tokens', ['id' => $expiredPersonal->id]);
    $this->assertDatabaseHas('api_tokens', ['id' => $token->id, 'user_id' => null]);
    $this->withToken($plain)->getJson('/api/v1/kids')
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'Token expired']);
});

// =============================================================
// La limpieza corre sola, todos los días
// =============================================================

test('model:prune está programado una vez al día y alcanza a ApiToken', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $event) => str_contains($event->command ?? '', 'model:prune'));

    expect($events)->toHaveCount(1);

    $event = $events->first();

    // Diario a cualquier hora: "m h * * *".
    expect($event->expression)->toMatch('/^\d{1,2} \d{1,2} \* \* \*$/');

    // Si el comando se acota con --model, ApiToken tiene que estar en la lista.
    if (str_contains($event->command, '--model')) {
        expect($event->command)->toContain('ApiToken');
    }
});
