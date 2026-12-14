<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiMessageAction;
use Illuminate\Support\Facades\DB;

/**
 * Misión asistente-diario-20261213-b, ronda 2 (revisión 1, punto N1): «setear el margen de una lista» del motor borra el precio fijo
 * de esa lista (setear_precio_final = 0 y final_price = null). La masiva del asistente NO toca a los artículos que tienen precio fijo
 * en la lista: los deja afuera al proponer y al confirmar, y la tarjeta lo dice en un renglón. PHP 7.4.
 *
 * Hereda el fixture del test N1 (los tests heredados se repiten con esta clase: es esperado).
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class R2_N1_Controles_de_la_ronda_2_Test extends N1_Masiva_por_margen_en_lista_Test
{
    /**
     * @test
     */
    public function r2_un_articulo_con_precio_fijo_en_la_lista_queda_afuera_y_la_tarjeta_lo_dice()
    {
        // A tiene el precio fijado a mano en la general (margen 0): está en el filtro pero no se toca.
        DB::table('article_price_type')
            ->where('article_id', $this->articulos['A']->id)
            ->where('price_type_id', $this->general->id)
            ->update(['setear_precio_final' => 1, 'final_price' => 2000]);

        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool($this->input_del_caso(), $conversation, $assistant);

        $this->assertTrue($contenido['ok'], json_encode($contenido, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::find($contenido['tarjeta_id']);

        $this->assertSame(2, (int) $tarjeta->datos['total_estimado'], 'B y C: A no se toca.');

        $ids = array_map('intval', $tarjeta->datos['articulo_ids']);
        sort($ids);

        $esperados = [(int) $this->articulos['B']->id, (int) $this->articulos['C']->id];
        sort($esperados);

        $this->assertSame($esperados, $ids);

        $renglon = null;

        foreach ($tarjeta->presentacion['renglones'] as $fila) {

            if (strpos((string) $fila['valor'], 'precio fijo en LISTA GENERAL') !== false) {
                $renglon = $fila['valor'];
            }
        }

        $this->assertNotNull($renglon, 'La tarjeta trae el renglón de los de precio fijo.');
        $this->assertStringContainsString('no se toca', $renglon);

        $this->confirmar($conversation, $contenido['tarjeta_id']);

        // A sigue con su precio fijo y su margen; B y C cambiaron.
        $this->afirmar_pivote($this->pivote($this->articulos['A']->id, $this->general->id), 0, 2000, 1, 'A conserva su precio fijo');
        $this->afirmar_pivote($this->pivote($this->articulos['B']->id, $this->general->id), 50, 1500, 0, 'B');
        $this->afirmar_pivote($this->pivote($this->articulos['C']->id, $this->general->id), 50, 1500, 0, 'C');
    }

    /**
     * Un precio fijo que se puso entre la tarjeta y el sí tampoco se pisa al confirmar.
     *
     * @test
     */
    public function r2_un_precio_fijo_nuevo_entre_la_tarjeta_y_el_si_no_se_pisa()
    {
        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool($this->input_del_caso(), $conversation, $assistant);

        DB::table('article_price_type')
            ->where('article_id', $this->articulos['B']->id)
            ->where('price_type_id', $this->general->id)
            ->update(['setear_precio_final' => 1, 'final_price' => 1800]);

        $this->confirmar($conversation, $contenido['tarjeta_id']);

        $this->afirmar_pivote($this->pivote($this->articulos['B']->id, $this->general->id), 0, 1800, 1, 'B quedó con precio fijo');
        $this->afirmar_pivote($this->pivote($this->articulos['A']->id, $this->general->id), 50, 1500, 0, 'A');
    }
}
