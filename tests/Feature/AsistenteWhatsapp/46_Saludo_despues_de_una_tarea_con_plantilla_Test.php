<?php

namespace Tests\Feature\AsistenteWhatsapp;

/**
 * Misión asistente-diario-20261201 (P4a, CA14 y CA15) — UN SALUDO NO SE CONTESTA CON LO GUARDADO REPETIDO.
 *
 * 🔴 EL CASO REAL (San Blas, WhatsApp, mensaje 132): el resultado de una tarea del asistente (una pregunta del
 * onboarding) salió por plantilla —la ventana de 24 h estaba cerrada— y el dueño contestó «Buenas». El turno
 * entregó el texto guardado (como manda la enmienda 1 de agente-tareas-programadas) y, ADEMÁS, llamó al
 * modelo: éste, viendo la misma pregunta en su contexto, la volvió a escribir entera y le pegó otra. El dueño
 * recibió la pregunta dos veces seguidas.
 *
 * Contrato nuevo: si lo único que escribe el dueño es un saludo o un acuse («Buenas», «Dale», «Que bueno») y lo
 * guardado termina en una pregunta, ya alcanza con lo guardado: la respuesta del turno ES el texto guardado,
 * exacto, y NO se llama al modelo. Con un pedido real («Buenas, ¿cuánto vendí hoy?») todo sigue como hoy: el
 * texto guardado primero y la respuesta del modelo después.
 *
 * 🔴 Endpoints y job reales (ResponderMensajeChatIaJob); sólo el modelo es un doble (Http::fake). Cola fakeada y
 * reloj fijo (TareasDelAsistenteTestCase). Mismo arranque que el test 36 (resultado listo y sellado por el admin).
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains, sin argumentos nombrados.
 */
class Saludo_despues_de_una_tarea_con_plantilla_Test extends TareasDelAsistenteConModeloTestCase
{
    /** El título de la tarea de onboarding del caso real. */
    const TITULO = 'unas preguntas más para conocer tu negocio';

    /** Lo guardado: una pregunta del onboarding (termina en «?» antes del cierre). */
    const PREGUNTA_GUARDADA = 'Fabián, ¿con qué proveedores trabajás y por qué? Contestame con un audio si querés.';

    /** Lo que diría el doble del modelo si se lo llamara: nada que se parezca a lo guardado. */
    const RESPUESTA_DEL_DOBLE = 'Hola Fabián, ¡qué bueno verte por acá!';

    /**
     * asistente-diario-20261214-b (Q2, CA10 del PLAN): el encabezado que ahora lleva SIEMPRE el resultado entregado (tarea de
     * `resultado_sellado_por_plantilla()`, 17:00 del viernes 27/11/2026).
     */
    const ENCABEZADO = "Te dejo lo de tu tarea «unas preguntas más para conocer tu negocio» del viernes 27/11 a las 17:00:\n";

    /**
     * Deja el resultado listo y sellado por el admin como `plantilla` (el texto completo no salió). Reloj a las
     * 17:02 del viernes.
     *
     * @return object  La fila de la ejecución.
     */
    protected function resultado_sellado_por_plantilla()
    {
        $ejecucion = $this->resultado_listo(self::TITULO, self::PREGUNTA_GUARDADA, '17:00');

        $this->sellar($ejecucion, 'plantilla')->assertStatus(200)->assertJson(['ok' => true]);

        return $ejecucion;
    }

    /**
     * 🔴 CA14: con el resultado guardado (plantilla) y un «Buenas» del dueño, el contenido del turno es EL TEXTO
     * GUARDADO, exacto (sin `"\n\n"` ni la respuesta del doble); el modelo no recibe ningún pedido; y la ejecución
     * queda con `mostrada_at`. Hoy el contenido es lo guardado + «\n\n» + la respuesta del modelo.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function un_saludo_recibe_solo_lo_guardado_sin_llamar_al_modelo()
    {
        $ejecucion = $this->resultado_sellado_por_plantilla();

        $this->ahora('2026-11-27 17:30:00');

        $turno = $this->el_dueno_escribe('Buenas', self::RESPUESTA_DEL_DOBLE);

        $this->assertSame('listo', $turno->estado);
        // CA10 (Q2): lo guardado sale con su encabezado (sigue sin la respuesta del modelo).
        $this->assertSame(self::ENCABEZADO . self::PREGUNTA_GUARDADA, (string) $turno->contenido, 'La respuesta es sólo lo guardado (con su encabezado), sin la respuesta del modelo.');
        $this->assertStringNotContainsString(self::RESPUESTA_DEL_DOBLE, (string) $turno->contenido);

        $this->assertCount(0, $this->pedidos_al_modelo(), 'Ante un saludo no se llama al modelo.');

        $this->assertSame('2026-11-27 17:30:00', $this->ejecucion_cruda($ejecucion->id)->mostrada_at, 'El resultado se marca como mostrado.');
    }

    /**
     * CA15 (primera mitad, hoy ya pasa): el saludo trae un pedido real. La respuesta EMPIEZA con lo guardado y
     * sigue con la del modelo, como hoy; el modelo sí se llama.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function un_saludo_con_pregunta_sigue_como_hoy()
    {
        $this->resultado_sellado_por_plantilla();

        $this->ahora('2026-11-27 17:30:00');

        $turno = $this->el_dueno_escribe('Buenas, ¿cuánto vendí hoy?', self::RESPUESTA_DEL_DOBLE);

        // CA10 (Q2): empieza con el encabezado y lo guardado.
        $this->assertStringStartsWith(self::ENCABEZADO . self::PREGUNTA_GUARDADA, (string) $turno->contenido, 'Empieza con lo guardado (con su encabezado).');
        $this->assertStringContainsString(self::RESPUESTA_DEL_DOBLE, (string) $turno->contenido, 'Sigue la respuesta del modelo.');
        $this->assertGreaterThan(strlen(self::PREGUNTA_GUARDADA), strpos((string) $turno->contenido, self::RESPUESTA_DEL_DOBLE));

        $this->assertNotEmpty($this->pedidos_al_modelo(), 'Con un pedido real el modelo sí contesta.');
    }
}
