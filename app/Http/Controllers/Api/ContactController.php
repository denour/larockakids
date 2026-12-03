<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Kid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Contactos por la API v1 (docs/API-V1.md). Validan con Contact::rules() y el
 * modelo limpia el teléfono y normaliza el nombre al guardar, como en el panel.
 */
class ContactController extends Controller
{
    /**
     * `q` busca en nombre, apellidos o teléfono, como "Asignar existente" del panel.
     */
    public function index(Request $request): JsonResponse
    {
        $contacts = Contact::query()
            ->when($request->filled('q'), function (Builder $query) use ($request): void {
                $term = '%'.$request->string('q')->trim().'%';

                $query->where(fn (Builder $query) => $query
                    ->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('phone', 'like', $term));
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

    public function store(Request $request): JsonResponse
    {
        $contact = Contact::create($request->validate(Contact::rules()));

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
