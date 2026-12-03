<?php

use App\Models\Allergy;
use App\Models\Contact;
use App\Models\Kid;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// Contrato: la API deja de ser solo lectura (rama api/escritura). Niños:
//   GET   /api/v1/kids/{id}                     kids:read   200 | 404
//   POST  /api/v1/kids                          kids:write  201 | 422
//   PATCH /api/v1/kids/{id}                     kids:write  200 | 404 | 422
//   PUT   /api/v1/kids/{kid}/contacts/{contact} kids:write  200 | 404 | 422
// Las reglas son las del panel: KidResource::form() (campos, requeridos, máx. 255,
// género male|female), los mutators de Kid (PersonName) y ContactsRelationManager
// (parentesco = llaves de Contact::RELATIONSHIP_TYPES, "Asignar existente").

function kidPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Ana',
        'last_name' => 'Pérez',
        'birth_date' => '2022-03-15',
        'gender' => 'female',
    ], $overrides);
}

function kidsWriteToken(): string
{
    return apiTokenWith(['kids:write']);
}

// =============================================================
// GET /kids/{id}
// =============================================================

test('GET /kids/{id} devuelve el niño con la misma forma que el listado', function () {
    $kid = bareKid(['first_name' => 'Ian', 'last_name' => 'Rivera', 'birth_date' => '2021-05-10', 'gender' => 'male']);
    $contact = Contact::factory()->create(['first_name' => 'Laura', 'last_name' => 'Rivera', 'phone' => '6641112222', 'international_code' => '52']);
    $kid->contacts()->attach($contact->id, ['relationship_type' => 'guardian']);
    $kid->allergies()->attach(Allergy::factory()->create(['name' => 'Nuez'])->id);
    $token = apiTokenWith(['kids:read']);

    $item = $this->withToken($token)->getJson("/api/v1/kids/{$kid->id}")->assertOk();

    $item->assertJsonPath('id', $kid->id)
        ->assertJsonPath('full_name', 'Ian Rivera')
        ->assertJsonPath('birth_date', '2021-05-10')
        ->assertJsonPath('gender', 'male')
        ->assertJsonPath('allergies', ['Nuez'])
        ->assertJsonPath('contacts', [['name' => 'Laura Rivera', 'phone' => '+526641112222', 'relationship' => 'guardian']]);

    $listed = $this->withToken($token)->getJson('/api/v1/kids')->assertOk()->json('kids.0');
    expect($item->json())->toEqual($listed);
});

test('GET /kids/{id} da 404 si el niño no existe o está borrado', function () {
    $kid = bareKid();
    $trashed = bareKid();
    $trashed->delete();
    $token = apiTokenWith(['kids:read']);

    // La ruta existe: el 404 de abajo es del recurso, no de la ruta.
    $this->withToken($token)->getJson("/api/v1/kids/{$kid->id}")->assertOk();

    $this->withToken($token)->getJson('/api/v1/kids/'.($kid->id + 1000))->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/kids/{$trashed->id}")->assertNotFound();
});

// =============================================================
// POST /kids
// =============================================================

test('POST /kids crea el niño, normaliza el nombre y devuelve su id', function () {
    $response = $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', kidPayload(['first_name' => '  JUAN   pablo ', 'last_name' => 'de la GARZA', 'gender' => 'male']))
        ->assertCreated();

    $kid = Kid::sole();
    $response->assertJsonPath('id', $kid->id)
        ->assertJsonPath('full_name', 'Juan Pablo de la Garza')
        ->assertJsonPath('birth_date', '2022-03-15')
        ->assertJsonPath('gender', 'male')
        ->assertJsonPath('allergies', [])
        ->assertJsonPath('contacts', []);

    expect($kid->first_name)->toBe('Juan Pablo')
        ->and($kid->last_name)->toBe('de la Garza')
        ->and($kid->birth_date->format('Y-m-d'))->toBe('2022-03-15')
        ->and($kid->medical_notes)->toBeNull()
        ->and((bool) $kid->is_active)->toBeTrue();
});

test('POST /kids guarda notas médicas e is_active=false', function () {
    $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', kidPayload(['medical_notes' => 'Asma leve', 'is_active' => false]))
        ->assertCreated();

    $kid = Kid::sole();
    expect($kid->medical_notes)->toBe('Asma leve')
        ->and((bool) $kid->is_active)->toBeFalse();
});

