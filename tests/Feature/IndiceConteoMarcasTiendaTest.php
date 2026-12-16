<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Verifica en la base migrada el índice que usa el agrupamiento de marcas de la tienda. */
class IndiceConteoMarcasTiendaTest extends TestCase
{
    /**
     * Las columnas de igualdad se recorren antes de agrupar artículos por marca.
     * @return void
     */
    public function test_indice_de_marcas_de_tienda_respeta_el_orden_de_las_columnas(): void
    {
        // Se lee el índice real de este esquema, en el mismo orden en que lo usa el motor.
        $columnas = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'articles')
            ->where('INDEX_NAME', 'art_tienda_marca_idx')
            ->where('NON_UNIQUE', 1)
            ->orderBy('SEQ_IN_INDEX')
            ->pluck('COLUMN_NAME')
            ->all();

        $this->assertSame(['user_id', 'status', 'online', 'deleted_at', 'brand_id'], $columnas);
    }
}
