<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AgenteContextoHelper;
use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PermisosDeLecturaIaHelper;
use App\Models\AiConversation;
use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;

/**
 * Misión asistente-empleados, RONDA 2 (3/12/2026) — lo que rechazó la revisión del gate de lectura:
 *
 *  1. Cuatro herramientas de lectura que llegan a `execute_tool_calls` sin control: `consultar_proveedores`,
 *     `consultar_cuentas_corrientes`, `consultar_tareas` y `contar_articulos_por_filtro`.
 *  2. Costos y márgenes para un empleado SIN `article.cost`: la detección de columnas de costo en
 *     `consultar_datos` / `resumir_datos` tiene que ser por patrón de nombre (no una lista corta), el resumen
 *     de ventas no puede devolver costo ni ganancia y los artículos sin rotación no pueden traer el valor a costo.
 *  3. `dueno/como_responder.md` (la memoria privada del dueño) no entra al prompt del turno de un empleado.
 *
 * Ningún test sale a la red. Código compatible con PHP 7.4.
 *
 * @group asistente-whatsapp
 * @group asistente-empleados
 */
class Permisos_del_empleado_ronda_2_Test extends AsistenteWhatsappTestCase
{
    /** "Hoy" de la suite, fijo. */
    const HOY = '2026-12-03';

    /** @var AsistenteIaService */
    protected $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();
        $this->dar_extension('budgets');

        config(['services.anthropic.api_key' => null]);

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

    /**
     * Deja a la persona con EXACTAMENTE esos permisos.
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
     * Conversación de WhatsApp del negocio a nombre de la persona, con un assistant pendiente con acciones.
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

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Consulta']);

        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Ejecuta UNA herramienta por el camino real del loop.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $tool
     * @param  array  $input
     * @param  \App\Models\AiMessage|null  $assistant
     * @return array{content: string, datos: mixed, con_error: bool}
     */
    protected function ejecutar($conversation, $tool, array $input, $assistant = null)
    {
        $resultados = $this->service->execute_tool_calls([
            ['type' => 'tool_use', 'id' => 'toolu_' . uniqid(), 'name' => $tool, 'input' => $input],
        ], $conversation, $assistant);

        return [
            'content'   => (string) $resultados[0]['content'],
            'datos'     => json_decode((string) $resultados[0]['content'], true),
            'con_error' => !empty($resultados[0]['is_error']),
        ];
    }

    /**
     * La respuesta es el rechazo por permiso, con el fragmento pedido en el motivo.
     *
     * @param  array  $respuesta
     * @param  string  $fragmento
     * @param  string  $contexto
     * @return void
     */
    protected function assert_rechazada(array $respuesta, $fragmento, $contexto)
    {
        $this->assertTrue($respuesta['con_error'], $contexto . ': viaja con is_error. Vino: ' . $respuesta['content']);
        $this->assertIsArray($respuesta['datos'], $contexto);
        $this->assertTrue(!empty($respuesta['datos']['sin_permiso']), $contexto . ': trae sin_permiso. Vino: ' . $respuesta['content']);
        $this->assertStringContainsString($fragmento, (string) $respuesta['datos']['motivo'], $contexto);
    }

    /**
     * La respuesta NO es un rechazo por permiso.
     *
     * @param  array  $respuesta
     * @param  string  $contexto
     * @return void
     */
    protected function assert_permitida(array $respuesta, $contexto)
    {
        $this->assertStringNotContainsString('sin_permiso', $respuesta['content'], $contexto . '. Vino: ' . $respuesta['content']);
    }

    /**
     * Todas las claves (a cualquier profundidad) de una estructura.
     *
     * @param  mixed  $datos
     * @return array<int, string>
     */
    protected function claves_de($datos)
    {
        $claves = [];

        if (!is_array($datos)) {
            return $claves;
        }

        foreach ($datos as $clave => $valor) {
            if (is_string($clave)) {
                $claves[] = $clave;
            }

            $claves = array_merge($claves, $this->claves_de($valor));
        }

        return $claves;
    }

    // ---------------------------------------------------------------------
    // Punto 1 — herramientas de lectura sin control
    // ---------------------------------------------------------------------

