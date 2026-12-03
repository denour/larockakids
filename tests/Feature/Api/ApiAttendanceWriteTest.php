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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;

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

test('POST /attendance ignora reunión, estado, salida e IP que mande el cliente', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    // check_in ya no se ignora: se valida y se usa (ver "check_in opcional" más abajo).
    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', [
            'kid_id' => $kid->id,
            'contact_id' => $contact->id,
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
    $this->travelTo('2026-12-06 12:35:00'); // no futura y a tiempo (<= 10 min) para avisar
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
    $this->travelTo('2026-12-06 12:35:00'); // no futura y a tiempo (<= 10 min) para avisar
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

    $this->travelTo('2026-12-06 12:50:00'); // la salida no puede ser futura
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

// =============================================================
// Revisión del PR #10 — salida, estado, duplicados simultáneos y observaciones
// =============================================================
// Contrato (revisión del 2026-12-02). Hora de la app: config('app.timezone') = America/Tijuana.
//
// check_out — formatos aceptados:
//   · hora local de la app, sin zona: 'Y-m-d H:i:s' o 'Y-m-d H:i';
//   · ISO 8601 con zona ('Z' o '±HH:MM'), con o sin milisegundos (lo que manda
//     Date.prototype.toISOString(): '2026-12-06T18:50:00.000Z').
//   Un valor con zona se CONVIERTE a la hora de la app antes de guardar y de comparar.
//   Cualquier otra cosa (relativos: 'tomorrow', '+1 week', 'now', 'today 10:50', '10:50') → 422 en check_out.
// check_out — límites, ya convertido: check_in <= check_out <= ahora. Los dos bordes
//   entran; sin tolerancia (las pruebas congelan el reloj). Fuera → 422 en check_out.
// Asistencia ya cerrada (check_out no null) + check_out → 409
//   {"message": "La salida ya estaba registrada.", "attendance_id": <id>}; no sobrescribe
//   la salida, no cambia estado ni observaciones y no avisa otra vez.
// status:
//   · 'retirado' sin check_out en una abierta → 422 en check_out (la salida se registra mandando check_out).
//   · 'en_clase' | 'notificado' en una cerrada → 422 en status.
//   · check_out + 'en_clase' | 'notificado' → 422 en status (se contradicen).
//   · check_out + 'retirado' → la salida normal (200).
//   · solo observations en una cerrada → 200, sin tocar salida ni estado, sin avisar.
//   Invariante: ninguna asistencia queda 'retirado' con check_out null (el kiosco y el 409
//   deciden "sigue dentro / ya salió" por check_out).
// Todo 422 o 409 no escribe nada y no manda WhatsApp.
//
// observations (POST y PATCH): la columna es TEXT = 65535 BYTES. La regla cuenta bytes
//   UTF-8 (strlen), no caracteres: 65535 bytes entran, 65536 → 422 en observations.

// -------------------------------------------------------------
// 1. Zona horaria de check_out
// -------------------------------------------------------------

/**
 * check_out tal como quedó en la columna (hora de pared), sin pasar por el cast.
 */
function storedCheckOut(Attendance $attendance): ?string
{
    return DB::table('attendances')->where('id', $attendance->id)->value('check_out');
}

test('la app corre en hora de Tijuana', function () {
    expect(config('app.timezone'))->toBe('America/Tijuana');
});

test('PATCH /attendance/{id} guarda un check_out en UTC convertido a la hora local', function () {
    $this->travelTo('2026-12-06 12:35:00'); // salida a tiempo: <= 10 min antes de ahora
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    // 20:30 UTC = 12:30 en Tijuana (UTC-8 en diciembre).
    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => '2026-12-06T20:30:00Z'])
        ->assertOk()
        ->assertJsonPath('check_out', '2026-12-06 12:30')
        ->assertJsonPath('status', 'retirado');

    expect(storedCheckOut($attendance))->toBe('2026-12-06 12:30:00')
        ->and($attendance->refresh()->check_out->toDateTimeString())->toBe('2026-12-06 12:30:00')
        ->and($attendance->status)->toBe(AttendanceStatus::RETIRADO);
    expect(whatsAppsSent())->toBe([['526641234567', 'Salida de Ana Pérez.']]);
});

