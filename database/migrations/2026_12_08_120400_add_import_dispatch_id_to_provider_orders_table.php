<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (mision importaciones-despachos, d3): marca de la compra que genero un despacho de importacion.
 * Columna nueva con default null (las compras comunes no la tienen). Sin foreign keys. Idempotente.
 */
class AddImportDispatchIdToProviderOrdersTable extends Migration
{
    /**
     * Agrega la columna y su indice si faltan.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('provider_orders', 'import_dispatch_id')) {

            Schema::table('provider_orders', function (Blueprint $table) {
                $table->integer('import_dispatch_id')->nullable()->default(null);
            });
        }

        $indices = Schema::getConnection()->select("SHOW INDEX FROM provider_orders WHERE Key_name = 'po_import_disp_idx'");

        if (count($indices) === 0) {

            Schema::table('provider_orders', function (Blueprint $table) {
                $table->index('import_dispatch_id', 'po_import_disp_idx');
            });
        }
    }

    /**
     * Saca el indice y la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('provider_orders', 'import_dispatch_id')) {

            Schema::table('provider_orders', function (Blueprint $table) {
                $table->dropIndex('po_import_disp_idx');
                $table->dropColumn('import_dispatch_id');
            });
        }
    }
}
