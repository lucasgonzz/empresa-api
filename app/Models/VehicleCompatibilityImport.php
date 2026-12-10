<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Estado persistido de una carga de compatibilidades desde Excel. */
class VehicleCompatibilityImport extends Model
{
    protected $fillable = ['user_id', 'auth_user_id', 'file_path', 'status', 'processed', 'imported', 'errors', 'kind', 'mode'];

    protected $hidden = ['user_id', 'auth_user_id', 'file_path'];

    protected $casts = [
        'user_id' => 'integer',
        'auth_user_id' => 'integer',
        'processed' => 'integer',
        'imported' => 'integer',
        'errors' => 'array',
    ];

    /**
     * Mantiene la consulta base, que no necesita relaciones precargadas.
     * @param Builder $query
     * @return Builder
     */
    public function scopeWithAll(Builder $query): Builder
    {
        return $query;
    }
}
