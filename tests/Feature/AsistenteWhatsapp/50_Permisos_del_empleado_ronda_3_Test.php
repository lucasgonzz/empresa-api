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
 * Misión asistente-empleados, RONDA 3 (3/12/2026): dos fugas de costo que dejó la ronda 2, para un empleado
 * SIN `article.cost`.
 *
 *  1. `contar_articulos_por_filtro` con un filtro por lista que no nombra costo (`precio_fijo_en_lista`) devuelve
 *     en `muestra_por_lista` el `margen` y el `precio` de cada artículo en cada lista: con los dos se deduce el costo.
 *  2. `price_types.percentage` (el margen de la lista) se lee con `consultar_datos` / `resumir_datos` sobre las listas.
 *
 * Ningún test sale a la red. Código compatible con PHP 7.4.
 *
 * @group asistente-whatsapp
 * @group asistente-empleados
 */
class Permisos_del_empleado_ronda_3_Test extends AsistenteWhatsappTestCase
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

    /**
     * Una lista de precio con un artículo en ella (margen 30, precio 130).
     *
     * @return array{0: \App\Models\PriceType, 1: \App\Models\Article}
     */
    protected function lista_con_un_articulo()
    {
        $lista = \App\Models\PriceType::create(['name' => 'Lista ronda 3', 'percentage' => 30, 'position' => 1, 'user_id' => $this->comercio->id]);

        $articulo = Article::create(['name' => 'Articulo lista ronda 3', 'user_id' => $this->comercio->id, 'status' => 'active', 'stock' => 3, 'cost' => 100, 'final_price' => 130]);

        \Illuminate\Support\Facades\DB::table('article_price_type')->insert([
            'article_id' => $articulo->id, 'price_type_id' => $lista->id, 'percentage' => 30, 'final_price' => 130, 'setear_precio_final' => 0,
        ]);

        return [$lista, $articulo];
    }

    /**
     * Sin `article.cost`, la muestra por lista de `contar_articulos_por_filtro` no trae el `margen`; el
     * dueño lo sigue viendo y el conteo y el precio se conservan.
     *
     * @test
     */
    public function test_contar_por_lista_no_devuelve_el_margen()
    {
        $this->lista_con_un_articulo();

        $this->dar_permisos($this->empleado, ['article.index']);

        list($del_empleado, $assistant_e) = $this->conversacion_de();
        list($del_dueno, $assistant_d) = $this->conversacion_de($this->comercio);

        $input = ['filtros' => [['campo' => 'precio_fijo_en_lista', 'operador' => 'igual', 'valor' => 'no', 'lista' => 'cualquiera']]];

        $propio = $this->ejecutar($del_empleado, 'contar_articulos_por_filtro', $input, $assistant_e);

        $this->assertFalse($propio['con_error'], $propio['content']);
        $this->assertArrayHasKey('muestra_por_lista', $propio['datos'], 'El conteo por lista se conserva.');
        $this->assertNotEmpty($propio['datos']['muestra_por_lista']);
        $this->assertNotContains('margen', $this->claves_de($propio['datos']), 'Sin el margen no se deduce el costo.');
        $this->assertContains('precio', $this->claves_de($propio['datos']), 'El precio de la lista sí se ve.');

        $del_duenio = $this->ejecutar($del_dueno, 'contar_articulos_por_filtro', $input, $assistant_d);

        $this->assertContains('margen', $this->claves_de($del_duenio['datos']), 'El dueño ve el margen (el test mide algo real).');
    }

    /**
     * `price_types.percentage` se trata como columna de costo: rechazado en campos, filtros, orden y métricas, y
     * fuera de los campos por defecto; el dueño no cambia y `percentage` NO es un patrón global.
     *
     * @test
     */
    public function test_el_margen_de_la_lista_es_una_columna_de_costo()
    {
        $this->lista_con_un_articulo();

        $this->dar_permisos($this->empleado, ['article.index']);

        list($conversation) = $this->conversacion_de();

        $this->assert_rechazada(
            $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'price_type', 'campos' => ['name', 'percentage']]),
            'costos',
            'percentage en campos'
        );

        $this->assert_rechazada(
            $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'price_type', 'filtros' => [['campo' => 'percentage', 'operador' => 'mayor', 'valor' => '10']]]),
            'costos',
            'percentage en filtros'
        );

        $this->assert_rechazada(
            $this->ejecutar($conversation, 'resumir_datos', ['entidad' => 'price_type', 'metricas' => [['funcion' => 'promedio', 'campo' => 'percentage']]]),
            'costos',
            'percentage en métricas'
        );

        // Sin `campos`, el margen sale de los campos por defecto de la lista.
        $entrada = PermisosDeLecturaIaHelper::entrada_sin_costos($conversation, 'consultar_datos', ['entidad' => 'price_type']);

        $this->assertArrayHasKey('campos', $entrada, 'Se acotan los campos por defecto de la lista.');
        $this->assertNotContains('percentage', $entrada['campos']);
        $this->assertContains('name', $entrada['campos']);

        $sin_margen = $this->ejecutar($conversation, 'consultar_datos', ['entidad' => 'price_type']);

        $this->assert_permitida($sin_margen, 'La lista sin su margen se puede consultar');
        $this->assertStringNotContainsString('"percentage"', $sin_margen['content']);

        // `percentage` en otra entidad NO es costo (no es un patrón global): el IVA, por ejemplo, no se toca.
        $this->assertFalse(PermisosDeLecturaIaHelper::es_columna_de_costo('percentage'));

        // El dueño ve el margen de la lista.
        list($del_dueno) = $this->conversacion_de($this->comercio);

        $this->assertStringContainsString('"percentage"', $this->ejecutar($del_dueno, 'consultar_datos', ['entidad' => 'price_type'])['content']);
    }
}
