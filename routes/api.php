<?php

use App\Http\Controllers\Api\V1\AffaireController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CaController;
use App\Http\Controllers\Api\V1\DossierController;
use App\Http\Controllers\Api\V1\NationaliteController;
use App\Http\Controllers\Api\V1\PaysController;
use App\Http\Controllers\Api\V1\PrisonController;
use App\Http\Controllers\Api\V1\ProfessionController;
use App\Http\Controllers\Api\V1\TribunalController;
use App\Http\Controllers\Api\V1\VilleController;
use App\Http\Controllers\Api\V1\TypeRequetteController;
use App\Http\Controllers\Api\V1\PartenaireController;
use App\Http\Controllers\Api\V1\RequetteController;
use App\Http\Controllers\Api\V1\AvisController;
use App\Http\Controllers\Api\V1\ChoixNonRecoursController;
use App\Http\Controllers\Api\V1\CommissionController;
use App\Http\Controllers\Api\V1\ComportementController;
use App\Http\Controllers\Api\V1\DossierImportController;
use App\Http\Controllers\Api\V1\FichePdfController;
use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\GroupeController;
use App\Http\Controllers\Api\V1\NatureDossierController;
use App\Http\Controllers\Api\V1\ObjetDemandeController;
use App\Http\Controllers\Api\V1\ProvinceController;
use App\Http\Controllers\Api\V1\SourceDemandeController;
use App\Http\Controllers\Api\V1\StatisticsController;
use App\Http\Controllers\Api\V1\TypeDossierController;
use App\Http\Controllers\Api\V1\TypeMotifDossierController;
use App\Http\Controllers\Api\V1\OpenBeeController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\UtilisateurController;
use App\Models\TypePj;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\ImportRollbackController;
use App\Http\Controllers\Api\V1\MotifGreffeController;
use App\Http\Controllers\Api\V1\NonRecoursPdfController;
use App\Http\Controllers\Api\V1\LogViewerController;

