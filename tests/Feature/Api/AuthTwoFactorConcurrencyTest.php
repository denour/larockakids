<?php

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

// Contrato: docs/API-V1-AUTH.md §3 — POST /two-factor bajo peticiones simultáneas.
//
// Un reto emite a lo más UN token, y a lo más 5 códigos se evalúan como
// "Código incorrecto." antes de que muera — también cuando dos peticiones con
// el mismo reto se pisan. Un get + forget no atómico (Cache::pull) deja una
// ventana en la que las dos leen el reto, y reescribir el reto con el conteo
// de fallos de una copia vieja borra los fallos de la otra o revive un reto ya
// canjeado.
//
// PHPUnit no corre dos peticiones en paralelo; se simula el peor intercalado
// posible: en cuanto la primera petición LEE el reto del caché (CacheHit cuyo
// valor es el arreglo del reto), la segunda corre completa, y luego la primera
// sigue. Las pruebas no dependen del nombre de ninguna llave ni candado.
//
// La petición que pierde la carrera responde ya (sin esperar a la otra) con
// 422 "El reto expiró. Vuelve a iniciar sesión."

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Inicia sesión con un usuario con 2FA y devuelve el reto.
 */
function twoFactorChallengeOf(\Tests\TestCase $test, User $user): string
{
    $challenge = apiLogin($test, $user->email)->assertOk()->json('challenge');
    expect($challenge)->toBeString()->not->toBe('');

    return $challenge;
}

/**
 * La próxima vez que una petición lea el reto del caché, corre $concurrent
 * completa en ese instante (antes de que la primera termine con el reto).
 *
 * @return ArrayObject{armed: bool, response: \Illuminate\Testing\TestResponse|null}
 */
function runWhenChallengeIsRead(callable $concurrent): ArrayObject
{
    $probe = new ArrayObject(['armed' => true, 'response' => null]);

    Event::listen(CacheHit::class, function (CacheHit $event) use ($probe, $concurrent) {
        if (! $probe['armed'] || ! is_array($event->value)) {
            return;
        }

        $probe['armed'] = false;
        $probe['response'] = $concurrent();
    });

    return $probe;
}

/**
 * Captura la llave y el valor con que el login guarda el reto, sin depender de
 * cómo se llama la llave: la primera escritura de un arreglo al caché.
 *
 * @return ArrayObject{key: string|null, value: array<string, mixed>|null}
 */
function captureChallengeWrite(): ArrayObject
{
    $written = new ArrayObject(['key' => null, 'value' => null]);

    Event::listen(KeyWritten::class, function (KeyWritten $event) use ($written) {
        if ($written['key'] === null && is_array($event->value)) {
            $written['key'] = $event->key;
            $written['value'] = $event->value;
        }
    });

    return $written;
}

test('dos canjes simultáneos del mismo reto con pruebas válidas emiten un solo token', function () {
    [$user, $secret, $recoveryCodes] = userWithTwoFactor('authenticator');
    $challenge = twoFactorChallengeOf($this, $user);

    $concurrent = runWhenChallengeIsRead(fn () => apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]));
    $first = apiTwoFactor($this, $challenge, ['recovery_code' => $recoveryCodes[0]]);
    $second = $concurrent['response'];
    expect($second)->not->toBeNull('la segunda petición nunca corrió: el reto no se leyó del caché como arreglo');

    expect([$first->status(), $second->status()])->toEqualCanonicalizing(
        [201, 422],
        'un solo reto canjeado por dos peticiones simultáneas: debe ganar una (201) y perder la otra (422)',
    );
    expect(ApiToken::count())->toBe(1);

    [$winner, $loser] = $first->status() === 201 ? [$first, $second] : [$second, $first];
    assertPersonalTokenIssued($winner, $user);
    $loser->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);

    if ($loser === $first) {
        expect($user->fresh()->recoveryCodes())->toContain($recoveryCodes[0]);
    }
});

