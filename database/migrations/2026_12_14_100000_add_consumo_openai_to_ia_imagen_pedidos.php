<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El costo real de una imagen generada llega del admin junto con la entrega (misión saldo-mensual-agentes,
 * 14/12/2026, §2.3 y §12.1): se guarda acá, una sola vez por pedido, para que el saldo mensual de IA lo sume.
 *
 * Idempotente (cada columna con `hasColumn`), sin foreign keys y con todas las columnas nullable: un pedido
 * viejo, o uno que entregó un admin anterior sin `consumo`, queda con todo en null y no suma nada.
 *
 *   - `costo_usd`             el costo real en dólares (seis decimales).
 *   - `uso_openai`            el JSON del consumo ya validado (tokens y modelo), para auditar.
 *   - `consumo_registrado_en` cuándo se registró: es la marca que hace que se registre UNA sola vez.
 *   - `consumo_periodo`       el mes (YYYY-MM) al que cuenta: el que informó el admin o, si no vino, el mes
 *                             (Argentina) en que se hizo el pedido.
 */
class AddConsumoOpenaiToIaImagenPedidos extends Migration
{
    public function up()
    {
        Schema::table('ia_imagen_pedidos', function (Blueprint $table) {
            if (!Schema::hasColumn('ia_imagen_pedidos', 'costo_usd')) {
                $table->decimal('costo_usd', 12, 6)->nullable();
            }
            if (!Schema::hasColumn('ia_imagen_pedidos', 'uso_openai')) {
                $table->text('uso_openai')->nullable();
            }
            if (!Schema::hasColumn('ia_imagen_pedidos', 'consumo_registrado_en')) {
                $table->timestamp('consumo_registrado_en')->nullable();
            }
            if (!Schema::hasColumn('ia_imagen_pedidos', 'consumo_periodo')) {
                $table->string('consumo_periodo', 7)->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('ia_imagen_pedidos', function (Blueprint $table) {
            foreach (['costo_usd', 'uso_openai', 'consumo_registrado_en', 'consumo_periodo'] as $columna) {
                if (Schema::hasColumn('ia_imagen_pedidos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
