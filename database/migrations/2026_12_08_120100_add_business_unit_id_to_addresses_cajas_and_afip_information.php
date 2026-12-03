<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Unidades de negocio (mision unidades-de-negocio, c1): columna `business_unit_id` (null = "sin unidad") en las tres
 * tablas de configuracion que una unidad agrupa: sucursales (`addresses`), cajas (`cajas`) y puntos de venta
 * (`afip_information`). Sin foreign keys, con indice de nombre corto. Son tablas chicas (configuracion), por eso no hay
 * riesgo de un ALTER pesado. Cada paso lleva su guarda hasTable/hasColumn/indice para poder correr dos veces.
 *
 * `tienda-api` comparte `addresses` pero no lee esta columna: una columna nula nueva es inocua para ella.
 */
class AddBusinessUnitIdToAddressesCajasAndAfipInformation extends Migration
{
    /**
     * Tabla => nombre del indice corto.
     *
     * @var array
     */
    protected $tablas = [
        'addresses'        => 'addr_bu_idx',
        'cajas'            => 'caja_bu_idx',
        'afip_information' => 'afip_bu_idx',
    ];

    /**
     * Agrega la columna y el indice a cada tabla si faltan.
     *
     * @return void
     */
    public function up()
    {
        foreach ($this->tablas as $tabla => $indice) {

            if (!Schema::hasTable($tabla)) {
                continue;
            }

            if (!Schema::hasColumn($tabla, 'business_unit_id')) {
                Schema::table($tabla, function (Blueprint $table) {
                    // Unidad de negocio a la que pertenece (null = sin unidad / compartido).
                    $table->unsignedBigInteger('business_unit_id')->nullable();
                });
            }

            if (!$this->tiene_indice($tabla, $indice)) {
                Schema::table($tabla, function (Blueprint $table) use ($indice) {
                    $table->index('business_unit_id', $indice);
                });
            }
        }
    }

    /**
     * Quita el indice y la columna de cada tabla si existen.
     *
     * @return void
     */
    public function down()
    {
        foreach ($this->tablas as $tabla => $indice) {

            if (!Schema::hasTable($tabla)) {
                continue;
            }

            if ($this->tiene_indice($tabla, $indice)) {
                Schema::table($tabla, function (Blueprint $table) use ($indice) {
                    $table->dropIndex($indice);
                });
            }

            if (Schema::hasColumn($tabla, 'business_unit_id')) {
                Schema::table($tabla, function (Blueprint $table) {
                    $table->dropColumn('business_unit_id');
                });
            }
        }
    }

    /**
     * ¿La tabla ya tiene un indice con ese nombre?
     *
     * @param string $tabla
     * @param string $indice
     * @return bool
     */
    protected function tiene_indice($tabla, $indice)
    {
        return count(DB::select('SHOW INDEX FROM `'.$tabla.'` WHERE Key_name = ?', [$indice])) > 0;
    }
}
