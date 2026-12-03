<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (mision lotes-formulas-remitos, a1): la "firma" de cada movimiento de
 * stock por lote. Una fila por lote tocado, con la cantidad con signo y el deposito. Es lo que
 * permite la trazabilidad (de donde vino / a donde fue) y revertir una venta sobre los mismos
 * lotes. `motivo` distingue las filas que no son un movimiento comun: 'activacion' (saldo
 * inicial de "Sin identificar") y 'conciliacion' (ajuste nocturno). Sin foreign keys.
 */
class CreateStockMovementLotsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('stock_movement_lots')) {
            return;
        }

        Schema::create('stock_movement_lots', function (Blueprint $table) {
            $table->id();
            $table->integer('stock_movement_id')->nullable();
            $table->integer('article_lot_id')->nullable();
            $table->integer('address_id')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('motivo', 30)->nullable();
            $table->timestamps();

            $table->index('stock_movement_id', 'sml_sm_idx');
            $table->index('article_lot_id', 'sml_lot_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('stock_movement_lots');
    }
}
