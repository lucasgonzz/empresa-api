<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pasa las cantidades de las compras a decimal(12,2), igual que el stock.
 *
 * Antes `article_provider_order.amount`, `amount_pedida` y `received` (y el historial
 * `article_provider.amount`) eran INT: una compra de 2,5 kg se guardaba como 3 en el renglón,
 * con el total, la deuda con el proveedor y la edición desviados del stock real.
 *
 * - INT -> DECIMAL(12,2) es exacto (10 pasa a 10.00, NULL sigue NULL).
 * - `received` conserva NULL como "no se completó" (sin default distinto de NULL).
 * - Idempotente: cada cambio se hace sólo si la columna existe y se puede repetir sin efecto.
 * - Sin foreign keys ni índices.
 */
class CantidadesDecimalesEnCompras extends Migration
{
    /**
     * Pasa las cuatro columnas a decimal(12,2) nullable.
     *
     * @return void
     */
    public function up()
    {
        // Pivote de la compra: cantidad pedida/efectiva, pedida original y recibida.
        foreach (['amount', 'amount_pedida', 'received'] as $columna) {
            if (Schema::hasColumn('article_provider_order', $columna)) {
                Schema::table('article_provider_order', function (Blueprint $table) use ($columna) {
                    $table->decimal($columna, 12, 2)->nullable()->default(null)->change();
                });
            }
        }

        // Historial de proveedores del artículo: lo escribe SetProvider con la cantidad de la compra.
        if (Schema::hasColumn('article_provider', 'amount')) {
            Schema::table('article_provider', function (Blueprint $table) {
                $table->decimal('amount', 12, 2)->nullable()->change();
            });
        }
    }

    /**
     * Vuelve las cuatro columnas a entero nullable (estado posterior a 2026_04_15_130000).
     *
     * ATENCIÓN: redondea los decimales ya cargados (2,5 queda 3). Es una pérdida de dato
     * asumida en una vuelta atrás.
     *
     * @return void
     */
    public function down()
    {
        foreach (['amount', 'amount_pedida', 'received'] as $columna) {
            if (Schema::hasColumn('article_provider_order', $columna)) {
                Schema::table('article_provider_order', function (Blueprint $table) use ($columna) {
                    $table->integer($columna)->nullable()->default(null)->change();
                });
            }
        }

        if (Schema::hasColumn('article_provider', 'amount')) {
            Schema::table('article_provider', function (Blueprint $table) {
                $table->integer('amount')->nullable()->change();
            });
        }
    }
}
