<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una clave de acceso de solo lectura a los datos del comercio (mision api-datos-tableros, f2).
 *
 * Es del COMERCIO (`user_id` = dueño). En la base solo esta el sha256 de la clave: el texto en claro viaja una
 * unica vez, en el 201 de la creacion.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $created_by_user_id
 * @property string $name
 * @property string $token_prefix
 * @property array $scopes
 * @property \Carbon\Carbon|null $revoked_at
 */
class DataApiKey extends Model
{
    protected $guarded = [];

    /**
     * El hash nunca sale en una respuesta, ni en toArray() ni en toJson().
     *
     * @var array
     */
    protected $hidden = ['token_hash'];

    protected $casts = [
        'scopes' => 'array',
    ];

    protected $dates = ['last_used_at', 'revoked_at'];

    /**
     * Sin relaciones que cargar: el scope existe por la convencion del repo (`fullModel` lo llama).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
