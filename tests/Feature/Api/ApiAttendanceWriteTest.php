<?php

use App\Enums\AttendanceStatus;
use App\Enums\ServiceTime;
use App\Events\WhatsAppNotification;
use App\Models\Attendance;
use App\Models\Contact;
use App\Models\Kid;
use App\Models\TutorMessage;
use App\Models\User;
use App\Services\AttendanceScannerService;
use App\Services\BirthdayGreetingService;
use App\Services\TutorMessageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

// Contrato: asistencias por la API v1 (rama api/escritura).
//   POST  /api/v1/attendance       attendance:write  201 | 409 | 422
//   PATCH /api/v1/attendance/{id}  attendance:write  200 | 404 | 422
// Reglas del panel y del kiosco:
// - CreateAttendance::mutateFormDataBeforeCreate(): check_in = ahora, check_out = null,
//   service = ServiceTime::fromHour(hora) (antes de las 13:00 → first).
// - status: no está en el formulario → default de la columna, 'en_clase' (igual que el
//   kiosco, que lo pone explícito). check_in_ip: el panel no lo llena; si se llenara,
//   el kiosco ya no podría marcar la salida ("dispositivo original").
// - Un niño no repite reunión el mismo día: AttendanceScannerService::getServiceAttendanceToday()
//   (abierta o ya cerrada). El panel no lo revisa; la API sigue al kiosco con 409.
// - El responsable es un contacto del niño: el select "Responsable" del panel solo
//   ofrece los contactos del niño (y el que se crea ahí se vincula como 'parent').
// - Salida = check_out + estado 'retirado' (acción "Registrar Salida", cancelAttendance).
// - La API NO manda WhatsApp al crear (decisión del contrato; ojo: el panel SÍ manda
//   entrada/bienvenida y felicitación de cumpleaños en CreateAttendance::afterCreate()).

const API_SUNDAY_11AM = '2026-12-06 11:00:00';

beforeEach(function () {
    $this->travelTo(API_SUNDAY_11AM);
    Event::fake([WhatsAppNotification::class]);

    // Plantillas activas: sin ellas TutorMessageService no despacha nada y la prueba
    // de "no manda WhatsApp" pasaría aunque la API sí intentara mandar.
    foreach (['entry' => 'Entrada', 'welcome' => 'Bienvenida', 'exit' => 'Salida'] as $label => $name) {
        TutorMessage::create(['label' => $label, 'name' => $name, 'message' => "{$name} de [nino].", 'description' => 'Test', 'is_active' => true]);
    }
});

/**
 * Niño (sin cumpleaños cerca) con un contacto vinculado.
 *
 * @return array{kid: Kid, contact: Contact}
 */
function kidWithParent(array $kidAttributes = []): array
{
    $kid = bareKid(array_merge(['first_name' => 'Ana', 'last_name' => 'Pérez', 'birth_date' => '2022-06-15'], $kidAttributes));
    $contact = Contact::factory()->create();
    $kid->contacts()->attach($contact->id, ['relationship_type' => 'parent']);

    return ['kid' => $kid, 'contact' => $contact];
}

function apiAttendanceAt(Kid $kid, Contact $contact, string $checkIn, array $attributes = []): Attendance
{
    $at = Carbon::parse($checkIn);

    return Attendance::create(array_merge([
        'kid_id' => $kid->id,
        'contact_id' => $contact->id,
        'check_in' => $at,
        'status' => AttendanceStatus::EN_CLASE,
        'service' => ServiceTime::fromHour($at->hour),
    ], $attributes));
}

function attendanceToken(): string
{
    return apiTokenWith(['attendance:write']);
}

// =============================================================
// POST /attendance
// =============================================================

test('POST /attendance registra la entrada como el panel y devuelve su id', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $response = $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'observations' => 'Trae suéter'])
        ->assertCreated();

    $attendance = Attendance::sole();
    $response->assertJsonPath('id', $attendance->id)
        ->assertJsonPath('kid_id', $kid->id)
        ->assertJsonPath('contact_id', $contact->id)
        ->assertJsonPath('check_in', '2026-12-06 11:00')
        ->assertJsonPath('check_out', null)
        ->assertJsonPath('status', 'en_clase')
        ->assertJsonPath('service', 'first')
        ->assertJsonPath('observations', 'Trae suéter');

    expect($attendance->check_in->toDateTimeString())->toBe(API_SUNDAY_11AM)
        ->and($attendance->check_out)->toBeNull()
        ->and($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and($attendance->service)->toBe(ServiceTime::First)
        ->and($attendance->check_in_ip)->toBeNull()
        ->and($attendance->observations)->toBe('Trae suéter');
});

