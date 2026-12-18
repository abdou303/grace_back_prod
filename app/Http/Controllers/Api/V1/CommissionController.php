<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DossierResource;
use App\Models\CommissionMembre;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\CommissionDossier;
use App\Models\CommissionReunion;
use App\Models\Dossier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;

class CommissionController extends Controller
{
    /** Admin commission = DAPG (role 3, groupe 1 ou 2) */
    private function autoriserAdmin(): void
    {
        $user = Auth::user();
        if (!$user || $user->role_id != 3 || !in_array((int) $user->groupe_id, [1, 2], true)) {
            abort(response()->json(['message' => 'غير مسموح لك بالقيام بهذا الإجراء'], 403));
        }
    }

    private function roleCommissionId(): ?int
    {
        return Role::where('libelle', 'COMMISSION')->value('id');
    }

    /** Liste des membres d'une commission */
    public function membres(Request $request)
    {
        $this->autoriserAdmin();
        $request->validate(['typedossier_id' => 'required|in:1,2']);

        $membres = CommissionMembre::with('user:id,name')
            ->where('typedossier_id', $request->typedossier_id)
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $membres]);
    }

    /** Utilisateurs COMMISSION (groupe 3) pas encore membres de cette commission */
    public function candidats(Request $request)
    {
        $this->autoriserAdmin();
        $request->validate(['typedossier_id' => 'required|in:1,2']);

        $dejaMembres = CommissionMembre::where('typedossier_id', $request->typedossier_id)->pluck('user_id');

        $users = User::where('role_id', $this->roleCommissionId())
            ->where('groupe_id', 3)
            ->whereNotIn('id', $dejaMembres)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['data' => $users]);
    }

    /** Ajouter un membre à une commission */
    public function ajouterMembre(Request $request)
    {
        $this->autoriserAdmin();
        $validated = $request->validate([
            'user_id'        => 'required|integer|exists:users,id',
            'typedossier_id' => 'required|in:1,2',
        ]);

        $user = User::find($validated['user_id']);
        if ($user->role_id != $this->roleCommissionId() || $user->groupe_id != 3) {
            return response()->json(['message' => 'هذا المستخدم ليس عضوا في اللجنة'], 422);
        }

        $membre = CommissionMembre::firstOrCreate(
            ['user_id' => $user->id, 'typedossier_id' => $validated['typedossier_id']],
            ['actif' => true]
        );

        return response()->json([
            'message' => 'تمت إضافة العضو بنجاح',
            'data'    => $membre->load('user:id,name'),
        ], 201);
    }

    /** Activer / désactiver un membre (par commission) */
    public function toggleActif(CommissionMembre $membre)
    {
        $this->autoriserAdmin();

        $membre->actif = !$membre->actif;
        $membre->save();

        return response()->json([
            'message' => $membre->actif ? 'تم تفعيل العضو' : 'تم إلغاء تفعيل العضو',
            'data'    => $membre->load('user:id,name'),
        ]);
    }


    /** Import Excel (numero_dapg, typedossier) → crée une réunion */
    public function importer(Request $request)
    {
        $this->autoriserAdmin();
        $validated = $request->validate([
            'fichier'        => 'required|file|mimes:xlsx,xls,csv|max:10240',
            'typedossier_id' => 'required|in:1,2',
            'date_reunion'   => 'required|date',
        ], [
            'fichier.required'      => 'المرجو اختيار ملف Excel',
            'fichier.mimes'         => 'صيغة الملف غير مقبولة (xlsx, xls, csv)',
            'date_reunion.required' => 'المرجو تحديد تاريخ الاجتماع',
        ]);

        $type = (int) $validated['typedossier_id'];

        $lock = Cache::lock('commission_import_lock', 120);
        if (!$lock->get()) {
            return response()->json(['message' => 'عملية استيراد أخرى قيد التنفيذ'], 409);
        }

        try {
            $rows = Excel::toCollection(new class implements WithHeadingRow {}, $request->file('fichier'))
                ->first() ?? collect();

            if ($rows->isEmpty()) {
                return response()->json(['message' => 'الملف فارغ'], 422);
            }
            if (!$rows->first()->has('numero_dapg') || !$rows->first()->has('typedossier')) {
                return response()->json(['message' => 'يجب أن يحتوي الملف على العمودين numero_dapg و typedossier'], 422);
            }

            $rejets = [];
            $nb = ['ignores' => 0, 'introuvables' => 0, 'refuses' => 0];
            $liste = [];   // [numero, ligne]
            $vus = [];

            // 1. Lecture du fichier
            foreach ($rows as $i => $row) {
                $ligne  = $i + 2; // +1 en-tête, +1 index 0
                $numero = $this->normaliserNumero($row['numero_dapg'] ?? null);
                if ($numero === '') {
                    continue;
                }
                if ((int) ($row['typedossier'] ?? 0) !== $type) {
                    $nb['ignores']++;
                    $rejets[] = ['ligne' => $ligne, 'numero_dapg' => $numero, 'raison' => 'نوع الملف لا يطابق نوع اللجنة'];
                    continue;
                }
                if (isset($vus['n_' . $numero])) {
                    $nb['refuses']++;
                    $rejets[] = ['ligne' => $ligne, 'numero_dapg' => $numero, 'raison' => 'رقم مكرر داخل ملف Excel'];
                    continue;
                }
                $vus['n_' . $numero] = true;
                $liste[] = [$numero, $ligne];
            }

            // 2. Recherche en base (par 1000 : limite SQL Server de 2100 paramètres)
            $dossiers = collect($liste)->pluck(0)->chunk(1000)
                ->flatMap(fn($chunk) => Dossier::where('typedossier_id', $type)
                    ->whereIn('numero_dapg', $chunk->values()->all())
                    ->get(['id', 'numero_dapg', 'etat', 'tr_tribunal', 'tr_dapg', 'categorie', 'originedossier', 'has_antecedent']))
                ->groupBy(fn($d) => trim((string) $d->numero_dapg));

            // 3. Contrôle de chaque dossier
            $ajouts = [];
            foreach ($liste as [$numero, $ligne]) {
                $matches = $dossiers->get($numero);

                if (!$matches) {
                    $nb['introuvables']++;
                    $rejets[] = ['ligne' => $ligne, 'numero_dapg' => $numero, 'raison' => 'لا يوجد ملف بهذا الرقم'];
                    continue;
                }
                if ($matches->count() > 1) {
                    $nb['refuses']++;
                    $rejets[] = ['ligne' => $ligne, 'numero_dapg' => $numero, 'raison' => 'الرقم مرتبط بأكثر من ملف'];
                    continue;
                }
                $raison = $this->raisonRefus($matches->first());
                if ($raison) {
                    $nb['refuses']++;
                    $rejets[] = ['ligne' => $ligne, 'numero_dapg' => $numero, 'raison' => $raison];
                    continue;
                }
                $ajouts[] = $matches->first()->id;
            }

            $rapport = [
                'fichier'      => $request->file('fichier')->getClientOriginalName(),
                'ajoutes'      => count($ajouts),
                'ignores'      => $nb['ignores'],
                'introuvables' => $nb['introuvables'],
                'refuses'      => $nb['refuses'],
                'rejets'       => $rejets,
            ];

            if (empty($ajouts)) {
                return response()->json([
                    'message' => 'لم يتم قبول أي ملف، لم يتم إنشاء الاجتماع',
                    'rapport' => $rapport,
                ], 422);
            }

            // 4. Création de la réunion + dossiers
            $reunion = DB::transaction(function () use ($type, $validated, $rapport, $ajouts) {
                $reunion = CommissionReunion::create([
                    'typedossier_id' => $type,
                    'date_reunion'   => $validated['date_reunion'],
                    'rapport_import' => $rapport,
                    'created_by'     => Auth::id(),
                ]);

                $now = now()->format('Y-m-d H:i:s.v');
                $lignes = array_map(fn($id) => [
                    'reunion_id' => $reunion->id,
                    'dossier_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $ajouts);

                foreach (array_chunk($lignes, 400) as $chunk) {
                    CommissionDossier::insert($chunk);
                }

                return $reunion;
            });

            return response()->json([
                'message' => 'تم إنشاء الاجتماع واستيراد الملفات بنجاح',
                'data'    => ['reunion_id' => $reunion->id],
                'rapport' => $rapport,
            ], 201);
        } finally {
            $lock->release();
        }
    }

    /** Conditions d'éligibilité d'un dossier (null = accepté) */
    private function raisonRefus(Dossier $d): ?string
    {
        if (
            $d->categorie !== 'CAT-1'
            || !in_array($d->originedossier, ['D', 'R'], true)
            || $d->has_antecedent === 'OUI'
        ) {
            return 'الملف خارج نطاق اللجنة';
        }
        if ($d->etat !== 'OK' || $d->tr_tribunal !== 'OK') {
            return 'الملف غير منجز من طرف المحكمة';
        }
        if ($d->tr_dapg !== 'OK') {
            return 'لم يتم تسلم الملف من طرف الوزارة';
        }
        return null;
    }

    /** "12345.0" (cellule numérique Excel) → "12345" */
    private function normaliserNumero($value): string
    {
        $v = trim((string) $value);
        return preg_replace('/\.0+$/', '', $v);
    }


    /** Liste des réunions (historique admin) */
    /** Liste paginée des réunions + filtres */
    public function reunions(Request $request)
    {
        $this->autoriserAdmin();
        $f = $request->validate([
            'typedossier_id' => 'nullable|in:1,2',
            'date_debut'     => 'nullable|date',
            'date_fin'       => 'nullable|date',
            'etat'           => 'nullable|in:DISTRIBUEE,EN_ATTENTE',
            'numero_dapg'    => 'nullable|string|max:100',
            'per_page'       => 'nullable|integer|min:5|max:100',
        ]);

        $reunions = CommissionReunion::with('createur:id,name')
            ->withCount([
                'dossiers',
                'dossiers as dossiers_lus_count' => fn($q) => $q->whereNotNull('lu_at'),
            ])
            ->when($f['typedossier_id'] ?? null, fn($q, $t) => $q->where('typedossier_id', $t))
            ->when($f['date_debut'] ?? null, fn($q, $d) => $q->whereDate('date_reunion', '>=', $d))
            ->when($f['date_fin'] ?? null, fn($q, $d) => $q->whereDate('date_reunion', '<=', $d))
            ->when(($f['etat'] ?? null) === 'DISTRIBUEE', fn($q) => $q->where('distribuee', true))
            ->when(($f['etat'] ?? null) === 'EN_ATTENTE', fn($q) => $q->where('distribuee', false))
            ->when($f['numero_dapg'] ?? null, fn($q, $n) => $q->whereHas(
                'dossiers.dossier',
                fn($d) => $d->where('numero_dapg', 'like', '%' . trim($n) . '%')
            ))
            ->orderByDesc('date_reunion')
            ->orderByDesc('id')
            ->paginate($f['per_page'] ?? 10);

        return response()->json([
            'data'         => $reunions->items(),
            'total'        => $reunions->total(),
            'current_page' => $reunions->currentPage(),
            'last_page'    => $reunions->lastPage(),
        ]);
    }

    /** « توزيع » : répartition à tour de rôle entre les membres actifs (une seule fois) */
    public function distribuer(CommissionReunion $reunion)
    {
        $this->autoriserAdmin();

        $lock = Cache::lock("commission_distribuer_{$reunion->id}", 60);
        if (!$lock->get()) {
            return response()->json(['message' => 'عملية التوزيع قيد التنفيذ'], 409);
        }

        try {
            $reunion->refresh();
            if ($reunion->distribuee) {
                return response()->json(['message' => 'تم توزيع ملفات هذا الاجتماع مسبقا'], 422);
            }

            $membres = CommissionMembre::where('typedossier_id', $reunion->typedossier_id)
                ->where('actif', true)
                ->orderBy('id')
                ->pluck('user_id')
                ->values();

            if ($membres->isEmpty()) {
                return response()->json(['message' => 'لا يوجد أعضاء نشيطون في هذه اللجنة'], 422);
            }

            $lignes = $reunion->dossiers()->orderBy('id')->get(['id']);
            $n = $membres->count();

            DB::transaction(function () use ($reunion, $membres, $lignes, $n) {
                $compteurs = [];
                foreach ($lignes as $i => $ligne) {
                    $userId = $membres[$i % $n];
                    $compteurs[$userId] = ($compteurs[$userId] ?? 0) + 1;

                    CommissionDossier::where('id', $ligne->id)->update([
                        'user_id' => $userId,
                        'ordre'   => $compteurs[$userId],
                    ]);
                }

                $reunion->update([
                    'distribuee'        => true,
                    'date_distribution' => now()->format('Y-m-d H:i:s.v'),
                    'distribue_by'      => Auth::id(),
                ]);
            });

            return response()->json([
                'message' => 'تم توزيع ' . $lignes->count() . ' ملف على ' . $n . ' أعضاء بنجاح',
            ]);
        } finally {
            $lock->release();
        }
    }

    /** Suppression d'une réunion — uniquement AVANT la répartition */
    public function supprimerReunion(CommissionReunion $reunion)
    {
        $this->autoriserAdmin();

        if ($reunion->distribuee) {
            return response()->json(['message' => 'لا يمكن حذف اجتماع تم توزيع ملفاته'], 422);
        }

        DB::transaction(function () use ($reunion) {
            $reunion->dossiers()->delete();
            $reunion->delete();
        });

        return response()->json(['message' => 'تم حذف الاجتماع بنجاح']);
    }


    /** Membre = rôle COMMISSION + groupe 3 */
    private function autoriserMembre(): void
    {
        $user = Auth::user();
        if (!$user || $user->role_id != $this->roleCommissionId() || $user->groupe_id != 3) {
            abort(response()->json(['message' => 'غير مسموح لك بالقيام بهذا الإجراء'], 403));
        }
    }

    /** Dernière réunion répartie, pour chaque commission dont l'utilisateur est membre */
    private function reunionsCourantes(int $userId)
    {
        return CommissionMembre::where('user_id', $userId)
            ->pluck('typedossier_id')
            ->unique()
            ->map(fn($type) => CommissionReunion::where('typedossier_id', $type)
                ->where('distribuee', true)
                ->orderByDesc('date_distribution')
                ->orderByDesc('id')
                ->first())
            ->filter()
            ->values();
    }

    /** Mes dossiers (réunion courante de chaque commission) */
    public function mesDossiers()
    {
        $this->autoriserMembre();
        $uid = (int) Auth::id();
        $data = [];

        foreach ($this->reunionsCourantes($uid) as $reunion) {
            $lignes = CommissionDossier::with([
                //  'dossier:id,numero,numero_dapg,detenu_id',
                'dossier:id,numero,numero_dapg,detenu_id,naturedossiers_id', // ← MODIFIÉ

                'dossier.detenu:id,nom,prenom',
            ])
                ->where('reunion_id', $reunion->id)
                ->where('user_id', $uid)
                ->orderBy('ordre')
                ->get();

            $courant = $lignes->first(fn($l) => $l->lu_at === null);

            $data[] = [
                'reunion'    => $reunion->only(['id', 'typedossier_id', 'date_reunion']),
                'total'      => $lignes->count(),
                'lus'        => $lignes->whereNotNull('lu_at')->count(),
                'courant_id' => $courant?->id,
                'dossiers'   => $lignes->map(function ($l) use ($courant) {
                    $accessible = $l->lu_at !== null || $l->id === $courant?->id;
                    return [
                        'id'          => $l->id,
                        'ordre'       => $l->ordre,
                        'lu_at'       => $l->lu_at,
                        'accessible'  => $accessible,
                        // Dossiers verrouillés : aucune information affichée
                        'dossier_id'  => $accessible ? $l->dossier_id : null,
                        'numero'      => $accessible ? $l->dossier?->numero : null,
                        'numero_dapg' => $accessible ? $l->dossier?->numero_dapg : null,
                        'nature'      => $accessible ? (int) $l->dossier?->naturedossiers_id : null, // ← AJOUT
                        'detenu'      => $accessible
                            ? trim(($l->dossier?->detenu?->nom ?? '') . ' ' . ($l->dossier?->detenu?->prenom ?? ''))
                            : null,
                    ];
                })->values(),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /** « تمت القراءة » : uniquement le dossier courant, dans la réunion courante */
    public function marquerLu(CommissionDossier $ligne)
    {
        $this->autoriserMembre();
        $uid = (int) Auth::id();

        if ($ligne->user_id !== $uid) {
            return response()->json(['message' => 'غير مسموح لك بالقيام بهذا الإجراء'], 403);
        }
        if ($ligne->lu_at) {
            return response()->json(['message' => 'تمت قراءة هذا الملف مسبقا']);
        }

        $courante = $this->reunionsCourantes($uid)->firstWhere('id', $ligne->reunion_id);
        if (!$courante) {
            return response()->json(['message' => 'هذا الاجتماع لم يعد متاحا'], 422);
        }

        $premier = CommissionDossier::where('reunion_id', $ligne->reunion_id)
            ->where('user_id', $uid)
            ->whereNull('lu_at')
            ->orderBy('ordre')
            ->first();

        if (!$premier || $premier->id !== $ligne->id) {
            return response()->json(['message' => 'يجب قراءة الملفات حسب الترتيب'], 422);
        }

        $ligne->lu_at = now()->format('Y-m-d H:i:s.v');
        $ligne->save();

        // ← MODIFIÉ : on renvoie aussi le dossier suivant
        $suivant = CommissionDossier::where('reunion_id', $ligne->reunion_id)
            ->where('user_id', $uid)
            ->whereNull('lu_at')
            ->orderBy('ordre')
            ->first();

        return response()->json([
            'message'    => 'تم تسجيل قراءة الملف بنجاح',
            'suivant_id' => $suivant?->id,
        ]);
    }


    /** Dossier complet pour le membre
     *  - réunion courante : dossiers lus + dossier en cours (ordre respecté)
     *  - réunions antérieures : dossiers lus uniquement, en lecture seule
     */
    public function dossierCommission(CommissionDossier $ligne)
    {
        $this->autoriserMembre();
        $uid = (int) Auth::id();

        if ($ligne->user_id !== $uid) {
            return response()->json(['message' => 'غير مسموح لك بالاطلاع على هذا الملف'], 403);
        }

        $estCourante = (bool) $this->reunionsCourantes($uid)->firstWhere('id', $ligne->reunion_id);

        $lignes = CommissionDossier::where('reunion_id', $ligne->reunion_id)
            ->where('user_id', $uid)
            ->orderBy('ordre')
            ->get(['id', 'ordre', 'lu_at']);

        if ($estCourante) {
            $courant = $lignes->first(fn($l) => $l->lu_at === null);
            if ($ligne->lu_at === null && $ligne->id !== $courant?->id) {
                return response()->json(['message' => 'يجب قراءة الملفات حسب الترتيب'], 422);
            }
        } elseif ($ligne->lu_at === null) {
            return response()->json(['message' => 'لا يمكن فتح ملف لم تتم قراءته خلال الاجتماع'], 422);
        }

        // Mêmes relations que DossierController@show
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
        ])->findOrFail($ligne->dossier_id);

        return (new DossierResource($dossier))->additional([
            'commission' => [
                'ligne_id'       => $ligne->id,
                'ordre'          => $ligne->ordre,
                'total'          => $lignes->count(),
                'lus'            => $lignes->whereNotNull('lu_at')->count(),
                'lu'             => $ligne->lu_at !== null,
                'typedossier_id' => (int) $ligne->reunion->typedossier_id,
                'date_reunion'   => $ligne->reunion->date_reunion,
                'lecture_seule'  => !$estCourante,
            ],
        ]);
    }

    /** Historique du membre : dossiers des réunions antérieures (paginé + filtres) */
    public function historiqueMembre(Request $request)
    {
        $this->autoriserMembre();
        $uid = (int) Auth::id();

        $f = $request->validate([
            'typedossier_id' => 'nullable|in:1,2',
            'date_debut'     => 'nullable|date',
            'date_fin'       => 'nullable|date',
            'etat'           => 'nullable|in:LU,NON_LU',
            'nature'         => 'nullable|in:1,2',
            'numero_dapg'    => 'nullable|string|max:100',
            'nom'            => 'nullable|string|max:100',
            'per_page'       => 'nullable|integer|min:5|max:100',
        ]);

        $courantes = $this->reunionsCourantes($uid)->pluck('id')->all();

        $page = CommissionDossier::query()
            ->join('commission_reunions as r', 'r.id', '=', 'commission_dossiers.reunion_id')
            ->join('dossiers as d', 'd.id', '=', 'commission_dossiers.dossier_id')
            ->leftJoin('detenus as dt', 'dt.id', '=', 'd.detenu_id')
            ->where('commission_dossiers.user_id', $uid)
            ->whereNotIn('commission_dossiers.reunion_id', $courantes)
            ->when($f['typedossier_id'] ?? null, fn($q, $t) => $q->where('r.typedossier_id', $t))
            ->when($f['date_debut'] ?? null, fn($q, $d) => $q->whereDate('r.date_reunion', '>=', $d))
            ->when($f['date_fin'] ?? null, fn($q, $d) => $q->whereDate('r.date_reunion', '<=', $d))
            ->when(($f['etat'] ?? null) === 'LU', fn($q) => $q->whereNotNull('commission_dossiers.lu_at'))
            ->when(($f['etat'] ?? null) === 'NON_LU', fn($q) => $q->whereNull('commission_dossiers.lu_at'))
            ->when($f['nature'] ?? null, fn($q, $n) => $q->where('d.naturedossiers_id', $n))
            ->when($f['numero_dapg'] ?? null, fn($q, $n) => $q->where('d.numero_dapg', 'like', '%' . trim($n) . '%'))
            ->when($f['nom'] ?? null, fn($q, $n) => $q->where(function ($w) use ($n) {
                $w->where('dt.nom', 'like', '%' . trim($n) . '%')
                    ->orWhere('dt.prenom', 'like', '%' . trim($n) . '%');
            }))
            ->select([
                'commission_dossiers.id',
                'commission_dossiers.ordre',
                'commission_dossiers.lu_at',
                'r.date_reunion',
                'r.typedossier_id',
                'd.numero',
                'd.numero_dapg',
                'd.naturedossiers_id',
                'dt.nom',
                'dt.prenom',
            ])
            ->orderByDesc('r.date_reunion')
            ->orderByDesc('r.id')
            ->orderBy('commission_dossiers.ordre')
            ->paginate($f['per_page'] ?? 10);

        $rows = collect($page->items())->map(fn($l) => [
            'id'             => $l->id,
            'ordre'          => $l->ordre,
            'lu'             => $l->lu_at !== null,
            'lu_at'          => $l->lu_at,
            'date_reunion'   => $l->date_reunion,
            'typedossier_id' => (int) $l->typedossier_id,
            'numero'         => $l->numero,
            'numero_dapg'    => $l->numero_dapg,
            'nature'         => (int) $l->naturedossiers_id,
            'detenu'         => trim(($l->nom ?? '') . ' ' . ($l->prenom ?? '')),
        ]);

        return response()->json([
            'data'         => $rows,
            'total'        => $page->total(),
            'current_page' => $page->currentPage(),
            'last_page'    => $page->lastPage(),
        ]);
    }
}
