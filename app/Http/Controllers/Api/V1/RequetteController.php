<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\BoDemandesExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateGreffeRequetteRequest;
use App\Http\Requests\UpdateRequetteRequest;
use App\Jobs\UploadDossierPJsJob;
use App\Models\Dossier;
use App\Models\Pj;
use App\Models\Requette;
use App\Models\StatutRequette;
use App\Models\TypePj;
use Illuminate\Support\Facades\Log;
use App\Services\OpenBeeService;
use App\Services\OperationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use App\Http\Traits\HasServerSideRowModel;
use App\Http\Resources\RequetteResource;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\RequettesATraiterTrExport;
use App\Models\TypeRequette;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use App\Models\MotifGreffe;
use App\Models\User;



class RequetteController extends Controller
{


    use HasServerSideRowModel;

    public function requettesATraiterTrServerSide(Request $request)
    {
        $query = $this->buildRequettesATraiterTrQuery($request->input('filters', []));

        return $this->serverSideRowsWithResource(
            $request,
            $query,
            RequetteResource::class,
            ['numero', 'date'], // colonnes triables autorisées
            ['numero', 'desc'],
        );
    }

    public function exportRequettesATraiterTr(Request $request)
    {
        $filters   = $request->input('filters', []);
        $requettes = $this->buildRequettesATraiterTrQuery($filters)
            ->orderBy('numero', 'desc')
            ->get();

        return Excel::download(
            new RequettesATraiterTrExport($requettes),
            'liste-requettes.xlsx',
        );
    }

    private function buildRequettesATraiterTrQuery(array $f): Builder
    {
        // ⚠️ tribunal_id vient du frontend (tribunal de l'utilisateur connecté),
        // pas d'un formulaire de recherche — c'est une contrainte de sécurité,
        // pas un filtre optionnel.
        $trId = $f['tribunal_id'] ?? null;

        $query = \App\Models\Requette::with([
            'dossier',
            'dossier.pjs',
            'dossier.avis',
            'dossier.pjs.affaire',
            'dossier.detenu',
            'dossier.affaires',
            'userParquetObjet:id,name',
            'dossier.affaires.tribunal',
            'statutrequettes' => function ($q) {
                $q->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
            'dossier.naturedossier',
            'dossier.typedossier',
            'dossier.objetdemande',
            'dossier.detenu.nationalite',
            'dossier.prison',
            'dossier.garants',
            'tribunal',
            'typerequette',
        ])
            ->where('tribunal_id', $trId)
            ->where('etat', 'TR')
            ->where(function ($q) {
                $q->where('etat_tribunal', '!=', 'TR')->orWhereNull('etat_tribunal');
            });

        // Filtre d'onglet (remplace le split client-side nonTraites/envoyeGreffe/traiteGreffe)
        if (!empty($f['etat_greffe'])) {
            $query->where('etat_greffe', $f['etat_greffe']);
        }

        if (!empty($f['numero'])) {
            $query->where('numero', 'like', '%' . $f['numero'] . '%');
        }

        if (!empty($f['numeromp'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numeromp', 'like', '%' . $f['numeromp'] . '%');
            });
        }

        if (!empty($f['numero_dapg'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
            });
        }

        if (!empty($f['nom_detenu'])) {
            $query->whereHas('dossier.detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
            });
        }

        if (!empty($f['typedossier_id'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('typedossier_id', $f['typedossier_id']);
            });
        }

        if (!empty($f['naturedossier_id'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
            });
        }

        if (!empty($f['dateDebut'])) {
            $query->whereDate('date', '>=', $f['dateDebut']);
        }

        if (!empty($f['dateFin'])) {
            $query->whereDate('date', '<=', $f['dateFin']);
        }

        // Filtre : ممثل ن.ع assigné à la requête
        /*if (!empty($f['user_parquet'])) {
            $query->where('user_parquet', $f['user_parquet']);
        }*/
        if (!empty($f['user_parquet'])) {
            if ($f['user_parquet'] === 'NON_TRANSFERE') {
                $query->where(function ($q) {
                    $q->whereNull('etat_parquet')
                        ->orWhere('etat_parquet', 'KO');
                });
            } else {
                $query->where('user_parquet', $f['user_parquet']);
            }
        }
        // Filtre : état de la requête chez le ممثل ن.ع (منجز / غير منجز)
        if (!empty($f['etat_parquet_filter'])) {
            if ($f['etat_parquet_filter'] === 'TR') {
                // منجز
                $query->where('etat_parquet', 'TR');
            } elseif ($f['etat_parquet_filter'] === 'NON_TR') {
                // غير منجز : soit encore chez la présidence (NT), soit pas
                // encore envoyé (KO / null)
                $query->where(function ($q) {
                    $q->whereNull('etat_parquet')->orWhere('etat_parquet', '!=', 'TR');
                });
            }
        }
        // Filtre : catégorie de la requête
        // CAT-1 = طلبات تهيء الملف / CAT-2 = طلبات استكمال الملف / '' = الكل (CAT-1 + CAT-2)
        $cats = !empty($f['cat_requette'])
            ? [$f['cat_requette']]
            : ['CAT-1', 'CAT-2'];

        $query->whereHas('typerequette', function ($q) use ($cats) {
            $q->whereIn('cat', $cats);
        });


        // Filtre : الملفات التي تم ارجاعها
        // '' = sans filtre | ALL = tous les retournés | GREFFE = الرئاسة | DAPG = الوزارة
        if (!empty($f['retour_filter'])) {
            if ($f['retour_filter'] === 'GREFFE') {
                $query->where('redirecton_greffe_sglb_tr', 1);
            } elseif ($f['retour_filter'] === 'DAPG') {
                $query->whereNotNull('etat_retour_dapg_tr');
            } elseif ($f['retour_filter'] === 'ALL') {
                $query->where(function ($q) {
                    $q->where('redirecton_greffe_sglb_tr', 1)
                        ->orWhereNotNull('etat_retour_dapg_tr');
                });
            }
        }
        return $query;
    }

    /*public function addReponseRequette(UpdateRequetteRequest $request, $requette_id)
    {
        // L'injection de OpenBeeService n'est plus nécessaire ici.

        // 1. Logique métier immédiate (Base de données)
        
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;
        $detenu = $dossier->detenu;

        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }

        $dossier->numeromp = $request->numeromp;
        $detenu->adresse = $request->adresse;

        $detenu->save();
        $dossier->save();

        
        // 2. Préparation et Stockage TEMPORAIRE des fichiers (Logique similaire à terminerDossierTr)
        $filesToProcess = [];
        $fileMappings = [
            'copie_cat2' => 6,
            'copie_decision' => 5,
            'copie_cin' => 4,
            'copie_mp' => 3,
            'copie_non_recours' => 2,
            'copie_social' => 1,
        ];

        foreach ($fileMappings as $fieldName => $typepjId) {
            if ($request->hasFile($fieldName)) {
                $files = $request->file($fieldName);
                $filesArray = is_array($files) ? $files : [null => $files];

                foreach ($filesArray as $affaireIdKey => $file) {
                    if ($file) {
                        // **Stockage temporaire**
                        $path = $file->store('temp/openbee_uploads');
                        $filesToProcess[] = [
                            'path' => $path,
                            'typepjId' => $typepjId,
                            'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                            'fieldName' => $fieldName,
                            'originalName' => $file->getClientOriginalName(),
                            // DONNÉE CLÉ pour le Job : Indiquer l'ID de la Requette
                            'context_requette_id' => $requette->id,
                        ];
                    }
                }
            }
        }
        // 2-bis. Mise à jour des AFFAIRES (non recours / cassation)
        if ($request->has('has_non_recours')) {
            foreach ($request->has_non_recours as $affaireId => $hasNonRecours) {

                $affaire = $dossier->affaires()
                    ->where('affaires.id', $affaireId)
                    ->first();

                if (!$affaire) {
                    continue;
                }

                $hasNonRecoursBool = filter_var($hasNonRecours, FILTER_VALIDATE_BOOLEAN);

                $affaire->has_non_recours = $hasNonRecoursBool;

                if (!$hasNonRecoursBool) {
                    $affaire->numero_cassation = $request->numero_cassation[$affaireId] ?? null;
                    $affaire->numero_envoi_cassation = $request->numero_envoi_cassation[$affaireId] ?? null;
                    $affaire->date_envoi_cassation = $request->date_envoi_cassation[$affaireId] ?? null;
                } else {
                    $affaire->numero_cassation = null;
                    $affaire->numero_envoi_cassation = null;
                    $affaire->date_envoi_cassation = null;
                }

                $affaire->save();
            }
        }



        // 4. Finalisation des statuts (Logique métier immédiate)
        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        $postActions = [];



        if ($request->statutRequette == 'OK') {

            $postActions[] = [
                'model' => Requette::class,
                'id'    => $requette->id,
                'data'  => [
                    'etat_tribunal'      => 'TR',
                    'date_etat_tribunal' => now()->format('Y-m-d H:i:s.v'),
                    'user_tribunal'      => $request->user_tribunal,
                ],
                'relation' => 'statutrequettes',
                'attach'   => [$id_staut]
            ];
            $postActions[] = [
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => [
                    'etat' => 'OK',
                    'tr_tribunal' => 'OK',
                    'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),
                ]
                //A remplacer par ('data'  => ['etat' => 'OK']) seulement
            ];
        }
        // 3. Dispatch du Job
        if (!empty($filesToProcess)) {
            // L'appel reste identique à celui de terminerDossierTr
            UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
        } else {
            if ($request->statutRequette == 'OK') {
                $requette->etat_tribunal = 'TR';
                $requette->date_etat_tribunal = now()->format('Y-m-d H:i:s.v');
                $requette->user_tribunal = $request->user_tribunal;
                $requette->dossier()->update([
                    'etat' => 'OK',
                    'date_etat_ok' => now()->format('Y-m-d H:i:s.v'),
                    'tr_tribunal' => 'OK',
                    'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),

                ]);
                $requette->save();
            }
            $requette->statutrequettes()->attach([$id_staut]);
        }
        // 5. Réponse Immédiate
        return response()->json([
            'message' => 'Statut mis à jour. L\'upload des documents a démarré en arrière-plan.',
            'requette' => $requette->load('statutrequettes')
        ], 200);
    }*/
    public function addReponseRequette(UpdateRequetteRequest $request, $requette_id, OperationService $operationService)
    {
        // 1. Logique métier immédiate (Base de données)
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;

        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }

        $detenu = $dossier->detenu;

        // $dossier->numeromp = $request->numeromp;
        $isCat1 = $requette->typerequette?->cat === 'CAT-1';

        if ($isCat1) {
            $dossier->numeromp = $request->numeromp;
            $dossier->save();
        }
        $detenu->adresse = $request->adresse;

        $detenu->save();
        $dossier->save();

        // 2. Préparation et Stockage TEMPORAIRE des fichiers
        $filesToProcess = [];
        $fileMappings = [
            'copie_cat2' => 6,
            'copie_decision' => 5,
            'copie_cin' => 4,
            'copie_mp' => 3,
            'copie_non_recours' => 2,
            'copie_social' => 1,
        ];

