<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sucursales ADICIONALES donde se usa una caja (ticket 193, misión soporte-t193-m57).
 *
 * La sucursal propia de la caja sigue en `cajas.address_id`; esta tabla pivote guarda las otras
 * sucursales desde las que también se puede cobrar en Vender. Es la misma caja: mismo saldo,
 * aperturas e historial. Sin filas, la caja se comporta exactamente como antes.
 *
 * Sin foreign keys (regla del proyecto): los ids se validan en el helper al guardar.
 */
class CreateAddressCajaTable extends Migration
{
    /**
     * Crea la tabla pivote `address_caja` (nombre por defecto de belongsToMany desde Caja).
     *
     * @return void
     */
    public function up()
    {
        Schema::create('address_caja', function (Blueprint $table) {
            $table->id();
            // Caja que se usa en más de una sucursal.
            $table->integer('caja_id');
            // Sucursal adicional donde también se usa.
            $table->integer('address_id');
            $table->timestamps();

            // Índices con nombre corto, sin unique compuesto.
            $table->index('caja_id', 'adca_caja_idx');
            $table->index('address_id', 'adca_addr_idx');
        });
    }

    /**
     * Revierte la migración.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('address_caja');
    }
}
