<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la opción por negocio "artículo cuyos precios escritos en Personalizado reciben el descuento
 * del medio de pago". Guarda el id del artículo elegido por el dueño; null = opción apagada.
 * Sin clave foránea ni índice: sólo se lee desde la fila del dueño.
 */
class AddCustomPricePaymentDiscountArticleIdToUsersTable extends Migration
{
    /** Los negocios existentes y nuevos quedan apagados (null) al migrar. */
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            // Verificar la columna permite reintentar después de una migración parcial.
            if (!Schema::hasColumn('users', 'custom_price_payment_discount_article_id')) {
                $table->unsignedBigInteger('custom_price_payment_discount_article_id')->nullable()->default(null);
            }
        });
    }

    /** Retira la columna al revertir la migración. */
    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'custom_price_payment_discount_article_id')) {
                $table->dropColumn('custom_price_payment_discount_article_id');
            }
        });
    }
}
