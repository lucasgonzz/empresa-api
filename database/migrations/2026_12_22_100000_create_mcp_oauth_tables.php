<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas del servidor OAuth con el que ChatGPT se conecta al MCP de empresa (misión mcp-chatgpt-oauth, 14/12/2026).
 *
 * - `mcp_oauth_clients`: los clientes registrados por DCR (ChatGPT se registra solo).
 * - `mcp_oauth_codes`: códigos de autorización de un solo uso (sólo el sha256).
 * - `mcp_oauth_tokens`: pares access/refresh (sólo sha256), agrupados por `family` para poder revocar una familia entera.
 * - `mcp_oauth_conexiones`: una fila por persona con lo que se administra desde la tarjeta de ChatGPT (permiso de Excel,
 *   desde cuándo está conectada y último uso). Vive aparte de los tokens porque ChatGPT vuelve a autorizar solo y el
 *   permiso no tiene que apagarse en silencio.
 *
 * Sin claves foráneas, índices de nombre corto y columnas string acotadas (reglas de migraciones del repo).
 * Todas las tablas son nuevas: tienda-api (misma base) no las conoce.
 */
class CreateMcpOauthTables extends Migration
{
    /**
     * Crea las cuatro tablas (cada una sólo si no existe, por si la migración se re-corre a mano).
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('mcp_oauth_clients')) {

            Schema::create('mcp_oauth_clients', function (Blueprint $table) {
                $table->id();
                $table->string('client_id', 60)->index('mcpoc_client_idx');
                $table->string('client_name', 120)->nullable();
                $table->text('redirect_uris');
                $table->string('grant_types', 120)->default('authorization_code refresh_token');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('mcp_oauth_codes')) {

            Schema::create('mcp_oauth_codes', function (Blueprint $table) {
                $table->id();
                $table->char('code_hash', 64)->index('mcpocd_hash_idx');
                $table->string('client_id', 60);
                $table->unsignedBigInteger('user_id')->index('mcpocd_user_idx');
                $table->unsignedBigInteger('owner_id')->default(0);
                $table->string('redirect_uri', 500);
                $table->string('code_challenge', 128);
                $table->string('scope', 120)->default('mcp');
                $table->string('resource', 255);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('mcp_oauth_tokens')) {

            Schema::create('mcp_oauth_tokens', function (Blueprint $table) {
                $table->id();
                $table->char('access_hash', 64)->index('mcpot_access_idx');
                $table->char('refresh_hash', 64)->nullable()->index('mcpot_refresh_idx');
                $table->char('family', 32)->index('mcpot_family_idx');
                $table->unsignedBigInteger('code_id')->nullable();
                $table->string('client_id', 60);
                $table->unsignedBigInteger('user_id')->index('mcpot_user_idx');
                $table->unsignedBigInteger('owner_id')->default(0);
                $table->string('scope', 120)->default('mcp');
                $table->string('resource', 255);
                $table->timestamp('access_expires_at')->nullable();
                $table->timestamp('refresh_expires_at')->nullable();
                // Cuándo se canjeó este refresh por uno nuevo (rotación). Aparte de `revoked_at` porque el access del par viejo
                // sigue sirviendo hasta vencer; reusar un refresh ya rotado es la señal de robo que revoca la familia.
                $table->timestamp('refresh_used_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('mcp_oauth_conexiones')) {

            Schema::create('mcp_oauth_conexiones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index('mcpcx_user_idx');
                $table->unsignedBigInteger('owner_id')->default(0);
                $table->boolean('puede_importar_excel')->default(false);
                $table->timestamp('conectada_at')->nullable();
                $table->timestamp('ultimo_uso_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Borra las cuatro tablas.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('mcp_oauth_conexiones');
        Schema::dropIfExists('mcp_oauth_tokens');
        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
}