test('POST /kids vincula alergias existentes y contactos con su parentesco', function () {
    $nuez = Allergy::factory()->create(['name' => 'Nuez']);
    $lactosa = Allergy::factory()->create(['name' => 'Lactosa']);
    $mama = Contact::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Pérez', 'phone' => '6640000001', 'international_code' => '52']);
    $tia = Contact::factory()->create(['first_name' => 'Elsa', 'last_name' => 'Pérez', 'phone' => '6640000002', 'international_code' => '52']);

    $response = $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', kidPayload([
            'allergies' => [$nuez->id, $lactosa->id],
            'contacts' => [
                ['contact_id' => $mama->id, 'relationship_type' => 'parent'],
                ['contact_id' => $tia->id, 'relationship_type' => 'family'],
            ],
        ]))
        ->assertCreated();

    $kid = Kid::sole();
    expect($kid->allergies->pluck('id')->all())->toEqualCanonicalizing([$nuez->id, $lactosa->id]);
    expect($kid->contacts->mapWithKeys(fn (Contact $c) => [$c->id => $c->pivot->relationship_type])->all())
        ->toEqualCanonicalizing([$mama->id => 'parent', $tia->id => 'family']);

    expect($response->json('allergies'))->toEqualCanonicalizing(['Nuez', 'Lactosa']);
    expect($response->json('contacts'))->toEqualCanonicalizing([
        ['name' => 'Rosa Pérez', 'phone' => '+526640000001', 'relationship' => 'parent'],
        ['name' => 'Elsa Pérez', 'phone' => '+526640000002', 'relationship' => 'family'],
    ]);
});

test('POST /kids acepta cada parentesco del panel', function (string $relationship) {
    $contact = Contact::factory()->create();

    $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', kidPayload(['contacts' => [['contact_id' => $contact->id, 'relationship_type' => $relationship]]]))
        ->assertCreated();

    expect(DB::table('contact_kid')->where('contact_id', $contact->id)->value('relationship_type'))->toBe($relationship);
})->with(array_keys(Contact::RELATIONSHIP_TYPES));

test('POST /kids acepta nombres y notas médicas de exactamente 255 caracteres', function () {
    $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', kidPayload([
            'first_name' => str_repeat('a', 255),
            'last_name' => str_repeat('b', 255),
            'medical_notes' => str_repeat('c', 255),
        ]))
        ->assertCreated();

    expect(mb_strlen(Kid::sole()->first_name))->toBe(255);
});

test('POST /kids rechaza datos inválidos con 422 y no crea nada', function (array $overrides, array $without, string $errorKey) {
    $contact = Contact::factory()->create();
    $payload = withIds(kidPayload($overrides), ['{contact}' => $contact->id]);
    foreach ($without as $field) {
        unset($payload[$field]);
    }

    $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorKey]);

    expect(Kid::count())->toBe(0);
})->with([
    'sin nombre' => [[], ['first_name'], 'first_name'],
    'sin apellidos' => [[], ['last_name'], 'last_name'],
    'sin fecha de nacimiento' => [[], ['birth_date'], 'birth_date'],
    'sin género' => [[], ['gender'], 'gender'],
    'nombre vacío' => [['first_name' => ''], [], 'first_name'],
    'género fuera de male|female' => [['gender' => 'other'], [], 'gender'],
    'fecha que no es fecha' => [['birth_date' => 'el martes'], [], 'birth_date'],
    'nombre de 256' => [['first_name' => str_repeat('a', 256)], [], 'first_name'],
    'apellidos de 256' => [['last_name' => str_repeat('a', 256)], [], 'last_name'],
    'notas médicas de 256 (columna varchar 255)' => [['medical_notes' => str_repeat('a', 256)], [], 'medical_notes'],
    'is_active no booleano' => [['is_active' => 'quizá'], [], 'is_active'],
    'alergias que no es lista' => [['allergies' => 'nuez'], [], 'allergies'],
    'alergia inexistente' => [['allergies' => [999999]], [], 'allergies.0'],
    'contacto inexistente' => [['contacts' => [['contact_id' => 999999, 'relationship_type' => 'parent']]], [], 'contacts.0.contact_id'],
    'parentesco fuera del mapa' => [['contacts' => [['contact_id' => '{contact}', 'relationship_type' => 'tío']]], [], 'contacts.0.relationship_type'],
    'contacto sin parentesco' => [['contacts' => [['contact_id' => '{contact}']]], [], 'contacts.0.relationship_type'],
]);

