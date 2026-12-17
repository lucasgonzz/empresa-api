<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Tests\Feature\Agenda\AgendaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A14 (W15 y W10): dos indicaciones al modelo.
 *
 * W15 — el color. Un dueño buscó «latex blanco 4» y no apareció nada: los látex de 4 litros del negocio no declaran
 * el color en el nombre («LATEX YAPEYU 4 LTS INT/EXT»). El asistente contestó que no había, cuando sí había látex de 4
 * litros (sin color en el nombre). Ahora, si una búsqueda con un color no trae nada, se repite sin el color y se
 * devuelven (`sin_color_en_el_nombre`, hasta 10) los que no nombran NINGÚN color, con una nota que le dice al modelo
 * que los muestre aclarando que el nombre no dice el color y que no diga que «son de color» ni que «no hay».
 *
 * W10 — el gasto de la tarea. Para marcar hecha una tarea el asistente le preguntó a la persona cómo había pagado
 * antes de llamar a la herramienta, aunque la tarea no tenía gasto asociado. El servidor ya estaba bien (sin gasto
 * asociado arma la tarjeta; con gasto y sin datos devuelve `faltan`): lo que inducía la pregunta era la descripción de
 * la herramienta. Cambia la oración: sólo con tarea_id, y si hace falta el gasto lo pide la respuesta.
 *
 * Son indicaciones: los tests miran lo que recibe el modelo (el resultado de la consulta y la descripción de la
 * herramienta) y lo que hace el servidor. Las búsquedas que sí encuentran, y el marcar hecha sin gasto y con gasto, son
 * de no regresión.
 *
 * @group w17
 */
class W17_14_Color_y_gasto_de_la_tarea_Test extends AgendaTestCase
{
    /** @var \App\Models\User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-w17-14', 'broadcasting.default' => 'null']);

        $this->dueno = \App\Models\User::where('email', \Database\Seeders\testing\TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();

        // Las tarjetas esperan el sí (en «directo» se ejecutarían solas y no se vería la propuesta).
        $this->dueno->forceFill(['agente_confianza' => 'cauteloso'])->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Un artículo del negocio.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function articulo_llamado($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 12000,
            'price'       => 12000,
            'cost'        => 8000,
            'stock'       => 4,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Los dos látex del caso real (ninguno dice «blanco»; el segundo sí nombra un color: ébano).
     *
     * @return void
     */
    protected function latex_de_4_litros()
    {
        $this->articulo_llamado('LATEX YAPEYU 4 LTS INT/EXT');
        $this->articulo_llamado('LATEX EXT 4 LTS EBANO');
    }

    /**
     * Una conversación con su assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre una herramienta por el despacho real y devuelve su cuerpo decodificado.
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @param  string  $pedido
     * @return array{0: array, 1: \App\Models\AiConversation}
     */
    protected function correr($herramienta, array $input, $pedido = 'Buscame algo')
    {
        list($conversation, $assistant) = $this->conversacion($pedido);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_w17_14_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return [$cuerpo, $conversation];
    }

    /**
     * Los nombres de los artículos que devolvió una consulta de stock, sea cual sea la forma del cuerpo.
     *
     * @param  array  $filas
     * @return array<int, string>
     */
    protected function nombres($filas)
    {
        return array_values(array_map(function ($fila) {
            return is_array($fila) && isset($fila['nombre']) ? (string) $fila['nombre'] : '';
        }, $filas));
    }

    /**
     * La definición (nombre, descripción, esquema) de una herramienta, como la recibe el modelo.
     *
     * @param  string  $nombre
     * @return array
     */
    protected function definicion_de($nombre)
    {
        foreach ((new AsistenteIaService())->build_tools(true, false) as $herramienta) {
            if ($herramienta['name'] === $nombre) {
                return $herramienta;
            }
        }

        $this->fail('La herramienta ' . $nombre . ' no está declarada.');
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA36. «latex blanco 4» con «LATEX YAPEYU 4 LTS INT/EXT» y «LATEX EXT 4 LTS EBANO» en el negocio: vuelve el primero
     * en `sin_color_en_el_nombre` y NO el segundo (que nombra otro color), con una nota que le dice al modelo cómo
     * contestar.
     *
     * @test
     */
    public function ca36_sin_resultados_con_un_color_vuelven_los_que_no_nombran_ningun_color()
    {
        $this->latex_de_4_litros();

        list($cuerpo) = $this->correr('consultar_stock_de_articulos', ['busqueda' => 'latex blanco 4']);

        $this->assertArrayHasKey('sin_color_en_el_nombre', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));

        $nombres = $this->nombres($cuerpo['sin_color_en_el_nombre']);

        $this->assertContains('LATEX YAPEYU 4 LTS INT/EXT', $nombres);
        $this->assertNotContains('LATEX EXT 4 LTS EBANO', $nombres, 'El que nombra otro color no es «sin color».');

        $nota = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);

