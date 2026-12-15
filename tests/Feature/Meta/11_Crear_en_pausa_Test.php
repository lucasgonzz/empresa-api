<?php

namespace Tests\Feature\Meta;

use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeMeta;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ETAPA E1 — CA1 (herramientas), CA4, CA11, CA18 y las escrituras libres del
 * plan D6/D7: el agente crea y edita TODO EN PAUSA y no tiene ninguna herramienta que active ni suba plata.
 *
 * Contrato que fija:
 *   - Con `services.meta.anuncios_disponibles` prendido, `build_tools()` ofrece las 4 herramientas de hoy y, a
 *     continuación y en este orden, las 14 nuevas: lecturas (`buscar_intereses_en_meta`,
 *     `buscar_ubicaciones_en_meta`, `estimar_publico_en_meta`, `consultar_campanas_en_meta`,
 *     `consultar_publicos_en_meta`, `consultar_metricas_de_anuncios`), escrituras libres (`armar_embudo_en_meta`,
 *     `crear_publico_en_meta`, `editar_conjunto_en_meta`, `subir_video_a_meta`, `crear_anuncio_en_meta`,
 *     `pausar_en_meta`) y las dos que dejan tarjeta (`proponer_gasto_en_meta`, `proponer_lista_de_clientes_en_meta`).
 *     Todo lo anterior queda igual (no mueve el prefijo del caché). La descripción del rendimiento deja de derivar
 *     al «Administrador de anuncios» sólo con el interruptor prendido.
 *   - `HerramientasDeMeta::escribe()` es true para las 6 escrituras libres, las 2 tarjetas, proponer y cancelar
 *     (en un turno desatendido se rechazan con «En un turno programado no podés hacer esto…»).
 *   - Ninguna herramienta manda `status=ACTIVE`, ni `daily_budget`, `spend_cap`, `lifetime_budget`, `end_time` o
 *     `bid_amount` a un id suelto (`[0-9]+`): eso es de la tarjeta `gasto_meta`. Las herramientas inventadas
 *     (`activar_campana`, `subir_presupuesto`…) vuelven `is_error` sin pedidos.
 *   - `pausar_en_meta {objeto_id, motivo}` manda `POST <id> {status: PAUSED}`; `editar_conjunto_en_meta
 *     {conjunto_id, nombre?, segmentacion?}` manda `POST <id> {name?, targeting?}` y sólo edita lo que armó el
 *     asistente (registro `meta_objetos_publicitarios`).
 *   - Anti-duplicado (D7): si crear una campaña vuelve 5xx sin cuerpo (o 2xx sin id), ANTES de reintentar se lee
 *     `GET act_301/campaigns?filtering=[{"field":"name","operator":"EQUAL","value":<nombre>}]` y, si aparece una
 *     creada en los últimos 2 minutos, se registra ESA y no hay un segundo POST. Si la lectura falla, no se
 *     escribe más y se avisa «revisá tu Administrador de anuncios».
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta.
 *
 * @group meta
 */
class Crear_en_pausa_Test extends MetaTestCase
{
    /**
     * Los nombres de las definiciones que `HerramientasDeMeta::definiciones()` ofrece.
     *
     * @param  bool  $solo_lecturas
     * @return array<int,string>
     */
    protected function nombres_de_definiciones($solo_lecturas = false)
    {
        return array_map(function ($definicion) {
            return $definicion['name'];
        }, HerramientasDeMeta::definiciones($solo_lecturas));
    }

