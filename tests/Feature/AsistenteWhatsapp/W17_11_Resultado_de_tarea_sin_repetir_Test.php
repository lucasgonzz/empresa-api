<?php

namespace Tests\Feature\AsistenteWhatsapp;

/**
 * Misión asistente-diario-20261217, unidad A11 (W22): no repetir la pregunta que ya se antepuso.
 *
 * Caso real (WhatsApp, 17-18 del mes): el resultado de una tarea del asistente —una pregunta de conocimiento del
 * negocio— salió por plantilla y el dueño contestó con un «dale». El turno antepuso lo guardado (bien: se entrega
 * porque el dueño no había leído el texto) y, ADEMÁS, el modelo repitió la misma pregunta debajo, pese al aviso de no
 * hacerlo. El dueño la leyó dos veces seguidas.
 *
 * Lo que se pide: de la respuesta del modelo se sacan las oraciones (de 20 caracteres o más) que ya están, iguales
 * una vez normalizadas, en un resultado que ENTRÓ en el mensaje. Lo que la persona no está leyendo arriba no se
 * pierde nunca: una respuesta con contenido propio sale entera y un resultado que no entró no recorta nada.
 *
 * Endpoints y job reales (ResponderMensajeChatIaJob); sólo el modelo es un doble (Http::fake). Mismo arranque que
 * 46_Saludo_despues_de_una_tarea_con_plantilla_Test. La segunda y tercera mitad de CA33 (contenido propio y resultado
 * que no entró) son de no regresión.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains, sin argumentos nombrados.
 */
class W17_11_Resultado_de_tarea_sin_repetir_Test extends TareasDelAsistenteConModeloTestCase
{
    /** El título de la tarea. */
    const TITULO = 'unas preguntas más para conocer tu negocio';

    /** La pregunta que guarda el resultado (la del caso real, sin el nombre de nadie). */
    const PREGUNTA = '¿Qué te preguntan siempre los clientes?';

    /** Lo guardado: una oración de contexto y la pregunta. */
    const RESULTADO = 'Quiero entender mejor cómo trabajás. ¿Qué te preguntan siempre los clientes?';

    /**
     * Deja el resultado listo y sellado por el admin como `plantilla` (el texto completo no salió) y el reloj a las
     * 17:30 del viernes.
     *
     * @param  string  $resultado
     * @return object  La fila de la ejecución.
     */
    protected function resultado_sellado_por_plantilla($resultado = self::RESULTADO)
    {
        $ejecucion = $this->resultado_listo(self::TITULO, $resultado, '17:00');

        $this->sellar($ejecucion, 'plantilla')->assertStatus(200)->assertJson(['ok' => true]);

        $this->ahora('2026-11-27 17:30:00');

        return $ejecucion;
    }

    /**
     * CA33 (a). La pregunta que ya está arriba aparece UNA sola vez en el mensaje, y lo demás que dijo el modelo
     * («Contámelo como te salga…») se conserva.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca33_la_pregunta_antepuesta_no_se_repite_y_lo_demas_se_conserva()
    {
        $ejecucion = $this->resultado_sellado_por_plantilla();

        // RONDA 2 (ajuste autorizado): sólo se saca la ÚLTIMA oración si es la pregunta idéntica; por eso va al final.
        $turno = $this->el_dueno_escribe('Dale', 'Contámelo como te salga, por texto o con un audio. ' . self::PREGUNTA);

        $contenido = (string) $turno->contenido;

        $this->assertSame('listo', $turno->estado);
        $this->assertSame(1, substr_count($contenido, self::PREGUNTA), 'La pregunta aparece una sola vez: ' . $contenido);
        $this->assertStringContainsString('Contámelo como te salga, por texto o con un audio.', $contenido);
        $this->assertStringContainsString('Quiero entender mejor cómo trabajás.', $contenido, 'El resultado antepuesto sigue entero.');
        $this->assertNotEmpty($this->ejecucion_cruda($ejecucion->id)->mostrada_at, 'El resultado se marcó como mostrado.');
    }

    /**
     * CA33 (RONDA 2, ajuste autorizado). Nada se normaliza: la misma pregunta en OTRAS mayúsculas no es idéntica carácter por
     * carácter y se conserva.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca33_la_pregunta_en_otras_mayusculas_no_se_toca()
    {
        $this->resultado_sellado_por_plantilla();

        $turno = $this->el_dueno_escribe('Dale', 'Contámelo como te salga. ' . mb_strtoupper(self::PREGUNTA));

        $this->assertStringContainsString(mb_strtoupper(self::PREGUNTA), (string) $turno->contenido);
    }

    /**
     * CA33 (RONDA 2). Si la pregunta repetida NO es la última oración de la respuesta, no se borra nada.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca33_una_oracion_repetida_que_no_es_la_ultima_no_se_borra()
    {
        $this->resultado_sellado_por_plantilla();

        $turno = $this->el_dueno_escribe('Dale', self::PREGUNTA . ' Contámelo como te salga, por texto o con un audio.');

        $this->assertSame(2, substr_count((string) $turno->contenido, self::PREGUNTA), 'Sólo se saca la última oración: acá no es la última.');
    }

    /**
     * CA33 (no regresión). Una respuesta con contenido propio sale ENTERA: ninguna de sus oraciones está en el
     * resultado, ni siquiera una parecida («¿Qué te preguntan los clientes cada día?»).
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca33_una_respuesta_con_contenido_propio_sale_entera()
    {
        $this->resultado_sellado_por_plantilla();

        $propia = 'Hoy vendiste menos que ayer y el detalle por caja lo tengo listo cuando quieras. ¿Qué te preguntan los clientes cada día? Decime cuál querés ver primero.';

        $turno = $this->el_dueno_escribe('Dale', $propia);

        $contenido = (string) $turno->contenido;

        $this->assertStringEndsWith($propia, $contenido, 'La respuesta del modelo sale tal cual: ' . $contenido);
        $this->assertStringStartsWith("Te dejo lo de tu tarea", $contenido);
    }

    /**
     * CA33 (no regresión). Un resultado que NO entró en el mensaje (la respuesta del modelo ocupa casi todo el
     * espacio) no recorta nada: lo que la persona no está leyendo arriba no se pierde.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function ca33_un_resultado_que_no_entro_no_recorta_nada_de_la_respuesta()
    {
        $ejecucion = $this->resultado_sellado_por_plantilla();

        // Una oración igual a la del resultado, y relleno hasta dejar sin lugar al resultado (el máximo es 4096).
        $larga = self::PREGUNTA . ' ' . trim(str_repeat('Este es el detalle del día número uno. ', 100));

        $this->assertGreaterThan(3600, strlen($larga));

        $turno = $this->el_dueno_escribe('Dale', $larga);

        $this->assertSame($larga, (string) $turno->contenido, 'Sin resultado antepuesto la respuesta sale tal cual.');
        $this->assertNull($this->ejecucion_cruda($ejecucion->id)->mostrada_at, 'El resultado que no entró no se marca como mostrado.');
    }
}
