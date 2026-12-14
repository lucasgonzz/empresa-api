<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiMessageAction;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;

/**
 * Misión asistente-diario-20261213-b, ronda 3 (revisión 2, punto N3): antes de aceptar el id por «contenido» se busca una subcategoría
 * que se llame EXACTO como lo anunciado. «IMPUESTOS MUNICIPALES» con el id de «IMPUESTOS» (que está contenido) tiene que quedar en
 * «IMPUESTOS MUNICIPALES». Hereda el fixture de R2_N3 (los tests heredados se repiten con esta clase: es esperado). PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class R3_N3_Controles_de_la_ronda_3_Test extends R2_N3_Controles_de_la_ronda_2_Test
{
    /**
     * @test
     */
    public function r3_el_nombre_exacto_gana_al_id_cuyo_nombre_esta_contenido()
    {
        $categoria = ExpenseCategory::create(['name' => 'Cargas R3', 'user_id' => $this->dueno->id]);

        $impuestos        = ExpenseConcept::create(['name' => 'IMPUESTOS', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 10]);
        $impuestos_munis  = ExpenseConcept::create(['name' => 'IMPUESTOS MUNICIPALES R3', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 11]);

        $respuesta = $this->gasto(['subcategoria_id' => $impuestos->id, 'subcategoria' => 'IMPUESTOS MUNICIPALES R3']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $impuestos_munis->id, $this->concepto_de($respuesta));
        $this->assertArrayHasKey('aviso_subcategoria', $respuesta);
    }

    /**
     * @test
     */
    public function r3_luz_local_con_el_id_de_luz_queda_en_luz_local()
    {
        $categoria = ExpenseCategory::create(['name' => 'Servicios R3', 'user_id' => $this->dueno->id]);

        $luz       = ExpenseConcept::create(['name' => 'LUZ', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 12]);
        $luz_local = ExpenseConcept::create(['name' => 'LUZ LOCAL', 'user_id' => $this->dueno->id, 'expense_category_id' => $categoria->id, 'num' => 13]);

        $respuesta = $this->gasto(['subcategoria_id' => $luz->id, 'subcategoria' => 'LUZ LOCAL']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame((int) $luz_local->id, $this->concepto_de($respuesta));
        $this->assertArrayHasKey('aviso_subcategoria', $respuesta);
    }
}