        foreach ($fileMappings as $fieldName => $typepjId) {
            if ($request->hasFile($fieldName)) {
                $files = $request->file($fieldName);
                $filesArray = is_array($files) ? $files : [null => $files];

                foreach ($filesArray as $affaireIdKey => $file) {
                    if ($file) {
                        $path = $file->store('temp/openbee_uploads');
                        $filesToProcess[] = [
                            'path' => $path,
                            'typepjId' => $typepjId,
                            'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                            'fieldName' => $fieldName,
                            'originalName' => $file->getClientOriginalName(),
                            'context_requette_id' => $requette->id,
                        ];
                    }
                }
            }
        }

        // 2-bis. Mise à jour des AFFAIRES (non recours / cassation)
        //if ($request->has('has_non_recours')) {
        if ($isCat1 && $request->has('has_non_recours')) {
            foreach ($request->has_non_recours as $affaireId => $hasNonRecours) {
                $affaire = $dossier->affaires()
                    ->where('affaires.id', $affaireId)
                    ->first();

                if (!$affaire) {
                    continue;
                }

                $hasNonRecoursBool = filter_var($hasNonRecours, FILTER_VALIDATE_BOOLEAN);
                $affaire->has_non_recours = $hasNonRecoursBool;

                if (!$hasNonRecoursBool) {
                    $affaire->numero_cassation = $request->numero_cassation[$affaireId] ?? null;
                    $affaire->numero_envoi_cassation = $request->numero_envoi_cassation[$affaireId] ?? null;
                    $affaire->date_envoi_cassation = $request->date_envoi_cassation[$affaireId] ?? null;
                } else {
                    $affaire->numero_cassation = null;
                    $affaire->numero_envoi_cassation = null;
                    $affaire->date_envoi_cassation = null;
                }

                $affaire->save();
            }
        }

        // 4. Finalisation des statuts
        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        $postActions = [];

        // La requête / le dossier avaient été retournés par la DAPG ?
        $requetteEtaitRetournee = $requette->etat_retour_dapg_tr === 'KO'; // ← AJOUT
        $dossierEtaitRetourne   = $dossier->etat_retour_dapg_tr === 'KO';  // ← AJOUT

        if ($request->statutRequette == 'OK') {
            /*************GENERIQUE JOB 30/03/2026******************* */
            $dataRequette = [
                'etat_tribunal'      => 'TR',
                'date_etat_tribunal' => now()->format('Y-m-d H:i:s.v'),
                'user_tribunal'      => $request->user_tribunal,
            ];
            if ($requetteEtaitRetournee) {                     // ← AJOUT
                $dataRequette['etat_retour_dapg_tr'] = 'OK';   // ← AJOUT
            }                                                  // ← AJOUT

            $dataDossier = [
                'etat' => 'OK',
                'tr_tribunal' => 'OK',
                'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),
            ];
            if ($dossierEtaitRetourne) {                       // ← AJOUT
                $dataDossier['etat_retour_dapg_tr'] = 'OK';    // ← AJOUT
            }                                                  // ← AJOUT

            $postActions[] = [
                'model' => Requette::class,
                'id'    => $requette->id,
                'data'  => $dataRequette, // ← MODIFIÉ
                'relation' => 'statutrequettes',
                'attach'   => [$id_staut]
            ];
            /*$postActions[] = [
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => $dataDossier, // ← MODIFIÉ
            ];*/

            if ($isCat1) {
                $postActions[] = [
                    'model' => Dossier::class,
                    'id'    => $dossier->id,
                    'data'  => $dataDossier,
                ];
            }
        }

