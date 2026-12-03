<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (mision lotes-formulas-remitos, a1): la tabla de lotes.
 *
 * Un lote es una partida de un articulo con codigo y (opcionalmente) fecha de vencimiento. El
 * saldo por deposito vive en `article_lot_address`. `is_unidentified` marca el lote especial
 * "Sin identificar" (stock anterior a la activacion o sin lote asignado): hay uno por articulo.
 * Sin foreign keys (regla del proyecto): las columnas *_id son enteros sueltos.
 */
class CreateArticleLotsTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('article_lots')) {
            return;
        }

        Schema::create('article_lots', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->nullable();
            $table->integer('article_id')->nullable();
            // Codigo del lote (el que figura en el envase o en el remito del proveedor).
            $table->string('code', 60)->nullable();
            $table->date('expiration_date')->nullable();
            $table->date('production_date')->nullable();
            $table->decimal('cost', 18, 4)->nullable();
            $table->integer('provider_id')->nullable();
            $table->integer('provider_order_id')->nullable();
            // Tanda de produccion que lo genero (lo usa a2).
            $table->integer('production_batch_id')->nullable();
            $table->tinyInteger('is_unidentified')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['article_id', 'code'], 'alot_art_code_idx');
            $table->index(['user_id', 'expiration_date'], 'alot_user_exp_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('article_lots');
    }
}
