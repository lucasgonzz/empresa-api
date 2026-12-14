<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * La conexión de UNA persona con ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026): lo que se administra desde la tarjeta
 * de ChatGPT del modal de configuración del asistente.
 *
 * Vive aparte de los tokens a propósito: ChatGPT vuelve a autorizar solo (refresh vencido, «Actualizar» del plugin) y si el
 * permiso «Puede importar Excel» colgara de una familia de tokens se apagaría en silencio.
 */
class McpOauthConexion extends Model
{
    /** @var string Nombre de la tabla (el plural en castellano no lo infiere Eloquent). */
    protected $table = 'mcp_oauth_conexiones';

    /** @var array<int, string> Campos que se pueden asignar en masa. */
    protected $fillable = ['user_id', 'owner_id', 'puede_importar_excel', 'conectada_at', 'ultimo_uso_at'];

    /** @var array<string, string> Conversiones de tipos. */
    protected $casts = [
        'puede_importar_excel' => 'boolean',
        'conectada_at'         => 'datetime',
        'ultimo_uso_at'        => 'datetime',
    ];

    /**
     * Gancho de carga de relaciones del repo (este modelo no expone ninguna).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query)
    {
    }
}
