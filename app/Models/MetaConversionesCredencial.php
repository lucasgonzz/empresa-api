<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Los secretos de la API de conversiones de Meta de una tienda (misión meta-campanas-agente, etapa E2, enmienda 17).
 *
 * Una fila por `online_configuration_id`. El token se guarda cifrado (cast `encrypted` = `Crypt::encryptString`, lo que
 * descifra tienda-api con la misma APP_KEY) y ni él ni el código de pruebas viajan jamás en una respuesta (`$hidden`).
 */
class MetaConversionesCredencial extends Model
{
    protected $table = 'meta_conversiones_credenciales';

    protected $guarded = [];

    /** Nunca se serializan. */
    protected $hidden = ['capi_token', 'test_event_code'];

    protected $casts = [
        'capi_token' => 'encrypted',
    ];

    /**
     * Sin relaciones que cargar (convención de los modelos de empresa).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
