<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, ronda 2 (nota de la revisión sobre U2) — «$ 23.356» (con espacio) es un importe, no la cantidad que
 * marcó el reintento por cifras: no se busca como «cifra repetida sin unidad». Sin base de datos.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U240_Importe_con_espacio_no_cuenta_como_cantidad_Test extends TestCase
{
    /**
     * @return array
     */
    protected function marcadas()
    {
        return [['tipo' => 'stock', 'valor' => 23356.0, 'unidad' => 'Faltan 23.356 unidades.', 'escrita' => '23.356 unidades']];
    }

    /**
     * El importe con espacio no cuenta; el mismo número como cantidad suelta sí (no regresión).
     *
     * @test
     */
    public function un_importe_con_espacio_no_es_la_cifra_repetida()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::repetidas_sin_unidad('La seña fue de $ 23.356 y quedó pagada.', $this->marcadas(), []));
        $this->assertSame([], CifrasDeArticulosIaHelper::repetidas_sin_unidad('La seña fue de $23.356 y quedó pagada.', $this->marcadas(), []));
        $this->assertCount(1, CifrasDeArticulosIaHelper::repetidas_sin_unidad('El 23.356 no lo puedo sostener.', $this->marcadas(), []));
    }
}
