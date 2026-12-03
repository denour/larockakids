<?php

use App\Models\Contact;
use App\Models\User;

// Contrato: contactos por la API v1 (rama api/escritura).
//   GET   /api/v1/contacts[?q=]    kids:read   200
//   GET   /api/v1/contacts/{id}    kids:read   200 | 404
//   POST  /api/v1/contacts         kids:write  201 | 422
//   PATCH /api/v1/contacts/{id}    kids:write  200 | 404 | 422
// Reglas del panel: Contact::rules() (campos y límites), Contact::booted() (limpia el
// teléfono al guardar), mutators con PersonName, y la búsqueda de "Asignar existente"
// de ContactsRelationManager (nombre, apellidos o teléfono).

function contactPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Rosa',
        'last_name' => 'Pérez',
        'phone' => '6641234567',
        'international_code' => '52',
        'email' => 'rosa@example.com',
    ], $overrides);
}

// =============================================================
// GET /contacts
// =============================================================

test('GET /contacts lista los contactos con su total', function () {
    $rosa = Contact::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6641234567', 'international_code' => '52', 'email' => 'rosa@example.com']);
    $luis = Contact::factory()->create(['email' => null]);

    $response = $this->withToken(apiTokenWith(['kids:read']))->getJson('/api/v1/contacts')
        ->assertOk()
        ->assertJsonPath('total', 2);

    expect(collect($response->json('contacts'))->pluck('id')->all())->toEqualCanonicalizing([$rosa->id, $luis->id]);
    expect(collect($response->json('contacts'))->firstWhere('id', $rosa->id))->toMatchArray([
        'id' => $rosa->id,
        'first_name' => 'Rosa',
        'last_name' => 'Pérez',
        'full_name' => 'Rosa Pérez',
        'phone' => '6641234567',
        'international_code' => '52',
        'full_phone' => '+526641234567',
        'email' => 'rosa@example.com',
    ]);
    expect(collect($response->json('contacts'))->firstWhere('id', $luis->id)['email'])->toBeNull();
});

test('GET /contacts sin contactos devuelve lista vacía', function () {
    $this->withToken(apiTokenWith(['kids:read']))->getJson('/api/v1/contacts')
        ->assertOk()
        ->assertExactJson(['contacts' => [], 'total' => 0]);
});

test('GET /contacts?q= busca por nombre, apellidos o teléfono', function (string $q, array $expected) {
    $ids = [
        'mariana' => Contact::factory()->create(['first_name' => 'Mariana', 'last_name' => 'Lopez', 'phone' => '6641112222'])->id,
        'jorge' => Contact::factory()->create(['first_name' => 'Jorge', 'last_name' => 'Martinez', 'phone' => '6649998888'])->id,
        'pedro' => Contact::factory()->create(['first_name' => 'Pedro', 'last_name' => 'Ruiz', 'phone' => '5551234000'])->id,
    ];

    $response = $this->withToken(apiTokenWith(['kids:read']))
        ->getJson('/api/v1/contacts?q='.urlencode($q))
        ->assertOk()
        ->assertJsonPath('total', count($expected));

    expect(collect($response->json('contacts'))->pluck('id')->all())
        ->toEqualCanonicalizing(array_map(fn (string $name) => $ids[$name], $expected));
})->with([
    'nombre y apellido a la vez' => ['mar', ['mariana', 'jorge']],
    'solo apellido' => ['ruiz', ['pedro']],
    'teléfono parcial' => ['99988', ['jorge']],
    'sin coincidencias' => ['zzz', []],
    'q vacío lista todo' => ['', ['mariana', 'jorge', 'pedro']],
]);

