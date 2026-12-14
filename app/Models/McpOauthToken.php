<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Par access + refresh token de OAuth de una persona (misión mcp-chatgpt-oauth, 14/12/2026).
 *
 * 🔴 En la base quedan SÓLO los sha256 (`access_hash`, `refresh_hash`). Los tokens se agrupan por `family`: reusar un código
 * o un refresh ya rotado revoca la familia entera.
 *
 * Además hace de «access token» de Sanctum para el usuario autenticado por OAuth: {@see can()} y {@see cant()} son lo que
 * `HasApiTokens::tokenCan()` le pregunta, y así McpController::rechazo_por_habilidad() queda igual para los dos tipos de clave.
 */
class McpOauthToken extends Model
{
    /** @var array<int, string> Campos que se pueden asignar en masa. */
    protected $fillable = [
        'access_hash', 'refresh_hash', 'family', 'code_id', 'client_id', 'user_id', 'owner_id', 'scope', 'resource',
        'access_expires_at', 'refresh_expires_at', 'refresh_used_at', 'revoked_at', 'last_used_at',
    ];

    /** @var array<string, string> Las fechas como Carbon. */
    protected $casts = [
        'access_expires_at'  => 'datetime',
        'refresh_expires_at' => 'datetime',
        'refresh_used_at'    => 'datetime',
        'revoked_at'         => 'datetime',
        'last_used_at'       => 'datetime',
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
     * Si el token tiene la habilidad pedida: sólo `mcp`, y sólo si el scope otorgado la trae. Nunca `*`.
     *
     * @param  string  $ability  Habilidad que se pregunta (la API de Sanctum).
     * @return bool
     */
    public function can($ability)
    {
        $scopes = preg_split('/\s+/', trim((string) $this->scope), -1, PREG_SPLIT_NO_EMPTY);

        return $ability === 'mcp' && in_array('mcp', $scopes, true);
    }

    /**
     * Lo contrario de {@see can()} (la otra mitad de la API de Sanctum).
     *
     * @param  string  $ability
     * @return bool
     */
    public function cant($ability)
    {
        return !$this->can($ability);
    }
}