test('POST /attendance toma la reunión de la hora de entrada', function (string $now, string $service) {
    $this->travelTo($now);
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated()
        ->assertJsonPath('service', $service);

    expect(Attendance::sole()->service->value)->toBe($service);
})->with([
    'mañana' => ['2026-12-06 08:00:00', 'first'],
    'último segundo antes de la 1' => ['2026-12-06 12:59:59', 'first'],
    'la 1 en punto' => ['2026-12-06 13:00:00', 'second'],
    'tarde' => ['2026-12-06 18:30:00', 'second'],
]);

test('POST /attendance ignora entrada, reunión, estado, salida e IP que mande el cliente', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', [
            'kid_id' => $kid->id,
            'contact_id' => $contact->id,
            'check_in' => '2020-01-01 09:00:00',
            'check_out' => '2020-01-01 10:00:00',
            'service' => 'second',
            'status' => 'retirado',
            'check_in_ip' => '10.0.0.9',
        ])
        ->assertCreated()
        ->assertJsonPath('check_in', '2026-12-06 11:00')
        ->assertJsonPath('service', 'first')
        ->assertJsonPath('status', 'en_clase');

    $attendance = Attendance::sole();
    expect($attendance->check_in->toDateTimeString())->toBe(API_SUNDAY_11AM)
        ->and($attendance->check_out)->toBeNull()
        ->and($attendance->service)->toBe(ServiceTime::First)
        ->and($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and($attendance->check_in_ip)->toBeNull();
});

test('POST /attendance no manda WhatsApp: ni entrada, ni bienvenida, ni cumpleaños', function () {
    // Niño y contacto nuevos (el panel mandaría bienvenida) con cumpleaños hace 3 días
    // (el panel felicitaría).
    ['kid' => $kid, 'contact' => $contact] = kidWithParent(['birth_date' => '2023-12-03']);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    Event::assertNotDispatched(WhatsAppNotification::class);
    expect($kid->fresh()->birthday_greeted_on)->toBeNull();

    // Control: con este mismo escenario el servicio SÍ despacharía; la aserción de
    // arriba no pasa por falta de plantillas.
    expect(app(BirthdayGreetingService::class)->recentBirthday($kid->fresh(), today()))->not->toBeNull();
    app(TutorMessageService::class)->sendEntryMessage($contact, $kid);
    Event::assertDispatched(WhatsAppNotification::class);
});

test('POST /attendance responde 409 si el niño sigue dentro de esta reunión', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $open = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Ya existe registro para Ana Pérez.', 'attendance_id' => $open->id]);

    expect(Attendance::count())->toBe(1);
    Event::assertNotDispatched(WhatsAppNotification::class);
});

test('POST /attendance responde 409 si el niño ya salió de esta reunión', function () {
    $this->travelTo('2026-12-06 14:30:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $closed = apiAttendanceAt($kid, $contact, '2026-12-06 13:05:00', [
        'check_out' => '2026-12-06 14:10:00',
        'status' => AttendanceStatus::RETIRADO,
    ]);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Ana Pérez ya asistió a 2da Reunión (1 PM).', 'attendance_id' => $closed->id]);

    expect(Attendance::count())->toBe(1);
});

test('POST /attendance sí registra si la otra asistencia no es de esta reunión de hoy', function (string $existingCheckIn, bool $trashed, bool $otherKid) {
    $this->travelTo('2026-12-06 13:05:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $owner = $otherKid ? kidWithParent(['first_name' => 'Luis']) : ['kid' => $kid, 'contact' => $contact];
    $existing = apiAttendanceAt($owner['kid'], $owner['contact'], $existingCheckIn);
    if ($trashed) {
        $existing->delete();
    }

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated()
        ->assertJsonPath('service', 'second');

    expect(Attendance::where('kid_id', $kid->id)->where('service', 'second')->whereDate('check_in', today())->count())->toBe(1);
    expect(Attendance::withTrashed()->find($existing->id)->check_out)->toBeNull();
})->with([
    'sigue dentro de la 1ra reunión' => ['2026-12-06 10:50:00', false, false],
    'misma reunión, pero el domingo pasado' => ['2026-11-29 13:10:00', false, false],
    'misma reunión hoy, pero borrada' => ['2026-12-06 13:01:00', true, false],
    'misma reunión hoy, pero de otro niño' => ['2026-12-06 13:01:00', false, true],
]);

test('POST /attendance exige que el responsable sea contacto del niño', function () {
    ['kid' => $kid] = kidWithParent();
    ['contact' => $otherParent] = kidWithParent(['first_name' => 'Luis']);
    $loose = Contact::factory()->create();
    $token = attendanceToken();

    foreach ([$otherParent, $loose] as $contact) {
        $this->withToken($token)
            ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'El contacto no está vinculado a este niño.']);
    }

    expect(Attendance::count())->toBe(0);
});