// Revisión del PR #10 — búsqueda por teléfono. Contrato:
// - Si `q` trae dígitos, se comparan SOLO sus dígitos (sin espacios, guiones, paréntesis
//   ni '+') contra el teléfono guardado y contra lada + teléfono (international_code.phone).
// - Un `q` sin dígitos no busca en el teléfono (sus "dígitos" vacíos no coinciden con todo).
// - '%' y '_' son texto literal, no comodines de LIKE.
// - Nombre y apellidos se siguen buscando como antes.

/**
 * @return array<string, int>
 */
function phoneSearchContacts(): array
{
    return [
        'rosa' => Contact::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6641234567', 'international_code' => '52'])->id,
        'jorge' => Contact::factory()->create(['first_name' => 'Jorge', 'last_name' => 'Martinez', 'phone' => '6649998888', 'international_code' => '52'])->id,
        'ana' => Contact::factory()->create(['first_name' => 'Ana', 'last_name' => 'Lopez', 'phone' => '5546641230', 'international_code' => '1'])->id,
    ];
}

test('GET /contacts?q= encuentra el teléfono escrito con espacios, guiones, paréntesis o lada', function (string $q, array $expected) {
    $ids = phoneSearchContacts();

    $response = $this->withToken(apiTokenWith(['kids:read']))
        ->getJson('/api/v1/contacts?q='.urlencode($q))
        ->assertOk()
        ->assertJsonPath('total', count($expected));

    expect(collect($response->json('contacts'))->pluck('id')->all())
        ->toEqualCanonicalizing(array_map(fn (string $name) => $ids[$name], $expected));
})->with([
    'con espacio' => ['664 123', ['rosa', 'ana']],
    'con guiones' => ['664-123-4567', ['rosa']],
    'con lada y +' => ['+52 664 123 4567', ['rosa']],
    'con paréntesis' => ['(664) 999-8888', ['jorge']],
    'con lada de otro país' => ['+1 554 664', ['ana']],
    'dígitos seguidos' => ['99988', ['jorge']],
    'número que no existe' => ['664 000 0000', []],
    'por nombre' => ['rosa', ['rosa']],
    'por apellido' => ['martinez', ['jorge']],
]);

test('GET /contacts?q= trata % y _ como texto, no como comodines', function (string $q) {
    phoneSearchContacts();

    $this->withToken(apiTokenWith(['kids:read']))
        ->getJson('/api/v1/contacts?q='.urlencode($q))
        ->assertOk()
        ->assertExactJson(['contacts' => [], 'total' => 0]);
})->with([
    'solo %' => ['%'],
    'solo _' => ['_'],
    '_ en medio del teléfono' => ['664_234567'],
    '% en medio del teléfono' => ['664%4567'],
    'sin dígitos ni letras' => ['-'],
]);

// =============================================================
// GET /contacts/{id}
// =============================================================

test('GET /contacts/{id} devuelve el contacto con sus niños y parentesco', function () {
    $contact = Contact::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6641234567', 'international_code' => '52']);
    $ana = bareKid(['first_name' => 'Ana', 'last_name' => 'Pérez']);
    $luis = bareKid(['first_name' => 'Luis', 'last_name' => 'Pérez']);
    $ajeno = bareKid(['first_name' => 'Otro', 'last_name' => 'Niño']);
    $borrado = bareKid(['first_name' => 'Borrado', 'last_name' => 'Pérez']);
    $ana->contacts()->attach($contact->id, ['relationship_type' => 'parent']);
    $luis->contacts()->attach($contact->id, ['relationship_type' => 'guardian']);
    $borrado->contacts()->attach($contact->id, ['relationship_type' => 'parent']);
    $borrado->delete();
    $ajeno->contacts()->attach(Contact::factory()->create()->id, ['relationship_type' => 'parent']);

    $response = $this->withToken(apiTokenWith(['kids:read']))
        ->getJson("/api/v1/contacts/{$contact->id}")
        ->assertOk()
        ->assertJsonPath('id', $contact->id)
        ->assertJsonPath('full_name', 'Rosa Pérez')
        ->assertJsonPath('full_phone', '+526641234567');

    expect($response->json('kids'))->toEqualCanonicalizing([
        ['id' => $ana->id, 'full_name' => 'Ana Pérez', 'relationship' => 'parent'],
        ['id' => $luis->id, 'full_name' => 'Luis Pérez', 'relationship' => 'guardian'],
    ]);
});

