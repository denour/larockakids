<?php

namespace App\Providers;

use App\Services\WhatsAppService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(WhatsAppService::class, function ($app) {
            return new WhatsAppService();
        });
    }

    /**
     * Límites del login de la API (docs/API-V1-AUTH.md). Son propios porque el
     * `two-factor` de Fortify lee la sesión, que la API no tiene. Cuenta todo
     * intento, también los exitosos.
     */
    public function boot(): void
    {
        RateLimiter::for('api-login', function (Request $request) {
            // Corre antes de la validación: un email que no es texto (arreglo u
            // objeto) no se convierte a string; la validación lo rechaza con 422.
            $email = $request->input('email');
            $email = is_string($email) ? Str::transliterate(Str::lower($email)) : '';

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('api-two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });
    }

    // El listener App\Listeners\SendTutorNotification se registra SOLO por
    // autodescubrimiento: Laravel escanea app/Listeners y encuentra su
    // handle(WhatsAppNotification). NO lo registres aquí con Event::listen():
    // duplica el registro y cada aviso al tutor sale DOS veces.
}
