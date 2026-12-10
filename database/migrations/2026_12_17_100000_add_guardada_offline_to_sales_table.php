<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de "venta guardada en el equipo y subida después" (misión ventas-offline-ante-errores,
 * 10/12/2026).
 *
 * - `sales.guardada_offline`: boolean, NOT NULL, default 0. Vale 1 sólo cuando la venta se CREÓ por
 *   una subida desde el equipo (`POST /sale` con `offline_uuid` + `venta_offline`). El POST online
 *   también manda `offline_uuid`, por eso éste solo no distingue.
 * - `sales.sincronizada_offline_at`: timestamp nullable, el momento en que el servidor la creó por
 *   esa subida. Las ventas anteriores a esta migración quedan en 0 / NULL (no hay de dónde saberlo).
 * - Sin foreign keys y sin índice (por ahora no se filtra por estas columnas).
 *
 * 🔴 El deploy sube los archivos ANTES de migrar: el código que escribe las columnas pasa por
 * `GuardadaOfflineEsquemaHelper`, que las omite mientras no existan.
 *
 * Re-ejecutable: cada columna se agrega sólo si falta.
 */
class AddGuardadaOfflineToSalesTable extends Migration
{
    /**
     * Agrega las dos columnas, cada una sólo si falta.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('sales', 'guardada_offline')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->boolean('guardada_offline')->default(0);
            });
        }

        if (!Schema::hasColumn('sales', 'sincronizada_offline_at')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->timestamp('sincronizada_offline_at')->nullable();
            });
        }
    }

    /**
     * Saca las dos columnas, cada una sólo si está.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('sales', 'sincronizada_offline_at')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('sincronizada_offline_at');
            });
        }

        if (Schema::hasColumn('sales', 'guardada_offline')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('guardada_offline');
            });
        }
    }
}
