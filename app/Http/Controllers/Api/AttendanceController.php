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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Entradas y salidas por la API v1 (docs/API-V1.md): las mismas que el panel
 * (CreateAttendance, "Registrar Salida"), con el candado de una reunión por día
 * del kiosco.
 */
class AttendanceController extends Controller
{
    public function __construct(
        protected AttendanceScannerService $scannerService,
        protected AttendanceNotificationService $notificationService,
    ) {}

    /**
     * La entrada es siempre "ahora"; el cliente solo elige niño, responsable y observaciones.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kid_id' => ['required', 'integer', Rule::exists('kids', 'id')->whereNull('deleted_at')],
            'contact_id' => ['bail', 'required', 'integer', Rule::exists('contacts', 'id'), $this->linkedToKid($request)],
            'observations' => ['nullable', 'string', 'max:65535'],
        ]);

        $kid = Kid::findOrFail($validated['kid_id']);
        $now = now();
        $service = ServiceTime::fromHour($now->hour);

        if ($existing = $this->scannerService->getServiceAttendanceToday($kid, $service)) {
            return response()->json([
                'message' => $this->scannerService->alreadyRegisteredMessage($kid, $existing),
                'attendance_id' => $existing->id,
            ], 409);
        }

        $attendance = Attendance::create([
            'kid_id' => $kid->id,
            'contact_id' => $validated['contact_id'],
            'check_in' => $now,
            'status' => AttendanceStatus::EN_CLASE,
            'service' => $service,
            'observations' => $validated['observations'] ?? null,
        ]);

        $this->notificationService->notifyCheckIn($attendance);

        return response()->json($this->present($attendance), 201);
    }

    /**
     * `check_out` registra la salida (retirado) y la avisa; sin él solo se cambian
     * estado u observaciones, sin avisar.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $attendance = Attendance::findOrFail($id);

        $validated = $request->validate([
            'check_out' => ['sometimes', 'date'],
            'status' => ['sometimes', Rule::enum(AttendanceStatus::class)],
            'observations' => ['sometimes', 'nullable', 'string', 'max:65535'],
        ]);

        $attendance->fill(Arr::only($validated, ['status', 'observations']));

        if (array_key_exists('check_out', $validated)) {
            $this->notificationService->registerExit($attendance, Carbon::parse($validated['check_out']));
        } else {
            $attendance->save();
        }

        return response()->json($this->present($attendance));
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
