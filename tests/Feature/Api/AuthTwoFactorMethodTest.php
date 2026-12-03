<?php

use App\Models\ApiToken;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Vormkracht10\TwoFactorAuth\Notifications\SendOTP;

// Contrato: docs/API-V1-AUTH.md §3 — el `method` que anuncia POST /login tiene
// que ser verdad: si dice "email", el código sale por correo de verdad.
//
// filament-2fa v2.1.7: SendOTP::via() devuelve ['mail'] SOLO cuando
// two_factor_type === TwoFactorType::email; con two_factor_type NULL devuelve []
// y no sale ningún correo. Un usuario con 2FA confirmado y tipo NULL tiene el
// secreto de app autenticadora (Fortify lo confirmó con un TOTP), así que la
// API le pide ese código: method "authenticator" y ningún correo.
//
// Sin Notification::fake a propósito: el fake no registra una notificación cuyo
// via() es [], así que no distingue "se mandó" de "se intentó y no salió nada".
// Aquí se observa el correo que sale por el mailer real (transporte `array`).

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * Registra cada correo que de verdad sale por el mailer: destinatarios y el
 * `code` que lleva (TwoFactorCodeMail lo expone como dato de la vista).
 *
 * @return ArrayObject<int, array{to: array<int, string>, code: mixed}>
 */
function recordMailsActuallySent(): ArrayObject
{
    $sent = new ArrayObject;

    Event::listen(MessageSent::class, function (MessageSent $event) use ($sent) {
        $sent[] = [
            'to' => array_map(fn ($address) => $address->getAddress(), $event->message->getTo()),
            'code' => $event->data['code'] ?? null,
        ];
    });

    return $sent;
}

test('el método que anuncia el login es el que de verdad entrega el código', function (?string $type, string $expectedMethod, int $expectedMails) {
    $sent = recordMailsActuallySent();
    [$user] = userWithTwoFactor($type);

    $announced = apiLogin($this, $user->email)
        ->assertOk()
        ->assertExactJsonStructure(['two_factor', 'method', 'challenge'])
        ->assertJsonPath('two_factor', true)
        ->json('method');

    if ($announced === 'email') {
        expect(in_array('mail', (new SendOTP)->via($user->fresh()), true))->toBeTrue(
            'el login anunció method "email" pero SendOTP::via() de filament-2fa no manda correo a este usuario (two_factor_type '.var_export($type, true).')'
        );
    }

    expect($announced)->toBe($expectedMethod);
    expect(array_column($sent->getArrayCopy(), 'to'))->toBe(array_fill(0, $expectedMails, [$user->email]));
    expect(ApiToken::count())->toBe(0);
})->with([
    'two_factor_type NULL: app autenticadora, sin correo' => [null, 'authenticator', 0],
    'two_factor_type authenticator: sin correo' => ['authenticator', 'authenticator', 0],
    'two_factor_type email: un correo al usuario' => ['email', 'email', 1],
]);

test('con 2FA confirmado y two_factor_type NULL el código de la app autenticadora completa el login', function () {
    [$user, $secret] = userWithTwoFactor(null);

    $challenge = apiLogin($this, $user->email, 'password', 'Laptop de Ana')->assertOk()->json('challenge');
    expect($challenge)->toBeString()->not->toBe('');

    assertPersonalTokenIssued(
        apiTwoFactor($this, $challenge, ['code' => currentTotp($secret)]),
        $user,
        'Laptop de Ana',
    );
});

test('con two_factor_type email sale un correo real al usuario y su código completa el login', function () {
    $sent = recordMailsActuallySent();
    [$user] = userWithTwoFactor('email');

    $challenge = apiLogin($this, $user->email, 'password', 'PC de la entrada')
        ->assertOk()
        ->assertJsonPath('method', 'email')
        ->json('challenge');

    expect($sent)->toHaveCount(1);
    expect($sent[0]['to'])->toBe([$user->email]);
    expect($sent[0]['code'])->toBeString()->toMatch('/^\d{6}$/');

    assertPersonalTokenIssued(
        apiTwoFactor($this, $challenge, ['code' => $sent[0]['code']]),
        $user,
        'PC de la entrada',
    );
});
