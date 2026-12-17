<?php

namespace Tests\Feature\MemoriaDelAgente;

use App\Services\AsistenteIa\AsistenteIaService;

/**
 * Misión asistente-diario-20261217, unidad A12 (W20): «Me lo anoto» sólo ante una indicación.
 *
 * Caso real: el asistente guardó en su memoria algo que dedujo de una consulta («Decime stock de mh214 o
 * equivalente si podes ?») y, como la nota de `guardar_en_contexto` le pedía «Me lo anoto.» en cada guardado
 * correcto, la respuesta al dueño terminó con un «Me lo anoto.» que nadie había pedido, en lugar de contestar lo que
 * preguntó.
 *
 * Lo que se pide: si el último mensaje de la persona es una consulta, un pedido, un sí simple o un acuse, y no trae
 * una marca de indicación («siempre», «nunca», «de ahora en más», «cada vez que»…), la nota del guardado le dice
 * que NO lo mencione y conteste lo que pidió. En cualquier otro caso la nota es la de hoy, idéntica. Es una
 * indicación al modelo: baja la frecuencia, no la garantiza (por eso se mira la nota que recibe el modelo).
 *
 * Los casos con una marca de indicación o con un enunciado que no es consulta ni pedido son de no regresión.
 *
 * @group w17
 */
class W17_12_Me_lo_anoto_solo_con_indicacion_Test extends MemoriaTestCase
{
    /** La nota de hoy, textual (la que se conserva cuando sí corresponde decir «Me lo anoto.»). */
    const NOTA_DE_HOY = 'Quedó en la memoria. Contáselo al dueño con un "Me lo anoto." y seguí con lo que te pidió.';

    /**
     * Guarda algo en la memoria por el despacho real de la herramienta, con $mensaje como último mensaje de la
     * persona, y devuelve la nota que recibe el modelo.
     *
     * @param  string  $mensaje
     * @return string
     */
    protected function nota_al_guardar_tras($mensaje)
    {
        list($conversation, $assistant) = $this->conversacion_con_pendiente('whatsapp', $mensaje, null, true);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_w17_12_' . uniqid(),
            'name'  => 'guardar_en_contexto',
            'input' => [
                'ruta'      => 'aprendizajes/correcciones.md',
                'operacion' => 'agregar',
                'contenido' => '- Dato de prueba ' . uniqid() . ' (17/12/2026).',
                'motivo'    => 'Dato que surgió en la charla',
            ],
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);
        $this->assertTrue(!empty($cuerpo['ok']), json_encode($cuerpo));
        $this->assertFalse((bool) $cuerpo['sin_cambios']);

        return (string) $cuerpo['nota'];
    }

    /**
     * Afirma que la nota le pide al modelo NO mencionar lo que guardó y contestar lo pedido.
     *
     * @param  string  $nota
     * @param  string  $mensaje
     * @return void
     */
    protected function assertNoLoMenciones($nota, $mensaje)
    {
        $this->assertStringContainsString('Quedó en la memoria.', $nota);
        $this->assertMatchesRegularExpression('/no se lo menciones/iu', $nota, 'Tras «' . $mensaje . '»: ' . $nota);
        $this->assertStringNotContainsString('Me lo anoto', $nota, 'Tras «' . $mensaje . '» la nota ya no le pide decirlo.');
    }

    /**
     * CA34 (a). Tras una consulta, un pedido, un «sí» o un acuse, la nota pide no mencionarlo.
     *
     * @test
     */
    public function ca34_tras_una_consulta_un_pedido_un_si_o_un_acuse_la_nota_pide_no_mencionarlo()
    {
        $mensajes = [
            'Decime stock de mh214 o equivalente si podes ?',
            'Mostrame las ventas de la semana',
            'Si',
            'Dale',
            'Gracias',
        ];

        foreach ($mensajes as $mensaje) {
            $this->assertNoLoMenciones($this->nota_al_guardar_tras($mensaje), $mensaje);
        }
    }

    /**
     * CA34 (b, no regresión). Con una marca de indicación («siempre», «nunca», «de ahora en más», «cada vez que»)
     * la nota es la de hoy, idéntica, aunque el mensaje también pida algo.
     *
     * @test
     */
    public function ca34_con_una_indicacion_la_nota_es_la_de_hoy()
    {
        $mensajes = [
            'siempre a esta sucursal',
            'De ahora en más pasame los precios con IVA',
            'Cada vez que cargues una venta preguntame la caja',
            'Nunca me ofrezcas el combo, ¿dale?',
            'Quiero que siempre me contestes corto',
        ];

        foreach ($mensajes as $mensaje) {
            $this->assertSame(self::NOTA_DE_HOY, $this->nota_al_guardar_tras($mensaje), 'Con «' . $mensaje . '».');
        }
    }

    /**
     * CA34 (c, no regresión). Un enunciado que no es consulta, pedido, sí ni acuse (la persona cuenta cómo trabaja,
     * como la corrección de las cajas) conserva la nota de hoy: ahí «Me lo anoto.» es la respuesta.
     *
     * @test
     */
    public function ca34_un_enunciado_que_no_es_consulta_ni_pedido_conserva_la_nota_de_hoy()
    {
        $mensajes = [
            'Cuando te pido una caja, es una unidad de ese artículo',
            'La cepa va solo en los vinos',
        ];

        foreach ($mensajes as $mensaje) {
            $this->assertSame(self::NOTA_DE_HOY, $this->nota_al_guardar_tras($mensaje), 'Con «' . $mensaje . '».');
        }
    }

    /**
     * CA34 (RONDA 2). Un pedido de anotar, recordar, acordarse, guardar o tener en cuenta conserva la nota de hoy, aunque traiga
     * «?» o «necesito que»: ahí el «Me lo anoto.» ES la respuesta.
     *
     * @test
     */
    public function ca34_un_pedido_de_anotar_o_recordar_conserva_la_nota_de_hoy()
    {
        $mensajes = [
            'Anotá que la caja es una unidad, ¿dale?',
            'Necesito que te acuerdes de que el cliente paga con cheque',
            'Guardá esto: los viernes no se hacen entregas',
            'Tené en cuenta que la bodega cambió de nombre, ¿podés?',
            'Recordame que el proveedor cierra los sábados?',
        ];

        foreach ($mensajes as $mensaje) {
            $this->assertSame(self::NOTA_DE_HOY, $this->nota_al_guardar_tras($mensaje), 'Con «' . $mensaje . '».');
        }
    }
}
