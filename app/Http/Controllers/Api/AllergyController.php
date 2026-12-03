<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Allergy;
use Illuminate\Http\JsonResponse;

/**
 * Catálogo de alergias por la API v1 (docs/API-V1.md): los ids que aceptan
 * POST y PATCH /kids en `allergies`.
 */
class AllergyController extends Controller
{
    public function index(): JsonResponse
    {
        $allergies = Allergy::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (Allergy $allergy): array => ['id' => $allergy->id, 'name' => $allergy->name]);

        return response()->json(['allergies' => $allergies, 'total' => $allergies->count()]);
    }
}