test('PATCH /attendance/{id} acepta check_out en hora local o ISO 8601 con zona y guarda la hora local', function (string $checkOut) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => $checkOut])
        ->assertOk()
        ->assertJsonPath('check_out', '2026-12-06 10:50')
        ->assertJsonPath('status', 'retirado');

    expect(storedCheckOut($attendance))->toBe('2026-12-06 10:50:00');
    expect(whatsAppsSent())->toBe([['526641234567', 'Salida de Ana Pérez.']]);
})->with([
    'local con segundos' => ['2026-12-06 10:50:00'],
    'local sin segundos' => ['2026-12-06 10:50'],
    'UTC con Z' => ['2026-12-06T18:50:00Z'],
    'UTC con milisegundos (toISOString de JS)' => ['2026-12-06T18:50:00.000Z'],
    'offset de Tijuana' => ['2026-12-06T10:50:00-08:00'],
    'offset positivo' => ['2026-12-06T19:50:00+01:00'],
]);

// -------------------------------------------------------------
// 2. Salida ya registrada
// -------------------------------------------------------------

test('PATCH /attendance/{id} con check_out en una asistencia ya cerrada responde 409 y no la cambia ni avisa', function (array $payload) {
    $this->travelTo('2026-12-06 12:45:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', [
        'check_out' => '2026-12-06 11:30:00',
        'status' => AttendanceStatus::RETIRADO,
        'observations' => 'Antes',
    ]);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", $payload)
        ->assertStatus(409)
        ->assertExactJson(['message' => 'La salida ya estaba registrada.', 'attendance_id' => $attendance->id]);

    $attendance->refresh();
    expect(storedCheckOut($attendance))->toBe('2026-12-06 11:30:00')
        ->and($attendance->status)->toBe(AttendanceStatus::RETIRADO)
        ->and($attendance->observations)->toBe('Antes');
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    'otra hora' => [['check_out' => '2026-12-06 12:30:00']],
    'la misma hora' => [['check_out' => '2026-12-06 11:30:00']],
    'otra hora, con retirado y observaciones' => [['check_out' => '2026-12-06 12:30:00', 'status' => 'retirado', 'observations' => 'Otra']],
]);

test('PATCH /attendance/{id} con solo observaciones en una asistencia cerrada sí se guarda, sin tocar la salida', function () {
    $this->travelTo('2026-12-06 12:45:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', [
        'check_out' => '2026-12-06 11:30:00',
        'status' => AttendanceStatus::RETIRADO,
    ]);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['observations' => 'Se fue con la abuela'])
        ->assertOk()
        ->assertJsonPath('observations', 'Se fue con la abuela')
        ->assertJsonPath('check_out', '2026-12-06 11:30')
        ->assertJsonPath('status', 'retirado');

    $attendance->refresh();
    expect(storedCheckOut($attendance))->toBe('2026-12-06 11:30:00')
        ->and($attendance->status)->toBe(AttendanceStatus::RETIRADO)
        ->and($attendance->observations)->toBe('Se fue con la abuela');
    Event::assertNotDispatched(WhatsAppNotification::class);
});

// -------------------------------------------------------------
// 3. Límites de check_out (ahora = 11:00, entrada = 10:40)
// -------------------------------------------------------------

test('PATCH /attendance/{id} rechaza con 422 un check_out fuera de [entrada, ahora] o relativo, y no escribe ni avisa', function (string $checkOut) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Antes']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => $checkOut, 'observations' => 'Otra'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_out']);

    $attendance->refresh();
    expect(storedCheckOut($attendance))->toBeNull()
        ->and($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and($attendance->observations)->toBe('Antes');
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    'un segundo antes de la entrada' => ['2026-12-06 10:39:59'],
    'un minuto antes de la entrada, sin segundos' => ['2026-12-06 10:39'],
    'antes de la entrada una vez convertida (01:50 local)' => ['2026-12-06T10:50:00+01:00'],
    'un segundo después de ahora' => ['2026-12-06 11:00:01'],
    'un segundo después de ahora, en UTC' => ['2026-12-06T19:00:01Z'],
    'después de ahora una vez convertida (11:50 local)' => ['2026-12-06T10:50:00-09:00'],
    'mañana' => ['2026-12-07 10:50:00'],
    'relativo tomorrow' => ['tomorrow'],
    'relativo +1 week' => ['+1 week'],
    'relativo now' => ['now'],
    'relativo today 10:50' => ['today 10:50'],
    'solo la hora' => ['10:50'],
]);

