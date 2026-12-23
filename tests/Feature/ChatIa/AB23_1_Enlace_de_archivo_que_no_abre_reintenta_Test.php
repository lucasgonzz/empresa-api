<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArchivosDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinksDeArchivosIaHelper;
use App\Models\AiArchivo;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261223 (AB1, CA1 a CA4) — un link de archivo inventado reintenta antes de cambiarse por el aviso.
 *
 * EL CASO REAL (3D Tisk, conv 37, msg 34): el asistente escribió «Listo: el Excel con los 388 artículos…» con un link que ninguna
 * herramienta había devuelto. La guarda de archivo prometido no saltó (el texto traía un `https://`) y la persona recibió sólo el aviso
 * de «este link no quedó bien armado», sin archivo.
 *
 * Ningún test sale a la red: Http::fake, con claves e ids de modelo inventados. PHP 7.4.
 *
 * @group chat-ia
 */
class AB23_1_Enlace_de_archivo_que_no_abre_reintenta_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** El uuid del link inventado del caso. */
    const UUID_INVENTADO = 'c18feefd-1111-4222-8333-444455556666';

    /** Lo que escribió el modelo en el caso real, con un link que no existe. */
    const TEXTO_DEL_CASO = 'Listo: el Excel con los 388 artículos que tienen stock y el costo sin cargar, con proveedor, marca, stock, precio y margen. https://api-prueba.comerciocity.com/asistente/archivo/c18feefd-1111-4222-8333-444455556666?t=AbCdEf123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Storage::fake(ArchivosDelAgenteIaHelper::DISCO);

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-ab23',
            'services.deepseek.model'          => 'deepseek-general-ab23',
            'services.deepseek.model_agil'     => 'deepseek-flash-ab23',
            'services.deepseek.model_profundo' => 'deepseek-pro-ab23',
            'services.deepseek.model_vision'   => 'deepseek-vision-ab23',
        ]);

        User::where('id', $this->dueno->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Respuesta del proveedor que termina con un texto.
     *
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return ['model' => 'm', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $texto]], 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    /**
     * La llamada a exportar los artículos con stock y sin costo (el pedido del caso).
     *
     * @return array
     */
    protected function llamada_de_exportar()
    {
        return [
            'model' => 'm', 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 11, 'output_tokens' => 7],
            'content' => [['type' => 'tool_use', 'id' => 'toolu_ab23_' . uniqid(), 'name' => 'exportar_articulos_excel', 'input' => ['filtros' => [
                ['campo' => 'stock', 'operador' => 'mayor', 'valor' => 0],
                ['campo' => 'costo', 'operador' => 'en_blanco'],
            ]]]],
        ];
    }

    /**
     * El turno final que pega el link que devolvió la herramienta (lo lee del `tool_result` que se le mandó).
     *
     * @return \Closure
     */
    protected function con_el_link_de_la_herramienta()
    {
        return function ($request) {

            $link = '';

            foreach ($request->data()['messages'] as $mensaje) {
                if (!is_array($mensaje['content'])) {
                    continue;
                }

                foreach ($mensaje['content'] as $bloque) {
                    if (($bloque['type'] ?? '') === 'tool_result') {
                        $cuerpo = json_decode(is_string($bloque['content']) ? $bloque['content'] : json_encode($bloque['content']), true);

                        if (is_array($cuerpo) && !empty($cuerpo['link'])) {
                            $link = $cuerpo['link'];
                        }
                    }
                }
            }

            return $this->end_turn('Acá está el Excel: ' . $link);
        };
    }

    /**
     * El modelo contesta en orden lo que se le indique (arreglo o función); al agotarse, un 500 para que una llamada de más cuente.
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $paso = 0;

        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        Http::fake([
            'api.deepseek.com/*' => function ($request) use (&$paso, $respuestas) {

                if (!isset($respuestas[$paso])) {
                    $paso++;

                    return Http::response(['error' => ['type' => 'api_error', 'message' => 'se agotó la secuencia (AB23)']], 500);
                }

                $respuesta = $respuestas[$paso];
                $paso++;

                return Http::response(is_callable($respuesta) ? $respuesta($request) : $respuesta, 200);
            },
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los bodies de los pedidos al proveedor, en orden.
     *
     * @return array<int, array>
     */
    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    /**
     * El texto de un turno del payload.
     *
     * @param  array  $mensaje
     * @return string
     */
    protected function texto_del_turno(array $mensaje)
    {
        if (is_string($mensaje['content'])) {
            return $mensaje['content'];
        }

        $textos = [];

        foreach ($mensaje['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * Responde el turno del pedido del caso con el servicio real.
     *
     * @return string
     */
    protected function responder()
    {
        list($conversation, $assistant) = $this->vuelta('pasame un excel de los artículos con stock y sin costo cargado', null, null);

        return (new AsistenteIaService())->responder($conversation, $assistant);
    }

    /**
     * Un artículo del dueño con stock y sin costo, para que la exportación arme algo.
     *
     * @return void
     */
    protected function sembrar_un_articulo()
    {
        DB::table('articles')->insert(['name' => 'zz-ab23 FILAMENTO', 'user_id' => $this->dueno->id, 'status' => 'active', 'stock' => 5, 'cost' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Un archivo real de un negocio; devuelve su link.
     *
     * @param  int  $owner_id
     * @return string
     */
    protected function link_real($owner_id)
    {
        $guardado = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel($owner_id, null, null, [
            'titulo'   => 'Tabla AB23',
            'columnas' => [['clave' => 'nombre', 'etiqueta' => 'Artículo', 'formato' => 'texto']],
            'filas'    => [['nombre' => 'FILAMENTO']],
        ]);

        $this->assertNotEmpty($guardado['link'] ?? null, json_encode($guardado, JSON_UNESCAPED_UNICODE));

        return $guardado['link'];
    }

    /**
     * Otro negocio, con la dirección pública que necesita un link.
     *
     * @return User
     */
    protected function otro_negocio()
    {
        return User::create([
            'name' => 'Otro negocio AB23', 'email' => 'ab23-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'), 'api_url' => 'https://api-otro.comerciocity.com',
        ]);
    }

    /**
     * El uuid y el token de un link.
     *
     * @param  string  $link
     * @return array{0: string, 1: string}
     */
    protected function partes_del_link($link)
    {
        preg_match('~/asistente/archivo/([0-9a-f\-]{36})\?t=([A-Za-z0-9]+)~i', $link, $partes);

        return [$partes[1], $partes[2]];
    }

    // ---------------------------------------------------------------------
    // CA1 y CA2
    // ---------------------------------------------------------------------

    /**
     * CA1: el link inventado sin exportar reintenta con la nota; el reintento arma el archivo y el link final abre.
     *
     * @test
     */
    public function ca1_un_link_inventado_sin_exportar_reintenta_y_el_final_abre()
    {
        $this->sembrar_un_articulo();

        $this->el_modelo_contesta([
            $this->end_turn(self::TEXTO_DEL_CASO),
            $this->llamada_de_exportar(),
            $this->con_el_link_de_la_herramienta(),
        ]);

        $texto = $this->responder();

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'El texto inventado, el reintento que exporta y el texto final. Salió: ' . $texto);

        $mensajes = $bodies[1]['messages'];
        $nota = $this->texto_del_turno($mensajes[count($mensajes) - 1]);

        $this->assertSame('user', $mensajes[count($mensajes) - 1]['role']);
        $this->assertStringContainsString('NO ABRE', $nota);
        $this->assertStringContainsString('exportar_articulos_excel', $nota);
        $this->assertSame('assistant', $mensajes[count($mensajes) - 2]['role']);
        $this->assertSame(self::TEXTO_DEL_CASO, $this->texto_del_turno($mensajes[count($mensajes) - 2]));

        $this->assertStringNotContainsString(LinksDeArchivosIaHelper::AVISO, $texto);
        list($uuid) = $this->partes_del_link($texto);
        $this->assertTrue(AiArchivo::where('uuid', $uuid)->where('user_id', $this->dueno->id)->exists(), 'El link final es de un archivo del dueño.');
    }

    /**
     * CA2: si el reintento tampoco arma el archivo, no hay segundo reintento y queda el aviso de siempre.
     *
     * @test
     */
    public function ca2_si_el_reintento_tampoco_arma_el_archivo_queda_el_aviso()
    {
        $otro_inventado = 'aaaaaaaa-2222-4333-8444-555566667777';

        $this->el_modelo_contesta([
            $this->end_turn(self::TEXTO_DEL_CASO),
            $this->end_turn('Acá va de nuevo: https://api-prueba.comerciocity.com/asistente/archivo/' . $otro_inventado . '?t=ZyXwVu987'),
        ]);

        $texto = $this->responder();

        $this->assertCount(2, $this->bodies_enviados(), 'Un solo reintento.');
        $this->assertStringContainsString(LinksDeArchivosIaHelper::AVISO, $texto);
        $this->assertStringNotContainsString('c18feefd', $texto);
        $this->assertStringNotContainsString($otro_inventado, $texto);
    }

    // ---------------------------------------------------------------------
    // CA3: lo que no dispara (y lo que sí)
    // ---------------------------------------------------------------------

    /**
     * CA3 (a): el link de un archivo real del negocio sale igual, con una sola llamada.
     *
     * @test
     */
    public function ca3_un_link_que_abre_no_reintenta()
    {
        $texto_del_modelo = 'Te paso el de antes: ' . $this->link_real($this->dueno->id);

        $this->el_modelo_contesta([$this->end_turn($texto_del_modelo)]);

        $this->assertSame($texto_del_modelo, $this->responder());
        $this->assertCount(1, $this->bodies_enviados());
    }

    /**
     * CA3 (b): con una exportación ok en el turno no se reintenta; el link inventado lo cambia la defensa de siempre.
     *
     * @test
     */
    public function ca3_con_una_exportacion_ok_no_reintenta()
    {
        $this->sembrar_un_articulo();

        $this->el_modelo_contesta([$this->llamada_de_exportar(), $this->end_turn(self::TEXTO_DEL_CASO)]);

        $texto = $this->responder();

        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el texto: ningún reintento.');
        $this->assertStringContainsString(LinksDeArchivosIaHelper::AVISO, $texto);
    }

    /**
     * CA3 (c): el link real de un archivo de OTRO negocio no abre para éste: se reintenta.
     *
     * @test
     */
    public function ca3_el_link_de_otro_negocio_reintenta()
    {
        $ajeno = $this->link_real($this->otro_negocio()->id);

        $this->el_modelo_contesta([
            $this->end_turn('Acá está: ' . $ajeno),
            $this->end_turn('No pude armarlo desde acá.'),
        ]);

        $this->assertSame('No pude armarlo desde acá.', $this->responder());
        $this->assertCount(2, $this->bodies_enviados());
    }

    // ---------------------------------------------------------------------
    // CA4: el detector
    // ---------------------------------------------------------------------

    /**
     * CA4: el detector y la defensa deciden igual, y la defensa no cambia su salida.
     *
     * @test
     */
    public function ca4_el_detector_coincide_con_la_defensa()
    {
        $dueno_id = (int) $this->dueno->id;

        $propio = $this->link_real($dueno_id);
        $ajeno  = $this->link_real($this->otro_negocio()->id);
        list($uuid_propio, $token_propio) = $this->partes_del_link($propio);
        list($uuid_ajeno) = $this->partes_del_link($ajeno);

        // [texto, no_abre, uuids que la defensa saca]
        $casos = [
            'sin links'         => ['No hay ningún link acá.', false, []],
            'el propio'         => ['Bajalo de ' . $propio, false, []],
            'en cursiva'        => ['_' . $propio . '_', false, []],
            'uuid inexistente'  => [self::TEXTO_DEL_CASO, true, [self::UUID_INVENTADO]],
            'de otro negocio'   => ['Bajalo de ' . $ajeno, true, [$uuid_ajeno]],
        ];

        $this->assertNotSame('', $uuid_propio . $token_propio);

        foreach ($casos as $nombre => $caso) {

            list($texto, $no_abre, $quitados) = $caso;

            $this->assertSame($no_abre, LinksDeArchivosIaHelper::hay_links_que_no_abren($dueno_id, $texto), $nombre);

            $salida = LinksDeArchivosIaHelper::sin_links_que_no_abren($dueno_id, $texto);

            $this->assertSame($quitados, $salida['quitados'], $nombre);

            if (!$no_abre) {
                $this->assertSame($texto, $salida['texto'], $nombre);
            } else {
                $this->assertStringContainsString(LinksDeArchivosIaHelper::AVISO, $salida['texto'], $nombre);
            }
        }
    }
}
