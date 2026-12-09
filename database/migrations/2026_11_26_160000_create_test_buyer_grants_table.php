<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autorizaciones (grants) del comprador de prueba de la tienda (misión tiendas-comprador-prueba, 26/11/2026).
 *
 * Cada fila autoriza de forma explícita, acotada y revocable a UN comprador sintético de UN comercio. La
 * lógica la consume tienda-api: en cada request, el comprador de prueba sólo opera si tiene un grant vigente
 * (sin `revoked_at`, con `expires_at` en el futuro y `owner_id` igual al comercio del comprador).
 *
 * - `owner_id` es el comercio (`users.id`). Se llama `owner_id` y no `user_id` porque
 *   `EsquemaDeDatosIaHelper` expone al asistente toda tabla con `user_id`, y esta no debe exponerse.
 * - Sin claves foráneas ni índices unique (regla de migraciones del proyecto): la integridad la cuida la
 *   aplicación. Índices simples con nombre corto.
 *
 * Aditiva e idempotente: si la tabla ya existe, `up()` no hace nada.
 */
class CreateTestBuyerGrantsTable extends Migration
{
    /**
     * Crea la tabla `test_buyer_grants` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        // Guarda de idempotencia: correr la migración dos veces no rompe.
        if (Schema::hasTable('test_buyer_grants')) {
            return;
        }

        Schema::create('test_buyer_grants', function (Blueprint $table) {
            $table->bigIncrements('id');

            // Comercio al que pertenece el comprador de prueba (users.id, sin FK).
            $table->unsignedBigInteger('owner_id')->default(0);

            // Comprador sintético autorizado (buyers.id, sin FK).
            $table->unsignedBigInteger('buyer_id')->default(0);

            // Quién autorizó el acceso (texto libre acotado, nunca un secreto).
            $table->string('authorized_by', 80);

            // Motivo de la autorización.
            $table->string('reason', 255);

            // Vencimiento de la autorización; pasado este momento el grant deja de ser vigente.
            $table->timestamp('expires_at')->nullable();

            // Revocación: cuándo, quién y por qué. Un grant revocado nunca vuelve a ser vigente.
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_by', 80)->nullable();
            $table->string('revoke_reason', 255)->nullable();

            // Último uso del acceso (para auditar y detectar accesos olvidados).
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();

            // Índices simples y de nombre corto para buscar por comercio y por comprador.
            $table->index('owner_id', 'tbg_owner_idx');
            $table->index('buyer_id', 'tbg_buyer_idx');
        });
    }

    /**
     * Revierte la migración eliminando la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('test_buyer_grants');
    }
}
