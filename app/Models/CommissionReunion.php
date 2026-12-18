<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionReunion extends Model
{
    protected $table = 'commission_reunions';
    protected $fillable = [
        'typedossier_id',
        'date_reunion',
        'distribuee',
        'date_distribution',
        'rapport_import',
        'created_by',
        'distribue_by',
    ];
    protected $casts = [
        'typedossier_id' => 'integer', // ← AJOUT

        'distribuee'     => 'boolean',
        'rapport_import' => 'array',
    ];

    public function dossiers()
    {
        return $this->hasMany(CommissionDossier::class, 'reunion_id');
    }

    public function createur()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
