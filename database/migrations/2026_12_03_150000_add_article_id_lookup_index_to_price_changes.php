<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddArticleIdLookupIndexToPriceChanges extends Migration
{
    const INDICE = 'price_changes_article_id_lookup_index';
    const MARCA = 'comerciocity:historial_por_articulo:20261203';

    /** Evita el recorrido completo del historial por cada artículo que lee la migración de listas. */
    public function up()
    {
        if (!Schema::hasColumn('price_changes', 'article_id')) {
            return;
        }

        // También sirve el prefijo izquierdo de un índice compuesto que ya tenga el cliente.
        $indices = DB::connection()->selectFromWriteConnection(
            'SHOW INDEX FROM price_changes WHERE Seq_in_index = 1 AND Column_name = ? AND Index_type = ? AND Sub_part IS NULL',
            ['article_id', 'BTREE']
        );
        foreach ($indices as $indice) {
            // MySQL informa Visible y MariaDB informa Ignored.
            if (($indice->Visible ?? 'YES') === 'YES' && ($indice->Ignored ?? 'NO') === 'NO') {
                return;
            }
        }

        DB::statement('ALTER TABLE price_changes ADD INDEX ' . self::INDICE
            . " (article_id) COMMENT '" . self::MARCA . "'");
    }

    /** Quita únicamente el índice creado por esta migración, aunque uno manual tenga el mismo nombre. */
    public function down()
    {
        if (!Schema::hasTable('price_changes')) {
            return;
        }

        $filas = DB::connection()->selectFromWriteConnection(
            'SHOW INDEX FROM price_changes WHERE Key_name = ?',
            [self::INDICE]
        );
        if (count($filas) === 1
            && $filas[0]->Column_name === 'article_id'
            && (int) $filas[0]->Non_unique === 1
            && $filas[0]->Index_comment === self::MARCA) {
            DB::statement('ALTER TABLE price_changes DROP INDEX ' . self::INDICE);
        }
    }
}