test('PATCH /attendance/{id} acepta check_out en los bordes: igual a la entrada o igual a ahora', function (string $checkOut, string $stored, bool $notified) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => $checkOut])
        ->assertOk()
        ->assertJsonPath('status', 'retirado')
        ->assertJsonPath('notified', $notified);

    expect(storedCheckOut($attendance))->toBe($stored);
    // Una salida de hace más de 10 minutos se registra sin avisar.
    expect(whatsAppsSent())->toBe($notified ? [['526641234567', 'Salida de Ana Pérez.']] : []);
})->with([
    'igual a la entrada' => ['2026-12-06 10:40:00', '2026-12-06 10:40:00', false],
    'igual a la entrada, sin segundos' => ['2026-12-06 10:40', '2026-12-06 10:40:00', false],
    'un segundo después de la entrada' => ['2026-12-06 10:40:01', '2026-12-06 10:40:01', false],
    'un segundo antes de ahora' => ['2026-12-06 10:59:59', '2026-12-06 10:59:59', true],
    'justo ahora' => ['2026-12-06 11:00:00', '2026-12-06 11:00:00', true],
    'justo ahora, en UTC' => ['2026-12-06T19:00:00Z', '2026-12-06 11:00:00', true],
]);

// -------------------------------------------------------------
// 4. Estado y salida consistentes
// -------------------------------------------------------------

test('PATCH /attendance/{id} con status retirado sin check_out responde 422 en check_out y no cambia nada', function (array $payload) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Antes']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_out']);

    $attendance->refresh();
    expect($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and(storedCheckOut($attendance))->toBeNull()
        ->and($attendance->observations)->toBe('Antes');
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    'solo estado' => [['status' => 'retirado']],
    'estado y observaciones' => [['status' => 'retirado', 'observations' => 'Otra']],
]);

test('PATCH /attendance/{id} no reabre una asistencia cerrada: en_clase o notificado es 422 en status', function (string $status) {
    $this->travelTo('2026-12-06 12:45:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', [
        'check_out' => '2026-12-06 11:30:00',
        'status' => AttendanceStatus::RETIRADO,
    ]);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => $status])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $attendance->refresh();
    expect($attendance->status)->toBe(AttendanceStatus::RETIRADO)
        ->and(storedCheckOut($attendance))->toBe('2026-12-06 11:30:00');
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with(['en_clase', 'notificado']);

test('PATCH /attendance/{id} con check_out y un estado que no es retirado responde 422 en status', function (string $status) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => '2026-12-06 10:50:00', 'status' => $status])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $attendance->refresh();
    expect($attendance->status)->toBe(AttendanceStatus::EN_CLASE)
        ->and(storedCheckOut($attendance))->toBeNull();
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with(['en_clase', 'notificado']);

test('PATCH /attendance/{id} con check_out y status retirado registra la salida normal', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => '2026-12-06 10:50:00', 'status' => 'retirado'])
        ->assertOk()
        ->assertJsonPath('check_out', '2026-12-06 10:50')
        ->assertJsonPath('status', 'retirado');

    expect(storedCheckOut($attendance))->toBe('2026-12-06 10:50:00');
    expect(whatsAppsSent())->toBe([['526641234567', 'Salida de Ana Pérez.']]);
});

test('por la API ninguna asistencia queda retirado sin salida, y el kiosco y el 409 la siguen viendo dentro', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createAssignedQr($kid, 'API-0002');
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');
    $token = attendanceToken();

    $this->withToken($token)->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => 'retirado']);
    $this->withToken($token)->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => 'notificado'])->assertOk();
    $this->withToken($token)->patchJson("/api/v1/attendance/{$attendance->id}", ['status' => 'retirado', 'observations' => 'x']);

    expect(Attendance::where('status', AttendanceStatus::RETIRADO)->whereNull('check_out')->count())->toBe(0);
    expect($attendance->refresh()->status)->toBe(AttendanceStatus::NOTIFICADO);

    $this->withToken($token)
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Ya existe registro para Ana Pérez.', 'attendance_id' => $attendance->id]);

    $result = app(AttendanceScannerService::class)->processCheckOut('API-0002', '192.168.1.50');
    expect($result['success'])->toBeTrue()
        ->and($attendance->refresh()->status)->toBe(AttendanceStatus::RETIRADO)
        ->and($attendance->check_out?->toDateTimeString())->toBe(API_SUNDAY_11AM);
});

