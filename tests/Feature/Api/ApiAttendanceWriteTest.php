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
// - WhatsApp igual que el panel (decisión de Nestor, 2026-12-02):
//   · crear = CreateAttendance::afterCreate(): bienvenida si el niño Y el contacto se
//     crearon hoy, si no entrada; luego BirthdayGreetingService::greetIfDue(). Todo al
//     contacto de la asistencia ($record->contact), no al contacto principal.
//   · salida = acción "Registrar Salida" del panel: mensaje de salida al contacto de la
//     asistencia. (cancelAttendance del MCP y el kiosco usan el contacto principal; la
//     API sigue al panel.)
//   · un 409 o un 422 no manda nada; un PATCH sin check_out tampoco.

const API_SUNDAY_11AM = '2026-12-06 11:00:00';

beforeEach(function () {
    $this->travelTo(API_SUNDAY_11AM);
    Event::fake([WhatsAppNotification::class]);

    // Plantillas activas: sin ellas TutorMessageService no despacha nada y las pruebas
    // de "no manda nada" pasarían aunque la API sí intentara mandar. La de cumpleaños
    // la crea una migración.
    foreach (['entry' => 'Entrada', 'welcome' => 'Bienvenida', 'exit' => 'Salida'] as $label => $name) {
        TutorMessage::create(['label' => $label, 'name' => $name, 'message' => "{$name} de [nino].", 'description' => 'Test', 'is_active' => true]);
    }
});

/**
 * Niño (sin cumpleaños cerca) con un contacto vinculado.
 *
 * @return array{kid: Kid, contact: Contact}
 */
function kidWithParent(array $kidAttributes = [], array $contactAttributes = []): array
{
    $kid = bareKid(array_merge(['first_name' => 'Ana', 'last_name' => 'Pérez', 'birth_date' => '2022-06-15'], $kidAttributes));
    $contact = Contact::factory()->create(array_merge(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6641234567', 'international_code' => '52'], $contactAttributes));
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

/**
 * Avisos de WhatsApp despachados, en orden, como [teléfono, mensaje].
 *
 * @return array<int, array{0: string, 1: string}>
 */
function whatsAppsSent(): array
{
    return Event::dispatched(WhatsAppNotification::class)
        ->map(fn (array $args) => [$args[0]->phoneNumber, $args[0]->message])
        ->values()
        ->all();
}

/**
 * La felicitación tal como la arma TutorMessageService con la plantilla de la migración.
 */
function birthdayGreetingText(string $tutor, string $kid): string
{
    $template = TutorMessage::findByLabel('birthday')->getRawOriginal('message');

    return trim(html_entity_decode(strip_tags(str_replace(['[tutor]', '[nino]'], [$tutor, $kid], $template)), ENT_QUOTES, 'UTF-8'));
}

/**
 * Marca un registro como creado antes de hoy (la bienvenida depende de created_at).
 */
function createdLastWeek(\Illuminate\Database\Eloquent\Model $model): void
{
    $model->forceFill(['created_at' => now()->subWeek()])->saveQuietly();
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

test('POST /attendance avisa como el panel: bienvenida solo si niño y contacto son de hoy', function (bool $kidIsNew, bool $contactIsNew, string $expected) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    if (! $kidIsNew) {
        createdLastWeek($kid);
    }
    if (! $contactIsNew) {
        createdLastWeek($contact);
    }

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    expect(whatsAppsSent())->toBe([['526641234567', $expected]]);
})->with([
    'niño y contacto nuevos' => [true, true, 'Bienvenida de Ana Pérez.'],
    'niño nuevo, contacto de antes' => [true, false, 'Entrada de Ana Pérez.'],
    'niño de antes, contacto nuevo' => [false, true, 'Entrada de Ana Pérez.'],
    'los dos de antes' => [false, false, 'Entrada de Ana Pérez.'],
]);

test('POST /attendance avisa al contacto de la asistencia, no al principal', function () {
    ['kid' => $kid] = kidWithParent();
    $grandma = Contact::factory()->create(['first_name' => 'Elsa', 'last_name' => 'Ruiz', 'phone' => '6649990000', 'international_code' => '52']);
    $kid->contacts()->attach($grandma->id, ['relationship_type' => 'family']);
    createdLastWeek($kid);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $grandma->id])
        ->assertCreated();

    expect(whatsAppsSent())->toBe([['526649990000', 'Entrada de Ana Pérez.']]);
});

test('POST /attendance felicita un cumpleaños reciente, después de la entrada, una sola vez', function () {
    // Cumplió el jueves 3; la entrada es el domingo 6 (ventana de 7 días).
    ['kid' => $kid, 'contact' => $contact] = kidWithParent(['birth_date' => '2023-12-03']);
    createdLastWeek($kid);
    createdLastWeek($contact);
    $token = attendanceToken();

    $this->withToken($token)
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    expect(whatsAppsSent())->toBe([
        ['526641234567', 'Entrada de Ana Pérez.'],
        ['526641234567', birthdayGreetingText('Rosa Pérez', 'Ana Pérez')],
    ]);
    expect($kid->fresh()->birthday_greeted_on?->format('Y-m-d'))->toBe('2026-12-03');

    // Segunda reunión del mismo día: entra otra vez, pero ya no se felicita.
    $this->travelTo('2026-12-06 13:10:00');
    Attendance::sole()->update(['check_out' => now(), 'status' => AttendanceStatus::RETIRADO]);
    $this->withToken($token)
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    expect(whatsAppsSent())->toHaveCount(3)
        ->and(whatsAppsSent()[2])->toBe(['526641234567', 'Entrada de Ana Pérez.']);
});

test('POST /attendance felicita solo dentro de la ventana de 7 días', function (string $birthDate, ?string $greetedOn) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent(['birth_date' => $birthDate]);
    createdLastWeek($kid);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated();

    $expected = [['526641234567', 'Entrada de Ana Pérez.']];
    if ($greetedOn) {
        $expected[] = ['526641234567', birthdayGreetingText('Rosa Pérez', 'Ana Pérez')];
    }
    expect(whatsAppsSent())->toBe($expected);
    expect($kid->fresh()->birthday_greeted_on?->format('Y-m-d'))->toBe($greetedOn);
})->with([
    'cumplió hace exactamente 7 días' => ['2023-11-29', '2026-11-29'],
    'cumplió hace 8 días' => ['2023-11-28', null],
    'cumple mañana' => ['2023-12-07', null],
]);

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
    Event::assertNotDispatched(WhatsAppNotification::class);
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
    Event::assertNotDispatched(WhatsAppNotification::class);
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
    Event::assertNotDispatched(WhatsAppNotification::class);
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

    expect(whatsAppsSent())->toBe([['526641234567', 'Salida de Ana Pérez.']]);
});

