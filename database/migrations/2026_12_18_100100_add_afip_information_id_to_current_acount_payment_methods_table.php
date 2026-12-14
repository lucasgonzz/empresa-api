<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión lamartina-punto-fiscal-por-medio-pago: punto de venta fiscal (afip_information) asignado
 * a cada medio de pago. Nullable, sin clave foránea y sin índice (nunca se busca por esta columna).
 */
class AddAfipInformationIdToCurrentAcountPaymentMethodsTable extends Migration
{
    /**
     * Agrega la columna nullable (reintentable: no falla si ya existe).
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('current_acount_payment_methods', function (Blueprint $table) {
            if (!Schema::hasColumn('current_acount_payment_methods', 'afip_information_id')) {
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
        if (Schema::hasColumn('current_acount_payment_methods', 'afip_information_id')) {
            Schema::table('current_acount_payment_methods', function (Blueprint $table) {
                $table->dropColumn('afip_information_id');
            });
        }
    }
}
