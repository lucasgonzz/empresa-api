<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\WhatsappMultiItemSearchHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión agente-whatsapp-busqueda-multiitem (CA9 y CA10): las dos piezas PURAS del buscador por ítem del
 * agente de WhatsApp. Sin base de datos y sin red.
 *
 * 🔴 EL DEFECTO. Cuando el cliente pide varios productos en un mensaje, el agente hacía UNA sola búsqueda con
 * todo el texto y un tope de 8 resultados: los productos de los últimos renglones se perdían y el agente no
 * podía cotizar todo. La solución parte el pedido en ítems (`split_segments`), busca cada uno por su cuenta y
 * junta los resultados repartiendo parejo, sin repetidos (`merge_round_robin`).
 *
 * Lo difícil de `split_segments` es NO partir de más: «caño de 1 y 1/2», «cable de 2,5» o «hola / tenés
 * tornillos / de 3 pulgadas» (tres renglones de un solo producto) tienen que seguir siendo UNA pieza.
 *
 * Las clases todavía no existen cuando se escribe este archivo: los tests fallan por «Class not found»
 * (el comportamiento esperado, no un error de sintaxis ni de fixture).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group whatsapp
 */
class WhatsappMultiItemSearchHelperTest extends TestCase
{
    // ── CA9: split_segments ─────────────────────────────────────────────────────────────────────

    /**
     * Casos donde el texto exacto de las piezas está fijado por el plan (§7, data provider de CA9).
     *
     * @return array<string,array{0:string,1:array<int,string>}> nombre => [entrada, piezas esperadas]
     */
    public function pedidos_con_piezas_exactas()
    {
        return [
            'coma y conjuncion'                   => ['Necesito martillo, pala y balde', ['Necesito martillo', 'pala', 'balde']],
            'saludo pegado al producto'           => ['hola, ¿tenés tornillos?', ['hola, ¿tenés tornillos?']],
            'medida con numero y pulgadas'        => ['tornillos de 3 pulgadas', ['tornillos de 3 pulgadas']],
            'fraccion con y entre numeros'        => ['caño de 1 y 1/2', ['caño de 1 y 1/2']],
            'decimal con coma'                    => ['cable de 2,5', ['cable de 2,5']],
            'y despues de una medida con letra'   => ['cable 1X2,50 y tarugos', ['cable 1X2,50', 'tarugos']],
            'carretel con tanza'                  => ['carretel con tanza', ['carretel con tanza']],
            'numeracion con parentesis y punto'   => ["1) martillo\n2) pala\n3. balde", ['martillo', 'pala', 'balde']],
            'viñetas'                             => ["- martillo\n• pala", ['martillo', 'pala']],
            'renglon que empieza con y'           => ["tenés tornillos?\ny tarugos?", ['tenés tornillos?', 'tarugos?']],
            'punto y coma y ademas'               => ['martillo; pala además balde', ['martillo', 'pala', 'balde']],
            'vacio'                               => ['', []],
            'solo saludo (una pieza sin producto)' => ['hola', ['hola']],
        ];
    }

    /**
     * El texto exacto de las piezas, tanto donde hay que partir como donde NO hay que partir.
     *
     * @dataProvider pedidos_con_piezas_exactas
     * @group whatsapp
     * @test
     *
     * @param string               $entrada  Mensaje del cliente.
     * @param array<int,string>    $esperadas Piezas en orden.
     * @return void
     */
    public function split_segments_parte_y_no_parte($entrada, $esperadas)
    {
        $this->assertSame($esperadas, WhatsappMultiItemSearchHelper::split_segments($entrada));
    }

    /**
     * Casos donde el plan sólo fija «es UNA pieza» (los renglones o las comas se unen con un espacio y la
     * puntuación exacta queda a criterio de la implementación): se mide la cantidad y que no se pierda
     * ninguna palabra del pedido.
     *
     * @return array<string,array{0:string,1:array<int,string>}> nombre => [entrada, palabras que tienen que estar]
     */
    public function pedidos_de_una_sola_pieza()
    {
        return [
            'saludo y dos renglones de un producto' => ["hola\ntenés tornillos\nde 3 pulgadas", ['hola', 'tornillos', '3', 'pulgadas']],
            'renglon que continua con «con»'         => ["tornillos\ncon cabeza fresada", ['tornillos', 'con', 'cabeza', 'fresada']],
            'cantidad en unidades tras la coma'      => ['tornillos de 3, 10 unidades', ['tornillos', '3', '10', 'unidades']],
        ];
    }

