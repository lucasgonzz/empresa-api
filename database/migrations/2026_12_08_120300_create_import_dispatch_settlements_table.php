<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3): liquidacion del despacho (la nacionalizacion de la mercaderia).
 * Una fila viva por despacho liquidado; deshacer la liquidacion la borra. Sin foreign keys. Idempotente.
 */
class CreateImportDispatchSettlementsTable extends Migration
{
    /**
     * Crea la tabla si todavia no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('import_dispatch_settlements')) {
            return;
        }

        Schema::create('import_dispatch_settlements', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('import_dispatch_id')->nullable();
            $table->date('settled_at')->nullable();
            // Costo total puesto en pesos (FOB + gastos).
            $table->decimal('total_cost', 18, 2)->default(0);
            $table->timestamps();

            $table->index('import_dispatch_id', 'idisp_set_disp_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('import_dispatch_settlements');
    }
}
