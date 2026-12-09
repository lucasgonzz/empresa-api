<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CargaSinPropuestaIaHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Sale;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeTareasDelAsistente;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AsistenteWhatsapp\TareasDelAsistenteTestCase;

/**
 * Misión asistente-diario-20261205, unidades U1 y U2 (problema F1, alta) — el efectivo de CADA sucursal, también desde
 * la tarea programada, y la guarda «Ojo: todavía no lo dejé preparado» que no debe pisar una tarea ya programada.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversaciones 25-27 del 04/12/2026): el dueño pidió «¿cuánto efectivo entró en cada
 * sucursal?» y, sin cajas, el asistente no pudo separarlo: `flujo_caja` es de todo el negocio y
 * `consultar_resumen_de_ventas` no tenía filtro de sucursal (la única combinación, `agrupar_por: sucursal` con el filtro
 * `metodo_de_pago: Efectivo`, suma la venta ENTERA y con pagos mixtos infla el efectivo). Después programó una tarea
 * diaria con ese resumen y, al despertar, la tarea fue a `flujo_caja` y contestó «no puedo separarte cuánto entró en
 * cada una». Y al confirmar la tarea la persona leyó «Ojo: todavía no lo dejé preparado…» porque la guarda de la carga
 * no cuenta `programar_tarea_del_asistente` como algo resuelto.
 *
 * Fixture del PLAN §6 (hoy): sucursal «CENTRO» (A) y «LOCAL (PJE CARMEN FRIAS)» (B);
 *   - venta 1 en A, total 1.000, cobrada en Efectivo;
 *   - venta 2 en A, total 500, cobrada 300 Efectivo + 200 Tarjeta (dos filas del pivot de cobros);
 *   - venta 3 en B, total 700, Efectivo;
 *   - venta 4 sin sucursal, total 100, Efectivo.
 *
 * Extiende la base de las tareas del asistente (dueño con la extensión de agentes de IA, reloj fijo y cola doblada):
 * el modelo es un Http::fake, ningún test sale a la red.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U241_Efectivo_por_sucursal_y_tarea_Test extends TareasDelAsistenteTestCase
{
    /** @var Address Sucursal A: «CENTRO». */
    protected $sucursal_a;

    /** @var Address Sucursal B: «LOCAL (PJE CARMEN FRIAS)». */
    protected $sucursal_b;

    /** El texto con el que el modelo cierra el turno de la tarea (CA6). */
    const TEXTO_DE_LA_TAREA = 'Efectivo de hoy. CENTRO: $1.300. LOCAL (PJE CARMEN FRIAS): $700.';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u241',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u241',
            'services.deepseek.model'          => 'deepseek-general-u241',
            'services.deepseek.model_agil'     => 'deepseek-flash-u241',
            'services.deepseek.model_profundo' => 'deepseek-pro-u241',
            'services.deepseek.model_vision'   => 'deepseek-vision-u241',
            'broadcasting.default'             => 'null',
        ]);

        // El dueño del caso real: DeepSeek ágil y en «resuelto» (por WhatsApp las cargas esperan el sí por texto).
        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Arma las dos sucursales y las cuatro ventas de hoy del PLAN §6.
     *
     * @return void
     */
    protected function armar_ventas_de_hoy()
    {
        $this->sucursal_a = Address::create(['street' => 'CENTRO', 'user_id' => $this->comercio->id]);
        $this->sucursal_b = Address::create(['street' => 'LOCAL (PJE CARMEN FRIAS)', 'user_id' => $this->comercio->id]);

        $efectivo = $this->metodo('Efectivo');
        $tarjeta  = $this->metodo('Tarjeta');

        $venta_1 = $this->venta(1000, $this->sucursal_a->id);
        $this->cobro($venta_1, $efectivo, 1000);

        $venta_2 = $this->venta(500, $this->sucursal_a->id);
        $this->cobro($venta_2, $efectivo, 300);
        $this->cobro($venta_2, $tarjeta, 200);

        $venta_3 = $this->venta(700, $this->sucursal_b->id);
        $this->cobro($venta_3, $efectivo, 700);

        $venta_4 = $this->venta(100, null);
        $this->cobro($venta_4, $efectivo, 100);
    }

    /**
     * El método de pago por nombre (lo crea si el fixture de la base no lo trae).
     *
     * @param  string  $nombre
     * @return CurrentAcountPaymentMethod
     */
    protected function metodo($nombre)
    {
        $metodo = CurrentAcountPaymentMethod::where('name', $nombre)->whereNull('c_a_payment_method_type_id')->first();

        return is_null($metodo) ? CurrentAcountPaymentMethod::create(['name' => $nombre]) : $metodo;
    }

    /**
     * Una venta terminada, de mostrador, en pesos, de hoy.
     *
     * @param  float  $total
     * @param  int|null  $address_id  Sucursal de la venta (null = sin sucursal).
     * @return Sale
     */
    protected function venta($total, $address_id)
    {
        return Sale::create([
            'user_id'    => $this->comercio->id,
            'total'      => $total,
            'terminada'  => 1,
            'moneda_id'  => 1,
            'address_id' => $address_id,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * Una fila del pivot de cobros de la venta (current_acount_payment_method_sale).
     *
     * @param  Sale  $venta
     * @param  CurrentAcountPaymentMethod  $metodo
     * @param  float  $monto
     * @return void
     */
    protected function cobro(Sale $venta, CurrentAcountPaymentMethod $metodo, $monto)
    {
        DB::table('current_acount_payment_method_sale')->insert([
            'current_acount_payment_method_id' => $metodo->id,
            'sale_id'                          => $venta->id,
            'amount'                           => $monto,
            'discount_amount'                  => null,
            'caja_id'                          => null,
            'created_at'                       => now(),
            'updated_at'                       => now(),
        ]);
    }

    /**
     * Llama a una herramienta de lectura por el despacho real del bucle y devuelve el JSON decodificado.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function consulta($nombre, array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u241_' . uniqid(),
            'name'  => $nombre,
            'input' => $input,
        ]], $conversation);

        $contenido = json_decode((string) $resultados[0]['content'], true);

        $this->assertIsArray($contenido, 'La herramienta contesta un JSON: ' . $resultados[0]['content']);

        return $contenido;
    }

    /**
     * Los grupos de un resumen por etiqueta.
     *
     * @param  array  $resumen
     * @return array<string, array>
     */
    protected function grupos(array $resumen)
    {
        $grupos = [];

        foreach ($resumen['grupos'] as $grupo) {
            $grupos[$grupo['etiqueta']] = $grupo;
        }

        return $grupos;
    }

    /**
     * La definición de una herramienta tal como la ve el modelo.
     *
     * @param  string  $nombre
     * @return array|null
     */
    protected function definicion($nombre)
    {
        $herramientas = array_merge(
            (new AsistenteIaService())->herramientas_de_lectura(),
            HerramientasDeTareasDelAsistente::definiciones()
        );

        foreach ($herramientas as $herramienta) {
            if ($herramienta['name'] === $nombre) {
                return $herramienta;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // U1 — CA1 a CA5: el filtro por sucursal, la nota de flujo_caja y la tarea
    // ---------------------------------------------------------------------

    /**
     * CA1: `sucursal: "centro"` con `agrupar_por: metodo_de_pago` dice lo que entró en CADA método en esa sucursal;
     * la venta con pago mixto se reparte por el pivot (Efectivo 1.300 = 1.000 + 300; Tarjeta 200), no se suma entera.
     *
     * @test
     */
    public function efectivo_de_una_sucursal_por_metodo()
    {
        $this->armar_ventas_de_hoy();

        $hoy = Carbon::now()->format('Y-m-d');

        $resumen = $this->consulta('consultar_resumen_de_ventas', ['desde' => $hoy, 'hasta' => $hoy, 'sucursal' => 'centro', 'agrupar_por' => 'metodo_de_pago']);

        $this->assertArrayNotHasKey('error', $resumen, json_encode($resumen));
        $this->assertArrayHasKey('sucursal', $resumen, 'La respuesta dice qué sucursal resolvió: ' . json_encode($resumen));
        $this->assertSame('CENTRO', $resumen['sucursal']);

        $grupos = $this->grupos($resumen);

        $this->assertArrayHasKey('Efectivo', $grupos, json_encode($resumen));
        $this->assertEquals(1300.0, $grupos['Efectivo']['total'], 'Efectivo de CENTRO: 1.000 de la venta 1 + 300 de la venta 2 (mixta).');
        $this->assertArrayHasKey('Tarjeta', $grupos);
        $this->assertEquals(200.0, $grupos['Tarjeta']['total']);
        $this->assertEquals(1500.0, $resumen['total'], 'El total del período de esa sucursal: 1.000 + 500.');
        $this->assertSame(2, $resumen['cantidad_de_ventas']);
    }

    /**
     * CA2: otra sucursal da lo suyo; sin `sucursal` el total es el de siempre (todo lo vendido: 1.000 + 500 + 700 +
     * 100 = 2.300, incluida la venta sin sucursal); una sucursal que no existe es un `error` que
     * nombra las que hay.
     *
     * @test
     */
    public function otra_sucursal_sin_filtro_e_inexistente()
    {
        $this->armar_ventas_de_hoy();

        $hoy = Carbon::now()->format('Y-m-d');

        $local = $this->consulta('consultar_resumen_de_ventas', ['desde' => $hoy, 'hasta' => $hoy, 'sucursal' => 'Pje, Carmen Frías', 'agrupar_por' => 'metodo_de_pago']);

        $this->assertArrayNotHasKey('error', $local, json_encode($local));
        $grupos = $this->grupos($local);

        $this->assertArrayHasKey('Efectivo', $grupos, json_encode($local));
        $this->assertEquals(700.0, $grupos['Efectivo']['total']);
        $this->assertSame(1, $local['cantidad_de_ventas']);

        $todo = $this->consulta('consultar_resumen_de_ventas', ['desde' => $hoy, 'hasta' => $hoy]);

        $this->assertEquals(2300.0, $todo['total'], 'Sin sucursal, el total es el de todo el negocio, como hoy.');
        $this->assertArrayNotHasKey('sucursal', $todo, 'Sin filtro la respuesta no inventa una sucursal.');

        $palermo = $this->consulta('consultar_resumen_de_ventas', ['desde' => $hoy, 'hasta' => $hoy, 'sucursal' => 'Palermo']);

        $this->assertArrayHasKey('error', $palermo, 'Una sucursal inexistente no se ignora: se dice.');
        $this->assertStringContainsString('CENTRO', $palermo['error']);
        $this->assertStringContainsString('LOCAL (PJE CARMEN FRIAS)', $palermo['error']);
    }

    /**
     * CA3: la propiedad `sucursal` existe en el esquema (justo después de `metodo_de_pago`), `hasta_hora` sigue siendo
     * la última (T150) y la descripción le dice al modelo que `flujo_caja` no separa por sucursal.
     *
     * @test
     */
    public function esquema_y_descripcion()
    {
        $resumen = $this->definicion('consultar_resumen_de_ventas');

        $this->assertNotNull($resumen);

        $propiedades = array_keys($resumen['input_schema']['properties']);

        $this->assertContains('sucursal', $propiedades, 'El esquema ofrece `sucursal`.');
        $this->assertSame('hasta_hora', end($propiedades), 'hasta_hora sigue siendo lo último del esquema (T150).');

        $posicion_de_metodo = array_search('metodo_de_pago', $propiedades, true);

        $this->assertSame($posicion_de_metodo + 1, array_search('sucursal', $propiedades, true), '`sucursal` va justo después de `metodo_de_pago`.');
        $this->assertStringContainsString('flujo_caja NO separa por sucursal', (string) $resumen['description']);
    }

    /**
     * CA4: con dos sucursales o más, el flujo de caja avisa que es de todo el negocio y manda a
     * `consultar_resumen_de_ventas`; con una sola no trae la nota.
     *
     * @test
     */
    public function flujo_caja_avisa_que_no_separa()
    {
        Address::create(['street' => 'CENTRO', 'user_id' => $this->comercio->id]);
        Address::create(['street' => 'LOCAL (PJE CARMEN FRIAS)', 'user_id' => $this->comercio->id]);

        $hoy = Carbon::now()->format('Y-m-d');

        $con_dos = $this->consulta('consultar_reporte_contable', ['reporte' => 'flujo_caja', 'desde' => $hoy, 'hasta' => $hoy]);

        $this->assertArrayNotHasKey('error', $con_dos, json_encode($con_dos));
        $this->assertArrayHasKey('nota_sucursales', $con_dos, 'Con 2 sucursales el reporte avisa que no las separa.');
        $this->assertStringContainsString('consultar_resumen_de_ventas', $con_dos['nota_sucursales']);

        // Un negocio con una sola sucursal no recibe la nota.
        $otro = $this->otro_dueno();
        Address::create(['street' => 'UNICA', 'user_id' => $otro->id]);

        $conversation = AiConversation::create(['user_id' => $otro->id, 'auth_user_id' => $otro->id]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u241_una',
            'name'  => 'consultar_reporte_contable',
            'input' => ['reporte' => 'flujo_caja', 'desde' => $hoy, 'hasta' => $hoy],
        ]], $conversation);

        $con_una = json_decode((string) $resultados[0]['content'], true);

        $this->assertIsArray($con_una);
        $this->assertArrayNotHasKey('error', $con_una, json_encode($con_una));
        $this->assertArrayNotHasKey('nota_sucursales', $con_una, 'Con una sola sucursal no hay nada que separar.');
    }

    /**
     * CA5: la descripción de `instruccion` de la tarea le dice al modelo que, si ya contestó eso con una consulta,
     * la instrucción nombra CUÁL y con qué parámetros (programar y reprogramar).
     *
     * @test
     */
    public function la_tarea_nombra_la_consulta()
    {
        foreach ([HerramientasDeTareasDelAsistente::PROGRAMAR, HerramientasDeTareasDelAsistente::REPROGRAMAR] as $nombre) {

            $definicion = $this->definicion($nombre);

            $this->assertNotNull($definicion);

            $descripcion = (string) $definicion['input_schema']['properties']['instruccion']['description'];

            $this->assertStringContainsString('con qué parámetros', $descripcion, 'Descripción de `instruccion` en ' . $nombre);
        }
    }

    // ---------------------------------------------------------------------
    // U1 — CA6: el turno desatendido de la tarea
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA6 (el caso real, de punta a punta): la tarea diaria cuya instrucción pide «el efectivo de cada sucursal»
     * despierta; el modelo (doble) llama dos veces `consultar_resumen_de_ventas`, una por sucursal; las dos respuestas
     * traen 1.300 y 700 y el texto final llega tal cual, sin reintento de cifras: dos pedidos al modelo (las dos
     * llamadas juntas y el cierre).
     *
     * @test
     */
    public function la_tarea_desatendida_separa_por_sucursal()
    {
        $this->armar_ventas_de_hoy();

        $this->ahora(self::SABADO);

        // La conversación vigente del dueño por WhatsApp.
        $conversacion = $this->conversacion_whatsapp(Carbon::now()->subMinutes(30));
        $this->mensaje($conversacion, 'user', 'listo', ['contenido' => 'Pasame todos los días el efectivo de cada sucursal']);
        $this->mensaje($conversacion, 'assistant', 'listo', ['contenido' => 'Listo, quedó programado.']);

        $tarea = $this->tarea_del_asistente([
            'instruccion'          => 'consultar_resumen_de_ventas de hoy, una llamada por sucursal con agrupar_por metodo_de_pago, y pasale el efectivo de cada una',
            'fecha_inicio'         => '2026-11-21',
            'hora'                 => '10:01',
            'franja'               => null,
            'proxima_ejecucion_at' => '2026-11-21 10:01:00',
        ]);

        $this->despertar();

        $ejecuciones = $this->ejecuciones($tarea->id);

        $this->assertCount(1, $ejecuciones, 'El comando despertó la tarea.');

        $hoy = Carbon::now()->format('Y-m-d');

        Http::fake([
            'api.deepseek.com/*'  => function ($request) use ($hoy) {
                $cuerpo = json_decode($request->body(), true);
                $ultimo = $cuerpo['messages'][count($cuerpo['messages']) - 1];

                $con_resultados = isset($ultimo['content']) && is_array($ultimo['content']) && isset($ultimo['content'][0]['type']) && $ultimo['content'][0]['type'] === 'tool_result';

                if ($con_resultados) {
                    return Http::response($this->respuesta_final(self::TEXTO_DE_LA_TAREA), 200);
                }

                return Http::response([
                    'model'       => 'deepseek-flash-u241',
                    'stop_reason' => 'tool_use',
                    'content'     => [
                        ['type' => 'tool_use', 'id' => 'toolu_u241_a', 'name' => 'consultar_resumen_de_ventas', 'input' => ['desde' => $hoy, 'hasta' => $hoy, 'sucursal' => 'CENTRO', 'agrupar_por' => 'metodo_de_pago']],
                        ['type' => 'tool_use', 'id' => 'toolu_u241_b', 'name' => 'consultar_resumen_de_ventas', 'input' => ['desde' => $hoy, 'hasta' => $hoy, 'sucursal' => 'LOCAL (PJE CARMEN FRIAS)', 'agrupar_por' => 'metodo_de_pago']],
                    ],
                    'usage'       => ['input_tokens' => 300, 'output_tokens' => 30],
                ], 200);
            },
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);

        (new ResponderMensajeChatIaJob((int) $ejecuciones[0]->ai_message_id))->handle();

        $pedidos = [];

        foreach (Http::recorded() as $par) {
            $cuerpo = json_decode($par[0]->body(), true);

            if (is_array($cuerpo) && isset($cuerpo['tools'], $cuerpo['messages'])) {
                $pedidos[] = $cuerpo;
            }
        }

        $this->assertCount(2, $pedidos, 'Un pedido con las dos consultas y el cierre; ningún reintento de cifras.');

        $ultimo = $pedidos[1]['messages'][count($pedidos[1]['messages']) - 1];
        $resultados = [];

        foreach ($ultimo['content'] as $bloque) {
            if (is_array($bloque) && isset($bloque['type']) && $bloque['type'] === 'tool_result') {
                $resultados[] = is_string($bloque['content']) ? json_decode($bloque['content'], true) : $bloque['content'];
            }
        }

        $this->assertCount(2, $resultados, 'Las dos consultas, una por sucursal.');

        $this->assertArrayHasKey('sucursal', $resultados[0], 'El tool_result de la primera trae la sucursal resuelta: ' . json_encode($resultados[0]));
        $this->assertSame('CENTRO', $resultados[0]['sucursal']);
        $this->assertEquals(1300.0, $this->grupos($resultados[0])['Efectivo']['total']);

        $this->assertArrayHasKey('sucursal', $resultados[1], 'El tool_result de la segunda trae la sucursal resuelta: ' . json_encode($resultados[1]));
        $this->assertSame('LOCAL (PJE CARMEN FRIAS)', $resultados[1]['sucursal']);
        $this->assertEquals(700.0, $this->grupos($resultados[1])['Efectivo']['total']);

        $assistant = AiMessage::find((int) $ejecuciones[0]->ai_message_id);

        $this->assertSame(self::TEXTO_DE_LA_TAREA, $assistant->contenido, 'El texto final llega tal cual.');
    }

    // ---------------------------------------------------------------------
    // U2 — CA7 y CA8: la guarda de «¿lo cargo?» sin propuesta y la tarea programada
    // ---------------------------------------------------------------------

    /**
     * Respuesta final del modelo (forma de Anthropic, la que entiende el cliente de DeepSeek).
     *
     * @param  string  $texto
     * @return array
     */
    protected function respuesta_final($texto)
    {
        return [
            'model'       => 'deepseek-flash-u241',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Respuesta del modelo que pide una herramienta.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function pide($nombre, array $input)
    {
        return [
            'model'       => 'deepseek-flash-u241',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_u241_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * El modelo contesta con la secuencia dada; agotada, un 500 (así una llamada de más queda grabada y se cuenta).
     *
     * @param  array<int, array>  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U241)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los pedidos que el servicio le hizo al modelo.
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
     * El turno por WhatsApp (canal sin botones, con acciones): el pedido del dueño y el assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function turno_por_whatsapp($pedido)
    {
        // 🔴 Reloj real: el reintento de las guardas mide su presupuesto de segundos contra el reloj del proceso, y con
        // el Carbon congelado de la base (un sábado de noviembre) el presupuesto «se agota» y corta el reintento.
        Carbon::setTestNow(null);

        $conversation = $this->conversacion_whatsapp();

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => $pedido]);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Cuántas tareas programadas tiene el dueño, sin contar las de «onboarding» (la charla para conocer el negocio las
     * deja sola al primer turno por WhatsApp: no son lo que se mide acá).
     *
     * @return int
     */
    protected function tareas_del_dueno()
    {
        return DB::table('ai_tareas_del_asistente')->where('owner_id', $this->comercio->id)->where('area', '!=', 'onboarding')->count();
    }

    /** La respuesta del modelo del caso real: confirma una tarea y OFRECE otra cosa en forma de pregunta. */
    const CONFIRMA_Y_OFRECE = 'Quedó programado: todos los días a las 21:00 te paso el efectivo de cada sucursal. ¿Querés que lo prepare también para mañana?';

    /**
     * 🔴 CA7: el modelo programa la tarea (`programar_tarea_del_asistente` contesta OK) y cierra con la oferta de
     * arriba. Programar la tarea ES la acción hecha: la guarda de «¿lo cargo?» sin propuesta no se prende, la persona
     * no lee «Ojo: todavía no lo dejé preparado…» y no hay reintento (dos pedidos al modelo: la herramienta y el
     * cierre).
     *
     * @test
     */
    public function la_guarda_no_pisa_una_tarea_programada()
    {
        $tareas_antes = $this->tareas_del_dueno();

        $this->el_modelo_contesta([
            $this->pide(HerramientasDeTareasDelAsistente::PROGRAMAR, [
                'titulo'      => 'Efectivo de cada sucursal',
                'instruccion' => 'consultar_resumen_de_ventas de hoy, una llamada por sucursal con agrupar_por metodo_de_pago, y pasale el efectivo de cada una',
                'recurrencia' => 'diaria',
                'hora'        => '21:00',
            ]),
            $this->respuesta_final(self::CONFIRMA_Y_OFRECE),
            $this->respuesta_final(self::CONFIRMA_Y_OFRECE),
        ]);

        list($conversation, $assistant) = $this->turno_por_whatsapp('Programame que todos los días a las 21 me pases el efectivo de cada sucursal');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        // Precondición: la tarea se programó de verdad (si no, el test no mide la guarda).
        $this->assertSame($tareas_antes + 1, $this->tareas_del_dueno(), 'La herramienta programó la tarea.');

        $this->assertStringNotContainsString(CargaSinPropuestaIaHelper::TEXTO_HONESTO, $texto, 'La tarea ya está programada: no hay carga pendiente que avisar.');
        $this->assertSame(self::CONFIRMA_Y_OFRECE, $texto);
        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el cierre: sin reintento de la guarda de carga.');
    }

    /**
     * CA8 (guardián: la guarda de hoy debe seguir andando): el mismo texto SIN haber llamado a la herramienta de tareas
     * es una afirmación sin respaldo; la guarda dispara como siempre (reintento y, como el modelo insiste, el aviso).
     *
     * @test
     */
    public function sin_tarea_la_guarda_sigue()
    {
        $tareas_antes = $this->tareas_del_dueno();

        $this->el_modelo_contesta([
            $this->respuesta_final(self::CONFIRMA_Y_OFRECE),
            $this->respuesta_final(self::CONFIRMA_Y_OFRECE),
        ]);

        list($conversation, $assistant) = $this->turno_por_whatsapp('Programame que todos los días a las 21 me pases el efectivo de cada sucursal');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($tareas_antes, $this->tareas_del_dueno(), 'Nadie programó nada.');
        $this->assertStringContainsString(CargaSinPropuestaIaHelper::TEXTO_HONESTO, $texto);
        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y el único reintento de la guarda.');
    }
}