Route::prefix('v1')->group(function () {

    // Public route
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::get('/openbee/file/{id}', [OpenBeeController::class, 'download']);




    // Protected routes
    Route::middleware(['auth:api'])->group(function () {

        Route::get('/user', function (Request $request) {
            return $request->user();
        });
        /*_________________________*/
        Route::post('/dossiers-tribunaux/server-side', [DossierController::class, 'dossiersTrServerSide']);
        Route::post('/dossiers-tribunaux/export', [DossierController::class, 'exportDossiersTr']);
        Route::post('/dossiers-tribunaux-recus/server-side', [DossierController::class, 'allReceivedDossiersTrServerSide']);
        Route::post('/dossiers-tribunaux-recus/export', [DossierController::class, 'exportAllReceivedDossiersTr']);
        Route::post('/dossiers-tribunal-mine/server-side', [DossierController::class, 'dossiersTribunalServerSide']);
        Route::post('/dossiers-tribunal-mine/export', [DossierController::class, 'exportDossiersTribunal']);
        Route::post('/requettes-a-traiter-tr/server-side', [RequetteController::class, 'requettesATraiterTrServerSide']);
        Route::post('/requettes-a-traiter-tr/export', [RequetteController::class, 'exportRequettesATraiterTr']);
        Route::post('/dossiers-requettes-greffe/server-side', [DossierController::class, 'dossiersRequettesGreffeServerSide']);
        Route::post('/dossiers-requettes-parquet/server-side', [DossierController::class, 'dossiersRequettesParquetServerSide']);
        Route::post('/dossiers-requettes-tribunal/server-side', [DossierController::class, 'dossiersRequettesTribunalServerSide']);
        Route::post('/dossiers-requettes-tribunal/export', [DossierController::class, 'exportDossiersRequettesTribunal']);
        Route::post('/dossiers-requettes-all-parquet/server-side', [DossierController::class, 'dossiersRequettesAllParquetServerSide']);
        Route::post('/dossiers-requettes-all-parquet/export', [DossierController::class, 'exportDossiersRequettesAllParquet']);
        Route::post('/requettes/server-side', [RequetteController::class, 'requettesServerSide']);
        Route::post('/requettes-nt/server-side', [RequetteController::class, 'ntRequettesServerSide']);
        Route::get('/type-requettes', [RequetteController::class, 'getAllTypeRequettes']);
        Route::post('/bo-demandes-copie/server-side', [RequetteController::class, 'listAddDemandeCopieToRequettesServerSide']);
        Route::post('/bo-demandes-copie/export', [RequetteController::class, 'exportListAddDemandeCopieToRequettes']);
        Route::post('/bo-demandes-all/server-side', [RequetteController::class, 'listAllBoDemandesServerSide']);
        Route::post('/bo-demandes-all/export', [RequetteController::class, 'exportListAllBoDemandes']);
        Route::post('/dossier-export/server-side', [RequetteController::class, 'dossierExportServerSide']);
        Route::post('/dossier-export/export', [RequetteController::class, 'exportDossierExport']);
        Route::post('/dossiers-requettes-transferees-greffe/server-side', [DossierController::class, 'dossiersRequettesTransfereesGreffeServerSide']);
        /*_________________________*/

        // Visualiseur de logs
        Route::get('/logs/files',    [LogViewerController::class, 'files']);
        Route::get('/logs/entries',  [LogViewerController::class, 'entries']);
        Route::get('/logs/download', [LogViewerController::class, 'download']);
        Route::delete('/logs/clear', [LogViewerController::class, 'clear']);

        Route::apiResource('villes', VilleController::class);
        Route::apiResource('utilisateurs', UtilisateurController::class);
        Route::apiResource('cas', CaController::class);
        Route::apiResource('tribunaux', TribunalController::class);
        Route::get('/tribunaux-ca', [TribunalController::class, 'getCa']);
        Route::apiResource('prisons', PrisonController::class);
        Route::apiResource('pays', PaysController::class);
        Route::apiResource('nationalites', NationaliteController::class);
        Route::apiResource('professions', ProfessionController::class);
        Route::apiResource('affaires', AffaireController::class);
        Route::apiResource('typesrequettes', TypeRequetteController::class);
        Route::apiResource('partenaires', PartenaireController::class);
        Route::apiResource('requettes', RequetteController::class);
        Route::apiResource('avis', AvisController::class);
        Route::apiResource('roles', RoleController::class);
        Route::apiResource('groupes', GroupeController::class);
        Route::apiResource('comportements', ComportementController::class);
        Route::apiResource('provinces', ProvinceController::class);
        Route::apiResource('typesdossiers', TypeDossierController::class);
        Route::apiResource('naturesdossiers', NatureDossierController::class);
        Route::apiResource('typesmotifsdossiers', TypeMotifDossierController::class);
        Route::apiResource('objetsdemandes', ObjetDemandeController::class);
        Route::apiResource('sourcesdemandes', SourceDemandeController::class);
        Route::apiResource('dossiers', DossierController::class);
        Route::get('/requettes/dossier/{dossier_id}', [RequetteController::class, 'getByDossier']);
        Route::get('/dossiers-tribunaux', [DossierController::class, 'dossiersTr']);
        Route::get('/dossiers-dapg', [DossierController::class, 'dossiersDapg']);
        Route::get('/tribunaux/ca/{ca_id}', [TribunalController::class, 'getByCa']);
        Route::post('/import-dossiers', [DossierImportController::class, 'import']);
        Route::get('/dossiers/tribunal/{tr_id}', [DossierController::class, 'dossierByTr']);
        Route::get('/dossiers/tribunal-antecedant/{tr_id}', [DossierController::class, 'dossierAntecedantByTr']);
        Route::get('/dossiers-registre/{tr_id}', [DossierController::class, 'getRegistreTribunal']);
        Route::get('/dossiers-registre/{id_tr}/{id_user_parquet}', [DossierController::class, 'getRegistreTribunalParquetUser']);
        Route::get('/requettes/tribunal/{tr_id}', [RequetteController::class, 'requetteByTr']);
        Route::get('/requettes-nt/tribunal/{tr_id}', [RequetteController::class, 'requetteNTByTr']);
        Route::get('/nt-requettes', [RequetteController::class, 'getNTRequettes']);
        Route::get('/tr-requettes', [RequetteController::class, 'getTRRequettes']);
        Route::put('/requettes/{requette}/change-statut', [RequetteController::class, 'changeStatut']);
        Route::put('/requettes/{requette_id}/admin-make-requette-done', [RequetteController::class, 'AdminMakeRequetteDone']);
        Route::post('/requettes/bulk-confirm', [RequetteController::class, 'bulkConfirmRequette']);
        Route::post('/requettes/{requette}', [RequetteController::class, 'confirmRequette']);
        Route::post('/requettes-add-demande/{requette}', [RequetteController::class, 'confirmRequetteAddDemande']);
        Route::put('/requettes/{requette}/forward', [RequetteController::class, 'forwardRequette']);
        Route::put('/dossiers/{dossier}/forward', [DossierController::class, 'forwardDossier']);
        Route::put('/dossiers/{dossier}/reforward-to-greffe', [DossierController::class, 'reForwardDossierToGreffe']);
        Route::put('/requettes/{requette}/forward-parquet', [RequetteController::class, 'forwardParquetRequette']);
        Route::put('/requettes/{requette}/reforward-to-greffe', [RequetteController::class, 'reForwardRequetteToGreffe']);
        Route::put('/dossiers/{dossier}/forward-parquet', [DossierController::class, 'forwardParquetDossier']);
        Route::post('/requettes/reponse-tr/{requette_id}', [RequetteController::class, 'addReponseRequette']);
        Route::post('requettes/{id}/update-infos', [RequetteController::class, 'updateInfosOnly']);
        Route::post('dossiers/{id}/update-infos', [DossierController::class, 'updateInfosOnly']);
        Route::post('/requettes/reponse-greffe/{requette_id}', [RequetteController::class, 'addReponseGreffeRequette']);
        Route::post('/requettes/terminer-tr-parquet/{requette_id}', [RequetteController::class, 'addReponseParquetRequette']);
        Route::post('/dossiers/terminer-tr/{dossier_id}', [DossierController::class, 'terminerDossierTr']);
        Route::post('/dossiers/upload-one-pj/{dossier_id}', [DossierController::class, 'uploadOnePj']);
        Route::post('/requettes/upload-one-pj/{requette_id}', [RequetteController::class, 'uploadOnePj']);
        Route::post('/dossiers/terminer-tr-greffe/{dossier_id}', [DossierController::class, 'terminerGreffeDossierTr']);
        Route::post('/dossiers/terminer-tr-parquet/{dossier_id}', [DossierController::class, 'terminerParquetDossierTr']);
        Route::post('/antecedent-dossiers', [DossierController::class, 'storeAntecedent']);
        Route::delete('/dossiers/{id}/annuler-antecedent', [DossierController::class, 'annulerAntecedentDossier']);
        Route::put('/antecedent-dossiers-requette/{requette_id}', [RequetteController::class, 'storeAntecedentRequette']);
        Route::put('/antecedent-dossiers-requette/{requette_id}/annuler', [RequetteController::class, 'annulerAntecedentRequette']);
        Route::get('/dossier/{id}/pdf', [FichePdfController::class, 'generatePdf']);
        Route::get('/requette/{id}/pdf', [FichePdfController::class, 'generatePdfFromRequette']);
        Route::get('/dossiers/{id}/pjs', [DossierController::class, 'getPjs']);
        Route::get('/requettes/{id}/pjs', [RequetteController::class, 'getPjs']);
        Route::get('/statistiques', [StatisticsController::class, 'getDossierStats']);
        Route::get('/mes-receptions', [DossierController::class, 'mesReceptions']);
        Route::get('/statistiques/{tr_id}', [StatisticsController::class, 'getDossierStatsByTR']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);
        Route::post('/dossiers/search-multiple', [DossierController::class, 'searchMultiple']);
        Route::get('/openbee/file/{id}', [OpenBeeController::class, 'download']);
        Route::get('/utilisateurs/parquet/{tribunal_id}', [UtilisateurController::class, 'getParquetUsersByTribunal']);
        Route::get('/utilisateurs/tribunal/{tribunal_id}', [UtilisateurController::class, 'getUsersByTribunal']);
        Route::post('/tr-utilisateurs', [UtilisateurController::class, 'storeTrUser']);
        Route::put('/tr-utilisateurs/{id}', [UtilisateurController::class, 'updateTrUser']);
        Route::put('/requettes/{id}/recevoir-dapg', [RequetteController::class, 'recevoirRequetteCAT2']);
        Route::put('requettes/{id}/retourner-dapg', [RequetteController::class, 'retournerRequetteCAT2']);
        Route::post('/dossiers/{dossier}/pjs-details', [DossierController::class, 'addPjsFromDetails']);
        Route::delete('/pjs/{id}', [DossierController::class, 'deletePj']);
        Route::put('/dossier/{id}/numero-dapg-sortie', [DossierController::class, 'updateNumeroDapgSortie']);
        Route::get('/import-historique', [DossierImportController::class, 'historique']);
        Route::delete('/import-historique/{id}', [DossierImportController::class, 'deleteHistorique']);
        Route::post('/import-dossiers-encours',  [DossierImportController::class, 'importEncours']);
        Route::get('/import-historique-encours', [DossierImportController::class, 'historiqueEncours']);
        Route::delete('/import-historique-encours/{id}', [DossierImportController::class, 'deleteHistoriqueEncours']);
        Route::post('dossiers/{id}/recevoir-dapg-dossier', [DossierController::class, 'recevoirDossierDapg']);
        Route::post('import-historique/{id}/rollback', [ImportRollbackController::class, 'rollbackImport']);
        Route::post('import-encours-historique/{id}/rollback', [ImportRollbackController::class, 'rollbackImportEncours']);

        Route::post('dossiers/{id}/observation-greffe', [DossierController::class, 'observationGreffe']);
        Route::post('requettes/{id}/observation-greffe', [RequetteController::class, 'observationGreffe']);
        Route::post('dossiers/{id}/redirection-greffe-sglb', [DossierController::class, 'redirectionGreffeToSglb']);
        Route::post('requettes/{id}/redirection-greffe-sglb', [RequetteController::class, 'redirectionGreffeToSglb']);

        Route::get('/types-pjs', function () {
            return response()->json([
                'data' => \App\Models\TypePj::orderBy('id')->get()
            ]);
        });

        Route::post('/dossiers-requettes-greffe/server-side', [DossierController::class, 'dossiersRequettesGreffeServerSide']);
        Route::post('/dossiers-requettes-greffe/export', [DossierController::class, 'exportDossiersRequettesGreffe']);
        Route::get('/type-dossiers', [DossierController::class, 'getAllTypeDossier']);
        Route::get('choix-non-recours', [ChoixNonRecoursController::class, 'index']);
        // PDF الشهادة الضبطية par affaire (traitement séparé du ملتمس)
        Route::get('/dossiers/{dossier_id}/affaires/{affaire_id}/pdf-non-recours', [NonRecoursPdfController::class, 'generate']);
        Route::post('dossiers/{id}/retour-tribunal', [DossierController::class, 'retournerDossierTribunal']);

        Route::post('/dossiers-registre/server-side', [DossierController::class, 'registreTribunalServerSide']);
        Route::post('/dossiers-registre/export', [DossierController::class, 'exportRegistreTribunal']);
        Route::post('/dossiers-requettes-transferees-greffe/export', [DossierController::class, 'exportDossiersRequettesTransfereesGreffe']);
        Route::get('motifs-greffe', [MotifGreffeController::class, 'index']);
        Route::post('dossiers/received-tr/stats-export', [DossierController::class, 'exportStatsReceivedDossiersTr']);
        Route::get('/historiques-tr', [DossierController::class, 'historiqueTr']);






        /***************************Commision********************************** */
        Route::prefix('commission')->group(function () {
            Route::get('membres', [CommissionController::class, 'membres']);
            Route::get('candidats', [CommissionController::class, 'candidats']);
            Route::post('membres', [CommissionController::class, 'ajouterMembre']);
            Route::patch('membres/{membre}/toggle', [CommissionController::class, 'toggleActif']);
            Route::post('import', [CommissionController::class, 'importer']);
            Route::get('reunions', [CommissionController::class, 'reunions']);
            Route::post('reunions/{reunion}/distribuer', [CommissionController::class, 'distribuer']);
            Route::delete('reunions/{reunion}', [CommissionController::class, 'supprimerReunion']);
            Route::get('mes-dossiers', [CommissionController::class, 'mesDossiers']);
            Route::post('dossiers/{ligne}/lu', [CommissionController::class, 'marquerLu']);
            Route::get('dossiers/{ligne}', [CommissionController::class, 'dossierCommission']);
            Route::get('mes-dossiers/historique', [CommissionController::class, 'historiqueMembre']);
        });
    });
});
