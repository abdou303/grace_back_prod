<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionMembre extends Model
{
    protected $table = 'commission_membres';
    protected $fillable = ['user_id', 'typedossier_id', 'actif'];
    protected $casts = [
        'typedossier_id' => 'integer',
        'actif' => 'boolean'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
