<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\PlanUsageDetailHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Models\AiTokenUsage;
use App\Models\IaImagenPedido;
use App\Models\SerperUsageEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Detalle del consumo del plan del asistente: `GET api/mi-consumo-ia/detalle` (misión
 * config-asistente-consumo-plan, 14/12/2026; §2.3, §2.4, §6 y §7 del plan; criterios CA1 a CA11).
 *
 * Protege:
 *   - el saldo del mes en dólares (plan, gastado, restante, porcentaje) y que `gastado_usd` sea EXACTAMENTE
 *     `TopeDeTokensHelper::gasto_del_mes()` (la misma cuenta que corta al agente);
 *   - que la suma de los cinco rubros (asistente personal, agente de WhatsApp, embeddings, búsquedas de Serper e
 *     imágenes) dé ese gasto;
 *   - la clasificación de los procesos de tokens en rubros y sus nombres en español;
 *   - que la tarifa de un modelo sin precio se siga decidiendo sobre la suma de sus procesos (el total no cambia
 *     con el refactor);
 *   - la lista de búsquedas de Serper (cobradas, fallidas, gratis), su paginado de 25 y el desglose por origen;
 *   - las imágenes del mes con su costo; el aislamiento entre dueños y entre meses; los períodos;
 *   - el plan sin saldo en dólares; los gates (empleado, sin extensión, sin sesión);
 *   - que NUNCA salgan tarifas ni nombres de modelo.
 *
 * Fixture de §6 del plan (hoy = 15/12/2026 12:00, Argentina): precios deepseek-v4-flash {1, 4, 0, 0,10} y
 * text-embedding-3-small {0,02}; Serper a US$ 0,01 por consulta; tope US$ 10; plan «Inicial».
 * Total de diciembre: 2,20 + 1,10 + 0,11 + 0,15 + 0,10 = US$ 3,66.
 *
 * Es de aceptación: se escribe ANTES de la implementación, por eso la ruta y los métodos nuevos todavía no
 * existen y los tests fallan por eso (404 / método inexistente). Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe ni argumentos nombrados.
 */
class Detalle_del_consumo_del_plan_Test extends AsistenteWhatsappTestCase
{
    /** Ruta del detalle. */
    const RUTA = 'api/mi-consumo-ia/detalle';

    /** Tarifas del dueño (US$ por millón de tokens). */
    const PRECIOS = [
        'deepseek-v4-flash'      => ['input' => 1.00, 'output' => 4.00, 'cache_write' => 0, 'cache_read' => 0.10],
        'text-embedding-3-small' => ['input' => 0.02, 'output' => 0, 'cache_write' => 0, 'cache_read' => 0],
    ];

    /** Tarifas con valores que no aparecen por casualidad (para buscarlos en una respuesta). */
    const PRECIOS_RECONOCIBLES = [
        'claude-sonnet-5'        => ['input' => 123.45, 'output' => 987.65, 'cache_write' => 234.56, 'cache_read' => 345.67],
        'deepseek-v4-flash'      => ['input' => 123.45, 'output' => 987.65, 'cache_write' => 234.56, 'cache_read' => 345.67],
        'text-embedding-3-small' => ['input' => 123.45, 'output' => 987.65, 'cache_write' => 234.56, 'cache_read' => 345.67],
    ];

    /** @var \App\Models\User El otro dueño, con una fila de cada tabla (ruido que no tiene que entrar). */
    protected $otro;

    /** @var int Contador para dar a cada consulta de Serper un instante distinto y una consulta única. */
    protected $secuencia_de_serper = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /* Hoy = 15/12/2026 12:00 (zona de la app: Argentina). */
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        config(['services.serper.api_key' => '']);

        $this->secuencia_de_serper = 0;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* -------------------------------------------------------------------------------------------------
     | CA1 y CA2: saldo del mes y la invariante de suma
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA1: el dueño con la extensión ve el detalle de diciembre: plan «Inicial», saldo 10, gastado 3,66,
     * restante 6,34 y 36 %.
     *
     * @test
     */
    public function el_duenio_ve_saldo_gastado_y_restante_del_mes()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $r = $this->detalle();