// -------------------------------------------------------------
// 5. Dos POST /attendance simultáneos del mismo niño
// -------------------------------------------------------------
// PHPUnit no corre dos peticiones en paralelo; se simula el peor intercalado: la
// primera petición ya revisó que no hay duplicado y está por insertar (evento
// `creating` de Attendance) cuando la segunda corre completa. Luego la primera sigue.
//
// Contrato: un niño y una reunión del día → UNA fila y UN juego de avisos. Una de las
// dos responde 201 y la otra 409 {message: 'Ya existe registro para <niño>.', attendance_id}.
// attendance_id es el id de la fila ganadora, o null si la perdedora no puede conocerlo
// todavía (perdió un candado mientras la ganadora aún no inserta).
// Mecanismos válidos: Cache::lock por niño + reunión + día alrededor de revisar-y-crear
// (no bloqueante con get(), o con un block() corto), o un índice único en
// (kid_id, service, fecha de check_in) que ignore las filas borradas (soft delete),
// atrapando la violación como 409. Ver también "sí registra si la otra asistencia no es
// de esta reunión de hoy": borradas, otros días y otros niños siguen entrando.
// Sleep::fake(syncWithCarbon) es solo para que un block() no se cuelgue con el reloj congelado.

/**
 * La próxima vez que se vaya a insertar una asistencia, corre $concurrent completa en
 * ese instante (antes de que la primera termine).
 *
 * @return ArrayObject{armed: bool, response: \Illuminate\Testing\TestResponse|null}
 */
function runWhenAttendanceIsAboutToBeInserted(callable $concurrent): ArrayObject
{
    $probe = new ArrayObject(['armed' => true, 'response' => null]);

    Attendance::creating(function () use ($probe, $concurrent): void {
        if (! $probe['armed']) {
            return;
        }

        $probe['armed'] = false;
        $probe['response'] = $concurrent();
    });

    return $probe;
}

test('dos POST /attendance simultáneos del mismo niño crean una sola asistencia y un solo aviso', function () {
    Sleep::fake(syncWithCarbon: true);
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createdLastWeek($kid);
    createdLastWeek($contact);
    $token = attendanceToken();
    $payload = ['kid_id' => $kid->id, 'contact_id' => $contact->id];

    $concurrent = runWhenAttendanceIsAboutToBeInserted(fn () => $this->withToken($token)->postJson('/api/v1/attendance', $payload));
    $first = $this->withToken($token)->postJson('/api/v1/attendance', $payload);
    $second = $concurrent['response'];
    expect($second)->not->toBeNull('la segunda petición nunca corrió: la entrada no se insertó como Attendance (Eloquent)');

    expect([$first->status(), $second->status()])->toEqualCanonicalizing(
        [201, 409],
        'dos entradas simultáneas del mismo niño: debe ganar una (201) y perder la otra (409); llegaron '.$first->status().' y '.$second->status(),
    );
    expect(Attendance::count())->toBe(1);

    $attendance = Attendance::sole();
    [$winner, $loser] = $first->status() === 201 ? [$first, $second] : [$second, $first];
    $winner->assertJsonPath('id', $attendance->id);
    expect(array_keys($loser->json()))->toEqualCanonicalizing(['message', 'attendance_id'])
        ->and($loser->json('message'))->toBe('Ya existe registro para Ana Pérez.')
        ->and($loser->json('attendance_id'))->toBeIn([$attendance->id, null]);

    expect(whatsAppsSent())->toBe([['526641234567', 'Entrada de Ana Pérez.']]);
});

test('dos POST /attendance simultáneos de niños distintos entran los dos', function () {
    Sleep::fake(syncWithCarbon: true);
    ['kid' => $ana, 'contact' => $rosa] = kidWithParent();
    ['kid' => $luis, 'contact' => $elsa] = kidWithParent(['first_name' => 'Luis'], ['first_name' => 'Elsa', 'phone' => '6649990000']);
    foreach ([$ana, $rosa, $luis, $elsa] as $model) {
        createdLastWeek($model);
    }
    $token = attendanceToken();

    $concurrent = runWhenAttendanceIsAboutToBeInserted(fn () => $this->withToken($token)->postJson('/api/v1/attendance', ['kid_id' => $luis->id, 'contact_id' => $elsa->id]));
    $first = $this->withToken($token)->postJson('/api/v1/attendance', ['kid_id' => $ana->id, 'contact_id' => $rosa->id]);
    expect($concurrent['response'])->not->toBeNull('la segunda petición nunca corrió: la entrada no se insertó como Attendance (Eloquent)');

    $first->assertCreated();
    $concurrent['response']->assertCreated();
    expect(Attendance::where('kid_id', $ana->id)->count())->toBe(1)
        ->and(Attendance::where('kid_id', $luis->id)->count())->toBe(1);
    expect(whatsAppsSent())->toEqualCanonicalizing([
        ['526641234567', 'Entrada de Ana Pérez.'],
        ['526649990000', 'Entrada de Luis Pérez.'],
    ]);
});