test('GET /contacts/{id} de un contacto sin niños trae kids vacío', function () {
    $contact = Contact::factory()->create();

    $this->withToken(apiTokenWith(['kids:read']))
        ->getJson("/api/v1/contacts/{$contact->id}")
        ->assertOk()
        ->assertJsonPath('kids', []);
});

test('GET /contacts/{id} da 404 si el contacto no existe', function () {
    $contact = Contact::factory()->create();
    $token = apiTokenWith(['kids:read']);

    $this->withToken($token)->getJson("/api/v1/contacts/{$contact->id}")->assertOk();
    $this->withToken($token)->getJson('/api/v1/contacts/'.($contact->id + 1000))->assertNotFound();
});

// =============================================================
// POST /contacts
// =============================================================

test('POST /contacts crea el contacto con el teléfono limpio y el nombre normalizado', function () {
    $response = $this->withToken(apiTokenWith(['kids:write']))
        ->postJson('/api/v1/contacts', contactPayload([
            'first_name' => 'MARÍA  josé',
            'last_name' => 'de la CRUZ',
            'phone' => '+52 664-123-4567',
            'international_code' => '52',
        ]))
        ->assertCreated();

    $contact = Contact::sole();
    $response->assertJsonPath('id', $contact->id)
        ->assertJsonPath('first_name', 'María José')
        ->assertJsonPath('last_name', 'de la Cruz')
        ->assertJsonPath('full_name', 'María José de la Cruz')
        ->assertJsonPath('phone', '6641234567')
        ->assertJsonPath('international_code', '52')
        ->assertJsonPath('full_phone', '+526641234567')
        ->assertJsonPath('email', 'rosa@example.com');

    expect($contact->phone)->toBe('6641234567')
        ->and($contact->first_name)->toBe('María José')
        ->and($contact->last_name)->toBe('de la Cruz');
});

test('POST /contacts sin correo lo guarda como null', function () {
    $payload = contactPayload();
    unset($payload['email']);

    $this->withToken(apiTokenWith(['kids:write']))
        ->postJson('/api/v1/contacts', $payload)
        ->assertCreated()
        ->assertJsonPath('email', null);

    expect(Contact::sole()->email)->toBeNull();
});

test('POST /contacts acepta los máximos exactos de Contact::rules()', function () {
    $this->withToken(apiTokenWith(['kids:write']))
        ->postJson('/api/v1/contacts', contactPayload([
            'first_name' => str_repeat('a', 255),
            'last_name' => str_repeat('b', 255),
            'phone' => '+52 664 123 4567 890',
            'international_code' => '12345',
        ]))
        ->assertCreated();

    $contact = Contact::sole();
    expect($contact->international_code)->toBe('12345')
        ->and($contact->phone)->toBe('526641234567890');
});

test('POST /contacts rechaza datos inválidos con 422 y no crea nada', function (array $overrides, array $without, string $errorKey) {
    $payload = contactPayload($overrides);
    foreach ($without as $field) {
        unset($payload[$field]);
    }

    $this->withToken(apiTokenWith(['kids:write']))
        ->postJson('/api/v1/contacts', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorKey]);

    expect(Contact::count())->toBe(0);
})->with([
    'sin nombre' => [[], ['first_name'], 'first_name'],
    'sin apellidos' => [[], ['last_name'], 'last_name'],
    'sin teléfono' => [[], ['phone'], 'phone'],
    'sin código de país' => [[], ['international_code'], 'international_code'],
    'teléfono vacío' => [['phone' => ''], [], 'phone'],
    'nombre de 256' => [['first_name' => str_repeat('a', 256)], [], 'first_name'],
    'apellidos de 256' => [['last_name' => str_repeat('a', 256)], [], 'last_name'],
    'teléfono de 21' => [['phone' => '+52 664 123 4567 8901'], [], 'phone'],
    'código de país de 6' => [['international_code' => '123456'], [], 'international_code'],
    'correo inválido' => [['email' => 'rosa-arroba-example'], [], 'email'],
]);

