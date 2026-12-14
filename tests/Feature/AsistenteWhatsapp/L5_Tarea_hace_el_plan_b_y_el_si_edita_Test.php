<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Misión asistente-diario-20261211 (L5, K3 y K11) — la tarea programada hace el plan B en vez de ofrecerlo, y un «sí» a la pregunta
 * con que terminó una tarea edita la tarea en vez de repetirla.
 *
 * 🔴 LOS CASOS REALES:
 *  - L5 (San Cayetano, conversación 153-154): la tarea «Control de efectivo por sucursal» tenía un plan B en su instrucción; el modelo dio
 *    el total y terminó «Para ver el efectivo por sucursal te lo puedo sacar de las ventas de cada local. ¿Querés que lo consulte ahora?»
 *    a un dueño que no estaba mirando: nadie iba a contestar.
 *  - K11: el «buen día» de un mensaje de tarea salió a las 16:58 porque el turno no sabe qué hora es.
 *  - K3: el dueño contestó «Si» a «¿Querés que sume el detalle por método de pago al aviso de las 21:00?» (la pregunta con que terminó el
 *    resultado de una tarea) y el sistema volvió a entregar la misma pregunta guardada, sin llamar al modelo; lo que correspondía era
 *    editar la tarea.
 *
 * Lo que fija este archivo:
 *  - CA15: el turno desatendido que termina ofreciendo («¿Querés que lo consulte ahora?») se reintenta con la nota «nadie va a contestar»;
 *    en un turno normal el mismo texto no dispara nada;
 *  - CA16: el system del turno desatendido ya no manda a preguntar, y trae la hora de ahora con cómo saludar;
 *  - CA17: un «Si» tras el resultado guardado de una tarea llega al modelo con la nota de la tarea; un saludo («Buenas») sigue con el atajo;
 *  - CA18: con esa nota el modelo reprograma la tarea (cambia su instrucción) sin crear otra ejecución.
 *
 * Endpoints y job reales; sólo el modelo es un doble (Http::fake). Reloj fijo. PHP 7.4.
 */
class Test_L5_Tarea_hace_el_plan_b_y_el_si_edita_Test extends TareasDelAsistenteConModeloTestCase
{
    /** Instrucción de la tarea del caso real (con su plan B). */
    const INSTRUCCION_L5 = 'Consultá el efectivo del día por sucursal; si no se puede por sucursal, dame el total de efectivo del día.';

    /** Lo que escribió el modelo en el caso real: da el total y ofrece en vez de hacer el plan B. */
    const OFRECE = 'El efectivo del día es $ 3.560.363,20. Para ver el efectivo por sucursal te lo puedo sacar de las ventas de cada local. ¿Querés que lo consulte ahora?';

    /** El segundo intento: ya lo hizo. */
    const HECHO = 'El efectivo del día es $ 3.560.363,20: sucursal Centro $ 2.000.000,20 y sucursal Norte $ 1.560.363,00.';

    /** Lo guardado de una tarea que termina en una pregunta de edición (K3). */
    const PREGUNTA_K3 = 'Hoy vendiste $ 1.250.000. ¿Querés que sume el detalle por método de pago al aviso de las 21:00?';

    // ---------------------------------------------------------------------
    // El doble del modelo con varias respuestas
    // ---------------------------------------------------------------------

    /**
     * Una respuesta final del modelo.
     *
     * @param  string  $texto
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    protected function respuesta_final($texto)
    {
        return Http::response([
            'model'       => 'deepseek-flash-test',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 300, 'output_tokens' => 15],
        ], 200);
    }

    /**
     * Una respuesta del modelo que pide una herramienta.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    protected function respuesta_con_herramienta($nombre, array $input)
    {
        return Http::response([
            'model'       => 'deepseek-flash-test',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_l5_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 300, 'output_tokens' => 30],
        ], 200);
    }

    /**
     * El modelo contesta las respuestas dadas en orden (las que se agotan repiten la última como un texto neutro).
     *
     * @param  array<int, \Closure>  $respuestas  Cada una devuelve la respuesta HTTP.
     * @return void
     */
    protected function el_modelo_contesta_en_orden(array $respuestas)
    {
        $this->instalar_el_doble_del_modelo();

        $llamadas = 0;

        $this->comportamiento_del_modelo = function () use ($respuestas, &$llamadas) {

            $indice = min($llamadas, count($respuestas) - 1);
            $llamadas++;

            return call_user_func($respuestas[$indice]);
        };
    }

    /** El último mensaje de un pedido como texto. */
    protected function ultimo_mensaje_como_texto(array $pedido)
    {
        return implode("\n", $this->textos($pedido['messages'][count($pedido['messages']) - 1]));
    }

