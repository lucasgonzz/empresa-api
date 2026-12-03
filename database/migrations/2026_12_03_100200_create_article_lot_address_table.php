<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (mision lotes-formulas-remitos, a1): saldo de cada lote por deposito.
 *
 * `address_id` null = stock global (articulo que todavia no reparte por depositos). Misma
 * precision que `address_article.amount` (12,2) para que el invariante
 * "address_article = suma de lotes" sea exacto. Sin foreign keys.
 */
class CreateArticleLotAddressTable extends Migration
{
    /**
     * Crea la tabla si no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('article_lot_address')) {
            return;
        }

        Schema::create('article_lot_address', function (Blueprint $table) {
            $table->id();
            $table->integer('article_lot_id')->nullable();
            $table->integer('address_id')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();

            $table->index(['article_lot_id', 'address_id'], 'alad_lot_addr_idx');
            $table->index('address_id', 'alad_addr_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('article_lot_address');
    }
}
