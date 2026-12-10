<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Índice de `article_current_acount.current_acount_id` (misión ventas-eliminadas-y-devoluciones).
 *
 * La tabla nació sin índices. El badge de devoluciones del listado de Ventas cuenta, por cada venta, las
 * notas de crédito que tienen artículos (EXISTS por nota) y el grupo «Devoluciones» carga los renglones
 * de cada nota: los dos buscan por `current_acount_id`.
 *
 * IDEMPOTENTE (mismo criterio que 2026_09_23_120000): no crea el índice si ya hay uno que EMPIECE por esa
 * columna con cualquier nombre. `lock_wait_timeout` de 30 segundos para que un ALTER trabado detrás de una
 * transacción larga falle en lugar de congelar la tabla. En MariaDB/MySQL 8 es INPLACE: tarda en una base
 * grande pero no bloquea escrituras.
 */
class AddCurrentAcountIndexToArticleCurrentAcountTable extends Migration
{
    /** Nombre del índice que crea esta migración. */
    const NOMBRE_DEL_INDICE = 'aca_current_acount_idx';

    /**
     * Crea el índice si hace falta.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('article_current_acount') || !Schema::hasColumn('article_current_acount', 'current_acount_id')) {
            return;
        }

        if ($this->hay_un_indice_que_empieza_por_la_columna()) {
            return;
        }

        $fila = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS valor');
        $anterior = is_null($fila) ? null : (int) $fila->valor;

        DB::statement('SET SESSION lock_wait_timeout = 30');

        try {
            DB::statement('ALTER TABLE `article_current_acount` ADD INDEX `'.self::NOMBRE_DEL_INDICE.'` (`current_acount_id`)');
        } finally {
            if (!is_null($anterior)) {
                DB::statement('SET SESSION lock_wait_timeout = '.$anterior);
            }
        }
    }

    /**
     * Borra sólo el índice que creó esta migración (por nombre).
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasTable('article_current_acount')) {
            return;
        }

        if (count(DB::select('SHOW INDEX FROM `article_current_acount` WHERE Key_name = ?', [self::NOMBRE_DEL_INDICE])) > 0) {
            DB::statement('ALTER TABLE `article_current_acount` DROP INDEX `'.self::NOMBRE_DEL_INDICE.'`');
        }
    }

    /**
     * ¿Hay algún índice (con cualquier nombre) cuya primera columna sea `current_acount_id`?
     *
     * @return bool
     */
    private function hay_un_indice_que_empieza_por_la_columna()
    {
        foreach (DB::select('SHOW INDEX FROM `article_current_acount`') as $fila) {
            if ((int) $fila->Seq_in_index === 1 && $fila->Column_name === 'current_acount_id') {
                return true;
            }
        }

        return false;
    }
}
