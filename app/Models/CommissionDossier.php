<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionDossier extends Model
{
    protected $table = 'commission_dossiers';
    protected $fillable = ['reunion_id', 'dossier_id', 'user_id', 'ordre', 'lu_at'];
    protected $casts = [
        'reunion_id' => 'integer',
        'dossier_id' => 'integer',
        'user_id'    => 'integer',
        'ordre'      => 'integer',
    ];

    public function reunion()
    {
        return $this->belongsTo(CommissionReunion::class, 'reunion_id');
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
