<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión meta-campanas-agente (14/12/2026), etapa E2 (enmienda 14): las dos columnas de `orders` que usa tienda-api
 * para mandar el `Purchase` de la API de conversiones de Meta.
 *
 *   - `meta_purchase_enviado_at` TIMESTAMP NULL — candado de un solo Purchase del servidor por pedido: tienda-api lo marca
 *     con un UPDATE condicional (`WHERE meta_purchase_enviado_at IS NULL`), así un webhook que llega tres veces no
 *     duplica la venta en Meta.
 *   - `meta_datos_navegador` TEXT NULL — JSON `{client_ip_address, client_user_agent, fbp, fbc, event_source_url}` que
 *     tienda-api guarda al crear el pedido: Meta exige el user agent del comprador en un evento `action_source=website`
 *     y el pago aprobado llega después, desde el webhook de Mercado Pago (sin navegador).
 *
 * Aditiva, nullable, con guarda `hasColumn` por columna y sin claves foráneas ni índices. Los pedidos existentes quedan
 * en null y no se reenvían.
 */
class AddMetaPurchaseEnviadoAtToOrdersTable extends Migration
{
    /**
     * Agrega las dos columnas que todavía no existan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('orders', 'meta_purchase_enviado_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('meta_purchase_enviado_at')->nullable();
            });
        }

        if (!Schema::hasColumn('orders', 'meta_datos_navegador')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->text('meta_datos_navegador')->nullable();
            });
        }
    }

    /**
     * Quita las columnas que existan.
     *
     * @return void
     */
    public function down()
    {
        foreach (['meta_purchase_enviado_at', 'meta_datos_navegador'] as $columna) {
            if (Schema::hasColumn('orders', $columna)) {
                Schema::table('orders', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