test('POST /contacts no bloquea teléfonos repetidos, igual que el panel', function () {
    $token = apiTokenWith(['kids:write']);

    $first = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload())->assertCreated()->json('id');
    $second = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload(['first_name' => 'Rosalía']))->assertCreated()->json('id');

    expect($second)->not->toBe($first)
        ->and(Contact::where('phone', '6641234567')->count())->toBe(2);
});

// =============================================================
// PATCH /contacts/{id}
// =============================================================

test('PATCH /contacts/{id} cambia solo lo que se manda', function () {
    $contact = Contact::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6641234567', 'international_code' => '52', 'email' => 'rosa@example.com']);

    $this->withToken(apiTokenWith(['kids:write']))
        ->patchJson("/api/v1/contacts/{$contact->id}", ['email' => 'rosa.perez@example.com'])
        ->assertOk()
        ->assertJsonPath('id', $contact->id)
        ->assertJsonPath('email', 'rosa.perez@example.com')
        ->assertJsonPath('full_name', 'Rosa Pérez')
        ->assertJsonPath('phone', '6641234567');

    $contact->refresh();
    expect($contact->email)->toBe('rosa.perez@example.com')
        ->and($contact->full_name)->toBe('Rosa Pérez')
        ->and($contact->phone)->toBe('6641234567')
        ->and($contact->international_code)->toBe('52');
});

test('PATCH /contacts/{id} limpia el teléfono y normaliza el nombre nuevos', function () {
    $contact = Contact::factory()->create(['phone' => '6641234567', 'international_code' => '52']);

    $this->withToken(apiTokenWith(['kids:write']))
        ->patchJson("/api/v1/contacts/{$contact->id}", ['phone' => '52 664-000-1111', 'last_name' => 'DEL VAL'])
        ->assertOk()
        ->assertJsonPath('phone', '6640001111')
        ->assertJsonPath('full_phone', '+526640001111');

    $contact->refresh();
    expect($contact->phone)->toBe('6640001111')
        ->and($contact->last_name)->toBe('del Val');
});

// Revisión del PR #10 — el teléfono solo se vuelve a limpiar cuando cambia el teléfono.
// Cambiar la lada (u otro campo) no recorta el teléfono guardado.
test('PATCH /contacts/{id} sin phone no recorta el teléfono guardado', function (array $stored, array $payload, array $expected) {
    $contact = Contact::factory()->create(['first_name' => 'Rosa', 'phone' => '6641234567', 'international_code' => '52']);
    // Lo guardado se fija sin pasar por el modelo: es el estado de partida, no lo que se prueba.
    \Illuminate\Support\Facades\DB::table('contacts')->where('id', $contact->id)->update($stored);

    $this->withToken(apiTokenWith(['kids:write']))
        ->patchJson("/api/v1/contacts/{$contact->id}", $payload)
        ->assertOk()
        ->assertJsonPath('phone', $expected['phone'])
        ->assertJsonPath('international_code', $expected['international_code']);

    $contact->refresh();
    expect($contact->phone)->toBe($expected['phone'])
        ->and($contact->international_code)->toBe($expected['international_code']);
})->with([
    'solo la lada, que coincide con el inicio del teléfono' => [
        ['phone' => '6641234567', 'international_code' => '52'],
        ['international_code' => '66'],
        ['phone' => '6641234567', 'international_code' => '66'],
    ],
    'solo el nombre, con lada que coincide con el inicio del teléfono' => [
        ['phone' => '6641234567', 'international_code' => '66'],
        ['first_name' => 'Rosalba'],
        ['phone' => '6641234567', 'international_code' => '66'],
    ],
    'solo el correo' => [
        ['phone' => '6641234567', 'international_code' => '66'],
        ['email' => 'rosa.perez@example.com'],
        ['phone' => '6641234567', 'international_code' => '66'],
    ],
]);