    /**
     * Despierta la tarea del caso real a las 16:58 y devuelve su turno (el assistant pendiente) y la tarea.
     *
     * @return array{assistant: \App\Models\AiMessage, tarea: \App\Models\AiTareaDelAsistente}
     */
    protected function turno_de_la_tarea_a_las_1658()
    {
        $this->ahora('2026-11-21 16:58:00');

        $tarea = $this->tarea_del_asistente([
            'titulo'               => 'Control de efectivo por sucursal',
            'instruccion'          => self::INSTRUCCION_L5,
            'fecha_inicio'         => '2026-11-21',
            'hora'                 => '16:59',
            'franja'               => null,
            'proxima_ejecucion_at' => '2026-11-21 16:59:00',
        ]);

        $this->despertar();

        $ejecuciones = $this->ejecuciones($tarea->id);

        $this->assertCount(1, $ejecuciones, 'El comando no despertó la tarea.');

        return ['assistant' => AiMessage::find($ejecuciones[0]->ai_message_id), 'tarea' => $tarea];
    }

    // ---------------------------------------------------------------------
    // CA15 y CA16
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA15 — El turno desatendido termina con «¿Querés que lo consulte ahora?»: hay un segundo pedido al modelo con la nota «nadie va
     * a contestar» y el texto final es el de la segunda vuelta (sin el ofrecimiento).
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca15_la_tarea_que_ofrece_se_reintenta_y_hace_el_plan_b()
    {
        $turno = $this->turno_de_la_tarea_a_las_1658();

        $this->el_modelo_contesta_en_orden([
            function () { return $this->respuesta_final(self::OFRECE); },
            function () { return $this->respuesta_final(self::HECHO); },
        ]);

        (new ResponderMensajeChatIaJob($turno['assistant']->id))->handle();

        $pedidos = $this->pedidos_al_modelo();

        $this->assertCount(2, $pedidos, 'La respuesta con el ofrecimiento y un solo reintento.');
        $this->assertStringContainsString('nadie va a contestar', $this->ultimo_mensaje_como_texto($pedidos[1]));

        $assistant = $turno['assistant']->fresh();

        $this->assertSame('listo', $assistant->estado);
        $this->assertSame(self::HECHO, (string) $assistant->contenido);
        $this->assertStringNotContainsString('¿Querés que lo consulte ahora?', (string) $assistant->contenido);
    }

    /**
     * CA15 (contraste, hoy ya pasa) — en un turno que escribe el dueño el mismo texto no dispara nada: un solo pedido y la persona lee
     * lo que el modelo escribió.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca15_en_un_turno_normal_el_mismo_texto_no_dispara_nada()
    {
        $this->modelo_contesta(self::OFRECE);

        $this->mandar(['texto' => 'cuánto efectivo hay hoy', 'whatsapp_message_id' => 'wamid.L5NORMAL'])->assertStatus(202);

        $id = (int) AiMessage::where('rol', 'assistant')->orderBy('id', 'DESC')->value('id');

        (new ResponderMensajeChatIaJob($id))->handle();

        $this->assertCount(1, $this->pedidos_al_modelo(), 'Ningún reintento en un turno normal.');
        $this->assertSame(self::OFRECE, (string) AiMessage::find($id)->contenido);
    }

    /**
     * 🔴 CA16 — El system del turno desatendido ya no dice «terminá con UNA pregunta concreta» y trae la hora de ahora (16:58) con cómo
     * saludar según la hora.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca16_el_system_de_la_tarea_trae_la_hora_y_no_manda_a_preguntar()
    {
        $turno = $this->turno_de_la_tarea_a_las_1658();

        $this->modelo_contesta(self::HECHO);

        (new ResponderMensajeChatIaJob($turno['assistant']->id))->handle();

        $pedidos = $this->pedidos_al_modelo();

        $this->assertNotEmpty($pedidos);

        $sistema = implode("\n", $this->textos($pedidos[0]['system']));

        $this->assertStringContainsString('Este turno no lo escribió el dueño', $sistema);
        $this->assertStringNotContainsString('terminá con UNA pregunta concreta', $sistema);
        $this->assertStringContainsString('Ahora son las 16:58', $sistema);
        $this->assertStringContainsString('buenas tardes', $sistema);
    }

    // ---------------------------------------------------------------------
    // CA17 y CA18 — el «sí» a la pregunta con que terminó una tarea
    // ---------------------------------------------------------------------

    /**
     * Deja el resultado de la tarea guardado (termina en la pregunta de K3) y sellado como `plantilla`; reloj a las 17:30.
     *
     * @return object  La fila de la ejecución.
     */
    protected function resultado_con_pregunta_sellado()
    {
        // La tarea del caso real es DIARIA (el aviso de las 21:00): sólo una tarea activa se puede reprogramar (la de una sola vez ya se completó).
        $tarea = $this->tarea_del_asistente([
            'titulo'               => 'Resumen de ventas del día',
            'recurrencia'          => 'diaria',
            'hora'                 => '17:00',
            'proxima_ejecucion_at' => '2026-11-27 17:00:00',
        ]);

        $this->turno_listo($tarea, '2026-11-27 16:58:00', self::PREGUNTA_K3);

        $this->ahora('2026-11-27 17:01:00');

        $this->despertar();

        $ejecucion = $this->ejecuciones($tarea->id)[0];

        $this->assertSame('lista', $ejecucion->estado, 'El turno terminado tiene que quedar lista para entregar.');

        $this->sellar($ejecucion, 'plantilla')->assertStatus(200)->assertJson(['ok' => true]);

        $this->ahora('2026-11-27 17:30:00');

        return $ejecucion;
    }

