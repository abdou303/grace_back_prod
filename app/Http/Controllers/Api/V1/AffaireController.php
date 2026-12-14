<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Affaire;
use Illuminate\Http\Request;
use App\Services\OperationService;
use Illuminate\Support\Facades\Auth;

class AffaireController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, OperationService $operationService)
    {
        $request->validate([
            'numero' => 'required|string',
            'code' => 'required|string',
            'annee' => 'required|string',
            'datejujement' => 'required|date',
            'conenujugement' => 'nullable|string',
            'tribunal_id' => 'required|integer|exists:tribunaux,id',
            'dossier_id' => 'required|integer|exists:dossiers,id',
        ]);

        $affaire = Affaire::create([
            'numero' => $request->numero,
            'code' => $request->code,
            'annee' => $request->annee,
            'datejujement' => $request->datejujement,
            'conenujugement' => $request->conenujugement,
            'numeroaffaire' => $request->numero . '/' . $request->code . '/' . $request->annee,
            'tribunal_id' => $request->tribunal_id,
        ]);

        $affaire->dossiers()->attach($request->dossier_id);
        // ← AJOUT : historique
        $operationService->logOperation(
            (int) $request->dossier_id,
            'TR-AJOUTER-AFFAIRE',
            null,
            (int) Auth::id(),
            $affaire->numeroaffaire
        );
        return response()->json(
            $affaire->load('tribunal'),
            201
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id, OperationService $operationService)
    {
        //

        $affaire = Affaire::findOrFail($id);

        $request->validate([
            'numero' => 'required|string',
            'code' => 'required|string',
            'annee' => 'required|string',
            'datejujement' => 'required|date',
            'conenujugement' => 'nullable|string',
            'tribunal_id' => 'required|integer|exists:tribunaux,id',

        ]);

        $affaire->update([
            'numero' => $request->numero,
            'code' => $request->code,
            'annee' => $request->annee,
            'datejujement' => $request->datejujement,
            'conenujugement' => $request->conenujugement,
            'numeroaffaire' => $request->numero . '/' . $request->code . '/' . $request->annee,
            'tribunal_id' => $request->tribunal_id

        ]);
        // ← AJOUT : historique seulement si une donnée a réellement changé
        if ($affaire->wasChanged()) {
            foreach ($affaire->dossiers()->pluck('dossiers.id') as $dossierId) {
                $operationService->logOperation(
                    (int) $dossierId,
                    'TR-EDITER-AFFAIRE',
                    null,
                    (int) Auth::id(),
                    $affaire->numeroaffaire
                );
            }
        }
        return response()->json($affaire);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id, OperationService $operationService)
    {
        $request->validate([
            'dossier_id' => 'required|integer|exists:dossiers,id',
        ]);

        $affaire = Affaire::findOrFail($id);

        $affaire->dossiers()->detach($request->dossier_id);
        // ← AJOUT : historique
        $operationService->logOperation(
            (int) $request->dossier_id,
            'TR-DELETE-AFFAIRE',
            null,
            (int) Auth::id(),
            $affaire->numeroaffaire
        );
        if ($affaire->dossiers()->count() === 0) {
            $affaire->delete();
        }

        return response()->json([
            'message' => 'Affaire supprimée avec succès',
        ]);
    }
}