    /**
     * Las cuatro herramientas: sin el permiso del módulo se rechazan; con el permiso no.
     *
     * @test
     */
    public function test_herramientas_de_carga_que_leen_piden_su_permiso()
    {
        $cliente = \App\Models\Client::create(['name' => 'Cliente ronda 2', 'user_id' => $this->comercio->id]);
        $proveedor = \App\Models\Provider::create(['name' => 'Proveedor ronda 2', 'user_id' => $this->comercio->id]);

        list($conversation, $assistant) = $this->conversacion_de();

        // [herramienta, input, slug que alcanza]
        $tabla = [
            ['consultar_proveedores', ['busqueda' => 'Proveedor ronda 2'], 'provider.index'],
            ['consultar_proveedores', ['busqueda' => 'Proveedor ronda 2'], 'provider_order.index'],
            ['consultar_cuentas_corrientes', ['tipo' => 'cliente', 'id' => $cliente->id], 'client.index'],
            ['consultar_cuentas_corrientes', ['tipo' => 'proveedor', 'id' => $proveedor->id], 'provider.index'],
            ['consultar_tareas', ['busqueda' => ''], 'pending.index'],
            ['contar_articulos_por_filtro', ['filtros' => []], 'article.index'],
        ];

        foreach ($tabla as $fila) {
            list($tool, $input, $slug) = $fila;

            $this->dar_permisos($this->empleado, ['slug.de.otro.modulo']);

            $this->assert_rechazada(
                $this->ejecutar($conversation, $tool, $input, $assistant),
                'No tenés permiso para ver',
                $tool . ' sin ' . $slug
            );

            $this->dar_permisos($this->empleado, [$slug]);

            $this->assert_permitida($this->ejecutar($conversation, $tool, $input, $assistant), $tool . ' con ' . $slug);
        }

        // El tipo manda: con el permiso de clientes no se leen las cuentas de un proveedor, y al revés.
        $this->dar_permisos($this->empleado, ['client.index']);

        $this->assert_rechazada(
            $this->ejecutar($conversation, 'consultar_cuentas_corrientes', ['tipo' => 'proveedor', 'id' => $proveedor->id], $assistant),
            'No tenés permiso para ver',
            'cuenta de proveedor con client.index'
        );

        $this->dar_permisos($this->empleado, ['provider.index']);

        $this->assert_rechazada(
            $this->ejecutar($conversation, 'consultar_cuentas_corrientes', ['tipo' => 'cliente', 'id' => $cliente->id], $assistant),
            'No tenés permiso para ver',
            'cuenta de cliente con provider.index'
        );
    }

    /**
     * El dueño no pierde nada en esas cuatro herramientas.
     *
     * @test
     */
    public function test_el_dueno_sigue_leyendo_las_cuatro()
    {
        list($conversation, $assistant) = $this->conversacion_de($this->comercio);

        foreach ([
            ['consultar_proveedores', ['busqueda' => '']],
            ['consultar_tareas', ['busqueda' => '']],
            ['contar_articulos_por_filtro', ['filtros' => []]],
        ] as $fila) {
            $this->assert_permitida($this->ejecutar($conversation, $fila[0], $fila[1], $assistant), 'dueño: ' . $fila[0]);
        }
    }

    // ---------------------------------------------------------------------
    // Punto 2a — columnas de costo por patrón
    // ---------------------------------------------------------------------

    /**
     * Cualquier columna de costo, ganancia o margen del catálogo se rechaza sin `article.cost`, en campos,
     * filtros, orden, agrupación o métricas.
     *
     * @test
     */
    public function test_columnas_de_costo_por_patron_se_rechazan()
    {
        list($conversation) = $this->conversacion_de();

        $this->dar_permisos($this->empleado, ['sale.index', 'sale.index.previus_days', 'article.index']);

        // [entidad, columna]
        $columnas = [
            ['sale', 'total_cost'], ['sale', 'ganancia'],
            ['renglon_de_venta', 'ganancia'], ['renglon_de_venta', 'costo_total'], ['renglon_de_venta', 'ganancia_estimada'],
            ['renglon_de_venta', 'cost'], ['renglon_de_venta', 'moneda_base_costo'],
            ['article', 'cost'], ['article', 'costo_real'], ['article', 'cost_in_dollars'],
            ['article', 'provider_cost_in_dollars'], ['article', 'costo_neto_de_vinculacion'], ['article', 'costo_mano_de_obra'],
            ['article', 'base_margen'], ['article', 'base_margen_final'], ['article', 'percentage_gain'],
            ['article', 'percentage_gain_blanco'], ['article', 'apply_provider_percentage_gain'],
        ];

        foreach ($columnas as $fila) {
            list($entidad, $columna) = $fila;

            $en_campos = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => $entidad, 'campos' => ['id', $columna]]);
            $this->assert_rechazada($en_campos, 'costos', $entidad . '.' . $columna . ' en campos');