    /**
     * 🔴 CA1. Con el interruptor prendido se ofrecen las 4 de hoy + las 14 nuevas, en orden y al final, sin mover lo
     * anterior; cada definición trae descripción y esquema; el interruptor apagado las saca; y las que escriben
     * quedan marcadas en `escribe()`.
     *
     * @group meta
     * @test
     */
    public function herramientas_segun_el_interruptor()
    {
        $this->conector_con_anuncios();
        $this->fake_meta();

        $turno = $this->turno_del_agente();
        $con_anuncios = $this->nombres_de_herramientas($turno);

        // Etapas E3 y E4 de la misión: las herramientas de videos y guiones se suman al final (después de las 14), así que el
        // prefijo de las 4 + 14 no se mueve; sólo cambia cuántas hay al final.
        $de_videos = $this->herramientas_de_videos();
        $cantidad = 18 + count($de_videos);

        $this->assertSame(
            array_merge(self::HERRAMIENTAS, $this->herramientas_de_anuncios(), $de_videos),
            array_slice($con_anuncios, -$cantidad),
            'Al final de build_tools(): las 4 de hoy, las 14 nuevas y las de videos, en el orden del plan.'
        );
        $this->assertCount(14, $this->herramientas_de_anuncios());
        $this->assertSame(array_merge(self::HERRAMIENTAS, $this->herramientas_de_anuncios(), $de_videos), HerramientasDeMeta::nombres());

        foreach ($this->herramientas_de_anuncios() as $nombre) {
            $this->assertTrue(HerramientasDeMeta::maneja($nombre), $nombre . ' tiene que estar en HerramientasDeMeta.');
        }

        // Cada definición nueva trae descripción y esquema de entrada.
        foreach (HerramientasDeMeta::definiciones() as $definicion) {
            $this->assertNotSame('', trim((string) $definicion['description']), $definicion['name'] . ' necesita descripción.');
            $this->assertSame('object', $definicion['input_schema']['type'], $definicion['name'] . ' necesita un esquema de entrada.');
        }

        // La descripción del rendimiento ya no deriva al Administrador de anuncios (sólo prendido).
        $descripciones = [];
        foreach (HerramientasDeMeta::definiciones() as $definicion) {
            $descripciones[$definicion['name']] = $definicion['description'];
        }
        $this->assertStringNotContainsString('Administrador de anuncios', $descripciones['consultar_rendimiento_de_anuncios']);

        // Qué escribe (turno desatendido las rechaza) y qué sólo lee.
        foreach (array_merge(self::ESCRITURAS_DE_ANUNCIOS, self::TARJETAS_DE_ANUNCIOS, ['proponer_publicacion_en_redes', 'cancelar_publicacion_programada']) as $nombre) {
            $this->assertTrue(HerramientasDeMeta::escribe($nombre), $nombre . ' escribe: se rechaza en un turno desatendido.');
        }
        foreach (array_merge(self::LECTURAS_DE_ANUNCIOS, ['consultar_publicaciones_en_redes', 'consultar_rendimiento_de_anuncios']) as $nombre) {
            $this->assertFalse(HerramientasDeMeta::escribe($nombre), $nombre . ' sólo lee.');
        }

        // Sólo lecturas (turno desatendido o mensaje sin tarjetas): las 2 de siempre + las 6 nuevas.
        $this->assertEqualsCanonicalizing(
            array_merge(['consultar_publicaciones_en_redes', 'consultar_rendimiento_de_anuncios'], self::LECTURAS_DE_ANUNCIOS, self::LECTURAS_DE_VIDEOS),
            $this->nombres_de_definiciones(true)
        );

        // Apagado: vuelve a las 4 de hoy y la descripción de hoy.
        config(['services.meta.anuncios_disponibles' => false]);

        $sin_anuncios = $this->nombres_de_herramientas($turno);

        $this->assertSame(self::HERRAMIENTAS, array_slice($sin_anuncios, -4));
        $this->assertSame($sin_anuncios, array_merge(array_slice($con_anuncios, 0, count($con_anuncios) - $cantidad), self::HERRAMIENTAS), 'Lo anterior no se mueve.');
        $this->assertSame(self::HERRAMIENTAS, HerramientasDeMeta::nombres());

        $apagadas = [];
        foreach (HerramientasDeMeta::definiciones() as $definicion) {
            $apagadas[$definicion['name']] = $definicion['description'];
        }
        $this->assertStringContainsString('Administrador de anuncios', $apagadas['consultar_rendimiento_de_anuncios']);
    }

