<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ReporteContableIaHelper;
use App\Models\CurrentAcountPaymentMethod;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeTareasDelAsistente;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261219 (Z3) — el informe programado que no traía lo cobrado.
 *
 * EL CASO REAL (informe del 19/12/2026): el dueño pidió una tarea diaria con «lo cobrado» y la instrucción que armó el
 * modelo sólo traía lo vendido (`consultar_resumen_de_ventas`): las cobranzas de cuenta corriente quedaban afuera y el
 * informe de cada día mostraba una plata distinta de la que había entrado a la caja.
 *
 * Dos cosas que protege este archivo:
 *  - la INDICACIÓN: la descripción de `instruccion` de `programar_tarea_del_asistente` y de `reprogramar_tarea_del_asistente`
 *    le dice al modelo que, si la persona pide lo cobrado / las cobranzas, la instrucción suma `flujo_caja` del mismo período
 *    y pide contestar SEPARADO lo vendido de lo cobrado de cuenta corriente (y esa oración llega de verdad al pedido que
 *    sale al modelo);
 *  - el DATO que esa indicación pide: `flujo_caja` trae `cobranzas_cuenta_corriente_por_metodo` (sin la venta de mostrador),
 *    sólo en pesos, y su `que_es` explica la diferencia entre cobros_mostrador y cobranzas_cuenta_corriente.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class Z3_Informe_programado_con_cobros_Test extends EmpresaTestCase
{
    use EscenariosDePlata;
    use EnviosAClientesFixtures;

    /** El día del escenario de plata. */
    const DIA = '2026-12-10';

    /**
     * Libera lo que el escenario de plata haya creado, antes del rollback.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Las definiciones de las dos herramientas de tareas, por nombre.
     *
     * @return array<string, array>
     */
    protected function definiciones_de_tareas()
    {
        $por_nombre = [];

        foreach (HerramientasDeTareasDelAsistente::definiciones() as $definicion) {
            $por_nombre[$definicion['name']] = $definicion;
        }

        return $por_nombre;
    }

    /**
     * Todos los textos de un árbol (descripciones incluidas), a lo ancho.
     *
     * @param  mixed  $arbol
     * @return array<int, string>
     */
    protected function textos_de($arbol)
    {
        if (is_string($arbol)) {
            return [$arbol];
        }

        $textos = [];

        if (is_array($arbol)) {
            foreach ($arbol as $hijo) {
                $textos = array_merge($textos, $this->textos_de($hijo));
            }
        }

        return $textos;
    }

    /**
     * CA13 — La descripción de `instruccion` de PROGRAMAR y de REPROGRAMAR trae la indicación de los cobros, completa.
     *
     * @test
     */
    public function la_indicacion_de_cobros_esta_en_las_dos_herramientas()
    {
        $definiciones = $this->definiciones_de_tareas();

        foreach ([HerramientasDeTareasDelAsistente::PROGRAMAR, HerramientasDeTareasDelAsistente::REPROGRAMAR] as $nombre) {

            $this->assertArrayHasKey($nombre, $definiciones);

            $descripcion = (string) $definiciones[$nombre]['input_schema']['properties']['instruccion']['description'];

            $this->assertStringContainsString(HerramientasDeTareasDelAsistente::INDICACION_COBROS, $descripcion, 'Descripción de `instruccion` en ' . $nombre);
        }

        $indicacion = HerramientasDeTareasDelAsistente::INDICACION_COBROS;

        $this->assertStringContainsString('flujo_caja', $indicacion);
        $this->assertStringContainsString('cobranzas_cuenta_corriente_por_metodo', $indicacion);
        $this->assertStringContainsString('SEPARADO lo vendido', $indicacion);
        $this->assertStringContainsString('consultar_resumen_de_ventas', $indicacion);
    }

    /**
     * CA13 (de punta a punta) — En un turno real del dueño la oración viaja en el `tools` del pedido que sale al modelo, en las dos herramientas.
     *
     * @test
     */
    public function la_indicacion_llega_al_pedido_del_modelo()
    {
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-z3',
            'services.deepseek.model'          => 'deepseek-general-z3',
            'services.deepseek.model_agil'     => 'deepseek-flash-z3',
            'services.deepseek.model_profundo' => 'deepseek-pro-z3',
            'services.deepseek.model_vision'   => 'deepseek-vision-z3',
            'broadcasting.default'             => 'null',
        ]);

        $this->armar_negocio();

        // El dueño del caso real: DeepSeek ágil.
        $this->dueno->agente_proveedor = 'deepseek';
        $this->dueno->agente_pensamiento = 'agil';
        $this->dueno->save();

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'deepseek-flash-z3',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Dale, contame qué querés que te pase.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        // Reloj real: el servicio mide su presupuesto de segundos contra el reloj del proceso.
        Carbon::setTestNow(null);

        list($conversation, $assistant) = $this->vuelta('Programame un informe diario con lo cobrado');

        (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        $this->assertNotEmpty($bodies, 'El servicio le pidió algo al modelo.');
        $this->assertArrayHasKey('tools', $bodies[0]);

        $encontradas = [];

        foreach ($bodies[0]['tools'] as $herramienta) {
            $nombre = isset($herramienta['name']) ? $herramienta['name'] : (isset($herramienta['function']['name']) ? $herramienta['function']['name'] : '');

            if (!in_array($nombre, [HerramientasDeTareasDelAsistente::PROGRAMAR, HerramientasDeTareasDelAsistente::REPROGRAMAR], true)) {
                continue;
            }

            $encontradas[] = $nombre;

            $coincidencias = array_filter($this->textos_de($herramienta), function ($texto) {
                return strpos($texto, 'SEPARADO lo vendido') !== false
                    && strpos($texto, 'flujo_caja') !== false
                    && strpos($texto, 'cobranzas_cuenta_corriente_por_metodo') !== false;
            });

            $this->assertNotEmpty($coincidencias, 'La indicación de cobros viaja en ' . $nombre);
        }

        sort($encontradas);

        $esperadas = [HerramientasDeTareasDelAsistente::PROGRAMAR, HerramientasDeTareasDelAsistente::REPROGRAMAR];

        sort($esperadas);

        $this->assertSame($esperadas, $encontradas, 'Las dos herramientas están en el pedido.');
    }

    /**
     * CA14 — `flujo_caja` del asistente separa lo cobrado de cuenta corriente por forma de pago, sin la venta de mostrador, y no lo ofrece en dólares.
     *
     * @test
     */
    public function flujo_caja_trae_las_cobranzas_por_metodo()
    {
        $this->fijar_reloj_en(self::DIA . ' 10:00:00');

        $transferencia = CurrentAcountPaymentMethod::where('name', 'Transferencia')->first();

        if (is_null($transferencia)) {
            CurrentAcountPaymentMethod::create(['name' => 'Transferencia']);
        }

        // Una venta de mostrador en efectivo de $1.000 (NO es cobranza de cuenta corriente).
        $this->crear_venta_cobrada(TestingFerreteriaSeeder::CAJA_EFECTIVO, TestingFerreteriaSeeder::PAGO_EFECTIVO, 1000);

        // Dos cobranzas de cuenta corriente del mismo día: $2.500 por transferencia y $500 en efectivo.
        $this->cobrar_cuenta_corriente(TestingFerreteriaSeeder::CLIENTE_CC, TestingFerreteriaSeeder::CAJA_EFECTIVO, 'Transferencia', 2500);
        $this->cobrar_cuenta_corriente(TestingFerreteriaSeeder::CLIENTE_CC, TestingFerreteriaSeeder::CAJA_EFECTIVO, TestingFerreteriaSeeder::PAGO_EFECTIVO, 500);

        $owner_id = (int) auth()->user()->id;

        $reporte = ReporteContableIaHelper::reporte($owner_id, 'flujo_caja', self::DIA, self::DIA);

        $this->assertArrayNotHasKey('error', $reporte, json_encode($reporte));

        $datos = $reporte['datos'];

        $this->assertEqualsWithDelta(3000, (float) $datos['cobranzas_cuenta_corriente'], 0.01);

        $this->assertArrayHasKey('cobranzas_cuenta_corriente_por_metodo', $datos);

        $por_metodo = $datos['cobranzas_cuenta_corriente_por_metodo'];

        $this->assertCount(2, $por_metodo, 'Sólo las cobranzas: la venta de mostrador de $1.000 no va.');
        $this->assertSame('Transferencia', $por_metodo[0]['metodo']);
        $this->assertEqualsWithDelta(2500, (float) $por_metodo[0]['total'], 0.01);
        $this->assertSame('Efectivo', $por_metodo[1]['metodo']);
        $this->assertEqualsWithDelta(500, (float) $por_metodo[1]['total'], 0.01, 'Ordenado por total, de mayor a menor.');

        $this->assertStringContainsString('cobros_mostrador', $reporte['que_es']);
        $this->assertStringContainsString('cobranzas_cuenta_corriente', $reporte['que_es']);
        $this->assertStringContainsString('cobranzas_cuenta_corriente_por_metodo', $reporte['que_es']);

        // En dólares la clave no se ofrece (el desglose por método es de pesos).
        $en_dolares = ReporteContableIaHelper::reporte($owner_id, 'flujo_caja', self::DIA, self::DIA, 'dolares');

        $this->assertArrayNotHasKey('error', $en_dolares, json_encode($en_dolares));
        $this->assertArrayNotHasKey('cobranzas_cuenta_corriente_por_metodo', $en_dolares['datos']);
    }
}
