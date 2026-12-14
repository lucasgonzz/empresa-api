<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ticket 221 (misión soporte-t221-m63): punto de venta fiscal por sucursal en cada medio de pago.
 * Mapa JSON `{ "<id de sucursal>": <id de afip_information> }`, nullable (null = sin asignaciones),
 * sin clave foránea ni índice (nunca se busca por esta columna).
 */
class AddBranchAfipInformationIdsToCurrentAcountPaymentMethodsTable extends Migration
{
    /**
     * Agrega la columna nullable (reintentable: no falla si ya existe).
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('current_acount_payment_methods', function (Blueprint $table) {
            if (!Schema::hasColumn('current_acount_payment_methods', 'branch_afip_information_ids')) {
                $table->json('branch_afip_information_ids')->nullable();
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
        if (Schema::hasColumn('current_acount_payment_methods', 'branch_afip_information_ids')) {
            Schema::table('current_acount_payment_methods', function (Blueprint $table) {
                $table->dropColumn('branch_afip_information_ids');
            });
        }
    }
}