test('un fallo simultáneo no revive el reto que la otra petición ya canjeó', function () {
    [$user, $secret, $recoveryCodes] = userWithTwoFactor('authenticator');
    $challenge = twoFactorChallengeOf($this, $user);

    $concurrent = runWhenChallengeIsRead(fn () => apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]));
    $wrong = apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)]);
    expect($concurrent['response'])->not->toBeNull('la segunda petición nunca corrió: el reto no se leyó del caché como arreglo');

    $later = apiTwoFactor($this, $challenge, ['recovery_code' => $recoveryCodes[0]]);

    $wrong->assertUnprocessable();
    expect($wrong->json('message'))->toBeIn(['Código incorrecto.', API_CHALLENGE_EXPIRED]);

    $statuses = [$concurrent['response']->status(), $later->status()];
    expect(array_count_values($statuses)[201] ?? 0)->toBe(
        1,
        'el reto emitió '.(array_count_values($statuses)[201] ?? 0).' tokens (simultánea: '.$statuses[0].', después: '.$statuses[1].')',
    );
    foreach ([$concurrent['response'], $later] as $response) {
        if ($response->status() !== 201) {
            $response->assertUnprocessable()->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
        }
    }
    expect(ApiToken::count())->toBe(1);
});

test('los fallos simultáneos cuentan todos: tras 5 Código incorrecto el reto muere', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $challenge = twoFactorChallengeOf($this, $user);

    $incorrect = 0;
    $dead = false;

    for ($pair = 1; $pair <= 5 && $incorrect < 5 && ! $dead; $pair++) {
        $concurrent = runWhenChallengeIsRead(fn () => apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)]));
        $first = apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)]);

        $responses = $concurrent['response'] ? [$first, $concurrent['response']] : [$first];
        foreach ($responses as $response) {
            $response->assertUnprocessable();
            expect($response->json('message'))->toBeIn(['Código incorrecto.', API_CHALLENGE_EXPIRED]);

            if ($response->json('message') === 'Código incorrecto.') {
                $incorrect++;
            }
        }

        // Sin lectura del reto no hubo carrera: la primera ya lo encontró muerto.
        $dead = $concurrent['response'] === null;
        if ($dead) {
            $concurrent['armed'] = false;
            expect($first->json('message'))->toBe(
                API_CHALLENGE_EXPIRED,
                'la segunda petición nunca corrió y el reto seguía vivo: el reto no se leyó del caché como arreglo',
            );
        }

        // Libera el límite de 5/min por IP cada dos pares (4 intentos).
        if ($pair % 2 === 0) {
            $this->travel(61)->seconds();
        }
    }

    expect($incorrect >= 5 || $dead)->toBeTrue("tras 5 pares el reto sigue vivo con solo {$incorrect} códigos evaluados");

    $this->travel(61)->seconds();

    apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
    expect(ApiToken::count())->toBe(0);
});

test('tras 5 fallos el reto sigue muerto aunque un escritor rezagado reescriba su contenido en el caché', function () {
    [$user, $secret] = userWithTwoFactor('authenticator');
    $written = captureChallengeWrite();
    $challenge = twoFactorChallengeOf($this, $user);
    expect($written['key'])->not->toBeNull('el login no guardó el reto en el caché como arreglo');

    foreach (range(1, 5) as $attempt) {
        apiTwoFactor($this, $challenge, ['code' => wrongTotp($secret)])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Código incorrecto.']);
    }

    // Una petición que leyó el reto antes de los 5 fallos lo devuelve al caché
    // tal como lo leyó: el conteo de fallos no puede vivir solo en esa copia.
    Cache::put($written['key'], $written['value'], now()->addMinutes(3));

    $this->travel(61)->seconds();

    apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)])
        ->assertUnprocessable()
        ->assertExactJson(['message' => API_CHALLENGE_EXPIRED]);
    expect(ApiToken::count())->toBe(0);
});