test('POST /attendance acepta cualquier contacto del niño, no solo el principal', function () {
    ['kid' => $kid] = kidWithParent();
    $grandma = Contact::factory()->create();
    $kid->contacts()->attach($grandma->id, ['relationship_type' => 'family']);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $grandma->id])
        ->assertCreated()
        ->assertJsonPath('contact_id', $grandma->id);
});

test('POST /attendance rechaza datos inválidos con 422 y no crea nada', function (array $payload, array $errorKeys) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $trashed = bareKid();
    $trashed->contacts()->attach($contact->id, ['relationship_type' => 'parent']);
    $trashed->delete();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', withIds($payload, ['{kid}' => $kid->id, '{contact}' => $contact->id, '{trashed}' => $trashed->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKeys);

    expect(Attendance::withTrashed()->count())->toBe(0);
})->with([
    'sin cuerpo' => [[], ['kid_id', 'contact_id']],
    'sin contacto' => [['kid_id' => '{kid}'], ['contact_id']],
    'niño inexistente' => [['kid_id' => 999999, 'contact_id' => '{contact}'], ['kid_id']],
    'niño borrado' => [['kid_id' => '{trashed}', 'contact_id' => '{contact}'], ['kid_id']],
    'contacto inexistente' => [['kid_id' => '{kid}', 'contact_id' => 999999], ['contact_id']],
    'observaciones de 65536' => [['kid_id' => '{kid}', 'contact_id' => '{contact}', 'observations' => str_repeat('a', 65536)], ['observations']],
]);

test('POST /attendance acepta observaciones de exactamente 65535 caracteres', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'observations' => str_repeat('a', 65535)])
        ->assertCreated();

    expect(strlen(Attendance::sole()->observations))->toBe(65535);
});

test('una asistencia creada por la API se puede cerrar desde el kiosco', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createAssignedQr($kid, 'API-0001');

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    $result = app(AttendanceScannerService::class)->processCheckOut('API-0001', '192.168.1.50');

    expect($result['success'])->toBeTrue()
        ->and(Attendance::sole()->status)->toBe(AttendanceStatus::RETIRADO);
});

// =============================================================
// PATCH /attendance/{id}
// =============================================================

test('PATCH /attendance/{id} con check_out registra la salida como retirado', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Trae suéter']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => '2026-12-06 12:30:00'])
        ->assertOk()
        ->assertJsonPath('id', $attendance->id)
        ->assertJsonPath('check_in', '2026-12-06 10:40')
        ->assertJsonPath('check_out', '2026-12-06 12:30')
        ->assertJsonPath('status', 'retirado')
        ->assertJsonPath('observations', 'Trae suéter');

    $attendance->refresh();
    expect($attendance->check_out->toDateTimeString())->toBe('2026-12-06 12:30:00')
        ->and($attendance->status)->toBe(AttendanceStatus::RETIRADO)
        ->and($attendance->check_in->toDateTimeString())->toBe('2026-12-06 10:40:00')
        ->and($attendance->observations)->toBe('Trae suéter');
});

test('PATCH /attendance/{id} con solo estado no registra salida', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => 'notificado'])
        ->assertOk()
        ->assertJsonPath('status', 'notificado')
        ->assertJsonPath('check_out', null);

    $attendance->refresh();
    expect($attendance->status)->toBe(AttendanceStatus::NOTIFICADO)
        ->and($attendance->check_out)->toBeNull();
});

test('PATCH /attendance/{id} con solo observaciones no toca estado ni salida', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Antes']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['observations' => 'Llegó con fiebre leve', 'kid_id' => 999, 'service' => 'second'])
        ->assertOk()
        ->assertJsonPath('observations', 'Llegó con fiebre leve')
        ->assertJsonPath('status', 'en_clase')
        ->assertJsonPath('check_out', null);

    $attendance->refresh();
    expect($attendance->observations)->toBe('Llegó con fiebre leve')
        ->and($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and($attendance->check_out)->toBeNull()
        ->and($attendance->kid_id)->toBe($kid->id)
        ->and($attendance->service)->toBe(ServiceTime::First);
});

