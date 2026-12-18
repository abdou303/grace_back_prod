<?
//Code pour selectionner les roles : (tinker)

// Remplacez 'App\Models\Role' par le chemin exact de votre modèle Role si différent
$roles = App\Models\Role::all();

// Affiche les rôles récupérés
$roles;

/*********************************************************/




DB::table('roles')->insert([
   'id'=>4,
    'libelle' => 'TR-PARQUET',
    'active' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);



DB::table('roles')->insert([
   'id'=>5,
    'libelle' => 'TR-GREFFE',
    'active' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);



DB::table('roles')->insert([
   'id'=>6,
    'libelle' => 'DAPG-GRACES',
    'active' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);


DB::table('roles')->insert([
   'id'=>7,
    'libelle' => 'DAPG-LC',
    'active' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

//code du seeder : 

public function run(): void
    {
        // 1. Activer l'insertion d'identité (spécifique à SQL Server)
        DB::statement('SET IDENTITY_INSERT roles ON');

        $roles = [
            ['id' => 4, 'libelle' => 'TR-PARQUET', 'active' => true],
            ['id' => 5, 'libelle' => 'TR-GREFFE', 'active' => true],
            ['id' => 6, 'libelle' => 'DAPG-GRACES', 'active' => true],
            ['id' => 7, 'libelle' => 'DAPG-LC', 'active' => true],
        ];

        foreach ($roles as $roleData) {
            // Utiliser forceCreate pour insérer l'ID explicitement
            Role::forceCreate($roleData);
        }

        // 2. Désactiver l'insertion d'identité
        DB::statement('SET IDENTITY_INSERT roles OFF');
    }

php artisan db:seed --class=RoleSeeder

php artisan db:seed --class=UserSeeder

php artisan make:migration add_fields_to_requettes_table

App\Models\Pj::query()->delete();
App\Models\Affaire::query()->delete();
App\Models\Requette::query()->delete();
App\Models\Dossier::query()->delete();


DB::statement("DBCC CHECKIDENT ('dossiers', RESEED, 0)");



/********************* 26/03/2026 ***************************/
DB::table('roles')->max('id');
DB::statement("DBCC CHECKIDENT ('roles', RESEED, 7)");
DB::table('roles')->insert([
    'libelle' => 'DAPG-BO',
    'active' => 1
]);

DB::table('roles')->insert([
    'libelle' => 'TR-LC',
    'active' => 1
]);

/***************************08/05/2026************************/
DB::unprepared(" SET IDENTITY_INSERT [dbo].[statut_requettes] ON; INSERT INTO [dbo].[statut_requettes] (id, libelle, code, active, created_at, updated_at) VALUES (5, N'لازال رائجا', 'EN-COURS', 1, GETDATE(), GETDATE()); SET IDENTITY_INSERT [dbo].[statut_requettes] OFF; ");

/**********************************************************************/
$data = [
    ['code' => 'DAPG-GET-DEMANDE', 'libelle' => 'تحميل الطلب', 'niveau' => 'DAPG'],
    ['code' => 'DAPG-ENVOYER-DEMANDE', 'libelle' => 'إرسال الطلب للنيابة العامة', 'niveau' => 'DAPG'],
    ['code' => 'DAPG-EDIT-INFOS-DOSSIER', 'libelle' => 'تعديل معلومات الملف', 'niveau' => 'DAPG'],
    ['code' => 'DAPG-JOINT-D-SP-DOSSIER', 'libelle' => 'إرفاق الطلب او الحالة الجنائية', 'niveau' => 'DAPG'],
    ['code' => 'TR-CONSULTER-REQUETTE', 'libelle' => 'الاطلاع على الاجراء', 'niveau' => 'TR'],
    ['code' => 'TR-TRAITER-REQUETTE', 'libelle' => 'معالجة الاجراء', 'niveau' => 'TR'],
    ['code' => 'TR-ENVOI-TO-GREFFE', 'libelle' => 'الاحالة على الرئاسة', 'niveau' => 'TR'],
    ['code' => 'TR-TRAITE-PAR-GREFFE', 'libelle' => 'أنجز من طرف الرئاسة', 'niveau' => 'TR'],
    ['code' => 'TR-ENVOI-TO-PARQUET', 'libelle' => 'الاحالة على ممثل النيابة العامة', 'niveau' => 'TR'],
    ['code' => 'TR-TRAITE-PAR-PARQUET', 'libelle' => 'أنجز من طرف ممثل النيابة العامة', 'niveau' => 'TR'],
    ['code' => 'TR-TERMINER-REQUETTE', 'libelle' => 'إتمام الاجراء', 'niveau' => 'TR'],
    ['code' => 'TR-OPEN-DEMANDE', 'libelle' => 'فتح الطلب', 'niveau' => 'TR'],
    ['code' => 'TR-TERMINER-DOSSIER', 'libelle' => 'اتمام الملف', 'niveau' => 'TR'],
    ['code' => 'TR-TERMINER-ET-ENVOYER-DOSSIER', 'libelle' => 'إتمام وإرسال الملف', 'niveau' => 'TR'],
    ['code' => 'DAPG-RECEVOIR-DOSSIER', 'libelle' => 'استلام الملف/ الاجراء', 'niveau' => 'DAPG'],
    ['code' => 'TR-EDIT-INFOS-DOSSIER', 'libelle' => 'تعديل معلومات الملف', 'niveau' => 'TR']
];

DB::table('operations')->insert(array_map(fn($row) => array_merge($row, ['created_at' => now(), 'updated_at' => now()]), $data));
/**********************************************************************/
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (9, N'نسخة تنازل أو صلح', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (10, N'نسخة من شهادة دراسية أو دبلوم', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (11, N'نسخة من وصل الأداء', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (12, N'نسخة من تقرير طبي', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (13, N'نسخة من شهادة إدارية', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
DB::unprepared("
    SET IDENTITY_INSERT typespjs ON;
    INSERT INTO typespjs (id, libelle, active, created_at, updated_at) 
    VALUES (99, N'آخر', 1, GETDATE(), GETDATE());
    SET IDENTITY_INSERT typespjs OFF;
");
/***************************************************************************************/
APP_LOCATION=office

upload_max_filesize = 128M
post_max_size = 128M
php artisan jwt:secret
/***************************************************************************************/



DB::unprepared(" SET IDENTITY_INSERT typespjs ON; INSERT INTO typespjs (id, libelle, active, created_at, updated_at) VALUES (14, N'نسخة من المراسلة', 1, GETDATE(), GETDATE()); SET IDENTITY_INSERT typespjs OFF; ");
/*****************************************************************************************************/

$updates = [
    1  => ['active_dapg' => 0, 'active_tr' => 0],
    2  => ['active_dapg' => 0, 'active_tr' => 0],
    3  => ['active_dapg' => 0, 'active_tr' => 0],
    4  => ['active_dapg' => 1, 'active_tr' => 1],
    5  => ['active_dapg' => 0, 'active_tr' => 0],
    6  => ['active_dapg' => 0, 'active_tr' => 0],
    7  => ['active_dapg' => 0, 'active_tr' => 1],
    8  => ['active_dapg' => 0, 'active_tr' => 1],
    9  => ['active_dapg' => 1, 'active_tr' => 1],
    10 => ['active_dapg' => 1, 'active_tr' => 1],
    11 => ['active_dapg' => 1, 'active_tr' => 1],
    12 => ['active_dapg' => 1, 'active_tr' => 1],
    13 => ['active_dapg' => 1, 'active_tr' => 1],
    14 => ['active_dapg' => 0, 'active_tr' => 0],
    99 => ['active_dapg' => 1, 'active_tr' => 1],
];

foreach ($updates as $id => $values) {
    \App\Models\TypePj::where('id', $id)->update($values);
}
/******************************************************** */
JWT_TTL=60
JWT_REFRESH_TTL=43200

/************************************************************* */
\App\Models\Occasion::insert([
    ['libelle' => 'مناسبة ذكرى 11 يناير الخالدة', 'id_dapg' => 2, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد المولد النبوي الشريف', 'id_dapg' => 3, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد العرش المجيد', 'id_dapg' => 4, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة ذكرى ثورة الملك والشعب المجيدة', 'id_dapg' => 5, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد الشباب السعيد', 'id_dapg' => 6, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد الفطر السعيد', 'id_dapg' => 7, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد الأضحى المبارك', 'id_dapg' => 8, 'created_at' => now(), 'updated_at' => now()],
    ['libelle' => 'مناسبة عيد الوحدة', 'id_dapg' => 11, 'created_at' => now(), 'updated_at' => now()],
]);

/***************************************************************** */
DB::transaction(function () {
    App\Models\Tribunal::whereIn('libelle', [
        'محكمة الإستئناف بتارودانت',
        'المحكمة الابتدائية بأولاد تايمة',
        'المحكمة الابتدائية ببوجدور',
    ])->where('id', '>', 9999)->delete();

    App\Models\Ca::where('id', 10001)->delete();

    $maxCa = DB::table('cas')->max('id');
    DB::statement("DBCC CHECKIDENT ('cas', RESEED, $maxCa)");

    $maxT = DB::table('tribunaux')->max('id');
    DB::statement("DBCC CHECKIDENT ('tribunaux', RESEED, $maxT)");

    $ca = App\Models\Ca::forceCreate([
        'libelle'       => 'محكمة الإستئناف بتارودانت',
        'libelle_small' => 'تارودانت',
        'active'        => 1,
    ]);

    App\Models\Tribunal::forceCreate([
        'libelle'       => 'محكمة الإستئناف بتارودانت',
        'libelle_fr'    => "Cour d'appel de Taroudanet",
        'type_tribunal' => 'C',
        'ordre'         => 0,
        'ca_id'         => $ca->id,
    ]);

    App\Models\Tribunal::forceCreate([
        'libelle'       => 'المحكمة الابتدائية بأولاد تايمة',
        'libelle_fr'    => 'le TPI de Ouled Taima',
        'type_tribunal' => 'T',
        'ordre'         => 0,
        'ca_id'         => $ca->id,
    ]);

    App\Models\Tribunal::forceCreate([
        'libelle'       => 'المحكمة الابتدائية ببوجدور',
        'libelle_fr'    => 'le TPI de Boujdour',
        'type_tribunal' => 'T',
        'ordre'         => 0,
        'ca_id'         => 9,
    ]);

    return [
        'ca_id'        => $ca->id,
        'tribunaux'    => App\Models\Tribunal::where('id', '>', $maxT)->pluck('id'),
    ];
});
/***************************************************** */
DB::transaction(function () {
    $caId = App\Models\Ca::where('libelle_small', 'تارودانت')->value('id');

    $query = App\Models\Tribunal::where('type_tribunal', 'T')
        ->where(function ($q) {
            $q->where('libelle', 'like', '%طاطا%')
              ->orWhere('libelle', 'like', '%تارودانت%');
        });

    $ids = $query->pluck('id');
    $updated = $query->update(['ca_id' => $caId]);

    return [
        'ca_id'   => $caId,
        'ids'     => $ids,
        'updated' => $updated,
    ];
});
/***************************************************** */
App\Models\Tribunal::where('type_tribunal', 'C')
    ->where('libelle', 'like', '%تارود%')
    ->get(['id', 'libelle', 'ca_id']);
/***************************************************** */

foreach ([
    'نهائي',
    'غير مطعون فيه',
    'مطعون فيه',
    'رفض طلب النقض',
    'النقض و الاحالة',
    'غيابي',
] as $libelle) {
    \App\Models\ChoixNonRecours::firstOrCreate(
        ['libelle' => $libelle],
        ['active' => true]
    );
}

\App\Models\ChoixNonRecours::orderBy('id')->get(['id', 'libelle', 'active']);

/********************************************************************** */

DB::transaction(function () {
    DB::unprepared('SET IDENTITY_INSERT occasions ON');

    DB::table('occasions')->insert([
        'id'         => 9,
        'libelle'    => 'عفو ملكي سام',
        'id_dapg'    => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::unprepared('SET IDENTITY_INSERT occasions OFF');
});

/***************************************************** */
use App\Models\MotifGreffe;

foreach ([
    ['code' => 'AUTRE',   'libelle' => 'سبب آخر'],
    ['code' => 'MOTIF-1', 'libelle' => 'الملف رائج'],
    ['code' => 'MOTIF-2', 'libelle' => 'الملف بالحفظ'],
] as $m) {
    MotifGreffe::updateOrCreate(['code' => $m['code']], ['libelle' => $m['libelle']]);
}

MotifGreffe::orderBy('id')->get(['id', 'code', 'libelle']);

/***********************03/12/2026************************************** */
DB::table('operations')->where('code', 'DAPG-GET-DEMANDE')->update(['libelle' => 'استيراد الطلب أو الاجراء', 'updated_at' => now()]);
DB::table('operations')->where('code', 'DAPG-JOINT-D-SP-DOSSIER')->update(['libelle' => 'إرفاق الطلب او الحالة الجنائية أو المراسلة', 'updated_at' => now()]);
DB::table('operations')->insert([
    ['code' => 'TR-REFORWARD-GREFFE-TO-SG', 'niveau' => 'TR', 'libelle' => 'الإرجاع من الرئاسة الى شعبة العفو', 'created_at' => now(), 'updated_at' => now()],
    ['code' => 'TR-DIFFICULTE-GREFFE', 'niveau' => 'TR', 'libelle' => 'تعذر الإنجاز في الآن من طرف الرئاسة', 'created_at' => now(), 'updated_at' => now()],
    ['code' => 'DAPG-TR-REMETTRE-DAPG-TO-TR', 'niveau' => 'DAPG:TR', 'libelle' => 'الإرجاع من الوزارة الى شعبة العفو', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('operations')->updateOrInsert(['code' => 'TR-DELETE-PJ'], ['niveau' => 'TR', 'libelle' => 'حذف المرفق', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('operations')->updateOrInsert(['code' => 'TR-GREFFE-DELETE-PJ'], ['niveau' => 'TR', 'libelle' => 'حذف المرفق من طرف الرئاسة', 'created_at' => now(), 'updated_at' => now()]);
DB::table('operations')->insert([
        ['code' => 'TR-AJOUTER-AFFAIRE', 'niveau' => 'TR', 'libelle' => 'إضافة قضية', 'created_at' => now(), 'updated_at' => now()],
    ['code' => 'TR-EDITER-AFFAIRE', 'niveau' => 'TR', 'libelle' => 'تعديل قضية', 'created_at' => now(), 'updated_at' => now()],
    ['code' => 'TR-CUMULER-DOSSIER', 'niveau' => 'TR', 'libelle' => 'ضم الملف', 'created_at' => now(), 'updated_at' => now()],
    ['code' => 'TR-ANNULER-CUMULER-DOSSIER', 'niveau' => 'TR', 'libelle' => 'إلغاء ضم الملف', 'created_at' => now(), 'updated_at' => now()],
]);
DB::table('operations')->insert(['code' => 'TR-DELETE-AFFAIRE', 'niveau' => 'TR', 'libelle' => 'حذف قضية', 'created_at' => now(), 'updated_at' => now()]);
DB::table('operations')->insert(['code' => 'TR-ANNULER-ANTECEDENT', 'niveau' => 'TR', 'libelle' => 'إلغاء الضم', 'created_at' => now(), 'updated_at' => now()]);
/**************************************************************************** */
DB::table('operations')->insert(['code' => 'DAPG-RETOURNER-REQUETTE', 'niveau' => 'DAPG:TR', 'libelle' => 'إرجاع الاجراء إلى المحكمة', 'created_at' => now(), 'updated_at' => now()]);