test('POST /kids sin cuerpo marca los cuatro requeridos', function () {
    $this->withToken(kidsWriteToken())
        ->postJson('/api/v1/kids', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['first_name', 'last_name', 'birth_date', 'gender']);
});

test('POST /kids no bloquea nombres repetidos, igual que CreateKid del panel', function () {
    $token = kidsWriteToken();

    $first = $this->withToken($token)->postJson('/api/v1/kids', kidPayload())->assertCreated()->json('id');
    $second = $this->withToken($token)->postJson('/api/v1/kids', kidPayload())->assertCreated()->json('id');

    expect($second)->not->toBe($first)
        ->and(Kid::count())->toBe(2);
});

// =============================================================
// PATCH /kids/{id}
// =============================================================

test('PATCH /kids/{id} cambia solo lo que se manda', function () {
    $kid = bareKid(['first_name' => 'Ana', 'last_name' => 'Pérez', 'birth_date' => '2022-03-15', 'gender' => 'female', 'medical_notes' => 'Asma']);
    $contact = Contact::factory()->create();
    $kid->contacts()->attach($contact->id, ['relationship_type' => 'parent']);
    $allergy = Allergy::factory()->create();
    $kid->allergies()->attach($allergy->id);

    $this->withToken(kidsWriteToken())
        ->patchJson("/api/v1/kids/{$kid->id}", ['last_name' => 'corrales DEL rio'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('id', $kid->id)
        ->assertJsonPath('full_name', 'Ana Corrales del Rio')
        ->assertJsonPath('gender', 'female')
        ->assertJsonPath('birth_date', '2022-03-15')
        ->assertJsonPath('contacts.0.relationship', 'parent');

    $kid->refresh();
    expect($kid->first_name)->toBe('Ana')
        ->and($kid->last_name)->toBe('Corrales del Rio')
        ->and($kid->medical_notes)->toBe('Asma')
        ->and($kid->contacts()->pluck('contacts.id')->all())->toBe([$contact->id])
        ->and($kid->allergies()->pluck('allergies.id')->all())->toBe([$allergy->id]);
});

test('PATCH /kids/{id} con solo género conserva la respuesta de antes', function () {
    $kid = bareKid(['first_name' => 'Abby', 'last_name' => 'Campa', 'gender' => 'male']);

    $this->withToken(kidsWriteToken())
        ->patchJson("/api/v1/kids/{$kid->id}", ['gender' => 'female'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('id', $kid->id)
        ->assertJsonPath('full_name', 'Abby Campa')
        ->assertJsonPath('gender', 'female');

    expect($kid->refresh()->gender)->toBe('female');
});

test('PATCH /kids/{id} actualiza fecha, notas e is_active', function () {
    $kid = bareKid(['birth_date' => '2022-03-15', 'is_active' => true]);

    $this->withToken(kidsWriteToken())
        ->patchJson("/api/v1/kids/{$kid->id}", ['birth_date' => '2021-01-31', 'medical_notes' => 'Usa inhalador', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('birth_date', '2021-01-31');

    $kid->refresh();
    expect($kid->birth_date->format('Y-m-d'))->toBe('2021-01-31')
        ->and($kid->medical_notes)->toBe('Usa inhalador')
        ->and((bool) $kid->is_active)->toBeFalse();
});

test('PATCH /kids/{id} con alergias reemplaza la lista; con [] la vacía', function () {
    $kid = bareKid();
    $nuez = Allergy::factory()->create();
    $lactosa = Allergy::factory()->create();
    $kid->allergies()->attach($nuez->id);
    $token = kidsWriteToken();

    $this->withToken($token)->patchJson("/api/v1/kids/{$kid->id}", ['allergies' => [$lactosa->id]])->assertOk();
    expect($kid->allergies()->pluck('allergies.id')->all())->toBe([$lactosa->id]);

    $this->withToken($token)->patchJson("/api/v1/kids/{$kid->id}", ['allergies' => []])
        ->assertOk()
        ->assertJsonPath('allergies', []);
    expect($kid->allergies()->count())->toBe(0);
});

test('PATCH /kids/{id} con contactos reemplaza la lista y sus parentescos', function () {
    $kid = bareKid();
    $before = Contact::factory()->create();
    $after = Contact::factory()->create();
    $kid->contacts()->attach($before->id, ['relationship_type' => 'parent']);

    $this->withToken(kidsWriteToken())
        ->patchJson("/api/v1/kids/{$kid->id}", ['contacts' => [['contact_id' => $after->id, 'relationship_type' => 'guardian']]])
        ->assertOk();

    expect($kid->contacts()->get()->mapWithKeys(fn (Contact $c) => [$c->id => $c->pivot->relationship_type])->all())
        ->toBe([$after->id => 'guardian']);
});

test('PATCH /kids/{id} rechaza datos inválidos con 422 y no cambia nada', function (array $payload, string $errorKey) {
    $kid = bareKid(['first_name' => 'Ana', 'last_name' => 'Pérez', 'birth_date' => '2022-03-15', 'gender' => 'female']);

    $this->withToken(kidsWriteToken())
        ->patchJson("/api/v1/kids/{$kid->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorKey]);

    $kid->refresh();
    expect($kid->full_name)->toBe('Ana Pérez')
        ->and($kid->gender)->toBe('female')
        ->and($kid->birth_date->format('Y-m-d'))->toBe('2022-03-15');
})->with([
    'nombre vacío' => [['first_name' => '', 'gender' => 'male'], 'first_name'],
    'apellidos null' => [['last_name' => null], 'last_name'],
    'fecha null' => [['birth_date' => null], 'birth_date'],
    'género inválido' => [['gender' => 'x', 'first_name' => 'Otra'], 'gender'],
    'nombre de 256' => [['first_name' => str_repeat('a', 256)], 'first_name'],
    'alergia inexistente' => [['allergies' => [999999]], 'allergies.0'],
    'contacto inexistente' => [['contacts' => [['contact_id' => 999999, 'relationship_type' => 'parent']]], 'contacts.0.contact_id'],
]);

test('PATCH /kids/{id} da 404 si el niño no existe o está borrado', function () {
    $trashed = bareKid();
    $trashed->delete();
    $token = kidsWriteToken();

    $this->withToken($token)->patchJson('/api/v1/kids/'.($trashed->id + 1000), ['gender' => 'male'])->assertNotFound();
    $this->withToken($token)->patchJson("/api/v1/kids/{$trashed->id}", ['gender' => 'male'])->assertNotFound();
});

// =============================================================
// PUT /kids/{kid}/contacts/{contact} — "Asignar existente" del panel
// =============================================================

test('PUT /kids/{kid}/contacts/{contact} vincula el contacto con su parentesco', function () {
    $kid = bareKid();
    $contact = Contact::factory()->create();

    $this->withToken(kidsWriteToken())
        ->putJson("/api/v1/kids/{$kid->id}/contacts/{$contact->id}", ['relationship_type' => 'friend of parent'])
        ->assertOk()
        ->assertExactJson(['kid_id' => $kid->id, 'contact_id' => $contact->id, 'relationship_type' => 'friend of parent']);

    expect(DB::table('contact_kid')->where(['kid_id' => $kid->id, 'contact_id' => $contact->id])->pluck('relationship_type')->all())
        ->toBe(['friend of parent']);
});

test('PUT del vínculo es idempotente, cambia el parentesco y no toca los otros contactos', function () {
    $kid = bareKid();
    $other = Contact::factory()->create();
    $contact = Contact::factory()->create();
    $kid->contacts()->attach($other->id, ['relationship_type' => 'parent']);
    $token = kidsWriteToken();
    $uri = "/api/v1/kids/{$kid->id}/contacts/{$contact->id}";

    $this->withToken($token)->putJson($uri, ['relationship_type' => 'family'])->assertOk();
    $this->withToken($token)->putJson($uri, ['relationship_type' => 'family'])->assertOk();
    $this->withToken($token)->putJson($uri, ['relationship_type' => 'guardian'])
        ->assertOk()
        ->assertJsonPath('relationship_type', 'guardian');

    expect(DB::table('contact_kid')->where(['kid_id' => $kid->id, 'contact_id' => $contact->id])->pluck('relationship_type')->all())
        ->toBe(['guardian']);
    expect(DB::table('contact_kid')->where(['kid_id' => $kid->id, 'contact_id' => $other->id])->value('relationship_type'))
        ->toBe('parent');
});

test('PUT del vínculo exige un parentesco del mapa', function (array $payload) {
    $kid = bareKid();
    $contact = Contact::factory()->create();

    $this->withToken(kidsWriteToken())
        ->putJson("/api/v1/kids/{$kid->id}/contacts/{$contact->id}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['relationship_type']);

    expect(DB::table('contact_kid')->count())->toBe(0);
})->with([
    'sin parentesco' => [[]],
    'parentesco fuera del mapa' => [['relationship_type' => 'tío']],
    'etiqueta en vez de llave' => [['relationship_type' => 'Padre/Madre']],
]);

test('PUT del vínculo da 404 si falta el niño o el contacto', function () {
    $kid = bareKid();
    $trashed = bareKid();
    $trashed->delete();
    $contact = Contact::factory()->create();
    $token = kidsWriteToken();
    $body = ['relationship_type' => 'parent'];

    $this->withToken($token)->putJson("/api/v1/kids/{$kid->id}/contacts/{$contact->id}", $body)->assertOk();

    $this->withToken($token)->putJson('/api/v1/kids/'.($kid->id + 1000)."/contacts/{$contact->id}", $body)->assertNotFound();
    $this->withToken($token)->putJson("/api/v1/kids/{$kid->id}/contacts/".($contact->id + 1000), $body)->assertNotFound();
    $this->withToken($token)->putJson("/api/v1/kids/{$trashed->id}/contacts/{$contact->id}", $body)->assertNotFound();
});

// =============================================================
// Permisos
// =============================================================

test('las rutas de niños piden su permiso', function (string $method, string $uri, string $ability, string $required) {
    $kid = bareKid(['gender' => 'male']);
    $contact = Contact::factory()->create();
    $body = kidPayload(['relationship_type' => 'parent']);

    $this->withToken(apiTokenWith([$ability]))
        ->json($method, withIds($uri, ['{kid}' => $kid->id, '{contact}' => $contact->id]), $body)
        ->assertForbidden()
        ->assertExactJson(['error' => 'Token lacks required ability: '.$required]);

    expect(Kid::count())->toBe(1)
        ->and($kid->refresh()->gender)->toBe('male')
        ->and(DB::table('contact_kid')->count())->toBe(0);
})->with([
    'ver niño con permiso de asistencias' => ['GET', '/api/v1/kids/{kid}', 'attendance:read', 'kids:read'],
    'ver niño con solo escritura' => ['GET', '/api/v1/kids/{kid}', 'kids:write', 'kids:read'],
    'crear niño con solo lectura' => ['POST', '/api/v1/kids', 'kids:read', 'kids:write'],
    'crear niño con permiso de asistencias' => ['POST', '/api/v1/kids', 'attendance:write', 'kids:write'],
    'editar niño con permiso de asistencias' => ['PATCH', '/api/v1/kids/{kid}', 'attendance:write', 'kids:write'],
    'vincular contacto con solo lectura' => ['PUT', '/api/v1/kids/{kid}/contacts/{contact}', 'kids:read', 'kids:write'],
]);

test('las rutas nuevas de niños piden token', function (string $method, string $uri) {
    $kid = bareKid();
    $contact = Contact::factory()->create();

    $this->json($method, withIds($uri, ['{kid}' => $kid->id, '{contact}' => $contact->id]), kidPayload())
        ->assertUnauthorized()
        ->assertExactJson(['error' => 'No API token provided']);
})->with([
    ['GET', '/api/v1/kids/{kid}'],
    ['POST', '/api/v1/kids'],
    ['PUT', '/api/v1/kids/{kid}/contacts/{contact}'],
]);

test('un token personal puede leer y escribir niños', function () {
    $token = personalTokenFor($this, User::factory()->create());
    $contact = Contact::factory()->create();

    $id = $this->withToken($token)->postJson('/api/v1/kids', kidPayload())->assertCreated()->json('id');
    $this->withToken($token)->putJson("/api/v1/kids/{$id}/contacts/{$contact->id}", ['relationship_type' => 'parent'])->assertOk();
    $this->withToken($token)->patchJson("/api/v1/kids/{$id}", ['first_name' => 'Ana Sofía'])->assertOk();
    $this->withToken($token)->getJson("/api/v1/kids/{$id}")
        ->assertOk()
        ->assertJsonPath('full_name', 'Ana Sofía Pérez')
        ->assertJsonPath('contacts.0.relationship', 'parent');
});