        // 3. Dispatch du Job
        if (!empty($filesToProcess)) {
            UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
        } else {
            if ($request->statutRequette == 'OK') {
                $requette->etat_tribunal = 'TR';
                $requette->date_etat_tribunal = now()->format('Y-m-d H:i:s.v');
                $requette->user_tribunal = $request->user_tribunal;
                if ($requetteEtaitRetournee) {                 // ← AJOUT
                    $requette->etat_retour_dapg_tr = 'OK';     // ← AJOUT
                }                                              // ← AJOUT

                /*$dataDossierDirect = [
                    'etat' => 'OK',
                    'date_etat_ok' => now()->format('Y-m-d H:i:s.v'),
                    'tr_tribunal' => 'OK',
                    'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),
                ];
                if ($dossierEtaitRetourne) {                         // ← AJOUT
                    $dataDossierDirect['etat_retour_dapg_tr'] = 'OK'; // ← AJOUT
                }                                                    // ← AJOUT

                $requette->dossier()->update($dataDossierDirect); // ← MODIFIÉ
                $requette->save();*/

                if ($isCat1) {
                    $dataDossierDirect = [
                        'etat' => 'OK',
                        'date_etat_ok' => now()->format('Y-m-d H:i:s.v'),
                        'tr_tribunal' => 'OK',
                        'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),
                    ];
                    if ($dossierEtaitRetourne) {
                        $dataDossierDirect['etat_retour_dapg_tr'] = 'OK';
                    }
                    $requette->dossier()->update($dataDossierDirect);
                }
                $requette->save();
            }
            $requette->statutrequettes()->attach([$id_staut]);
        }
        // ← AJOUT : historique
        if ($request->statutRequette == 'OK') {
            $operationService->logOperation(
                $dossier->id,
                'TR-TERMINER-REQUETTE',
                $requette->id,
                (int) Auth::id()
            );
        }
        // 5. Réponse Immédiate
        return response()->json([
            'message' => 'Statut mis à jour. L\'upload des documents a démarré en arrière-plan.',
            'requette' => $requette->load('statutrequettes')
        ], 200);
    }
    public function addReponseGreffeRequette(UpdateGreffeRequetteRequest $request, $requette_id, OperationService $operationService)
    {
        // L'injection de OpenBeeService n'est plus nécessaire ici.

        // 1. Logique métier immédiate (Base de données)
        $requette = Requette::findOrFail($requette_id);
        // --- VERROU + GARDE ---
        $lockKey = "greffe_requette_lock_{$requette_id}";
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Un traitement est déjà en cours pour cette requête.'], 409);
        }
        if ($requette->etat_greffe === 'TR') {
            // Requête déjà traitée : on applique seulement la modification الاختيار / ملاحظات
            $this->saveChoixNonRecours($request, $requette->dossier, $request->user_tribunal ?: $request->user_id, true);
            // + réponse « هل تتوفرون على شهادة ضبطية » / cassation / fichier copie_non_recours
            $this->saveNonRecoursModification($request, $requette->dossier, $requette->id);
            $lock->release();
            return response()->json([
                'message' => 'Cette requête a déjà été traitée.',
                'requette' => $requette->load('statutrequettes')
            ], 200);
        }
        try {
            $dossier = $requette->dossier;

            if (!$dossier) {
                return response()->json(['message' => 'Dossier not found'], 404);
            }

            $dossier->numeromp = $request->numeromp;
            $dossier->save();

            // 2. Préparation et Stockage TEMPORAIRE des fichiers (Logique similaire à terminerDossierTr)
            $filesToProcess = [];
            $fileMappings = [
                'copie_cat2' => 6,
                'copie_decision' => 5,
                'copie_cin' => 4,
                'copie_mp' => 3,
                'copie_non_recours' => 2,
                'copie_social' => 1,
            ];

            foreach ($fileMappings as $fieldName => $typepjId) {
                if ($request->hasFile($fieldName)) {
                    $files = $request->file($fieldName);
                    $filesArray = is_array($files) ? $files : [null => $files];

                    foreach ($filesArray as $affaireIdKey => $file) {
                        if ($file) {
                            // **Stockage temporaire**
                            $path = $file->store('temp/openbee_uploads');
                            $filesToProcess[] = [
                                'path' => $path,
                                'typepjId' => $typepjId,
                                'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                                'fieldName' => $fieldName,
                                'originalName' => $file->getClientOriginalName(),
                                // DONNÉE CLÉ pour le Job : Indiquer l'ID de la Requette
                                'context_requette_id' => $requette->id,
                            ];
                        }
                    }
                }
            }
            // 2-bis. Mise à jour des AFFAIRES (non recours / cassation)
            if ($request->has('has_non_recours')) {
                foreach ($request->has_non_recours as $affaireId => $hasNonRecours) {

                    $affaire = $dossier->affaires()
                        ->where('affaires.id', $affaireId)
                        ->first();

                    if (!$affaire) {
                        continue;
                    }

                    $hasNonRecoursBool = filter_var($hasNonRecours, FILTER_VALIDATE_BOOLEAN);

                    $affaire->has_non_recours = $hasNonRecoursBool;

                    if (!$hasNonRecoursBool) {
                        $affaire->numero_cassation = $request->numero_cassation[$affaireId] ?? null;
                        $affaire->numero_envoi_cassation = $request->numero_envoi_cassation[$affaireId] ?? null;
                        $affaire->date_envoi_cassation = $request->date_envoi_cassation[$affaireId] ?? null;
                    } else {
                        $affaire->numero_cassation = null;
                        $affaire->numero_envoi_cassation = null;
                        $affaire->date_envoi_cassation = null;
                    }

                    $affaire->save();
                }
            }
            /******************************************************** */
            // 2-ter. Choix شهادة ضبطية (par affaire)
            $this->saveChoixNonRecours($request, $dossier, $request->user_tribunal ?: $request->user_id);
            /******************************************************** */

            /*************GENERIQUE JOB 30/03/2026******************* */

            $postActions = [[
                'model' => Requette::class,
                'id'    => $requette->id,
                'data'  => [
                    'etat_greffe'      => 'TR',
                    'date_etat_greffe' => now()->format('Y-m-d H:i:s.v'),
                    'user_greffe'      => $request->user_tribunal,
                ]
            ]];

            // 3. Dispatch du Job
            if (!empty($filesToProcess)) {
                // L'appel reste identique à celui de terminerDossierTr
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
            } else {
                $requette->etat_greffe = 'TR';
                $requette->date_etat_greffe = now()->format('Y-m-d H:i:s.v');
                $requette->user_greffe = $request->user_tribunal;
                $requette->save();
            }


            /*$requette->etat_greffe = 'TR';
        $requette->date_etat_greffe = now()->format('Y-m-d H:i:s.v');
        $requette->user_greffe = $request->user_tribunal;

        $requette->save();*/
            // ← AJOUT : historique
            $operationService->logOperation(
                $dossier->id,
                'TR-TRAITE-PAR-GREFFE',
                $requette->id,
                (int) Auth::id()
            );

            // 5. Réponse Immédiate
            return response()->json([
                'message' => 'Statut mis à jour. L\'upload des documents a démarré en arrière-plan.',
                'requette' => $requette->load('statutrequettes')
            ], 200);
        } finally {
            $lock->release();
        }
    }


    public function addReponseParquetRequette(Request $request, $requette_id, OperationService $operationService)
    {

        /**/
        $request->validate([

            'tribunal_user_libelle' => 'nullable',
            'user_id' => 'required|exists:users,id',
            'tribunal_user_id' => 'required',
            'avis' => 'nullable',
            'observations_parquet' => 'nullable',


        ]);



        // L'injection de OpenBeeService n'est plus nécessaire ici.

        // 1. Logique métier immédiate (Base de données)
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;
        $requette->has_file_mp = $request->has_file_mp;
        $requette->save();
        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }



        // 2. Préparation et Stockage TEMPORAIRE des fichiers (Logique similaire à terminerDossierTr)
        $filesToProcess = [];
        $fileMappings = ['copie_mp' => 3,];

        foreach ($fileMappings as $fieldName => $typepjId) {
            if ($request->hasFile($fieldName)) {
                $files = $request->file($fieldName);
                $filesArray = is_array($files) ? $files : [null => $files];

                foreach ($filesArray as $affaireIdKey => $file) {
                    if ($file) {
                        // **Stockage temporaire**
                        $path = $file->store('temp/openbee_uploads');
                        $filesToProcess[] = [
                            'path' => $path,
                            'typepjId' => $typepjId,
                            'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                            'fieldName' => $fieldName,
                            'originalName' => $file->getClientOriginalName(),
                            // DONNÉE CLÉ pour le Job : Indiquer l'ID de la Requette
                            'context_requette_id' => $requette->id,
                        ];
                    }
                }
            }
        }
        // 2-bis. Mise à jour des AFFAIRES (non recours / cassation)
        /*************GENERIQUE JOB 30/03/2026******************* */

        $postActions = [[
            'model' => Requette::class,
            'id'    => $requette->id,
            'data'  => [
                'etat_parquet'      => 'TR',
                'date_etat_parquet' => now()->format('Y-m-d H:i:s.v'),
                'user_parquet'      => $request->user_id,
                'user_id'           => $request->user_id,
            ]
        ]];
        // 3. Dispatch du Job
        if (!empty($filesToProcess)) {
            // L'appel reste identique à celui de terminerDossierTr
            UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
        } else {
            $requette->etat_parquet = 'TR';
            $requette->date_etat_parquet = now()->format('Y-m-d H:i:s.v');
            $requette->user_parquet = $request->user_id;
            $requette->user_id = $request->user_id;
            $requette->save();
        }
        /* $requette->etat_parquet = 'TR';
        $requette->date_etat_parquet = now()->format('Y-m-d H:i:s.v');
        $requette->user_parquet = $request->user_id;
        $requette->user_id = $request->user_id;*/

        $dossier->avis_id = $request->avis;
        $dossier->observations_parquet = $request->observations_parquet;

        $dossier->save();
        // $requette->save();

        // ← AJOUT : historique
        $operationService->logOperation(
            $dossier->id,
            'TR-TRAITE-PAR-PARQUET',
            $requette->id,
            (int) Auth::id(),
            User::where('id', $request->user_id)->value('name')
        );

        // 5. Réponse Immédiate
        return response()->json([
            'message' => 'Statut mis à jour. L\'upload des documents a démarré en arrière-plan.',
            'requette' => $requette
        ], 200);
    }


    /*
    public function addReponseRequette(UpdateRequetteRequest $request, $requette_id)
    {

        // Find the Requette
        $requette = Requette::findOrFail($requette_id);
        // Get the related Dossier
        $dossier = $requette->dossier;

        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }

        $dossier->numeromp = $request->numeromp;
        $dossier->save();


        // Define file fields and corresponding typepj_id values
        $fileMappings = [
            'copie_decision' => 5,
            'copie_cin' => 4,
            'copie_mp' => 3,
            'copie_non_recours' => 2,
            'copie_social' => 1,
        ];
        // Fetch all TypePj records and create an associative array of id => label
        $typepjLabels = TypePj::pluck('libelle', 'id')->toArray();
        foreach ($fileMappings as $fieldName => $typepjId) {



            //echo "********".$fieldName."*************";

            if ($request->hasFile($fieldName)) {

                $file = $request->file($fieldName);

                $filename = $dossier->numero_dossier . $fieldName . '.' . $file->getClientOriginalExtension();
                $pj = new Pj();
                $pj->contenu =  $file->storeAs('public/uploads', $filename);
                $pj->dossier_id = $dossier->id;
                $pj->requette_id = $requette->id;
                $pj->observation = $typepjLabels[$typepjId] ?? 'أخرى';
                $pj->typepj_id = $typepjId;
                $pj->save();
            }
        }

        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        $requette->statutrequettes()->sync([$id_staut]);

        return response()->json(['message' => 'Statut updated successfully', 'requette' => $requette->load('statutrequettes')]);
    }
*/

    public function changeStatut(Request $request, Requette $requette, OperationService $operationService)
    {
        $request->validate([
            'statutRequette' => 'required|exists:statut_requettes,code',
        ]);
        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        $requette->statutrequettes()->attach([$id_staut]);
        // [MODIF] : Capture de l'ID utilisateur pour la transaction
        $userId = (int) Auth::id();
        // [MODIF] : INSERTION DANS L'HISTORIQUE
        // Code opération : TR-CONSULTER-REQUETTE
        if ($request->statutRequette == "VU") {
            $operationService->logOperation(
                $requette->dossier_id,
                'TR-CONSULTER-REQUETTE',
                $requette->id,
                $userId
            );
        }
        return response()->json(['message' => 'Statut updated successfully', 'requette' => $requette->load('statutrequettes')]);
    }


    /* public function confirmRequette(Request $request, Requette $requette)
    {
        $messages = [
            // Utilisez 'required' au lieu de 'required_if' ici
            'copie_demande.required' => "المرجو رفع الطلب",
            'copie_demande.mimes' => "الملف يجب أن يكون بصيغة PDF",
            'copie_demande.max' => "الملف يجب أن لا يتعدى 25 ميغابايت",

            // Optionnel : si vous voulez être sûr de couvrir tous les cas
            'copie_demande.required_if' => "المرجو رفع الطلب",
        ];

        $data = $request->validate([
            'date' => 'nullable',
            'observations' => 'nullable|string',
            'categorie' => 'required|string',
            'dossier_id' => 'required|int',
            'user_id' => 'required|int',
            'tribunal_id' => 'required|int',
            'typerequette_id' => 'required|int',
            // 'copie_demande' => 'nullable|file|mimes:pdf|max:153600', // Validation du fichier
            'copie_demande' => [
                Rule::requiredIf($request->categorie === 'CAT-1'),
                'file',
                'mimes:pdf',
                'max:2048'
            ],
        ], $messages);


        $currentYear = now()->format('Y');

        // Find the last numero starting with the current year
        $lastNumero = Requette::where('numero', 'like', "R-$currentYear%")
            ->orderBy('numero', 'desc')
            ->value('numero');

        if ($lastNumero) {
            // Extract numeric part after "R-YYYY"
            $lastNumber = intval(substr($lastNumero, 6));
        } else {
            $lastNumber = 0;
        }

        $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        $numero = 'R-' . $currentYear . $newNumber;

        // Add the generated "numero" to the validated data
        $requette->fill($data);
        $requette->numero = $numero;
        $requette->etat = "TR";
        $requette->etat_greffe = "KO";
        $requette->etat_parquet = "KO";

        $requette->save();
        //   Mise à jour du dossier lié
        $requette->dossier()->update([
            'etat' => 'NT',
            'tr_tribunal' => 'NT',
            'user_tribunal_id' => $request->tribunal_id,
            'categorie' => $requette->typerequette->cat
        ]);
        $id_staut = StatutRequette::where('code', 'KO')->value('id');
        $requette->statutrequettes()->attach($id_staut);

        // 3. Préparation et Stockage TEMPORAIRE des fichiers
        $filesToProcess = [];
        $fileMappings = [

            'copie_demande' => 7,
        ];

        foreach ($fileMappings as $fieldName => $typepjId) {
            if ($request->hasFile($fieldName)) {
                $files = $request->file($fieldName);

                // Gérer les fichiers multiples (si affaireId est la clé) ou unique
                $filesArray = is_array($files) ? $files : [null => $files];

                foreach ($filesArray as $affaireIdKey => $file) {
                    if ($file) {
                        // Stocker le fichier dans un emplacement temporaire de Laravel
                        $path = $file->store('temp/openbee_uploads');
                        $filesToProcess[] = [
                            'path' => $path, // Chemin d'accès temporaire
                            'typepjId' => $typepjId,
                            'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                            'fieldName' => $fieldName,
                            'originalName' => $file->getClientOriginalName(),
                            // DONNÉE CLÉ pour le Job : Indiquer l'ID de la Requette
                            'context_requette_id' => $requette->id,
                        ];
                    }
                }
            }
        }



        // 4. Dispatch du Job pour le traitement en arrière-plan
        if (!empty($filesToProcess)) {
            // Le Job prendra le relai pour l'upload OpenBee et l'enregistrement Pj
            UploadDossierPJsJob::dispatch($request->dossier_id, $filesToProcess)->onQueue('openbee_uploads');
        }

        return new RequetteResource($requette);
    }*/


    public function confirmRequette(Request $request, Requette $requette, OperationService $operationService)
    {


        $messages = [
            // Utilisez 'required' au lieu de 'required_if' ici
            'copie_demande.required' => "المرجو رفع الطلب",
            'copie_demande.mimes' => "الملف يجب أن يكون بصيغة PDF",
            'copie_demande.max' => "الملف يجب أن لا يتعدى 25 ميغابايت",

            // Optionnel : si vous voulez être sûr de couvrir tous les cas
            'copie_demande.required_if' => "المرجو رفع الطلب",
        ];

        $data = $request->validate([
            'date' => 'nullable',
            'observations' => 'nullable|string',
            'categorie' => 'required|string',
            'dossier_id' => 'required|int',
            'user_id' => 'required|int',
            'tribunal_id' => 'required|int',
            'typerequette_id' => 'required|int',
            'copie_demande' => 'nullable|file|mimes:pdf|max:153600', // Validation du fichier

        ], $messages);

        // [MODIF] : Capture de l'ID utilisateur pour la transaction
        $userId = (int) Auth::id();

        try {
            //return DB::transaction(function () use ($request, $requette, $data) {
            // [MODIF] : On ajoute $operationService et $userId dans le "use"
            return DB::transaction(function () use ($request, $requette, $data, $operationService, $userId) {

                // 1. Génération du numéro avec verrouillage (Lock)
                $currentYear = now()->format('Y');
                $prefix = 'R-' . $currentYear;

                // lockForUpdate() empêche un autre utilisateur de générer le même numéro au même instant
                $lastRecord = Requette::where('numero', 'like', $prefix . '%')
                    ->orderBy('numero', 'desc')
                    ->lockForUpdate()
                    ->first();

                if ($lastRecord) {
                    // Extraction du numéro après "R-2026" (index 6)
                    $lastNumber = intval(substr($lastRecord->numero, 6));
                } else {
                    $lastNumber = 0;
                }

                $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
                $numero = $prefix . $newNumber;

                // 2. Mise à jour de la Requête
                $requette->fill($data);
                $requette->numero = $numero;
                $requette->etat = "TR";
                $requette->etat_greffe = "KO";
                $requette->etat_parquet = "KO";
                //  $requette->copie_demande_envoyee = $request->hasFile('copie_demande');

                $requette->save();
                /*************GENERIQUE JOB 30/03/2026******************* */

                $postActions = [[
                    'model' => Requette::class,
                    'id'    => $requette->id,
                    'data'  => [
                        'copie_demande_envoyee'      => true,

                    ]
                ]];

                // 3. Mise à jour du Dossier lié
                // Il est préférable d'utiliser le modèle directement
                /*if ($requette->typerequette->cat == "CAT-1") {
                    $requette->dossier()->update([
                        'etat' => 'NT',
                        'tr_tribunal' => 'NT',
                        'user_tribunal_id' => $request->tribunal_id,
                        'categorie' => $requette->typerequette->cat ?? null
                    ]);
                }*/

                if ($requette->typerequette->cat == "CAT-1") {
                    $dossier = $requette->dossier;
                    $dossier->update([
                        'etat' => 'NT',
                        'tr_tribunal' => 'NT',
                        'user_tribunal_id' => $request->tribunal_id,
                        'categorie' => $requette->typerequette->cat ?? null
                    ]);
                }

                // 4. Attachement du statut initial
                $id_statut = StatutRequette::where('code', 'KO')->value('id');
                if ($id_statut) {
                    $requette->statutrequettes()->attach($id_statut);
                }

                // [MODIF] : INSERTION DANS L'HISTORIQUE
                $operationService->logOperation(
                    $requette->dossier_id,
                    'DAPG-ENVOYER-DEMANDE',
                    $requette->id,
                    $userId
                );

                // 5. Préparation des fichiers pour le Job
                $filesToProcess = [];
                $fileMappings = [
                    'copie_demande' => 7,
                ];

                foreach ($fileMappings as $fieldName => $typepjId) {
                    if ($request->hasFile($fieldName)) {
                        $files = $request->file($fieldName);
                        $filesArray = is_array($files) ? $files : [null => $files];

                        foreach ($filesArray as $affaireIdKey => $file) {
                            if ($file) {
                                // Stockage temporaire pour le Job
                                $tempPath = $file->store('temp/openbee_uploads');

                                $filesToProcess[] = [
                                    'path' => $tempPath,
                                    'typepjId' => $typepjId,
                                    'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                                    'fieldName' => $fieldName,
                                    'originalName' => $file->getClientOriginalName(),
                                    'context_requette_id' => $requette->id,
                                ];
                            }
                        }
                    }
                }

                // 6. Dispatch du Job
                if (!empty($filesToProcess)) {
                    UploadDossierPJsJob::dispatch($request->dossier_id, $filesToProcess, $postActions)
                        ->onQueue('openbee_uploads');
                }

                return new RequetteResource($requette);
            });
        } catch (\Exception $e) {
            Log::error("Erreur confirmation requête ID {$requette->id}: " . $e->getMessage());
            return response()->json([
                'message' => 'Erreur lors de la confirmation.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function confirmRequetteAddDemande(Request $request, Requette $requette, OperationService $operationService)
    {


        $messages = [
            // Utilisez 'required' au lieu de 'required_if' ici
            'copie_demande.required' => "المرجو رفع الطلب",
            'copie_demande.mimes' => "الملف يجب أن يكون بصيغة PDF",
            'copie_demande.max' => "الملف يجب أن لا يتعدى 25 ميغابايت",

            // Optionnel : si vous voulez être sûr de couvrir tous les cas
            'copie_demande.required_if' => "المرجو رفع الطلب",

            'copie_demande.required_without' => "المرجو رفع الطلب أو نسخة من الحالة الجنائية",
            'copie_dgapr.required_without'   => "المرجو رفع الطلب أو نسخة من الحالة الجنائية",
            'copie_dgapr.mimes'              => "الملف يجب أن يكون بصيغة PDF",
            'copie_dgapr.max' => "الملف يجب أن لا يتعدى 25 ميغابايت",

            // AJOUT : messages pour copie_demande_requette (CAT-2)
            'copie_demande_requette.mimes' => "الملف يجب أن يكون بصيغة PDF",
            'copie_demande_requette.max'   => "الملف يجب أن لا يتعدى 25 ميغابايت",

        ];

        $data = $request->validate([
            'date' => 'nullable',
            'observations' => 'nullable|string',
            'categorie' => 'required|string',
            'dossier_id' => 'required|int',
            'user_id' => 'required|int',
            'tribunal_id' => 'required|int',
            'typerequette_id' => 'required|int',
            'copie_demande' => 'nullable|file|mimes:pdf|max:153600',
            'copie_dgapr'   => 'nullable|file|mimes:pdf|max:153600',
            // AJOUT : équivalent de copie_demande pour les requêtes CAT-2 ("نسخة من المراسلة")
            'copie_demande_requette' => 'nullable|file|mimes:pdf|max:153600',
            // AJOUT : fichiers copie_non_recours envoyés en tableau associatif [affaireId => file]
            'copie_non_recours' => 'nullable|array',
            'copie_non_recours.*' => 'nullable|file|mimes:pdf|max:153600',
        ], $messages);

        $requette->loadMissing('typerequette', 'dossier');
        $typeDossier = (string) $requette->dossier?->typedossier_id;

        // PJ déjà présente (OpenBee) pour cette requête → le champ n'est plus obligatoire
        $pjExiste = fn(array $typepjIds) => Pj::where('requette_id', $requette->id)
            ->whereIn('typepj_id', $typepjIds)
            ->exists();

        // AJOUT : un seul fichier requis parmi copie_demande / copie_demande_requette / copie_dgapr / copie_non_recours[]
        $hasCopieDemande = $request->hasFile('copie_demande');
        $hasCopieDemandeRequette = $request->hasFile('copie_demande_requette');
        $hasCopieDgapr   = $request->hasFile('copie_dgapr');
        $hasNonRecours   = false;

        if ($request->hasFile('copie_non_recours')) {
            $filesNonRecours = $request->file('copie_non_recours');
            $filesNonRecoursArray = is_array($filesNonRecours) ? $filesNonRecours : [$filesNonRecours];
            foreach ($filesNonRecoursArray as $fileNonRecours) {
                if ($fileNonRecours) {
                    $hasNonRecours = true;
                    break;
                }
            }
        }

        if (
            !$hasCopieDemande && !$hasCopieDemandeRequette && !$hasCopieDgapr && !$hasNonRecours
            && !$pjExiste([7, 14, 8, 2])
        ) {
            throw ValidationException::withMessages([
                'copie_demande' => 'المرجو رفع نسخة من الطلب أو الوضعية الجنائية أو نسخة عدم الطعن',
            ]);
        }
        // CAT-1 : fichier requis selon le type de dossier (sauf s'il existe déjà)
        if ($requette->typerequette?->cat === 'CAT-1') {
            if ($typeDossier === '1' && !$hasCopieDemande && !$pjExiste([7])) {
                throw ValidationException::withMessages([
                    'copie_demande' => 'المرجو رفع نسخة من الطلب',
                ]);
            }
            if ($typeDossier === '2' && !$hasCopieDgapr && !$pjExiste([8])) {
                throw ValidationException::withMessages([
                    'copie_dgapr' => 'المرجو رفع نسخة من الوضعية الجنائية',
                ]);
            }
        }
        try {
            return DB::transaction(function () use ($request, $requette, $data, $operationService) {



                /* $requette->copie_demande_envoyee = $request->hasFile('copie_demande');
                $requette->user_id = $request->user_id;

                $requette->save();*/
                /*************GENERIQUE JOB 30/03/2026******************* */

                $postActions = [[
                    'model' => Requette::class,
                    'id'    => $requette->id,
                    'data'  => [
                        'copie_demande_envoyee'      => true,
                        'user_id'      => $request->user_id,


                    ]
                ]];



                // 5. Préparation des fichiers pour le Job
                $filesToProcess = [];
                $fileMappings = [
                    'copie_demande'     => 7,
                    'copie_demande_requette' => 14, // نسخة من المراسلة
                    'copie_dgapr'       => 8,
                    'copie_non_recours' => 2, // même typepj_id que dans terminerParquetRequette()
                ];

                foreach ($fileMappings as $fieldName => $typepjId) {
                    if ($request->hasFile($fieldName)) {
                        $files = $request->file($fieldName);
                        $filesArray = is_array($files) ? $files : [null => $files];

                        foreach ($filesArray as $affaireIdKey => $file) {
                            if ($file) {
                                // Stockage temporaire pour le Job
                                $tempPath = $file->store('temp/openbee_uploads');

                                $filesToProcess[] = [
                                    'path' => $tempPath,
                                    'typepjId' => $typepjId,
                                    'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                                    'fieldName' => $fieldName,
                                    'originalName' => $file->getClientOriginalName(),
                                    'context_requette_id' => $requette->id,
                                ];
                            }
                        }
                    }
                }

                // 6. Dispatch du Job
                if (!empty($filesToProcess)) {

                    UploadDossierPJsJob::dispatch($request->dossier_id, $filesToProcess, $postActions)
                        ->onQueue('openbee_uploads');

                    $userId = (int) Auth::id();
                    $operationService->logOperation(
                        $requette->dossier_id,
                        'DAPG-JOINT-D-SP-DOSSIER',
                        $requette->id ?? null,
                        $userId
                    );
                }

                return new RequetteResource($requette);
            });
        } catch (\Exception $e) {
            Log::error("Erreur confirmation requête ID {$requette->id}: " . $e->getMessage());
            return response()->json([
                'message' => 'Erreur lors de la confirmation.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function bulkConfirmRequette(Request $request, OperationService $operationService)
    {
        // On décode les IDs envoyés depuis Angular
        $ids = json_decode($request->input('ids'));

        if (empty($ids)) {
            return response()->json(['message' => 'Aucun ID fourni'], 400);
        }
        // [FIX 4] On récupère l'ID via la Façade pour éviter l'erreur Intelephense
        $userId = (int) Auth::id();
        try {
            // $count = DB::transaction(function () use ($ids, $request) {
            // [FIX 5] On passe $operationService et $userId dans le "use"
            $count = DB::transaction(function () use ($ids, $request, $operationService, $userId) {
                $processedCount = 0;
                $currentYear = now()->format('Y');

                // On boucle sur chaque requête
                foreach ($ids as $id) {
                    $requette = Requette::with('typerequette')->findOrFail($id);

                    // --- LOGIQUE DE NUMÉROTATION ---
                    $prefix = 'R-' . $currentYear;
                    $lastRecord = Requette::where('numero', 'like', $prefix . '%')
                        ->orderBy('numero', 'desc')
                        ->lockForUpdate()
                        ->first();

                    $lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 6)) : 0;
                    $numero = $prefix . str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);

                    // --- MISE À JOUR REQUETTE ---
                    $requette->update([
                        'numero' => $numero,
                        'etat' => "TR",
                        'etat_greffe' => "KO",
                        'etat_parquet' => "KO",
                        'date' => now()->format('Y-m-d H:i:s.v'),
                        // On peut aussi mettre à jour l'observation si fournie
                        'copie_demande_envoyee' => false,
                        'observations' => $request->observations ?? $requette->observations
                    ]);

                    // --- MISE À JOUR DOSSIER ---
                    /*if ($requette->typerequette->cat == "CAT-1") {

                        $requette->dossier()->update([
                            'etat' => 'NT',
                            'tr_tribunal' => 'NT',
                            'user_tribunal_id' => $requette->tribunal_id, // On garde celui d'origine
                            'categorie' => $requette->typerequette->cat ?? null
                        ]);
                    }*/
                    if ($requette->typerequette->cat == "CAT-1") {
                        $dossier = $requette->dossier;
                        $dossier->update([
                            'etat' => 'NT',
                            'tr_tribunal' => 'NT',
                            'user_tribunal_id' => $requette->tribunal_id, // On garde celui d'origine
                            'categorie' => $requette->typerequette->cat ?? null
                        ]);
                    }
                    // --- STATUT ---
                    $id_statut = StatutRequette::where('code', 'KO')->value('id');
                    if ($id_statut) {
                        $requette->statutrequettes()->syncWithoutDetaching([$id_statut]);
                    }

                    // [MODIF] : INSERTION DANS L'HISTORIQUE
                    // On utilise le code de l'opération et l'ID de la requête traitée
                    $operationService->logOperation(
                        $requette->dossier_id,
                        'DAPG-ENVOYER-DEMANDE',
                        $requette->id,
                        $userId
                    );
                    $processedCount++;
                }
                return $processedCount;
            });

            return response()->json([
                'success' => true,
                'confirmed_count' => $count
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }


    public function forwardRequette(Request $request, Requette $requette, OperationService $operationService)
    {

        //   \Log::debug('Forward greffe Requête reçue :', $request->all());
        $data = $request->validate([

            'observations' => 'nullable|string',
            'dossier_id' => 'required|int',
            'user_id' => 'required|int',
            'tribunal_id' => 'required|int',
            'typerequette_id' => 'required|int',
        ]);


        $requette->date_envoi_greffe = now()->format('Y-m-d H:i:s.v');
        $requette->etat_greffe = "NT";
        $requette->save();
        $id_staut = StatutRequette::where('code', 'TR')->value('id');
        $requette->statutrequettes()->attach($id_staut);
        $userId = (int) Auth::id();


        $operationService->logOperation(
            $requette->dossier_id,
            'TR-ENVOI-TO-GREFFE',
            $requette->id,
            (int) Auth::id()
        );

        /*
        // 5. Réponse Immédiate (C'est la clé pour éviter le timeout)
        return response()->json([
            'message' => 'تم تسجيل الطلب بنجاح. يتم الآن معالجة المرفقات في الخلفية.',
            'data' => $dossier,
        ], 201);*/

        return new RequetteResource($requette);
    }

    public function forwardParquetRequette(Request $request, Requette $requette, OperationService $operationService)
    {
        $data = $request->validate([


            'parquet_user_id' => 'required|int',

        ]);


        $requette->date_envoi_parquet = now()->format('Y-m-d H:i:s.v');
        $requette->etat_parquet = "NT";
        $requette->user_parquet = $request->parquet_user_id;
        $requette->save();

        $id_staut = StatutRequette::where('code', 'TR')->value('id');
        $requette->statutrequettes()->attach($id_staut);


        // ← AJOUT : historique
        $operationService->logOperation(
            $requette->dossier_id,
            'TR-ENVOI-TO-PARQUET',
            $requette->id,
            (int) Auth::id(),
            User::where('id', $request->parquet_user_id)->value('name')
        );




        return new RequetteResource($requette);
    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.detenu.profession',
            'dossier.detenu.nationalite',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'dossier.affaires.tribunal',
            'dossier.prison',
            'dossier.requettes',
            'dossier.pjs',
            'dossier.pjs.affaire',
            'tribunal',
            'typerequette',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
        ])->get();

        return new RequetteResource($requettes);
    }


    public function getByDossier($dossier_id)
    {
        // Fetch Requettes by dossier_id
        $requettes = Requette::where('dossier_id', $dossier_id)
            ->with([
                'dossier',
                //'statutrequettes',
                'statutrequettes' => function ($query) {
                    $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
                },
                'tribunal',
                'typerequette',
                'partenaire',
                'dossier.naturedossier',
                'dossier.typedossier',
                'dossier.detenu.nationalite',
                'dossier.prison',
            ])
            ->get();

        // Return the response
        return response()->json($requettes);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
        $validatedData = $request->validate([
            'date' => 'nullable|date',
            'etat' => 'nullable',
            'partenaire' => 'nullable|string',
            'contenu' => 'required|string',
            'observations' => 'required|string',
            'dossier_id' => 'int',
            'user_id' => 'int',
            'partenaire_id' => 'int',
            'tribunal_id' => 'int',
            'typerequette_id' => 'int',
        ]);
        // Generate the "numero" value
        /*$currentYear = now()->format('Y');
        $lastRecord = Requette::whereYear('created_at', $currentYear)->orderBy('id', 'desc')->first();

        $lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 4)) : 0;
        $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        $numero = $currentYear . $newNumber;*/
        //$numero =   "R-" . $currentYear . $newNumber;
        /*$currentYear = now()->format('Y');
        $lastRecord = Requette::whereYear('created_at', $currentYear)->orderBy('id', 'desc')->first();

        $lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 7)) : 0; // Adjusted substring index
        $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        $numero = 'R-' . $currentYear . $newNumber;*/
        $currentYear = now()->format('Y');

        // Find the last numero starting with the current year
        $lastNumero = Requette::where('numero', 'like', "R-$currentYear%")
            ->orderBy('numero', 'desc')
            ->value('numero');

        if ($lastNumero) {
            // Extract numeric part after "R-YYYY"
            $lastNumber = intval(substr($lastNumero, 6));
        } else {
            $lastNumber = 0;
        }

        $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        $numero = 'R-' . $currentYear . $newNumber;
        // Add the generated "numero" to the validated data
        $validatedData['numero'] = $numero;
        $validatedData['etat_tribunal'] = "NT";


        $requette = Requette::create($validatedData);
        $id_staut = StatutRequette::where('code', 'KO')->value('id');
        $requette->statutrequettes()->attach($id_staut);


        return response()->json([
            'message' => 'تم تسجيل الطلب بنجاح',
            'data' => $requette,
        ], 201);
    }


    public function requetteNTByTr($tr_id)
    {



        $requettes = Requette::with([
            'dossier',
            'dossier.pjs',
            'dossier.avis',
            'dossier.pjs.affaire',
            'dossier.detenu',
            'dossier.affaires',
            'userParquetObjet:id,name',
            'dossier.affaires.tribunal',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
            'dossier.naturedossier',
            'dossier.typedossier',
            'dossier.objetdemande',
            'dossier.detenu.nationalite',
            'dossier.prison',
            'dossier.garants',
            'tribunal',
            'typerequette'
        ])->where('tribunal_id', $tr_id)->where('etat', 'TR')->where(function ($query) {
            $query->where('etat_tribunal', '!=', 'TR')
                ->orWhereNull('etat_tribunal');
        })->orderBy('requettes.numero', 'desc')->get();

        return new RequetteResource($requettes);
    }

    /* public function requetteByTr($tr_id)
    {



        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'userParquetObjet:id,name',

            'dossier.affaires',
            'dossier.affaires.tribunal',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
            'dossier.naturedossier',
            'dossier.typedossier',
            'dossier.detenu.nationalite',
            'dossier.prison',
            'dossier.garants',
            'tribunal',
            'typerequette'
        ])->where('tribunal_id', $tr_id)->where('etat', 'TR')->orderBy('requettes.numero', 'desc')->get();

        return new RequetteResource($requettes);
    }*/
    public function requetteByTr($tr_id)
    {
        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'userParquetObjet:id,name',

            'dossier.affaires',
            'dossier.affaires.tribunal',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
            'dossier.naturedossier',
            'dossier.typedossier',
            'dossier.detenu.nationalite',
            'dossier.prison',
            'dossier.garants',
            'tribunal',
            'typerequette'
        ])
            ->withCount('pjs') // ← AJOUT : ajoute "pjs_count" à chaque requête
            ->where('tribunal_id', $tr_id)
            ->where('etat', 'TR')
            ->orderBy('requettes.numero', 'desc')
            ->get();

        return new RequetteResource($requettes);
    }

    public function getNTRequettes()
    {
        //
        $requettes = Requette::where('etat', 'NT')->with([
            'dossier',
            'dossier.detenu',
            'dossier.detenu.profession',
            'dossier.detenu.nationalite',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'dossier.affaires.tribunal',
            'dossier.prison',
            'dossier.requettes',
            'dossier.pjs',
            'dossier.pjs.affaire',
            'tribunal',
            'typerequette',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
        ])->get();

        return new RequetteResource($requettes);
    }

    public function getTRRequettes()
    {
        //
        $requettes = Requette::where('etat', 'TR')->whereHas('typerequette', function ($query) {
            $query->where('cat', 'CAT-2');
        })->with([
            'dossier',
            'dossier.detenu',
            'dossier.detenu.profession',
            'dossier.detenu.nationalite',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'dossier.affaires.tribunal',
            'dossier.prison',
            'dossier.requettes',
            'dossier.pjs',
            'dossier.pjs.affaire',
            'tribunal',
            'typerequette',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
        ])->orderBy('id', 'desc')->get();

        return new RequetteResource($requettes);
    }
    // ========================================================================
    // Écran dossier-export.component : toutes les requêtes TR, SANS restriction
    // typerequette.cat = 'CAT-2' (contrairement à getTRRequettes())
    // ========================================================================
    public function dossierExportServerSide(Request $request)
    {
        $query = $this->buildDossierExportQuery($request->input('filters', []));

        return $this->serverSideRows(
            $request,
            $query,
            ['numero', 'date', 'id'], // colonnes triables autorisées côté SQL
            ['id', 'desc'],
        );
    }

    public function exportDossierExport(Request $request)
    {
        $filters   = $request->input('filters', []);
        $requettes = $this->buildDossierExportQuery($filters)
            ->orderBy('id', 'desc')
            ->get();

        return Excel::download(new BoDemandesExport($requettes), 'export-requettes.xlsx');
    }

    private function buildDossierExportQuery(array $f): Builder
    {
        // Reprend exactement les relations de getTRRequettes(), mais sans le
        // whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-2'))
        $query = Requette::where('etat', 'TR')->with([
            'dossier',
            'dossier.detenu',
            'dossier.detenu.profession',
            'dossier.detenu.nationalite',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'dossier.affaires.tribunal',
            'dossier.prison',
            'dossier.requettes',
            'dossier.pjs',
            'dossier.pjs.affaire',
            'tribunal',
            'typerequette',
            'statutrequettes' => function ($query) {
                $query->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
        ]);

        if (!empty($f['numero_dapg'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
            });
        }

        if (!empty($f['nom_detenu'])) {
            $query->whereHas('dossier.detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
            });
        }

        if (!empty($f['numero_affaire'])) {
            $query->whereHas('dossier.affaires', function ($q) use ($f) {
                $q->whereRaw(
                    "CONCAT(numero, '/', code, '/', annee) like ?",
                    ['%' . $f['numero_affaire'] . '%'],
                );
            });
        }

        if (!empty($f['tribunal_id'])) {
            $query->where('tribunal_id', $f['tribunal_id']);
        }

        if (!empty($f['typedossier'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('typedossier_id', $f['typedossier']);
            });
        }

        if (!empty($f['naturedossier'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('naturedossiers_id', $f['naturedossier']); // ⚠️ avec le "s"
            });
        }

        if (!empty($f['date_debut'])) {
            $query->whereDate('date', '>=', $f['date_debut']);
        }

        if (!empty($f['date_fin'])) {
            $query->whereDate('date', '<=', $f['date_fin']);
        }

        return $query;
    }
    public function getPjs($requetteId)
    {
        $requette = Requette::with('pjs')->findOrFail($requetteId);
        return response()->json($requette->pjs);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //

        $requette = Requette::with([
            'tribunal',
            'typerequette',
            'statutrequettes',
            'dossier',
            'pjs',
            'pjs.affaire',
        ])->findOrFail($id);

        return new RequetteResource($requette);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $user = Auth::user();

        // Vérification des permissions
        if (!$user || $user->role_id != 3 || $user->groupe_id != 1) {
            return response()->json(['message' => 'غير مسموح لك بالقيام بهذا الإجراء'], 403);
        }

        $requette = Requette::find($id);

        if (!$requette) {
            return response()->json(['message' => 'الطلب غير موجود'], 404);
        }

        try {
            return DB::transaction(function () use ($requette) {
                // --- NOUVEAU : Nettoyage de l'historique de la requête ---
                DB::table('historiques_operations')->where('requette_id', $requette->id)->delete();
                // --------------------------------------------------------
                // 1. Supprimer les relations dans la table pivot (statuts)
                $requette->statutrequettes()->detach();

                // 2. Supprimer les PJs liées à cette requête
                // Note: Si vous avez des fichiers physiques, il faudrait aussi les supprimer du stockage ici
                $requette->pjs()->delete();

                // 3. Supprimer la requête
                $requette->delete();

                return response()->json(['message' => 'تم الحذف بنجاح'], 200);
            });
        } catch (\Exception $e) {
            return response()->json(['message' => 'خطأ أثناء الحذف', 'error' => $e->getMessage()], 500);
        }
    }

    public function storeAntecedentRequette(Request $request, $requette_id)
    {

        // 1. Logique métier immédiate (Base de données)
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;
        $dossier_original = Dossier::findOrFail($request->antecedant_id);
        if (is_null($dossier_original->numero_dapg)) {

            $dossier_original->numero_dapg = $dossier->numero_dapg;
            $dossier_original->save();
        }

        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }

        $dossier->has_antecedent = $request->has_antecedent;
        $dossier->antecedant_id = $request->antecedant_id;
        $dossier->user_id = $request->user_id;

        $dossier->save();


        // 4. Finalisation des statuts (Logique métier immédiate)
        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        if ($request->statutRequette == 'OK') {
            $requette->etat_tribunal = 'TR';
            $requette->date_etat_tribunal = now()->format('Y-m-d H:i:s.v');
            // $requette->user_tribunal = $request->user_tribunal;
            $requette->user_tribunal = $request->user_tribunal ?? $request->user_id ?? Auth::id();
            $requette->dossier()->update([
                'etat' => 'OK',
                'tr_tribunal' => 'OK',

            ]);
            $requette->save();
        }
        $requette->statutrequettes()->attach([$id_staut]);




        /*
        $requette->etat_tribunal = 'TR';
        $requette->date_etat_tribunal = now()->format('Y-m-d H:i:s.v');
        $requette->user_tribunal = $request->user_tribunal;
        $requette->dossier()->update([
            'etat' => 'OK',
            'tr_tribunal' => 'OK',

        ]);
        $requette->save();*/

        return response()->json([
            'message' => 'تم تسجيل الطلب بنجاح',
            'data' => $dossier,
        ], 201);
    }

    /**
     * Annule le rattachement (الضم) d'un dossier antécédent effectué via
     * storeAntecedentRequette(). Contrairement au cas "dossiers", ici on ne
     * supprime rien : on remet la requête et son dossier à leur état initial
     * (celui juste après la création de la requête, avant tout ضم).
     */
    /*public function annulerAntecedentRequette($requette_id)
    {
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;

        if (!$dossier) {
            return response()->json(['message' => 'Dossier not found'], 404);
        }

        if ($dossier->has_antecedent !== 'OUI') {
            return response()->json([
                'message' => 'هذا الملف ليس ملفا مضموما، لا يمكن إلغاء الضم',
            ], 422);
        }

        // --- Remise à l'état initial de la requête ---
        $requette->etat = "TR";
        $requette->etat_greffe = "KO";
        $requette->etat_parquet = "KO";
        $requette->save();

        // --- Remise à l'état initial du dossier, et annulation du lien d'antécédent ---
        $requette->dossier()->update([
            'etat' => 'NT',
            'tr_tribunal' => 'NT',
            'has_antecedent' => null,
            'antecedant_id' => null,
        ]);

        // --- Ajout du statut KO à l'historique des statuts de la requête ---
        $id_statut = StatutRequette::where('code', 'KO')->value('id');
        if ($id_statut) {
            $requette->statutrequettes()->attach($id_statut);
        }

        return response()->json([
            'message' => 'تم إلغاء الضم بنجاح',
            'data' => $requette->fresh('dossier'),
        ], 200);
    }*/
    public function annulerAntecedentRequette($requette_id, OperationService $operationService)
    {
        $lock = Cache::lock("annuler_antecedent_requette_{$requette_id}", 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'عملية إلغاء الضم جارية بالفعل لهذا الطلب'], 409);
        }

        try {
            $requette = Requette::with('dossier')->findOrFail($requette_id);
            $dossier = $requette->dossier;

            if (!$dossier) {
                return response()->json(['message' => 'Dossier not found'], 404);
            }

            if ($dossier->has_antecedent !== 'OUI') {
                return response()->json([
                    'message' => 'هذا الملف ليس ملفا مضموما، لا يمكن إلغاء الضم',
                ], 422);
            }

            DB::transaction(function () use ($requette, $operationService) {
                // --- Annulation de ce que storeAntecedentRequette() a modifié sur la requête ---
                $requette->etat_tribunal = null;
                $requette->date_etat_tribunal = null;
                $requette->user_tribunal = null;
                $requette->save();

                // --- Remise à l'état initial du dossier + suppression du lien d'antécédent ---
                $requette->dossier()->update([
                    'etat' => 'NT',
                    'tr_tribunal' => 'NT',
                    'has_antecedent' => null,
                    'antecedant_id' => null,
                ]);

                // --- Statut KO (dernier statut) ---
                $id_statut = StatutRequette::where('code', 'KO')->value('id');
                if ($id_statut) {
                    $requette->statutrequettes()->attach($id_statut);
                }

                // --- Historique ---
                $operationService->logOperation(
                    $requette->dossier_id,
                    'TR-ANNULER-ANTECEDENT',
                    $requette->id,
                    (int) Auth::id()
                );
            });

            return response()->json([
                'message' => 'تم إلغاء الضم بنجاح',
                'data' => $requette->fresh(['dossier', 'statutrequettes']),
            ], 200);
        } finally {
            $lock->release();
        }
    }
    public function AdminMakeRequetteDone(Request $request, $requette_id)
    {
        $requette = Requette::findOrFail($requette_id);
        $dossier = $requette->dossier;
        $requette->etat_tribunal = 'TR';
        $requette->date_etat_tribunal = now()->format('Y-m-d H:i:s.v');
        $requette->user_tribunal = $request->user_tribunal;
        $requette->dossier()->update([
            'etat' => 'OK',
            'date_etat_ok' => now()->format('Y-m-d H:i:s.v'),
            'tr_tribunal' => 'OK',
            'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),

        ]);
        $requette->save();

        // 5. Réponse Immédiate
        return response()->json([
            'message' => 'Statut mis à jour. L\'upload des documents a démarré en arrière-plan.',
            'data' => $requette
        ], 200);
    }


    public function reForwardRequetteToGreffe(Request $request,  Requette $requette, OperationService $operationService)
    {
        // $dossier = Dossier::findOrFail($dossier_id);

        $requette->date_envoi_greffe = now()->format('Y-m-d H:i:s.v');
        $requette->etat_greffe = "NT";
        $requette->nbr_redirection += 1; // Ou $dossier->nbr_redirection++
        $requette->observation_redirection = $request->observation_redirection;

        $requette->save();

        $userId = (int) Auth::id();
        $operationService->logOperation(
            $requette->dossier_id,
            'TR-ENVOI-TO-GREFFE',
            $requette->id,
            (int) Auth::id(),
            $requette->observation_redirection
        );

        return new RequetteResource($requette);
    }

    public function uploadOnePj(Request $request, $requette_id)
    {
        $request->validate([
            'file' => 'required|file|mimes:pdf|max:153600',
            'type' => 'required|string',
            'affaire_id' => 'nullable|integer'
        ]);
        $lockKey = "upload-one-pj-requette-{$requette_id}-{$request->type}" . ($request->affaire_id ? "-{$request->affaire_id}" : '');
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Un envoi est déjà en cours pour ce document.'], 429);
        }

        try {
            $requette = Requette::findOrFail($requette_id);
            $dossier_id = $requette->dossier_id; // On récupère le dossier parent

            $file = $request->file('file');
            $path = $file->store('temp/openbee_uploads');

            $fileMappings = [
                'copie_cat2' => 6,
                'copie_demande' => 7,
                'copie_decision' => 5,
                'copie_cin' => 4,
                'copie_mp' => 3,
                'copie_non_recours' => 2,
                'copie_social' => 1,
            ];

            $fileData = [[
                'path' => $path,
                'typepjId' => $fileMappings[$request->type],
                'affaireId' => $request->affaire_id,
                'fieldName' => $request->type,
                'originalName' => $file->getClientOriginalName(),
                'context_requette_id' => $requette->id, // Important pour le suivi
            ]];

            // Lancer le job immédiatement
            UploadDossierPJsJob::dispatch($dossier_id, $fileData, [])->onQueue('openbee_uploads');

            return response()->json(['message' => 'Fichier en cours de traitement']);
        } finally {
            $lock->release();
        }
    }

    public function updateInfosOnly(Request $request, $id, OperationService $operationService)

    {

        //   \Log::debug('***********Modification Personelle des Requettes **************** :', $request->all());


        $requette = Requette::findOrFail($id);
        $dossier = $requette->dossier;
        $detenu = $dossier->detenu;

        // Mise à jour Détenu
        /*$detenu->update($request->only([
            'nom',
            'prenom',
            'datenaissance',
            'nompere',
            'nommere',
            'cin',
            'adresse',
            'genre',
            'nationalite_id'
        ]));*/
        $request->validate([
            'nom' => 'sometimes|required|string',
            'nationalite_id' => 'nullable|integer|exists:nationalites,id',
        ]);

        $detenu->update($request->only([
            'nom',
            'prenom',
            'datenaissance',
            'lieunaissance',
            'nompere',
            'nommere',
            'cin',
            'adresse',
            'telephone',
            'genre',
            'nationalite_id'
        ]));

        // Mise à jour Dossier
        // Mise à jour Dossier
        $dossier->numeromp = $request->numeromp ?? $dossier->numeromp;



        $dossier->prison_id = is_numeric($request->prison_id) ? (int) $request->prison_id : null;
        $dossier->numero_detention = $request->numerolocal ?: null;
        $dossier->date_sortie = $request->date_sortie ?: null;

        $nature = (int) $request->naturedossiers_id;
        if ((int) $dossier->typedossier_id === 1 && in_array($nature, [1, 2], true)) {
            $dossier->naturedossiers_id = $nature;
            $dossier->objetdemande_id = ($nature === 2 && is_numeric($request->objetdemande_id))
                ? (int) $request->objetdemande_id
                : null;
        } else {
            $dossier->naturedossiers_id = 1;
            $dossier->objetdemande_id = null;
        }

        $dossier->save();

        // ← AJOUT : historique seulement si une donnée a réellement changé
        if ($detenu->wasChanged() || $dossier->wasChanged()) {
            $operationService->logOperation(
                $dossier->id,
                'TR-EDIT-INFOS-DOSSIER',
                $requette->id,
                (int) Auth::id()
            );
        }
        /*  $dossier->update($request->only([
            'numeromp',
            'prison_id'
        ]));*/

        return response()->json(['message' => 'Mise à jour réussie']);
    }

    /* public function recevoirRequetteCAT2(Request $request, $id)
    {
        $requette = Requette::with('typerequette')->findOrFail($id);

        if (!$requette->typerequette || $requette->typerequette->cat !== 'CAT-2') {
            return response()->json([
                'message' => 'Action non autorisée. Cette opération est réservée aux requêtes de catégorie CAT-2.'
            ], 403);
        }

        if ($requette->tr_dapg !== 'OK') {
            $requette->tr_dapg = 'OK';
            $requette->date_tr_dapg = now()->format('Y-m-d H:i:s.v');
            $requette->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تسلم الإجراء بنجاح',
            'data' => $requette->only(['id', 'numero', 'etat', 'tr_dapg', 'date_tr_dapg']),
        ], 200);
    }
*/
    public function recevoirRequetteCAT2(Request $request, $id, OperationService $operationService)
    {
        $requette = Requette::with('typerequette')->findOrFail($id);

        if (!$requette->typerequette || $requette->typerequette->cat !== 'CAT-2') {
            return response()->json([
                'message' => 'Action non autorisée. Cette opération est réservée aux requêtes de catégorie CAT-2.'
            ], 403);
        }

        if ($requette->tr_dapg !== 'OK') {
            $requette->tr_dapg = 'OK';
            $requette->date_tr_dapg = now()->format('Y-m-d H:i:s.v');
            $requette->save();

            // ← AJOUT : historique de l'opération
            $operationService->logOperation(
                $requette->dossier_id,
                'DAPG-RECEVOIR-DOSSIER',
                $requette->id,
                (int) Auth::id()
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تسلم الإجراء بنجاح',
            'data' => $requette->only(['id', 'numero', 'etat', 'tr_dapg', 'date_tr_dapg']),
        ], 200);
    }


    /** إرجاع الاجراء من طرف الوزارة إلى المحكمة (CAT-2) */
    public function retournerRequetteCAT2(Request $request, $id, OperationService $operationService)
    {
        $validated = $request->validate([
            'observation' => 'required|string',
        ], [
            'observation.required' => 'المرجو إدخال سبب الارجاع',
        ]);

        return DB::transaction(function () use ($id, $validated, $operationService) {
            $requette = Requette::with('typerequette')->lockForUpdate()->findOrFail($id);

            if ($requette->typerequette?->cat !== 'CAT-2') {
                return response()->json(['message' => 'هذه العملية خاصة بإجراءات استكمال الملف'], 403);
            }
            if ($requette->tr_dapg === 'OK') {
                return response()->json(['message' => 'تم تسلم هذا الإجراء مسبقاً، لا يمكن إرجاعه'], 422);
            }
            if ($requette->etat_tribunal !== 'TR') {
                return response()->json(['message' => 'هذا الإجراء لم ينجز بعد من طرف المحكمة'], 422);
            }

            // --- Réinitialisation : tribunal ---
            $requette->etat_tribunal = null;
            $requette->date_etat_tribunal = null;
            $requette->user_tribunal = null;

            // --- Réinitialisation : greffe ---
            $requette->etat_greffe = 'KO';
            $requette->date_envoi_greffe = null;
            $requette->date_etat_greffe = null;
            $requette->user_greffe = null;
            $requette->motif_greffe_id = null;
            $requette->observation_greffe = null;
            $requette->date_observation_greffe = null;
            $requette->nbr_redirection = 1;
            $requette->observation_redirection = null;
            $requette->redirecton_greffe_sglb_tr = false;
            $requette->date_redirecton_greffe_sglb_tr = null;
            $requette->observation_redirecton_greffe_sglb_tr = null;

            // --- Réinitialisation : parquet ---
            $requette->etat_parquet = 'KO';
            $requette->date_envoi_parquet = null;
            $requette->date_etat_parquet = null;
            $requette->user_parquet = null;

            // --- Retour DAPG (bandeau edit-requettes-tribunal) ---
            $requette->etat_retour_dapg_tr = 'KO';
            $requette->date_retour_dapg_tr = now()->format('Y-m-d H:i:s.v');
            $requette->observation_retour_dapg_tr = $validated['observation'];
            $requette->nbr_redirections_dapg_tr = ($requette->nbr_redirections_dapg_tr ?? 1) + 1;
            $requette->save();

            // --- Statut KO (dernier statut) ---
            $id_statut = StatutRequette::where('code', 'KO')->value('id');
            if ($id_statut) {
                $requette->statutrequettes()->attach($id_statut);
            }

            // --- Historique ---
            $operationService->logOperation(
                $requette->dossier_id,
                'DAPG-RETOURNER-REQUETTE',
                $requette->id,
                (int) Auth::id(),
                $validated['observation']
            );

            return response()->json([
                'success' => true,
                'message' => 'تم إرجاع الإجراء بنجاح',
                'data' => $requette->only(['id', 'numero', 'etat_tribunal', 'etat_retour_dapg_tr', 'date_retour_dapg_tr', 'observation_retour_dapg_tr']),
            ], 200);
        });
    }

    // ========================================================================
    // Écran 1 : requettes.component (vue globale, toutes requêtes)
    // ========================================================================
    public function requettesServerSide(Request $request)
    {
        $query = $this->buildRequettesQuery($request->input('filters', []), false);

        // Tri par الاسم الكامل (nom puis prénom du détenu)
        $tri = $request->input('sortModel.0');
        if (($tri['colId'] ?? null) === 'nom_complet') {
            $sens = ($tri['sort'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
            // Nom réel de la table des détenus, lu depuis la relation Dossier::detenu()
            $tableDetenus = (new Dossier())->detenu()->getRelated()->getTable();

            foreach (['nom', 'prenom'] as $colonne) {
                $query->orderBy(
                    Dossier::select("$tableDetenus.$colonne")
                        ->join($tableDetenus, "$tableDetenus.id", '=', 'dossiers.detenu_id')
                        ->whereColumn('dossiers.id', 'requettes.dossier_id')
                        ->limit(1),
                    $sens
                );
            }
            $request->merge(['sortModel' => []]); // tri déjà appliqué
        }

        return $this->serverSideRows(
            $request,
            $query,
            ['numero', 'date', 'id'],
            ['id', 'desc'],
        );
    }

    // ========================================================================
    // Écran 2 : nt-requettes.component (exclut toujours tr_dapg == 'OK')
    // ========================================================================
    public function ntRequettesServerSide(Request $request)
    {
        $query = $this->buildRequettesQuery($request->input('filters', []), true);

        // nt-requettes.component : ne lister que les requêtes de catégorie CAT-2
        $query->whereHas('typerequette', function ($q) {
            $q->where('cat', 'CAT-2');
        });

        return $this->serverSideRows(
            $request,
            $query,
            ['numero', 'date', 'id'],
            ['id', 'desc'],
        );
    }

    private function buildRequettesQuery(array $f, bool $forceExcludeRecues): Builder
    {
        $query = \App\Models\Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'tribunal',
            'typerequette',
            'statutrequettes' => function ($q) {
                $q->orderBy('requette_statut_requette.created_at', 'desc')->limit(1);
            },
        ]);

        if ($forceExcludeRecues) {
            // nt-requettes.component : toujours exclure les requêtes déjà reçues
            $query->where(function ($q) {
                $q->whereNull('tr_dapg')->orWhere('tr_dapg', '!=', 'OK');
            });
        } elseif (!empty($f['reception_dapg'])) {
            // التسلم من طرف الوزارة : OUI = تم تسلمها | NON = لم يتم تسلمها بعد
            if ($f['reception_dapg'] === 'OUI') {
                $query->where('tr_dapg', 'OK');
            } elseif ($f['reception_dapg'] === 'NON') {
                $query->where(function ($q) {
                    $q->whereNull('tr_dapg')->orWhere('tr_dapg', '!=', 'OK');
                });
            }
        }

        // التي تم ارجاعها : uniquement les requêtes retournées par la DAPG (date de retour renseignée)
        // ALL = toutes | KO = pas encore refaites | OK = refaites
        if (!empty($f['retour_dapg'])) {
            $query->whereNotNull('date_retour_dapg_tr');
            if ($f['retour_dapg'] === 'ALL') {
                $query->whereIn('etat_retour_dapg_tr', ['KO', 'OK']);
            } else {
                $query->where('etat_retour_dapg_tr', $f['retour_dapg']);
            }
        }

        // نوع الاجراء : CAT-1 = طلبات تهيء ملف | CAT-2 = الاجوبة
        if (!empty($f['cat_requette'])) {
            $query->whereHas('typerequette', function ($q) use ($f) {
                $q->where('cat', $f['cat_requette']);
            });
        }

        // تاريخ الانجاز (من طرف ن ع) : uniquement les requêtes منجزة
        if (!empty($f['date_realisation_debut']) || !empty($f['date_realisation_fin'])) {
            $query->where('etat_tribunal', 'TR');
        }

        // Filtres من / الى : تاريخ الانجاز et تاريخ التسلم
        $periodes = [
            'date_realisation' => 'date_etat_tribunal',
            'date_reception'   => 'date_tr_dapg',
        ];
        foreach ($periodes as $filtre => $colonne) {
            if (!empty($f[$filtre . '_debut'])) {
                $query->whereDate($colonne, '>=', $f[$filtre . '_debut']);
            }
            if (!empty($f[$filtre . '_fin'])) {
                $query->whereDate($colonne, '<=', $f[$filtre . '_fin']);
            }
        }

        if (!empty($f['numero'])) {
            $query->where('numero', 'like', '%' . $f['numero'] . '%');
        }

        if (!empty($f['nom_detenu'])) {
            $query->whereHas('dossier.detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
            });
        }

        if (!empty($f['numero_affaire'])) {
            $query->whereHas('dossier.affaires', function ($q) use ($f) {
                // Reproduit `${numero}/${code}/${annee}` comme dans buildBoDemandesQuery
                $q->whereRaw(
                    "CONCAT(numero, '/', code, '/', annee) like ?",
                    ['%' . $f['numero_affaire'] . '%'],
                );
            });
        }

        if (!empty($f['numeromp'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numeromp', 'like', '%' . $f['numeromp'] . '%');
            });
        }

        if (!empty($f['numero_dapg'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
            });
        }

        if (!empty($f['startDate'])) {
            $query->whereDate('date', '>=', $f['startDate']);
        }

        if (!empty($f['endDate'])) {
            $query->whereDate('date', '<=', $f['endDate']);
        }

        if (!empty($f['tribunal'])) {
            $query->whereHas('tribunal', function ($q) use ($f) {
                $q->where('libelle', $f['tribunal']);
            });
        }

        if (!empty($f['typerequette'])) {
            $query->whereHas('typerequette', function ($q) use ($f) {
                $q->where('libelle', $f['typerequette']);
            });
        }

        if (!empty($f['typedossier'])) {
            $query->whereHas('dossier.typedossier', function ($q) use ($f) {
                $q->where('libelle', $f['typedossier']);
            });
        }

        if (!empty($f['statutrequettes'])) {
            $code = $f['statutrequettes'];

            // Ne matche que si le CODE DU STATUT LE PLUS RÉCENT est celui demandé
            // (et pas n'importe lequel des statuts historiques de la requête)
            $query->whereExists(function ($sub) use ($code) {
                $sub->select(DB::raw(1))
                    ->from('requette_statut_requette as rsr')
                    ->join('statut_requettes as sr', 'sr.id', '=', 'rsr.statut_requette_id')
                    ->whereColumn('rsr.requette_id', 'requettes.id')
                    ->where('sr.code', $code)
                    ->where('rsr.created_at', function ($maxSub) {
                        $maxSub->selectRaw('MAX(rsr2.created_at)')
                            ->from('requette_statut_requette as rsr2')
                            ->whereColumn('rsr2.requette_id', 'rsr.requette_id');
                    });
            });
        }

        return $query;
    }

    public function getAllTypeRequettes()
    {
        return response()->json(['data' => TypeRequette::all()]);
    }


    // ========================================================================
    // Écran 1 : list-add-demande-copie-to-requettes (copie_demande_envoyee=false forcé)
    // ========================================================================
    public function listAddDemandeCopieToRequettesServerSide(Request $request)
    {
        $query = $this->buildBoDemandesQuery($request->input('filters', []), true);

        return $this->serverSideRows(
            $request,
            $query,
            ['numero', 'date', 'id'],
            ['id', 'desc'],
        );
    }

    public function exportListAddDemandeCopieToRequettes(Request $request)
    {
        $filters   = $request->input('filters', []);
        $requettes = $this->buildBoDemandesQuery($filters, true)->get();

        return Excel::download(new BoDemandesExport($requettes), 'liste-requettes.xlsx');
    }

    // ========================================================================
    // Écran 2 : list-all-bo-demandes (switch copie_demande_envoyee optionnel)
    // ========================================================================
    public function listAllBoDemandesServerSide(Request $request)
    {
        $query = $this->buildBoDemandesQuery($request->input('filters', []), false);

        return $this->serverSideRows(
            $request,
            $query,
            ['numero', 'date', 'id'],
            ['id', 'desc'],
        );
    }

    public function exportListAllBoDemandes(Request $request)
    {
        $filters   = $request->input('filters', []);
        $requettes = $this->buildBoDemandesQuery($filters, false)->get();

        return Excel::download(new BoDemandesExport($requettes), 'liste-requettes.xlsx');
    }

    private function buildBoDemandesQuery(array $f, bool $forceExcludeCopieEnvoyee): Builder
    {
        $query = \App\Models\Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'tribunal',
            'typerequette',
        ]);

        if ($forceExcludeCopieEnvoyee) {
            $query->where('copie_demande_envoyee', false);
        } elseif (!empty($f['copie_demande_envoyee'])) {
            $query->where('copie_demande_envoyee', true);
        }

        if (!empty($f['numero_dapg'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
            });
        }

        if (!empty($f['nom_detenu'])) {
            $query->whereHas('dossier.detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
            });
        }

        if (!empty($f['numero_affaire'])) {
            $query->whereHas('dossier.affaires', function ($q) use ($f) {
                // Reproduit exactement `${numero}/${code}/${annee}` du filtre JS
                $q->whereRaw(
                    "CONCAT(numero, '/', code, '/', annee) like ?",
                    ['%' . $f['numero_affaire'] . '%'],
                );
            });
        }

        if (!empty($f['tribunal_id'])) {
            $query->where('tribunal_id', $f['tribunal_id']);
        }

        if (!empty($f['typedossier'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('typedossier_id', $f['typedossier']);
            });
        }

        if (!empty($f['naturedossier'])) {
            $query->whereHas('dossier', function ($q) use ($f) {
                $q->where('naturedossiers_id', $f['naturedossier']); // ⚠️ avec le "s"
            });
        }

        if (!empty($f['date_debut'])) {
            $query->whereDate('date', '>=', $f['date_debut']);
        }

        if (!empty($f['date_fin'])) {
            $query->whereDate('date', '<=', $f['date_fin']);
        }

        return $query;
    }

    /**
     * 2-ter. Choix شهادة ضبطية (par affaire)
     * $keepUserDate = true en modification : on garde l'utilisateur/date de la 1ère validation
     */
    private function saveChoixNonRecours(Request $request, $dossier, $userId, bool $keepUserDate = false): void
    {
        if (!$dossier || !$request->has('has_choix_non_recours')) {
            return;
        }

        foreach ($request->has_choix_non_recours as $affaireId => $hasChoix) {
            $affaire = $dossier->affaires()->where('affaires.id', $affaireId)->first();
            if (!$affaire) {
                continue;
            }

            $hasChoixBool = filter_var($hasChoix, FILTER_VALIDATE_BOOLEAN);

            $affaire->has_choix_non_recours = $hasChoixBool;
            $affaire->choix_non_recours_id = $hasChoixBool
                ? ($request->choix_non_recours_id[$affaireId] ?? null)
                : null;
            $affaire->observation_non_recours = $hasChoixBool
                ? ($request->observation_non_recours[$affaireId] ?? null)
                : null;

            // Utilisateur + date (zones إمضاء / التاريخ de la الشهادة الضبطية)
            if (!$hasChoixBool) {
                $affaire->user_choix_non_recours_id = null;
                $affaire->date_choix_non_recours = null;
            } elseif (!$keepUserDate || !$affaire->user_choix_non_recours_id) {
                $affaire->user_choix_non_recours_id = $userId;
                $affaire->date_choix_non_recours = now()->format('Y-m-d H:i:s.v');
            }

            $affaire->save();
        }
    }

    /**
     * Modification d'une affaire déjà traitée (TR) — bloc « هل تتوفرون على شهادة ضبطية » :
     * réponse نعم/لا, champs cassation et fichier copie_non_recours.
     * N'envoie aucune post-action au Job : l'état TR et sa date ne changent pas.
     */
    private function saveNonRecoursModification(Request $request, $dossier, $requetteId = null): void
    {
        if (!$dossier) {
            return;
        }

        // Réponse نعم/لا + cassation (même logique que le bloc 2-bis)
        if ($request->has('has_non_recours')) {
            foreach ($request->has_non_recours as $affaireId => $hasNonRecours) {
                $affaire = $dossier->affaires()->where('affaires.id', $affaireId)->first();
                if (!$affaire) {
                    continue;
                }

                $hasNonRecoursBool = filter_var($hasNonRecours, FILTER_VALIDATE_BOOLEAN);
                $affaire->has_non_recours = $hasNonRecoursBool;

                if (!$hasNonRecoursBool) {
                    $affaire->numero_cassation = $request->numero_cassation[$affaireId] ?? null;
                    $affaire->numero_envoi_cassation = $request->numero_envoi_cassation[$affaireId] ?? null;
                    $affaire->date_envoi_cassation = $request->date_envoi_cassation[$affaireId] ?? null;
                } else {
                    $affaire->numero_cassation = null;
                    $affaire->numero_envoi_cassation = null;
                    $affaire->date_envoi_cassation = null;
                }

                $affaire->save();
            }
        }

        // Fichier copie_non_recours (par affaire) → Job OpenBee, sans post-action
        if ($request->hasFile('copie_non_recours')) {
            $files = $request->file('copie_non_recours');
            $filesArray = is_array($files) ? $files : [null => $files];
            $filesToProcess = [];

            foreach ($filesArray as $affaireIdKey => $file) {
                if ($file) {
                    $fileData = [
                        'path' => $file->store('temp/openbee_uploads'),
                        'typepjId' => 2,
                        'affaireId' => is_numeric($affaireIdKey) ? (int) $affaireIdKey : null,
                        'fieldName' => 'copie_non_recours',
                        'originalName' => $file->getClientOriginalName(),
                    ];
                    if ($requetteId) {
                        $fileData['context_requette_id'] = $requetteId;
                    }
                    $filesToProcess[] = $fileData;
                }
            }

            if (!empty($filesToProcess)) {
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, [])->onQueue('openbee_uploads');
            }
        }
    }

    /** تعذر إنجاز المطلوب في الآن (R) : CAT-1 → requettes + dossiers / CAT-2 → requettes */
    public function observationGreffe(Request $request, $requette_id, OperationService $operationService)
    {
        $validated = $request->validate([
            'motif_greffe_id'    => 'required|integer|exists:motifs_greffe,id',
            'observation_greffe' => 'nullable|string',
        ], [
            'motif_greffe_id.required' => 'المرجو اختيار السبب',
        ]);

        $motif = MotifGreffe::find($validated['motif_greffe_id']);
        if ($motif->code === 'AUTRE' && blank($validated['observation_greffe'] ?? null)) {
            throw ValidationException::withMessages(['observation_greffe' => 'المرجو إدخال الملاحظة']);
        }

        $requette = Requette::with(['typerequette', 'dossier'])->findOrFail($requette_id);
        if ($requette->etat_greffe === 'TR') {
            return response()->json(['message' => 'تم إنجاز هذا الإجراء مسبقاً'], 422);
        }

        $data = [
            'motif_greffe_id'         => $motif->id,
            'observation_greffe'      => $validated['observation_greffe'] ?? null,
            'date_observation_greffe' => now()->format('Y-m-d H:i:s.v'),
        ];

        /*DB::transaction(function () use ($requette, $data) {
            foreach ($data as $k => $v) {
                $requette->{$k} = $v;
            }
            $requette->save();

            // R de CAT-1 : on met aussi à jour le dossier
            if ($requette->typerequette?->cat === 'CAT-1' && $requette->dossier) {
                foreach ($data as $k => $v) {
                    $requette->dossier->{$k} = $v;
                }
                $requette->dossier->save();
            }
        });*/

        DB::transaction(function () use ($requette, $data, $motif, $operationService) {
            foreach ($data as $k => $v) {
                $requette->{$k} = $v;
            }
            $requette->save();

            // R de CAT-1 : on met aussi à jour le dossier
            if ($requette->typerequette?->cat === 'CAT-1' && $requette->dossier) {
                foreach ($data as $k => $v) {
                    $requette->dossier->{$k} = $v;
                }
                $requette->dossier->save();
            }

            // ← AJOUT : historique
            $operationService->logOperation(
                $requette->dossier_id,
                'TR-DIFFICULTE-GREFFE',
                $requette->id,
                (int) Auth::id(),
                $motif->libelle . ($data['observation_greffe'] ? ' - ' . $data['observation_greffe'] : '')
            );
        });

        return response()->json([
            'message' => 'تم تسجيل السبب بنجاح',
            'data' => $requette->only(['id', 'motif_greffe_id', 'observation_greffe', 'date_observation_greffe']),
        ]);
    }

    /** الارجاع لشعبة العفو والافراج المقيد بشروط (R) */
    public function redirectionGreffeToSglb(Request $request, $requette_id, OperationService $operationService)
    {
        $validated = $request->validate([
            'observation' => 'required|string',
        ], [
            'observation.required' => 'المرجو إدخال سبب الارجاع',
        ]);

        $requette = Requette::findOrFail($requette_id);
        if ($requette->etat_greffe === 'TR') {
            return response()->json(['message' => 'تم إنجاز هذا الإجراء مسبقاً'], 422);
        }

        $requette->nbr_redirecton_greffe_sglb_tr = ($requette->nbr_redirecton_greffe_sglb_tr ?? 1) + 1;
        $requette->date_envoi_greffe = null;
        $requette->etat_greffe = 'KO';
        $requette->redirecton_greffe_sglb_tr = true;
        $requette->date_redirecton_greffe_sglb_tr = now()->format('Y-m-d H:i:s.v');
        $requette->observation_redirecton_greffe_sglb_tr = $validated['observation'];
        $requette->save();
        // ← AJOUT : historique
        $operationService->logOperation(
            $requette->dossier_id,
            'TR-REFORWARD-GREFFE-TO-SG',
            $requette->id,
            (int) Auth::id(),
            $validated['observation']
        );
        return response()->json([
            'message' => 'تم الارجاع بنجاح',
            'data' => $requette->only(['id', 'etat_greffe', 'redirecton_greffe_sglb_tr', 'date_redirecton_greffe_sglb_tr', 'nbr_redirecton_greffe_sglb_tr', 'observation_redirecton_greffe_sglb_tr']),
        ]);
    }
}
