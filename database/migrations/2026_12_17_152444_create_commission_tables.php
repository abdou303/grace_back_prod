<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rôle COMMISSION avec un id FIXE (11), identique sur toutes les bases
        $existant = DB::table('roles')->where('id', 11)->first();

        if ($existant && $existant->libelle !== 'COMMISSION') {
            throw new \RuntimeException(
                "roles.id = 11 est déjà utilisé par le rôle « {$existant->libelle} ». Choisir un autre id pour COMMISSION."
            );
        }

        if (!$existant) {
            DB::unprepared('SET IDENTITY_INSERT roles ON');
            try {
                DB::table('roles')->insert([
                    'id'         => 11,
                    'libelle'    => 'COMMISSION',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } finally {
                DB::unprepared('SET IDENTITY_INSERT roles OFF');
            }
        }

        Schema::create('commission_membres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->tinyInteger('typedossier_id'); // 1 = العفو | 2 = الافراج المقيد بشروط
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'typedossier_id']);
        });

        Schema::create('commission_reunions', function (Blueprint $table) {
            $table->id();
            $table->tinyInteger('typedossier_id');
            $table->date('date_reunion');
            $table->boolean('distribuee')->default(false);
            $table->dateTime('date_distribution')->nullable();
            $table->json('rapport_import')->nullable(); // résumé + liste des rejets
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('distribue_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('commission_dossiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reunion_id')->constrained('commission_reunions');
            $table->foreignId('dossier_id')->constrained('dossiers');
            $table->foreignId('user_id')->nullable()->constrained('users'); // rempli au moment de « توزيع »
            $table->integer('ordre')->nullable();
            $table->dateTime('lu_at')->nullable();
            $table->timestamps();
            $table->unique(['reunion_id', 'dossier_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_dossiers');
        Schema::dropIfExists('commission_reunions');
        Schema::dropIfExists('commission_membres');
        DB::table('roles')->where('libelle', 'COMMISSION')->delete();
    }
};
