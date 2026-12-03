<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2): tres indices que le faltan a las
 * consultas de los datasets (y a Compras, que hoy carga los renglones de una compra con escaneo completo):
 *
 *   po_user_idx   en provider_orders(user_id)
 *   apo_po_idx    en article_provider_order(provider_order_id)
 *   mvc_caja_idx  en movimiento_cajas(caja_id)
 *
 * IDEMPOTENCIA (guarda doble, mismo criterio que 2026_09_04_120000_add_sale_id_indexes_to_venta_tables): la tabla y
 * la columna tienen que existir; no se crea si ya hay un indice con ESE NOMBRE ni si ya hay otro que cubre la
 * columna como PRIMERA columna (completo, sin prefijo parcial). Asi reintentar la migracion sobre una base que ya la
 * tiene no falla ni deja indices redundantes.
 *
 * down() no hace nada a proposito: los indices benefician a otras pantallas y quitarlos en una vuelta atras
 * volveria lentas consultas que ya andaban.
 */
class AddDataApiIndexes extends Migration
{
    /** tabla => [nombre del indice, columna]. */
    const INDICES = [
        'provider_orders'        => ['po_user_idx', 'user_id'],
        'article_provider_order' => ['apo_po_idx', 'provider_order_id'],
        'movimiento_cajas'       => ['mvc_caja_idx', 'caja_id'],
    ];

    /**
     * Crea los indices que falten.
     *
     * @return void
     */
    public function up()
    {
        foreach (self::INDICES as $tabla => $definicion) {

            if (!Schema::hasTable($tabla) || !Schema::hasColumn($tabla, $definicion[1])) {
                continue;
            }

            if ($this->ya_esta_cubierto($tabla, $definicion[0], $definicion[1])) {
                continue;
            }

            Schema::table($tabla, function ($table) use ($definicion) {
                $table->index($definicion[1], $definicion[0]);
            });
        }
    }

    /**
     * ¿Ya hay un indice con ese nombre, o uno completo que empieza por esa columna?
     *
     * @param string $tabla
     * @param string $nombre
     * @param string $columna
     * @return bool
     */
    protected function ya_esta_cubierto($tabla, $nombre, $columna)
    {
        $base = DB::connection()->getDatabaseName();

        $por_nombre = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->where('TABLE_NAME', $tabla)
            ->where('INDEX_NAME', $nombre)
            ->exists();

        if ($por_nombre) {
            return true;
        }

        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->where('TABLE_NAME', $tabla)
            ->where('COLUMN_NAME', $columna)
            ->where('SEQ_IN_INDEX', 1)
            ->whereNull('SUB_PART')
            ->exists();
    }

    /**
     * No hace nada (ver el docblock de la clase).
     *
     * @return void
     */
    public function down()
    {
    }
}
