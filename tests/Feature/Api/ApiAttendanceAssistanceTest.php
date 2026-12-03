<?php

use App\Enums\AttendanceStatus;
use App\Enums\ServiceTime;
use App\Events\WhatsAppNotification;
use App\Models\Attendance;
use App\Models\Contact;
use App\Models\TutorMessage;
use Illuminate\Support\Facades\Event;

// Contrato: botón "Avisar" de la app de escritorio.
//   POST /api/v1/attendance/{id}/assistance  attendance:write  200 | 404 | 409 | 429
// Igual que la acción "Notificar" del panel (AttendanceResource): manda el mensaje de
// asistencia al contacto de la asistencia y suma uno a assistance_requests; sin
// plantilla de asistencia activa no manda ni cuenta. Además: nada si el niño ya salió,
// y un aviso por asistencia cada 30 s. El evento está falso: nunca sale un WhatsApp.

beforeEach(function () {
    $this->travelTo('2026-12-06 11:00:00');
    Event::fake([WhatsAppNotification::class]);

    TutorMessage::create(['label' => 'assistance', 'name' => 'Asistencia', 'message' => '[tutor], [nino] necesita asistencia.', 'description' => 'Test', 'is_active' => true]);
});

function assistanceAttendance(array $attributes = []): Attendance
{
    $kid = bareKid(['first_name' => 'Sofía', 'last_name' => 'Castro', 'birth_date' => '2022-06-15']);
    $contact = Contact::factory()->create(['first_name' => 'Laura', 'last_name' => 'Castro', 'phone' => '6641234567', 'international_code' => '52']);
    $kid->contacts()->attach($contact->id, ['relationship_type' => 'parent']);

    return Attendance::create(array_merge([
        'kid_id' => $kid->id,
        'contact_id' => $contact->id,
        'check_in' => now()->subMinutes(20),
        'status' => AttendanceStatus::EN_CLASE,
        'service' => ServiceTime::First,
    ], $attributes));
}

function assistancePhonesSent(): array
{
    return Event::dispatched(WhatsAppNotification::class)
        ->map(fn (array $args) => [$args[0]->phoneNumber, $args[0]->message])
        ->values()
        ->all();
}

test('POST /attendance/{id}/assistance avisa al contacto y cuenta la petición', function () {
    $attendance = assistanceAttendance();

    $this->withToken(apiTokenWith(['attendance:write']))
        ->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertOk()
        ->assertExactJson([
            'id' => $attendance->id,
            'kid_id' => $attendance->kid_id,
            'contact_id' => $attendance->contact_id,
            'check_in' => '2026-12-06 10:40',
            'check_out' => null,
            'status' => 'en_clase',
            'service' => 'first',
            'observations' => null,
            'assistance_requests' => 1,
            'contact' => 'Laura Castro',
        ]);

    expect($attendance->refresh()->assistance_requests)->toBe(1)
        ->and(assistancePhonesSent())->toBe([['526641234567', 'Laura Castro, Sofía Castro necesita asistencia.']]);
});

test('POST /attendance/{id}/assistance vuelve a avisar pasados 30 segundos y sigue contando', function () {
    $attendance = assistanceAttendance();
    $token = apiTokenWith(['attendance:write']);

    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")->assertOk();
    $this->travel(31)->seconds();
    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertOk()
        ->assertJsonPath('assistance_requests', 2);

    expect(assistancePhonesSent())->toHaveCount(2);
});

test('POST /attendance/{id}/assistance repetido antes de 30 segundos responde 429 sin avisar ni contar', function () {
    $attendance = assistanceAttendance();
    $token = apiTokenWith(['attendance:write']);

    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")->assertOk();
    $this->travel(10)->seconds();

    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertStatus(429)
        ->assertHeader('Retry-After', '20')
        ->assertExactJson([
            'message' => 'Ya se avisó al tutor hace un momento; espera antes de volver a avisar.',
            'retry_after' => 20,
        ]);

    expect($attendance->refresh()->assistance_requests)->toBe(1)
        ->and(assistancePhonesSent())->toHaveCount(1);
});

test('POST /attendance/{id}/assistance limita por asistencia, no a todas', function () {
    $first = assistanceAttendance();
    $second = assistanceAttendance();
    $token = apiTokenWith(['attendance:write']);

    $this->withToken($token)->postJson("/api/v1/attendance/{$first->id}/assistance")->assertOk();
    $this->withToken($token)->postJson("/api/v1/attendance/{$second->id}/assistance")->assertOk();

    expect(assistancePhonesSent())->toHaveCount(2);
});

test('POST /attendance/{id}/assistance responde 409 si el niño ya salió, sin avisar ni contar', function () {
    $attendance = assistanceAttendance([
        'check_out' => now()->subMinutes(5),
        'status' => AttendanceStatus::RETIRADO,
    ]);

    $this->withToken(apiTokenWith(['attendance:write']))
        ->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Sofía Castro ya salió; no se puede avisar.']);

    expect($attendance->refresh()->assistance_requests)->toBe(0)
        ->and(assistancePhonesSent())->toBe([]);
});

test('POST /attendance/{id}/assistance responde 409 sin mensaje de asistencia activo, sin contar', function () {
    TutorMessage::where('label', 'assistance')->update(['is_active' => false]);
    $attendance = assistanceAttendance();

    $this->withToken(apiTokenWith(['attendance:write']))
        ->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertStatus(409)
        ->assertExactJson(['message' => 'No hay mensaje de asistencia activo. Actívalo en Mensajes al Tutor.']);

    expect($attendance->refresh()->assistance_requests)->toBe(0)
        ->and(assistancePhonesSent())->toBe([]);
});

test('un 409 por mensaje inactivo no gasta la espera: al activarlo sí avisa', function () {
    TutorMessage::where('label', 'assistance')->update(['is_active' => false]);
    $attendance = assistanceAttendance();
    $token = apiTokenWith(['attendance:write']);

    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")->assertStatus(409);
    TutorMessage::where('label', 'assistance')->update(['is_active' => true]);
    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")->assertOk();

    expect($attendance->refresh()->assistance_requests)->toBe(1);
});

test('POST /attendance/{id}/assistance da 404 si la asistencia no existe o está borrada', function () {
    $attendance = assistanceAttendance();
    $attendance->delete();
    $token = apiTokenWith(['attendance:write']);

    $this->withToken($token)->postJson("/api/v1/attendance/{$attendance->id}/assistance")->assertNotFound();
    $this->withToken($token)->postJson('/api/v1/attendance/999999/assistance')->assertNotFound();

    expect(assistancePhonesSent())->toBe([]);
});

test('POST /attendance/{id}/assistance pide attendance:write', function (string $ability) {
    $attendance = assistanceAttendance();

    $this->withToken(apiTokenWith([$ability]))
        ->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertForbidden()
        ->assertExactJson(['error' => 'Token lacks required ability: attendance:write']);

    expect($attendance->refresh()->assistance_requests)->toBe(0)
        ->and(assistancePhonesSent())->toBe([]);
})->with(['attendance:read', 'kids:write']);

test('POST /attendance/{id}/assistance pide token', function () {
    $attendance = assistanceAttendance();

    $this->postJson("/api/v1/attendance/{$attendance->id}/assistance")
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);

    expect(assistancePhonesSent())->toBe([]);
});
