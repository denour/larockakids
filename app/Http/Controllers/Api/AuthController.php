<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Vormkracht10\TwoFactorAuth\Enums\TwoFactorType;
use Vormkracht10\TwoFactorAuth\Notifications\SendOTP;

/**
 * Login de usuarios para la app de escritorio (docs/API-V1-AUTH.md).
 */
class AuthController extends Controller
{
    private const CHALLENGE_TTL_MINUTES = 5;

    private const CHALLENGE_MAX_FAILURES = 5;

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        // Mismo mensaje y mismo trabajo bcrypt exista o no la cuenta: no revelar
        // qué correos están registrados (ni por la respuesta ni por el tiempo).
        $passwordMatches = Hash::check($credentials['password'], $user ? $user->password : $this->dummyPasswordHash());

        if (! $user || ! $passwordMatches) {
            return response()->json(['message' => 'Credenciales incorrectas.'], 422);
        }

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return $this->issueToken($user, $credentials['device_name']);
        }

        // SendOTP::via() de filament-2fa solo manda correo con tipo `email`; con
        // cualquier otro (NULL, o `phone`, deshabilitado) no sale nada, así que
        // el código es el de la app autenticadora.
        $method = $user->two_factor_type === TwoFactorType::email
            ? TwoFactorType::email
            : TwoFactorType::authenticator;

        $challenge = Str::random(64);
        $expiresAt = now()->addMinutes(self::CHALLENGE_TTL_MINUTES);
        Cache::put($this->challengeKey($challenge), [
            'user_id' => $user->id,
            'device_name' => $credentials['device_name'],
            'method' => $method->value,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);

        if ($method === TwoFactorType::email) {
            // El mismo envío que hace el panel (SendTwoFactorCodeListener de filament-2fa).
            $user->notify(app(config('filament-2fa.send_otp_class') ?? SendOTP::class));
        }

        return response()->json([
            'two_factor' => true,
            'method' => $method->value,
            'challenge' => $challenge,
        ]);
    }

    public function twoFactor(Request $request): JsonResponse
    {
        $input = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['nullable', 'required_without:recovery_code', 'string'],
            'recovery_code' => ['nullable', 'required_without:code', 'string'],
        ]);

        $key = $this->challengeKey($input['challenge']);
        $claimKey = $key.':claimed';
        $failuresKey = $key.':failures';
        $ttlSeconds = self::CHALLENGE_TTL_MINUTES * 60;

        // Reclamo atómico y sin espera, antes de leer el reto o gastar un código:
        // solo una petición lo evalúa a la vez y la otra pierde ya. El reclamo se
        // suelta únicamente tras un fallo que no lo mata; canjeado o muerto, se queda.
        if (! Cache::add($claimKey, true, $ttlSeconds)) {
            return response()->json(['message' => 'El reto expiró. Vuelve a iniciar sesión.'], 422);
        }

        // Los fallos viven fuera del reto: reescribir el reto no los borra.
        $pending = Cache::get($key);
        $isAlive = is_array($pending)
            && $pending['expires_at'] > now()->getTimestamp()
            && (int) Cache::get($failuresKey, 0) < self::CHALLENGE_MAX_FAILURES;
        $user = $isAlive ? User::find($pending['user_id']) : null;

        // Si el 2FA se apagó después del login, no hay secreto ni códigos contra qué validar.
        if (! $user || ! $user->hasEnabledTwoFactorAuthentication()) {
            return response()->json(['message' => 'El reto expiró. Vuelve a iniciar sesión.'], 422);
        }

        if (! $this->passesChallenge($user, $input['code'] ?? null, $input['recovery_code'] ?? null)) {
            Cache::add($failuresKey, 0, $ttlSeconds);

            if ((int) Cache::increment($failuresKey) < self::CHALLENGE_MAX_FAILURES) {
                Cache::forget($claimKey);
            } else {
                Cache::forget($key);
            }

            return response()->json(['message' => 'Código incorrecto.'], 422);
        }

        Cache::forget($key);

        return $this->issueToken($user, $pending['device_name']);
    }

    public function logout(Request $request): Response|JsonResponse
    {
        $token = $this->personalToken($request);

        if (! $token) {
            return response()->json(['error' => 'Only personal tokens can log out'], 403);
        }

        $token->delete();

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        $token = $this->personalToken($request);

        if (! $token) {
            return response()->json(['error' => 'Only personal tokens have a user'], 403);
        }

        return response()->json([
            'user' => $this->userPayload($token->user),
            'token' => [
                'name' => $token->name,
                'abilities' => $token->abilities,
                'expires_at' => $token->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Valida como Fortify: primero el código de recuperación (que se consume),
     * luego el TOTP. El código por correo de filament-2fa es el TOTP del mismo
     * secreto, así que ambos métodos se validan igual.
     */
    private function passesChallenge(User $user, ?string $code, ?string $recoveryCode): bool
    {
        if ($recoveryCode) {
            $validRecoveryCode = collect($user->recoveryCodes())
                ->first(fn (string $stored) => hash_equals($stored, $recoveryCode));

            if ($validRecoveryCode) {
                $user->replaceRecoveryCode($validRecoveryCode);

                return true;
            }
        }

        return $code && app(TwoFactorAuthenticationProvider::class)->verify(
            Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
            $code,
        );
    }

    private function issueToken(User $user, string $deviceName): JsonResponse
    {
        ['token' => $token, 'plain_token' => $plainToken] = ApiToken::generateForUser($user, $deviceName);

        return response()->json([
            'token' => $plainToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at->toIso8601String(),
            'user' => $this->userPayload($user),
        ], 201);
    }

    private function personalToken(Request $request): ?ApiToken
    {
        $token = $request->attributes->get('api_token');

        return $token?->isPersonal() ? $token : null;
    }

    /**
     * @return array{id: int, name: string, email: string}
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ];
    }

    /**
     * Hash bcrypt de una contraseña al azar, con el costo configurado, contra el
     * que se verifica cuando el correo no existe. Se guarda en caché (por costo)
     * para no pagar un Hash::make extra en cada petición.
     */
    private function dummyPasswordHash(): string
    {
        return Cache::rememberForever(
            'api-login:dummy-password-hash:'.config('hashing.bcrypt.rounds'),
            fn (): string => Hash::make(Str::random(40)),
        );
    }

    private function challengeKey(string $challenge): string
    {
        return 'api-two-factor-challenge:'.hash('sha256', $challenge);
    }
}