            $en_metrica = $this->ejecutar($conversation, 'resumir_datos', [
                'entidad'  => $entidad,
                'metricas' => [['funcion' => 'suma', 'campo' => $columna]],
            ]);
            $this->assert_rechazada($en_metrica, 'costos', $entidad . '.' . $columna . ' en métricas');
        }
    }

    /**
     * Sin `campos`, los campos por defecto de cualquier entidad no traen columnas de costo para un empleado sin
     * `article.cost`, y para el dueño quedan como siempre.
     *
     * @test
     */
    public function test_campos_por_defecto_sin_costos()
    {
        list($conversation) = $this->conversacion_de();

        foreach (['article', 'renglon_de_venta', 'sale', 'renglon_de_compra'] as $entidad) {
            $declaracion = EsquemaDeDatosIaHelper::declaracion($entidad);

            $entrada = PermisosDeLecturaIaHelper::entrada_sin_costos($conversation, 'consultar_datos', ['entidad' => $entidad]);

            // `sale` no trae ninguna columna de costo por defecto: ahí no hay nada que acotar y el pedido queda intacto.
            if ($entidad === 'sale') {
                $this->assertArrayNotHasKey('campos', $entrada, 'sale: sus campos por defecto no tienen costos.');

                continue;
            }

            $this->assertNotEmpty($entrada['campos'], $entidad . ': se acotan los campos por defecto.');

            foreach ($entrada['campos'] as $campo) {
                $this->assertDoesNotMatchRegularExpression('/cost|costo|ganancia|margen|percentage_gain/i', $campo, $entidad . ': ' . $campo . ' es un costo.');
            }

            $this->assertContains($declaracion['campos_por_defecto'][0], $entrada['campos'], $entidad . ': lo que no es costo se conserva.');
        }

        // Con article.cost, o siendo el dueño, el pedido queda intacto.
        list($del_dueno) = $this->conversacion_de($this->comercio);

        $this->assertArrayNotHasKey(
            'campos',
            PermisosDeLecturaIaHelper::entrada_sin_costos($del_dueno, 'consultar_datos', ['entidad' => 'article'])
        );
    }

    // ---------------------------------------------------------------------
    // Punto 2b — resumen de ventas sin costo ni ganancia
    // ---------------------------------------------------------------------

    /**
     * Con agrupar_por articulo/rubro/proveedor, y con orden total o cantidad, el resumen no trae costo ni
     * ganancia para el empleado sin `article.cost`; el dueño los sigue viendo; y el orden por ganancia se rechaza.
     *
     * @test
     */
    public function test_resumen_de_ventas_recorta_costos_y_ganancia()
    {
        $articulo = Article::create(['name' => 'Martillo ronda 2', 'user_id' => $this->comercio->id, 'cost' => 300, 'final_price' => 500]);

        $venta = Sale::create([
            'user_id' => $this->comercio->id, 'total' => 1000, 'terminada' => 1, 'moneda_id' => 1,
            'created_at' => Carbon::parse(self::HOY . ' 11:00:00'),
        ]);

        $venta->articles()->attach($articulo->id, ['amount' => 2, 'price' => 500, 'cost' => 300]);

        $this->dar_permisos($this->empleado, ['sale.index']);

        list($del_empleado) = $this->conversacion_de();
        list($del_dueno) = $this->conversacion_de($this->comercio);

        $prohibidas = ['costo', 'ganancia', 'costo_del_periodo', 'ganancia_del_periodo'];

        foreach (['articulo', 'rubro', 'proveedor'] as $agrupar) {
            foreach ([null, 'total', 'cantidad'] as $orden) {
                $input = ['desde' => self::HOY, 'hasta' => self::HOY, 'agrupar_por' => $agrupar];

                if (!is_null($orden)) {
                    $input['orden'] = $orden;
                }

                $contexto = 'agrupar_por ' . $agrupar . ' orden ' . (is_null($orden) ? '-' : $orden);

                $propio = $this->ejecutar($del_empleado, 'consultar_resumen_de_ventas', $input);

                $this->assertFalse($propio['con_error'], $contexto . ': el resto del resumen se conserva. ' . $propio['content']);
                $this->assertEquals([], array_values(array_intersect($this->claves_de($propio['datos']), $prohibidas)), $contexto . ': sin costo ni ganancia.');
                $this->assertArrayHasKey('total_del_periodo', $propio['datos'], $contexto . ': el total sí se ve.');

                // El dueño: nada cambia (el test mide algo real).
                $del_duenio = $this->ejecutar($del_dueno, 'consultar_resumen_de_ventas', $input);

                $this->assertContains('costo_del_periodo', $this->claves_de($del_duenio['datos']), $contexto . ': el dueño ve el costo.');
            }
        }

        // Ordenar por ganancia o margen sigue rechazado.
        $this->assert_rechazada(
            $this->ejecutar($del_empleado, 'consultar_resumen_de_ventas', ['desde' => self::HOY, 'hasta' => self::HOY, 'agrupar_por' => 'articulo', 'orden' => 'ganancia']),
            'costos',
            'orden ganancia'
        );
    }

    // ---------------------------------------------------------------------
    // Punto 2c — artículos sin rotación
    // ---------------------------------------------------------------------

    /**
     * `consultar_articulos_sin_rotacion` no trae `valor_a_costo` ni `valor_inmovilizado` para el empleado sin
     * `article.cost`; el dueño sí.
     *
     * @test
     */
    public function test_articulos_sin_rotacion_sin_valor_a_costo()
    {
        Article::create(['name' => 'Tornillo sin rotacion r2', 'user_id' => $this->comercio->id, 'status' => 'active', 'stock' => 5, 'cost' => 100, 'final_price' => 150]);

        $this->dar_permisos($this->empleado, ['article.index']);

        list($del_empleado) = $this->conversacion_de();
        list($del_dueno) = $this->conversacion_de($this->comercio);

        $propio = $this->ejecutar($del_empleado, 'consultar_articulos_sin_rotacion', ['limite' => 10]);

        $this->assertFalse($propio['con_error'], $propio['content']);
        $this->assertNotEmpty($propio['datos']['articulos'], 'El empleado ve los artículos.');
        $this->assertEquals([], array_values(array_intersect($this->claves_de($propio['datos']), ['valor_a_costo', 'valor_inmovilizado'])));

        $del_duenio = $this->ejecutar($del_dueno, 'consultar_articulos_sin_rotacion', ['limite' => 10]);

        $this->assertContains('valor_inmovilizado', $this->claves_de($del_duenio['datos']));
        $this->assertContains('valor_a_costo', $this->claves_de($del_duenio['datos']));
    }

    // ---------------------------------------------------------------------
    // Punto 3 — la memoria privada del dueño no entra al prompt del empleado
    // ---------------------------------------------------------------------

    /**
     * `dueno/como_responder.md` va al prompt del dueño y de un administrador, y NO al de un empleado sin acceso
     * de administrador. Lo demás de la memoria (correcciones) sí.
     *
     * @test
     */
    public function test_como_responder_no_entra_al_prompt_del_empleado()
    {
        AgenteContextoHelper::guardar($this->comercio, 'dueno/como_responder.md', 'agregar', '- Frase privada del dueño ronda 2.', null, 'm', 'agente');
        AgenteContextoHelper::guardar($this->comercio, 'aprendizajes/correcciones.md', 'agregar', '- Corrección del negocio ronda 2.', null, 'm', 'agente');

        $administrador = User::create([
            'name' => 'Admin ronda 2', 'email' => 'wsp-r2-admin-' . uniqid() . '@test.local',
            'password' => \Illuminate\Support\Facades\Hash::make('secret'), 'owner_id' => $this->comercio->id, 'admin_access' => 1,
        ]);

        $prompt_de = function ($persona) {
            list($conversation) = $this->conversacion_de($persona);

            $texto = '';

            foreach ($this->service->build_system_payload($conversation, $this->comercio, true, true) as $bloque) {
                $texto .= "\n" . (isset($bloque['text']) ? $bloque['text'] : '');
            }

            return $texto;
        };

        $del_empleado = $prompt_de($this->empleado);

        $this->assertStringNotContainsString('Frase privada del dueño ronda 2', $del_empleado);
        $this->assertStringNotContainsString('=== dueno/como_responder.md', $del_empleado);
        $this->assertStringContainsString('Corrección del negocio ronda 2', $del_empleado, 'Lo del negocio sí va.');

        foreach (['el dueño' => $this->comercio, 'el administrador' => $administrador] as $quien => $persona) {
            $this->assertStringContainsString('Frase privada del dueño ronda 2', $prompt_de($persona), $quien . ' sigue igual.');
        }
    }
}