test('PATCH /contacts/{id} rechaza datos inválidos con 422 y no cambia nada', function (array $payload, string $errorKey) {
    $contact = Contact::factory()->create(['first_name' => 'Rosa', 'phone' => '6641234567', 'international_code' => '52', 'email' => 'rosa@example.com']);

    $this->withToken(apiTokenWith(['kids:write']))
        ->patchJson("/api/v1/contacts/{$contact->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorKey]);

    $contact->refresh();
    expect($contact->first_name)->toBe('Rosa')
        ->and($contact->phone)->toBe('6641234567')
        ->and($contact->email)->toBe('rosa@example.com');
})->with([
    'nombre vacío' => [['first_name' => '', 'email' => 'otra@example.com'], 'first_name'],
    'teléfono null' => [['phone' => null], 'phone'],
    'teléfono de 21' => [['phone' => '+52 664 123 4567 8901'], 'phone'],
    'código de país de 6' => [['international_code' => '123456'], 'international_code'],
    'correo inválido' => [['email' => 'no-es-correo', 'first_name' => 'Otra'], 'email'],
]);

test('PATCH /contacts/{id} da 404 si el contacto no existe', function () {
    $contact = Contact::factory()->create();
    $token = apiTokenWith(['kids:write']);

    $this->withToken($token)->patchJson("/api/v1/contacts/{$contact->id}", ['first_name' => 'Rosa'])->assertOk();
    $this->withToken($token)->patchJson('/api/v1/contacts/'.($contact->id + 1000), ['first_name' => 'Rosa'])->assertNotFound();
});

// =============================================================
// Permisos
// =============================================================

test('las rutas de contactos piden su permiso', function (string $method, string $uri, string $ability, string $required) {
    $contact = Contact::factory()->create(['first_name' => 'Rosa']);

    $this->withToken(apiTokenWith([$ability]))
        ->json($method, withIds($uri, ['{contact}' => $contact->id]), contactPayload(['first_name' => 'Cambiada']))
        ->assertForbidden()
        ->assertExactJson(['error' => 'Token lacks required ability: '.$required]);

    expect(Contact::count())->toBe(1)
        ->and($contact->refresh()->first_name)->toBe('Rosa');
})->with([
    'listar con permiso de asistencias' => ['GET', '/api/v1/contacts', 'attendance:read', 'kids:read'],
    'listar con solo escritura' => ['GET', '/api/v1/contacts', 'kids:write', 'kids:read'],
    'ver con permiso de asistencias' => ['GET', '/api/v1/contacts/{contact}', 'attendance:read', 'kids:read'],
    'crear con solo lectura' => ['POST', '/api/v1/contacts', 'kids:read', 'kids:write'],
    'crear con permiso de asistencias' => ['POST', '/api/v1/contacts', 'attendance:write', 'kids:write'],
    'editar con solo lectura' => ['PATCH', '/api/v1/contacts/{contact}', 'kids:read', 'kids:write'],
]);

test('las rutas de contactos piden token', function (string $method, string $uri) {
    $contact = Contact::factory()->create();

    $this->json($method, withIds($uri, ['{contact}' => $contact->id]), contactPayload())
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
})->with([
    ['GET', '/api/v1/contacts'],
    ['GET', '/api/v1/contacts/{contact}'],
    ['POST', '/api/v1/contacts'],
    ['PATCH', '/api/v1/contacts/{contact}'],
]);

test('un token personal puede leer y escribir contactos', function () {
    $token = personalTokenFor($this, User::factory()->create());

    $id = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload())->assertCreated()->json('id');
    $this->withToken($token)->patchJson("/api/v1/contacts/{$id}", ['first_name' => 'Rosalba'])->assertOk();
    $this->withToken($token)->getJson("/api/v1/contacts/{$id}")->assertOk()->assertJsonPath('first_name', 'Rosalba');
    $this->withToken($token)->getJson('/api/v1/contacts?q=rosalba')->assertOk()->assertJsonPath('total', 1);
});

