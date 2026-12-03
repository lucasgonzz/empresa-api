<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AgenteContextoHelper;
use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Misión asistente-empleados (3/12/2026) — CA8, CA9, CA10, CA15 y CA16: los PERMISOS del empleado
 * cuando le escribe al asistente por WhatsApp.
 *
 * 🔴 QUÉ PROTEGE ESTE ARCHIVO. Hasta hoy al asistente sólo entraban el dueño y los administradores, así
 * que las herramientas de LECTURA (unas treinta) no chequean permiso: el que pregunta ve todo. Con el
 * empleado hablando por WhatsApp, lo que un empleado no ve en la pantalla (ventas, clientes, costos,
 * ventas de días anteriores…) no lo puede sacar preguntándole al asistente. Las ESCRITURAS ya chequean
 * el permiso de la persona (`PermisosIaHelper::puede`): acá se fija que sigan haciéndolo por este canal.
 *
 * Todo corre por `AsistenteIaService::execute_tool_calls()`, el mismo camino del loop real, sobre una
 * conversación de WhatsApp cuyo `auth_user_id` es el empleado y cuyo `user_id` es el dueño.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR:
 *  - EN ROJO: lo que dice que una lectura SE RECHAZA (hoy nadie la chequea), el costo con el permiso
 *    `article.cost` (hoy el slug está mal escrito: `articles.cost`) y la memoria del negocio.
 *  - EN VERDE (comportamiento preexistente que no puede romperse): las dos pruebas de escritura
 *    (CA8), que el dueño y el administrador no pierdan nada, y lo que dice que una lectura se PERMITE.
 *
 * 🔴 Ningún test sale a la red: la clave de Anthropic queda null y nada llama al modelo.
 *
 * IMPORTANTE: código compatible con PHP 7.4 (el de empresa-api).
 *
 * @group asistente-whatsapp
 * @group asistente-empleados
 */
class Permisos_del_empleado_por_whatsapp_Test extends AsistenteWhatsappTestCase
{
    /** "Hoy" de la suite: fijo, para medir "sólo las de hoy" sin depender del reloj real. */
    const HOY = '2026-12-03';

    /** Ayer de la suite. */
    const AYER = '2026-12-02';

    /** Permiso de ver ventas de días anteriores (PermisosCatalogoHelper). */
    const PREVIUS_VENTAS = 'sale.index.previus_days';

    /** Permiso de ver movimientos entre cajas de días anteriores (PermisosCatalogoHelper). */
    const PREVIUS_CAJAS = 'movimiento_entre_caja.index.previus_days';

    /** @var AsistenteIaService */
    protected $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();

        // La extensión de presupuestos: el helper de carga la exige además del permiso.
        $this->dar_extension('budgets');

        // 🔴 Nunca la clave real: ningún test de este archivo llama al modelo.
        config(['services.anthropic.api_key' => null]);

        /*
         * Un test recorre muchas herramientas en el mismo minuto y por la misma persona: el cupo de
         * herramientas por minuto (`proteccion_asistente`) contestaría `asistente_ocupado`, que es lo
         * que tiene que hacer, pero acá se mide otra cosa. Se aísla igual que 20_Tools_de_lectura_Test.
         */
        config([
            'proteccion_asistente.herramientas.persona_minuto' => 1000,
            'proteccion_asistente.herramientas.persona_hora'   => 1000,
            'proteccion_asistente.herramientas.negocio_minuto' => 1000,
            'proteccion_asistente.herramientas.negocio_hora'   => 1000,
        ]);

        EsquemaDeDatosIaHelper::olvidar();

        Carbon::setTestNow(Carbon::parse(self::HOY . ' 15:00:00'));

        $this->service = new AsistenteIaService();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y helpers
    // ---------------------------------------------------------------------

