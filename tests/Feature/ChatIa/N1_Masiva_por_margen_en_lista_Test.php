<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\MargenesPorListaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Category;
use App\Models\MasiveUpdate;
use App\Models\PriceType;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Precios\MasivaPorLista\MasivaPorListaTestCase;

/**
 * Misión asistente-diario-20261213-b (N1) — «Agregale a todos los de este listado el 50 % de margen».
 *
 * El caso real (Ferre Total, 13/12/2026): el dueño pidió el Excel de los artículos con margen 0 en la LISTA
 * GENERAL (salió bien: el filtro `margen_en_lista` se acepta para contar y para el Excel) y después pidió
 * ponerles 50 % a todos. La masiva del asistente rechazó el filtro («sirve solo para contar») y, aunque lo
 * aceptara, no sabía cambiar el margen de UNA lista: el asistente terminó proponiendo ediciones de a uno.
 *
 * Lo que fija este archivo:
 *  - CA1: filtro `margen_en_lista` + cambio `margen_en_lista setear 50` = UNA tarjeta de masiva (ninguna
 *    edición), con el total, los ids y el `update_form` de la lista (`set_percentage_gain_lista_<id>`);
 *  - CA2: al confirmar, el ejecutor real cambia sólo el pivote de esa lista de los alcanzados, deja el precio
 *    recalculado y la masiva queda en el historial con su criterio legible y reversible;
 *  - CA3: entre la tarjeta y el sí, sólo se actualizan los de la tarjeta que SIGUEN cumpliendo el filtro;
 *  - CA4: los errores salen sin tarjeta y con el motivo (lista inexistente, negocio sin listas, cambio de
 *    otro campo con un filtro por lista, y la búsqueda de imágenes sigue sin aceptar el filtro);
 *  - CA5: el schema de la tool declara el campo y la propiedad nuevos AL FINAL (prefijo del caché).
 *
 * El cambio de aserción del test 90 (la masiva ahora acepta el filtro por lista) va con la construcción.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class N1_Masiva_por_margen_en_lista_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;
    use \Tests\Support\AfterCommitComoEnProduccion;

    /** @var \App\Models\User */
    protected $comercio;

    /** @var \App\Models\PriceType */
    protected $general;

    /** @var \App\Models\PriceType */
    protected $lista_mayorista;

    /** @var \App\Models\Article[] */
    protected $articulos = [];

    /** @var string El que tenía el dueño antes del test (se restaura en tearDown). */
    protected $confianza_anterior = 'cauteloso';

    protected function setUp(): void
    {
        parent::setUp();

        $this->ejecutar_after_commit_como_en_produccion();

        Notification::fake();

        config(['services.deepseek.api_key' => null]);

        // Un comercio neutro con listas por artículo (sin IVA ni redondeos), con las listas del caso real.
        $this->comercio = $this->crear_dueno(['listas_de_precio' => 1, 'agente_confianza' => 'cauteloso']);

        $this->general         = PriceType::create(['name' => 'LISTA GENERAL', 'percentage' => 30, 'position' => 1, 'user_id' => $this->comercio->id]);
        $this->lista_mayorista = PriceType::create(['name' => 'MAYORISTA', 'percentage' => 20, 'position' => 2, 'user_id' => $this->comercio->id]);

        // A, B y C con margen 0 en la general; D y E con 30. Todos con costo 1.000 y sin IVA.
        foreach (['A' => 0, 'B' => 0, 'C' => 0, 'D' => 30, 'E' => 30] as $letra => $margen) {

            $this->articulos[$letra] = $this->articulo_con_margen('zz-n1 articulo ' . $letra, $margen);
        }

        $this->recalcular_como_hoy(array_map(function ($articulo) {
            return $articulo->id;
        }, array_values($this->articulos)), $this->comercio->id);
    }

    protected function tearDown(): void
    {
        // El dueño sembrado auto-ejecuta las tarjetas con otra confianza: acá se fija y se restaura.
        DB::table('users')->where('id', $this->comercio->id)->update(['agente_confianza' => $this->confianza_anterior]);

        parent::tearDown();
    }

    /**
     * Un artículo del comercio con costo 1.000, sin IVA, y con su fila de la lista general (margen dado) y la de
     * mayorista (margen 25, para probar que la masiva de la general no la toca).
     *
     * @param  string  $nombre
     * @param  float  $margen_general
     * @return \App\Models\Article
     */
    protected function articulo_con_margen($nombre, $margen_general)
    {
        $articulo = $this->crear_articulo($this->comercio, ['name' => $nombre, 'cost' => 1000, 'iva_id' => null]);

        DB::table('article_price_type')->insert([
            'article_id'    => $articulo->id,
            'price_type_id' => $this->general->id,
            'percentage'    => $margen_general,
        ]);

        DB::table('article_price_type')->insert([
            'article_id'    => $articulo->id,
            'price_type_id' => $this->lista_mayorista->id,
            'percentage'    => 25,
        ]);

        return $articulo;
    }

    /**
     * Conversación del dueño con su assistant pendiente.
     *
     * @return array [AiConversation, AiMessage]
     */
    protected function conversacion()
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Agregale a todos los de este listado el 50 % de margen',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * El pedido del caso: filtro margen 0 en la lista general + cambio «margen de la general = 50».
     *
     * @param  array  $pisar  Claves de primer nivel para pisar (filtros / cambios).
     * @return array
     */
    protected function input_del_caso(array $pisar = [])
    {
        return array_merge([
            'filtros' => [['campo' => 'margen_en_lista', 'operador' => 'igual', 'valor' => 0, 'lista' => 'general']],
            'cambios' => [['campo' => 'margen_en_lista', 'operacion' => 'setear', 'valor' => 50, 'lista' => 'general']],
        ], $pisar);
    }

    /**
     * Corre la tool real y devuelve su contenido decodificado.
     *
     * @param  array  $input
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @return array
     */
    protected function proponer_por_la_tool(array $input, $conversation, $assistant)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_actualizacion_masiva', $input, $conversation, $assistant);

        $contenido = json_decode($resultado['content'], true);

        $this->assertIsArray($contenido, 'La tool tiene que devolver un JSON: ' . $resultado['content']);

        return $contenido;
    }

    /**
     * Confirma la tarjeta con el ejecutor real (el mismo que el clic del endpoint) y deja correr las tandas de la
     * masiva como las correría el worker.
     *
     * @param  AiConversation  $conversation
     * @param  int  $tarjeta_id
     * @return array [resultado del ejecutor, MasiveUpdate ya procesada]
     */
    protected function confirmar($conversation, $tarjeta_id)
    {
        Queue::fake();

        $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);

        $resultado = PropuestaActualizacionMasivaIaHelper::ejecutar($contexto, AiMessageAction::find($tarjeta_id));

        $this->assertArrayHasKey('masive_update_id', $resultado, 'El ejecutor tiene que dejar la masiva en cola: ' . json_encode($resultado));

        $respuesta_simulada = new class($resultado['masive_update_id']) {

            /** @var int */
            protected $id;

            public function __construct($id)
            {
                $this->id = $id;
            }

            public function getStatusCode()
            {
                return 200;
            }

            public function json($clave)
            {
                return $this->id;
            }
        };

        $this->terminar_masiva_de_calculo($respuesta_simulada);

        return [$resultado, MasiveUpdate::find($resultado['masive_update_id'])];
    }

    /**
     * CA1 — Una sola tarjeta de masiva con los tres artículos de margen 0, el cambio de la lista y el total.
     *
     * @test
     */
    public function ca1_el_filtro_y_el_cambio_por_lista_arman_una_sola_tarjeta()
    {
        $this->assertTrue(MargenesPorListaIaHelper::aplica(\App\Models\User::find($this->comercio->id)), 'El fixture tiene que ser un negocio con listas.');

        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool($this->input_del_caso(), $conversation, $assistant);

        $this->assertTrue($contenido['ok'], json_encode($contenido));

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)->get();

        $this->assertCount(1, $tarjetas, 'Tiene que haber UNA tarjeta para todos.');
        $this->assertSame(AiMessageAction::TIPO_ACTUALIZACION_MASIVA, $tarjetas[0]->tipo);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->where('tipo', AiMessageAction::TIPO_EDICION)->count(), 'Nada de ediciones de a uno.');

        $datos = $tarjetas[0]->datos;

        $this->assertSame(3, (int) $datos['total_estimado']);

        $esperados = [(int) $this->articulos['A']->id, (int) $this->articulos['B']->id, (int) $this->articulos['C']->id];
        sort($esperados);

        $ids = array_map('intval', $datos['articulo_ids']);
        sort($ids);

        $this->assertSame($esperados, $ids, 'La tarjeta lleva los ids de A, B y C.');

        $this->assertEquals(
            [['type' => 'number', 'key' => 'set_percentage_gain_lista_' . $this->general->id, 'value' => 50]],
            $datos['update_form']
        );

        $cambio = null;

        foreach ($tarjetas[0]->presentacion['renglones'] as $renglon) {

            if ($renglon['etiqueta'] === 'Cambio') {
                $cambio = $renglon['valor'];
            }
        }

        $this->assertNotNull($cambio, 'La tarjeta tiene un renglón «Cambio».');
        $this->assertStringContainsString('Margen en la lista LISTA GENERAL', $cambio);
        $this->assertStringContainsString('50 %', $cambio);
    }

    /**
     * CA2 — Al confirmar cambian sólo A, B y C en la general: 50 %, precio 1.500, la mayorista y D, E intactos; la masiva
     * queda en el historial con su criterio legible y se revierte.
     *
     * @test
     */
    public function ca2_confirmar_cambia_la_general_de_los_alcanzados_y_se_puede_revertir()
    {
        foreach (['A', 'B', 'C'] as $letra) {

            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->general->id), 0, 1000, 0, 'Fixture ' . $letra);
            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->lista_mayorista->id), 25, 1250, 0, 'Fixture mayorista ' . $letra);
        }

        foreach (['D', 'E'] as $letra) {

            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->general->id), 30, 1300, 0, 'Fixture ' . $letra);
        }

        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool($this->input_del_caso(), $conversation, $assistant);

        $this->assertTrue($contenido['ok'], json_encode($contenido));

        list($resultado, $masiva) = $this->confirmar($conversation, $contenido['tarjeta_id']);

        $this->assertSame('completed', $masiva->status, (string) $masiva->error_message);

        foreach (['A', 'B', 'C'] as $letra) {

            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->general->id), 50, 1500, 0, 'Tras la masiva ' . $letra);
            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->lista_mayorista->id), 25, 1250, 0, 'La mayorista de ' . $letra . ' no cambia');
        }

        foreach (['D', 'E'] as $letra) {

            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->general->id), 30, 1300, 0, 'Fuera del filtro ' . $letra);
        }

        $this->assertStringContainsString('margen_en_lista', (string) $masiva->criteria_json, 'El historial tiene que decir el criterio por su nombre.');

        $this->revertir($masiva);

        foreach (['A', 'B', 'C'] as $letra) {

            $this->afirmar_pivote($this->pivote($this->articulos[$letra]->id, $this->general->id), 0, 1000, 0, 'Revertida ' . $letra);
        }
    }

    /**
     * CA3 — Entre la tarjeta y el sí: A sube a 20 (ya no cumple) y entra un artículo nuevo F con margen 0 (no estaba en
     * la tarjeta). Se actualizan sólo B y C.
     *
     * @test
     */
    public function ca3_confirmar_actualiza_solo_los_de_la_tarjeta_que_siguen_cumpliendo()
    {
        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool($this->input_del_caso(), $conversation, $assistant);

        $this->assertTrue($contenido['ok'], json_encode($contenido));

        DB::table('article_price_type')
            ->where('article_id', $this->articulos['A']->id)
            ->where('price_type_id', $this->general->id)
            ->update(['percentage' => 20]);

        $nuevo = $this->articulo_con_margen('zz-n1 articulo F', 0);

        list($resultado, $masiva) = $this->confirmar($conversation, $contenido['tarjeta_id']);

        $this->assertStringContainsString('2 artículos', $resultado['texto'], 'Se encolan 2 (queued_count = 2): B y C.');
        $this->assertSame('completed', $masiva->status, (string) $masiva->error_message);

        $this->assertEqualsWithDelta(20, $this->pivote($this->articulos['A']->id, $this->general->id)['percentage'], 0.005, 'A ya no cumplía: queda en 20.');
        $this->assertEqualsWithDelta(50, $this->pivote($this->articulos['B']->id, $this->general->id)['percentage'], 0.005);
        $this->assertEqualsWithDelta(50, $this->pivote($this->articulos['C']->id, $this->general->id)['percentage'], 0.005);
        $this->assertEqualsWithDelta(0, $this->pivote($nuevo->id, $this->general->id)['percentage'], 0.005, 'F no estaba en la tarjeta: no se toca.');
    }

    /**
     * CA4 — Errores sin tarjeta y con el motivo.
     *
     * @test
     */
    public function ca4_los_errores_salen_sin_tarjeta_y_con_el_motivo()
    {
        list($conversation, $assistant) = $this->conversacion();

        // Lista inexistente: el error trae los nombres de las listas, no el viejo «sirve solo para contar».
        $inexistente = $this->proponer_por_la_tool($this->input_del_caso([
            'filtros' => [['campo' => 'margen_en_lista', 'operador' => 'igual', 'valor' => 0, 'lista' => 'minorista']],
        ]), $conversation, $assistant);

        $this->assertArrayHasKey('error', $inexistente, json_encode($inexistente));
        $this->assertStringNotContainsString('sirve solo para contar', $inexistente['error']);
        $this->assertStringContainsString('LISTA GENERAL', json_encode($inexistente, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('MAYORISTA', json_encode($inexistente, JSON_UNESCAPED_UNICODE));

        // Filtro por lista + cambio de otro campo: no se admite (los análisis previos contarían el catálogo entero).
        $otro_campo = $this->proponer_por_la_tool($this->input_del_caso([
            'cambios' => [['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 10]],
        ]), $conversation, $assistant);

        $this->assertArrayHasKey('error', $otro_campo, json_encode($otro_campo));
        $this->assertStringContainsString('sólo cambia el margen de una lista', $otro_campo['error']);

        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Los errores no dejan tarjeta.');

        // La búsqueda de imágenes sigue sin aceptar el filtro por lista, y lo dice.
        // Se llama a la tool de imágenes, no a la masiva.
        $resultado = HerramientasDeCarga::ejecutar('proponer_imagenes_para_articulos', [
            'filtros' => [['campo' => 'margen_en_lista', 'operador' => 'igual', 'valor' => 0, 'lista' => 'general']],
        ], $conversation, $assistant);

        $contenido_imagenes = json_decode($resultado['content'], true);

        $this->assertArrayHasKey('error', $contenido_imagenes, $resultado['content']);
        $this->assertStringContainsString('búsqueda de imágenes', $contenido_imagenes['error']);
    }

    /**
     * CA4 (negocio sin listas) — el cambio por lista en un comercio que no trabaja con listas dice el motivo.
     *
     * @test
     */
    public function ca4_un_negocio_sin_listas_recibe_el_motivo_de_por_que_no_aplica()
    {
        DB::table('users')->where('id', $this->comercio->id)->update(['listas_de_precio' => 0]);

        $categoria = Category::create(['name' => 'Adhesivos N1', 'user_id' => $this->comercio->id]);

        $this->articulos['A']->category_id = $categoria->id;
        $this->articulos['A']->save();

        list($conversation, $assistant) = $this->conversacion();

        $contenido = $this->proponer_por_la_tool([
            'filtros' => [['campo' => 'categoria', 'operador' => 'igual', 'valor' => 'Adhesivos N1']],
            'cambios' => [['campo' => 'margen_en_lista', 'operacion' => 'setear', 'valor' => 50, 'lista' => 'general']],
        ], $conversation, $assistant);

        $motivo = MargenesPorListaIaHelper::motivo_si_no_aplica(\App\Models\User::find($this->comercio->id));

        $this->assertNotNull($motivo, 'El fixture es un negocio sin listas.');
        $this->assertArrayHasKey('error', $contenido, json_encode($contenido));
        $this->assertStringContainsString($motivo, $contenido['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA5 — El schema: `margen_en_lista` es el último valor del enum de `campo`, `lista` la última propiedad de los
     * cambios y la descripción cuenta que es UNA tarjeta para todos.
     *
     * @test
     */
    public function ca5_el_schema_declara_el_campo_y_la_propiedad_al_final()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(false) as $herramienta) {

            if ($herramienta['name'] === 'proponer_actualizacion_masiva') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion);

        $items = $definicion['input_schema']['properties']['cambios']['items'];

        $enum = $items['properties']['campo']['enum'];

        $this->assertSame('margen_en_lista', end($enum), 'El campo nuevo va AL FINAL del enum (prefijo del caché).');

        $propiedades = array_keys($items['properties']);

        /*
         * Misión soporte-t254-m87: `base_del_importe` se sumó DESPUÉS de `lista` (lo nuevo va al final por el prefijo del caché).
         * La regla se mantiene: ahora lo último es `base_del_importe` y `lista` sigue presente, inmediatamente anterior.
         */
        $this->assertSame('base_del_importe', end($propiedades), 'La propiedad nueva va AL FINAL de los cambios.');
        $this->assertSame('lista', $propiedades[count($propiedades) - 2], 'lista sigue presente y es la inmediata anterior.');

        $this->assertStringContainsString('UNA tarjeta para todos', $definicion['description']);
    }
}
