<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\EntregaDeResultadosDeTareasIaHelper;
use Tests\Feature\AsistenteWhatsapp\TareasDelAsistenteConModeloTestCase;

/**
 * Misión asistente-diario-20261214-b, Q2 — el resultado de una tarea programada que se antepone a otra respuesta lleva SIEMPRE su encabezado.
 *
 * 🔴 EL CASO REAL (San Cayetano, conv 95, msg 272): el resultado de la tarea «Control de efectivo por sucursal» (que salió por plantilla,
 * con la ventana de 24 h cerrada) se antepuso SIN encabezado a la respuesta de «pasame el stock de las virutas»: el dueño leyó un
 * control de efectivo pegado arriba del stock sin saber de qué era. Con UN resultado el encabezado era `''` (sólo lo llevaba cuando había
 * varios).
 *
 * Contrato nuevo: `Te dejo lo de tu tarea «<título>» del <día> <dd/mm> a las <HH:MM>:` + salto de línea, siempre; sin fecha válida
 * `Te dejo lo de tu tarea «<título>»:`; el título se recorta a 80 caracteres con «…»; el tope de 4096 de WhatsApp lo sigue cuidando
 * `repartir()` contando el encabezado adentro.
 *
 * Se cubre: CA10 (el caso real de punta a punta, con el job real y el modelo doblado) y CA11 (armar(): sin fecha, título largo, varios, y el
 * barrido contra el tope con el encabezado puesto). Los tests 36, 38 y 46 ajustan sus aserciones al encabezado nuevo.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains, sin argumentos nombrados.
 */
class Q2_Encabezado_del_resultado_de_tarea_Test extends TareasDelAsistenteConModeloTestCase
{
    /** El tope de un mensaje de WhatsApp. */
    const TOPE = 4096;

    /** La tarea del caso real. */
    const TITULO = 'Control de efectivo por sucursal';

    /** Lo que dejó el turno de la tarea (el doble del modelo jamás diría esto). */
    const RESULTADO = 'Control de efectivo: la caja de Centro cerró en 480.000 y la de Norte en 312.500.';

    /**
     * Lo que contesta el modelo al pedido del dueño («pasame el stock de las virutas»).
     *
     * Medido antes de fijar la aserción: si el doble contesta con una cifra de stock («Stock de las virutas: 16 bolsas.») sin haber llamado a
     * una herramienta, la guarda de veracidad le agrega al final «No te paso ese stock ni ese precio porque no los pude verificar…» y el
     * texto ya no TERMINA con lo que dijo el modelo. Por eso el doble contesta sin cifras: lo que se mide acá es el encabezado.
     */
    const RESPUESTA = 'Dale, ya te cuento qué hay de las virutas.';

    /**
     * Un texto de exactamente `$largo` caracteres (multibyte, sin espacio al final).
     *
     * @param  int  $largo
     * @param  string  $marca
     * @return string
     */
    protected function texto_de($largo, $marca = 'R')
    {
        $texto = '';

        while (mb_strlen($texto) < $largo) {
            $texto .= $marca . 'ñandú sólo vió pingüinos ';
        }

        return rtrim(mb_substr($texto, 0, $largo)) . (mb_strlen(rtrim(mb_substr($texto, 0, $largo))) < $largo ? '.' : '');
    }

    /**
     * 🔴 CA10: el caso real. La tarea corrió el domingo 13/12/2026 a las 20:58 y salió por plantilla; el lunes el dueño pregunta por las virutas.
     * La respuesta EMPIEZA con el encabezado de la tarea (con su día y su hora), sigue con lo guardado y TERMINA con lo que contestó el modelo.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca10_el_resultado_de_una_tarea_va_con_el_encabezado_de_su_tarea()
    {
        $tarea = $this->tarea_del_asistente([
            'titulo'               => self::TITULO,
            'hora'                 => '20:58',
            'fecha_inicio'         => '2026-12-13',
            'proxima_ejecucion_at' => '2026-12-13 20:58:00',
        ]);

        $this->turno_listo($tarea, '2026-12-13 20:56:00', self::RESULTADO);

        $this->ahora('2026-12-13 20:59:00');

        $this->despertar();

        $ejecucion = $this->ejecuciones($tarea->id)[0];

        $this->assertSame('lista', $ejecucion->estado, 'Precondición: el turno terminado queda listo para entregar.');
        $this->assertSame('2026-12-13 20:58:00', substr((string) $ejecucion->ocurrencia_at, 0, 19), 'Precondición: la ocurrencia es la hora de la tarea.');

        $this->sellar($ejecucion, 'plantilla')->assertStatus(200)->assertJson(['ok' => true]);

        // Al día siguiente el dueño pregunta por otra cosa, dentro de las 24 h de la plantilla.
        $this->ahora('2026-12-14 09:00:00');

        $turno = $this->el_dueno_escribe('Pasame el stock de las virutas', self::RESPUESTA);

        $encabezado = "Te dejo lo de tu tarea «Control de efectivo por sucursal» del domingo 13/12 a las 20:58:\n";

        $this->assertSame('listo', $turno->estado);
        $this->assertStringStartsWith($encabezado . self::RESULTADO, (string) $turno->contenido, 'El resultado va con el encabezado de su tarea.');
        $this->assertStringEndsWith(self::RESPUESTA, (string) $turno->contenido, 'Y termina con lo que contestó el modelo.');
        $this->assertNotNull($this->ejecucion_cruda($ejecucion->id)->mostrada_at, 'Se marca como mostrado.');
    }

    /**
     * 🔴 CA11: `armar()` sin fecha (el pendiente no trae `cuando`) lleva el encabezado corto, también con UN solo resultado.
     *
     * @test
     */
    public function ca11_sin_fecha_el_encabezado_va_sin_dia_ni_hora()
    {
        $armado = EntregaDeResultadosDeTareasIaHelper::armar([['id' => 1, 'titulo' => 'Corta', 'texto' => $this->texto_de(300, 'A')]], 'hola');

        $this->assertStringStartsWith("Te dejo lo de tu tarea «Corta»:\n", $armado['texto']);
        $this->assertStringContainsString($this->texto_de(300, 'A'), $armado['texto']);
        $this->assertStringEndsWith('hola', $armado['texto']);
        $this->assertSame([1], array_column($armado['entregadas'], 'id'));

        // Una fecha que no se entiende se trata como ausente.
        $armado = EntregaDeResultadosDeTareasIaHelper::armar([['id' => 1, 'titulo' => 'Corta', 'texto' => 'Listo.', 'cuando' => 'no es una fecha']], 'hola');

        $this->assertStringStartsWith("Te dejo lo de tu tarea «Corta»:\n", $armado['texto']);

        // Con fecha: día de la semana, dd/mm y hora.
        $armado = EntregaDeResultadosDeTareasIaHelper::armar([['id' => 1, 'titulo' => 'Corta', 'texto' => 'Listo.', 'cuando' => '2026-12-13 20:58:00']], 'hola');

        $this->assertStringStartsWith("Te dejo lo de tu tarea «Corta» del domingo 13/12 a las 20:58:\nListo.", $armado['texto']);
    }