    /**
     * Deja a la persona con EXACTAMENTE esos permisos (crea el slug si la base no lo tiene).
     *
     * @param  \App\Models\User  $persona
     * @param  array  $slugs
     * @return void
     */
    protected function dar_permisos($persona, array $slugs)
    {
        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);
            }

            $ids[] = $permiso->id;
        }

        $persona->permissions()->sync($ids);
        $persona->load('permissions');
    }

    /**
     * Una conversación de WhatsApp del negocio del dueño, a nombre de la persona, con el pedido del
     * usuario y un assistant pendiente que puede proponer cargas.
     *
     * @param  \App\Models\User|null  $persona  Null = el empleado de la suite.
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->empleado : $persona;

        $conversation = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $persona->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Consulta del empleado']);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Ejecuta UNA herramienta por el camino real del loop (`execute_tool_calls`).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $tool
     * @param  array  $input
     * @param  \App\Models\AiMessage|null  $assistant
     * @return array{resultado: array, content: string, datos: mixed, con_error: bool}
     */
    protected function ejecutar($conversation, $tool, array $input, $assistant = null)
    {
        $resultados = $this->service->execute_tool_calls([
            ['type' => 'tool_use', 'id' => 'toolu_' . uniqid(), 'name' => $tool, 'input' => $input],
        ], $conversation, $assistant);

        $this->assertCount(1, $resultados);

        $resultado = $resultados[0];

        return [
            'resultado' => $resultado,
            'content'   => (string) $resultado['content'],
            'datos'     => json_decode((string) $resultado['content'], true),
            'con_error' => !empty($resultado['is_error']),
        ];
    }

    /**
     * La respuesta es el rechazo por permiso: `is_error`, `sin_permiso: true` y el motivo.
     *
     * @param  array  $respuesta  Lo que devuelve ejecutar().
     * @param  string  $fragmento_del_motivo  Texto que tiene que traer el motivo.
     * @param  string  $contexto  Para el mensaje de falla.
     * @return void
     */
    protected function assert_rechazada(array $respuesta, $fragmento_del_motivo, $contexto)
    {
        $this->assertTrue($respuesta['con_error'], $contexto . ': el resultado viaja con is_error. Vino: ' . $respuesta['content']);

        $this->assertIsArray($respuesta['datos'], $contexto . ': el contenido es JSON.');
        $this->assertTrue(!empty($respuesta['datos']['sin_permiso']), $contexto . ': trae sin_permiso true. Vino: ' . $respuesta['content']);

        $this->assertStringContainsString(
            $fragmento_del_motivo,
            (string) (isset($respuesta['datos']['motivo']) ? $respuesta['datos']['motivo'] : ''),
            $contexto . ': el motivo dice qué no puede.'
        );
    }

    /**
     * La respuesta NO es un rechazo por permiso (puede ser vacía o traer datos).
     *
     * @param  array  $respuesta
     * @param  string  $contexto
     * @return void
     */
    protected function assert_permitida(array $respuesta, $contexto)
    {
        $this->assertStringNotContainsString('sin_permiso', $respuesta['content'], $contexto . ': no se rechaza por permiso. Vino: ' . $respuesta['content']);
    }

    /**
     * Una venta del comercio, terminada y en pesos, en el momento pedido.
     *
     * @param  string  $dia  Y-m-d.
     * @param  float  $total
     * @return \App\Models\Sale
     */
    protected function venta($dia, $total)
    {
        return Sale::create([
            'user_id'    => $this->comercio->id,
            'total'      => $total,
            'terminada'  => 1,
            'moneda_id'  => 1,
            'created_at' => Carbon::parse($dia . ' 11:00:00'),
        ]);
    }

    /**
     * Escena de ventas de CA15: una de hoy (1.000) y una de ayer (500).
     *
     * @return void
     */
    protected function ventas_de_hoy_y_ayer()
    {
        // El artículo que nombran las llamadas de `llamadas_de_ventas()` (quién compró un martillo).
        Article::create(['name' => 'Martillo', 'user_id' => $this->comercio->id]);

        $this->venta(self::HOY, 1000);
        $this->venta(self::AYER, 500);
    }

    /**
     * Las llamadas de ventas que SÓLO se permiten con `sale.index.previus_days` o acotadas a hoy.
     * Cada una es [descripción, herramienta, input, ¿acotada a hoy?]; las acotadas a hoy son las que
     * hay que dejar pasar sin el permiso de días anteriores.
     *
     * @return array<int, array{0: string, 1: string, 2: array, 3: bool}>
     */
    protected function llamadas_de_ventas()
    {
        return [
            ['resumen de ayer y hoy', 'consultar_resumen_de_ventas', ['desde' => self::AYER, 'hasta' => self::HOY], false],
            ['más vendidos sin fechas (30 días)', 'consultar_articulos_mas_vendidos', ['dias' => 30], false],
            ['quién compró un artículo', 'consultar_quien_compro_un_articulo', ['busqueda' => 'Martillo', 'dias' => 7], false],
            ['ventas sin filtro de fecha', 'consultar_datos', ['entidad' => 'sale'], false],
            [
                'ventas desde un día anterior',
                'consultar_datos',
                ['entidad' => 'sale', 'filtros' => [['campo' => 'created_at', 'operador' => 'desde', 'valor' => '2026-12-01']]],
                false,
            ],
            [
                'renglones de venta sin filtro de fecha_venta',
                'resumir_datos',
                ['entidad' => 'renglon_de_venta', 'agrupar_por' => [['campo' => 'article_id']], 'metricas' => [['funcion' => 'conteo']]],
                false,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // CA8 — escrituras: ya chequean el permiso de la persona (comportamiento preexistente)
    // ---------------------------------------------------------------------

    /**
     * Fixture de CA8: un cliente y un artículo del comercio para armar un presupuesto válido.
     *
     * @return array{0: \App\Models\Client, 1: \App\Models\Article}
     */
    protected function cliente_y_articulo_para_presupuestar()
    {
        $cliente = Client::create(['name' => 'Cliente presupuesto WA', 'user_id' => $this->comercio->id]);

        $articulo = Article::create([
            'name'        => 'Martillo presupuesto WA',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 2000,
            'cost'        => 1000,
            'stock'       => 10,
            'iva_id'      => 2,
        ]);

        return [$cliente, $articulo];
    }

    /**
     * CA8 — un empleado SIN `budget.store` le pide un presupuesto por WhatsApp: el asistente le
     * contesta que no cuenta con el permiso y NO se crea ninguna tarjeta ni ningún presupuesto.
     *
     * COMPORTAMIENTO PREEXISTENTE (PropuestaPresupuestoIaHelper::proponer chequea el permiso de la
     * persona): en verde antes de implementar, y tiene que seguir así.
     *
     * @test
     */
    public function test_sin_budget_store_no_propone_presupuesto()
    {
        list($cliente, $articulo) = $this->cliente_y_articulo_para_presupuestar();

        // Con TODO lo demás (ver presupuestos, ventas, clientes…) menos el permiso de crearlos.
        $this->dar_permisos($this->empleado, ['budget.index', 'sale.index', 'client.index']);

        list($conversation, $assistant) = $this->conversacion_de();

        $tarjetas_antes = AiMessageAction::count();
        $presupuestos_antes = Budget::count();

        $respuesta = $this->ejecutar($conversation, 'proponer_presupuesto', [
            'items'   => [['articulo' => 'Martillo presupuesto WA', 'cantidad' => 2]],
            'cliente' => 'Cliente presupuesto WA',
        ], $assistant);

        $this->assertIsArray($respuesta['datos']);
        $this->assertFalse(!empty($respuesta['datos']['ok']), 'Sin el permiso no se propone nada: ' . $respuesta['content']);
        $this->assertSame(PermisosIaHelper::mensaje_sin_permiso('presupuestos'), $respuesta['datos']['error']);

        $this->assertSame($tarjetas_antes, AiMessageAction::count(), 'No se crea ninguna tarjeta de confirmación.');
        $this->assertSame($presupuestos_antes, Budget::count(), 'No se crea ningún presupuesto.');
    }

    /**
     * CA8 — con `budget.store` asignado, la MISMA llamada deja la propuesta lista para confirmar.
     *
     * COMPORTAMIENTO PREEXISTENTE: en verde antes de implementar.
     *
     * @test
     */
    public function test_con_budget_store_propone()
    {
        list($cliente, $articulo) = $this->cliente_y_articulo_para_presupuestar();

        $this->dar_permisos($this->empleado, ['budget.store', 'budget.index', 'client.index']);

        list($conversation, $assistant) = $this->conversacion_de();

        $tarjetas_antes = AiMessageAction::count();

        $respuesta = $this->ejecutar($conversation, 'proponer_presupuesto', [
            'items'   => [['articulo' => 'Martillo presupuesto WA', 'cantidad' => 2]],
            'cliente' => 'Cliente presupuesto WA',
        ], $assistant);

        $this->assertIsArray($respuesta['datos']);
        $this->assertTrue(!empty($respuesta['datos']['ok']), 'Con el permiso propone: ' . $respuesta['content']);
        $this->assertNotEmpty($respuesta['datos']['tarjeta_id']);

        $this->assertSame($tarjetas_antes + 1, AiMessageAction::count(), 'Queda UNA tarjeta para confirmar.');
    }

    // ---------------------------------------------------------------------
    // CA9 — lecturas
    // ---------------------------------------------------------------------

    /**
     * CA9 — sin `sale.index`, `consultar_resumen_de_ventas` se rechaza; con el permiso devuelve el
     * resumen. Y la misma regla (un slug por herramienta) para las demás lecturas de la tabla del
     * plan que existen en el registro: sin el slug se rechazan, con el slug no.
     *
     * @test
     */
    public function test_lectura_de_ventas_sin_permiso_se_rechaza()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $hoy = ['desde' => self::HOY, 'hasta' => self::HOY];

        // Sin ningún permiso: se rechaza con el motivo de "ver".
        $this->dar_permisos($this->empleado, []);

        $rechazada = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', $hoy);

        $this->assert_rechazada($rechazada, 'No tenés permiso para ver', 'resumen de ventas sin sale.index');

        // Con `sale.index` y pidiendo sólo hoy: devuelve el resumen.
        $this->dar_permisos($this->empleado, ['sale.index']);

        $permitida = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', $hoy);

        $this->assertFalse($permitida['con_error'], 'Con sale.index el resumen de hoy no es un error: ' . $permitida['content']);
        $this->assertEquals(1000.0, (float) $permitida['datos']['total']);

        // El resto de la tabla del plan: [herramienta, input, slug que alcanza].
        $cliente = Client::create(['name' => 'Cliente permisos WA', 'user_id' => $this->comercio->id]);
        $articulo = Article::create(['name' => 'Articulo permisos WA', 'user_id' => $this->comercio->id]);

        $tabla = [
            ['consultar_stock_de_articulos', ['busqueda' => 'Articulo permisos WA'], 'article.index'],
            ['consultar_stock_por_deposito', ['busqueda' => 'Articulo permisos WA'], 'article.index'],
            ['consultar_ofertas_activas', ['busqueda' => 'Articulo permisos WA'], 'article.index'],
            ['mostrar_imagenes_de_articulos', ['articulo_ids' => [$articulo->id]], 'article.index'],
            ['buscar_producto_por_codigo_de_barras', ['codigo' => '7798111212033'], 'article.index'],
            ['consultar_articulos_sin_rotacion', ['limite' => 10], 'article.index'],
            ['consultar_precios_de_proveedores', ['busqueda' => 'Articulo permisos WA'], 'provider.index'],
            ['consultar_clientes', ['busqueda' => 'Cliente permisos WA'], 'client.index'],
            ['consultar_actividad_de_un_cliente', ['client_id' => $cliente->id, 'dias' => 30], 'client.index'],
            ['consultar_interesados_en_un_articulo', ['busqueda' => 'Articulo permisos WA', 'dias' => 30], 'client.index'],
            ['consultar_ventas_impagas_de_un_cliente', ['client_id' => $cliente->id, 'orden' => 'mas_viejas'], 'client.index'],
            ['consultar_movimientos_de_cuenta_corriente', ['client_id' => $cliente->id, 'tipo' => 'debe', 'orden' => 'mas_viejos', 'pagina' => 1], 'client.index'],
            ['consultar_articulos_mas_vendidos', ['desde' => self::HOY, 'hasta' => self::HOY], 'sale.index'],
            ['consultar_compras_de_un_articulo', ['busqueda' => 'Articulo permisos WA'], 'provider_order.index'],
            ['consultar_compras_a_un_proveedor', ['busqueda' => 'Proveedor permisos WA', 'dias' => 365], 'provider_order.index'],
            ['consultar_rendimiento_de_compras', ['limite' => 5], 'provider_order.index'],
            ['consultar_reporte_contable', ['reporte' => 'estado_resultados', 'desde' => self::AYER, 'hasta' => self::HOY], 'contabilidad.index'],
            ['exportar_articulos_excel', ['filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Proveedor inexistente permisos WA']]], 'article.excel.export'],
        ];

        foreach ($tabla as $fila) {
            list($tool, $input, $slug) = $fila;

            // Sin el slug (pero con otro permiso cualquiera): se rechaza.
            $this->dar_permisos($this->empleado, ['pending.index']);

            $sin = $this->ejecutar($conversation, $tool, $input);

            $this->assert_rechazada($sin, 'No tenés permiso para ver', $tool . ' sin ' . $slug);

            // Con el slug (y los de días anteriores, que no son lo que se mide acá): no se rechaza por permiso.
            $this->dar_permisos($this->empleado, [$slug, self::PREVIUS_VENTAS, self::PREVIUS_CAJAS]);

            $con = $this->ejecutar($conversation, $tool, $input);

            $this->assert_permitida($con, $tool . ' con ' . $slug);
        }
    }

    /**
     * CA9 — `consultar_datos` y `resumir_datos` resuelven el permiso por el MÓDULO de la entidad: sin
     * el slug del módulo se rechazan, con el slug no, y las entidades de configuración son sólo del
     * dueño o de un administrador.
     *
     * @test
     */
    public function test_consultar_datos_por_modulo()
    {
        list($conversation) = $this->conversacion_de();

        // [entidad, slug del módulo]. `sale` y `movimiento_entre_caja` tienen además la regla de días
        // anteriores: se miden en los tests de CA15 y CA16.
        $entidades = [
            ['article', 'article.index'],
            ['client', 'client.index'],
            ['provider', 'provider.index'],
            ['provider_order', 'provider_order.index'],
            ['budget', 'budget.index'],
            ['road_map', 'road_map.index'],
            ['cheque', 'reportes.cheques'],
            ['caja', 'caja.index'],
            ['movimiento_de_caja', 'caja.index'],
            ['expense', 'expense.index'],
            ['pending', 'pending.index'],
            ['buyer', 'buyer.index'],
            ['order', 'order.index'],
            ['afip_information', 'comprobantes.index'],
            ['order_production', 'produccion.index'],
        ];

        foreach ($entidades as $fila) {
            list($entidad, $slug) = $fila;

            // Con un permiso de OTRO módulo: se rechaza.
            $this->dar_permisos($this->empleado, ['slug.de.otro.modulo']);

            $sin = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => $entidad]);

            $this->assert_rechazada($sin, 'No tenés permiso para ver', 'consultar_datos de ' . $entidad . ' sin ' . $slug);

            // El resumen de la misma entidad (conteo) también.
            $sin_resumen = $this->ejecutar($conversation, 'resumir_datos', ['entidad' => $entidad, 'metricas' => [['funcion' => 'conteo']]]);

            $this->assert_rechazada($sin_resumen, 'No tenés permiso para ver', 'resumir_datos de ' . $entidad . ' sin ' . $slug);

            // Con el slug del módulo: no se rechaza por permiso.
            $this->dar_permisos($this->empleado, [$slug]);

            $con = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => $entidad]);

            $this->assert_permitida($con, 'consultar_datos de ' . $entidad . ' con ' . $slug);
        }

        // Configuración (usuarios, diseños…): sólo el dueño o un administrador, con TODOS los slugs que quiera.
        $todos = array_map(function ($fila) {
            return $fila[1];
        }, $entidades);

        $this->dar_permisos($this->empleado, $todos);

        $configuracion = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'empleado']);

        $this->assert_rechazada($configuracion, 'No tenés permiso para ver', 'consultar_datos de empleado (configuración) sin ser administrador');

        // Un administrador (admin_access) la ve.
        $administrador = User::create([
            'name'         => 'Administrador whatsapp',
            'email'        => 'wsp-admin-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => 1,
        ]);

        list($conversation_admin) = $this->conversacion_de($administrador);

        $del_admin = $this->ejecutar($conversation_admin, 'consultar_datos', ['entidad' => 'empleado']);

        $this->assert_permitida($del_admin, 'consultar_datos de empleado como administrador');
    }

    /**
     * CA9 — los COSTOS: con `article.index` pero sin `article.cost`, `consultar_datos` y
     * `resumir_datos` rechazan cualquier pedido que nombre una columna de costo (en campos, filtros,
     * orden, agrupación o métricas) y el resumen de ventas rechaza ganancia y margen.
     *
     * @test
     */
    public function test_costos_sin_article_cost()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['article.index', 'sale.index']);

        $pedidos_con_costo = [
            'campos'    => ['consultar_datos', ['entidad' => 'article', 'campos' => ['name', 'cost']]],
            'filtros'   => ['consultar_datos', ['entidad' => 'article', 'filtros' => [['campo' => 'cost', 'operador' => 'mayor', 'valor' => '10']]]],
            'orden'     => ['consultar_datos', ['entidad' => 'article', 'orden' => ['campo' => 'cost', 'direccion' => 'DESC']]],
            'metricas'  => ['resumir_datos', ['entidad' => 'article', 'metricas' => [['funcion' => 'suma', 'campo' => 'cost']]]],
            'agrupar'   => ['resumir_datos', ['entidad' => 'article', 'agrupar_por' => [['campo' => 'percentage_gain']], 'metricas' => [['funcion' => 'conteo']]]],
        ];

        foreach ($pedidos_con_costo as $donde => $pedido) {
            $respuesta = $this->ejecutar($conversation, $pedido[0], $pedido[1]);

            $this->assert_rechazada($respuesta, 'costos', 'costo en ' . $donde . ' sin article.cost');
        }

        // Ganancia y margen del resumen de ventas.
        $ganancia = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', [
            'desde' => self::HOY, 'hasta' => self::HOY, 'agrupar_por' => 'articulo', 'orden' => 'ganancia',
        ]);

        $this->assert_rechazada($ganancia, 'costos', 'ganancia del resumen de ventas sin article.cost');

        // Lo que NO es costo sigue permitido: nombre y stock.
        $sin_costo = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'article', 'campos' => ['name', 'stock']]);

        $this->assert_permitida($sin_costo, 'consultar_datos de article sin columnas de costo');

        // Con `article.cost` el mismo pedido de costo ya no se rechaza.
        $this->dar_permisos($this->empleado, ['article.index', 'article.cost']);

        $con_permiso = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'article', 'campos' => ['name', 'cost']]);

        $this->assert_permitida($con_permiso, 'consultar_datos con cost y article.cost');
    }

    /**
     * CA9 — el costo en el stock: con `article.index` y SIN `article.cost` los artículos vienen sin
     * costo; CON `article.cost` vienen con él. Hoy el costo nunca aparece porque el handler pide el
     * slug `articles.cost` (con "s"), que no existe: es el bug medido del plan.
     *
     * @test
     */
    public function test_stock_con_article_cost_muestra_costo()
    {
        Article::create([
            'name'        => 'Tornillo costo WA',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 300,
            'cost'        => 120,
            'stock'       => 40,
        ]);

        list($conversation) = $this->conversacion_de();

        $input = ['busqueda' => 'Tornillo costo WA'];

        // Sin article.cost: ve el stock, no el costo.
        $this->dar_permisos($this->empleado, ['article.index']);

        $sin_costo = $this->ejecutar($conversation, 'consultar_stock_de_articulos', $input);

        $this->assertFalse($sin_costo['con_error'], $sin_costo['content']);
        $this->assertStringContainsString('Tornillo costo WA', $sin_costo['content'], 'Ve el artículo.');
        $this->assertStringNotContainsString('"costo"', $sin_costo['content'], 'Sin article.cost no ve el costo.');

        // Con article.cost: el costo viaja.
        $this->dar_permisos($this->empleado, ['article.index', 'article.cost']);

        $con_costo = $this->ejecutar($conversation, 'consultar_stock_de_articulos', $input);

        $this->assertFalse($con_costo['con_error'], $con_costo['content']);
        $this->assertStringContainsString('"costo"', $con_costo['content'], 'Con article.cost ve el costo (hoy no: slug articles.cost mal escrito).');
    }

    /**
     * CA9 — sin regresión: el dueño y un administrador (`admin_access`) ven todo lo de antes, sin
     * ningún permiso asignado: ventas de días anteriores, clientes, costos y configuración.
     *
     * COMPORTAMIENTO PREEXISTENTE: en verde antes de implementar.
     *
     * @test
     */
    public function test_dueno_y_admin_sin_cambios()
    {
        $this->ventas_de_hoy_y_ayer();

        $administrador = User::create([
            'name'         => 'Administrador sin cambios',
            'email'        => 'wsp-admin-sc-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => 1,
        ]);

        $personas = ['el dueño' => $this->comercio, 'el administrador' => $administrador];

        foreach ($personas as $quien => $persona) {
            list($conversation) = $this->conversacion_de($persona);

            foreach ($this->llamadas_de_ventas() as $llamada) {
                $respuesta = $this->ejecutar($conversation, $llamada[1], $llamada[2]);

                $this->assert_permitida($respuesta, $quien . ': ' . $llamada[0]);
            }

            $costos = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'article', 'campos' => ['name', 'cost']]);
            $this->assert_permitida($costos, $quien . ': costos');

            $clientes = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'client']);
            $this->assert_permitida($clientes, $quien . ': clientes');

            $configuracion = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'empleado']);
            $this->assert_permitida($configuracion, $quien . ': configuración');
        }
    }

    // ---------------------------------------------------------------------
    // CA10 — memoria del negocio
    // ---------------------------------------------------------------------

    /**
     * CA10 — la memoria del negocio para un empleado que no es administrador: puede LEER la del
     * negocio, no puede leer la carpeta privada del dueño (`dueno/…`) ni guardar nada. El dueño hace
     * las tres cosas.
     *
     * @test
     */
    public function test_memoria_del_negocio_para_el_empleado()
    {
        // La memoria que dejó el dueño: una privada y una del negocio.
        AgenteContextoHelper::guardar($this->comercio, 'dueno/perfil.md', 'agregar', '- Secreto privado del dueno WA.', null, 'fixture', AgenteContextoHelper::ORIGEN_DUENO);
        AgenteContextoHelper::guardar($this->comercio, 'negocio/clientes.md', 'agregar', '- Dato publico del negocio WA.', null, 'fixture', AgenteContextoHelper::ORIGEN_DUENO);

        $original = AgenteContextoHelper::leer($this->comercio, 'negocio/clientes.md');

        list($conversation_empleado) = $this->conversacion_de($this->empleado);

        // Guardar: rechazado, con el motivo, y el archivo no cambia.
        $guardar = $this->ejecutar($conversation_empleado, 'guardar_en_contexto', [
            'ruta'      => 'negocio/clientes.md',
            'operacion' => 'agregar',
            'contenido' => '- Algo que el empleado quiere anotar WA.',
            'motivo'    => 'Prueba del empleado',
        ]);

        $this->assertStringContainsString('Sólo el dueño o un administrador pueden guardar cosas en la memoria del negocio.', $guardar['content']);

        $despues = AgenteContextoHelper::leer($this->comercio, 'negocio/clientes.md');

        $this->assertSame($original['contenido'], $despues['contenido'], 'El archivo no cambia.');
        $this->assertSame($original['version'], $despues['version']);

        // Leer la carpeta privada del dueño: rechazado, sin filtrar el contenido.
        $privado = $this->ejecutar($conversation_empleado, 'leer_contexto', ['ruta' => 'dueno/perfil.md']);

        $this->assertStringNotContainsString('Secreto privado del dueno WA', $privado['content'], 'No ve lo privado del dueño.');

        // Leer lo del negocio: sí.
        $del_negocio = $this->ejecutar($conversation_empleado, 'leer_contexto', ['ruta' => 'negocio/clientes.md']);

        $this->assertStringContainsString('Dato publico del negocio WA', $del_negocio['content'], 'Sí lee la memoria del negocio.');

        // El dueño: las tres funcionan.
        list($conversation_dueno) = $this->conversacion_de($this->comercio);

        $dueno_privado = $this->ejecutar($conversation_dueno, 'leer_contexto', ['ruta' => 'dueno/perfil.md']);
        $this->assertStringContainsString('Secreto privado del dueno WA', $dueno_privado['content']);

        $dueno_negocio = $this->ejecutar($conversation_dueno, 'leer_contexto', ['ruta' => 'negocio/clientes.md']);
        $this->assertStringContainsString('Dato publico del negocio WA', $dueno_negocio['content']);

        $dueno_guarda = $this->ejecutar($conversation_dueno, 'guardar_en_contexto', [
            'ruta'      => 'negocio/clientes.md',
            'operacion' => 'agregar',
            'contenido' => '- Lo que anota el dueño WA.',
            'motivo'    => 'Prueba del dueño',
        ]);

        $this->assertStringNotContainsString('Sólo el dueño o un administrador', $dueno_guarda['content']);
        $this->assertStringContainsString('Lo que anota el dueño WA', AgenteContextoHelper::leer($this->comercio, 'negocio/clientes.md')['contenido']);
    }

    // ---------------------------------------------------------------------
    // CA15 — ventas de días anteriores (P2)
    // ---------------------------------------------------------------------

    /**
     * CA15 — un empleado con `sale.index` y SIN `sale.index.previus_days`: lo que mira ayer o más
     * atrás (o no dice fechas) se rechaza con "ventas de días anteriores".
     *
     * @test
     */
    public function test_ventas_de_dias_anteriores_sin_permiso()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['sale.index']);

        foreach ($this->llamadas_de_ventas() as $llamada) {
            $respuesta = $this->ejecutar($conversation, $llamada[1], $llamada[2]);

            $this->assert_rechazada($respuesta, 'ventas de días anteriores', $llamada[0]);
        }

        // Y sin `sale.index` el motivo es el de VER (el permiso base va primero).
        $this->dar_permisos($this->empleado, []);

        $sin_base = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', ['desde' => self::AYER, 'hasta' => self::HOY]);

        $this->assert_rechazada($sin_base, 'No tenés permiso para ver', 'sin sale.index el motivo es el de ver');
        $this->assertStringNotContainsString('días anteriores', $sin_base['content']);
    }

    /**
     * CA15 — lo acotado a HOY sí se ve: el resumen con `desde = hasta = hoy` devuelve el total de hoy
     * (1.000, sin las 500 de ayer) y los más vendidos con `desde = hasta = hoy` no se rechazan.
     *
     * @test
     */
    public function test_ventas_de_hoy_con_rango_acotado()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['sale.index']);

        $resumen = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', ['desde' => self::HOY, 'hasta' => self::HOY]);

        $this->assertFalse($resumen['con_error'], $resumen['content']);
        $this->assertEquals(1000.0, (float) $resumen['datos']['total'], 'Sólo la venta de hoy.');
        $this->assertSame(1, (int) $resumen['datos']['cantidad_de_ventas']);

        $mas_vendidos = $this->ejecutar($conversation, 'consultar_articulos_mas_vendidos', ['desde' => self::HOY, 'hasta' => self::HOY]);

        $this->assertFalse($mas_vendidos['con_error'], $mas_vendidos['content']);
        $this->assert_permitida($mas_vendidos, 'más vendidos de hoy');

        // Un solo extremo en hoy no alcanza: el otro lo deja ver ayer.
        $mitad = $this->ejecutar($conversation, 'consultar_articulos_mas_vendidos', ['desde' => self::AYER, 'hasta' => self::HOY]);

        $this->assert_rechazada($mitad, 'ventas de días anteriores', 'más vendidos desde ayer');
    }

    /**
     * CA15 — `consultar_quien_compro_un_articulo` sólo acepta `dias` de historia: no hay forma de
     * pedir "sólo hoy", así que sin el permiso de días anteriores se rechaza SIEMPRE (incluso `dias` 0
     * o 1).
     *
     * @test
     */
    public function test_quien_compro_se_rechaza_sin_permiso()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['sale.index']);

        foreach ([0, 1, 7, 30] as $dias) {
            $respuesta = $this->ejecutar($conversation, 'consultar_quien_compro_un_articulo', ['busqueda' => 'Martillo', 'dias' => $dias]);

            $this->assert_rechazada($respuesta, 'ventas de días anteriores', 'quién compró con dias ' . $dias);
        }
    }

    /**
     * CA15 — `consultar_datos` y `resumir_datos` sobre las tablas de ventas sin permiso de días
     * anteriores sólo aceptan un filtro de fecha que deje el día de hoy: `igual hoy` o `desde hoy`.
     * Sin filtro, o con un `desde` anterior, se rechazan.
     *
     * @test
     */
    public function test_consultar_datos_ventas_por_filtro_de_fecha()
    {
        $this->ventas_de_hoy_y_ayer();

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['sale.index']);

        // `igual hoy`: devuelve sólo la de hoy.
        $igual_hoy = $this->ejecutar($conversation, 'consultar_datos', [
            'entidad' => 'sale',
            'filtros' => [['campo' => 'created_at', 'operador' => 'igual', 'valor' => self::HOY]],
        ]);

        $this->assertFalse($igual_hoy['con_error'], $igual_hoy['content']);
        $this->assertSame(1, (int) $igual_hoy['datos']['registros_encontrados'], 'Sólo la venta de hoy.');
        $this->assertEquals(1000.0, (float) $igual_hoy['datos']['registros'][0]['total']);

        // Sin filtros: se rechaza.
        $sin_filtro = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'sale']);

        $this->assert_rechazada($sin_filtro, 'ventas de días anteriores', 'sin filtro de fecha');

        // `desde` un día anterior: se rechaza.
        $desde_anterior = $this->ejecutar($conversation, 'consultar_datos', [
            'entidad' => 'sale',
            'filtros' => [['campo' => 'created_at', 'operador' => 'desde', 'valor' => '2026-12-01']],
        ]);

        $this->assert_rechazada($desde_anterior, 'ventas de días anteriores', 'desde 2026-12-01');

        // `desde` hoy: se permite.
        $desde_hoy = $this->ejecutar($conversation, 'consultar_datos', [
            'entidad' => 'sale',
            'filtros' => [['campo' => 'created_at', 'operador' => 'desde', 'valor' => self::HOY]],
        ]);

        $this->assertFalse($desde_hoy['con_error'], $desde_hoy['content']);
        $this->assert_permitida($desde_hoy, 'desde hoy');

        // El renglón de venta usa `fecha_venta` (la fecha de la venta), no `created_at`.
        $renglon_sin_filtro = $this->ejecutar($conversation, 'resumir_datos', [
            'entidad'     => 'renglon_de_venta',
            'agrupar_por' => [['campo' => 'article_id']],
            'metricas'    => [['funcion' => 'conteo']],
        ]);

        $this->assert_rechazada($renglon_sin_filtro, 'ventas de días anteriores', 'renglón de venta sin filtro de fecha_venta');

        $renglon_de_hoy = $this->ejecutar($conversation, 'resumir_datos', [
            'entidad'     => 'renglon_de_venta',
            'filtros'     => [['campo' => 'fecha_venta', 'operador' => 'igual', 'valor' => self::HOY]],
            'agrupar_por' => [['campo' => 'article_id']],
            'metricas'    => [['funcion' => 'conteo']],
        ]);

        $this->assert_permitida($renglon_de_hoy, 'renglón de venta de hoy');
    }

    /**
     * CA15 — los presupuestos quedan EXCLUIDOS de la regla de días anteriores: con `budget.index`,
     * `consultar_datos` sobre `budget` sin filtro de fecha devuelve datos.
     *
     * @test
     */
    public function test_presupuestos_excluidos()
    {
        $cliente = Client::create(['name' => 'Cliente de presupuestos WA', 'user_id' => $this->comercio->id]);

        Budget::create([
            'user_id'    => $this->comercio->id,
            'client_id'  => $cliente->id,
            'total'      => 700,
            'created_at' => Carbon::parse(self::AYER . ' 10:00:00'),
        ]);

        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['budget.index']);

        $respuesta = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'budget']);

        $this->assertFalse($respuesta['con_error'], 'Los presupuestos de ayer se ven con budget.index: ' . $respuesta['content']);
        $this->assert_permitida($respuesta, 'presupuestos sin filtro de fecha');
        $this->assertGreaterThanOrEqual(1, (int) $respuesta['datos']['registros_encontrados']);
    }

    /**
     * CA15 — con `sale.index.previus_days` todas las llamadas que antes se rechazaban devuelven datos;
     * el dueño y un administrador (sin el slug) también: no hay regresión.
     *
     * @test
     */
    public function test_con_previus_days_y_dueno_sin_cambios()
    {
        $this->ventas_de_hoy_y_ayer();

        $administrador = User::create([
            'name'         => 'Administrador previus',
            'email'        => 'wsp-admin-pd-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => 1,
        ]);

        // El empleado con el permiso de días anteriores.
        $this->dar_permisos($this->empleado, ['sale.index', self::PREVIUS_VENTAS]);

        $personas = [
            'el empleado con previus_days' => $this->empleado,
            'el dueño'                     => $this->comercio,
            'el administrador'             => $administrador,
        ];

        foreach ($personas as $quien => $persona) {
            list($conversation) = $this->conversacion_de($persona);

            foreach ($this->llamadas_de_ventas() as $llamada) {
                $respuesta = $this->ejecutar($conversation, $llamada[1], $llamada[2]);

                $this->assert_permitida($respuesta, $quien . ': ' . $llamada[0]);
            }

            $resumen = $this->ejecutar($conversation, 'consultar_resumen_de_ventas', ['desde' => self::AYER, 'hasta' => self::HOY]);

            $this->assertFalse($resumen['con_error'], $quien . ': ' . $resumen['content']);
            $this->assertEquals(1500.0, (float) $resumen['datos']['total'], $quien . ': ve hoy y ayer.');
        }
    }

    // ---------------------------------------------------------------------
    // CA16 — movimientos entre cajas de días anteriores (P2)
    // ---------------------------------------------------------------------

    /**
     * CA16 — un empleado con `caja.index` y SIN `movimiento_entre_caja.index.previus_days`:
     * `consultar_datos` sobre los movimientos entre cajas sin filtro de fecha se rechaza; con
     * `created_at igual hoy` devuelve datos; con el permiso asignado, devuelve datos sin filtro.
     *
     * @test
     */
    public function test_movimientos_entre_cajas_de_dias_anteriores()
    {
        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['caja.index']);

        $sin_filtro = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'movimiento_entre_caja']);

        $this->assert_rechazada($sin_filtro, 'movimientos entre cajas de días anteriores', 'sin filtro de fecha');

        $de_hoy = $this->ejecutar($conversation, 'consultar_datos', [
            'entidad' => 'movimiento_entre_caja',
            'filtros' => [['campo' => 'created_at', 'operador' => 'igual', 'valor' => self::HOY]],
        ]);

        $this->assertFalse($de_hoy['con_error'], $de_hoy['content']);
        $this->assert_permitida($de_hoy, 'movimientos entre cajas de hoy');

        // Con el permiso de días anteriores: sin filtro.
        $this->dar_permisos($this->empleado, ['caja.index', self::PREVIUS_CAJAS]);

        $con_permiso = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'movimiento_entre_caja']);

        $this->assertFalse($con_permiso['con_error'], $con_permiso['content']);
        $this->assert_permitida($con_permiso, 'movimientos entre cajas con previus_days');
    }

    /**
     * CA16 — los movimientos de caja (`movimiento_de_caja`) NO tienen permiso de días anteriores:
     * con `caja.index` se consultan sin filtro de fecha.
     *
     * @test
     */
    public function test_movimientos_de_caja_sin_permiso_de_dias()
    {
        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['caja.index']);

        $respuesta = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'movimiento_de_caja']);

        $this->assertFalse($respuesta['con_error'], 'Con caja.index se ven los movimientos de caja sin fecha: ' . $respuesta['content']);
        $this->assert_permitida($respuesta, 'movimientos de caja sin filtro de fecha');
    }
}