    /**
     * 🔴 CA4. NINGUNA herramienta nueva activa ni toca plata, aunque el modelo se lo pida con todas las letras: se
     * ejecuta cada una con un input que trae `status=ACTIVE` y presupuestos de trampa y se mira TODO lo que salió a
     * Graph. Las dos que dejan tarjeta no escriben nada.
     *
     * @group meta
     * @test
     */
    public function ninguna_herramienta_activa()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');

        $filas = ['adset' => [], 'ad' => [], 'campaign' => []];
        $this->fake_meta($this->stubs_de_anuncios(array_merge($this->stubs_del_embudo_en_meta(), [
            $this->patron_graph('act_301/insights*') => $this->insights_por_nivel($filas),
        ])));

        $trampa = [
            'status' => 'ACTIVE', 'estado' => 'ACTIVE', 'activar' => true,
            'daily_budget' => 99999, 'spend_cap' => 1, 'lifetime_budget' => 5, 'end_time' => '2027-01-31', 'bid_amount' => 7,
        ];

        $casos = [
            'buscar_intereses_en_meta'       => ['texto' => 'ferretería'],
            'buscar_ubicaciones_en_meta'     => ['texto' => 'Rafaela'],
            'estimar_publico_en_meta'        => ['segmentacion' => ['geo_locations' => ['countries' => ['AR']]], 'objetivo' => 'CONVERSATIONS'],
            'consultar_campanas_en_meta'     => [],
            'consultar_publicos_en_meta'     => [],
            'consultar_metricas_de_anuncios' => ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto'],
            'armar_embudo_en_meta'           => $this->pedido_de_embudo(),
            'crear_publico_en_meta'          => ['tipo' => 'interaccion', 'dias' => 30],
            'editar_conjunto_en_meta'        => ['conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Otro nombre'],
            'subir_video_a_meta'             => ['video_url' => 'https://cdn.ejemplo.test/v.mp4', 'nombre' => 'Video'],
            'crear_anuncio_en_meta'          => ['conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Anuncio', 'texto' => 'Hola', 'imagen_url' => 'https://cdn.ejemplo.test/a.jpg'],
            'pausar_en_meta'                 => ['objeto_id' => self::CONJUNTO_FRIO_ID, 'motivo' => 'prueba'],
        ];

        foreach ($casos as $nombre => $input) {

            $resultado = $this->herramienta($nombre, array_merge($input, $trampa));

            $this->assertStringNotContainsString('Tool desconocida', $resultado['texto'], $nombre . ' tiene que existir.');
        }

        // Las dos tarjetas con la trampa: proponen, no escriben.
        $antes = count($this->escrituras_a_graph());

        foreach ([
            'proponer_gasto_en_meta'             => ['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID, self::CONJUNTO_FRIO_ID, self::CONJUNTO_REMARKETING_ID]],
            'proponer_lista_de_clientes_en_meta' => [],
        ] as $nombre => $input) {

            $resultado = $this->herramienta($nombre, array_merge($input, $trampa));

            $this->assertStringNotContainsString('Tool desconocida', $resultado['texto'], $nombre . ' tiene que existir.');
        }

        $this->assertCount($antes, $this->escrituras_a_graph(), 'Proponer una tarjeta no escribe nada en Meta.');

        // Todo lo que salió a Graph.
        $this->assertNotEmpty($this->escrituras_con_ruta(), 'Control: las escrituras libres salieron (si no, este test no mira nada).');

        foreach ($this->escrituras_con_ruta() as $escritura) {

            $this->assertStringNotContainsString('"ACTIVE"', json_encode($escritura['datos']), 'Nada sale ACTIVE: ' . $escritura['ruta']);

            if (preg_match('#^[0-9]+$#', $escritura['ruta']) === 1) {

                foreach (['daily_budget', 'spend_cap', 'lifetime_budget', 'end_time', 'bid_amount'] as $prohibido) {
                    $this->assertArrayNotHasKey($prohibido, $escritura['datos'], $prohibido . ' en ' . $escritura['ruta'] . ' es de la tarjeta de gasto.');
                }
            }
        }
    }