// -------------------------------------------------------------
// 6. Observaciones: 65535 BYTES
// -------------------------------------------------------------

test('POST /attendance rechaza observaciones de más de 65535 bytes aunque tengan menos caracteres', function (string $observations) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'observations' => $observations])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['observations']);

    expect(Attendance::withTrashed()->count())->toBe(0);
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    '40000 é (80000 bytes)' => [str_repeat('é', 40000)],
    '32768 é (65536 bytes)' => [str_repeat('é', 32768)],
    '16384 emojis (65536 bytes)' => [str_repeat('😀', 16384)],
]);

test('POST /attendance acepta observaciones de exactamente 65535 bytes con acentos', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $observations = str_repeat('é', 32767).'a';

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'observations' => $observations])
        ->assertCreated();

    expect(Attendance::sole()->observations)->toBe($observations)
        ->and(strlen(Attendance::sole()->observations))->toBe(65535);
});

test('PATCH /attendance/{id} rechaza observaciones de más de 65535 bytes y no cambia nada', function (string $observations) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Antes']);

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['observations' => $observations, 'status' => 'notificado'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['observations']);

    $attendance->refresh();
    expect($attendance->observations)->toBe('Antes')
        ->and($attendance->status)->toBe(AttendanceStatus::EN_CLASE);
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    '40000 é (80000 bytes)' => [str_repeat('é', 40000)],
    '32768 é (65536 bytes)' => [str_repeat('é', 32768)],
]);

test('PATCH /attendance/{id} acepta observaciones de exactamente 65535 bytes con acentos', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');
    $observations = str_repeat('é', 32767).'a';

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['observations' => $observations])
        ->assertOk();

    expect($attendance->refresh()->observations)->toBe($observations);
});

// =============================================================
// App de escritorio (offline): entrada con hora real, avisos tardíos y GET con ids
// =============================================================
// Contrato (rama api/app-escritorio):
// - POST /attendance acepta `check_in` opcional con los mismos formatos que `check_out`
//   del PATCH (hora local 'Y-m-d H:i[:s]' o ISO 8601 con zona; relativo → 422).
//   Tiene que ser <= ahora y del mismo día que ahora (hora de la app); si no → 422 en
//   check_in. Con él, la reunión sale de su hora y el candado y el 409 usan esa reunión.
// - Evento tardío: si la entrada efectiva (POST) o la salida (PATCH) es de hace MÁS de
//   10 minutos, se registra pero no se manda WhatsApp. Justo 10 minutos sí avisa.
// - `notified` (bool) en el 201 del POST y en el 200 del PATCH: true solo si esta
//   petición mandó (o intentó mandar) avisos.
// - GET /attendance agrega kid_id, contact_id, service y observations a cada fila.

test('POST /attendance sin check_in avisa y responde notified=true', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createdLastWeek($kid);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id])
        ->assertCreated()
        ->assertJsonPath('check_in', '2026-12-06 11:00')
        ->assertJsonPath('notified', true);

    expect(whatsAppsSent())->toBe([['526641234567', 'Entrada de Ana Pérez.']]);
});

test('POST /attendance usa check_in en hora local o ISO 8601 con zona y lo guarda en hora local', function (string $checkIn) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createdLastWeek($kid);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => $checkIn])
        ->assertCreated()
        ->assertJsonPath('check_in', '2026-12-06 10:55')
        ->assertJsonPath('service', 'first')
        ->assertJsonPath('notified', true);

    expect(DB::table('attendances')->value('check_in'))->toBe('2026-12-06 10:55:00');
    expect(whatsAppsSent())->toBe([['526641234567', 'Entrada de Ana Pérez.']]);
})->with([
    'local con segundos' => ['2026-12-06 10:55:00'],
    'local sin segundos' => ['2026-12-06 10:55'],
    'UTC con Z' => ['2026-12-06T18:55:00Z'],
    'UTC con milisegundos (toISOString de JS)' => ['2026-12-06T18:55:00.000Z'],
    'offset de Tijuana' => ['2026-12-06T10:55:00-08:00'],
]);

