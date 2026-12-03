<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Kid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Niños por la API v1 (docs/API-V1.md). Mismas reglas que el panel:
 * KidResource::form() y ContactsRelationManager.
 */
class KidController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Kid::with(['contacts', 'allergies']);

        if ($request->has('age_min')) {
            $query->whereRaw('TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) >= ?', [$request->age_min]);
        }

        if ($request->has('age_max')) {
            $query->whereRaw('TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) <= ?', [$request->age_max]);
        }

        if ($request->has('gender')) {
            $query->where('gender', $request->gender);
        }

        $kids = $query->get()->map(fn (Kid $kid): array => $this->present($kid));

        return response()->json(['kids' => $kids, 'total' => $kids->count()]);
    }

    public function show(int $id): JsonResponse
    {
        $kid = Kid::with(['contacts', 'allergies'])->findOrFail($id);

        return response()->json($this->present($kid));
    }

    /**
     * Con `client_id` (UUID de la app de escritorio) es idempotente: si ya hay un niño
     * con ese client_id se devuelve tal cual (200), sin validar ni cambiar nada. Dos
     * POST simultáneos chocan en el índice único y el que pierde devuelve el del otro.
     */
    public function store(Request $request): JsonResponse
    {
        $clientId = $request->validate(['client_id' => ['nullable', 'string', 'uuid']])['client_id'] ?? null;

        if ($clientId && ($existing = $this->findByClientId($clientId))) {
            return $this->alreadyCreated($existing);
        }

        $validated = $request->validate($this->rules(partial: false));

        try {
            $kid = DB::transaction(function () use ($validated, $clientId): Kid {
                $kid = new Kid(Arr::except($validated, ['allergies', 'contacts']));
                $kid->client_id = $clientId;
                $kid->save();
                $this->syncRelations($kid, $validated);

                return $kid;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $clientId ? $this->findByClientId($clientId) : null;

            if (! $existing) {
                throw $exception;
            }

            return $this->alreadyCreated($existing);
        }

        return response()->json($this->present($kid->load(['contacts', 'allergies'])), 201);
    }

    /**
     * Cambia solo lo que se manda; `allergies` y `contacts`, si llegan, reemplazan la lista.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $kid = Kid::findOrFail($id);
        $validated = $request->validate($this->rules(partial: true));

        DB::transaction(function () use ($kid, $validated): void {
            $kid->update(Arr::except($validated, ['allergies', 'contacts']));
            $this->syncRelations($kid, $validated);
        });

        return response()->json(['success' => true, ...$this->present($kid->load(['contacts', 'allergies']))]);
    }

    /**
     * "Asignar existente" del panel: vincula el contacto o le cambia el parentesco.
     */
    public function linkContact(Request $request, int $kidId, int $contactId): JsonResponse
    {
        $kid = Kid::findOrFail($kidId);
        $contact = Contact::findOrFail($contactId);

        $validated = $request->validate([
            'relationship_type' => ['required', 'string', Rule::in(array_keys(Contact::RELATIONSHIP_TYPES))],
        ]);

        $kid->contacts()->syncWithoutDetaching([
            $contact->id => ['relationship_type' => $validated['relationship_type']],
        ]);

        return response()->json([
            'kid_id' => $kid->id,
            'contact_id' => $contact->id,
            'relationship_type' => $validated['relationship_type'],
        ]);
    }

    private function findByClientId(string $clientId): ?Kid
    {
        return Kid::withTrashed()->where('client_id', $clientId)->first();
    }

    /**
     * Respuesta a un POST repetido: el niño que ya se creó con ese client_id, o 409
     * si se borró (GET /kids/{id} ya no lo devuelve).
     */
    private function alreadyCreated(Kid $kid): JsonResponse
    {
        if ($kid->trashed()) {
            return response()->json([
                'message' => 'Ese client_id es de un niño que fue borrado.',
                'kid_id' => $kid->id,
            ], 409);
        }

        return response()->json($this->present($kid->load(['contacts', 'allergies'])));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(bool $partial): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'first_name' => [...$required, 'string', 'max:255'],
            'last_name' => [...$required, 'string', 'max:255'],
            'birth_date' => [...$required, 'date'],
            'gender' => [...$required, Rule::in(['male', 'female'])],
            'medical_notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'allergies' => ['sometimes', 'array'],
            'allergies.*' => ['integer', Rule::exists('allergies', 'id')],
            'contacts' => ['sometimes', 'array'],
            'contacts.*' => ['array'],
            'contacts.*.contact_id' => ['required', 'integer', 'distinct', Rule::exists('contacts', 'id')],
            'contacts.*.relationship_type' => ['required', 'string', Rule::in(array_keys(Contact::RELATIONSHIP_TYPES))],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncRelations(Kid $kid, array $validated): void
    {
        if (array_key_exists('allergies', $validated)) {
            $kid->allergies()->sync($validated['allergies']);
        }

        if (array_key_exists('contacts', $validated)) {
            $kid->contacts()->sync(collect($validated['contacts'])->mapWithKeys(fn (array $link): array => [
                $link['contact_id'] => ['relationship_type' => $link['relationship_type']],
            ])->all());
        }
    }

    /**
     * Forma de un niño en la API: la misma en el listado, el detalle y las escrituras.
     *
     * @return array<string, mixed>
     */
    private function present(Kid $kid): array
    {
        return [
            'id' => $kid->id,
            'first_name' => $kid->first_name,
            'last_name' => $kid->last_name,
            'full_name' => $kid->full_name,
            'age' => $kid->age,
            'gender' => $kid->gender,
            'birth_date' => $kid->birth_date->format('Y-m-d'),
            'allergies' => $kid->allergies->pluck('name'),
            'contacts' => $kid->contacts->map(fn (Contact $contact): array => [
                'id' => $contact->id,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'name' => $contact->full_name,
                'international_code' => $contact->international_code,
                'phone' => $contact->full_phone,
                'relationship' => $contact->pivot->relationship_type,
            ]),
        ];
    }
}
