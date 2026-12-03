<?php

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\ServiceTime;
use App\Enums\TutorMessageType;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Kid;
use App\Models\TutorMessage;
use App\Services\AttendanceNotificationService;
use App\Services\AttendanceScannerService;
use App\Services\TutorMessageService;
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
     * check_in y check_out: hora local de la app ('Y-m-d H:i[:s]') o ISO 8601 con zona
     * ('Z' o '±HH:MM', con o sin fracción de segundo). Nada relativo ('tomorrow', '10:50').
     */
    private const DATE_TIME_FORMAT = '/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?|T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2}))$/';

    /**
     * La columna observations es TEXT: 65535 bytes, no caracteres.
     */
    private const OBSERVATIONS_MAX_BYTES = 65535;

    /**
     * Segundos entre dos avisos de asistencia de la misma asistencia: un doble toque
     * en "Avisar" no le manda dos WhatsApp al tutor.
     */
    private const ASSISTANCE_COOLDOWN_SECONDS = 30;

    public function __construct(
        protected AttendanceScannerService $scannerService,
        protected AttendanceNotificationService $notificationService,
    ) {}

    /**
     * La entrada es "ahora", o `check_in` si la app la capturó antes (sin conexión):
     * tiene que ser de hoy y no futura. Revisar y crear va bajo un candado por niño +
     * reunión + día de la entrada: de dos entradas simultáneas del mismo niño solo una
     * crea la fila y avisa. Una entrada de hace más de LATE_EVENT_MINUTES no avisa.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kid_id' => ['required', 'integer', Rule::exists('kids', 'id')->whereNull('deleted_at')],
            'contact_id' => ['bail', 'required', 'integer', Rule::exists('contacts', 'id'), $this->linkedToKid($request)],
            'observations' => ['nullable', 'string', $this->fitsInText()],
            'check_in' => ['sometimes', 'nullable', 'bail', 'string', 'regex:'.self::DATE_TIME_FORMAT, 'date'],
        ]);

        $kid = Kid::findOrFail($validated['kid_id']);
        $now = now();
        $checkIn = isset($validated['check_in']) ? $this->parseAppTime($validated['check_in']) : $now;
        $this->ensureValidCheckIn($checkIn, $now);

        $service = ServiceTime::fromHour($checkIn->hour);
        $lock = Cache::lock("attendance:check-in:{$kid->id}:{$service->value}:{$checkIn->toDateString()}", 10);

        try {
            $attendance = $lock->block(3, fn (): Attendance => $this->scannerService->getServiceAttendanceToday($kid, $service)
                ?? Attendance::create([
                    'kid_id' => $kid->id,
                    'contact_id' => $validated['contact_id'],
                    'check_in' => $checkIn,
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

        $notified = ! $this->notificationService->isLate($checkIn);

        if ($notified) {
            $this->notificationService->notifyCheckIn($attendance);
        }

        return response()->json([...$this->present($attendance), 'notified' => $notified], 201);
    }

    /**
     * `check_out` registra la salida (retirado) y la avisa, salvo que sea de hace más
     * de LATE_EVENT_MINUTES; sin él solo se cambian estado u observaciones, sin avisar. Una salida con zona se convierte a la hora
     * de la app y tiene que caer entre la entrada y ahora. Ninguna asistencia queda
     * retirado sin salida ni se reabre una cerrada.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $attendance = Attendance::findOrFail($id);

        $validated = $request->validate([
            'check_out' => ['sometimes', 'bail', 'string', 'regex:'.self::DATE_TIME_FORMAT, 'date'],
            'status' => ['sometimes', Rule::enum(AttendanceStatus::class)],
            'observations' => ['sometimes', 'nullable', 'string', $this->fitsInText()],
        ]);

        $checkOut = array_key_exists('check_out', $validated)
            ? $this->parseAppTime($validated['check_out'])
            : null;

        if ($checkOut && $attendance->check_out) {
            return response()->json([
                'message' => 'La salida ya estaba registrada.',
                'attendance_id' => $attendance->id,
            ], 409);
        }

        $this->ensureConsistentExit($attendance, $checkOut, AttendanceStatus::tryFrom($validated['status'] ?? ''));

        $attendance->fill(Arr::only($validated, ['status', 'observations']));

        $notified = false;

        if ($checkOut) {
            $this->notificationService->recordExit($attendance, $checkOut);
            $notified = ! $this->notificationService->isLate($checkOut);

            if ($notified) {
                $this->notificationService->notifyExit($attendance);
            }
        } else {
            $attendance->save();
        }

        return response()->json([...$this->present($attendance), 'notified' => $notified]);
    }

    /**
     * El botón "Avisar" de la app: lo mismo que "Notificar" del panel. Manda el
     * mensaje de asistencia al contacto de la asistencia y lo cuenta en
     * assistance_requests. No avisa si el niño ya salió ni si el mensaje de asistencia
     * está inactivo (como el panel, se revisa antes para no contar algo que no salió).
     * Un aviso por asistencia cada ASSISTANCE_COOLDOWN_SECONDS; el resto es 429.
     */
    public function assistance(int $id): JsonResponse
    {
        $attendance = Attendance::with(['kid', 'contact'])->findOrFail($id);
        $kid = $attendance->kid;
        $contact = $attendance->contact;

        if ($attendance->check_out) {
            return response()->json(['message' => "{$kid?->full_name} ya salió; no se puede avisar."], 409);
        }

        if (! $kid || ! $contact) {
            return response()->json(['message' => 'La asistencia no tiene niño o contacto; no se puede avisar.'], 409);
        }

        if (! TutorMessage::findByLabel(TutorMessageType::ASSISTANCE->value)) {
            return response()->json(['message' => 'No hay mensaje de asistencia activo. Actívalo en Mensajes al Tutor.'], 409);
        }

        // Cache::add es atómico: de dos toques simultáneos solo uno guarda la clave y avisa.
        $key = "attendance:assistance:{$attendance->id}";
        $availableAt = now()->addSeconds(self::ASSISTANCE_COOLDOWN_SECONDS)->getTimestamp();

        if (! Cache::add($key, $availableAt, self::ASSISTANCE_COOLDOWN_SECONDS)) {
            $retryAfter = max(1, (int) Cache::get($key, $availableAt) - now()->getTimestamp());

            return response()->json([
                'message' => 'Ya se avisó al tutor hace un momento; espera antes de volver a avisar.',
                'retry_after' => $retryAfter,
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        app(TutorMessageService::class)->sendAssistanceMessage($contact, $kid);
        $attendance->recordAssistanceRequest();

        return response()->json([...$this->present($attendance), 'contact' => $contact->full_name]);
    }

    /**
     * Un valor con zona se convierte a la hora de la app; sin zona ya es hora de la app.
     */
    private function parseAppTime(string $value): Carbon
    {
        $timezone = config('app.timezone');

        return Carbon::parse($value, $timezone)->setTimezone($timezone);
    }

    /**
     * La entrada capturada por la app: no futura y del mismo día que ahora (hora de la app).
     *
     * @throws ValidationException
     */
    private function ensureValidCheckIn(Carbon $checkIn, Carbon $now): void
    {
        if ($checkIn->gt($now)) {
            throw ValidationException::withMessages(['check_in' => 'La entrada no puede ser posterior a ahora.']);
        }

        if ($checkIn->toDateString() !== $now->toDateString()) {
            throw ValidationException::withMessages(['check_in' => 'La entrada tiene que ser de hoy.']);
        }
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
            'assistance_requests' => (int) $attendance->assistance_requests,
        ];
    }
}