    /**
     * Un solo producto escrito en varios renglones o con comas de medida no se parte.
     *
     * @dataProvider pedidos_de_una_sola_pieza
     * @group whatsapp
     * @test
     *
     * @param string            $entrada  Mensaje del cliente.
     * @param array<int,string> $palabras Palabras que la pieza tiene que conservar.
     * @return void
     */
    public function split_segments_no_parte_un_solo_producto($entrada, $palabras)
    {
        $piezas = WhatsappMultiItemSearchHelper::split_segments($entrada);

        $this->assertCount(1, $piezas, 'Un solo producto es una sola pieza: ' . json_encode($piezas, JSON_UNESCAPED_UNICODE));

        foreach ($palabras as $palabra) {
            $this->assertStringContainsString($palabra, $piezas[0], 'La pieza perdió «' . $palabra . '».');
        }
    }

    // ── CA10: merge_round_robin ─────────────────────────────────────────────────────────────────

    /**
     * Arma los «artículos» como los devuelve el servicio de búsqueda (objetos con `id`).
     *
     * @param array<int,int> $ids Ids en orden.
     * @return array<int,object>
     */
    protected function articulos(array $ids)
    {
        $lista = [];
        foreach ($ids as $id) {
            $lista[] = (object) ['id' => $id, 'name' => 'ARTICULO ' . $id];
        }

        return $lista;
    }

    /**
     * Ids de una lista de resultados, en orden.
     *
     * @param array<int,object|array> $resultados
     * @return array<int,int>
     */
    protected function ids_de($resultados)
    {
        $ids = [];
        foreach ($resultados as $resultado) {
            $ids[] = (int) (is_array($resultado) ? $resultado['id'] : $resultado->id);
        }

        return $ids;
    }

    /**
     * CA10 — La unión reparte en ronda (primero el mejor de cada ítem, después el segundo...), sin
     * repetidos y cortando en el tope. El id 1 está en la lista 1 y en la 2: entra una sola vez.
     *
     * @group whatsapp
     * @test
     */
    public function merge_round_robin_reparte_sin_repetir()
    {
        $listas = [$this->articulos([1, 2, 3]), $this->articulos([4, 1, 5]), $this->articulos([6])];

        $this->assertSame([1, 4, 6, 2, 5], $this->ids_de(WhatsappMultiItemSearchHelper::merge_round_robin($listas, 5)));
        $this->assertSame([1, 4, 6], $this->ids_de(WhatsappMultiItemSearchHelper::merge_round_robin($listas, 3)));
    }

    /**
     * Listas vacías (o ninguna lista) no devuelven nada y no fallan.
     *
     * @group whatsapp
     * @test
     */
    public function merge_round_robin_con_listas_vacias_devuelve_vacio()
    {
        $this->assertSame([], WhatsappMultiItemSearchHelper::merge_round_robin([], 12));
        $this->assertSame([], WhatsappMultiItemSearchHelper::merge_round_robin([[], []], 12));
    }

    /**
     * Los objetos salen tal cual entraron (el service sigue leyéndolos como stdClass) y también vale
     * cuando los resultados vienen como arrays con `id`.
     *
     * @group whatsapp
     * @test
     */
    public function merge_round_robin_conserva_los_objetos_y_acepta_arrays()
    {
        $primero = (object) ['id' => 7, 'name' => 'UNO'];
        $unido   = WhatsappMultiItemSearchHelper::merge_round_robin([[$primero], [['id' => 8, 'name' => 'DOS']]], 12);

        $this->assertSame($primero, $unido[0], 'El objeto del servicio no se copia ni se transforma.');
        $this->assertSame([7, 8], $this->ids_de($unido));
    }
}