test('PATCH /attendance/{id} rechaza datos inválidos con 422 y no cambia nada', function (array $payload, string $errorKey) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Antes']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorKey]);

    $attendance->refresh();
    expect($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and($attendance->check_out)->toBeNull()
        ->and($attendance->observations)->toBe('Antes');
})->with([
    'estado fuera del enum' => [['status' => 'perdido', 'observations' => 'Otra'], 'status'],
    'salida que no es fecha' => [['check_out' => 'al rato'], 'check_out'],
    'observaciones de 65536' => [['observations' => str_repeat('a', 65536), 'status' => 'notificado'], 'observations'],
]);

test('PATCH /attendance/{id} da 404 si la asistencia no existe o está borrada', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');
    $trashed = apiAttendanceAt($kid, $contact, '2026-11-29 10:40:00');
    $trashed->delete();
    $token = attendanceToken();

    $this->withToken($token)->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => 'notificado'])->assertOk();

    $this->withToken($token)->patchJson('/api/v1/attendance/'.($trashed->id + 1000), ['status' => 'notificado'])->assertNotFound();
    $this->withToken($token)->patchJson("/api/v1/attendance/{$trashed->id}", ['status' => 'notificado'])->assertNotFound();
});

// =============================================================
// Permisos
// =============================================================

test('las rutas de asistencia piden attendance:write', function (string $method, string $uri, string $ability) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-11-29 10:40:00');

    $this->withToken(apiTokenWith([$ability]))
        ->json($method, withIds($uri, ['{attendance}' => $attendance->id]), [
            'kid_id' => $kid->id,
            'contact_id' => $contact->id,
            'check_out' => '2026-11-29 12:00:00',
        ])
        ->assertForbidden()
        ->assertExactJson(['error' => 'Token lacks required ability: attendance:write']);

    expect(Attendance::count())->toBe(1)
        ->and($attendance->refresh()->check_out)->toBeNull();
})->with([
    'crear con solo lectura de asistencias' => ['POST', '/api/v1/attendance', 'attendance:read'],
    'crear con permiso de niños' => ['POST', '/api/v1/attendance', 'kids:write'],
    'editar con solo lectura de asistencias' => ['PATCH', '/api/v1/attendance/{attendance}', 'attendance:read'],
    'editar con permiso de niños' => ['PATCH', '/api/v1/attendance/{attendance}', 'kids:write'],
]);

test('las rutas de asistencia piden token', function (string $method, string $uri) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-11-29 10:40:00');

    $this->json($method, withIds($uri, ['{attendance}' => $attendance->id]), ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
})->with([
    ['POST', '/api/v1/attendance'],
    ['PATCH', '/api/v1/attendance/{attendance}'],
]);

// =============================================================
// Encadenado: contacto → niño → asistencia → salida, con los ids de cada respuesta
// =============================================================

test('un token personal registra a una familia nueva de punta a punta', function () {
    $token = personalTokenFor($this, User::factory()->create());

    $contactId = $this->withToken($token)->postJson('/api/v1/contacts', [
        'first_name' => 'rosa', 'last_name' => 'pérez', 'phone' => '664 123 4567', 'international_code' => '52',
    ])->assertCreated()->json('id');

    $kidId = $this->withToken($token)->postJson('/api/v1/kids', [
        'first_name' => 'ana', 'last_name' => 'pérez', 'birth_date' => '2022-06-15', 'gender' => 'female',
        'contacts' => [['contact_id' => $contactId, 'relationship_type' => 'parent']],
    ])->assertCreated()->json('id');

    $attendanceId = $this->withToken($token)->postJson('/api/v1/attendance', [
        'kid_id' => $kidId, 'contact_id' => $contactId,
    ])->assertCreated()->json('id');

    $this->withToken($token)->patchJson("/api/v1/attendance/{$attendanceId}", ['check_out' => '2026-12-06 12:45:00'])
        ->assertOk()
        ->assertJsonPath('status', 'retirado');

    $this->withToken($token)->getJson("/api/v1/attendance?kid_id={$kidId}")
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('attendance.0.id', $attendanceId)
        ->assertJsonPath('attendance.0.kid', 'Ana Pérez')
        ->assertJsonPath('attendance.0.status', 'retirado');

    Event::assertNotDispatched(WhatsAppNotification::class);
});