test('PATCH /attendance/{id} avisa la salida al contacto de la asistencia, como "Registrar Salida"', function () {
    ['kid' => $kid] = kidWithParent();
    $grandma = Contact::factory()->create(['first_name' => 'Elsa', 'last_name' => 'Ruiz', 'phone' => '6649990000', 'international_code' => '52']);
    $kid->contacts()->attach($grandma->id, ['relationship_type' => 'family']);
    $attendance = apiAttendanceAt($kid, $grandma, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => '2026-12-06 12:30:00'])
        ->assertOk();

    // El contacto principal (parent) es Rosa; el panel avisa a quien trajo al niño.
    expect(whatsAppsSent())->toBe([['526649990000', 'Salida de Ana Pérez.']]);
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
    Event::assertNotDispatched(WhatsAppNotification::class);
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
    Event::assertNotDispatched(WhatsAppNotification::class);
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
    Event::assertNotDispatched(WhatsAppNotification::class);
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
// GET /attendance — el responsable salía siempre como "N/A"
// =============================================================

test('GET /attendance devuelve el nombre completo del responsable', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(apiTokenWith(['attendance:read']))
        ->getJson('/api/v1/attendance')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('attendance.0.id', $attendance->id)
        ->assertJsonPath('attendance.0.kid', 'Ana Pérez')
        ->assertJsonPath('attendance.0.contact', 'Rosa Pérez');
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
        ->assertJsonPath('attendance.0.status', 'retirado')
        ->assertJsonPath('attendance.0.contact', 'Rosa Pérez');

    // Familia nueva: bienvenida al entrar (como el panel) y aviso de salida.
    expect(whatsAppsSent())->toBe([
        ['526641234567', 'Bienvenida de Ana Pérez.'],
        ['526641234567', 'Salida de Ana Pérez.'],
    ]);
});
