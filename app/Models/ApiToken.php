<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiToken extends Model
{
    use MassPrunable;

    /**
     * Permisos que puede llevar un token. Cada ruta de la API y el servidor MCP
     * exigen uno; '*' los cubre todos.
     *
     * @var array<string, string>
     */
    public const ABILITIES = [
        '*' => 'Full Access',
        'kids:read' => 'Read Kids',
        'kids:write' => 'Edit Kids',
        'attendance:read' => 'Read Attendance',
        'attendance:write' => 'Attendance MCP (check-in/out, notify tutors)',
        'export' => 'Export Data',
    ];

    /**
     * Días que vive un token personal (el que se crea al hacer login en la API).
     */
    public const PERSONAL_TOKEN_DAYS = 30;

    protected $fillable = ['name', 'token', 'abilities', 'expires_at'];

    protected $casts = [
        'abilities' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected $hidden = ['token'];

    public static function generate(string $name, ?array $abilities = ['*'], ?\DateTime $expiresAt = null): array
    {
        $plainToken = Str::random(48);

        $token = static::create([
            'name' => $name,
            'token' => hash('sha256', $plainToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        return ['token' => $token, 'plain_token' => $plainToken];
    }

    /**
     * Token personal de un usuario, creado al iniciar sesión desde la API. Lleva
     * acceso total porque hoy todo usuario del panel es administrador.
     *
     * @return array{token: static, plain_token: string}
     */
    public static function generateForUser(User $user, string $deviceName): array
    {
        $plainToken = Str::random(48);

        $token = new static([
            'name' => $deviceName,
            'token' => hash('sha256', $plainToken),
            'abilities' => ['*'],
            'expires_at' => now()->addDays(static::PERSONAL_TOKEN_DAYS),
        ]);
        $token->user()->associate($user);
        $token->save();

        return ['token' => $token, 'plain_token' => $plainToken];
    }

    public static function findByPlainToken(string $plainToken): ?static
    {
        return static::where('token', hash('sha256', $plainToken))->first();
    }

    /**
     * Dueño de un token personal; los tokens de app (creados en el panel) no tienen.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPersonal(): bool
    {
        return $this->user_id !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    /**
     * `model:prune` borra los tokens personales vencidos (misma regla que
     * isExpired()). Los de app nunca se borran solos.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::whereNotNull('user_id')->where('expires_at', '<', now());
    }

    public function hasAbility(string $ability): bool
    {
        return in_array('*', $this->abilities ?? []) || in_array($ability, $this->abilities ?? []);
    }

    public function markAsUsed(): void
    {
        $this->forceFill(['last_used_at' => now()])->save();
    }
}