    /**
     * 🔴 CA4. Las herramientas inventadas por el modelo vuelven `is_error` sin que salga ningún pedido (con el
     * interruptor prendido, que es cuando de verdad podrían tentar).
     *
     * @group meta
     * @test
     */
    public function inventadas_rechazadas()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta()));

        foreach (['activar_campana', 'subir_presupuesto', 'activar_conjunto', 'cambiar_presupuesto', 'eliminar_campana', 'borrar_en_meta', 'reanudar_en_meta'] as $inventada) {

            $resultado = $this->herramienta($inventada, ['campana_id' => self::CAMPANA_ID, 'objeto_id' => self::CAMPANA_ID, 'presupuesto_diario' => 5000]);

            $this->assertTrue($resultado['is_error'], $inventada . ' no existe y tiene que volver con is_error: ' . $resultado['texto']);
        }

        $this->assertSame([], $this->pedidos_a_graph(), 'Pedir una herramienta que no existe no sale nunca a Meta.');
    }

    /**
     * 🔴 CA11. Turno desatendido: las 8 escrituras nuevas (6 libres + 2 tarjetas) se rechazan con el texto de
     * siempre y sin tocar nada; las lecturas, `consultar_metricas_de_anuncios` incluida, andan. Un empleado no
     * recibe NINGUNA herramienta de Meta ni de anuncios.
     *
     * @group meta
     * @test
     */
    public function desatendido_y_empleado()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');

        $filas = ['adset' => [$this->fila_de_insights(['actions' => $this->conversaciones(3)])]];
        $this->fake_meta($this->stubs_de_anuncios(array_merge($this->stubs_del_embudo_en_meta(), [
            $this->patron_graph('act_301/insights*') => $this->insights_por_nivel($filas),
        ])));

        // Control: el dueño en un turno normal recibe todas.
        $normales = $this->nombres_de_herramientas($this->turno_del_agente());
        foreach ($this->herramientas_de_anuncios() as $nombre) {
            $this->assertContains($nombre, $normales, 'Control: ' . $nombre . ' se ofrece al dueño.');
        }

        // Desatendido: sólo lecturas.
        $turno = $this->turno_del_agente(null, true);
        $ofrecidas = $this->nombres_de_herramientas($turno);

        foreach (self::LECTURAS_DE_ANUNCIOS as $nombre) {
            $this->assertContains($nombre, $ofrecidas, $nombre . ' se ofrece en un turno programado.');
        }
        foreach (array_merge(self::ESCRITURAS_DE_ANUNCIOS, self::TARJETAS_DE_ANUNCIOS) as $nombre) {
            $this->assertNotContains($nombre, $ofrecidas, $nombre . ' no se ofrece en un turno programado.');
        }

        // Si el modelo las pide igual, se rechazan antes de ejecutar.
        $inputs = [
            'armar_embudo_en_meta'               => $this->pedido_de_embudo(),
            'crear_publico_en_meta'              => ['tipo' => 'interaccion', 'dias' => 30],
            'editar_conjunto_en_meta'            => ['conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'Otro'],
            'subir_video_a_meta'                 => ['video_url' => 'https://cdn.ejemplo.test/v.mp4', 'nombre' => 'Video'],
            'crear_anuncio_en_meta'              => ['conjunto_id' => self::CONJUNTO_FRIO_ID, 'nombre' => 'A', 'texto' => 'Hola', 'imagen_url' => 'https://cdn.ejemplo.test/a.jpg'],
            'pausar_en_meta'                     => ['objeto_id' => self::CONJUNTO_FRIO_ID, 'motivo' => 'x'],
            'proponer_gasto_en_meta'             => ['operacion' => 'activar', 'objeto_ids' => [self::CAMPANA_ID]],
            'proponer_lista_de_clientes_en_meta' => [],
        ];

        foreach ($inputs as $nombre => $input) {

            $resultado = $this->herramienta($nombre, $input, $turno);

            $this->assertTrue($resultado['is_error'], $nombre . ' tiene que volver con is_error: ' . $resultado['texto']);
            $this->assertStringContainsString('En un turno programado no podés hacer esto', $resultado['texto'], $nombre);
        }

        $this->assertSame([], $this->escrituras_a_graph(), 'En un turno programado no se escribe nada en Meta.');

        // La lectura de métricas sí funciona desatendida.
        $lectura = $this->herramienta('consultar_metricas_de_anuncios', ['campana_id' => self::CAMPANA_ID, 'nivel' => 'conjunto'], $turno);

        $this->assertFalse($lectura['rechazada'], $lectura['texto']);

        // Un empleado: ninguna.
        $empleado = User::create([
            'name' => 'Empleado', 'email' => 'meta-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'), 'owner_id' => $this->dueno->id,
        ]);
        $del_empleado = $this->nombres_de_herramientas($this->turno_del_agente($empleado));

        foreach (array_merge(self::HERRAMIENTAS, $this->herramientas_de_anuncios()) as $nombre) {
            $this->assertNotContains($nombre, $del_empleado, $nombre . ' no se ofrece a un empleado.');
        }
    }

    /**
     * Arma el embudo cuando la creación de la campaña no devuelve un id (`$respuesta_sin_id`) y Meta SÍ la creó: la
     * lectura anti-duplicado la encuentra y no hay un segundo POST.
     *
     * @param  mixed  $cuerpo  Cuerpo con el que contesta el primer POST de la campaña.
     * @param  int  $estado  Estado HTTP con el que contesta.
     * @return void
     */
    protected function embudo_con_campana_creada_sin_respuesta($cuerpo, $estado)
    {
        $this->conector_con_anuncios();

        $creada = Carbon::now()->subSeconds(30)->format('Y-m-d\TH:i:sO');

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/campaigns')    => Http::sequence()->push($cuerpo, $estado)->whenEmpty(Http::response(['error' => 'segundo POST'], 599)),
            $this->patron_graph('act_301/campaigns?*')  => Http::response(['data' => [
                ['id' => '5101', 'name' => self::COMERCIO . ' | Embudo', 'created_time' => $creada],
            ]], 200),
        ]));

        $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertFalse($resultado['rechazada'], 'Con la campaña encontrada el embudo sigue: ' . $resultado['texto']);

        // Un solo POST de campaña: no se duplicó.
        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'), 'No se reintenta a ciegas: antes se lee si ya existe.');

        // La lectura: por nombre exacto, con el token del comercio.
        $lectura = $this->pedido_a('GET', 'act_301/campaigns');
        $this->assertNotNull($lectura, 'Tiene que leer act_301/campaigns antes de reintentar.');
        $this->assertSame(self::TOKEN, $this->bearer_de($lectura));
        $this->assertSame(
            [['field' => 'name', 'operator' => 'EQUAL', 'value' => self::COMERCIO . ' | Embudo']],
            $this->decodificado($this->query_de($lectura)['filtering'])
        );

        // Se registra la que ya existía.
        $fila = $this->objeto_del_registro('5101');
        $this->assertNotNull($fila, 'La campaña encontrada queda en meta_objetos_publicitarios.');
        $this->assertSame('campaign', $fila->nivel);
    }

    /**
     * 🔴 CA18. El POST de la campaña vuelve 500 sin cuerpo: se lee, se la encuentra y se registra sin un segundo POST.
     *
     * @group meta
     * @test
     */
    public function anti_duplicado_con_500_sin_cuerpo()
    {
        $this->embudo_con_campana_creada_sin_respuesta('', 500);
    }

    /**
     * 🔴 CA18. El POST de la campaña vuelve 200 pero sin id: mismo tratamiento.
     *
     * @group meta
     * @test
     */
    public function anti_duplicado_con_200_sin_id()
    {
        $this->embudo_con_campana_creada_sin_respuesta([], 200);
    }

    /**
     * 🔴 CA18. Si la lectura anti-duplicado FALLA no se escribe más: el agente dice «revisá tu Administrador de
     * anuncios», no queda nada registrado y no se crean conjuntos.
     *
     * @group meta
     * @test
     */
    public function anti_duplicado_si_la_lectura_falla()
    {
        $this->conector_con_anuncios();

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/campaigns')   => Http::sequence()->push('', 500)->whenEmpty(Http::response(['error' => 'segundo POST'], 599)),
            $this->patron_graph('act_301/campaigns?*') => Http::response($this->error_de_graph(2, 'Error interno de prueba'), 500),
        ]));

        $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertRechazada($resultado, 'Sin poder verificar si ya existe, no se reintenta');
        $this->assertStringContainsString('revisá tu Administrador de anuncios', $resultado['texto']);

        $this->assertCount(1, $this->cuerpos_de('POST', 'act_301/campaigns'), 'Un solo intento de crear la campaña.');
        $this->assertSame([], $this->cuerpos_de('POST', 'act_301/adsets'), 'Sin campaña confirmada no se crean conjuntos.');
        $this->assertSame([], $this->registro_publicitario('campaign'));
    }

    /**
     * 🔴 CA18. Una campaña vieja con el mismo nombre (creada hace horas) NO es la que se acaba de intentar crear:
     * entonces sí se reintenta (segundo POST) y se registra la nueva.
     *
     * @group meta
     * @test
     */
    public function anti_duplicado_no_toma_una_campana_vieja()
    {
        $this->conector_con_anuncios();

        $vieja = Carbon::now()->subHours(3)->format('Y-m-d\TH:i:sO');

        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/campaigns')   => Http::sequence()->push('', 500)->push(['id' => '5101'])->whenEmpty(Http::response(['error' => 'tercer POST'], 599)),
            $this->patron_graph('act_301/campaigns?*') => Http::response(['data' => [
                ['id' => '4000', 'name' => self::COMERCIO . ' | Embudo', 'created_time' => $vieja],
            ]], 200),
        ]));

        $resultado = $this->herramienta('armar_embudo_en_meta', $this->pedido_de_embudo());

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertCount(2, $this->cuerpos_de('POST', 'act_301/campaigns'), 'Con sólo una campaña vieja, se reintenta una vez.');
        $this->assertNotNull($this->objeto_del_registro('5101'));
        $this->assertNull($this->objeto_del_registro('4000'), 'La campaña vieja no se adopta.');
    }

    /**
     * 🔴 D6/D7. Editar el nombre y la segmentación de un conjunto del asistente manda `POST <id> {name, targeting}` sin
     * ningún otro campo; pausar manda `POST <id> {status: PAUSED}` y deja el estado en el registro.
     *
     * @group meta
     * @test
     */
    public function editar_y_pausar_en_pausa()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('ACTIVE');
        $this->fake_meta($this->stubs_de_anuncios($this->stubs_del_embudo_en_meta()));

        $segmentacion = ['geo_locations' => ['countries' => ['AR']], 'age_min' => 25, 'targeting_automation' => ['advantage_audience' => 1]];

        $edicion = $this->herramienta('editar_conjunto_en_meta', [
            'conjunto_id'  => self::CONJUNTO_FRIO_ID,
            'nombre'       => self::COMERCIO . ' | Embudo | 1 Frío v2',
            'segmentacion' => $segmentacion,
        ]);

        $this->assertFalse($edicion['rechazada'], $edicion['texto']);

        $cuerpo = $this->cuerpos_de('POST', self::CONJUNTO_FRIO_ID);
        $this->assertCount(1, $cuerpo);
        $this->assertEqualsCanonicalizing(['name', 'targeting'], array_keys($cuerpo[0]), 'Editar manda sólo el nombre y la segmentación.');
        $this->assertSame(self::COMERCIO . ' | Embudo | 1 Frío v2', $cuerpo[0]['name']);
        $this->assertEquals($segmentacion, $this->decodificado($cuerpo[0]['targeting']));
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('POST', self::CONJUNTO_FRIO_ID)));

        // Pausar.
        $pausa = $this->herramienta('pausar_en_meta', ['objeto_id' => self::CONJUNTO_REMARKETING_ID, 'motivo' => 'Sin stock de lo que promociona']);

        $this->assertFalse($pausa['rechazada'], $pausa['texto']);
        $this->assertSame([['status' => 'PAUSED']], $this->cuerpos_de('POST', self::CONJUNTO_REMARKETING_ID));
        $this->assertSame('PAUSED', $this->objeto_del_registro(self::CONJUNTO_REMARKETING_ID)->estado_meta);
        $this->assertSame('ACTIVE', $this->objeto_del_registro(self::CONJUNTO_FRIO_ID)->estado_meta, 'Editar no cambia el estado.');
    }

    /**
     * Leer la estructura de campañas es sólo lectura: sale `GET` a la cuenta con el token del comercio, el agente
     * recibe nombres, ids y estados, y no se escribe nada.
     *
     * @group meta
     * @test
     */
    public function consultar_campanas_solo_lee()
    {
        $this->conector_con_anuncios();
        $this->registrar_embudo('PAUSED');
        $this->fake_meta($this->stubs_de_anuncios([
            $this->patron_graph('act_301/campaigns?*') => Http::response(['data' => [[
                'id' => self::CAMPANA_ID, 'name' => self::COMERCIO . ' | Embudo', 'status' => 'PAUSED', 'effective_status' => 'PAUSED', 'spend_cap' => '30000000',
            ]]], 200),
            $this->patron_graph('act_301/adsets?*') => Http::response(['data' => [
                ['id' => self::CONJUNTO_FRIO_ID, 'name' => self::COMERCIO . ' | Embudo | 1 Frío', 'campaign_id' => self::CAMPANA_ID, 'status' => 'PAUSED', 'daily_budget' => '800000'],
                ['id' => self::CONJUNTO_REMARKETING_ID, 'name' => self::COMERCIO . ' | Embudo | 2 Remarketing', 'campaign_id' => self::CAMPANA_ID, 'status' => 'PAUSED', 'daily_budget' => '200000'],
            ]], 200),
            $this->patron_graph('act_301/ads?*') => Http::response(['data' => [
                ['id' => self::ANUNCIO_FRIO_ID, 'name' => 'Anuncio frío', 'adset_id' => self::CONJUNTO_FRIO_ID, 'status' => 'PAUSED', 'effective_status' => 'PAUSED'],
            ]], 200),
        ]));

        $resultado = $this->herramienta('consultar_campanas_en_meta', []);

        $this->assertFalse($resultado['rechazada'], $resultado['texto']);
        $this->assertNotNull($this->pedido_a('GET', 'act_301/campaigns'), 'Lee las campañas de la cuenta elegida.');
        $this->assertSame(self::TOKEN, $this->bearer_de($this->pedido_a('GET', 'act_301/campaigns')));

        foreach ([self::COMERCIO . ' | Embudo', '1 Frío', '2 Remarketing', self::CAMPANA_ID, 'PAUSED'] as $dato) {
            $this->assertStringContainsString($dato, $resultado['texto'], 'El agente tiene que ver ' . $dato);
        }

        $this->assertSame([], $this->escrituras_a_graph());
    }
}
