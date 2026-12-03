<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\ServiceTime;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Kid;
use App\Services\AttendanceNotificationService;
use App\Services\AttendanceScannerService;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Entradas y salidas por la API v1 (docs/API-V1.md): las mismas que el panel
 * (CreateAttendance, "Registrar Salida"), con el candado de una reunión por día
 * del kiosco.
 */
class AttendanceController extends Controller
{
    /**
     * Hora local de la app ('Y-m-d H:i[:s]') o ISO 8601 con zona ('Z' o '±HH:MM',
     * con o sin fracción de segundo). Nada relativo ('tomorrow', '10:50').
     */
    private const CHECK_OUT_FORMAT = '/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?|T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2}))$/';

    /**
     * La columna observations es TEXT: 65535 bytes, no caracteres.
     */
    private const OBSERVATIONS_MAX_BYTES = 65535;

    public function __construct(
        protected AttendanceScannerService $scannerService,
        protected AttendanceNotificationService $notificationService,
    ) {}

    /**
     * La entrada es siempre "ahora"; el cliente solo elige niño, responsable y observaciones.
     * Revisar y crear va bajo un candado por niño + reunión + día: de dos entradas
     * simultáneas del mismo niño solo una crea la fila y avisa.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kid_id' => ['required', 'integer', Rule::exists('kids', 'id')->whereNull('deleted_at')],
            'contact_id' => ['bail', 'required', 'integer', Rule::exists('contacts', 'id'), $this->linkedToKid($request)],
            'observations' => ['nullable', 'string', $this->fitsInText()],
        ]);

        $kid = Kid::findOrFail($validated['kid_id']);
        $now = now();
        $service = ServiceTime::fromHour($now->hour);
        $lock = Cache::lock("attendance:check-in:{$kid->id}:{$service->value}:{$now->toDateString()}", 10);

        try {
            $attendance = $lock->block(3, fn (): Attendance => $this->scannerService->getServiceAttendanceToday($kid, $service)
                ?? Attendance::create([
                    'kid_id' => $kid->id,
                    'contact_id' => $validated['contact_id'],
                    'check_in' => $now,
                    'status' => AttendanceStatus::EN_CLASE,
                    'service' => $service,
                    'observations' => $validated['observations'] ?? null,
                ]));
        } catch (LockTimeoutException) {
            $attendance = $this->scannerService->getServiceAttendanceToday($kid, $service);
        }

        if (! $attendance?->wasRecentlyCreated) {
            return response()->json([
                'message' => $this->scannerService->alreadyRegisteredMessage($kid, $attendance),
                'attendance_id' => $attendance?->id,
            ], 409);
        }

        $this->notificationService->notifyCheckIn($attendance);

        return response()->json($this->present($attendance), 201);
    }

    /**
     * `check_out` registra la salida (retirado) y la avisa; sin él solo se cambian
     * estado u observaciones, sin avisar. Una salida con zona se convierte a la hora
     * de la app y tiene que caer entre la entrada y ahora. Ninguna asistencia queda
     * retirado sin salida ni se reabre una cerrada.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $attendance = Attendance::findOrFail($id);

        $validated = $request->validate([
            'check_out' => ['sometimes', 'bail', 'string', 'regex:'.self::CHECK_OUT_FORMAT, 'date'],
            'status' => ['sometimes', Rule::enum(AttendanceStatus::class)],
            'observations' => ['sometimes', 'nullable', 'string', $this->fitsInText()],
        ]);

        $timezone = config('app.timezone');
        $checkOut = array_key_exists('check_out', $validated)
            ? Carbon::parse($validated['check_out'], $timezone)->setTimezone($timezone)
            : null;

        if ($checkOut && $attendance->check_out) {
            return response()->json([
                'message' => 'La salida ya estaba registrada.',
                'attendance_id' => $attendance->id,
            ], 409);
        }

        $this->ensureConsistentExit($attendance, $checkOut, AttendanceStatus::tryFrom($validated['status'] ?? ''));

        $attendance->fill(Arr::only($validated, ['status', 'observations']));

        if ($checkOut) {
            $this->notificationService->registerExit($attendance, $checkOut);
        } else {
            $attendance->save();
        }

        return response()->json($this->present($attendance));
    }

    /**
     * check_in <= salida <= ahora; 'retirado' solo junto con la salida; una
     * asistencia cerrada no vuelve a en_clase ni a notificado.
     *
     * @throws ValidationException
     */
    private function ensureConsistentExit(Attendance $attendance, ?Carbon $checkOut, ?AttendanceStatus $status): void
    {
        $errors = [];

        if ($checkOut) {
            if ($checkOut->lt($attendance->check_in) || $checkOut->gt(now())) {
                $errors['check_out'] = 'La salida tiene que estar entre la entrada y ahora.';
            }

            if ($status && $status !== AttendanceStatus::RETIRADO) {
                $errors['status'] = 'Con check_out el estado solo puede ser retirado.';
            }
        } elseif ($status === AttendanceStatus::RETIRADO && ! $attendance->check_out) {
            $errors['check_out'] = 'Para marcar la salida manda check_out.';
        } elseif ($status && $status !== AttendanceStatus::RETIRADO && $attendance->check_out) {
            $errors['status'] = 'La asistencia ya tiene salida; no se puede reabrir.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Cuenta bytes UTF-8, como la columna TEXT; 'max' contaría caracteres.
     */
    private function fitsInText(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > self::OBSERVATIONS_MAX_BYTES) {
                $fail('Las observaciones no pueden pasar de '.self::OBSERVATIONS_MAX_BYTES.' bytes.');
            }
        };
    }

    /**
     * El responsable tiene que ser uno de los contactos del niño, como en el
     * select "Responsable" del panel. Si el niño no existe ya lo reporta kid_id.
     */
    private function linkedToKid(Request $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request): void {
            $kidId = $request->input('kid_id');
            $kid = is_numeric($kidId) ? Kid::find($kidId) : null;

            if ($kid && ! $kid->contacts()->whereKey($value)->exists()) {
                $fail('El contacto no está vinculado a este niño.');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Attendance $attendance): array
    {
        return [
            'id' => $attendance->id,
            'kid_id' => $attendance->kid_id,
            'contact_id' => $attendance->contact_id,
            'check_in' => $attendance->check_in?->format('Y-m-d H:i'),
            'check_out' => $attendance->check_out?->format('Y-m-d H:i'),
            'status' => $attendance->status?->value,
            'service' => $attendance->service?->value,
            'observations' => $attendance->observations,
        ];
    }
}