// =============================================================
// App de escritorio (offline): idempotencia de POST /contacts con client_id
// =============================================================
// Contrato (rama api/app-escritorio): client_id (UUID) opcional. Si ya existe un
// contacto con ese client_id → 200 con ese contacto, sin cambiar nada. Dos POST
// simultáneos → un 201 y un 200 con la misma fila. PATCH no acepta client_id.

test('POST /contacts con client_id crea una vez; repetirlo devuelve 200 con el mismo contacto sin cambiar nada', function () {
    $token = apiTokenWith(['kids:write']);
    $clientId = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';

    $created = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload(['client_id' => $clientId]))->assertCreated();
    $replayed = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload(['client_id' => $clientId, 'first_name' => 'Otra', 'phone' => '']))->assertOk();

    expect($replayed->json())->toEqual($created->json())
        ->and($created->json())->not->toHaveKey('client_id');
    expect(Contact::sole())->client_id->toBe($clientId)->first_name->toBe('Rosa');
});

test('POST /contacts sin client_id sigue creando contactos repetidos', function () {
    $token = apiTokenWith(['kids:write']);

    $this->withToken($token)->postJson('/api/v1/contacts', contactPayload())->assertCreated();
    $this->withToken($token)->postJson('/api/v1/contacts', contactPayload())->assertCreated();

    expect(Contact::count())->toBe(2);
});

test('POST /contacts rechaza un client_id que no es UUID', function () {
    $this->withToken(apiTokenWith(['kids:write']))
        ->postJson('/api/v1/contacts', contactPayload(['client_id' => 'no-es-uuid']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['client_id']);

    expect(Contact::count())->toBe(0);
});

test('PATCH /contacts/{id} no cambia el client_id', function () {
    $token = apiTokenWith(['kids:write']);
    $clientId = '1b4e28ba-2fa1-41d2-883f-0016d3cca427';
    $id = $this->withToken($token)->postJson('/api/v1/contacts', contactPayload(['client_id' => $clientId]))->json('id');

    $this->withToken($token)->patchJson("/api/v1/contacts/{$id}", ['client_id' => '2b4e28ba-2fa1-41d2-883f-0016d3cca427', 'first_name' => 'Elsa'])->assertOk();

    expect(Contact::find($id))->client_id->toBe($clientId)->first_name->toBe('Elsa');
    expect((new Contact)->isFillable('client_id'))->toBeFalse();
});

test('dos POST /contacts simultáneos con el mismo client_id: uno 201 y otro 200 con la misma fila', function () {
    $token = apiTokenWith(['kids:write']);
    $payload = contactPayload(['client_id' => '1b4e28ba-2fa1-41d2-883f-0016d3cca427']);

    $concurrent = runAfterClientIdLookup('contacts', fn () => $this->withToken($token)->postJson('/api/v1/contacts', $payload));
    $first = $this->withToken($token)->postJson('/api/v1/contacts', $payload);
    $second = $concurrent['response'];

    expect($second)->not->toBeNull('la segunda petición nunca corrió: POST /contacts no buscó por client_id');
    expect([$first->status(), $second->status()])->toEqualCanonicalizing([201, 200]);
    expect(Contact::count())->toBe(1)
        ->and($first->json('id'))->toBe(Contact::sole()->id)
        ->and($second->json('id'))->toBe(Contact::sole()->id);
});
