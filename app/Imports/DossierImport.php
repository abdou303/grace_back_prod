<?php

namespace App\Imports;

use App\Models\Dossier;
use App\Models\Detenu;
use App\Models\Affaire;
use App\Models\Requette;
use App\Services\OperationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB; // Important pour la sécurité des données
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Carbon\Carbon;
use App\Models\ImportLog;
use App\Models\ImportLogItem;
use App\Models\TypeRequette;

class DossierImport implements ToCollection, WithHeadingRow
{

    private $userId;
    private $tribunalId;
    protected $operationService;
    private $importLogId;
    public int $nbTotal     = 0;
    public int $nbImportees = 0;

    // Le constructeur reçoit les données du contrôleur
    public function __construct($userId, $tribunalId, $importLogId = null)
    {
        $this->userId      = $userId;
        $this->tribunalId  = $tribunalId;
        $this->importLogId = $importLogId;
        $this->operationService = new OperationService();
    }
    /*  public function collection(Collection $rows)
    {
        foreach ($rows as $row) {
            // Utilisation d'une transaction pour garantir l'intégrité des données
            DB::transaction(function () use ($row) {

                $existingDossier = Dossier::where('numero_dapg', $row['numero_dossier'])->first();

                if ($existingDossier) {
                    // Si le dossier existe, on ajoute seulement la requête
                    $this->createRequette($existingDossier->id, $row);
                } else {
                    // 1. Création du Détenu
                    $detenu = Detenu::create([
                        'nom' => $row['nom'],
                        'prenom' => $row['prenom'],
                        'nompere' => $row['nompere'],
                        'nommere' => $row['nommere'],
                        'adresse' => $row['adresse'],
                        'cin' => $row['cin'],
                        'datenaissance' => $row['datenaissance'],
                        'numero_national_detenu' => $row['numero_detention_national'],
                        'nationalite_id' => $row['nationality'] ?? '100',

                    ]);

                    // 2. Préparation des données du Dossier
                    $dossierData = [
                        'numero_dapg' => $row['numero_dossier'],
                        'date_sortie' => $row['datefin_peine'],
                        'date_enregistrement' => now()->format('Y-m-d H:i:s.v'),
                        'typedossier_id' => $row['typedossier_id'],
                        'naturedossiers_id' => $row['naturedossiers_id'],
                        'detenu_id' => $detenu->id,
                        'user_id' => $row['user_id'],
                        'originedossier' => 'R'
                    ];

                    // Logique spécifique selon le type de dossier
                    if ($row['typedossier_id'] == 1) {
                        if ($row['naturedossiers_id'] == 1) {
                            $dossierData['prison_id'] = $row['prison_id'];
                            $dossierData['numero_detention'] = $row['numero_detention_local'];
                        } else {
                            $dossierData['objetdemande_id'] = $row['objetdemande_id'];
                        }
                    } elseif ($row['typedossier_id'] == 2) {
                        $dossierData['prison_id'] = $row['prison_id'];
                        $dossierData['numero_detention'] = $row['numero_detention_local'];
                    }

                    $dossier = Dossier::create($dossierData);

                    // 3. Traitement des Affaires (Logique de split demandée)
                    $affaireTribunaux = array_map('trim', explode(':', $row['tribunalaffaire']));
                    $affaireNumerosBruts = array_map('trim', explode(':', $row['numeroaffaire'])); // Format "2025/2601/123"
                    $affaireDates = array_map('trim', explode(':', $row['datejujement']));
                    $affaireContenus = array_map('trim', explode(':', $row['conenujugement']));



                    $affaireIds = [];
                    foreach ($affaireNumerosBruts as $index => $numeroComplet) {
                        if (empty($numeroComplet)) continue;

                        // SPLIT DU NUMERO D'AFFAIRE (Ex: 2025/2601/123)
                        $segments = explode('/', $numeroComplet);

                        $annee = null;
                        $code = null;
                        $numero = null;

                        if (count($segments) === 3) {
                            // Format: 2025/2601/123
                            $annee = $segments[0];
                            $code  = $segments[1];
                            $numero = $segments[2];
                        } elseif (count($segments) === 2) {
                            // Format: 2025/123
                            $annee = $segments[0];
                            $numero = $segments[1];
                        }

                        // Création ou récupération de l'affaire avec les nouvelles colonnes
                        $affaire = Affaire::create([
                            'annee'           => $annee,
                            'code'            => $code,
                            'numero'          => $numero,
                            'datejujement'    => $affaireDates[$index] ?? null,
                            'tribunal_id'     => $affaireTribunaux[$index] ?? null,
                            'conenujugement'  => $affaireContenus[$index] ?? null,
                            'numeroaffaire' => $affaireNumerosBruts[$index] ?? null,
                        ]);

                        $affaireIds[] = $affaire->id;
                    }

                    $dossier->affaires()->sync($affaireIds);

                    // 4. Création de la requête initiale
                    $this->createRequette($dossier->id, $row);
                }
            });
        }
    }
*/
    public function collection(Collection $rows)
    {
        foreach ($rows as $row) {
            // On ignore les lignes vides
            if (empty($row['numero_dossier']) && empty($row['nom'])) {
                $this->nbTotal++; // compter même les lignes ignorées

                continue;
            }

            // On ignore les lignes sans numéro d'affaire
            if (empty(trim($row['numeroaffaire'] ?? ''))) {
                $this->nbTotal++;

                continue;
            }

            $this->nbTotal++;


            DB::transaction(function () use ($row) {
                /*
                $existingDossier = Dossier::where('numero_dapg', $row['numero_dossier'])->first();*/
                $existingDossier = Dossier::where('numero_dapg', $row['numero_dossier'])
                    ->where('typedossier_id', $row['typedossier_id'])
                    ->first();

                /*if ($existingDossier) {
                    // Si le dossier existe, on ajoute seulement la requête
                    $requette = $this->createRequette($existingDossier->id, $row);
                    $this->track('Requette', $requette->id);

                    $this->operationService->logOperation(
                        $existingDossier->id,
                        'DAPG-GET-DEMANDE', // Mettez l'ID correspondant à "Ajout requête"
                        $requette->id ?? null,
                        $this->userId
                    );

                    $this->nbImportees++;
                } else {*/
                if ($existingDossier) {
                    $catRequette = TypeRequette::where('id', $row['type_requette'])->value('cat');

                    // CAT-1 : une seule par dossier
                    /*if ($catRequette === 'CAT-1') {
                        $dejaCat1 = Requette::where('dossier_id', $existingDossier->id)
                            ->whereIn('typerequette_id', TypeRequette::select('id')->where('cat', 'CAT-1'))
                            ->exists();

                        if ($dejaCat1) {
                            return; // ignorée
                        }
                    }*/
                    if ($catRequette === 'CAT-1') {
                        return; // ignorée
                    }
                    // CAT-2 : toujours ajoutée

                    $requette = $this->createRequette($existingDossier->id, $row);
                    $this->track('Requette', $requette->id);

                    $this->operationService->logOperation(
                        $existingDossier->id,
                        'DAPG-GET-DEMANDE', // Mettez l'ID correspondant à "Ajout requête"
                        $requette->id ?? null,
                        $this->userId
                    );

                    $this->nbImportees++;
                } else {
                    // 1. Création du Détenu (avec transformation de la date de naissance)
                    $detenu = Detenu::create([
                        'nom'                    => $row['nom'],
                        'prenom'                 => $row['prenom'],
                        'nompere'                => $row['nompere'],
                        'nommere'                => $row['nommere'],
                        'adresse'                => $row['adresse'],
                        //'cin'                    => $row['cin'],
                        'cin'                    => trim((string) ($row['cin'] ?? '')) !== '' ? trim((string) $row['cin']) : 'غير متوفر',
                        'datenaissance'          => $this->transformDate($row['datenaissance']),
                        'numero_national_detenu' => $row['numero_detention_national'],
                        'nationalite_id'         => $row['nationality'] ?? 99,
                    ]);
                    $this->track('Detenu', $detenu->id);
                    /*
                    // 2. Préparation des données du Dossier
                    $dossierData = [
                        'numero_dapg'         => $row['numero_dossier'],
                        'date_sortie'         => $this->transformDate($row['datefin_peine']),
                        'date_enregistrement' => now()->format('Y-m-d H:i:s.v'),
                        'typedossier_id'      => $row['typedossier_id'],
                        'numeromp' => $row['numeromp'] ?? null,
                        'naturedossiers_id'   => $row['naturedossiers_id'],
                        'detenu_id'           => $detenu->id,
                        //  'user_id'             => $row['user_id'],
                        'user_id'             =>  $this->userId,
                        'originedossier'      => 'R',

                    ];

                    // Logique spécifique type dossier
                    if ($row['typedossier_id'] == 1) {
                        if ($row['naturedossiers_id'] == 1) {
                            $dossierData['prison_id'] = $row['prison_id'];
                            $dossierData['numero_detention'] = $row['numero_detention_local'];
                        } else {
                            $dossierData['objetdemande_id'] = $row['objetdemande_id'];
                        }
                    } elseif ($row['typedossier_id'] == 2) {
                        $dossierData['prison_id'] = $row['prison_id'];
                        $dossierData['numero_detention'] = $row['numero_detention_local'];
                    }

                    $dossier = Dossier::create($dossierData);*/
                    // 2. Préparation des données du Dossier
                    $catRequette = TypeRequette::where('id', $row['type_requette'])->value('cat');

                    $dossierData = [
                        'numero_dapg'         => $row['numero_dossier'],
                        'date_sortie'         => $this->transformDate($row['datefin_peine']),
                        'date_enregistrement' => now()->format('Y-m-d H:i:s.v'),
                        'typedossier_id'      => $row['typedossier_id'],
                        'numeromp'            => ($catRequette === 'CAT-1' && now()->year >= Dossier::ANNEE_DEBUT_NUMEROMP)
                            ? null
                            : ($row['numeromp'] ?? null),
                        'naturedossiers_id'   => $row['naturedossiers_id'],
                        'detenu_id'           => $detenu->id,
                        'user_id'             => $this->userId,
                        'categorie'           => $catRequette ?? 'CAT-1',
                        'originedossier'      => 'R',
                    ];

                    // Logique spécifique type dossier
                    if ($row['typedossier_id'] == 1) {
                        if ($row['naturedossiers_id'] == 1) {
                            $dossierData['prison_id'] = $row['prison_id'];
                            $dossierData['numero_detention'] = $row['numero_detention_local'];
                        } else {
                            $dossierData['objetdemande_id'] = $row['objetdemande_id'];
                        }
                    } elseif ($row['typedossier_id'] == 2) {
                        $dossierData['prison_id'] = $row['prison_id'];
                        $dossierData['numero_detention'] = $row['numero_detention_local'];
                    }

                    $dossier = Dossier::create($dossierData);
                    $this->track('Dossier', $dossier->id);


                    // 3. Traitement des Affaires (Split et formatage)
                    $affaireTribunaux    = !empty($row['tribunalaffaire']) ? explode(':', $row['tribunalaffaire']) : [];
                    $affaireNumerosBruts = !empty($row['numeroaffaire']) ? explode(':', $row['numeroaffaire']) : [];
                    $affaireDates        = !empty($row['datejujement']) ? explode(':', $row['datejujement']) : [];
                    $affaireContenus     = !empty($row['conenujugement']) ? explode(':', $row['conenujugement']) : [];

                    $affaireIds = [];
                    foreach ($affaireNumerosBruts as $index => $numeroComplet) {
                        $numeroComplet = trim($numeroComplet);
                        if (empty($numeroComplet)) continue;

                        // SPLIT DU NUMERO D'AFFAIRE (Ex: 2025/2601/123)
                        $segments = explode('/', $numeroComplet);
                        $annee = null;
                        $code = null;
                        $numero = null;

                        if (count($segments) === 3) {
                            $annee = trim($segments[0]);
                            $code  = trim($segments[1]);
                            $numero = trim($segments[2]);
                        } elseif (count($segments) === 2) {
                            $annee = trim($segments[0]);
                            $numero = trim($segments[1]);
                        } else {
                            $numero = $numeroComplet; // Par défaut si format inconnu
                        }

                        $affaire = Affaire::create([
                            'annee'          => $annee,
                            'code'           => $code,
                            'numero'         => $numero,
                            'datejujement'   => $this->transformDate($affaireDates[$index] ?? null),
                            'tribunal_id'    => trim($affaireTribunaux[$index] ?? 119),
                            'conenujugement' => trim($affaireContenus[$index] ?? null),
                            'numeroaffaire'  => $numeroComplet,
                        ]);
                        $this->track('Affaire', $affaire->id);

                        $affaireIds[] = $affaire->id;
                    }

                    if (!empty($affaireIds)) {
                        $dossier->affaires()->sync($affaireIds);
                    }

                    // 4. Création de la requête initiale
                    $requette = $this->createRequette($dossier->id, $row);
                    $this->track('Requette', $requette->id);
                    $this->operationService->logOperation(
                        $dossier->id,
                        'DAPG-GET-DEMANDE', // Mettez l'ID correspondant à "Ajout requête"
                        $requette->id ?? null,
                        $this->userId
                    );
                    $this->nbImportees++;
                }
            });
        }

        // Mise à jour du log avec les stats finales
        if ($this->importLogId) {
            ImportLog::where('id', $this->importLogId)->update([
                'nb_lignes_total'     => $this->nbTotal,
                'nb_lignes_importees' => $this->nbImportees,
                'nb_lignes_ignorees'  => $this->nbTotal - $this->nbImportees,
                'statut'              => 'SUCCES',
            ]);
        }
    }
    /**
     * Fonction Helper pour éviter la répétition de création de requête
     */
    private function createRequette($dossierId, $row)
    {
        return Requette::create([
            'date_importation' => now()->format('Y-m-d H:i:s.v'),
            'etat' => "NT",
            'etat_tribunal' => "NT",
            'observations' => $row['observation_requette'],
            'typerequette_id' => $row['type_requette'],
            'tribunal_id' => $row['tribunal_requette'],
            'dossier_id' => $dossierId
        ]);
    }


    /**
     * Gère les années (1950 -> 1950-01-01) et les valeurs 0
     */
    private function transformDate($value)
    {
        $value = trim($value);
        if (empty($value) || $value == "0") {
            return null;
        }

        // Si c'est juste une année (4 chiffres)
        if (is_numeric($value) && strlen((string)$value) === 4) {
            return $value . "-01-01";
        }

        // Si c'est un format numérique Excel
        if (is_numeric($value) && $value > 10000) {
            return Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value))->format('Y-m-d');
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }
    private function track(string $model, $id): void
    {
        if (!$this->importLogId || !$id) return;

        ImportLogItem::create([
            'import_type'   => 'CLASSIQUE',
            'import_log_id' => $this->importLogId,
            'model'         => $model,
            'model_id'      => $id,
        ]);
    }
}