        $r->assertStatus(200);
        $this->assertSame('2026-12', $r->json('periodo'));
        $this->assertTrue($r->json('es_mes_actual'));
        $this->assertTrue($r->json('costos_disponibles'));
        $this->assertSame('Inicial', $r->json('plan.nombre'));
        $this->assertEqualsWithDelta(10.0, $r->json('plan.saldo_usd'), 0.000001);
        $this->assertEqualsWithDelta(3.66, $r->json('plan.gastado_usd'), 0.000001);
        $this->assertEqualsWithDelta(6.34, $r->json('plan.restante_usd'), 0.000001);
        $this->assertSame(36, $r->json('plan.porcentaje'));
        $this->assertFalse($r->json('plan.supero'));
    }

    /**
     * CA2: `plan.gastado_usd` es `gasto_del_mes()` y los cinco rubros, en su orden, suman ese gasto.
     *
     * @test
     */
    public function la_suma_de_los_rubros_es_el_gasto_del_mes()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $r = $this->detalle();

        $r->assertStatus(200);

        $gasto = TopeDeTokensHelper::gasto_del_mes($this->comercio->fresh());

        $this->assertEqualsWithDelta($gasto, $r->json('plan.gastado_usd'), 0.000001);

        $rubros = $r->json('rubros');

        $this->assertSame(
            ['asistente_personal', 'agente_whatsapp', 'embeddings', 'busquedas', 'imagenes'],
            array_column($rubros, 'clave'),
            'Los rubros van en este orden.'
        );

        $esperados = [2.20, 1.10, 0.11, 0.15, 0.10];
        $suma = 0.0;

        foreach ($rubros as $i => $rubro) {
            $this->assertNotEmpty($rubro['nombre'], 'Cada rubro trae su nombre en español.');
            $this->assertEqualsWithDelta($esperados[$i], $rubro['costo_usd'], 0.000001, 'Rubro ' . $rubro['clave']);
            $suma += $rubro['costo_usd'];
        }

        $this->assertEqualsWithDelta($gasto, $suma, 0.00001, 'La suma de los rubros es el gasto que corta al agente.');
    }

    /* -------------------------------------------------------------------------------------------------
     | CA3: clasificación de procesos
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA3: tokens del asistente personal, del agente de WhatsApp y embeddings, con sus procesos y nombres;
     * la clasificación por prefijo y el nombre de un proceso desconocido.
     *
     * @test
     */
    public function clasifica_procesos_en_asistente_whatsapp_y_embeddings()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $r = $this->detalle();

        $r->assertStatus(200);

        $asistente = $r->json('tokens.asistente_personal');
        $this->assertSame(1300000, $asistente['tokens']);
        $this->assertEqualsWithDelta(2.20, $asistente['costo_usd'], 0.000001);
        $this->assertSame(
            ['chat_mensaje' => 'Chat con el asistente', 'chat_titulo' => 'Título de conversación del chat'],
            $this->nombres_por_proceso($asistente['procesos'])
        );

        $whatsapp = $r->json('tokens.agente_whatsapp');
        $this->assertSame(650000, $whatsapp['tokens']);
        $this->assertEqualsWithDelta(1.10, $whatsapp['costo_usd'], 0.000001);
        $this->assertSame(
            ['whatsapp_respuesta' => 'Respuestas del agente de WhatsApp', 'whatsapp_sugerencia' => 'Sugerencias de respuesta de WhatsApp'],
            $this->nombres_por_proceso($whatsapp['procesos'])
        );

        $embeddings = $r->json('embeddings');
        $this->assertSame(5500000, $embeddings['tokens']);
        $this->assertEqualsWithDelta(0.11, $embeddings['costo_usd'], 0.000001);
        $this->assertEqualsWithDelta(0.10, $embeddings['indexar']['costo_usd'], 0.000001);
        $this->assertSame(5000000, $embeddings['indexar']['tokens']);
        $this->assertEqualsWithDelta(0.01, $embeddings['busqueda']['costo_usd'], 0.000001);
        $this->assertSame(500000, $embeddings['busqueda']['tokens']);

        /* La clasificación sola (prefijo exacto; el resto es del asistente personal). */
        $this->assertSame('agente_whatsapp', TopeDeTokensHelper::rubro_de_proceso('whatsapp_simulacion_prueba'));
        $this->assertSame('embeddings', TopeDeTokensHelper::rubro_de_proceso('embeddings_x'));
        $this->assertSame('asistente_personal', TopeDeTokensHelper::rubro_de_proceso('import_excel_articulos'));

        /* Un proceso que todavía no está en la lista no rompe: código legible. */
        $this->assertSame('Algo nuevo', PlanUsageDetailHelper::nombre_de_proceso('algo_nuevo'));
    }

    /* -------------------------------------------------------------------------------------------------
     | CA4: el total no cambia con el refactor (modelo sin tarifa)
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA4 (parte que HOY ya vale): un modelo sin tarifa que se usó en dos procesos se cuesta con UNA tarifa,
     * decidida sobre la suma de lo que gastó: la más cara de la tabla (deepseek-v4-flash), no la de embeddings.
     * Transcripción 1.000.000 de entrada = US$ 1,00; hilo 100.000 de salida = US$ 0,40; total 1,40 (no 0,42).
     * Esta aserción pasa en verde antes de implementar: fija lo que el refactor NO puede cambiar.
     *
     * @test
     */
    public function el_total_de_un_modelo_sin_tarifa_ya_es_1_40_y_no_debe_cambiar()
    {
        $this->con_plan(10, self::PRECIOS);
        $this->sembrar_modelo_sin_tarifa();

        $this->assertEqualsWithDelta(1.40, TopeDeTokensHelper::gasto_del_mes($this->comercio->fresh()), 0.000001);
    }

    /**
     * CA4: el mismo caso, ahora con el desglose por proceso del detalle: la tarifa se decide sobre la suma y
     * después se reparte, así que cada proceso sale a la tarifa de deepseek y el total sigue siendo 1,40.
     *
     * @test
     */
    public function un_modelo_sin_tarifa_en_dos_procesos_cuesta_lo_mismo_que_antes()
    {
        $this->dar_extension();
        $this->con_plan(10, self::PRECIOS);
        $this->sembrar_modelo_sin_tarifa();

        $this->assertEqualsWithDelta(1.40, TopeDeTokensHelper::gasto_del_mes($this->comercio->fresh()), 0.000001);

        $r = $this->detalle();

        $r->assertStatus(200);
        $this->assertEqualsWithDelta(1.40, $r->json('plan.gastado_usd'), 0.000001);

        $procesos = $this->por_proceso($r->json('tokens.asistente_personal.procesos'));

        $this->assertEqualsWithDelta(1.00, $procesos['transcripcion_audio']['costo_usd'], 0.000001);
        $this->assertEqualsWithDelta(0.40, $procesos['chat_hilo']['costo_usd'], 0.000001);
        $this->assertEqualsWithDelta(1.40, $r->json('tokens.asistente_personal.costo_usd'), 0.000001);
    }

    /* -------------------------------------------------------------------------------------------------
     | CA5: búsquedas de Serper
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA5: 15 consultas cobradas a US$ 0,01, desglosadas por origen, y la lista con TODAS las filas (19):
     * cada /resolve vale 0, cada fallida vale 0 y `ok false`, la de 2 créditos vale 2, la de créditos null vale
     * 1; de la más nueva a la más vieja.
     *
     * @test
     */
    public function lista_todas_las_busquedas_y_cobra_solo_las_cobradas()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $r = $this->detalle();

        $r->assertStatus(200);

        $busquedas = $r->json('busquedas');

        $this->assertSame(15, (int) $busquedas['consultas_cobradas']);
        $this->assertEqualsWithDelta(0.15, $busquedas['costo_usd'], 0.000001);

        $origenes = [];
        foreach ($busquedas['por_origen'] as $origen) {
            $origenes[$origen['clave']] = $origen;
            $this->assertNotEmpty($origen['nombre']);
        }

        $this->assertSame(['asistente', 'imagenes_listado', 'otros'], array_keys($origenes));
        $this->assertSame(3, (int) $origenes['asistente']['consultas_cobradas']);
        $this->assertEqualsWithDelta(0.03, $origenes['asistente']['costo_usd'], 0.000001);
        $this->assertSame(10, (int) $origenes['imagenes_listado']['consultas_cobradas']);
        $this->assertEqualsWithDelta(0.10, $origenes['imagenes_listado']['costo_usd'], 0.000001);
        $this->assertSame(2, (int) $origenes['otros']['consultas_cobradas']);
        $this->assertEqualsWithDelta(0.02, $origenes['otros']['costo_usd'], 0.000001);

        $lista = $busquedas['lista'];

        $this->assertSame(19, $lista['total']);
        $this->assertSame(1, $lista['ultima_pagina']);
        $this->assertSame(1, $lista['pagina']);
        $this->assertCount(19, $lista['data']);

        /* La más nueva primero. */
        $instantes = [];
        foreach ($lista['data'] as $fila) {
            $instantes[] = Carbon::parse($fila['fecha'])->getTimestamp();
        }
        $ordenados = $instantes;
        rsort($ordenados);
        $this->assertSame($ordenados, $instantes, 'La lista va de la más nueva a la más vieja.');

        $cobradas_en_la_lista = 0;
        $con_resolve = 0;
        $fallidas = 0;
        $de_dos_creditos = 0;
        $sin_creditos_informados = 0;

        foreach ($lista['data'] as $fila) {
            $cobradas_en_la_lista += $fila['consultas_cobradas'];

            if (strpos($fila['consulta'], 'serper_resolver_enlaces#') === 0) {
                $this->assertEquals(0, $fila['consultas_cobradas'], 'Abrir enlaces es gratis.');
                $this->assertSame('Abrir enlaces (gratis)', $fila['origen_nombre']);
                $con_resolve++;
            }

            if (! $fila['ok']) {
                $this->assertEquals(0, $fila['consultas_cobradas'], 'Una búsqueda que falló no se cobra.');
                $fallidas++;
            }

            if (strpos($fila['consulta'], 'imagenes_asistente#') === 0) {
                $this->assertEquals(2, $fila['consultas_cobradas']);
                $de_dos_creditos++;
            }

            if (strpos($fila['consulta'], 'ficha_articulo_web#') === 0) {
                $this->assertEquals(1, $fila['consultas_cobradas'], 'Créditos sin informar cuentan 1.');
                $sin_creditos_informados++;
            }

            if (strpos($fila['consulta'], 'descripcion_articulo#') === 0) {
                $this->assertSame('Generar descripción con IA', $fila['origen_nombre']);
            }

            if (strpos($fila['consulta'], 'imagenes_seleccion#') === 0) {
                $this->assertSame('Imágenes automáticas (selección del listado)', $fila['origen_nombre']);
                $this->assertSame('Empleado Pérez', $fila['persona']);
            }
        }

        $this->assertEquals(15, $cobradas_en_la_lista, 'La lista suma lo mismo que el resumen.');
        $this->assertSame(3, $con_resolve);
        $this->assertSame(2, $fallidas);
        $this->assertSame(1, $de_dos_creditos);
        $this->assertSame(1, $sin_creditos_informados);
    }

    /**
     * CA5: con 30 filas la lista pagina de a 25; la página 2 trae las 5 restantes.
     *
     * @test
     */
    public function las_busquedas_se_paginan_de_a_25()
    {
        $this->dar_extension();
        $this->con_plan(10, self::PRECIOS);
        $this->guardar_precio_de_serper('0.01');

        for ($i = 0; $i < 30; $i++) {
            $this->evento_de_serper($this->comercio, 'imagenes_seleccion', true, 1);
        }

        $primera = $this->detalle();
        $primera->assertStatus(200);
        $this->assertSame(30, $primera->json('busquedas.lista.total'));
        $this->assertSame(2, $primera->json('busquedas.lista.ultima_pagina'));
        $this->assertSame(1, $primera->json('busquedas.lista.pagina'));
        $this->assertCount(25, $primera->json('busquedas.lista.data'));

        $segunda = $this->detalle(['pagina' => 2]);
        $segunda->assertStatus(200);
        $this->assertSame(2, $segunda->json('busquedas.lista.pagina'));
        $this->assertCount(5, $segunda->json('busquedas.lista.data'));
    }

    /* -------------------------------------------------------------------------------------------------
     | CA6: imágenes
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA6: 2 imágenes con consumo del mes por US$ 0,10 y la lista de 3 (la fallida sin cargo); la de
     * noviembre no está.
     *
     * @test
     */
    public function muestra_las_imagenes_del_mes_con_su_costo()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $r = $this->detalle();

        $r->assertStatus(200);

        $imagenes = $r->json('imagenes');

        $this->assertSame(2, $imagenes['cantidad']);
        $this->assertEqualsWithDelta(0.10, $imagenes['costo_usd'], 0.000001);
        $this->assertCount(3, $imagenes['lista']);

        $costos = [];
        foreach ($imagenes['lista'] as $fila) {
            $this->assertNotEmpty($fila['fecha']);
            $this->assertArrayHasKey('descripcion', $fila);
            $this->assertArrayHasKey('estado', $fila);
            $costos[] = $fila['costo_usd'];
        }

        $this->assertNull($costos[0], 'La fallida (la más nueva) no tiene costo: «Sin cargo».');
        $this->assertEqualsWithDelta(0.06, $costos[1], 0.000001);
        $this->assertEqualsWithDelta(0.04, $costos[2], 0.000001);

        $this->assertStringNotContainsString('Placa de noviembre', $r->getContent(), 'La de noviembre no entra en diciembre.');
    }

    /* -------------------------------------------------------------------------------------------------
     | CA7: aislamiento
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA7: lo del otro dueño y lo de noviembre no mueven ningún número del dueño, y el otro dueño ve sólo lo
     * suyo (chat de 0,40 + una consulta de Serper de 0,01 + una imagen de 0,05 = 0,46).
     *
     * @test
     */
    public function otro_negocio_no_se_mezcla()
    {
        $this->dar_extension();
        $this->dar_extension(self::SLUG_ASISTENTE, $this->otro_con_datos_propios());
        $this->sembrar_diciembre();

        $mio = $this->detalle();

        $mio->assertStatus(200);
        $this->assertEqualsWithDelta(3.66, $mio->json('plan.gastado_usd'), 0.000001);
        $this->assertSame(15, (int) $mio->json('busquedas.consultas_cobradas'));
        $this->assertSame(19, $mio->json('busquedas.lista.total'));
        $this->assertSame(2, $mio->json('imagenes.cantidad'));
        $this->assertSame(1300000, $mio->json('tokens.asistente_personal.tokens'));

        $this->actingAs($this->otro, 'sanctum');
        $suyo = $this->getJson(self::RUTA);

        $suyo->assertStatus(200);
        $this->assertEqualsWithDelta(0.46, $suyo->json('plan.gastado_usd'), 0.000001);
        $this->assertSame(100000, $suyo->json('tokens.asistente_personal.tokens'));
        $this->assertSame(1, (int) $suyo->json('busquedas.consultas_cobradas'));
        $this->assertSame(1, $suyo->json('busquedas.lista.total'));
        $this->assertSame(1, $suyo->json('imagenes.cantidad'));
        $this->assertEqualsWithDelta(0.05, $suyo->json('imagenes.costo_usd'), 0.000001);
        $this->assertSame(0, $suyo->json('tokens.agente_whatsapp.tokens'));
    }

    /* -------------------------------------------------------------------------------------------------
     | CA8: períodos
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA8: seis períodos disponibles; noviembre no tiene saldo (no hay historia del plan) y suma 0,40 de
     * tokens + 0,40 de la imagen = 0,80; un período inválido o fuera de la lista cae al mes actual.
     *
     * @test
     */
    public function meses_anteriores_sin_saldo_y_periodo_invalido_cae_al_actual()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        $actual = $this->detalle();
        $actual->assertStatus(200);
        $this->assertSame(
            ['2026-12', '2026-11', '2026-10', '2026-09', '2026-08', '2026-07'],
            $actual->json('periodos_disponibles')
        );

        $noviembre = $this->detalle(['periodo' => '2026-11']);

        $noviembre->assertStatus(200);
        $this->assertSame('2026-11', $noviembre->json('periodo'));
        $this->assertFalse($noviembre->json('es_mes_actual'));
        $this->assertNull($noviembre->json('plan.saldo_usd'), 'No hay historia del plan: sin saldo en meses anteriores.');
        $this->assertNull($noviembre->json('plan.restante_usd'));
        $this->assertEqualsWithDelta(0.80, $noviembre->json('plan.gastado_usd'), 0.000001);
        $this->assertEqualsWithDelta(0.40, $noviembre->json('tokens.asistente_personal.costo_usd'), 0.000001);
        $this->assertEqualsWithDelta(0.40, $noviembre->json('imagenes.costo_usd'), 0.000001);
        $this->assertSame(1, $noviembre->json('imagenes.cantidad'));

        foreach (['abc', '2026-13', '2025-01'] as $invalido) {
            $r = $this->detalle(['periodo' => $invalido]);

            $r->assertStatus(200);
            $this->assertSame('2026-12', $r->json('periodo'), 'Período «' . $invalido . '» cae al mes actual.');
            $this->assertTrue($r->json('es_mes_actual'));
            $this->assertEqualsWithDelta(3.66, $r->json('plan.gastado_usd'), 0.000001);
        }
    }

    /* -------------------------------------------------------------------------------------------------
     | CA9: plan sin saldo en dólares
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA9: sin tope y sin tabla de precios (plan viejo): responde 200 sin saldo ni costos de tokens, pero con
     * los tokens contados y con el costo de Serper y de imágenes (que no dependen de la tabla).
     *
     * @test
     */
    public function sin_plan_en_dolares_responde_sin_saldo()
    {
        $this->dar_extension();
        $this->sembrar_diciembre();

        /* Plan sin saldo en dólares: ni tope ni tarifas. */
        $this->comercio->plan_ia_tope_gasto_usd_mensual = 0;
        $this->comercio->plan_ia_precios = null;
        $this->comercio->save();

        $r = $this->detalle();

        $r->assertStatus(200);
        $this->assertFalse($r->json('costos_disponibles'));
        $this->assertNull($r->json('plan.saldo_usd'));
        $this->assertNull($r->json('plan.porcentaje'));
        $this->assertNull($r->json('plan.gastado_usd'));
        $this->assertNull($r->json('plan.restante_usd'));
        $this->assertFalse($r->json('plan.supero'));

        $this->assertSame(1300000, $r->json('tokens.asistente_personal.tokens'));
        $this->assertNull($r->json('tokens.asistente_personal.costo_usd'));
        $this->assertSame(650000, $r->json('tokens.agente_whatsapp.tokens'));
        $this->assertNull($r->json('tokens.agente_whatsapp.costo_usd'));
        $this->assertNull($r->json('embeddings.costo_usd'));

        $this->assertSame(15, (int) $r->json('busquedas.consultas_cobradas'));
        $this->assertEqualsWithDelta(0.15, $r->json('busquedas.costo_usd'), 0.000001);
        $this->assertSame(2, $r->json('imagenes.cantidad'));
        $this->assertEqualsWithDelta(0.10, $r->json('imagenes.costo_usd'), 0.000001);

        $rubros = [];
        foreach ($r->json('rubros') as $rubro) {
            $rubros[$rubro['clave']] = $rubro['costo_usd'];
        }

        $this->assertNull($rubros['asistente_personal']);
        $this->assertNull($rubros['agente_whatsapp']);
        $this->assertNull($rubros['embeddings']);
        $this->assertEqualsWithDelta(0.15, $rubros['busquedas'], 0.000001);
        $this->assertEqualsWithDelta(0.10, $rubros['imagenes'], 0.000001);
    }

    /* -------------------------------------------------------------------------------------------------
     | CA10: gates
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA10: el empleado sin `admin_access` recibe 403, el dueño sin la extensión `agentes_ia` recibe 403 y sin
     * sesión se recibe 401.
     *
     * @test
     */
    public function empleado_y_sin_extension_rechazados()
    {
        /* Empleado de un comercio que SÍ tiene la extensión: el gate de «sólo el dueño» lo corta. */
        $this->dar_extension();

        $this->actingAs($this->empleado, 'sanctum');
        $this->getJson(self::RUTA)->assertStatus(403);

        /* Dueño sin la extensión. */
        $sin_extension = $this->otro_dueno();
        $this->actingAs($sin_extension, 'sanctum');
        $this->getJson(self::RUTA)->assertStatus(403);

        /* Sin sesión. */
        $this->app['auth']->forgetGuards();
        $this->getJson(self::RUTA)->assertStatus(401);
    }

    /* -------------------------------------------------------------------------------------------------
     | CA11: nunca tarifas ni nombres de modelo
     * ---------------------------------------------------------------------------------------------- */

    /**
     * CA11: el detalle muestra dólares gastados pero ni la tabla de precios, ni las tarifas, ni el precio por
     * consulta de Serper, ni los nombres de modelo. Se siembran tarifas con valores reconocibles
     * (123,45 / 987,65 / 234,56 / 345,67 y Serper a 0,0777) y se buscan en el cuerpo. `mi-consumo-ia` y
     * `api/user` siguen sin plata.
     *
     * @test
     */
    public function no_expone_tarifas()
    {
        $this->dar_extension();
        $this->con_plan(10, self::PRECIOS_RECONOCIBLES);
        $this->guardar_precio_de_serper('0.0777');

        /* Usos chicos de los tres modelos, para que sus costos tampoco coincidan con las tarifas. */
        $this->tokens($this->comercio, 'claude-sonnet-5', 'anthropic', 'chat_mensaje', 3000, 2000);
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'whatsapp_respuesta', 3000, 2000);
        $this->tokens($this->comercio, 'text-embedding-3-small', 'openai', 'embeddings_articulos', 3000, 0);

        /* Tres consultas cobradas: 0,2331 (una sola daría 0,0777, el precio mismo). */
        for ($i = 0; $i < 3; $i++) {
            $this->evento_de_serper($this->comercio, 'imagenes_seleccion', true, 1);
        }

        $r = $this->detalle();

        $r->assertStatus(200);
        $this->assertGreaterThan(0, $r->json('plan.gastado_usd'), 'El detalle sí muestra lo gastado.');

        $this->assertSinTarifas($r->getContent());

        /* Los otros dos endpoints siguen sin plata (tests 27). */
        $consumo = $this->getJson('api/mi-consumo-ia');
        $consumo->assertStatus(200);
        $this->assertSinTarifas($consumo->getContent());
        $this->assertStringNotContainsString('consumo_usd', $consumo->getContent());
        $this->assertStringNotContainsString('tope_usd', $consumo->getContent());
    }

    /* -------------------------------------------------------------------------------------------------
     | Siembras y ayudas
     * ---------------------------------------------------------------------------------------------- */

    /**
     * GET del detalle como el dueño, con los parámetros que se pidan.
     *
     * @param  array  $parametros
     * @return \Illuminate\Testing\TestResponse
     */
    protected function detalle(array $parametros = [])
    {
        $this->actingAs($this->comercio, 'sanctum');

        $url = self::RUTA . (empty($parametros) ? '' : '?' . http_build_query($parametros));

        return $this->getJson($url);
    }

    /**
     * Pone el plan «Inicial» del dueño: tope en dólares y tarifas.
     *
     * @param  float  $tope
     * @param  array  $precios
     * @param  \App\Models\User|null  $dueno
     * @return void
     */
    protected function con_plan($tope, array $precios, $dueno = null)
    {
        $dueno = is_null($dueno) ? $this->comercio : $dueno;

        $dueno->plan_ia_nombre = 'Inicial';
        $dueno->plan_ia_tope_gasto_usd_mensual = $tope;
        $dueno->plan_ia_precios = json_encode($precios);
        $dueno->save();
    }

    /**
     * Siembra de «diciembre» de §6 del plan: tokens, Serper, imágenes y el ruido que no tiene que entrar.
     * Total esperado: US$ 3,66.
     *
     * @return void
     */
    protected function sembrar_diciembre()
    {
        $this->con_plan(10, self::PRECIOS);
        $this->guardar_precio_de_serper('0.01');

        /* Asistente personal: 1.300.000 tokens, US$ 2,20. */
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'chat_mensaje', 1000000, 250000);
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'chat_titulo', 0, 50000);

        /* Agente de WhatsApp: 650.000 tokens, US$ 1,10. */
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'whatsapp_respuesta', 500000, 125000);
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'whatsapp_sugerencia', 0, 25000);

        /* Embeddings: 5.500.000 tokens, US$ 0,11. */
        $this->tokens($this->comercio, 'text-embedding-3-small', 'openai', 'embeddings_articulos', 5000000, 0);
        $this->tokens($this->comercio, 'text-embedding-3-small', 'openai', 'embeddings_busqueda', 500000, 0);

        /* Serper: 19 filas, 15 cobradas, US$ 0,15. */
        for ($i = 0; $i < 10; $i++) {
            $this->evento_de_serper($this->comercio, 'imagenes_seleccion', true, 1);
        }
        $this->evento_de_serper($this->comercio, 'imagenes_asistente', true, 2);
        $this->evento_de_serper($this->comercio, 'ficha_articulo_web', true, null);
        for ($i = 0; $i < 2; $i++) {
            $this->evento_de_serper($this->comercio, 'descripcion_articulo', true, 1);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->evento_de_serper($this->comercio, 'serper_resolver_enlaces', true, 0);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->evento_de_serper($this->comercio, 'imagenes_seleccion', false, null);
        }

        /* Imágenes: 0,04 y 0,06 de diciembre y una fallida sin consumo (la más nueva). */
        $this->imagen($this->comercio, 'Placa de diciembre uno', 'lista', 0.04, '2026-12', '2026-12-03 10:00:00');
        $this->imagen($this->comercio, 'Placa de diciembre dos', 'lista', 0.06, '2026-12', '2026-12-05 10:00:00');
        $this->imagen($this->comercio, 'Placa fallida', 'fallida', null, null, '2026-12-10 10:00:00');

        /* Ruido que NO entra en diciembre: la imagen y el chat de noviembre (30/11 23:30). */
        $this->imagen($this->comercio, 'Placa de noviembre', 'lista', 0.40, '2026-11', '2026-11-20 10:00:00');
        $this->tokens($this->comercio, 'deepseek-v4-flash', 'deepseek', 'chat_mensaje', 0, 100000, '2026-11-30 23:30:00');

        /* Ruido que NO entra nunca: una fila de cada tabla de otro dueño. */
        $this->otro_con_datos_propios();
    }

    /**
     * El otro dueño, con su plan y una fila de cada tabla de diciembre (chat 0,40; Serper 0,01; imagen 0,05).
     *
     * @return \App\Models\User
     */
    protected function otro_con_datos_propios()
    {
        if (! is_null($this->otro)) {
            return $this->otro;
        }

        $this->otro = $this->otro_dueno();
        $this->con_plan(10, self::PRECIOS, $this->otro);
        $this->guardar_precio_de_serper('0.01');

        $this->tokens($this->otro, 'deepseek-v4-flash', 'deepseek', 'chat_mensaje', 0, 100000);
        $this->evento_de_serper($this->otro, 'imagenes_seleccion', true, 1);
        $this->imagen($this->otro, 'Placa del otro', 'lista', 0.05, '2026-12', '2026-12-04 10:00:00');

        return $this->otro;
    }

    /**
     * Un modelo sin tarifa (gpt-desconocido, de OpenAI) usado en dos procesos: 1.000.000 de entrada en
     * `transcripcion_audio` y 100.000 de salida en `chat_hilo`.
     *
     * @return void
     */
    protected function sembrar_modelo_sin_tarifa()
    {
        $this->tokens($this->comercio, 'gpt-desconocido', 'openai', 'transcripcion_audio', 1000000, 0);
        $this->tokens($this->comercio, 'gpt-desconocido', 'openai', 'chat_hilo', 0, 100000);
    }

    /**
     * Una fila de consumo de tokens.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $modelo
     * @param  string  $proveedor
     * @param  string  $proceso
     * @param  int  $entrada
     * @param  int  $salida
     * @param  string|null  $cuando  Instante (por defecto, ahora).
     * @return void
     */
    protected function tokens($dueno, $modelo, $proveedor, $proceso, $entrada, $salida, $cuando = null)
    {
        $cuando = is_null($cuando) ? Carbon::now() : Carbon::parse($cuando);

        AiTokenUsage::create([
            'user_id'                     => $dueno->id,
            'auth_user_id'                => $dueno->id,
            'proceso'                     => $proceso,
            'proveedor'                   => $proveedor,
            'modelo'                      => $modelo,
            'input_tokens'                => $entrada,
            'output_tokens'               => $salida,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => $cuando,
            'updated_at'                  => $cuando,
        ]);
    }

    /**
     * Un evento de Serper. Cada uno tiene su propio instante (un minuto antes que el siguiente sembrado, para
     * poder comprobar el orden) y su consulta única `<proceso>#<n>`.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $proceso
     * @param  bool  $ok
     * @param  float|int|null  $creditos
     * @return void
     */
    protected function evento_de_serper($dueno, $proceso, $ok, $creditos)
    {
        $this->secuencia_de_serper++;

        SerperUsageEvent::create([
            'event_uuid'     => (string) Str::uuid(),
            'user_id'        => $dueno->id,
            'auth_user_name' => 'Empleado Pérez',
            'process'        => $proceso,
            'endpoint'       => $proceso === 'serper_resolver_enlaces' ? 'resolve' : 'search',
            'query'          => $proceso . '#' . $this->secuencia_de_serper,
            'ok'             => $ok,
            'http_status'    => $ok ? 200 : 500,
            'credits'        => $creditos,
            'occurred_at'    => Carbon::parse('2026-12-10 08:00:00')->addMinutes($this->secuencia_de_serper),
        ]);
    }

    /**
     * El precio por consulta de Serper que empujó el admin (tabla de instancia `admin_sync_settings`).
     *
     * @param  string  $precio
     * @return void
     */
    protected function guardar_precio_de_serper($precio)
    {
        DB::table('admin_sync_settings')->updateOrInsert(
            ['key' => 'serper_usd_por_consulta'],
            ['value' => $precio, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    /**
     * Un pedido de imagen del dueño.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $descripcion
     * @param  string  $estado
     * @param  float|null  $costo  null = sin consumo registrado
     * @param  string|null  $periodo  YYYY-MM del consumo
     * @param  string  $creado
     * @return \App\Models\IaImagenPedido
     */
    protected function imagen($dueno, $descripcion, $estado, $costo, $periodo, $creado)
    {
        return IaImagenPedido::create([
            'uuid'                  => (string) Str::uuid(),
            'user_id'               => $dueno->id,
            'prompt'                => $descripcion,
            'tamano'                => 'cuadrada',
            'estado'                => $estado,
            'costo_usd'             => $costo,
            'consumo_registrado_en' => is_null($costo) ? null : Carbon::parse($creado),
            'consumo_periodo'       => $periodo,
            'created_at'            => Carbon::parse($creado),
            'updated_at'            => Carbon::parse($creado),
        ]);
    }

    /**
     * Indexa la lista de procesos del API por código de proceso.
     *
     * @param  array  $procesos
     * @return array
     */
    protected function por_proceso(array $procesos)
    {
        $indexados = [];

        foreach ($procesos as $proceso) {
            $indexados[$proceso['proceso']] = $proceso;
        }

        return $indexados;
    }

    /**
     * Código de proceso => nombre en español, de la lista de procesos del API.
     *
     * @param  array  $procesos
     * @return array
     */
    protected function nombres_por_proceso(array $procesos)
    {
        $nombres = [];

        foreach ($procesos as $proceso) {
            $nombres[$proceso['proceso']] = $proceso['nombre'];
        }

        ksort($nombres);

        return $nombres;
    }

    /**
     * Que el texto no traiga los valores de las tarifas reconocibles, ni los nombres que las llevan, ni los
     * nombres de modelo.
     *
     * @param  string  $texto
     * @return void
     */
    protected function assertSinTarifas($texto)
    {
        foreach (['123.45', '987.65', '234.56', '345.67', '0.0777'] as $valor) {
            $this->assertStringNotContainsString($valor, (string) $texto);
        }

        foreach (['plan_ia_precios', 'precios_ia', 'cache_write', 'cache_read', 'serper_usd_por_consulta'] as $clave) {
            $this->assertStringNotContainsString($clave, (string) $texto);
        }

        foreach (['claude-sonnet-5', 'deepseek-v4-flash', 'text-embedding-3-small', 'gpt-desconocido'] as $modelo) {
            $this->assertStringNotContainsString($modelo, (string) $texto);
        }
    }
}