test('POST /attendance toma la reunión de la hora de check_in, no de ahora', function () {
    $this->travelTo('2026-12-06 13:20:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 12:50:00'])
        ->assertCreated()
        ->assertJsonPath('check_in', '2026-12-06 12:50')
        ->assertJsonPath('service', 'first');

    expect(Attendance::sole()->service)->toBe(ServiceTime::First);
});

test('POST /attendance con check_in de hace más de 10 minutos registra sin avisar', function (string $checkIn, bool $notified) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent(['birth_date' => '2023-12-03']); // cumpleaños en la ventana
    createdLastWeek($kid);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => $checkIn])
        ->assertCreated()
        ->assertJsonPath('notified', $notified);

    expect(Attendance::count())->toBe(1);
    if ($notified) {
        expect(whatsAppsSent())->toHaveCount(2)
            ->and(whatsAppsSent()[0])->toBe(['526641234567', 'Entrada de Ana Pérez.']);
    } else {
        Event::assertNotDispatched(WhatsAppNotification::class);
        expect($kid->fresh()->birthday_greeted_on)->toBeNull();
    }
})->with([
    'justo 10 minutos antes' => ['2026-12-06 10:50:00', true],
    '10 minutos y 1 segundo antes' => ['2026-12-06 10:49:59', false],
    'hace una hora' => ['2026-12-06 10:00', false],
    'en la madrugada' => ['2026-12-06 00:00:00', false],
]);

test('POST /attendance tardío de una familia nueva tampoco manda la bienvenida', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 10:30'])
        ->assertCreated()
        ->assertJsonPath('notified', false);

    Event::assertNotDispatched(WhatsAppNotification::class);
});

test('POST /attendance rechaza un check_in futuro, de otro día o relativo con 422 y no crea nada', function (string $checkIn, ?string $message) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $response = $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => $checkIn])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_in']);

    if ($message) {
        $response->assertJsonValidationErrors(['check_in' => $message]);
    }

    expect(Attendance::withTrashed()->count())->toBe(0);
    Event::assertNotDispatched(WhatsAppNotification::class);
})->with([
    'un segundo después de ahora' => ['2026-12-06 11:00:01', 'La entrada no puede ser posterior a ahora.'],
    'un segundo después de ahora, en UTC' => ['2026-12-06T19:00:01Z', 'La entrada no puede ser posterior a ahora.'],
    'mañana' => ['2026-12-07 09:00:00', 'La entrada no puede ser posterior a ahora.'],
    'ayer' => ['2026-12-05 11:00:00', 'La entrada tiene que ser de hoy.'],
    'ayer una vez convertida (07:59 UTC = 23:59 local del día 5)' => ['2026-12-06T07:59:00Z', 'La entrada tiene que ser de hoy.'],
    'relativo now' => ['now', null],
    'relativo tomorrow' => ['tomorrow', null],
    'relativo -1 hour' => ['-1 hour', null],
    'solo la hora' => ['10:50', null],
    'no es fecha' => ['2026-13-45 10:00', null],
]);

test('POST /attendance acepta check_in a medianoche de hoy y justo ahora', function (string $checkIn) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => $checkIn])
        ->assertCreated();
})->with([
    'medianoche de hoy' => ['2026-12-06 00:00:00'],
    'justo ahora' => ['2026-12-06 11:00:00'],
    'justo ahora, en UTC' => ['2026-12-06T19:00:00Z'],
]);

test('POST /attendance con check_in responde 409 si ya hay asistencia en la reunión de ese check_in', function () {
    $this->travelTo('2026-12-06 13:20:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $first = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 12:50:00'])
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Ya existe registro para Ana Pérez.', 'attendance_id' => $first->id]);

    expect(Attendance::count())->toBe(1);
    Event::assertNotDispatched(WhatsAppNotification::class);
});

