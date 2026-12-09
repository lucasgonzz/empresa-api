<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper;
use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U264 (I1 + I10, alta) — la herramienta de lectura
 * `consultar_movimientos_de_stock`: qué entró y qué salió de un artículo, con un saldo que CIERRA.
 *
 * 🔴 EL CASO REAL (San Blas, cemento Portland): el asistente dijo «hay 126», después «hay 103» y por último «hay 241», y los
 * movimientos que listó no cerraban. Los tres números eran correctos: el stock cambió durante el día por un ingreso de 160
 * unidades. Lo que falló fue que el asistente no tenía una herramienta de movimientos de stock (los sacaba de `consultar_datos`,
 * crudos, los 20 más nuevos primero y sin saldo) y que el prompt lo obligaba a decir «el dato anterior estaba mal».
 *
 * Contrato (CA1 a CA3 del PLAN):
 *  - Con el artículo y sin fechas (hoy) devuelve `stock_al_inicio`, `ingresos`, `egresos`, `stock_al_final`, `cierra`, los
 *    movimientos en orden CRONOLÓGICO con su `stock_despues`, el depósito, el comprobante («venta N° …») y quién lo cargó.
 *  - Con más de 50 movimientos trae los 50 MÁS NUEVOS (siguen en orden ascendente), dice cuántos `faltan`, y los totales se
 *    calculan sobre TODOS.
 *  - Tenencia por dueño, permiso `article.index`, registrada AL FINAL del registro de lectura y con etiqueta de progreso.
 *  - El prompt manda a consultar los movimientos antes de decir «el dato anterior estaba mal», sin perder las dos frases que
 *    fija U215.
 *
 * El escenario se arma con el motor real (`StockMovementController::crear`): nada se escribe a mano en `stock_movements`.
 * Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U264_Movimientos_de_stock_que_cierran_Test extends EmpresaTestCase
{
    /** El nombre de la herramienta nueva. */
    const HERRAMIENTA = 'consultar_movimientos_de_stock';

    /** El artículo del caso real. */
    const NOMBRE_DEL_ARTICULO = 'CEMENTO PORTLAND LOMA NEGRA X 25 KG';

    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var Address Depósito «Ferretería». */
    protected $ferreteria;

    /** @var Address Depósito «Corralón». */
    protected $corralon;

    /** @var User Empleado que carga ventas. */
    protected $leonardo;

    /** @var User Empleado que carga ventas. */
    protected $darian;

    /** @var User Empleada que carga el ingreso. */
    protected $maria;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u264',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        // El negocio del caso real tiene dos depósitos y nada más: se borra el «Principal» sembrado (adentro de la transacción del
        // test, vuelve solo al terminar) para que el reparto del artículo sea exactamente Ferretería + Corralón.
        Address::where('user_id', $this->dueno->id)->whereNull('buyer_id')->delete();

        $this->ferreteria = Address::create(['street' => 'Ferretería', 'user_id' => $this->dueno->id]);
        $this->corralon   = Address::create(['street' => 'Corralón', 'user_id' => $this->dueno->id]);

        $this->leonardo = $this->empleado_llamado('LEONARDO');
        $this->darian   = $this->empleado_llamado('DARIAN');
        $this->maria    = $this->empleado_llamado('MARIA');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un empleado del dueño con el nombre pedido.
     *
     * @param  string  $nombre
     * @return User
     */
    protected function empleado_llamado($nombre)
    {
        return User::create([
            'name'     => $nombre,
            'email'    => 'u264-' . strtolower($nombre) . '-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);
    }

    /**
     * Un empleado del dueño con EXACTAMENTE los permisos pedidos.
     *
     * @param  array<int, string>  $slugs
     * @return User
     */
    protected function empleado_con(array $slugs)
    {
        $empleado = $this->empleado_llamado('EMPLEADO' . uniqid());

        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first()
                ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /**
     * Un artículo activo del dueño, sin stock cargado.
     *
     * @param  string  $nombre
     * @param  int|null  $dueno_id  Otro dueño (por defecto el del test).
     * @return Article
     */
    protected function articulo_de_stock($nombre, $dueno_id = null)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => is_null($dueno_id) ? $this->dueno->id : $dueno_id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'iva_id'      => 2,
        ])->fresh();
    }

    /**
     * Un movimiento de stock por el MOTOR REAL (el mismo camino de una venta o de un ingreso manual).
     *
     * @param  Article  $articulo
     * @param  float  $cantidad  Con signo: negativa = sale, positiva = entra.
     * @param  string  $concepto  Nombre del concepto («Venta», «Ingreso manual»).
     * @param  Address  $deposito  De dónde sale (cantidad negativa) o adónde entra (positiva).
     * @param  User  $quien  Quien lo cargó.
     * @param  int|null  $venta_id  La venta que lo originó, si la hay.
     * @return void
     */
    protected function mover(Article $articulo, $cantidad, $concepto, Address $deposito, User $quien, $venta_id = null)
    {
        $datos = [
            'model_id'                     => $articulo->id,
            'amount'                       => $cantidad,
            'concepto_stock_movement_name' => $concepto,
        ];

        if ($cantidad < 0) {
            $datos['from_address_id'] = $deposito->id;
        } else {
            $datos['to_address_id'] = $deposito->id;
        }

        if (!is_null($venta_id)) {
            $datos['sale_id'] = $venta_id;
        }

        // Sin sincronizar con tiendas externas (false) y con el dueño y el empleado explícitos: no hay sesión del empleado.
        (new StockMovementController(false))->crear($datos, false, $this->dueno, $quien->id);
    }

    /**
     * Una venta del dueño con el número y el empleado pedidos (el comprobante que cita el movimiento).
     *
     * @param  int  $numero
     * @param  User  $quien
     * @return Sale
     */
    protected function venta_numero($numero, User $quien)
    {
        return Sale::create([
            'user_id'     => $this->dueno->id,
            'num'         => $numero,
            'total'       => 1000,
            'terminada'   => 1,
            'moneda_id'   => 1,
            'employee_id' => $quien->id,
        ]);
    }

    /**
     * Manda a «ayer» todos los movimientos que el artículo lleva hasta ahora (el stock de partida del escenario).
     *
     * @param  Article  $articulo
     * @return void
     */
    protected function mandar_a_ayer(Article $articulo)
    {
        DB::table('stock_movements')
            ->where('article_id', $articulo->id)
            ->update(['created_at' => now()->subDay()->format('Y-m-d H:i:s')]);
    }

    /**
     * El escenario del caso real: ayer +60 a Ferretería y +66 a Corralón (126); hoy, en este orden, venta N° 11792 −20 desde
     * Ferretería (LEONARDO), N° 11793 −3 desde Corralón (DARIAN), N° 11805 −15 desde Ferretería (LEONARDO), ingreso +160 a Corralón
     * sin venta (MARIA) y venta N° 11819 −7 desde Corralón (DARIAN). Final: Ferretería 25, Corralón 216, total 241.
     *
     * @return Article
     */
    protected function escenario_del_cemento()
    {
        $articulo = $this->articulo_de_stock(self::NOMBRE_DEL_ARTICULO);

        $this->mover($articulo, 60, 'Ingreso manual', $this->ferreteria, $this->maria);
        $this->mover($articulo, 66, 'Ingreso manual', $this->corralon, $this->maria);

        $this->mandar_a_ayer($articulo);

        $this->mover($articulo, -20, 'Venta', $this->ferreteria, $this->leonardo, $this->venta_numero(11792, $this->leonardo)->id);
        $this->mover($articulo, -3, 'Venta', $this->corralon, $this->darian, $this->venta_numero(11793, $this->darian)->id);
        $this->mover($articulo, -15, 'Venta', $this->ferreteria, $this->leonardo, $this->venta_numero(11805, $this->leonardo)->id);
        $this->mover($articulo, 160, 'Ingreso manual', $this->corralon, $this->maria);
        $this->mover($articulo, -7, 'Venta', $this->corralon, $this->darian, $this->venta_numero(11819, $this->darian)->id);

        // Precondición del fixture: el motor real dejó el stock del caso (si esto falla, el escenario está mal armado, no la herramienta).
        $this->assertEqualsWithDelta(241, (float) $articulo->fresh()->stock, 0.005, 'Precondición: el stock total quedó en 241.');
        $this->assertEqualsWithDelta(25, $this->stock_en($articulo, $this->ferreteria), 0.005, 'Precondición: Ferretería 25.');
        $this->assertEqualsWithDelta(216, $this->stock_en($articulo, $this->corralon), 0.005, 'Precondición: Corralón 216.');

        return $articulo;
    }

    /**
     * El stock del artículo en un depósito, tal como está en `address_article`.
     *
     * @param  Article  $articulo
     * @param  Address  $deposito
     * @return float
     */
    protected function stock_en(Article $articulo, Address $deposito)
    {
        return (float) DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $deposito->id)->value('amount');
    }

    /**
     * Conversación de la persona con el assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Qué le pasó al stock del cemento?', 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_movimientos_de_stock` por el despacho real del bucle y devuelve el cuerpo decodificado (sin exigir que no
     * sea un error: cada test mira lo que le toca).
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function movimientos(array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_de($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u264_' . uniqid(),
            'name'  => self::HERRAMIENTA,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    // ---------------------------------------------------------------------
    // CA1
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1 (I1, I10): el día del cemento CIERRA. Inicio 126, ingresos 160, egresos −45, final 241, los 5 movimientos en orden
     * cronológico con su saldo (106, 103, 88, 248, 241), el ingreso de MARIA en Corralón sin comprobante y la primera venta con su
     * comprobante y su empleado, más el stock actual total y por depósito.
     *
     * @test
     */
    public function test_el_dia_del_cemento_cierra_con_deposito_comprobante_y_quien()
    {
        $articulo = $this->escenario_del_cemento();

        $cuerpo = $this->movimientos(['articulo_id' => $articulo->id]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertArrayHasKey('movimientos', $cuerpo, json_encode($cuerpo));

        $this->assertEqualsWithDelta(126, (float) $cuerpo['stock_al_inicio'], 0.005);
        $this->assertEqualsWithDelta(160, (float) $cuerpo['ingresos'], 0.005);
        $this->assertEqualsWithDelta(-45, (float) $cuerpo['egresos'], 0.005);
        $this->assertEqualsWithDelta(241, (float) $cuerpo['stock_al_final'], 0.005);
        $this->assertTrue($cuerpo['cierra'], 'El saldo cierra: 126 + 160 − 45 = 241. ' . json_encode($cuerpo));
        $this->assertSame(5, (int) $cuerpo['movimientos_en_el_periodo']);
        $this->assertSame(0, (int) $cuerpo['faltan']);

        $this->assertEqualsWithDelta(241, (float) $cuerpo['stock_actual'], 0.005);

        $por_deposito = [];

        foreach ($cuerpo['stock_por_deposito_actual'] as $fila) {
            $por_deposito[$fila['deposito']] = (float) $fila['stock'];
        }

        $this->assertEqualsWithDelta(25, $por_deposito['Ferretería'], 0.005, json_encode($cuerpo['stock_por_deposito_actual']));
        $this->assertEqualsWithDelta(216, $por_deposito['Corralón'], 0.005, json_encode($cuerpo['stock_por_deposito_actual']));

        // Los 5 en orden cronológico (el más viejo primero), con el stock total que quedó después de cada uno.
        $this->assertCount(5, $cuerpo['movimientos']);

        $despues = [];

        foreach ($cuerpo['movimientos'] as $movimiento) {
            $despues[] = (float) $movimiento['stock_despues'];
        }

        $this->assertEquals([106.0, 103.0, 88.0, 248.0, 241.0], $despues, 'Orden cronológico y saldo de cada movimiento.');

        $primero = $cuerpo['movimientos'][0];

        $this->assertEqualsWithDelta(-20, (float) $primero['cantidad'], 0.005);
        $this->assertEqualsWithDelta(126, (float) $primero['stock_antes'], 0.005);
        $this->assertSame('venta N° 11792', $primero['comprobante']);
        $this->assertSame('LEONARDO', $primero['cargado_por']);
        $this->assertSame('Ferretería', $primero['deposito']);

        $ingreso = $cuerpo['movimientos'][3];

        $this->assertEqualsWithDelta(160, (float) $ingreso['cantidad'], 0.005);
        $this->assertSame('MARIA', $ingreso['cargado_por']);
        $this->assertSame('Corralón', $ingreso['deposito']);
        $this->assertNull($ingreso['comprobante'], 'Un ingreso manual no viene de ninguna venta ni compra.');

        $this->assertSame('venta N° 11819', $cuerpo['movimientos'][4]['comprobante']);
        $this->assertSame('DARIAN', $cuerpo['movimientos'][4]['cargado_por']);
    }

    // ---------------------------------------------------------------------
    // CA2
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA2: con 55 movimientos en el día (inicio 500, 55 ventas de −1) la lista trae los 50 MÁS NUEVOS en orden ascendente
     * (del 6.º, saldo 494, al último, saldo 445), dice que `faltan` 5 y los totales cubren los 55.
     *
     * @test
     */
    public function test_con_mas_de_50_trae_los_ultimos_y_dice_cuantos_faltan()
    {
        $articulo = $this->articulo_de_stock('TORNILLO AUTOPERFORANTE U264');

        $this->mover($articulo, 500, 'Ingreso manual', $this->ferreteria, $this->maria);
        $this->mandar_a_ayer($articulo);

        for ($i = 1; $i <= 55; $i++) {
            $this->mover($articulo, -1, 'Venta', $this->ferreteria, $this->leonardo);
        }

        $this->assertEqualsWithDelta(445, (float) $articulo->fresh()->stock, 0.005, 'Precondición: 500 − 55 = 445.');

        $cuerpo = $this->movimientos(['articulo_id' => $articulo->id]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertSame(55, (int) $cuerpo['movimientos_en_el_periodo']);
        $this->assertSame(50, (int) $cuerpo['movimientos_en_esta_lista']);
        $this->assertSame(5, (int) $cuerpo['faltan']);
        $this->assertCount(50, $cuerpo['movimientos']);

        $this->assertEqualsWithDelta(494, (float) $cuerpo['movimientos'][0]['stock_despues'], 0.005, 'La lista empieza en el 6.º movimiento.');
        $this->assertEqualsWithDelta(445, (float) $cuerpo['movimientos'][49]['stock_despues'], 0.005, 'Y termina en el último.');

        // Los totales son de TODOS los movimientos, no de los 50 de la lista.
        $this->assertEqualsWithDelta(500, (float) $cuerpo['stock_al_inicio'], 0.005);
        $this->assertEqualsWithDelta(-55, (float) $cuerpo['egresos'], 0.005);
        $this->assertEqualsWithDelta(445, (float) $cuerpo['stock_al_final'], 0.005);
        $this->assertTrue($cuerpo['cierra'], json_encode($cuerpo));
    }

    /**
     * CA2: un artículo de OTRO dueño (por id) no existe para esta persona; un empleado sin `article.index` recibe el rechazo de
     * permisos de siempre y uno con `article.index` lee los movimientos.
     *
     * @test
     */
    public function test_tenencia_y_permiso()
    {
        $otro_dueno = User::create([
            'name'     => 'Otro dueño U264',
            'email'    => 'u264-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $ajeno = $this->articulo_de_stock('AJENO U264 SECRETO', $otro_dueno->id);

        $cuerpo = $this->movimientos(['articulo_id' => $ajeno->id]);

        $this->assertArrayHasKey('error', $cuerpo, 'Un artículo de otro dueño no existe para esta persona: ' . json_encode($cuerpo));
        $this->assertArrayNotHasKey('movimientos', $cuerpo);
        $this->assertStringNotContainsString('AJENO U264', json_encode($cuerpo));

        $propio = $this->articulo_de_stock('PROPIO U264');

        $this->mover($propio, 10, 'Ingreso manual', $this->ferreteria, $this->maria);

        $sin_permiso = $this->empleado_con([]);

        $rechazo = $this->movimientos(['articulo_id' => $propio->id], $sin_permiso);

        $this->assertTrue(!empty($rechazo['sin_permiso']), 'Sin article.index responde sin_permiso: ' . json_encode($rechazo));
        $this->assertArrayNotHasKey('movimientos', $rechazo);

        $con_permiso = $this->empleado_con(['article.index']);

        $lectura = $this->movimientos(['articulo_id' => $propio->id], $con_permiso);

        $this->assertEmpty($lectura['sin_permiso'] ?? null, json_encode($lectura));
        $this->assertArrayHasKey('movimientos', $lectura, json_encode($lectura));
        $this->assertCount(1, $lectura['movimientos']);
    }

    /**
     * CA2: la herramienta figura AL FINAL del registro de lectura (el orden es el prefijo del caché: lo nuevo va atrás) y tiene su
     * etiqueta de progreso, no la de por defecto.
     *
     * @test
     */
    public function test_registrada_al_final_con_etiqueta()
    {
        $nombres = array_column((new AsistenteIaService())->build_tools(false), 'name');

        $this->assertContains('consultar_historial_de_articulo', $nombres, 'Precondición: es la última de lectura de antes de esta misión.');
        $this->assertContains(self::HERRAMIENTA, $nombres, 'La herramienta está registrada.');
        $this->assertSame(
            array_search('consultar_historial_de_articulo', $nombres, true) + 1,
            array_search(self::HERRAMIENTA, $nombres, true),
            'Va al final del registro de lectura, justo después de consultar_historial_de_articulo.'
        );

        $this->assertSame('Revisando los movimientos del stock…', ProgresoIaHelper::etiqueta(self::HERRAMIENTA));
    }

    // ---------------------------------------------------------------------
    // CA3
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA3: el prompt manda a mirar los movimientos ANTES de decir «el dato anterior estaba mal», y sigue conteniendo las dos
     * frases que fija U215 (corregir con el dato verificado; no inventar causas que no están en los datos).
     *
     * @test
     */
    public function test_el_prompt_manda_a_mirar_los_movimientos_antes_de_corregir()
    {
        list($conversation) = $this->conversacion_de();

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true, false, false);

        $this->assertTrue(strpos($prompt, 'consultá consultar_movimientos_de_stock') !== false, 'La regla del dato anterior manda a la herramienta nueva: falta «consultá consultar_movimientos_de_stock» en el system.');
        $this->assertTrue(strpos($prompt, 'SOLO si ese otro número se lo diste en un mensaje anterior de esta conversación') !== false, 'Se conserva la frase que fija U215.');
        $this->assertTrue(strpos($prompt, 'que el sistema cambió entre una consulta y otra') !== false, 'Se conserva la prohibición de inventar causas (U215).');
    }
}