    /**
     * 🔴 CA17 — El dueño contesta «Si» a la pregunta guardada: el modelo SÍ recibe un pedido (hoy 0: se entrega otra vez lo guardado) y
     * el último mensaje de la persona lleva la nota con el id de la tarea y la herramienta para reprogramarla.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca17_un_si_a_la_pregunta_de_una_tarea_llega_al_modelo_con_la_nota_de_la_tarea()
    {
        $ejecucion = $this->resultado_con_pregunta_sellado();

        $this->el_dueno_escribe('Si', 'Listo, ya lo dejé así.');

        $pedidos = $this->pedidos_al_modelo();

        $this->assertNotEmpty($pedidos, 'Un «Si» contesta la pregunta: el modelo tiene que recibirlo.');

        $ultimo = $this->ultimo_mensaje_como_texto($pedidos[0]);

        $this->assertStringContainsString('[id ' . $ejecucion->tarea_id . ']', $ultimo);
        $this->assertStringContainsString('Resumen de ventas del día', $ultimo);
        $this->assertStringContainsString('reprogramar_tarea_del_asistente', $ultimo);
    }

    /**
     * CA17 (contraste, hoy ya pasa) — con «Buenas» sigue el atajo de siempre: se entrega lo guardado y no se llama al modelo.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca17_un_saludo_sigue_con_el_atajo()
    {
        $this->resultado_con_pregunta_sellado();

        $turno = $this->el_dueno_escribe('Buenas', 'Hola, ¿qué tal?');

        // Misión asistente-diario-20261214-b, Q2 (CA10): el resultado de una tarea entregado por plantilla lleva SIEMPRE su encabezado
        // (título, día y hora de la tarea) delante de lo guardado; el texto guardado sigue completo detrás.
        $this->assertSame(
            "Te dejo lo de tu tarea «Resumen de ventas del día» del viernes 27/11 a las 17:00:\n" . self::PREGUNTA_K3,
            (string) $turno->contenido
        );
        $this->assertCount(0, $this->pedidos_al_modelo(), 'Ante un saludo no se llama al modelo.');
    }

    /**
     * 🔴 CA18 — Con esa nota el modelo pide `reprogramar_tarea_del_asistente` con la instrucción nueva: la tarea queda con esa
     * instrucción (lectura de la base) y no se crea otra ejecución.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca18_el_si_edita_la_tarea_y_no_la_vuelve_a_correr()
    {
        $ejecucion = $this->resultado_con_pregunta_sellado();

        $nueva = 'Resumí las ventas del día y sumá el detalle por método de pago; avisame a las 21:00.';

        $this->el_modelo_contesta_en_orden([
            function () use ($ejecucion, $nueva) {
                return $this->respuesta_con_herramienta('reprogramar_tarea_del_asistente', ['tarea_id' => (int) $ejecucion->tarea_id, 'instruccion' => $nueva]);
            },
            function () { return $this->respuesta_final('Listo, desde ahora la tarea suma el detalle por método de pago.'); },
        ]);

        $this->mandar(['texto' => 'Si', 'whatsapp_message_id' => 'wamid.L5SI'])->assertStatus(202);

        $id = (int) AiMessage::where('rol', 'assistant')->orderBy('id', 'DESC')->value('id');

        (new ResponderMensajeChatIaJob($id))->handle();

        $this->assertNotEmpty($this->pedidos_al_modelo(), 'El «Si» llegó al modelo.');
        $this->assertSame($nueva, (string) $this->fila_de($ejecucion->tarea_id)->instruccion, 'La tarea quedó con la instrucción nueva.');
        $this->assertCount(1, $this->ejecuciones($ejecucion->tarea_id), 'No se creó otra ejecución.');
    }
}