    /**
     * 🔴 CA11: un título de 120 caracteres se recorta (80 con «…»): el encabezado no se come el mensaje.
     *
     * @test
     */
    public function ca11_un_titulo_largo_se_recorta()
    {
        $titulo = str_repeat('Cobranza de la sucursal ', 5);
        $titulo = mb_substr($titulo, 0, 120);

        $armado = EntregaDeResultadosDeTareasIaHelper::armar([['id' => 1, 'titulo' => $titulo, 'texto' => 'Listo.']], 'hola');

        $this->assertSame(1, preg_match('/«([^»]*)»/u', $armado['texto'], $coincidencia), $armado['texto']);

        $en_el_encabezado = $coincidencia[1];

        $this->assertLessThanOrEqual(81, mb_strlen($en_el_encabezado), 'Se recorta a unos 80 caracteres.');
        $this->assertStringEndsWith('…', $en_el_encabezado);
        $this->assertSame(mb_substr($titulo, 0, 70), mb_substr($en_el_encabezado, 0, 70), 'Conserva el comienzo del título.');
        $this->assertStringNotContainsString($titulo, $armado['texto']);
    }

    /**
     * 🔴 CA11: con varios resultados, cada uno lleva su encabezado con su día y su hora.
     *
     * @test
     */
    public function ca11_varios_resultados_cada_uno_con_su_encabezado()
    {
        $armado = EntregaDeResultadosDeTareasIaHelper::armar([
            ['id' => 1, 'titulo' => 'Cobranzas', 'texto' => 'RESULTADO-A', 'cuando' => '2026-12-11 09:00:00'],
            ['id' => 2, 'titulo' => 'Stock', 'texto' => 'RESULTADO-B', 'cuando' => '2026-12-12 10:30:00'],
        ], 'hola');

        $texto = $armado['texto'];

        $pos_a = strpos($texto, "Te dejo lo de tu tarea «Cobranzas» del viernes 11/12 a las 09:00:\nRESULTADO-A");
        $pos_b = strpos($texto, "Te dejo lo de tu tarea «Stock» del sábado 12/12 a las 10:30:\nRESULTADO-B");

        $this->assertSame(0, $pos_a, $texto);
        $this->assertNotFalse($pos_b, $texto);
        $this->assertGreaterThan($pos_a, $pos_b);
        $this->assertSame([1, 2], array_column($armado['entregadas'], 'id'));
    }

    /**
     * CA11: el barrido contra el tope. Con el encabezado ya puesto (con fecha y con título largo), el mensaje nunca pasa de 4096 y la respuesta
     * del modelo sale entera al final. (Puede estar verde antes del cambio: protege que el encabezado nuevo no rompa el reparto.)
     *
     * @test
     */
    public function ca11_el_barrido_siempre_dentro_del_tope_con_el_encabezado_puesto()
    {
        $titulo_largo = str_repeat('Título larguísimo de una tarea ', 6);

        foreach ([1, 2, 3] as $cantidad) {
            foreach ([300, 1500, 3500] as $largo_del_resultado) {
                foreach ([80, 1500, 2900, 3900] as $largo_de_la_respuesta) {

                    $pendientes = [];

                    for ($i = 1; $i <= $cantidad; $i++) {
                        $pendientes[] = [
                            'id'     => $i,
                            'titulo' => ($i === 1) ? $titulo_largo : 'Tarea ' . $i,
                            'texto'  => $this->texto_de($largo_del_resultado, 'Q'),
                            'cuando' => '2026-12-13 20:58:00',
                        ];
                    }

                    $respuesta = $this->texto_de($largo_de_la_respuesta, 'Z');

                    $armado = EntregaDeResultadosDeTareasIaHelper::armar($pendientes, $respuesta);

                    $etiqueta = $cantidad . ' de ' . $largo_del_resultado . ' + respuesta de ' . $largo_de_la_respuesta;

                    $this->assertLessThanOrEqual(self::TOPE, mb_strlen($armado['texto']), $etiqueta);
                    $this->assertSame($respuesta, mb_substr($armado['texto'], -mb_strlen($respuesta)), 'La respuesta sale entera, al final. ' . $etiqueta);
                }
            }
        }
    }
}
