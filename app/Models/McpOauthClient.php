<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cliente OAuth registrado por registro dinámico (DCR, RFC 7591): ChatGPT se registra solo la primera vez que alguien
 * pega la dirección del MCP (misión mcp-chatgpt-oauth, 14/12/2026).
 *
 * Es siempre un cliente público (sin secreto, autenticación `none`): su seguridad es PKCE S256 y la lista cerrada de
 * `redirect_uris` que McpOauthHelper valida al registrarlo.
 */
class McpOauthClient extends Model
{
    /** @var array<int, string> Campos que se pueden asignar en masa. */
    protected $fillable = ['client_id', 'client_name', 'redirect_uris', 'grant_types', 'last_used_at'];

    /** @var array<string, string> Conversiones: las direcciones viajan como JSON y las fechas como Carbon. */
    protected $casts = [
        'redirect_uris' => 'array',
        'last_used_at'  => 'datetime',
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

    /**
     * Los grants con los que se registró el cliente (se guardan separados por espacio).
     *
     * @return array<int, string>
     */
    public function grants_permitidos()
    {
        return array_values(array_filter(explode(' ', (string) $this->grant_types)));
    }
}
