<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoría del comprador de prueba de la tienda (misión tiendas-comprador-prueba, 26/11/2026).
 *
 * Registro de sólo inserción de lo que pasa con cada acceso de prueba: autorización, uso, denegación y
 * revocación (el campo `event` lo fija tienda-api). Nunca guarda secretos: ni contraseñas ni tokens, sólo
 * identificadores, un detalle corto, IP y user agent.
 *
 * - Sólo lleva `created_at` (no `updated_at`): un evento de auditoría no se modifica.
 * - `owner_id` y no `user_id` por lo mismo que `test_buyer_grants` (`EsquemaDeDatosIaHelper`).
 * - Sin claves foráneas ni unique; las columnas de relación son nulables porque un intento denegado puede
 *   no tener grant ni comprador identificado.
 *
 * Aditiva e idempotente: si la tabla ya existe, `up()` no hace nada.
 */
class CreateTestBuyerAuditEventsTable extends Migration
{
    /**
     * Crea la tabla `test_buyer_audit_events` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        // Guarda de idempotencia: correr la migración dos veces no rompe.
        if (Schema::hasTable('test_buyer_audit_events')) {
            return;
        }

        Schema::create('test_buyer_audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');

            // Grant involucrado (test_buyer_grants.id, sin FK); nulo si no había uno.
            $table->unsignedBigInteger('grant_id')->nullable();

            // Comercio involucrado (users.id, sin FK).
            $table->unsignedBigInteger('owner_id')->nullable();

            // Comprador involucrado (buyers.id, sin FK).
            $table->unsignedBigInteger('buyer_id')->nullable();

            // Tipo de evento (autorizado, usado, denegado, revocado...).
            $table->string('event', 40);

            // Detalle corto, sin secretos.
            $table->string('detail', 255)->nullable();

            // Origen de la request (45 caracteres alcanzan para IPv6).
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            // Sólo fecha de creación: la auditoría no se edita.
            $table->timestamp('created_at')->nullable();

            // Índices simples y de nombre corto.
            $table->index('grant_id', 'tbae_grant_idx');
            $table->index('owner_id', 'tbae_owner_idx');
        });
    }

    /**
     * Revierte la migración eliminando la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('test_buyer_audit_events');
    }
}
