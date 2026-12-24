<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;

use App\Http\Traits\HasServerSideRowModel;
use App\Exports\DossiersTribunalExport;
use App\Exports\AllReceivedDossiersTrExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAntecedentDossierRequest;
use App\Http\Requests\StoreDossierRequest;
use App\Http\Requests\UpdateDossierGreffeRequest;
use App\Http\Requests\UpdateDossierRequest;
use App\Http\Resources\DossierResource;
use App\Jobs\UploadDossierPJsJob;
use App\Services\OpenBeeService;
use App\Models\Affaire;
use App\Models\Detenu;
use App\Models\Dossier;
use App\Models\Pj;
use App\Models\Prison;
use App\Models\Requette;
use App\Models\TypeRequette;
use App\Models\TypeDossier;
use App\Models\StatutRequette;
use App\Models\TypePj;
use App\Services\OperationService;
use Illuminate\Support\Facades\Log; // Import Log facade
use Illuminate\Validation\Rule;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\DossiersTrExport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use App\Models\MotifGreffe;
use App\Models\Tribunal;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class DossierController extends Controller
{

    // Types de PJ non supprimables (ajouter les ids ici)
    private const TYPES_PJ_NON_SUPPRIMABLES = [1, 7];

    use HasServerSideRowModel;

    public function dossiersTribunalServerSide(Request $request)
    {
        $query = $this->buildDossiersTribunalQuery($request->input('filters', []));

        return $this->serverSideRowsWithResource(
            $request,
            $query,
            DossierResource::class,
            ['numero', 'created_at', 'id'],
            ['id', 'desc'],
        );
    }

    public function exportDossiersTribunal(Request $request)
    {
        $filters  = $request->input('filters', []);
        $dossiers = $this->buildDossiersTribunalQuery($filters)
            ->orderBy('id', 'desc')
            ->get();

        return Excel::download(
            new DossiersTribunalExport($dossiers),
            'liste-dossiers-tribunal.xlsx',
        );
    }

    private function buildDossiersTribunalQuery(array $f): Builder
    {
        // ⚠️ tribunal_id vient du frontend (tribunal de l'utilisateur connecté),
        // contrainte de sécurité, pas un filtre optionnel du formulaire.
        $trId = $f['tribunal_id'] ?? null;

        $query = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])
            ->where('user_tribunal_id', $trId)
            ->where('categorie', 'CAT-1')
            ->where('originedossier', '!=', 'DAPG-ENCOURS')
            // Reprise des 2 conditions qui étaient en JS
            ->where(function ($q) {
                $q->whereNull('has_antecedent')->orWhere('has_antecedent', '!=', 'OUI');
            })
            ->where(function ($q) {
                $q->whereNull('tr_tribunal')->orWhere('tr_tribunal', '!=', 'OK');
            });

        // Filtre d'onglet (remplace le split client-side nonTraites/envoyeGreffe/traiteGreffe)
        if (!empty($f['etat_greffe'])) {
            $query->where('etat_greffe', $f['etat_greffe']);
        }

        if (!empty($f['numero'])) {
            $query->where('numero', 'like', '%' . $f['numero'] . '%');
        }

        if (!empty($f['numeromp'])) {
            $query->where('numeromp', 'like', '%' . $f['numeromp'] . '%');
        }

        if (!empty($f['typedossier_id'])) {
            $query->where('typedossier_id', $f['typedossier_id']);
        }

        if (!empty($f['naturedossier_id'])) {
            $query->where('naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }

        if (!empty($f['cin'])) {
            $query->whereHas('detenu', function ($q) use ($f) {
                $q->where('cin', 'like', '%' . $f['cin'] . '%');
            });
        }

        if (!empty($f['nom'])) {
            $query->whereHas('detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom'] . '%');
            });
        }

        if (!empty($f['dateDebut'])) {
            $query->whereDate('created_at', '>=', $f['dateDebut']);
        }

        if (!empty($f['dateFin'])) {
            $query->whereDate('created_at', '<=', $f['dateFin']);
        }

        // Filtre : ممثل ن.ع assigné au dossier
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
        // Filtre : état du dossier chez le ممثل ن.ع (منجز / غير منجز)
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
    /**
     * Display a listing of the resource.
     */


    public function dossierApresReponseRequette(Request $request, Requette $requette, Dossier $dossier)
    {
        $request->validate([
            'statutRequette' => 'required|exists:statut_requettes,code',
            'numeromp' => 'required',
            'copie_decision' => 'nullable|file|mimes:pdf|max:153600',
            'copie_cin' => 'nullable|file|mimes:pdf|max:153600',
            'copie_mp' => 'nullable|file|mimes:pdf|max:153600',
            'copie_non_recours' => 'nullable|file|mimes:pdf|max:153600',
            'copie_social' => 'nullable|file|mimes:pdf|max:153600',
        ]);

        $dossier->numeromp = $request->numeromp;
        $dossier->copie_decision = $request->copie_decision;
        $dossier->copie_cin = $request->copie_cin;
        $dossier->copie_mp = $request->copie_mp;
        $dossier->copie_non_recours = $request->copie_non_recours;
        $dossier->copie_social = $request->copie_social;

        $dossier->save();


        $id_staut = StatutRequette::where('code', $request->statutRequette)->value('id');
        $requette->statutrequettes()->attach([$id_staut]);

        return response()->json(['message' => 'Statut updated successfully', 'requette' => $requette->load('statutrequettes')]);
    }


    public function dossierByTr($tr_id)
    {
        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->where('user_tribunal_id', $tr_id)->where('categorie', 'CAT-1')->where('originedossier', '!=', 'DAPG-ENCOURS')->orderBy('id', 'desc')->get();

        return new DossierResource($dossiers);
    }

    public function dossierAntecedantByTr($tr_id)
    {
        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->where('user_tribunal_id', $tr_id)->where('categorie', 'CAT-1')->orderBy('id', 'desc')->get();

        return new DossierResource($dossiers);
    }
    public function index()
    {

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'prison',
            'objetdemande',
        ])->get();

        return new DossierResource($dossiers);
    }

    /*public function dossiersTr()
    {
        $dossiers = Dossier::with([
            'detenu',
            'affaires',
            'typedossier',
            'naturedossier',
            'objetdemande',
            'sourcedemande',
            'LibelleTribunalUtilisateur',
        ])->whereNotNull('user_tribunal_id')
            ->orderBy('id', 'desc')
            ->get();

        return new DossierResource($dossiers);
    }*/






    public function dossiersDapg()
    {

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'prison',
            'objetdemande',
        ])->whereNull('user_tribunal_id')->orderBy('id', 'desc')->get();

        return new DossierResource($dossiers);
    }

    /**
     * Store a newly created resource in storage.
     */



    public function store(StoreDossierRequest $request, OpenBeeService $openBee, OperationService $operationService)
    {
        try {
            return DB::transaction(function () use ($request, $openBee, $operationService) {

                // 1. Création du Détenu
                $detenu = new Detenu();
                $datenaissance = $request->datenaissance;
                if ($datenaissance) {
                    try {
                        $parsed = \Carbon\Carbon::createFromFormat('Y-m-d', $datenaissance);
                        // Rejette toute date hors plage plausible (avant 1900 ou dans le futur)
                        if ($parsed->year < 1900 || $parsed->year > (int) now()->format('Y')) {
                            $datenaissance = null;
                        } else {
                            $datenaissance = $parsed->format('Y-m-d');
                        }
                    } catch (\Exception $e) {
                        $datenaissance = null;
                    }
                }
                $detenu->fill([
                    'nom' => $request->nom,
                    'prenom' => $request->prenom,
                    'datenaissance' => $request->datenaissance,
                    'lieunaissance' => $request->lieunaissance ?? null,
                    'nompere' => $request->nompere,
                    'nommere' => $request->nommere,
                    'cin' => $request->cin,
                    'genre' => $request->genre,
                    'nationalite_id' => $request->nationalite,
                    'adresse' => $request->adresse ?? null,
                    'telephone' => $request->telephone ?? null,
                ]);
                $detenu->save();

                // 2. Génération du Numéro de Dossier (Logique Robuste)
                $currentYear = now()->format('Y');
                $prefix = 'D-' . $currentYear;

                // On cherche le dernier numéro commençant par "D-2026"
                $lastRecord = Dossier::where('numero', 'like', $prefix . '%')
                    ->orderBy('numero', 'desc')
                    ->lockForUpdate() // Verrouille la ligne pour éviter les doublons en cas d'accès simultanés
                    ->first();

                if ($lastRecord) {
                    // On extrait la partie numérique après "D-2026" (index 6)
                    $lastSequence = substr($lastRecord->numero, 6);
                    $lastNumber = intval($lastSequence);
                } else {
                    $lastNumber = 0;
                }

                $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
                $numero_dossier = $prefix . $newNumber;

                // 3. Création du Dossier
                $dossier = new Dossier();
                $dossier->numero = $numero_dossier;
                $dossier->typedossier_id = $request->typedossier;
                $dossier->naturedossiers_id = $request->naturedossier;
                $dossier->sourcedemande_id = $request->sourcedemande;
                $dossier->autre_source = $request->autre_source;
                $dossier->etat = 'NT';
                $dossier->originedossier = 'D';
                $dossier->objetdemande_id = is_numeric($request->objetdemande) ? (int) $request->objetdemande : null;
                $dossier->user_id = $request->user_id;
                $dossier->user_tribunal_id = $request->tribunal_user_id;
                //$dossier->user_tribunal_libelle = $request->tribunal_user_libelle;
                $dossier->numeromp = $request->numeromp;
                $dossier->detenu_id = $detenu->id;
                $dossier->prison_id = is_numeric($request->prison) ? (int) $request->prison : null;
                $dossier->numero_detention = $request->numerolocal;
                $dossier->date_sortie = $request->date_sortie ?? null;
                $dossier->etat_greffe = "KO";
                $dossier->etat_parquet = "KO";
                $dossier->date_envoi_greffe = now();

                $dossier->save();

                // 4. Gestion des Pièces Jointes (PJ)
                $fileMappings = [
                    'copie_decision' => 5,
                    'copie_cin' => 4,
                    'copie_mp' => 3,
                    'copie_non_recours' => 2,
                    'copie_social' => 1,
                ];

                $typepjLabels = TypePj::pluck('libelle', 'id')->toArray();

                foreach ($fileMappings as $fieldName => $typepjId) {
                    if ($request->hasFile($fieldName)) {
                        $file = $request->file($fieldName);
                        $filename = $numero_dossier . '_' . $fieldName . '.' . $file->getClientOriginalExtension();
                        $path = "OPENBEE/" . $filename;

                        $openbeeUrl = null;
                        try {
                            $result = $openBee->upload($file, $filename, [
                                'title'       => $filename,
                                'description' => 'تطبيق تبادل الملفات الإلكتروني للعفو والإفراج',
                                'path'        => config('openbee.path'),
                            ]);
                            $openbeeUrl = $result['document_link'] ?? $result['url'] ?? null;
                        } catch (\Exception $e) {
                            Log::error("Erreur OpenBee ($fieldName): " . $e->getMessage());
                        }

                        $pj = new Pj();
                        $pj->contenu = $path;
                        $pj->openbee_url = $openbeeUrl;
                        $pj->dossier_id = $dossier->id;
                        $pj->observation = $typepjLabels[$typepjId] ?? 'أخرى';
                        $pj->typepj_id = $typepjId;
                        $pj->save();
                    }
                }

                // 5. Gestion des Affaires
                if ($request->has('affaires')) {
                    foreach ($request->affaires as $affaireData) {
                        $affaire = new Affaire();
                        $affaire->numero = $affaireData['numero'];
                        $affaire->code = $affaireData['code'];
                        $affaire->annee = $affaireData['annee'];
                        $affaire->numeroaffaire = $affaireData['numero'] . '/' . $affaireData['code'] . '/' . $affaireData['annee'];
                        $affaire->tribunal_id = $affaireData['tribunal'];
                        $affaire->datejujement = $affaireData['datejujement'];
                        $affaire->conenujugement = $affaireData['conenujugement'];
                        $affaire->save();

                        $dossier->affaires()->attach($affaire->id);
                    }
                }
                // ← AJOUT : historique
                $operationService->logOperation(
                    $dossier->id,
                    'TR-OPEN-DEMANDE',
                    null,
                    (int) Auth::id()
                );
                return response()->json([
                    'message' => 'تم تسجيل الطلب بنجاح',
                    'data' => $dossier,
                ], 201);
            });
        } catch (\Exception $e) {
            Log::error("Erreur globale store dossier: " . $e->getMessage());
            return response()->json([
                'message' => 'Une erreur est survenue lors de l\'enregistrement.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /*   public function store(StoreDossierRequest $request, OpenBeeService $openBee)
    {





        $detenu = new Detenu();
        $detenu->nom = $request->nom;
        $detenu->prenom = $request->prenom;
        $detenu->datenaissance = $request->datenaissance;
        $detenu->nompere = $request->nompere;
        $detenu->nommere = $request->nommere;
        $detenu->cin = $request->cin;
        $detenu->genre = $request->genre;
        $detenu->nationalite_id = $request->nationalite;
        $detenu->adresse = $request->adresse ?? null;

        $detenu->save();

        $dossier = new Dossier();
        $currentYear = now()->format('Y');
        $lastRecord = Dossier::whereYear('created_at', $currentYear)->orderBy('id', 'desc')->first();

        //$lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 4)) : 0;
        $lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 7)) : 0;

        $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        $numero_dossier = 'D-' . $currentYear . $newNumber;

        $dossier->typedossier_id = $request->typedossier;
        $dossier->naturedossiers_id = $request->naturedossier;
        $dossier->sourcedemande_id = $request->sourcedemande;
        $dossier->autre_source = $request->autre_source;


        $dossier->numero = $numero_dossier;
        $dossier->etat = 'NT';
        $dossier->originedossier = 'D';

        //$dossier->objetdemande_id = $request->objetdemande ?? null;
        $dossier->objetdemande_id = isset($request->objetdemande) && is_numeric($request->objetdemande)  ? (int) $request->objetdemande : null;
        $dossier->user_id = $request->user_id;
        $dossier->user_tribunal_id = $request->tribunal_user_id;
        $dossier->user_tribunal_libelle = $request->tribunal_user_libelle;
        $dossier->numeromp = $request->numeromp;


        $dossier->detenu_id = $detenu->id;
        //$dossier->prison_id =  $request->prison;
        $dossier->prison_id = isset($request->prison) && is_numeric($request->prison)  ? (int) $request->prison : null;
        $dossier->numero_detention =  $request->numerolocal;
        $dossier->etat_greffe =  "NT";
        $dossier->etat_parquet =  "KO";
        $dossier->date_envoi_greffe =  now()->format('Y-m-d H:i:s.v');







        $dossier->save();
        $dossier_id = $dossier->id;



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
        // Handle file uploads
        foreach ($fileMappings as $fieldName => $typepjId) {




            if ($request->hasFile($fieldName)) {
                $insertedObservation = "";
                $file = $request->file($fieldName);
                $filename = $numero_dossier . $fieldName . '.' . $file->getClientOriginalExtension();
                $path = "OPENBEE/" . $filename;


                try {

                    $result = $openBee->upload($file, $filename, [
                        'title'       => $filename,
                        'description' => 'تطبيق تبادل الملفات الإلكتروني للعفو والإفراج ' . $insertedObservation,
                        'path'        => config('openbee.path'),
                    ]);
                    $openbeeUrl = $result['document_link'] ?? $result['url'] ?? null;
                } catch (\Exception $e) {
                    \Log::error("Erreur d'upload Open Bee (sans affaire): " . $e->getMessage());
                    $openbeeUrl = null;
                }
                $pj = new Pj();
                //$pj->contenu =  $file->storeAs('public/uploads', $filename);
                $pj->contenu = $path;
                $pj->openbee_url = $openbeeUrl;
                $pj->dossier_id = $dossier_id;
                $pj->observation = $typepjLabels[$typepjId] ?? 'أخرى';
                $pj->typepj_id = $typepjId;
                $pj->save();
            }
        }








        if ($request->has('affaires')) {
            $affaires = $request->affaires;
            foreach ($affaires as $affaireData) {
                $affaire = new Affaire();


                //$affaire->numeromp = $affaireData['numeromp'];
                $affaire->numero = $affaireData['numero'];
                $affaire->code = $affaireData['code'];
                $affaire->annee = $affaireData['annee'];
                $affaire->numeroaffaire = $affaireData['numero'] . '/' . $affaireData['code'] . '/' . $affaireData['annee'];
                $affaire->tribunal_id = $affaireData['tribunal'];
                $affaire->datejujement = $affaireData['datejujement'];
                $affaire->conenujugement = $affaireData['conenujugement'];
                $affaire->save();
                $dossier->affaires()->attach($affaire->id);

                // Handle file uploads for this affaire
                $fileMappings = [
                    'copie_decision' => 5,
                    'copie_cin' => 4,
                    'copie_mp' => 3,
                    'copie_non_recours' => 2,
                    'copie_social' => 1,
                ];
                // Fetch all TypePj records and create an associative array of id => label
                $typepjLabels = TypePj::pluck('libelle', 'id')->toArray();
            }
        }
        return response()->json([
            'message' => 'تم تسجيل الطلب بنجاح',
            'data' => $dossier,
        ], 201);
    }
*/

    public function forwardParquetDossier(Request $request, Dossier $dossier, OperationService $operationService)
    {
        $data = $request->validate([


            'parquet_user_id' => 'required|int',

        ]);


        $dossier->date_envoi_parquet = now()->format('Y-m-d H:i:s.v');
        $dossier->etat_parquet = "NT";
        $dossier->user_parquet = $request->parquet_user_id;
        $dossier->save();

        // ← AJOUT : historique
        $operationService->logOperation(
            $dossier->id,
            'TR-ENVOI-TO-PARQUET',
            null,
            (int) Auth::id(),
            User::where('id', $request->parquet_user_id)->value('name')
        );

        return new DossierResource($dossier);
    }
    public function storeAntecedent(StoreAntecedentDossierRequest $request)
    {
        $currentYear = now()->format('Y');

        $maxAttempts = 5;
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                $dossier = DB::transaction(function () use ($request, $currentYear) {
                    // On filtre directement sur le préfixe du numéro (et non sur
                    // created_at, qui peut être trompeur pour des dossiers importés
                    // ou corrigés manuellement). lockForUpdate() verrouille la ligne
                    // le temps de la transaction pour empêcher deux requêtes
                    // concurrentes de lire le même "dernier numéro".
                    $lastRecord = Dossier::where('numero', 'like', "D-{$currentYear}%")
                        ->orderBy('numero', 'desc')
                        ->lockForUpdate()
                        ->first();

                    $lastNumber = $lastRecord ? intval(substr($lastRecord->numero, 7)) : 0;
                    $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
                    $numero_dossier = 'D-' . $currentYear . $newNumber;

                    $dossier = new Dossier();
                    $dossier->typedossier_id = $request->typedossier;
                    $dossier->naturedossiers_id = $request->naturedossier;
                    $dossier->sourcedemande_id = $request->sourcedemande;
                    $dossier->numero = $numero_dossier;
                    $dossier->etat = 'NT';
                    $dossier->has_antecedent = $request->has_antecedent;
                    $dossier->antecedant_id = $request->antecedant_id;
                    $dossier->objetdemande_id = isset($request->objetdemande) && is_numeric($request->objetdemande) ? (int) $request->objetdemande : null;
                    $dossier->user_id = $request->user_id;
                    $dossier->user_tribunal_id = $request->tribunal_user_id;
                    //$dossier->user_tribunal_libelle = $request->tribunal_user_libelle;
                    $dossier->numeromp = $request->numeromp;
                    $dossier->detenu_id = $request->detenu_id;

                    $dossier->save();

                    return $dossier;
                });

                return response()->json([
                    'message' => 'تم تسجيل الطلب بنجاح',
                    'data' => $dossier,
                ], 201);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                if ($attempt >= $maxAttempts) {
                    Log::error('storeAntecedent: échec après ' . $maxAttempts . ' tentatives - ' . $e->getMessage());
                    return response()->json([
                        'message' => 'حدث خطأ أثناء تسجيل الطلب، المرجو إعادة المحاولة',
                    ], 500);
                }
                usleep(100000); // 100ms avant de réessayer
                continue;
            }
        }
    }

    /***************************** */
    /**
     * ============================================================================
     * À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
     * (juste après buildRequetteGreffeIdsQuery, même pattern que
     * dossiersRequettesGreffeServerSide)
     * ============================================================================
     *
     * Différence avec dossiersRequettesGreffeServerSide : PAS de filtre sur
     * etat_greffe -> on ramène ici TOUS les dossiers/requêtes CAT-1 transférés
     * au greffe, qu'ils soient traités (TR) ou non traités (NT). C'est le
     * pendant "liste unique" utilisé par le nouvel onglet "جميع الملفات".
     */



    /***************************** */
    /**
     * ============================================================================
     * À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
     * (juste après buildRequetteGreffeIdsQuery, même pattern que
     * dossiersRequettesGreffeServerSide)
     * ============================================================================
     *
     * Différence avec dossiersRequettesGreffeServerSide : PAS de filtre sur
     * etat_greffe -> on ramène ici TOUS les dossiers/requêtes CAT-1 transférés
     * au greffe, qu'ils soient traités (TR) ou non traités (NT). C'est le
     * pendant "liste unique" utilisé par le nouvel onglet "جميع الملفات".
     */

    public function dossiersRequettesTransfereesGreffeServerSide(Request $request)
    {
        $f    = $request->input('filters', []);
        $trId = $f['tribunal_id'] ?? null;

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierTransfereesGreffeIdsQuery($trId, $f);
        $requetteIdsQuery = $this->buildRequetteTransfereesGreffeIdsQuery($trId, $f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        /*$page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();
*/
        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->orderBy('row_type')
            ->orderBy('id', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();
        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
            'motifGreffe:id,libelle',
        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
            'motifGreffe:id,libelle',
        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        /*return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);*/

        return response()->json([
            'rows'    => $this->attachUserGreffeNames($rows),
            'lastRow' => $total,
        ]);
    }

    private function buildDossierTransfereesGreffeIdsQuery($trId, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where(function ($q) {
                // Dossiers CAT-1 classiques OU dossiers dont le numéro
                // commence par "D-" (même s'ils n'ont pas categorie = CAT-1).
                $q->where('dossiers.categorie', 'CAT-1')
                    ->orWhere('dossiers.numero', 'like', 'D-%');
            })
            ->where('dossiers.originedossier', '!=', 'DAPG-ENCOURS')
            ->where(function ($q) {
                $q->whereNull('dossiers.originedossier')->orWhere('dossiers.originedossier', '!=', 'R');
            })
            ->whereIn('dossiers.etat_greffe', ['NT', 'TR'])
            ->where(function ($q) {
                $q->whereNull('dossiers.has_antecedent')->orWhere('dossiers.has_antecedent', '!=', 'OUI');
            });
        // ⚠️ PAS de ->where('dossiers.etat_greffe', ...) ici : on veut NT + TR.
        // ⚠️ IGNORÉ (sur demande) : condition tr_tribunal IS NULL / != 'OK'.

        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }

    private function buildRequetteTransfereesGreffeIdsQuery($trId, array $f)
    {
        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR');
        $query->whereIn('requettes.etat_greffe', ['NT', 'TR']);
        // ⚠️ PAS de ->where('requettes.etat_greffe', ...) ici : on veut NT + TR.
        // ⚠️ IGNORÉ (sur demande) : condition etat_tribunal != 'TR' / IS NULL.

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }

    /**
     * Export : mêmes filtres que dossiersRequettesTransfereesGreffeServerSide,
     * sans pagination. Le front génère le .xlsx (ExcelJS) avec les colonnes de la grille.
     */
    public function exportDossiersRequettesTransfereesGreffe(Request $request)
    {
        $f    = $request->input('filters', []);
        $trId = $f['tribunal_id'] ?? null;

        $ids = DB::query()
            ->fromSub(
                $this->buildDossierTransfereesGreffeIdsQuery($trId, $f)
                    ->unionAll($this->buildRequetteTransfereesGreffeIdsQuery($trId, $f)),
                'combined'
            )
            ->orderBy('sort_date', 'desc')
            ->orderBy('row_type')
            ->orderBy('id', 'desc')
            ->get();

        // whereIn découpé par 1000 : SQL Server limite à 2100 paramètres
        $load = function ($query, array $wanted) {
            return collect($wanted)->chunk(1000)
                ->flatMap(fn($chunk) => (clone $query)->whereIn('id', $chunk->all())->get())
                ->keyBy('id');
        };

        $dossiers = $load(
            Dossier::with(['detenu', 'affaires', 'typedossier', 'motifGreffe:id,libelle']),
            $ids->where('row_type', 'dossier')->pluck('id')->all()
        );
        $requettes = $load(
            Requette::with(['dossier', 'dossier.detenu', 'dossier.affaires', 'dossier.typedossier', 'typerequette', 'motifGreffe:id,libelle']),
            $ids->where('row_type', 'requette')->pluck('id')->all()
        );

        $rows = $ids->map(function ($row) use ($dossiers, $requettes) {
            $model = $row->row_type === 'dossier' ? $dossiers->get($row->id) : $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = $row->row_type;
            return $arr;
        })->filter()->values();

        return response()->json(['rows' => $this->attachUserGreffeNames($rows)]);
    }

    /** Ajoute user_greffe_name (nom du موظف كتابة الضبط) à chaque ligne */
    private function attachUserGreffeNames($rows)
    {
        $userIds = $rows->pluck('user_greffe')->filter()->unique()->values()->all();
        $names   = empty($userIds) ? collect() : User::whereIn('id', $userIds)->pluck('name', 'id');

        return $rows->map(function ($row) use ($names) {
            $row['user_greffe_name'] = $names->get($row['user_greffe'] ?? null, '');
            return $row;
        })->values();
    }
    /******************************************************** */

    /*
    public function terminerDossierTr(UpdateDossierRequest $request, $dossier_id, OpenBeeService $openBee)
    {
        Log::debug('terminerDossierTr: Requête reçue :', $request->all());

        $dossier = Dossier::findOrFail($dossier_id);
        // --- VERROU + GARDE ---
        $lockKey = "terminer_dossier_tr_lock_{$dossier_id}";
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Traitement déjà en cours.'], 409);
        }
        if ($dossier->etat === 'OK') {
            $lock->release();
            return response()->json(['message' => 'Dossier déjà traité.', 'data' => $dossier], 200);
        }
        try {
            $detenu = $dossier->detenu;

            if (!$detenu) {
                return response()->json(['message' => 'Detenu not found'], 404);
            }

            // 1. Mise à jour et sauvegarde IMMÉDIATE du Détenu
            $detenu->nom = $request->nom;
            $detenu->prenom = $request->prenom;
            $detenu->datenaissance = $request->datenaissance;
            $detenu->lieunaissance = $request->lieunaissance ?? null;
            $detenu->nompere = $request->nompere;
            $detenu->nommere = $request->nommere;
            $detenu->cin = $request->cin;
            $detenu->genre = $request->genre;
            $detenu->nationalite_id = $request->nationalite;
            $detenu->adresse = $request->adresse ?? null;
            $detenu->telephone = $request->telephone ?? null;
            $detenu->save();

            // 2. Mise à jour et sauvegarde IMMÉDIATE du Dossier
            $dossier->typedossier_id = $request->typedossier;
            $dossier->naturedossiers_id = $request->naturedossier;
            $dossier->sourcedemande_id = $request->sourcedemande;

            //$dossier->etat = 'OK'; // Mise à jour immédiate de l'état
            $dossier->objetdemande_id = isset($request->objetdemande) && is_numeric($request->objetdemande) ? (int) $request->objetdemande : null;
            $dossier->user_id = $request->user_id;
            $dossier->user_tribunal_id = $request->tribunal_user_id;
            $dossier->user_tribunal_libelle = $request->tribunal_user_libelle;
            $dossier->numeromp = $request->numeromp;
            $dossier->prison_id = isset($request->prison) && is_numeric($request->prison) ? (int) $request->prison : null;
            $dossier->numero_detention = $request->numerolocal;
            $dossier->date_sortie = $request->date_sortie ?? $dossier->date_sortie;
            $dossier->save();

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



            // 3. Préparation et Stockage TEMPORAIRE des fichiers
            $filesToProcess = [];
            $fileMappings = [
                'copie_dgapr' => 8,
                'copie_demande' => 7,
                'copie_decision' => 5,
                'copie_cin' => 4,
                'copie_mp' => 3,
                'copie_non_recours' => 2,
                'copie_social' => 1,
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
                            ];
                        }
                    }
                }
            }

            $postActions = [[
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => ['etat' => 'OK', 'date_etat_ok' => now()->format('Y-m-d H:i:s.v'), 'tr_tribunal' => 'OK', 'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v')]
            ]];

            // 4. Dispatch du Job pour le traitement en arrière-plan
            if (!empty($filesToProcess)) {
                Log::info("## DEBUG: Envoi au Job pour Dossier ID: {$dossier->id}", [
                    'files_count' => count($filesToProcess),
                    'post_actions' => $postActions
                ]);
                // Le Job prendra le relai pour l'upload OpenBee et l'enregistrement Pj
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
            } else {
                $dossier->etat = 'OK';
                $dossier->date_etat_ok = now()->format('Y-m-d H:i:s.v');
                $dossier->tr_tribunal = 'OK';
                $dossier->date_tr_tribunal = now()->format('Y-m-d H:i:s.v');

                $dossier->save();
            }

            // 5. Réponse Immédiate (C'est la clé pour éviter le timeout)
            return response()->json([
                'message' => 'تم تسجيل الطلب بنجاح. يتم الآن معالجة المرفقات في الخلفية.',
                'data' => $dossier,
            ], 201);
        } finally {
            $lock->release();
        }
    }
*/
    public function terminerDossierTr(UpdateDossierRequest $request, $dossier_id, OpenBeeService $openBee, OperationService $operationService)
    {
        Log::debug('terminerDossierTr: Requête reçue :', $request->all());

        $dossier = Dossier::findOrFail($dossier_id);
        // --- VERROU + GARDE ---
        $lockKey = "terminer_dossier_tr_lock_{$dossier_id}";
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Traitement déjà en cours.'], 409);
        }
        if ($dossier->etat === 'OK') {
            $lock->release();
            return response()->json(['message' => 'Dossier déjà traité.', 'data' => $dossier], 200);
        }
        try {
            $detenu = $dossier->detenu;

            if (!$detenu) {
                return response()->json(['message' => 'Detenu not found'], 404);
            }

            // 1. Mise à jour et sauvegarde IMMÉDIATE du Détenu
            $detenu->nom = $request->nom;
            $detenu->prenom = $request->prenom;
            $detenu->datenaissance = $request->datenaissance;
            $detenu->lieunaissance = $request->lieunaissance ?? null;
            $detenu->nompere = $request->nompere;
            $detenu->nommere = $request->nommere;
            $detenu->cin = $request->cin;
            $detenu->genre = $request->genre;
            $detenu->nationalite_id = $request->nationalite;
            $detenu->adresse = $request->adresse ?? null;
            $detenu->telephone = $request->telephone ?? null;
            $detenu->save();

            // 2. Mise à jour et sauvegarde IMMÉDIATE du Dossier
            $dossier->typedossier_id = $request->typedossier;
            $dossier->naturedossiers_id = $request->naturedossier;
            $dossier->sourcedemande_id = $request->sourcedemande;
            $dossier->objetdemande_id = isset($request->objetdemande) && is_numeric($request->objetdemande) ? (int) $request->objetdemande : null;
            $dossier->user_id = $request->user_id;
            /*$dossier->user_tribunal_id = $request->tribunal_user_id;
            $dossier->user_tribunal_libelle = $request->tribunal_user_libelle;*/
            if (empty($dossier->user_tribunal_id)) {
                $dossier->user_tribunal_id = $request->tribunal_user_id;
            }
            $dossier->numeromp = $request->numeromp;
            $dossier->prison_id = isset($request->prison) && is_numeric($request->prison) ? (int) $request->prison : null;
            $dossier->numero_detention = $request->numerolocal;
            $dossier->date_sortie = $request->date_sortie ?? $dossier->date_sortie;
            $dossier->save();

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

            // 3. Préparation et Stockage TEMPORAIRE des fichiers
            $filesToProcess = [];
            $fileMappings = [
                'copie_dgapr' => 8,
                'copie_demande' => 7,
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
                            ];
                        }
                    }
                }
            }

            // Le dossier avait été retourné par la DAPG ? → il redevient OK une fois منجز
            $etaitRetourne = $dossier->etat_retour_dapg_tr === 'KO'; // ← AJOUT

            /*************GENERIQUE JOB 30/03/2026******************* */
            $dataDossier = [
                'etat' => 'OK',
                'date_etat_ok' => now()->format('Y-m-d H:i:s.v'),
                'tr_tribunal' => 'OK',
                'date_tr_tribunal' => now()->format('Y-m-d H:i:s.v'),
            ];
            if ($etaitRetourne) {                          // ← AJOUT
                $dataDossier['etat_retour_dapg_tr'] = 'OK'; // ← AJOUT
            }                                              // ← AJOUT

            $postActions = [[
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => $dataDossier, // ← MODIFIÉ (avant : tableau écrit en dur)
            ]];

            // 4. Dispatch du Job pour le traitement en arrière-plan
            if (!empty($filesToProcess)) {
                Log::info("## DEBUG: Envoi au Job pour Dossier ID: {$dossier->id}", [
                    'files_count' => count($filesToProcess),
                    'post_actions' => $postActions
                ]);
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
            } else {
                $dossier->etat = 'OK';
                $dossier->date_etat_ok = now()->format('Y-m-d H:i:s.v');
                $dossier->tr_tribunal = 'OK';
                $dossier->date_tr_tribunal = now()->format('Y-m-d H:i:s.v');
                if ($etaitRetourne) {                          // ← AJOUT
                    $dossier->etat_retour_dapg_tr = 'OK';      // ← AJOUT
                }                                              // ← AJOUT
                $dossier->save();
            }
            // ← AJOUT : historique
            $operationService->logOperation(
                $dossier->id,
                'TR-TERMINER-ET-ENVOYER-DOSSIER',
                null,
                (int) Auth::id()
            );
            // 5. Réponse Immédiate
            return response()->json([
                'message' => 'تم تسجيل الطلب بنجاح. يتم الآن معالجة المرفقات في الخلفية.',
                'data' => $dossier,
            ], 201);
        } finally {
            $lock->release();
        }
    }
    public function terminerGreffeDossierTr(UpdateDossierGreffeRequest $request, $dossier_id, OpenBeeService $openBee, OperationService $operationService)
    {
        Log::debug('terminerGreffeDossierTr-Requête reçue :', $request->all());

        $dossier = Dossier::findOrFail($dossier_id);
        $lockKey = "terminer_greffe_dossier_lock_{$dossier_id}";
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Traitement déjà en cours.'], 409);
        }
        if ($dossier->etat_greffe === 'TR') {
            // Dossier déjà traité : on applique seulement la modification الاختيار / ملاحظات
            $this->saveChoixNonRecours($request, $dossier, $request->user_id ?: $request->user_tribunal, true);
            // + réponse « هل تتوفرون على شهادة ضبطية » / cassation / fichier copie_non_recours
            $this->saveNonRecoursModification($request, $dossier);
            $lock->release();
            return response()->json(['message' => 'Dossier déjà traité.', 'data' => $dossier], 200);
        }
        try {
            $detenu = $dossier->detenu;

            if (!$detenu) {
                return response()->json(['message' => 'Detenu not found'], 404);
            }

            // 3. Préparation et Stockage TEMPORAIRE des fichiers
            $filesToProcess = [];
            $fileMappings = [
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

            // 2-ter. Choix شهادة ضبطية (par affaire)
            $this->saveChoixNonRecours($request, $dossier, $request->user_id ?: $request->user_tribunal);

            /*************GENERIQUE JOB 30/03/2026******************* */
            $postActions = [[
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => [
                    'etat_greffe'      => 'TR',
                    'user_id'          => $request->user_id,
                    'user_greffe'      => $request->user_id, // ← AJOUT
                    'date_etat_greffe' => now()->format('Y-m-d H:i:s.v')
                ]
            ]];

            // 4. Dispatch du Job pour le traitement en arrière-plan
            if (!empty($filesToProcess)) {
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
            } else {
                $dossier->etat_greffe = 'TR';
                $dossier->user_id = $request->user_id;
                $dossier->user_greffe = $request->user_id; // ← AJOUT
                $dossier->date_etat_greffe = now()->format('Y-m-d H:i:s.v');
                $dossier->save();
            }
            // ← AJOUT : historique
            $operationService->logOperation(
                $dossier->id,
                'TR-TRAITE-PAR-GREFFE',
                null,
                (int) Auth::id()
            );
            // 5. Réponse Immédiate
            return response()->json([
                'message' => 'تم تسجيل الطلب بنجاح. يتم الآن معالجة المرفقات في الخلفية.',
                'data' => $dossier,
            ], 201);
        } finally {
            $lock->release();
        }
    }



    public function terminerParquetDossierTr(Request $request, $dossier_id, OpenBeeService $openBee, OperationService $operationService)

    {

        $request->validate([

            'tribunal_user_libelle' => 'nullable',
            'user_id' => 'required|exists:users,id',
            'tribunal_user_id' => 'required',
            'avis' => 'nullable',
            'observations_parquet' => 'nullable',


        ]);
        Log::debug('Requête(terminerParquetDossierTr) reçue :', $request->all());

        $dossier = Dossier::findOrFail($dossier_id);
        $lockKey = "terminer_parquet_dossier_lock_{$dossier_id}";
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Traitement déjà en cours.'], 409);
        }
        if ($dossier->etat_parquet === 'TR') {
            $lock->release();
            return response()->json(['message' => 'Dossier déjà traité.', 'data' => $dossier], 200);
        }
        try {
            $detenu = $dossier->detenu;

            if (!$detenu) {
                return response()->json(['message' => 'Detenu not found'], 404);
            }

            // 1. Mise à jour et sauvegarde IMMÉDIATE du Détenu
            /*$detenu->nom = $request->nom;
        $detenu->prenom = $request->prenom;
        $detenu->datenaissance = $request->datenaissance;
        $detenu->nompere = $request->nompere;
        $detenu->nommere = $request->nommere;
        $detenu->cin = $request->cin;
        $detenu->genre = $request->genre;
        $detenu->nationalite_id = $request->nationalite;
        $detenu->adresse = $request->adresse ?? null;
        $detenu->save();*/

            // 2. Mise à jour et sauvegarde IMMÉDIATE du Dossier

            /* $dossier->etat_parquet = 'TR'; // Mise à jour immédiate de l'état
        $dossier->user_id = $request->user_id;
        $dossier->date_etat_parquet = now()->format('Y-m-d H:i:s.v');*/
            $dossier->has_file_mp = $request->has_file_mp;
            //if ($request->has_file_mp == '0') {}
            $dossier->avis_id = $request->avis;
            $dossier->observations_parquet = $request->observations_parquet;
            /*$dossier->etat_parquet      = 'TR';
            $dossier->user_parquet = $request->user_id;
            $dossier->date_etat_parquet = now()->format('Y-m-d H:i:s.v');*/
            $dossier->save();





            // 3. Préparation et Stockage TEMPORAIRE des fichiers
            $filesToProcess = [];
            $fileMappings = [

                'copie_mp' => 3,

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
            /*************GENERIQUE JOB 30/03/2026******************* */
            $postActions = [[
                'model' => Dossier::class,
                'id'    => $dossier->id,
                'data'  => [
                    'etat_parquet'      => 'TR',
                    'user_parquet'           => $request->user_id,
                    'date_etat_parquet' => now()->format('Y-m-d H:i:s.v')
                ]
            ]];
            // 4. Dispatch du Job pour le traitement en arrière-plan
            if (!empty($filesToProcess)) {
                // Le Job prendra le relai pour l'upload OpenBee et l'enregistrement Pj
                UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, $postActions)->onQueue('openbee_uploads');
            } else {
                $dossier->etat_parquet = 'TR'; // Mise à jour immédiate de l'état
                $dossier->user_id = $request->user_id;
                $dossier->date_etat_parquet = now()->format('Y-m-d H:i:s.v');
                $dossier->save();
            }

            // ← AJOUT : historique
            $operationService->logOperation(
                $dossier->id,
                'TR-TRAITE-PAR-PARQUET',
                null,
                (int) Auth::id(),
                User::where('id', $request->user_id)->value('name')
            );

            // 5. Réponse Immédiate (C'est la clé pour éviter le timeout)
            return response()->json([
                'message' => 'تم تسجيل الطلب بنجاح. يتم الآن معالجة المرفقات في الخلفية.',
                'data' => $dossier,
            ], 201);
        } finally {
            $lock->release();
        }
    }
    /******************************************************** */
    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $dossier = Dossier::with([
            'detenu',
            'detenu.nationalite',
            'affaires',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'typedossier',
            'naturedossier',
            'objetdemande',
            'sourcedemande',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'requettes',
            'requettes.typerequette',
            'prison',
            'LibelleTribunalUtilisateur',
            'antecedant',
            'antecedant.detenu',
            'antecedant.typedossier',
        ])->findOrFail($id);

        return new DossierResource($dossier);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id, OperationService $operationService)
    {
        Log::debug('Requête reçue UPDATE DOSSIER:', $request->all());

        $dossier = Dossier::with(['detenu', 'affaires', 'prison'])->findOrFail($id);
        $detenu = $dossier->detenu;
        // Validate incoming request (add rules as needed)
        $validated = $request->validate([
            //'operation_code' => 'nullable|string', // <-- Validation du code d'opération
            // Validation dynamique : requis si origin est 'D' + unique dans la table dossiers
            /*  'numero_dapg' => [
                $request->origindossier === 'D' ? 'required' : 'nullable',
                'string',
                'unique:dossiers,numero_dapg,' . $id // Ignore l'enregistrement actuel
            ],*/
            // Validation dynamique et unique par type de dossier
            /* 'numero_dapg' => [
                $request->origindossier === 'D' ? 'required' : 'nullable',
                'string',
                Rule::unique('dossiers', 'numero_dapg')
                    ->ignore($id) // Ignore le dossier actuel pour éviter les faux positifs lors de la modification
                    ->where(function ($query) use ($dossier) {
                        // Force l'unicité SEULEMENT au sein du même type de dossier
                        return $query->where('typedossier_id', $dossier->typedossier_id);
                    })
            ],*/
            'numero_dapg' => [
                $request->origindossier === 'D' ? 'required' : 'nullable',
                'string',
                /*  Rule::unique('dossiers', 'numero_dapg')
                    ->ignore($id) // Ignore le dossier actuel pour éviter les faux positifs lors de la modification
                    ->where(function ($query) use ($dossier) {
                        // Force l'unicité au sein du même type de dossier ET du même originedossier
                        return $query->where('typedossier_id', $dossier->typedossier_id)
                            ->where('originedossier', $dossier->originedossier); // ou 'originedossier' selon le nom exact de ta colonne en BDD
                    })*/
            ],
            'numero_detention' => 'nullable|string',
            'numeromp' => 'nullable|string',

            'detenu.nom' => 'nullable|string',
            'detenu.prenom' => 'nullable|string',
            'detenu.nompere' => 'nullable|string',
            'detenu.nommere' => 'nullable|string',
            'detenu.adresse' => 'nullable|string',
            'detenu.telephone' => 'nullable|string',
            'detenu.cin' => 'nullable|string',
            'detenu.genre' => 'nullable|string',
            'detenu.datenaissance' => 'nullable|string',
            'detenu.lieunaissance' => 'nullable|string',
            'detenu.nationalite_id' => 'nullable|int',

            'tr_tribunal' => 'nullable|string',
            'tr_dapg' => 'nullable|string',
            'date_tr_tribunal' => 'nullable|string',
            'date_tr_dapg' => 'nullable|string',
            'user_id' => 'required|int',
            'prison' => 'nullable',
            'date_sortie' => 'nullable|string',






        ]);


        $detenu->nom = $validated['detenu.nom'] ?? $detenu->nom;
        $detenu->prenom = $validated['detenu.prenom'] ?? $detenu->prenom;
        $detenu->datenaissance = $validated['detenu.datenaissance'] ?? $detenu->datenaissance;
        $detenu->lieunaissance = $validated['detenu.lieunaissance'] ?? $detenu->lieunaissance;
        $detenu->nompere = $validated['detenu.nompere'] ?? $detenu->nompere;
        $detenu->nommere = $validated['detenu.nommere'] ?? $detenu->nommere;
        $detenu->cin = $validated['detenu.cin'] ?? $detenu->cin;
        $detenu->genre = $validated['detenu.genre'] ?? $detenu->genre;
        $detenu->nationalite_id = $validated['detenu.nationalite_id'] ?? $detenu->nationalite_id;
        $detenu->adresse = $validated['detenu.adresse'] ?? $detenu->adresse;
        $detenu->telephone = $validated['detenu.telephone'] ?? $detenu->telephone;
        $detenu->save();
        // Update main dossier fields

        $dossier->numero_detention = $validated['numero_detention'] ?? $dossier->numero_detention;
        $dossier->numeromp = $validated['numeromp'] ?? $dossier->numeromp;
        if ($request->filled('prison')) {
            $dossier->prison_id = (int) $request->prison;
        }
        $dossier->numero_dapg = $validated['numero_dapg'] ?? $dossier->numero_dapg;

        $dossier->tr_tribunal = $validated['tr_tribunal'] ?? $dossier->tr_tribunal;
        $dossier->date_tr_tribunal = $validated['date_tr_tribunal'] ?? $dossier->date_tr_tribunal;
        $dossier->tr_dapg = $validated['tr_dapg'] ?? $dossier->tr_dapg;
        //$dossier->date_tr_dapg = now()->format('Y-m-d H:i:s.v') ?? $dossier->date_tr_dapg;
        if (!empty($validated['tr_dapg'])) {
            $dossier->date_tr_dapg = now()->format('Y-m-d H:i:s.v');
        }
        $dossier->date_sortie = $validated['date_sortie'] ?? $dossier->date_sortie;
        $dossier->user_id = $validated['user_id'] ?? $dossier->user_id;
        $dossier->save();


        // Update detenu fields
        if (isset($validated['detenu'])) {
            $dossier->detenu->update($validated['detenu']);
        }
        /************************************************************ */
        /*if ($dossier->originedossier == "R") {

            $requette = $dossier->requettes()
                ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                ->first();



            $requette->tr_dapg = $validated['tr_dapg'] ?? $requette->tr_dapg;
            $requette->date_tr_dapg = now()->format('Y-m-d H:i:s.v') ?? $requette->date_tr_dapg;
            $requette->save();
        }*/
        if ($dossier->originedossier == "R" && !empty($validated['tr_dapg'])) {
            $requette = $dossier->requettes()
                ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                ->first();

            if ($requette) {
                $requette->tr_dapg = $validated['tr_dapg'] ?? $requette->tr_dapg;
                $requette->date_tr_dapg = now()->format('Y-m-d H:i:s.v');
                $requette->save();
            } else {
                Log::warning("Dossier {$dossier->id} : aucune requête CAT-1 trouvée pour mise à jour tr_dapg");
            }
        }
        /*if ($validated['operation_code'] !== null) {
            $userId = (int) Auth::id();
            $operationService->logOperation(
                $dossier->id,
                $validated['operation_code'] ?? null, // Mettez l'ID correspondant à "Ajout requête"
                $requette->id ?? null,
                $userId
            );
        }*/

        return response()->json([
            'message' => 'Dossier updated successfully',
            'data' => $dossier->load(['detenu', 'affaires', 'prison']),
        ]);
    }



    public function getPjs($dossierId)
    {
        $dossier = Dossier::with('pjs')->findOrFail($dossierId);
        return response()->json($dossier->pjs);
    }

    /**
     * Supprime une pièce jointe (PJ) : ligne en BDD + fichier sur OpenBee (best effort).
     * Utilisé notamment pour les PJ génériques du formulaire "إرفاق الوثائق والمرفقات"
     * (contenu du type OPENBEE/{numero}_{dossierId}_copie_type_{typepjId}.pdf).
     */
    //public function deletePj($id, OpenBeeService $openBee, OperationService $operationService)
    public function deletePj(Request $request, $id, OpenBeeService $openBee, OperationService $operationService)
    {
        $pj = Pj::find($id);

        if (!$pj) {
            return response()->json(['message' => 'المرفق غير موجود'], 404);
        }
        if (in_array((int) $pj->typepj_id, self::TYPES_PJ_NON_SUPPRIMABLES, true)) {
            return response()->json(['message' => 'لا يمكن حذف هذا النوع من المرفقات'], 403);
        }
        try {
            $codeOperation = $request->query('source') === 'greffe' ? 'TR-GREFFE-DELETE-PJ' : 'TR-DELETE-PJ';

            // $pj->delete();
            DB::transaction(function () use ($pj, $operationService, $codeOperation) {
                $dossierId = $pj->dossier_id ?? Requette::where('id', $pj->requette_id)->value('dossier_id');

                $pj->delete();

                // ← AJOUT : historique
                $operationService->logOperation(
                    $dossierId,
                    $codeOperation,
                    $pj->requette_id,
                    (int) Auth::id(),
                    $pj->observation // nom du document supprimé
                );
            });

            // OpenBee en dernier : on ne supprime le fichier que si la BDD a réussi
            if ($pj->contenu) {
                $filenameSansExtension = pathinfo(basename($pj->contenu), PATHINFO_FILENAME);
                try {
                    $openBee->deleteIfExists($filenameSansExtension);
                } catch (\Exception $e) {
                    // On journalise mais on ne bloque pas la suppression en BDD si OpenBee échoue
                    Log::warning('Erreur suppression OpenBee pour PJ ID ' . $id . ': ' . $e->getMessage());
                }
            }
            return response()->json(['message' => 'تم حذف المرفق بنجاح']);
        } catch (\Exception $e) {
            Log::error('Erreur suppression PJ ID ' . $id . ': ' . $e->getMessage());
            return response()->json(['message' => 'حدث خطأ أثناء حذف المرفق'], 500);
        }
    }


    /**
     * Remove the specified resource from storage.
     */

    public function destroy($id)
    {
        $user = Auth::user();

        // 1. Vérification des permissions
        if (!$user || $user->role_id != 3 || $user->groupe_id != 1) {
            return response()->json([
                'message' => 'غير مسموح لك بالقيام بهذا الإجراء'
            ], 403);
        }

        // 2. Récupération du dossier
        $dossier = Dossier::find($id);

        if (!$dossier) {
            return response()->json(['message' => 'الملف غير موجود'], 404);
        }

        try {
            return DB::transaction(function () use ($dossier) {


                // --- NOUVEAU : Nettoyage des historiques liés ---
                // 1. Supprimer l'historique lié aux requêtes de ce dossier
                if (method_exists($dossier, 'requettes')) {
                    $requetteIds = $dossier->requettes()->pluck('id');
                    DB::table('historiques_operations')->whereIn('requette_id', $requetteIds)->delete();

                    // Supprimer ensuite les requêtes elles-mêmes
                    $dossier->requettes()->delete();
                }

                // 2. Supprimer l'historique directement lié au dossier
                DB::table('historiques_operations')->where('dossier_id', $dossier->id)->delete();
                // ------------------------------------------------

                // 3. Nettoyage des relations qui bloquent la suppression

                // Supprimer les Pièces Jointes (PJs) liées
                // Si vous avez une colonne requette_id dans PJs qui pointe vers ce dossier/requete
                $dossier->pjs()->delete();

                // Détacher les affaires (si c'est une relation Many-to-Many via table pivot)
                if (method_exists($dossier, 'affaires')) {
                    $dossier->affaires()->detach();
                }

                // Supprimer les requêtes associées au dossier (si applicable)
                if (method_exists($dossier, 'requettes')) {
                    $dossier->requettes()->delete();
                }

                // 4. Suppression finale du dossier
                $dossier->delete();

                return response()->json(['message' => 'تم الحذف بنجاح'], 200);
            });
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'حدث خطأ أثناء الحذف',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Annule le rattachement d'un dossier "cumulé" (has_antecedent = 'OUI')
     * en supprimant DÉFINITIVEMENT ce dossier (celui créé via storeAntecedent()),
     * avec le même nettoyage en cascade que destroy().
     *
     * Utilisé par le bouton "إلغاء الضم" sur la fiche du dossier cumulé.
     */
    public function annulerAntecedentDossier($id)
    {
        $dossier = Dossier::find($id);

        if (!$dossier) {
            return response()->json(['message' => 'الملف غير موجود'], 404);
        }

        // Garde-fou : on ne permet cette action que sur un dossier réellement
        // marqué comme "ضم" (cumulé à un antécédent). Empêche un appel accidentel
        // sur un dossier normal.
        if ($dossier->has_antecedent !== 'OUI') {
            return response()->json([
                'message' => 'هذا الملف ليس ملفا مضموما، لا يمكن إلغاء الضم',
            ], 422);
        }

        try {
            return DB::transaction(function () use ($dossier) {

                // --- Nettoyage des historiques liés ---
                if (method_exists($dossier, 'requettes')) {
                    $requetteIds = $dossier->requettes()->pluck('id');
                    DB::table('historiques_operations')->whereIn('requette_id', $requetteIds)->delete();
                    $dossier->requettes()->delete();
                }

                DB::table('historiques_operations')->where('dossier_id', $dossier->id)->delete();

                // --- Nettoyage des relations qui bloquent la suppression ---
                $dossier->pjs()->delete();

                if (method_exists($dossier, 'affaires')) {
                    $dossier->affaires()->detach();
                }

                // --- Suppression définitive du dossier cumulé ---
                $dossier->delete();

                return response()->json(['message' => 'تم إلغاء الضم وحذف الملف بنجاح'], 200);
            });
        } catch (\Exception $e) {
            Log::error('Erreur annulerAntecedentDossier: ' . $e->getMessage());
            return response()->json([
                'message' => 'حدث خطأ أثناء إلغاء الضم',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getRegistreTribunal($id_tr)
    {
        // ------------------------------------------------------------------
        // 1. DOSSIERS CAT-1 : logique strictement inchangée par rapport à
        //    l'origine (un dossier par ligne, avec sa dernière requête CAT-1).
        // ------------------------------------------------------------------
        $dossiers = Dossier::with([
            'detenu',
            'garants',
            'affaires',
            'requettes' => function ($query) {
                $query
                    ->whereNotNull('etat_greffe')
                    // Changement ici : (etat_greffe != 'KO' OR etat_parquet != 'KO')
                    ->where(function ($q) {
                        $q->where('etat_greffe', '!=', 'KO')
                            ->orWhere('etat_parquet', '!=', 'KO');
                    })
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->latest('id')
                    ->limit(1)
                    ->with('typerequette');
            }
        ])
            ->where('user_tribunal_id', $id_tr)
            ->where('categorie', 'CAT-1')

            ->where(function ($query) {
                // 1. DOSSIERS AYANT AU MOINS UNE REQUETTE CAT-1 VALIDE
                $query->whereHas('requettes', function ($q) {
                    $q->whereNotNull('etat_greffe')
                        ->where(function ($sub) {
                            $sub->where('etat_greffe', '!=', 'KO')
                                ->orWhere('etat_parquet', '!=', 'KO');
                        })
                        ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                })

                    // 2. OU DOSSIERS SANS AUCUNE REQUETTE CAT-1 VALIDE
                    ->orWhere(function ($q) {
                        $q->whereDoesntHave('requettes', function ($q2) {
                            $q2->whereNotNull('etat_greffe')
                                ->where(function ($sub) {
                                    $sub->where('etat_greffe', '!=', 'KO')
                                        ->orWhere('etat_parquet', '!=', 'KO');
                                })
                                ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                        })
                            ->whereNotNull('etat_greffe')
                            // Changement ici aussi pour la cohérence sur le Dossier lui-même si nécessaire
                            ->where(function ($sub) {
                                $sub->where('etat_greffe', '!=', 'KO')
                                    ->orWhere('etat_parquet', '!=', 'KO');
                            });
                    });
            })
            ->get();

        // ------------------------------------------------------------------
        // 2. REQUETES CAT-2 : mêmes conditions d'état, filtrées sur
        //    requettes.tribunal_id (comme dans buildRequetteGreffeIdsQuery).
        //    Chaque requête CAT-2 devient sa PROPRE ligne dans le registre,
        //    au même titre qu'un dossier — même logique "rowType" que sur
        //    les autres listes fusionnées dossiers/requêtes de l'appli.
        // ------------------------------------------------------------------
        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.garants',
            'dossier.affaires',
            'typerequette',
        ])
            ->where('tribunal_id', $id_tr)
            ->whereNotNull('etat_greffe')
            ->where(function ($q) {
                $q->where('etat_greffe', '!=', 'KO')
                    ->orWhere('etat_parquet', '!=', 'KO');
            })
            ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-2'))
            ->get();

        // ------------------------------------------------------------------
        // 3. Fusion en une seule liste plate, avec le discriminant "rowType"
        //    ('dossier' | 'requette'), triée par date décroissante — même
        //    convention que dossiersRequettesGreffeServerSide() ci-dessous.
        // ------------------------------------------------------------------
        $dossierRows = $dossiers->map(function ($dossier) {
            $arr = $dossier->toArray();
            $arr['rowType']   = 'dossier';
            $arr['sort_date'] = $dossier->created_at;
            return $arr;
        });

        $requetteRows = $requettes->map(function ($requette) {
            $arr = $requette->toArray();
            $arr['rowType']   = 'requette';
            $arr['sort_date'] = $requette->date ?? $requette->created_at;
            return $arr;
        });

        $rows = $dossierRows->concat($requetteRows)
            ->sortByDesc('sort_date')
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function getRegistreTribunalParquetUser($id_tr, $id_user_parquet)
    {
        $dossiers = Dossier::with([
            'detenu',
            'garants',
            'affaires',
            'requettes' => function ($query) use ($id_user_parquet) {
                // On filtre pour n'afficher que SES requêtes dans le dossier
                $query->where('user_parquet', $id_user_parquet)
                    ->whereNotNull('etat_greffe')
                    ->where(function ($q) {
                        $q->where('etat_greffe', '!=', 'KO')
                            ->orWhere('etat_parquet', '!=', 'KO');
                    })
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->latest('id')
                    ->limit(1)
                    ->with('typerequette');
            }
        ])
            ->where('user_tribunal_id', $id_tr)
            ->where('categorie', 'CAT-1')
            ->where(function ($mainQuery) use ($id_user_parquet) {
                // CONDITION : Le dossier appartient à l'user OU il contient une requête appartenant à l'user
                $mainQuery->where('user_parquet', $id_user_parquet)
                    ->orWhereHas('requettes', function ($q) use ($id_user_parquet) {
                        $q->where('user_parquet', $id_user_parquet);
                    });
            })
            ->where(function ($query) {
                // 1. DOSSIERS AYANT AU MOINS UNE REQUETTE CAT-1 VALIDE
                $query->whereHas('requettes', function ($q) {
                    $q->whereNotNull('etat_greffe')
                        ->where(function ($sub) {
                            $sub->where('etat_greffe', '!=', 'KO')
                                ->orWhere('etat_parquet', '!=', 'KO');
                        })
                        ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                })
                    // 2. OU DOSSIERS SANS AUCUNE REQUETTE CAT-1 VALIDE (mais remplissant les conditions d'état)
                    ->orWhere(function ($q) {
                        $q->whereDoesntHave('requettes', function ($q2) {
                            $q2->whereNotNull('etat_greffe')
                                ->where(function ($sub) {
                                    $sub->where('etat_greffe', '!=', 'KO')
                                        ->orWhere('etat_parquet', '!=', 'KO');
                                })
                                ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                        })
                            ->whereNotNull('etat_greffe')
                            ->where(function ($sub) {
                                $sub->where('etat_greffe', '!=', 'KO')
                                    ->orWhere('etat_parquet', '!=', 'KO');
                            });
                    });
            })
            ->orderByDesc('id')
            ->get();

        return DossierResource::collection($dossiers);
    }

    /*
    public function getRegistreTribunal($id_tr)
    {


        $dossiers = Dossier::with([
            'detenu',
            'garants',
            'affaires',

            'requettes' => function ($query) {
                $query
                    ->whereNotNull('etat_greffe')
                    ->where('etat_greffe', '!=', 'KO')
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->latest('id')
                    ->limit(1)
                    ->with('typerequette');
            }
        ])
            ->where('user_tribunal_id', $id_tr)
            ->where('categorie', 'CAT-1')

            //LOGIQUE CORRECTE 
            ->where(function ($query) {

                // DOSSIERS AYANT AU MOINS UNE REQUETTE CAT-1 VALIDE
                $query->whereHas('requettes', function ($q) {
                    $q->whereNotNull('etat_greffe')
                        ->where('etat_greffe', '!=', 'KO')
                        ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                })

                    // OU DOSSIERS SANS AUCUNE REQUETTE CAT-1 VALIDE
                    ->orWhere(function ($q) {
                        $q->whereDoesntHave('requettes', function ($q2) {
                            $q2->whereNotNull('etat_greffe')
                                ->where('etat_greffe', '!=', 'KO')
                                ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                        })
                            ->whereNotNull('etat_greffe')
                            ->where('etat_greffe', '!=', 'KO');
                    });
            })

            ->orderByDesc('id')
            ->get();

        return DossierResource::collection($dossiers);
    }
*/

    // app/Http/Controllers/DossierController.php

    /*public function searchMultiple(Request $request)
    {
        $nom = $request->input('nom');
        $prenom = $request->input('prenom');
        $cin = $request->input('cin');
        $num_det = $request->input('numero_detention');

        // Paramètres de l'affaire
        $aff_num = $request->input('affaire_numero');
        $aff_code = $request->input('affaire_code');
        $aff_annee = $request->input('affaire_annee');

        $query = Dossier::with(['detenu', 'affaires.tribunal']);

        $query->where(function ($q) use ($nom, $prenom, $cin, $num_det, $aff_num, $aff_code, $aff_annee) {

            // 1. Logique Nom + Prénom (Combinaisons)
            if ($nom && $prenom) {
                $q->orWhereHas('detenu', function ($sub) use ($nom, $prenom) {
                    $sub->where(function ($sq) use ($nom, $prenom) {
                        // Cherche "Nom Prénom" OU "Prénom Nom"
                        $sq->whereRaw("CONCAT(nom, ' ', prenom) LIKE ?", ["%{$nom} {$prenom}%"])
                            ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", ["%{$nom} {$prenom}%"]);
                    });
                });
            }

            // 2. Logique CIN (Exacte)
            if ($cin) {
                $q->orWhereHas('detenu', function ($sub) use ($cin) {
                    $sub->where('cin', $cin);
                });
            }

            // 3. Logique Numéro d'écrou
            if ($num_det) {
                $q->orWhere('numero_detention', $num_det);
            }

            // 4. Logique Affaire (Somme des 3 critères)
            // Ici on cherche un dossier qui possède UNE affaire ayant ces 3 valeurs
            if ($aff_num && $aff_code && $aff_annee) {
                $q->orWhereHas('affaires', function ($sub) use ($aff_num, $aff_code, $aff_annee) {
                    $sub->where('numero', $aff_num)
                        ->where('code', $aff_code)
                        ->where('annee', $aff_annee);
                });
            }
        });

        return response()->json([
            'status' => 'success',
            'data' => $query->limit(10)->get()
        ]);
    }*/
    /*public function searchMultiple(Request $request)
    {
        $nom = $request->input('nom');
        $prenom = $request->input('prenom');
        $cin = $request->input('cin');
        $num_det = $request->input('numero_detention');
        $user_tribunal = $request->input('user_tribunal');



        // Paramètres de l'affaire
        $aff_num = $request->input('affaire_numero');
        $aff_code = $request->input('affaire_code');
        $aff_annee = $request->input('affaire_annee');

        $query = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'requettes.typerequette',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.affaire',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->where('categorie', 'CAT-1')->where('user_tribunal_id', $user_tribunal)->where(function ($q) {
            $q->where('has_antecedent', '!=', 'OUI')
                ->orWhereNull('has_antecedent');
        });

        $query->where(function ($q) use ($nom, $prenom, $cin, $num_det, $aff_num, $aff_code, $aff_annee) {

            // 1. Logique Nom + Prénom (Flexible : "karim ahmadi" trouve "mahmadi karima")
            if ($nom || $prenom) {
                $q->orWhereHas('detenu', function ($sub) use ($nom, $prenom) {
                    $search = trim("$nom $prenom"); // On combine les entrées
                    $sub->where(function ($sq) use ($search) {
                        $sq->whereRaw("CONCAT(nom, ' ', prenom) LIKE ?", ["%{$search}%"])
                            ->orWhereRaw("CONCAT(prenom, ' ', nom) LIKE ?", ["%{$search}%"]);
                    });
                });
            }

            // 2. Logique CIN
            if ($cin) {
                $q->orWhereHas('detenu', function ($sub) use ($cin) {
                    $sub->where('cin', 'LIKE', "%{$cin}%");
                });
            }

            // 3. Logique Numéro d'écrou
            if ($num_det) {
                $q->orWhere('numero_detention', 'LIKE', "%{$num_det}%");
            }

            // 4. Logique Affaire (Format Flexible : 136/2601/2024 ou 2024/2601/136)
            if ($aff_num && $aff_code && $aff_annee) {
                $q->orWhereHas('affaires', function ($sub) use ($aff_num, $aff_code, $aff_annee) {
                    $sub->where(function ($sq) use ($aff_num, $aff_code, $aff_annee) {
                        // On teste les deux formats principaux de concaténation
                        $format1 = "{$aff_num}/{$aff_code}/{$aff_annee}";
                        $format2 = "{$aff_annee}/{$aff_code}/{$aff_num}";

                        $sq->whereRaw("CONCAT(numero, '/', code, '/', annee) LIKE ?", ["%{$format1}%"])
                            ->orWhereRaw("CONCAT(annee, '/', code, '/', numero) LIKE ?", ["%{$format2}%"]);
                    });
                });
            }
        });

        return response()->json([
            'status' => 'success',
            'count' => $query->count(),
            'data' => $query->limit(10)->get()
        ]);
    }*/

    /** Table de normalisation arabe (même ordre en PHP et en SQL) */
    private function arNormMap(): array
    {
        return [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
            'ؤ' => 'و',
            'ئ' => 'ي',
            'ـ' => '',
            'ً' => '',
            'ٌ' => '',
            'ٍ' => '',
            'َ' => '',
            'ُ' => '',
            'ِ' => '',
            'ّ' => '',
            'ْ' => '',
        ];
    }

    /** Normalise une valeur saisie (côté PHP) */
    private function arNormPhp(?string $s): string
    {
        $map = $this->arNormMap();
        $s = ' ' . trim((string) $s);
        $s = str_replace(array_keys($map), array_values($map), $s);
        $s = str_replace(' عبد ال', ' عبدال', $s);   // "عبد الرحيم" = "عبدالرحيم"
        $s = str_replace(' ال', ' ', $s);   // "ال" en début de mot
        $s = str_replace(' ', '', $s);
        return mb_strtoupper($s, 'UTF-8');
    }

    /** Même normalisation appliquée à une colonne (côté SQL Server) */
    private function arNormSql(string $col): string
    {
        // Collation binaire : REPLACE exact sur chaque caractère (tashkeel inclus)
        $expr = "((N' ' + LTRIM(RTRIM(ISNULL($col, N'')))) COLLATE Arabic_BIN)";
        foreach ($this->arNormMap() as $from => $to) {
            $expr = "REPLACE($expr, N'$from', N'$to')";
        }
        $expr = "REPLACE($expr, N' عبد ال', N' عبدال')";
        $expr = "REPLACE($expr, N' ال', N' ')";
        $expr = "REPLACE($expr, N' ', N'')";
        return "UPPER($expr)";
    }
    public function searchMultiple(Request $request)
    {
        $dossier_id    = $request->input('dossier_id');
        $nom           = trim((string) $request->input('nom'));
        $prenom        = trim((string) $request->input('prenom'));
        $cin           = trim((string) $request->input('cin'));
        $num_det       = trim((string) $request->input('numero_detention'));
        $user_tribunal = $request->input('user_tribunal');

        // Valeurs sans aucun chiffre de 1 à 9 ("0", "غير متوفر", "---") : ignorées
        if (!preg_match('/[1-9١-٩]/u', $cin)) {
            $cin = '';
        }
        if (!preg_match('/[1-9١-٩]/u', $num_det)) {
            $num_det = '';
        }

        // Point 3 : toutes les affaires du dossier actuel (pas seulement la 1ère)
        $affaires = $dossier_id
            ? (Dossier::find($dossier_id)?->affaires ?? collect())
            : collect();

        $query = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'requettes.typerequette',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.affaire',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->where('categorie', 'CAT-1')->where('user_tribunal_id', $user_tribunal)->where(function ($q) {
            $q->where('has_antecedent', '!=', 'OUI')
                ->orWhereNull('has_antecedent');
        });

        // Point 1 : exclure le dossier actuel AVANT le limit(10)
        if ($dossier_id) {
            $query->where('id', '!=', $dossier_id);
        }

        $query->where(function ($q) use ($nom, $prenom, $cin, $num_det, $affaires) {
            // Aucun critère exploitable => aucun résultat
            $q->whereRaw('1 = 0');

            // Point 2 : nom ET prénom comparés après normalisation (2 ordres)
            if ($nom !== '' && $prenom !== '') {
                $nNom    = $this->arNormPhp($nom);
                $nPrenom = $this->arNormPhp($prenom);
                $sqlNom    = $this->arNormSql('nom');
                $sqlPrenom = $this->arNormSql('prenom');

                $q->orWhereHas('detenu', function ($sub) use ($nNom, $nPrenom, $sqlNom, $sqlPrenom) {
                    $sub->where(function ($sq) use ($nNom, $nPrenom, $sqlNom, $sqlPrenom) {
                        $sq->whereRaw("$sqlNom = ? AND $sqlPrenom = ?", [$nNom, $nPrenom])
                            ->orWhereRaw("$sqlNom = ? AND $sqlPrenom = ?", [$nPrenom, $nNom]);
                    });
                });
            }

            // CIN : égalité exacte
            if ($cin !== '') {
                $q->orWhereHas('detenu', function ($sub) use ($cin) {
                    $sub->where('cin', $cin);
                });
            }

            // Numéro de détention : égalité exacte
            if ($num_det !== '') {
                $q->orWhere('numero_detention', $num_det);
            }

            // Point 3 : chaque affaire du dossier actuel
            foreach ($affaires as $a) {
                if ($a->numero && $a->code && $a->annee) {
                    $q->orWhereHas('affaires', function ($sub) use ($a) {
                        $sub->where('numero', $a->numero)
                            ->where('code', $a->code)
                            ->where('annee', $a->annee);
                    });
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'count'  => $query->count(),
            'data'   => $query->limit(10)->get(),
        ]);
    }
    public function forwardDossier(Request $request, Dossier $dossier, OperationService $operationService)
    {
        $dossier->date_envoi_greffe = now()->format('Y-m-d H:i:s.v');
        $dossier->etat_greffe = "NT";
        $dossier->save();
        $userId = (int) Auth::id();
        $operationService->logOperation(
            $dossier->id,
            'TR-ENVOI-TO-GREFFE', // Mettez l'ID correspondant à "Ajout requête"
            $requette->id ?? null,
            $userId,

        );
        return new DossierResource($dossier);
    }

    public function reForwardDossierToGreffe(Request $request,  Dossier $dossier, OperationService $operationService)
    {
        // $dossier = Dossier::findOrFail($dossier_id);

        $dossier->date_envoi_greffe = now()->format('Y-m-d H:i:s.v');
        $dossier->etat_greffe = "NT";
        $dossier->nbr_redirection += 1; // Ou $dossier->nbr_redirection++
        $dossier->observation_redirection = $request->observation_redirection;
        $dossier->save();

        $userId = (int) Auth::id();
        $operationService->logOperation(
            $dossier->id,
            'TR-ENVOI-TO-GREFFE', // Mettez l'ID correspondant à "Ajout requête"
            $requette->id ?? null,
            $userId,
            $dossier->observation_redirection
        );
        return new DossierResource($dossier);
    }

    public function uploadOnePj(Request $request, $dossier_id)
    {
        /* $request->validate([
            'file' => 'required|file|mimes:pdf|max:153600',
            'type' => 'required|string'
        ]);*/
        $request->validate([
            'file' => 'required|file|mimes:pdf|max:153600',
            'type' => 'required|string',
            'affaire_id' => 'nullable|integer',
        ]);

        $lockKey = "upload-one-pj-{$dossier_id}-{$request->type}" . ($request->affaire_id ? "-{$request->affaire_id}" : '');
        $lock = Cache::lock($lockKey, 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Un envoi est déjà en cours pour ce document.'], 429);
        }
        try {
            $file = $request->file('file');
            $path = $file->store('temp/openbee_uploads');

            // Mappage du type vers l'ID OpenBee (comme dans votre controller actuel)
            $fileMappings = [
                'copie_dgapr' => 8,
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
            ]];

            // Lancer le job immédiatement pour ce fichier seul
            UploadDossierPJsJob::dispatch($dossier_id, $fileData, [])->onQueue('openbee_uploads');

            return response()->json(['message' => 'Fichier en cours de traitement']);
        } finally {
            $lock->release();
        }
    }

    /*public function updateInfosOnly(Request $request, $id)

    {

        \Log::debug('***********Modification Personelle des Dossier **************** :', $request->all());


        //$dossier = $requette->dossier;
        $dossier = Dossier::findOrFail($id);
        $detenu = $dossier->detenu;

        // Mise à jour Détenu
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
        $dossier->update($request->only([
            'numeromp',
            'prison_id',
            'date_sortie'
        ]));

        return response()->json(['message' => 'Mise à jour réussie']);
    }*/
    public function updateInfosOnly(Request $request, $id, OperationService $operationService)
    {
        Log::info('updateInfosOnly - reçu', $request->all());

        $dossier = Dossier::findOrFail($id);
        $detenu = $dossier->detenu;

        // Mise à jour Détenu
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
        /*
        // Mise à jour Dossier (assignation directe, comme terminerDossierTr)
        $dossier->numeromp = $request->numeromp ?? $dossier->numeromp;
        $dossier->date_sortie = $request->date_sortie ?? $dossier->date_sortie;
        $dossier->prison_id = is_numeric($request->prison_id) ? (int) $request->prison_id : null;

        // معتقل/سراح modifiable uniquement si typedossier = 1
        $nature = (int) $request->naturedossiers_id;
        if ((int) $dossier->typedossier_id === 1 && in_array($nature, [1, 2], true)) {
            $dossier->naturedossiers_id = $nature;
            $dossier->objetdemande_id = ($nature === 2 && is_numeric($request->objetdemande_id))
                ? (int) $request->objetdemande_id
                : null;
        }

        $dossier->save();*/
        // Mise à jour Dossier
        $dossier->numeromp = $request->numeromp ?? $dossier->numeromp;

        $type = (int) $request->typedossier_id;
        if (in_array($type, [1, 2], true)) {
            $dossier->typedossier_id = $type;
        }

        $dossier->prison_id = is_numeric($request->prison_id) ? (int) $request->prison_id : null;
        $dossier->numero_detention = $request->numerolocal ?: null;
        $dossier->date_sortie = $request->date_sortie ?: null;

        // معتقل/سراح uniquement si typedossier = 1, sinon معتقل par défaut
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
                null,
                (int) Auth::id()
            );
        }
        Log::info('updateInfosOnly - après save', [
            'typedossier_id'    => $dossier->typedossier_id,
            'naturedossiers_id' => $dossier->naturedossiers_id,
            'objetdemande_id'   => $dossier->objetdemande_id,
        ]);

        return response()->json(['message' => 'Mise à jour réussie']);
    }

    // AJOUTEZ ou MODIFIEZ la méthode de traitement des PJ dans votre DossierController.php :
    public function addPjsFromDetails(Request $request, $id)
    {
        $dossier = Dossier::findOrFail($id);
        $filesToProcess = [];
        $typepjLabels = TypePj::pluck('libelle', 'id')->toArray();

        foreach ($request->input('pjs', []) as $index => $pjData) {
            // Juste après la ligne 1570 (début du foreach) — temporaire pour debug :
            Log::info('PJ DATA REÇU', [
                'typepj_id'         => $pjData['typepj_id'],
                'autre_observation' => $pjData['autre_observation'] ?? 'VIDE',
                'fieldname'         => $pjData['fieldname'] ?? 'VIDE',
            ]);
            // Préréquis 2 & 4 : On récupère le nom dynamique généré par le Front
            $fieldName = $pjData['fieldname'];

            if ($request->hasFile($fieldName)) {
                $file = $request->file($fieldName);

                // Validation (Règle 8)
                if ($file->getClientOriginalExtension() !== 'pdf' || $file->getSize() > (100 * 1024 * 1024)) {
                    continue;
                }

                $tempPath = $file->store('temp/openbee_uploads');

                /*$filesToProcess[] = [
                    'path' => $tempPath,
                    'typepjId' => $pjData['typepj_id'],
                    'fieldName' => $fieldName,
                    'originalName' => $file->getClientOriginalName(),
                    'observation' => !empty($pjData['autre_observation'])
                        ? $pjData['autre_observation']
                        : ($typepjLabels[$pjData['typepj_id']] ?? 'PJ'),
                ];*/

                // APRÈS (avec les clés manquantes) :
                $filesToProcess[] = [
                    'path'                => $tempPath,
                    'typepjId'            => $pjData['typepj_id'],
                    'fieldName'           => $fieldName,
                    'originalName'        => $file->getClientOriginalName(),
                    'affaireId'           => $pjData['affaire_id'] ?? null,        // ← AJOUT
                    'context_requette_id' => $pjData['requette_id'] ?? null,       // ← AJOUT
                    'observation'         => !empty($pjData['autre_observation'])
                        ? $pjData['autre_observation']
                        : ($typepjLabels[$pjData['typepj_id']] ?? 'PJ'),
                ];
            }
        }

        if (!empty($filesToProcess)) {
            // Préréquis 1 & 10 : Insertion standard via Job
            UploadDossierPJsJob::dispatch($dossier->id, $filesToProcess, [])
                ->onQueue('openbee_uploads');
        }

        return response()->json(['message' => 'Traitement lancé'], 200);
    }


    // ========================================================================
    // ÉCRAN 1 : demandes.component (liste "toujours en attente")
    // ========================================================================

    public function dossiersTrServerSide(Request $request)
    {
        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $perPage  = max(1, $endRow - $startRow);
        $page     = (int) floor($startRow / $perPage) + 1;

        $query = $this->buildDossiersTrQuery($request->input('filters', []));
        $this->applyDossiersTrSorting($query, $request->input('sortModel', []));

        $dossiers = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'rows'    => DossierResource::collection($dossiers->items()),
            'lastRow' => $dossiers->total(),
        ]);
    }

    public function exportDossiersTr(Request $request)
    {
        $filters  = $request->input('filters', []);
        $dossiers = $this->buildDossiersTrQuery($filters)->get();

        return Excel::download(new DossiersTrExport($dossiers), 'liste-demandes.xlsx');
    }

    /** Conservée pour compatibilité descendante si un autre écran l'appelle encore. */
    public function dossiersTr(Request $request)
    {
        $dossiers = $this->buildDossiersTrQuery($request->input('filters', []))
            ->orderBy('id', 'desc')
            ->paginate($request->input('per_page', 50));

        return new DossierResource($dossiers);
    }

    private function buildDossiersTrQuery(array $f): Builder
    {
        $query = Dossier::with([
            'detenu',
            'affaires',
            'typedossier',
            'naturedossier',
            'objetdemande',
            'sourcedemande',
            'LibelleTribunalUtilisateur',
            // Requêtes CAT-1 : numéro R-XXXXXXXX + données pour "الوضعية"
            'requettes' => function ($q) {
                $q->select(
                    'requettes.id',
                    'requettes.dossier_id',
                    'requettes.numero',
                    'requettes.typerequette_id',
                    'requettes.etat_greffe',
                    'requettes.etat_parquet'
                )
                    ->whereNotNull('requettes.numero')
                    ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'))
                    ->withCount('pjs');
            },
            'requettes.typerequette',
        ])
            ->withCount('pjs')
            ->whereNotNull('user_tribunal_id')
            ->where(function ($q) {
                $q->whereNull('has_antecedent')->orWhere('has_antecedent', '!=', 'OUI');
            })
            // Spécifique à cet écran : dossiers PAS encore reçus par la DAPG
            // et provenant uniquement d'une demande (D) ou d'une requête (R)
            ->where(function ($q) {
                $q->whereNull('tr_dapg')->orWhere('tr_dapg', '!=', 'OK');
            })
            ->whereIn('originedossier', ['D', 'R'])
            // Nouvelle condition : uniquement les dossiers de catégorie CAT-1
            ->where('categorie', 'CAT-1');

        $this->applyCommonDossierTrFilters($query, $f);

        return $query;
    }

    // ========================================================================
    // ÉCRAN 2 : all-received-dossiers-from-tr.component (liste complète,
    // avec switch "dossiers reçus")
    // ========================================================================

    public function allReceivedDossiersTrServerSide(Request $request)
    {
        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $perPage  = max(1, $endRow - $startRow);
        $page     = (int) floor($startRow / $perPage) + 1;

        $query = $this->buildAllReceivedDossiersTrQuery($request->input('filters', []));
        $this->applyDossiersTrSorting($query, $request->input('sortModel', []));

        $dossiers = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'rows'    => DossierResource::collection($dossiers->items()),
            'lastRow' => $dossiers->total(),
        ]);
    }

    public function exportAllReceivedDossiersTr(Request $request)
    {
        $filters  = $request->input('filters', []);
        $dossiers = $this->buildAllReceivedDossiersTrQuery($filters)->get();

        return Excel::download(
            new AllReceivedDossiersTrExport($dossiers),
            'liste-dossiers-recus-tribunaux.xlsx',
        );
    }

    public function exportStatsReceivedDossiersTr(Request $request)
    {
        /*$filters = $request->input('filters', []);
        unset($filters['dossiers_recus']);*/

        // Statistiques globales : aucun filtre du formulaire n'est appliqué
        $filters = [];

        $countBy = function (Builder $q, string $col) {
            return $q->select($col)
                ->selectRaw('COUNT(*) as total')
                ->groupBy($col)
                ->pluck('total', $col);
        };

        $tribunals = Tribunal::where('type_tribunal', 'C')
            ->orderBy('id')
            ->get(['id', 'libelle']);

        $feuilles = [
            1 => 'العفو',
            2 => 'الافراج المقيد بشروط',
        ];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        foreach ($feuilles as $typeId => $nomFeuille) {
            $f = array_merge($filters, ['typedossier' => $typeId]);

            // ---- Tableau 1 : dossiers ----
            // ---- Tableau 1 : dossiers ----
            $dossiersTous = $countBy(
                $this->buildAllReceivedDossiersTrQuery($f),
                'user_tribunal_id'
            );
            $dossiersPrets = $countBy(
                $this->buildAllReceivedDossiersTrQuery($f)
                    ->where('etat', 'OK')->where('tr_tribunal', 'OK'),
                'user_tribunal_id'
            );
            $dossiersRecus = $countBy(
                $this->buildAllReceivedDossiersTrQuery($f)->where('tr_dapg', 'OK'),
                'user_tribunal_id'
            );

            // ---- Tableau 2 : requêtes CAT-2 ----

            // ---- Tableau 2 : requêtes CAT-2 ----
            $requettesToutes = $countBy(
                $this->buildStatsRequettesCat2Query($f),
                'tribunal_id'
            );
            $requettesPretes = $countBy(
                $this->buildStatsRequettesCat2Query($f)->where('etat_tribunal', 'TR'),
                'tribunal_id'
            );
            $requettesRecues = $countBy(
                $this->buildStatsRequettesCat2Query($f)->where('tr_dapg', 'OK'),
                'tribunal_id'
            );

            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($nomFeuille);
            $sheet->setRightToLeft(true);

            /*$next = $this->writeStatsTable($sheet, 1, 'الملفات', $tribunals, $dossiersPrets, $dossiersRecus);
            $this->writeStatsTable($sheet, $next + 1, 'الأجوبة', $tribunals, $requettesPretes, $requettesRecues);

            $sheet->getColumnDimension('A')->setWidth(28.3);
            $sheet->getColumnDimension('B')->setWidth(10);
            $sheet->getColumnDimension('C')->setWidth(14);*/

            $next = $this->writeStatsTable($sheet, 1, 'الملفات', $tribunals, $dossiersTous, $dossiersPrets, $dossiersRecus);
            $this->writeStatsTable($sheet, $next + 1, 'الأجوبة', $tribunals, $requettesToutes, $requettesPretes, $requettesRecues);

            $sheet->getColumnDimension('A')->setWidth(28.3);
            $sheet->getColumnDimension('B')->setWidth(10);
            $sheet->getColumnDimension('C')->setWidth(10);
            $sheet->getColumnDimension('D')->setWidth(14);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'statistiques-tribunaux.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Requêtes CAT-2 transmises au tribunal + filtres du formulaire applicables */
    private function buildStatsRequettesCat2Query(array $f): Builder
    {
        $query = Requette::query()
            ->where('etat', 'TR')
            ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-2'));

        if (!empty($f['user_tribunal_libelle'])) {
            $query->where('tribunal_id', $f['user_tribunal_libelle']);
        }
        if (!empty($f['date_debut'])) {
            $query->whereDate('date', '>=', $f['date_debut']);
        }
        if (!empty($f['date_fin'])) {
            $query->whereDate('date', '<=', $f['date_fin']);
        }
        if (!empty($f['numero'])) {
            $query->where('numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numero_dapg']) || !empty($f['typedossier']) || !empty($f['naturedossier']) || !empty($f['nom_detenu'])) {
            $query->whereHas('dossier', function ($d) use ($f) {
                if (!empty($f['numero_dapg'])) {
                    $d->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
                }
                if (!empty($f['typedossier'])) {
                    $d->where('typedossier_id', $f['typedossier']);
                }
                if (!empty($f['naturedossier'])) {
                    $d->where('naturedossiers_id', $f['naturedossier']);
                }
                if (!empty($f['nom_detenu'])) {
                    $d->whereHas('detenu', function ($q) use ($f) {
                        $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                            ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
                    });
                }
            });
        }

        return $query;
    }

    /** Écrit un tableau (titre + en-tête + lignes) à partir de $start, retourne la ligne suivante libre */
   /* private function writeStatsTable($sheet, int $start, string $titre, $tribunals, $prets, $recus): int
    {
        $sheet->mergeCells("A$start:C$start");
        $sheet->setCellValue("A$start", $titre);

        $head = $start + 1;
        $sheet->fromArray(['المحكمة', 'المنجزة', 'التي تم تسلمها'], null, "A$head");

        $row = $head + 1;
        foreach ($tribunals as $t) {
            $sheet->setCellValue("A$row", $t->libelle);
            $sheet->setCellValue("B$row", (int) ($prets[$t->id] ?? 0));
            $sheet->setCellValue("C$row", (int) ($recus[$t->id] ?? 0));
            $row++;
        }
        $last = $row - 1;

        $sheet->getStyle("A$start:C$last")->applyFromArray([
            'font'      => ['name' => 'Calibri', 'size' => 11],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->getStyle("A$start:C$head")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFFF00']],
        ]);

        return $row + 1; // + 1 ligne vide entre les tableaux
    }*/
    /** Écrit un tableau (titre + en-tête + lignes) à partir de $start, retourne la ligne suivante libre */
    private function writeStatsTable($sheet, int $start, string $titre, $tribunals, $tous, $prets, $recus): int
    {
        $sheet->mergeCells("A$start:D$start");
        $sheet->setCellValue("A$start", $titre);

        $head = $start + 1;
        $sheet->fromArray(['المحكمة', 'الكل', 'المنجزة', 'التي تم تسلمها'], null, "A$head");

        $row = $head + 1;
        foreach ($tribunals as $t) {
            $sheet->setCellValue("A$row", $t->libelle);
            $sheet->setCellValue("B$row", (int) ($tous[$t->id] ?? 0));
            $sheet->setCellValue("C$row", (int) ($prets[$t->id] ?? 0));
            $sheet->setCellValue("D$row", (int) ($recus[$t->id] ?? 0));
            $row++;
        }
        $last = $row - 1;

        $sheet->getStyle("A$start:D$last")->applyFromArray([
            'font'      => ['name' => 'Calibri', 'size' => 11],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->getStyle("A$start:D$head")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFFF00']],
        ]);

        return $row + 1; // + 1 ligne vide entre les tableaux
    }
    private function buildAllReceivedDossiersTrQuery(array $f): Builder
    {
        $query = Dossier::with([
            'detenu',
            'affaires',
            'affaires.tribunal',
            'typedossier',
            'naturedossier',
            'objetdemande',
            'sourcedemande',
            'LibelleTribunalUtilisateur',
            // Requêtes CAT-1 : numéro R-XXXXXXXX + données pour "الوضعية"
            'requettes' => function ($q) {
                $q->select(
                    'requettes.id',
                    'requettes.dossier_id',
                    'requettes.numero',
                    'requettes.typerequette_id',
                    'requettes.etat_greffe',
                    'requettes.etat_parquet'
                )
                    ->whereNotNull('requettes.numero')
                    ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'))
                    ->withCount('pjs');
            },
            'requettes.typerequette',
        ])
            ->withCount('pjs')
            ->whereNotNull('user_tribunal_id')
            ->where(function ($q) {
                $q->whereNull('has_antecedent')->orWhere('has_antecedent', '!=', 'OUI');
            })
            ->whereIn('originedossier', ['R', 'D']) // exclut null et toute autre valeur
            // Nouvelle condition : uniquement les dossiers de catégorie CAT-1
            ->where('categorie', 'CAT-1');

        $this->applyCommonDossierTrFilters($query, $f);

        /*if (!empty($f['dossiers_recus'])) {
            $query->where('tr_dapg', 'OK');
        }*/

        // التسلم من طرف الوزارة : '' = الكل | 'OUI' = تم تسلمها | 'NON' = لم يتم تسلمها
        $recus = $f['dossiers_recus'] ?? '';
        if ($recus === 'OUI' || $recus === true) {
            $query->where('tr_dapg', 'OK');
        } elseif ($recus === 'NON') {
            $query->where(function ($q) {
                $q->whereNull('tr_dapg')->orWhere('tr_dapg', '!=', 'OK');
            });
        }

        // تاريخ التسلم من طرف الوزارة
        $dapgDebut = $this->extractDate($f['date_tr_dapg_debut'] ?? null);
        $dapgFin   = $this->extractDate($f['date_tr_dapg_fin'] ?? null);
        if ($dapgDebut) {
            $query->whereDate('date_tr_dapg', '>=', $dapgDebut);
        }
        if ($dapgFin) {
            $query->whereDate('date_tr_dapg', '<=', $dapgFin);
        }

        return $query;
    }

    // ========================================================================
    // Logique de filtrage PARTAGÉE entre les deux écrans
    // (reprend exactement le formulaire filterForm des deux composants Angular)
    // ========================================================================

    private function applyCommonDossierTrFilters(Builder $query, array $f): void
    {
        /*if (!empty($f['numero'])) {
            $query->where('numero', 'like', '%' . $f['numero'] . '%');
        }*/
        /*if (!empty($f['numero'])) {
            // Recherche sur D-XXXXXXXX (dossier) OU R-XXXXXXXX (requête CAT-1)
            $query->where(function ($q) use ($f) {
                $q->where('numero', 'like', '%' . $f['numero'] . '%')
                    ->orWhereHas('requettes', function ($r) use ($f) {
                        $r->where('numero', 'like', '%' . $f['numero'] . '%')
                            ->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'));
                    });
            });
        }*/

        if (!empty($f['numero'])) {
            // Recherche sur D-XXXXXXXX (dossier) OU R-XXXXXXXX (requête CAT-1)
            // Sous-requête UNION au lieu de OR + whereHas imbriqués (timeout SQL Server)
            $like      = '%' . trim($f['numero']) . '%';
            $typeTable = (new TypeRequette())->getTable();

            $idsDossiers = DB::table('dossiers')
                ->select('id')
                ->where('numero', 'like', $like);

            $idsRequettes = DB::table('requettes')
                ->join($typeTable, "$typeTable.id", '=', 'requettes.typerequette_id')
                ->where("$typeTable.cat", 'CAT-1')
                ->where('requettes.numero', 'like', $like)
                ->select('requettes.dossier_id as id');

            $query->whereIn('dossiers.id', $idsDossiers->union($idsRequettes));
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }

        if (!empty($f['numero_affaire'])) {
            $query->whereHas('affaires', function ($q) use ($f) {
                $q->where('numeroaffaire', 'like', '%' . $f['numero_affaire'] . '%');
            });
        }

        if (!empty($f['nom_detenu'])) {
            $query->whereHas('detenu', function ($q) use ($f) {
                $q->where('nom', 'like', '%' . $f['nom_detenu'] . '%')
                    ->orWhere('prenom', 'like', '%' . $f['nom_detenu'] . '%');
            });
        }

        if (!empty($f['user_tribunal_libelle'])) {
            $query->where('user_tribunal_id', $f['user_tribunal_libelle']);
        }

        if (!empty($f['typedossier'])) {
            $query->where('typedossier_id', $f['typedossier']);
        }

        if (!empty($f['naturedossier'])) {
            $query->where('naturedossiers_id', $f['naturedossier']);
        }

        /*if (!empty($f['etat'])) {
            if ($f['etat'] === 'NT') {
                $query->where('etat', 'NT');
            } elseif ($f['etat'] === 'OK_not_ready') {
                $query->where('etat', 'OK')
                    ->where(function ($q) {
                        $q->where(function ($q2) {
                            $q2->whereNull('tr_tribunal');
                        })->orWhere(function ($q2) {
                            $q2->where('tr_tribunal', '!=', 'OK');
                        });
                    });
            } elseif ($f['etat'] === 'OK_ready') {
                $query->where('etat', 'OK')->where('tr_tribunal', 'OK');
            }
        }*/
        if (!empty($f['etat'])) {
            if ($f['etat'] === 'NT') {
                // طلب جديد
                $this->whereEtatNouveauTr($query);
            } elseif ($f['etat'] === 'OK_not_ready') {
                // في طور التجهيز (hors ملف جاهز)
                $query->where(function ($q) {
                    $q->whereNull('etat')
                        ->orWhere('etat', '!=', 'OK')
                        ->orWhereNull('tr_tribunal')
                        ->orWhere('tr_tribunal', '!=', 'OK');
                });
                $this->whereEtatEnCoursTr($query);
            } elseif ($f['etat'] === 'OK_ready') {
                // ملف جاهز
                $query->where('etat', 'OK')->where('tr_tribunal', 'OK');
            }
        }
        $dateDebut = $this->extractDate($f['date_debut'] ?? null);
        $dateFin   = $this->extractDate($f['date_fin'] ?? null);

        if ($dateDebut) {
            $query->whereDate('created_at', '>=', $dateDebut);
        }

        if ($dateFin) {
            $query->whereDate('created_at', '<=', $dateFin);
        }

        if (!empty($f['date_sortie'])) {
            $query->whereNotNull('date_sortie')
                ->where('date_sortie', '!=', '')
                ->whereDate('date_sortie', '>', $f['date_sortie']);
        }

        // التي تم ارجاعها : uniquement les dossiers retournés par la DAPG (date de retour renseignée)
        // ALL = tous | KO = pas encore refaits | OK = refaits
        if (!empty($f['retour_dapg'])) {
            $query->whereNotNull('date_retour_dapg_tr');
            if ($f['retour_dapg'] === 'ALL') {
                $query->whereIn('etat_retour_dapg_tr', ['KO', 'OK']);
            } else {
                $query->where('etat_retour_dapg_tr', $f['retour_dapg']);
            }
        }

        // تاريخ الانجاز : D -> date_etat_ok / R -> date_tr_tribunal si tr_tribunal = OK (même règle que la grille)
        $readyDebut = $this->extractDate($f['date_readiness_debut'] ?? null);
        $readyFin   = $this->extractDate($f['date_readiness_fin'] ?? null);
        if ($readyDebut || $readyFin) {
            $bornes = function ($q, string $col) use ($readyDebut, $readyFin) {
                if ($readyDebut) $q->whereDate($col, '>=', $readyDebut);
                if ($readyFin)   $q->whereDate($col, '<=', $readyFin);
            };
            $query->where(function ($w) use ($bornes) {
                $w->where(function ($d) use ($bornes) {
                    $d->where('originedossier', 'D');
                    $bornes($d, 'date_etat_ok');
                })->orWhere(function ($r) use ($bornes) {
                    $r->where('originedossier', 'R')->where('tr_tribunal', 'OK');
                    $bornes($r, 'date_tr_tribunal');
                });
            });
        }
    }
    /**
     * "في طور التجهيز" :
     * - ancien cas : etat = OK sans tr_tribunal = OK
     * - D : >= 3 PJ sur le dossier OU etat_greffe = NT OU etat_parquet = NT
     * - R : requête CAT-1 avec >= 3 PJ OU etat_greffe = NT OU etat_parquet = NT
     */
    private function whereEtatEnCoursTr(Builder $query): void
    {
        $query->where(function ($w) {
            $w->where(function ($x) {
                $x->where('etat', 'OK')->where(function ($y) {
                    $y->whereNull('tr_tribunal')->orWhere('tr_tribunal', '!=', 'OK');
                });
            })
                ->orWhere(function ($x) {
                    $x->where('originedossier', 'D')->where(function ($y) {
                        $y->has('pjs', '>=', 3)
                            ->orWhere('etat_greffe', 'NT')
                            ->orWhere('etat_parquet', 'NT')
                            ->orWhere('etat_greffe', 'TR')
                            ->orWhere('etat_parquet', 'TR');
                    });
                })
                ->orWhere(function ($x) {
                    $x->where('originedossier', 'R')->whereHas('requettes', function ($r) {
                        $r->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'))
                            ->where(function ($y) {
                                $y->has('pjs', '>=', 3)
                                    ->orWhere('etat_greffe', 'NT')
                                    ->orWhere('etat_parquet', 'NT')
                                    ->orWhere('etat_greffe', 'TR')
                                    ->orWhere('etat_parquet', 'TR');
                            });
                    });
                });
        });
    }

    /**
     * "طلب جديد" : etat = NT et aucune condition de "في طور التجهيز"
     */
    private function whereEtatNouveauTr(Builder $query): void
    {
        $query->where('etat', 'NT')->where(function ($w) {
            $w->where(function ($x) {
                $x->where('originedossier', 'D')
                    ->has('pjs', '<', 3)
                    ->where(function ($y) {
                        $y->whereNull('etat_greffe')->orWhere('etat_greffe', '!=', 'NT');
                    })
                    ->where(function ($y) {
                        $y->whereNull('etat_parquet')->orWhere('etat_parquet', '!=', 'NT');
                    });
            })
                ->orWhere(function ($x) {
                    $x->where('originedossier', 'R')->whereDoesntHave('requettes', function ($r) {
                        $r->whereHas('typerequette', fn($t) => $t->where('cat', 'CAT-1'))
                            ->where(function ($y) {
                                $y->has('pjs', '>=', 3)
                                    ->orWhere('etat_greffe', 'NT')
                                    ->orWhere('etat_parquet', 'NT');
                            });
                    });
                });
        });
    }

    /** Garde uniquement une date valide au format Y-m-d (ex : "272026-08-01" → "2026-08-01") */
    private function extractDate($value): ?string
    {
        if (empty($value)) return null;
        return preg_match('/\d{4}-\d{2}-\d{2}/', (string) $value, $m) ? $m[0] : null;
    }

    private function applyDossiersTrSorting($query, array $sortModel): void
    {
        $allowedColumns = ['numero', 'numero_dapg', 'etat', 'created_at', 'id'];

        if (empty($sortModel)) {
            $query->orderBy('id', 'desc');
            return;
        }

        foreach ($sortModel as $sort) {
            $colId     = $sort['colId'] ?? null;
            $direction = ($sort['sort'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

            if (in_array($colId, $allowedColumns, true)) {
                $query->orderBy($colId, $direction);
            }
        }
    }

    // ========================================================================
    // Suppression : conservée telle quelle, ne dépend pas du chargement
    // complet en mémoire — aucun changement nécessaire ici.
    // (déjà présente dans ton controller, non dupliquée dans ce fichier)
    // ========================================================================



    /**
     * ============================================================================
     * À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
     * ============================================================================
     *
     * ⚠️ CE ENDPOINT N'UTILISE PAS le trait HasServerSideRowModel — il ne
     * s'applique pas ici. Le trait suppose UNE SEULE requête Eloquent paginable ;
     * cet écran combine deux tables (dossiers ET requettes), donc la pagination
     * doit être faite manuellement via une UNION SQL.
     *
     * PRINCIPE :
     * 1. On construit 2 requêtes légères (juste id + type + date), une par table,
     *    avec TOUS les filtres déjà appliqués en SQL.
     * 2. On les combine avec un UNION ALL, on trie et on découpe UNIQUEMENT ce
     *    UNION (id/type/date = quelques octets par ligne, pas les relations).
     * 3. Seulement pour les ~20 lignes de la page demandée, on va chercher les
     *    objets complets (avec relations) dans Dossier et Requette séparément.
     * 4. On réassemble dans le bon ordre.
     *
     * ⚠️ Colonnes vérifiées dans ton code existant :
     * - dossiers.detenu_id (FK vers detenus.id)
     * - requettes.dossier_id (FK vers dossiers.id)
     * - naturedossiers_id (avec le "s")
     *
     * ⚠️ Limite assumée : le tri ne se fait que sur une colonne "date" commune
     * (created_at pour les dossiers, date pour les requettes), pas sur les
     * colonnes cliquables de la grille — trier une UNION de 2 tables
     * différentes par une colonne arbitraire n'a pas de sens structurel.
     * L'ancien code ne triait déjà pas explicitement (juste une concaténation
     * de tableaux), donc ce n'est pas une régression.
     */
    /*
    public function dossiersRequettesGreffeServerSide(Request $request)
    {
        $f          = $request->input('filters', []);
        $trId       = $f['tribunal_id'] ?? null;
        $etatGreffe = $f['etat_greffe'] ?? 'NT';

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierGreffeIdsQuery($trId, $etatGreffe, $f);
        $requetteIdsQuery = $this->buildRequetteGreffeIdsQuery($trId, $etatGreffe, $f);

        // Totaux (comptage léger, chaque requête ne compte que des ids)
        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        // UNION triée + paginée — seule cette étape touche potentiellement
        // beaucoup de lignes, mais avec seulement 3 colonnes chacune.
        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        // Hydratation complète UNIQUEMENT pour les ids de cette page
        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        // Réassemblage dans l'ordre exact renvoyé par l'UNION triée
        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);
    }
*/
    public function dossiersRequettesGreffeServerSide(Request $request)
    {
        $f          = $request->input('filters', []);
        $trId       = $f['tribunal_id'] ?? null;
        $etatGreffe = $f['etat_greffe'] ?? 'NT'; // 'NT' | 'IMPOSSIBLE' | 'TR'

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierGreffeIdsQuery($trId, $etatGreffe, $f);
        $requetteIdsQuery = $this->buildRequetteGreffeIdsQuery($trId, $etatGreffe, $f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
            'motifGreffe:id,libelle', // ← AJOUT
        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
            'motifGreffe:id,libelle', // ← AJOUT
        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);
    }
    /**
     * Onglets greffe :
     * - 'NT'         → غير منجز          : etat_greffe = 'NT' ET motif_greffe_id IS NULL
     * - 'IMPOSSIBLE' → تعذر إنجازها الآن : etat_greffe = 'NT' ET motif_greffe_id IS NOT NULL
     * - 'TR'         → منجز              : etat_greffe = 'TR' (inchangé)
     */
    private function applyEtatGreffeTab($query, string $t, string $etatGreffe): void
    {
        if ($etatGreffe === 'IMPOSSIBLE') {
            $query->where("$t.etat_greffe", 'NT')->whereNotNull("$t.motif_greffe_id");
        } elseif ($etatGreffe === 'NT') {
            $query->where("$t.etat_greffe", 'NT')->whereNull("$t.motif_greffe_id");
        } else {
            $query->where("$t.etat_greffe", $etatGreffe);
        }
    }

    /* private function buildDossierGreffeIdsQuery($trId, string $etatGreffe, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where('dossiers.categorie', 'CAT-1')
            ->where('dossiers.originedossier', '!=', 'DAPG-ENCOURS')
            ->where(function ($q) {
                $q->whereNull('dossiers.has_antecedent')->orWhere('dossiers.has_antecedent', '!=', 'OUI');
            })
            ->where(function ($q) {
                $q->whereNull('dossiers.tr_tribunal')->orWhere('dossiers.tr_tribunal', '!=', 'OK');
            })
            ->where('dossiers.etat_greffe', $etatGreffe);
        $cats = !empty($f['cat_requette']) ? [$f['cat_requette']] : ['CAT-1', 'CAT-2'];
        $query->whereIn('dossiers.categorie', $cats);
        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }*/
    private function buildDossierGreffeIdsQuery($trId, string $etatGreffe, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where('dossiers.categorie', 'CAT-1')
            ->where('dossiers.originedossier', '!=', 'DAPG-ENCOURS')
            ->where(function ($q) {
                $q->whereNull('dossiers.has_antecedent')->orWhere('dossiers.has_antecedent', '!=', 'OUI');
            })
            ->where(function ($q) {
                $q->whereNull('dossiers.tr_tribunal')->orWhere('dossiers.tr_tribunal', '!=', 'OK');
            });
        // ← MODIFIÉ : remplace ->where('dossiers.etat_greffe', $etatGreffe)
        $this->applyEtatGreffeTab($query, 'dossiers', $etatGreffe);

        $cats = !empty($f['cat_requette']) ? [$f['cat_requette']] : ['CAT-1', 'CAT-2'];
        $query->whereIn('dossiers.categorie', $cats);
        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }
    /*  private function buildRequetteGreffeIdsQuery($trId, string $etatGreffe, array $f)
    {
        $typeRequetteTable = (new TypeRequette())->getTable();
        $cats = !empty($f['cat_requette']) ? [$f['cat_requette']] : ['CAT-1', 'CAT-2'];

        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->join($typeRequetteTable, 'requettes.typerequette_id', '=', $typeRequetteTable . '.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR')
            ->where(function ($q) {
                $q->where('requettes.etat_tribunal', '!=', 'TR')->orWhereNull('requettes.etat_tribunal');
            })
            ->where('requettes.etat_greffe', $etatGreffe)
            ->whereIn($typeRequetteTable . '.cat', $cats);

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }
*/
    private function buildRequetteGreffeIdsQuery($trId, string $etatGreffe, array $f)
    {
        $typeRequetteTable = (new TypeRequette())->getTable();
        $cats = !empty($f['cat_requette']) ? [$f['cat_requette']] : ['CAT-1', 'CAT-2'];

        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->join($typeRequetteTable, 'requettes.typerequette_id', '=', $typeRequetteTable . '.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR')
            ->where(function ($q) {
                $q->where('requettes.etat_tribunal', '!=', 'TR')->orWhereNull('requettes.etat_tribunal');
            })
            ->whereIn($typeRequetteTable . '.cat', $cats);
        // ← MODIFIÉ : remplace ->where('requettes.etat_greffe', $etatGreffe)
        $this->applyEtatGreffeTab($query, 'requettes', $etatGreffe);

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }
    /**
     * ============================================================================
     * À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
     * (même pattern que dossiersRequettesGreffeServerSide de la Tâche 3)
     * ============================================================================
     *
     * Différences avec la version "greffe" :
     * - Contrainte supplémentaire : user_parquet == utilisateur courant (colonne
     *   directe vérifiée sur dossiers ET requettes)
     * - dossiers.originedossier = 'D' strictement (pas 'D' ou 'R'), repris du
     *   filtre JS existant (item.originedossier === 'D')
     * - Le pivot d'onglet est etat_parquet (au lieu de etat_greffe), avec 2
     *   valeurs mutuellement exclusives :
     *     - 'EN_COURS' -> etat_parquet != 'OK'
     *     - 'OK'       -> etat_parquet == 'OK'
     */

    public function dossiersRequettesParquetServerSide(Request $request)
    {
        $f       = $request->input('filters', []);
        $trId    = $f['tribunal_id'] ?? null;
        $userId  = $f['user_parquet'] ?? null;
        $tabKey  = $f['etat_parquet_tab'] ?? 'EN_COURS'; // 'EN_COURS' | 'OK'

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierParquetIdsQuery($trId, $userId, $tabKey, $f);
        $requetteIdsQuery = $this->buildRequetteParquetIdsQuery($trId, $userId, $tabKey, $f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);
    }

    private function buildDossierParquetIdsQuery($trId, $userId, string $tabKey, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where('dossiers.categorie', 'CAT-1')
            ->where('dossiers.originedossier', 'D') // repris du filtre JS : origineDossier === 'D'
            ->where('dossiers.user_parquet', $userId)
            ->where(function ($q) {
                $q->whereNull('dossiers.has_antecedent')->orWhere('dossiers.has_antecedent', '!=', 'OUI');
            })
            ->where(function ($q) {
                $q->whereNull('dossiers.tr_tribunal')->orWhere('dossiers.tr_tribunal', '!=', 'OK');
            });

        if ($tabKey === 'OK') {
            $query->where('dossiers.etat_parquet', 'TR'); // ⚠️ corrigé : 'TR' est la vraie valeur "traité", pas 'OK'
        } else {
            $query->where(function ($q) {
                $q->whereNull('dossiers.etat_parquet')->orWhere('dossiers.etat_parquet', '!=', 'TR');
            });
        }

        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }

    private function buildRequetteParquetIdsQuery($trId, $userId, string $tabKey, array $f)
    {
        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR')
            ->where(function ($q) {
                $q->where('requettes.etat_tribunal', '!=', 'TR')->orWhereNull('requettes.etat_tribunal');
            })
            ->where('requettes.user_parquet', $userId);

        if ($tabKey === 'OK') {
            $query->where('requettes.etat_parquet', 'TR'); // ⚠️ corrigé : 'TR' est la vraie valeur "traité", pas 'OK'
        } else {
            $query->where(function ($q) {
                $q->whereNull('requettes.etat_parquet')->orWhere('requettes.etat_parquet', '!=', 'TR');
            });
        }

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }

    // ========================================================================
    // À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
    // (juste après dossiersRequettesParquetServerSide / buildRequetteParquetIdsQuery,
    // avant la fermeture de la classe)
    // ========================================================================
    //
    // Fusion pour le rôle TRIBUNAL :
    // - Dossiers : reprend exactement les conditions de dossierByTr()
    //   (user_tribunal_id = trId, categorie = CAT-1), + originedossier = 'D'
    //   comme demandé (au lieu de "!= DAPG-ENCOURS" qui laissait passer 'D' et 'R').
    //   PAS d'exclusion sur has_antecedent / tr_tribunal : ces dossiers restent
    //   affichés, seulement badgés dans la colonne "تفاصيل" (comme all-tr-dossiers).
    // - Requêtes : reprend exactement les conditions de requetteByTr()
    //   (tribunal_id = trId, etat = 'TR'), + typerequette.cat = 'CAT-1' comme
    //   demandé (le champ "cat" vit sur typerequette, pas sur typedossier —
    //   voir getTRRequettes() qui utilise déjà whereHas('typerequette', ...)).
    // ========================================================================

    public function dossiersRequettesTribunalServerSide(Request $request)
    {
        $f    = $request->input('filters', []);
        $trId = $f['tribunal_id'] ?? null;

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierTribunalCat1IdsQuery($trId, $f);
        $requetteIdsQuery = $this->buildRequetteTribunalCat1IdsQuery($trId, $f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
            'motifGreffe:id,libelle',   // ← AJOUT

        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
            'motifGreffe:id,libelle',   // ← AJOUT

        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);
    }

    /**
     * Export Excel : mêmes filtres que la grille, mais SANS pagination
     * (toutes les lignes qui matchent). On renvoie du JSON hydraté (pas de
     * Excel::download ici, car il n'existe pas encore de classe Export dédiée
     * à cette liste fusionnée) — c'est le front qui génère le .xlsx avec
     * ExcelJS, comme c'est déjà fait dans list-requette-parquet.component.ts.
     */
    public function exportDossiersRequettesTribunal(Request $request)
    {
        $f    = $request->input('filters', []);
        $trId = $f['tribunal_id'] ?? null;

        $dossierIds  = $this->buildDossierTribunalCat1IdsQuery($trId, $f)->pluck('dossiers.id')->all();
        $requetteIds = $this->buildRequetteTribunalCat1IdsQuery($trId, $f)->pluck('requettes.id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'affaires',
            'affaires.tribunal',
            'typedossier',
            'naturedossier',
            'motifGreffe:id,libelle',
            'userParquetObjet:id,name',
        ])->withCount('pjs')
            ->whereIn('id', $dossierIds)->orderBy('created_at', 'desc')->get()
            ->map(function ($d) {
                $arr = $d->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            });

        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.affaires.tribunal',
            'dossier.typedossier',
            'dossier.naturedossier',
            'typerequette',
            'userParquetObjet:id,name',
            'motifGreffe:id,libelle',
        ])->withCount('pjs')
            ->whereIn('id', $requetteIds)->orderBy('date', 'desc')->get()
            ->map(function ($r) {
                $arr = $r->toArray();
                $arr['rowType'] = 'requette';
                return $arr;
            });
        /*$dossiers = Dossier::with([
            'detenu',
            'affaires',
            'affaires.tribunal',
            'typedossier',
            'naturedossier',
        ])->withCount('pjs')
            ->whereIn('id', $dossierIds)->orderBy('created_at', 'desc')->get()
            ->map(function ($d) {
                $arr = $d->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            });

        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.affaires.tribunal',
            'dossier.typedossier',
            'dossier.naturedossier',
            'typerequette',
        ])->withCount('pjs')
            ->whereIn('id', $requetteIds)->orderBy('date', 'desc')->get()
            ->map(function ($r) {
                $arr = $r->toArray();
                $arr['rowType'] = 'requette';
                return $arr;
            });*/
        return response()->json([
            'rows' => $dossiers->concat($requettes)->values(),
        ]);
    }

    private function buildDossierTribunalCat1IdsQuery($trId, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where('dossiers.categorie', 'CAT-1')
            ->where('dossiers.originedossier', 'D');

        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }

    private function buildRequetteTribunalCat1IdsQuery($trId, array $f)
    {
        // ⚠️ CORRECTIF : le nom réel de la table (SQL Server) n'est pas
        // "typerequettes" (erreur "Invalid object name 'typerequettes'").
        // On résout le nom exact via le modèle Eloquent plutôt que de le
        // deviner — TypeRequette::all() fonctionne déjà ailleurs, donc
        // ->getTable() donne le nom correct à coup sûr.
        $typeRequetteTable = (new TypeRequette())->getTable();

        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->join($typeRequetteTable, 'requettes.typerequette_id', '=', $typeRequetteTable . '.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR')
            ->where($typeRequetteTable . '.cat', 'CAT-1');

        // ... reste des filtres inchangé (numero, numeromp, numero_dapg,
        // typedossier_id, naturedossier_id, cin, nom, dateDebut, dateFin)

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }

    // ========================================================================
    // À AJOUTER dans App\Http\Controllers\Api\V1\DossierController
    // (même pattern que dossiersRequettesTribunalServerSide, mais reprend les
    // conditions d'affichage de all-parquet-dossiers.component +
    // all-parquet-requettes.component — écran SANS onglets etat_parquet,
    // contrairement à dossiersRequettesParquetServerSide qui reste inchangé.)
    //
    // - Dossiers : reprend exactement all-parquet-dossiers.component.ts
    //   (user_tribunal_id = trId, categorie = CAT-1 [via dossierByTr],
    //   has_antecedent != OUI, originedossier = 'D', user_parquet = userId).
    //   PAS d'exclusion sur tr_tribunal (commentée dans le composant d'origine).
    // - Requêtes : reprend exactement all-parquet-requettes.component.ts
    //   (tribunal_id = trId, etat = 'TR' [via requetteByTr], user_parquet =
    //   userId), + typerequette.cat = 'CAT-1' comme demandé.
    //   PAS d'exclusion sur etat_tribunal.
    // ========================================================================

    public function dossiersRequettesAllParquetServerSide(Request $request)
    {
        $f      = $request->input('filters', []);
        $trId   = $f['tribunal_id'] ?? null;
        $userId = $f['user_parquet'] ?? null;

        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);
        $offset   = $startRow;

        $dossierIdsQuery  = $this->buildDossierAllParquetIdsQuery($trId, $userId, $f);
        $requetteIdsQuery = $this->buildRequetteAllParquetIdsQuery($trId, $userId, $f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $unionQuery = $dossierIdsQuery->unionAll($requetteIdsQuery);

        $page = DB::query()
            ->fromSub($unionQuery, 'combined')
            ->orderBy('sort_date', 'desc')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $dossierIds  = $page->where('row_type', 'dossier')->pluck('id')->all();
        $requetteIds = $page->where('row_type', 'requette')->pluck('id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'detenu.profession',
            'detenu.nationalite',
            'garants',
            'userParquetObjet:id,name',
            'garants.province',
            'garants.tribunal',
            'comportement',
            'affaires',
            'requettes',
            'affaires.tribunal',
            'affaires.peine',
            'affaires.peine.prisons',
            'categoriedossier',
            'naturedossier',
            'typemotifdossier',
            'typedossier',
            'pjs',
            'pjs.requette',
            'pjs.affaire',
            'avis',
            'prison',
            'objetdemande',
            'sourcedemande',
        ])->whereIn('id', $dossierIds)->get()->keyBy('id');

        $requettes = Requette::with([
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
        ])->whereIn('id', $requetteIds)->get()->keyBy('id');

        $rows = $page->map(function ($row) use ($dossiers, $requettes) {
            if ($row->row_type === 'dossier') {
                $model = $dossiers->get($row->id);
                if (!$model) return null;
                $arr = $model->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            }

            $model = $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = 'requette';
            return $arr;
        })->filter()->values();

        return response()->json([
            'rows'    => $rows,
            'lastRow' => $total,
        ]);
    }

    /**
     * Export Excel : mêmes filtres que la grille, sans pagination.
     * Comme pour le tribunal, on renvoie du JSON hydraté et c'est le front
     * qui génère le .xlsx avec ExcelJS (pattern déjà utilisé dans
     * all-parquet-requettes.component.ts).
     */
    public function exportDossiersRequettesAllParquet(Request $request)
    {
        $f      = $request->input('filters', []);
        $trId   = $f['tribunal_id'] ?? null;
        $userId = $f['user_parquet'] ?? null;

        $dossierIds  = $this->buildDossierAllParquetIdsQuery($trId, $userId, $f)->pluck('dossiers.id')->all();
        $requetteIds = $this->buildRequetteAllParquetIdsQuery($trId, $userId, $f)->pluck('requettes.id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'affaires',
            'affaires.tribunal',
            'typedossier',
            'naturedossier',
        ])->whereIn('id', $dossierIds)->orderBy('created_at', 'desc')->get()
            ->map(function ($d) {
                $arr = $d->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            });

        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.affaires.tribunal',
            'dossier.typedossier',
            'dossier.naturedossier',
            'typerequette',
        ])->whereIn('id', $requetteIds)->orderBy('date', 'desc')->get()
            ->map(function ($r) {
                $arr = $r->toArray();
                $arr['rowType'] = 'requette';
                return $arr;
            });

        return response()->json([
            'rows' => $dossiers->concat($requettes)->values(),
        ]);
    }

    private function buildDossierAllParquetIdsQuery($trId, $userId, array $f)
    {
        $query = DB::table('dossiers')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $trId)
            ->where('dossiers.categorie', 'CAT-1')
            ->where('dossiers.originedossier', 'D')
            ->where('dossiers.user_parquet', $userId)
            ->where(function ($q) {
                $q->whereNull('dossiers.has_antecedent')->orWhere('dossiers.has_antecedent', '!=', 'OUI');
            });
        // ⚠️ PAS d'exclusion sur tr_tribunal : all-parquet-dossiers.component
        // l'a explicitement commentée (// trTribunal !== 'OK').

        if (!empty($f['numero'])) {
            $query->where('dossiers.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('dossiers.created_at', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('dossiers.created_at', '<=', $f['dateFin']);
        }

        return $query;
    }

    private function buildRequetteAllParquetIdsQuery($trId, $userId, array $f)
    {
        $typeRequetteTable = (new TypeRequette())->getTable();

        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->join($typeRequetteTable, 'requettes.typerequette_id', '=', $typeRequetteTable . '.id')
            ->leftJoin('detenus', 'dossiers.detenu_id', '=', 'detenus.id')
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                'requettes.date as sort_date',
            ])
            ->where('requettes.tribunal_id', $trId)
            ->where('requettes.etat', 'TR')
            ->where('requettes.user_parquet', $userId)
            ->where($typeRequetteTable . '.cat', 'CAT-1');
        // ⚠️ PAS d'exclusion sur etat_tribunal : all-parquet-requettes.component
        // utilise getRequettesByTr() -> requetteByTr() qui ne filtre que etat='TR'.

        if (!empty($f['numero'])) {
            $query->where('requettes.numero', 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['typedossier_id'])) {
            $query->where('dossiers.typedossier_id', $f['typedossier_id']);
        }
        if (!empty($f['naturedossier_id'])) {
            $query->where('dossiers.naturedossiers_id', $f['naturedossier_id']); // ⚠️ avec le "s"
        }
        if (!empty($f['cin'])) {
            $query->where('detenus.cin', 'like', '%' . $f['cin'] . '%');
        }
        if (!empty($f['nom'])) {
            $query->where(function ($q) use ($f) {
                $q->where('detenus.nom', 'like', '%' . $f['nom'] . '%')
                    ->orWhere('detenus.prenom', 'like', '%' . $f['nom'] . '%');
            });
        }
        if (!empty($f['dateDebut'])) {
            $query->whereDate('requettes.date', '>=', $f['dateDebut']);
        }
        if (!empty($f['dateFin'])) {
            $query->whereDate('requettes.date', '<=', $f['dateFin']);
        }

        return $query;
    }

    /* public function updateNumeroDapgSortie(Request $request, $id)
    {
        $dossier = Dossier::findOrFail($id);

        $validated = $request->validate([
            'numero_dapg' => [
                'nullable',
                'string',
                Rule::unique('dossiers', 'numero_dapg')->ignore($dossier->id),
            ],
            'date_sortie' => ['nullable', 'date'],
        ], [
            'numero_dapg.unique' => 'رقم الملف بالوزارة موجود مسبقاً',
        ]);

        $dossier->update([
            'numero_dapg' => $validated['numero_dapg'],
            'date_sortie' => $validated['date_sortie'],
        ]);

        return response()->json([
            'message' => 'تم التحديث بنجاح',
            'data' => $dossier->fresh(),
        ]);
    }
*/

    public function updateNumeroDapgSortie(Request $request, $id)
    {
        $dossier = Dossier::findOrFail($id);

        $validated = $request->validate([
            'numero_dapg' => [
                'nullable',
                'string',
                Rule::unique('dossiers', 'numero_dapg')
                    ->ignore($dossier->id)
                    ->where(fn($q) => $q->where('typedossier_id', $dossier->typedossier_id)),
            ],
            'date_sortie' => ['nullable', 'date'],
        ], [
            'numero_dapg.unique' => 'رقم الملف بالوزارة موجود مسبقاً لنفس نوع الملف',
        ]);

        $dossier->update([
            'numero_dapg' => array_key_exists('numero_dapg', $validated) ? $validated['numero_dapg'] : $dossier->numero_dapg,
            'date_sortie' => array_key_exists('date_sortie', $validated) ? $validated['date_sortie'] : $dossier->date_sortie,
        ]);

        return response()->json([
            'message' => 'تم التحديث بنجاح',
            'data' => $dossier->fresh(),
        ]);
    }

    public function recevoirDossierDapg(Request $request, $id, OperationService $operationService)
    {
        $dossier = Dossier::findOrFail($id);

        if ($dossier->tr_dapg === 'OK') {
            return response()->json(['message' => 'تم تسلم هذا الملف مسبقاً', 'data' => $dossier], 200);
        }

        $numeroRequis = $dossier->originedossier === 'D' && empty($dossier->numero_dapg);

        $validated = $request->validate([
            'numero_dapg' => [$numeroRequis ? 'required' : 'nullable', 'string'],
        ], [
            'numero_dapg.required' => 'يجب إدخال رقم الملف بالوزارة',
        ]);

        return DB::transaction(function () use ($dossier, $validated, $operationService) {
            $now = now()->format('Y-m-d H:i:s.v');
            $requette = null; // ← AJOUT

            if (!empty($validated['numero_dapg'])) {
                $dossier->numero_dapg = $validated['numero_dapg'];
            }
            $dossier->tr_dapg = 'OK';
            $dossier->date_tr_dapg = $now;
            $dossier->user_id = Auth::id() ?? $dossier->user_id;
            $dossier->save();

            if ($dossier->originedossier === 'R') {
                $requette = $dossier->requettes()
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->first();

                if ($requette) {
                    $requette->tr_dapg = 'OK';
                    $requette->date_tr_dapg = $now;
                    $requette->save();
                } else {
                    Log::warning("recevoirDossierDapg: dossier {$dossier->id} sans requête CAT-1");
                }
            }

            // ← AJOUT : historique de l'opération
            /*$operationService->logOperation(
                $dossier->id,
                'DAPG-RECEVOIR-DOSSIER',
                $requette->id ?? null,
                (int) Auth::id()
            );*/
            // ← AJOUT : historique de l'opération
            $operationService->logOperation(
                $dossier->id,
                'DAPG-RECEVOIR-DOSSIER',
                $requette->id ?? null,
                (int) Auth::id(),
                !empty($validated['numero_dapg']) ? $validated['numero_dapg'] : null
            );
            return response()->json([
                'message' => 'تم تسلم الملف بنجاح',
                'data' => $dossier->fresh(),
            ]);
        });
    }


    /** Accueil DAPG-GRACES / DAPG-LC : réceptions faites par l'utilisateur connecté */
    public function mesReceptions()
    {
        $typeTable = (new TypeRequette())->getTable();

        $base = fn() => DB::table('historiques_operations as h')
            ->join('operations as o', 'o.id', '=', 'h.operation_id')
            ->leftJoin('requettes as r', 'r.id', '=', 'h.requette_id')
            ->leftJoin("$typeTable as t", 't.id', '=', 'r.typerequette_id')
            ->where('o.code', 'DAPG-RECEVOIR-DOSSIER')
            ->where('h.user_id', (int) Auth::id());

        return response()->json([
            // D (sans requête) ou R (requête CAT-1)
            'dossiers_recus' => $base()
                ->join('dossiers as d', 'd.id', '=', 'h.dossier_id')
                ->where('d.tr_dapg', 'OK')
                ->where(fn($q) => $q->whereNull('t.cat')->orWhere('t.cat', '!=', 'CAT-2'))
                ->distinct()
                ->count('h.dossier_id'),

            'reponses_cat2' => $base()
                ->where('t.cat', 'CAT-2')
                ->where('r.tr_dapg', 'OK')
                ->distinct()
                ->count('h.requette_id'),
        ]);
    }
   /* public function recevoirDossierDapg(Request $request, $id)
    {
        $dossier = Dossier::findOrFail($id);

        if ($dossier->tr_dapg === 'OK') {
            return response()->json(['message' => 'تم تسلم هذا الملف مسبقاً', 'data' => $dossier], 200);
        }

        $numeroRequis = $dossier->originedossier === 'D' && empty($dossier->numero_dapg);

        $validated = $request->validate([
            'numero_dapg' => [$numeroRequis ? 'required' : 'nullable', 'string'],
        ], [
            'numero_dapg.required' => 'يجب إدخال رقم الملف بالوزارة',
        ]);

        return DB::transaction(function () use ($dossier, $validated) {
            $now = now()->format('Y-m-d H:i:s.v');

            if (!empty($validated['numero_dapg'])) {
                $dossier->numero_dapg = $validated['numero_dapg'];
            }
            $dossier->tr_dapg = 'OK';
            $dossier->date_tr_dapg = $now;
            $dossier->user_id = Auth::id() ?? $dossier->user_id;
            $dossier->save();

            if ($dossier->originedossier === 'R') {
                $requette = $dossier->requettes()
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->first();

                if ($requette) {
                    $requette->tr_dapg = 'OK';
                    $requette->date_tr_dapg = $now;
                    $requette->save();
                } else {
                    Log::warning("recevoirDossierDapg: dossier {$dossier->id} sans requête CAT-1");
                }
            }

            return response()->json([
                'message' => 'تم تسلم الملف بنجاح',
                'data' => $dossier->fresh(),
            ]);
        });
    }*/
    /**
     * Export Excel : mêmes filtres que la grille (onglet compris via
     * etat_greffe), mais SANS pagination — toutes les lignes qui matchent.
     * Même pattern que exportDossiersRequettesTribunal : pas de classe
     * Export dédiée pour cette liste fusionnée, on renvoie du JSON hydraté
     * et c'est le front qui génère le .xlsx avec ExcelJS.
     */
    /* public function exportDossiersRequettesGreffe(Request $request)
    {
        $f          = $request->input('filters', []);
        $trId       = $f['tribunal_id'] ?? null;
        $etatGreffe = $f['etat_greffe'] ?? 'NT';

        $dossierIds  = $this->buildDossierGreffeIdsQuery($trId, $etatGreffe, $f)->pluck('dossiers.id')->all();
        $requetteIds = $this->buildRequetteGreffeIdsQuery($trId, $etatGreffe, $f)->pluck('requettes.id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'affaires',
            'typedossier',
            'naturedossier',
        ])->whereIn('id', $dossierIds)->orderBy('created_at', 'desc')->get()
            ->map(function ($d) {
                $arr = $d->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            });

        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'typerequette',
        ])->whereIn('id', $requetteIds)->orderBy('date', 'desc')->get()
            ->map(function ($r) {
                $arr = $r->toArray();
                $arr['rowType'] = 'requette';
                return $arr;
            });

        return response()->json([
            'rows' => $dossiers->concat($requettes)->values(),
        ]);
    }*/
    public function exportDossiersRequettesGreffe(Request $request)
    {
        $f          = $request->input('filters', []);
        $trId       = $f['tribunal_id'] ?? null;
        $etatGreffe = $f['etat_greffe'] ?? 'NT'; // 'NT' | 'IMPOSSIBLE' | 'TR'

        $dossierIds  = $this->buildDossierGreffeIdsQuery($trId, $etatGreffe, $f)->pluck('dossiers.id')->all();
        $requetteIds = $this->buildRequetteGreffeIdsQuery($trId, $etatGreffe, $f)->pluck('requettes.id')->all();

        $dossiers = Dossier::with([
            'detenu',
            'affaires',
            'typedossier',
            'naturedossier',
            'motifGreffe:id,libelle', // ← AJOUT
        ])->whereIn('id', $dossierIds)->orderBy('created_at', 'desc')->get()
            ->map(function ($d) {
                $arr = $d->toArray();
                $arr['rowType'] = 'dossier';
                return $arr;
            });

        $requettes = Requette::with([
            'dossier',
            'dossier.detenu',
            'dossier.affaires',
            'dossier.typedossier',
            'dossier.naturedossier',
            'typerequette',
            'motifGreffe:id,libelle', // ← AJOUT
        ])->whereIn('id', $requetteIds)->orderBy('date', 'desc')->get()
            ->map(function ($r) {
                $arr = $r->toArray();
                $arr['rowType'] = 'requette';
                return $arr;
            });

        return response()->json([
            'rows' => $dossiers->concat($requettes)->values(),
        ]);
    }

    public function getAllTypeDossier()
    {
        return response()->json(['data' => TypeDossier::all()]);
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

    public function retournerDossierTribunal(Request $request, $id, OperationService $operationService)
    {
        $validated = $request->validate([
            'observation_retour_dapg_tr' => 'required|string',
        ], [
            'observation_retour_dapg_tr.required' => 'المرجو إدخال سبب الإرجاع',
        ]);

        $dossier = Dossier::findOrFail($id);

        if ($dossier->tr_dapg === 'OK') {
            return response()->json(['message' => 'لا يمكن إرجاع ملف تم تسلمه مسبقاً'], 422);
        }

        return DB::transaction(function () use ($dossier, $validated, $operationService) {
            $obs = $validated['observation_retour_dapg_tr'];
            $isR = $dossier->originedossier === 'R';
            $requette = null; // ← AJOUT

            // --- DOSSIER : retour à l'état initial ---
            $dossier->observation_retour_dapg_tr = $obs;
            $dossier->nbr_redirections_dapg_tr = ($dossier->nbr_redirections_dapg_tr ?? 0) + 1;
            $dossier->etat_retour_dapg_tr = 'KO';
            $dossier->date_retour_dapg_tr = now()->format('Y-m-d H:i:s.v');
            $dossier->etat = 'NT';
            $dossier->tr_tribunal = $isR ? 'NT' : null; // R : comme confirmRequette() / D : comme store()
            $dossier->date_tr_tribunal = null;
            $dossier->date_etat_ok = null;

            if (!$isR) {
                // D : état initial de store()
                $dossier->etat_greffe = 'KO';
                $dossier->etat_parquet = 'KO';
                $dossier->user_parquet = null;
            }
            $dossier->save();

            // --- REQUÊTE CAT-1 (uniquement pour R) ---
            if ($isR) {
                $requette = $dossier->requettes()
                    ->whereHas('typerequette', fn($q) => $q->where('cat', 'CAT-1'))
                    ->latest('id')
                    ->first();

                if ($requette) {
                    $requette->observation_retour_dapg_tr = $obs;
                    $requette->nbr_redirections_dapg_tr = ($requette->nbr_redirections_dapg_tr ?? 0) + 1;
                    $requette->etat_retour_dapg_tr = 'KO';
                    $requette->date_retour_dapg_tr = now()->format('Y-m-d H:i:s.v');
                    // État initial de confirmRequette()
                    $requette->etat = 'TR';
                    $requette->etat_tribunal = 'NT';
                    $requette->date_etat_tribunal = null;
                    $requette->etat_greffe = 'KO';
                    $requette->etat_parquet = 'KO';
                    $requette->user_parquet = null;
                    $requette->save();

                    $id_statut = StatutRequette::where('code', 'KO')->value('id');
                    if ($id_statut) {
                        $requette->statutrequettes()->attach($id_statut);
                    }
                } else {
                    Log::warning("retournerDossierTribunal: dossier {$dossier->id} sans requête CAT-1");
                }
            }
            // ← AJOUT : historique
            $operationService->logOperation(
                $dossier->id,
                'DAPG-TR-REMETTRE-DAPG-TO-TR',
                $requette->id ?? null,
                (int) Auth::id(),
                $obs
            );
            return response()->json([
                'message' => 'تم إرجاع الملف للمحكمة بنجاح',
                'data' => $dossier->fresh(),
            ]);
        });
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


    // ========================================================================
    // سجل التداول (registre-teddaoul.component) : server-side + export
    // Ligne D = infos du dossier (dossier CAT-1 sans requête CAT-1 valide)
    // Ligne R = infos de la requête (dernière CAT-1 valide du dossier, ou CAT-2)
    // "valide" = etat_greffe NOT NULL ET (etat_greffe != KO OU etat_parquet != KO)
    // ========================================================================
    public function registreTribunalServerSide(Request $request)
    {
        $f        = $request->input('filters', []);
        $startRow = (int) $request->input('startRow', 0);
        $endRow   = (int) $request->input('endRow', 20);
        $limit    = max(1, $endRow - $startRow);

        $dossierIdsQuery  = $this->buildRegistreDossierIdsQuery($f);
        $requetteIdsQuery = $this->buildRegistreRequetteIdsQuery($f);

        $total = (clone $dossierIdsQuery)->count() + (clone $requetteIdsQuery)->count();

        $page = DB::query()
            ->fromSub($dossierIdsQuery->unionAll($requetteIdsQuery), 'combined')
            ->orderBy('sort_date', 'desc')
            ->orderBy('row_type')
            ->orderBy('id', 'desc')
            ->offset($startRow)
            ->limit($limit)
            ->get();

        return response()->json([
            'rows'    => $this->hydrateRegistreRows($page),
            'lastRow' => $total,
        ]);
    }

    public function exportRegistreTribunal(Request $request)
    {
        $f = $request->input('filters', []);

        $ids = DB::query()
            ->fromSub(
                $this->buildRegistreDossierIdsQuery($f)->unionAll($this->buildRegistreRequetteIdsQuery($f)),
                'combined'
            )
            ->orderBy('sort_date', 'desc')
            ->orderBy('row_type')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['rows' => $this->hydrateRegistreRows($ids)]);
    }

    private function buildRegistreDossierIdsQuery(array $f)
    {
        $typeTable = (new TypeRequette())->getTable();

        $query = DB::table('dossiers')
            ->select([
                'dossiers.id as id',
                DB::raw("'dossier' as row_type"),
                'dossiers.created_at as sort_date',
            ])
            ->where('dossiers.user_tribunal_id', $f['tribunal_id'] ?? null)
            ->where('dossiers.categorie', 'CAT-1')
            // Aucune requête CAT-1 valide -> sinon la ligne est une ligne R
            ->whereNotExists(function ($sub) use ($typeTable) {
                $sub->select(DB::raw(1))
                    ->from('requettes as rq')
                    ->join("$typeTable as tq", 'tq.id', '=', 'rq.typerequette_id')
                    ->whereColumn('rq.dossier_id', 'dossiers.id')
                    ->where('tq.cat', 'CAT-1');
                $this->whereRegistreEtatValide($sub, 'rq');
            });

        $this->whereRegistreEtatValide($query, 'dossiers');
        $this->applyRegistreFilters($query, 'dossiers', $f);

        return $query;
    }

    private function buildRegistreRequetteIdsQuery(array $f)
    {
        $typeTable = (new TypeRequette())->getTable();
        $trId      = $f['tribunal_id'] ?? null;

        $query = DB::table('requettes')
            ->join('dossiers', 'requettes.dossier_id', '=', 'dossiers.id')
            ->join($typeTable, 'requettes.typerequette_id', '=', "$typeTable.id")
            ->select([
                'requettes.id as id',
                DB::raw("'requette' as row_type"),
                DB::raw('COALESCE(requettes.date, requettes.created_at) as sort_date'),
            ])
            ->where(function ($q) use ($trId, $typeTable) {
                // CAT-1 : dernière requête valide du dossier (pas de requête CAT-1 valide plus récente)
                $q->where(function ($c1) use ($trId, $typeTable) {
                    $c1->where("$typeTable.cat", 'CAT-1')
                        ->where('dossiers.user_tribunal_id', $trId)
                        ->where('dossiers.categorie', 'CAT-1')
                        ->whereNotExists(function ($sub) use ($typeTable) {
                            $sub->select(DB::raw(1))
                                ->from('requettes as rq')
                                ->join("$typeTable as tq", 'tq.id', '=', 'rq.typerequette_id')
                                ->whereColumn('rq.dossier_id', 'requettes.dossier_id')
                                ->whereColumn('rq.id', '>', 'requettes.id')
                                ->where('tq.cat', 'CAT-1');
                            $this->whereRegistreEtatValide($sub, 'rq');
                        });
                })
                    // CAT-2 : toutes les requêtes du tribunal
                    ->orWhere(function ($c2) use ($trId, $typeTable) {
                        $c2->where("$typeTable.cat", 'CAT-2')
                            ->where('requettes.tribunal_id', $trId);
                    });
            });

        $this->whereRegistreEtatValide($query, 'requettes');
        $this->applyRegistreFilters($query, 'requettes', $f);

        return $query;
    }

    private function whereRegistreEtatValide($query, string $t): void
    {
        $query->whereNotNull("$t.etat_greffe")
            ->where(function ($q) use ($t) {
                $q->where("$t.etat_greffe", '!=', 'KO')
                    ->orWhere("$t.etat_parquet", '!=', 'KO');
            });
    }

    /** Même calcul que le front : jours entiers (24h) entre envoi et traitement (TR) ou maintenant */
    private function registreDelaiSql(string $t, string $cote): string
    {
        return "DATEDIFF(SECOND, $t.date_envoi_$cote, CASE WHEN $t.etat_$cote = 'TR' AND $t.date_etat_$cote IS NOT NULL "
            . "THEN $t.date_etat_$cote ELSE GETDATE() END) / 86400";
    }

    /** $t = table qui porte numero + dates/états greffe/parquet ('dossiers' pour D, 'requettes' pour R) */
    private function applyRegistreFilters($query, string $t, array $f): void
    {
        if (!empty($f['numero'])) {
            $query->where("$t.numero", 'like', '%' . $f['numero'] . '%');
        }
        if (!empty($f['numero_dapg'])) {
            $query->where('dossiers.numero_dapg', 'like', '%' . $f['numero_dapg'] . '%');
        }
        if (!empty($f['numeromp'])) {
            $query->where('dossiers.numeromp', 'like', '%' . $f['numeromp'] . '%');
        }
        if (!empty($f['typerequette_id'])) {
            // Une ligne D n'a pas de نوع الاجراء
            $t === 'requettes'
                ? $query->where('requettes.typerequette_id', $f['typerequette_id'])
                : $query->whereRaw('1 = 0');
        }

        foreach (['greffe', 'parquet'] as $cote) {
            if (!empty($f["etat_$cote"])) {
                $query->where("$t.etat_$cote", $f["etat_$cote"]);
            }
            foreach (['envoi', 'etat'] as $type) {
                $col = "$t.date_{$type}_$cote";
                if (!empty($f["date_{$type}_{$cote}_debut"])) {
                    $query->whereDate($col, '>=', $f["date_{$type}_{$cote}_debut"]);
                }
                if (!empty($f["date_{$type}_{$cote}_fin"])) {
                    $query->whereDate($col, '<=', $f["date_{$type}_{$cote}_fin"]);
                }
            }
            if (is_numeric($f["delai_{$cote}_min"] ?? null)) {
                $query->whereNotNull("$t.date_envoi_$cote")
                    ->whereRaw($this->registreDelaiSql($t, $cote) . ' >= ?', [(int) $f["delai_{$cote}_min"]]);
            }
        }

        // الوضعية (toujours celle du dossier)
        if (!empty($f['etat'])) {
            if ($f['etat'] === 'NT') {
                $query->where('dossiers.etat', 'NT');
            } elseif ($f['etat'] === 'OK_not_ready') {
                $query->where('dossiers.etat', 'OK')->where(function ($q) {
                    $q->whereNull('dossiers.tr_tribunal')->orWhere('dossiers.tr_tribunal', '!=', 'OK');
                });
            } elseif ($f['etat'] === 'OK_ready') {
                $query->where('dossiers.etat', 'OK')->where('dossiers.tr_tribunal', 'OK');
            }
        }
    }

    private function hydrateRegistreRows($ids)
    {
        // whereIn découpé par 1000 : SQL Server limite à 2100 paramètres (export complet)
        $load = function ($query, array $wanted) {
            return collect($wanted)->chunk(1000)
                ->flatMap(fn($chunk) => (clone $query)->whereIn('id', $chunk->all())->get())
                ->keyBy('id');
        };

        $dossiers = $load(
            Dossier::with(['affaires', 'affaires.tribunal']),
            $ids->where('row_type', 'dossier')->pluck('id')->all()
        );
        $requettes = $load(
            Requette::with(['typerequette', 'dossier', 'dossier.affaires', 'dossier.affaires.tribunal']),
            $ids->where('row_type', 'requette')->pluck('id')->all()
        );

        return $ids->map(function ($row) use ($dossiers, $requettes) {
            $model = $row->row_type === 'dossier' ? $dossiers->get($row->id) : $requettes->get($row->id);
            if (!$model) return null;
            $arr = $model->toArray();
            $arr['rowType'] = $row->row_type;
            return $arr;
        })->filter()->values();
    }

    /** تعذر إنجاز المطلوب في الآن (D) : table dossiers uniquement, sans changer l'état */
    public function observationGreffe(Request $request, $id, OperationService $operationService)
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

        $dossier = Dossier::findOrFail($id);
        if ($dossier->etat_greffe === 'TR') {
            return response()->json(['message' => 'تم إنجاز هذا الملف مسبقاً'], 422);
        }

        $dossier->motif_greffe_id = $motif->id;
        $dossier->observation_greffe = $validated['observation_greffe'] ?? null;
        $dossier->date_observation_greffe = now()->format('Y-m-d H:i:s.v');
        $dossier->save();
        // ← AJOUT : historique
        $operationService->logOperation(
            $dossier->id,
            'TR-DIFFICULTE-GREFFE',
            null,
            (int) Auth::id(),
            $motif->libelle . ($dossier->observation_greffe ? ' - ' . $dossier->observation_greffe : '')
        );
        return response()->json([
            'message' => 'تم تسجيل السبب بنجاح',
            'data' => $dossier->only(['id', 'motif_greffe_id', 'observation_greffe', 'date_observation_greffe']),
        ]);
    }

    /** الارجاع لشعبة العفو والافراج المقيد بشروط (D) */
    public function redirectionGreffeToSglb(Request $request, $id, OperationService $operationService)
    {
        $validated = $request->validate([
            'observation' => 'required|string',
        ], [
            'observation.required' => 'المرجو إدخال سبب الارجاع',
        ]);

        $dossier = Dossier::findOrFail($id);
        if ($dossier->etat_greffe === 'TR') {
            return response()->json(['message' => 'تم إنجاز هذا الملف مسبقاً'], 422);
        }

        $dossier->nbr_redirecton_greffe_sglb_tr = ($dossier->nbr_redirecton_greffe_sglb_tr ?? 1) + 1;
        $dossier->date_envoi_greffe = null;
        $dossier->etat_greffe = 'KO';
        $dossier->redirecton_greffe_sglb_tr = true;
        $dossier->date_redirecton_greffe_sglb_tr = now()->format('Y-m-d H:i:s.v');
        $dossier->observation_redirecton_greffe_sglb_tr = $validated['observation'];
        $dossier->save();

        // ← AJOUT : historique
        $operationService->logOperation(
            $dossier->id,
            'TR-REFORWARD-GREFFE-TO-SG',
            null,
            (int) Auth::id(),
            $validated['observation']
        );

        return response()->json([
            'message' => 'تم الارجاع بنجاح',
            'data' => $dossier->only(['id', 'etat_greffe', 'redirecton_greffe_sglb_tr', 'date_redirecton_greffe_sglb_tr', 'nbr_redirecton_greffe_sglb_tr', 'observation_redirecton_greffe_sglb_tr']),
        ]);
    }

    /** Historique des opérations (TR seulement, ou TR + DAPG si mode=ALL) */
    public function historiqueTr(Request $request)
    {
        $request->validate([
            'dossier_id'  => 'required|integer',
            'requette_id' => 'nullable|integer',
            'mode'        => 'nullable|in:TR,ALL',
        ]);

        $mode = $request->mode ?? 'TR';

        // Accès : TR → role 1 / groupe 2 ; ALL → role 3 / groupe 1 ou 2
        $user = Auth::user();
        $autorise = $user && (
            ($mode === 'TR'  && $user->role_id == 1 && $user->groupe_id == 2) ||
            ($mode === 'ALL' && $user->role_id == 3 && in_array((int) $user->groupe_id, [1, 2], true))
        );
        if (!$autorise) {
            return response()->json(['message' => 'غير مسموح لك بالقيام بهذا الإجراء'], 403);
        }

        $requetteId = $request->requette_id;

        $operations = DB::table('historiques_operations as h')
            ->join('operations as o', 'o.id', '=', 'h.operation_id')
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->where('h.dossier_id', $request->dossier_id)
            ->when($mode === 'TR', fn($q) => $q->where('o.niveau', 'TR'))
            ->when($mode === 'ALL', function ($q) {
                $q->where(function ($w) {
                    $w->where('o.niveau', 'like', '%TR%')->orWhere('o.niveau', 'like', '%DAPG%');
                });
            })
            ->when($requetteId, function ($q) use ($requetteId) {
                $q->where(function ($w) use ($requetteId) {
                    $w->where('h.requette_id', $requetteId)->orWhereNull('h.requette_id');
                });
            })
            ->orderByDesc('h.date_action')
            ->orderByDesc('h.id')
            ->get([
                'h.id',
                'h.date_action',
                'o.code',
                'o.niveau',
                'o.libelle',
                'u.name as user_name',
                'h.observation_operation',
            ]);

        return response()->json(['data' => $operations]);
    }
}