        $this->assertMatchesRegularExpression('/el nombre no dice el color/iu', $nota);
        $this->assertMatchesRegularExpression('/no digas que son de color ni que no hay/iu', $nota);
    }

    /**
     * CA36 (no regresión). Las búsquedas que SÍ encuentran no cambian de forma: «latex ebano 4» (el color está en un
     * nombre), «latex 4» (sin color) y «latex yapeyu 4» devuelven sus artículos y ningún `sin_color_en_el_nombre`.
     *
     * @test
     */
    public function ca36_las_busquedas_que_encuentran_no_traen_la_clave_nueva()
    {
        $this->latex_de_4_litros();

        foreach (['latex ebano 4' => 'LATEX EXT 4 LTS EBANO', 'latex 4' => 'LATEX YAPEYU 4 LTS INT/EXT', 'latex yapeyu 4' => 'LATEX YAPEYU 4 LTS INT/EXT'] as $busqueda => $esperado) {
            list($cuerpo) = $this->correr('consultar_stock_de_articulos', ['busqueda' => $busqueda]);

            $this->assertArrayNotHasKey('sin_color_en_el_nombre', $cuerpo, 'Con «' . $busqueda . '»: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));

            $filas = isset($cuerpo['articulos']) ? $cuerpo['articulos'] : $cuerpo;

            $this->assertContains($esperado, $this->nombres($filas), 'Con «' . $busqueda . '» se encuentra el artículo.');
        }
    }

    /**
     * CA36 (no regresión). Si ni sacando el color hay algo, no se inventa nada: sin la clave nueva, como hoy.
     *
     * @test
     */
    public function ca36_si_tampoco_hay_sin_el_color_no_hay_clave_nueva()
    {
        $this->latex_de_4_litros();

        list($cuerpo) = $this->correr('consultar_stock_de_articulos', ['busqueda' => 'cemento blanco 50']);

        $this->assertArrayNotHasKey('sin_color_en_el_nombre', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA37. La descripción de `proponer_marcar_tarea_hecha` ya no dice «hay que decir cómo se pagó» y le indica al
     * modelo llamarla sólo con tarea_id y no preguntar por el gasto antes.
     *
     * @test
     */
    public function ca37_la_descripcion_manda_llamarla_solo_con_tarea_id_y_no_preguntar_por_el_gasto()
    {
        $descripcion = (string) $this->definicion_de('proponer_marcar_tarea_hecha')['description'];

        $this->assertStringNotContainsString('hay que decir cómo se pagó', $descripcion);
        $this->assertMatchesRegularExpression('/s[oó]lo con tarea_id/iu', $descripcion);
        $this->assertMatchesRegularExpression('/nunca preguntes por el gasto antes de llamarla/iu', $descripcion);
    }

    /**
     * CA37 (no regresión). Marcar hecha una tarea SIN gasto asociado, sólo con tarea_id, arma la tarjeta; con gasto
     * asociado y sin más datos, la respuesta pide el gasto en `faltan` y no arma nada.
     *
     * @test
     */
    public function ca37_el_servidor_arma_la_tarjeta_sin_gasto_y_pide_el_gasto_cuando_la_tarea_lo_tiene()
    {
        // Sin gasto asociado: la tarjeta sale sólo con tarea_id.
        $sin_gasto = $this->crear_tarea(['detalle' => 'Barrer el deposito W17', 'fecha_realizacion' => Carbon::today()->format('Y-m-d')]);

        list($respuesta, $conversation) = $this->correr('proponer_marcar_tarea_hecha', ['tarea_id' => $sin_gasto->id], 'Ya barrí el depósito');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertSame('tarea_completar', $respuesta['tipo']);
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        // Con gasto asociado y sin decir cómo se pagó: la respuesta lo pide y no hay tarjeta.
        $con_gasto = $this->crear_tarea_con_gasto(5000, ['fecha_realizacion' => Carbon::today()->format('Y-m-d')]);

        list($respuesta, $conversation) = $this->correr('proponer_marcar_tarea_hecha', ['tarea_id' => $con_gasto->id], 'Ya pagué el alquiler');

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan'], 'El servidor pide el gasto en faltan: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA36 (RONDA 2). Un nombre que contiene el color pedido en otro género («LATEX BLANCA 4 LTS» para «blanco») nunca se descarta:
     * vuelve como resultado, no se lo trata como «sin color».
     *
     * @test
     */
    public function ca36_un_nombre_con_el_color_pedido_en_otro_genero_no_se_descarta()
    {
        $this->latex_de_4_litros();
        $this->articulo_llamado('LATEX BLANCA 4 LTS');

        list($cuerpo) = $this->correr('consultar_stock_de_articulos', ['busqueda' => 'latex blanco 4']);

        // Corre DESPUÉS de los parecidos (que ofrecen la «BLANCA»): el nombre con el color pedido nunca desaparece del resultado
        // ni se lo trata como «sin color en el nombre».
        $this->assertStringContainsString('LATEX BLANCA 4 LTS', json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('sin_color_en_el_nombre', $cuerpo);
    }

    /**
     * CA36 (RONDA 2). «Arena» y «naranja» ya no cuentan como colores de la búsqueda: «masilla arena 4» se busca como está y no activa
     * la lista de «sin color en el nombre».
     *
     * @test
     */
    public function ca36_arena_no_es_un_color_basico_y_no_activa_la_lista()
    {
        $this->latex_de_4_litros();

        list($cuerpo) = $this->correr('consultar_stock_de_articulos', ['busqueda' => 'latex arena 4']);

        $this->assertArrayNotHasKey('sin_color_en_el_nombre', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    }
}
