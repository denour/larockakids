<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use Carbon\CarbonInterface;

/**
 * Entrada y salida tal como las hace el panel (CreateAttendance y "Registrar
 * Salida"), compartidas con la API v1 para que avisen lo mismo y al mismo
 * contacto: el de la asistencia, no el principal del niño.
 */
class AttendanceNotificationService
{
    /**
     * Una entrada o salida de hace más de estos minutos (capturada después, p. ej. por
     * la app de escritorio al reconectarse) se registra pero ya no se avisa.
     */
    public const LATE_EVENT_MINUTES = 10;

    public function __construct(
        protected TutorMessageService $tutorMessageService,
        protected BirthdayGreetingService $birthdayGreetingService,
    ) {}

    /**
     * Avisa una entrada recién creada: bienvenida si el niño y el contacto se
     * registraron hoy, si no entrada; después, la felicitación si toca.
     */
    public function notifyCheckIn(Attendance $attendance): void
    {
        $kid = $attendance->kid;
        $contact = $attendance->contact;

        if (! $kid || ! $contact) {
            return;
        }

        if ($kid->created_at->isToday() && $contact->created_at->isToday()) {
            $this->tutorMessageService->sendWelcomeMessage($contact, $kid);
        } else {
            $this->tutorMessageService->sendEntryMessage($contact, $kid);
        }

        $this->birthdayGreetingService->greetIfDue($kid, $contact);
    }

    /**
     * Registra la salida (retirado) y la avisa al contacto de la asistencia.
     * Guarda también cualquier otro cambio pendiente del registro.
     */
    public function registerExit(Attendance $attendance, ?CarbonInterface $checkOut = null): void
    {
        $this->recordExit($attendance, $checkOut);
        $this->notifyExit($attendance);
    }

    /**
     * Guarda la salida (retirado) sin avisar, junto con cualquier otro cambio
     * pendiente del registro.
     */
    public function recordExit(Attendance $attendance, ?CarbonInterface $checkOut = null): void
    {
        $attendance->update([
            'check_out' => $checkOut ?? now(),
            'status' => AttendanceStatus::RETIRADO,
        ]);
    }

    /**
     * Manda el mensaje de salida al contacto de la asistencia.
     */
    public function notifyExit(Attendance $attendance): void
    {
        if ($attendance->contact && $attendance->kid) {
            $this->tutorMessageService->sendExitMessage($attendance->contact, $attendance->kid);
        }
    }

    /**
     * Si un evento a esta hora ya es tardío para avisar: más de LATE_EVENT_MINUTES
     * antes de ahora. Justo en el límite todavía se avisa.
     */
    public function isLate(CarbonInterface $at): bool
    {
        return $at->lt(now()->subMinutes(self::LATE_EVENT_MINUTES));
    }
}
