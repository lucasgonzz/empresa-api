<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Código de autorización de OAuth (un solo uso, 5 minutos): lo emite el consentimiento cuando la persona toca «Permitir»
 * y ChatGPT lo canjea por el par de tokens (misión mcp-chatgpt-oauth, 14/12/2026).
 *
 * 🔴 En la base queda SÓLO el sha256 del código (`code_hash`); el texto existe únicamente en la redirección a ChatGPT.
 */
class McpOauthCode extends Model
{
    /** @var array<int, string> Campos que se pueden asignar en masa. */
    protected $fillable = [
        'code_hash', 'client_id', 'user_id', 'owner_id', 'redirect_uri', 'code_challenge', 'scope', 'resource',
        'expires_at', 'used_at',
    ];

    /** @var array<string, string> Las fechas como Carbon. */
    protected $casts = [
        'expires_at' => 'datetime',
        'used_at'    => 'datetime',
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
