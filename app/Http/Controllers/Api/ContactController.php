<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Kid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Contactos por la API v1 (docs/API-V1.md). Validan con Contact::rules() y el
 * modelo limpia el teléfono y normaliza el nombre al guardar, como en el panel.
 */
class ContactController extends Controller
{
    /**
     * `q` busca en nombre, apellidos o teléfono, como "Asignar existente" del panel.
     * '%' y '_' son texto; en el teléfono solo cuentan los dígitos de `q`, con o sin lada.
     */
    public function index(Request $request): JsonResponse
    {
        $contacts = Contact::query()
            ->when($request->filled('q'), function (Builder $query) use ($request): void {
                $q = (string) $request->string('q')->trim();
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
                $digits = preg_replace('/\D/', '', $q);
                $fullPhone = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
                    ? 'concat(international_code, phone)'
                    : '(international_code || phone)';

                $query->where(fn (Builder $query) => $query
                    ->whereRaw("first_name like ? escape '!'", [$term])
                    ->orWhereRaw("last_name like ? escape '!'", [$term])
                    ->when($digits !== '', fn (Builder $query) => $query
                        ->orWhere('phone', 'like', '%'.$digits.'%')
                        ->orWhereRaw($fullPhone.' like ?', ['%'.$digits.'%'])));
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Contact $contact): array => $this->present($contact));

        return response()->json(['contacts' => $contacts, 'total' => $contacts->count()]);
    }

    public function show(int $id): JsonResponse
    {
        $contact = Contact::with('kids')->findOrFail($id);

        return response()->json([
            ...$this->present($contact),
            'kids' => $contact->kids->map(fn (Kid $kid): array => [
                'id' => $kid->id,
                'full_name' => $kid->full_name,
                'relationship' => $kid->pivot->relationship_type,
            ]),
        ]);
    }

    /**
     * Con `client_id` (UUID de la app de escritorio) es idempotente: si ya hay un
     * contacto con ese client_id se devuelve tal cual (200), sin validar ni cambiar
     * nada. Dos POST simultáneos chocan en el índice único y el que pierde devuelve
     * el del otro.
     */
    public function store(Request $request): JsonResponse
    {
        $clientId = $request->validate(['client_id' => ['nullable', 'string', 'uuid']])['client_id'] ?? null;

        if ($clientId && ($existing = Contact::firstWhere('client_id', $clientId))) {
            return response()->json($this->present($existing));
        }

        $contact = new Contact($request->validate(Contact::rules()));
        $contact->client_id = $clientId;

        try {
            DB::transaction(fn () => $contact->save());
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $clientId ? Contact::firstWhere('client_id', $clientId) : null;

            if (! $existing) {
                throw $exception;
            }

            return response()->json($this->present($existing));
        }

        return response()->json($this->present($contact), 201);
    }

    /**
     * Cambia solo lo que se manda, con las mismas reglas que al crear.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $contact = Contact::findOrFail($id);

        $rules = array_map(fn (string $rule): string => 'sometimes|'.$rule, Contact::rules());
        $contact->update($request->validate($rules));

        return response()->json($this->present($contact));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Contact $contact): array
    {
        return [
            'id' => $contact->id,
            'first_name' => $contact->first_name,
            'last_name' => $contact->last_name,
            'full_name' => $contact->full_name,
            'phone' => $contact->phone,
            'international_code' => $contact->international_code,
            'full_phone' => $contact->full_phone,
            'email' => $contact->email,
        ];
    }
}