test('POST /attendance con check_in en otra reunión del día sí entra', function () {
    $this->travelTo('2026-12-06 13:20:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['check_out' => '2026-12-06 12:00:00', 'status' => AttendanceStatus::RETIRADO]);

    $this->withToken(attendanceToken())
        ->postJson('/api/v1/attendance', ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 13:05:00'])
        ->assertCreated()
        ->assertJsonPath('service', 'second');

    expect(Attendance::count())->toBe(2);
});

test('reintentar el mismo POST /attendance con check_in da 409 con el id de la primera', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    createdLastWeek($kid);
    $token = attendanceToken();
    $payload = ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 10:58'];

    $id = $this->withToken($token)->postJson('/api/v1/attendance', $payload)->assertCreated()->json('id');

    $this->travelTo('2026-12-06 11:30:00');
    $this->withToken($token)->postJson('/api/v1/attendance', $payload)
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Ya existe registro para Ana Pérez.', 'attendance_id' => $id]);

    expect(Attendance::count())->toBe(1);
    expect(whatsAppsSent())->toBe([['526641234567', 'Entrada de Ana Pérez.']]);
});

test('dos POST /attendance simultáneos con el mismo check_in crean una sola asistencia', function () {
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo('2026-12-06 13:20:00');
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $token = attendanceToken();
    $payload = ['kid_id' => $kid->id, 'contact_id' => $contact->id, 'check_in' => '2026-12-06 12:50:00'];

    $concurrent = runWhenAttendanceIsAboutToBeInserted(fn () => $this->withToken($token)->postJson('/api/v1/attendance', $payload));
    $first = $this->withToken($token)->postJson('/api/v1/attendance', $payload);

    expect($concurrent['response'])->not->toBeNull();
    expect([$first->status(), $concurrent['response']->status()])->toEqualCanonicalizing([201, 409]);
    expect(Attendance::count())->toBe(1)
        ->and(Attendance::sole()->service)->toBe(ServiceTime::First);
});

test('PATCH /attendance/{id} con check_out de hace más de 10 minutos registra la salida sin avisar', function (string $checkOut, bool $notified) {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:00:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['check_out' => $checkOut])
        ->assertOk()
        ->assertJsonPath('status', 'retirado')
        ->assertJsonPath('notified', $notified);

    expect($attendance->refresh()->status)->toBe(AttendanceStatus::RETIRADO)
        ->and($attendance->check_out)->not->toBeNull();
    expect(whatsAppsSent())->toBe($notified ? [['526641234567', 'Salida de Ana Pérez.']] : []);
})->with([
    'justo 10 minutos antes' => ['2026-12-06 10:50:00', true],
    'justo 10 minutos antes, en UTC' => ['2026-12-06T18:50:00Z', true],
    '10 minutos y 1 segundo antes' => ['2026-12-06 10:49:59', false],
    'hace media hora' => ['2026-12-06 10:30', false],
]);

test('PATCH /attendance/{id} sin check_out responde notified=false', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00');

    $this->withToken(attendanceToken())
        ->patchJson("/api/v1/attendance/{$attendance->id}", ['observations' => 'Nada'])
        ->assertOk()
        ->assertJsonPath('notified', false);
});

test('"Registrar Salida" del panel sigue guardando y avisando aunque la entrada sea vieja', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 08:00:00');

    app(\App\Services\AttendanceNotificationService::class)->registerExit($attendance);

    expect($attendance->refresh()->check_out->toDateTimeString())->toBe(API_SUNDAY_11AM)
        ->and($attendance->status)->toBe(AttendanceStatus::RETIRADO);
    expect(whatsAppsSent())->toBe([['526641234567', 'Salida de Ana Pérez.']]);
});

test('GET /attendance trae kid_id, contact_id, service y observations en cada fila', function () {
    ['kid' => $kid, 'contact' => $contact] = kidWithParent();
    $attendance = apiAttendanceAt($kid, $contact, '2026-12-06 10:40:00', ['observations' => 'Trae suéter']);

    $row = $this->withToken(apiTokenWith(['attendance:read']))
        ->getJson('/api/v1/attendance')
        ->assertOk()
        ->json('attendance.0');

    expect($row)->toBe([
        'id' => $attendance->id,
        'kid_id' => $kid->id,
        'kid' => 'Ana Pérez',
        'contact_id' => $contact->id,
        'contact' => 'Rosa Pérez',
        'check_in' => '2026-12-06 10:40',
        'check_out' => null,
        'status' => 'en_clase',
        'service' => 'first',
        'observations' => 'Trae suéter',
    ]);
});
