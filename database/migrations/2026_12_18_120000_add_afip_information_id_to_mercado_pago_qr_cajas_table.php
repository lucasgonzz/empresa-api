<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión punto-venta-por-qr: punto de venta de ARCA (afip_information) opcional de cada QR de
 * Mercado Pago. Nullable, sin clave foránea y sin índice (nunca se busca por esta columna).
 */
class AddAfipInformationIdToMercadoPagoQrCajasTable extends Migration
{
    /**
     * Agrega la columna nullable (reintentable: no falla si ya existe).
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('mercado_pago_qr_cajas', function (Blueprint $table) {
            if (!Schema::hasColumn('mercado_pago_qr_cajas', 'afip_information_id')) {
                $table->integer('afip_information_id')->nullable()->default(null);
            }
        });
    }

    /**
     * Quita la columna si existe.
     *
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('mercado_pago_qr_cajas', 'afip_information_id')) {
            Schema::table('mercado_pago_qr_cajas', function (Blueprint $table) {
                $table->dropColumn('afip_information_id');
            });
        }
    }
}
