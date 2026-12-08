<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, unidad U269 (I5, media) — la herramienta `consultar_permisos_de_empleados`: qué puede ver y hacer
 * cada empleado, dicho en palabras.
 *
 * 🔴 EL CASO REAL (San Blas): el dueño preguntó qué podía ver cada empleado en Ventas y el asistente no tenía de dónde leerlo
 * (`permission_empresa_user` está excluida de `consultar_datos` a propósito). Tampoco hay que mostrarle slugs («sale.index.previus_days»):
 * los nombres legibles viven en `PermisosCatalogoHelper::catalogo()`.
 *
 * Contrato (CA11 del PLAN):
 *  - sin nombre: TODOS los empleados del dueño, cada uno con `ventas` {ve_el_listado, dias_anteriores, sucursales, ventas_de},
 *    `administrador` y `cantidad_de_permisos`;
 *  - con nombre: además `permisos` agrupados por módulo (el grupo «Ventas») con los nombres del catálogo, NUNCA los slugs;
 *  - sólo el DUEÑO la usa: un empleado recibe «Los permisos de los empleados sólo se los informo al dueño.»;
 *  - los empleados de otro dueño nunca aparecen.
 *
 * ⚠️ El PLAN no fija el nombre de la clave que lleva la lista ni el del nombre de cada empleado: estos tests asumen `empleados` (lista) y
 * `nombre` por cada uno (también aceptan `empleado` o `name` para el nombre).
 *
 * Nada sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U269_Permisos_de_empleados_Test extends EmpresaTestCase
{
    /** El nombre de la herramienta nueva. */
    const HERRAMIENTA = 'consultar_permisos_de_empleados';

    /** El rechazo a quien no es el dueño, tal cual lo dice el PLAN. */
    const MENSAJE_SOLO_DUENO = 'Los permisos de los empleados sólo se los informo al dueño.';

    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var User Camilo: ve el listado de ventas pero sólo las de hoy. */
    protected $camilo;

    /** @var User Darian: ve el listado de ventas y las de días anteriores. */
    protected $darian;

    /** @var User Leonardo: sin permisos de ventas. */
    protected $leonardo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u269',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->camilo   = $this->empleado_con('CAMILO', ['sale.index']);
        $this->darian   = $this->empleado_con('DARIAN', ['sale.index', 'sale.index.previus_days']);
        $this->leonardo = $this->empleado_con('LEONARDO', []);
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un empleado del dueño (o del dueño pedido) con EXACTAMENTE los permisos pedidos.
     *
     * @param  string  $nombre
     * @param  array<int, string>  $slugs
     * @param  int|null  $dueno_id  Otro dueño (por defecto el del test).
     * @return User
     */
    protected function empleado_con($nombre, array $slugs, $dueno_id = null)
    {
        $empleado = User::create([
            'name'     => $nombre,
            'email'    => 'u269-' . strtolower(str_replace(' ', '', $nombre)) . '-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => is_null($dueno_id) ? $this->dueno->id : $dueno_id,
        ]);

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
     * Conversación de la persona con el assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Qué puede ver cada empleado en ventas?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_permisos_de_empleados` por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function permisos(array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_de($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u269_' . uniqid(),
            'name'  => self::HERRAMIENTA,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * El nombre de un empleado de la lista, sea cual sea la clave que use la herramienta para decirlo.
     *
     * @param  array  $fila
     * @return string
     */
    protected function nombre_de(array $fila)
    {
        foreach (['nombre', 'empleado', 'name'] as $clave) {
            if (isset($fila[$clave])) {
                return (string) $fila[$clave];
            }
        }

        return '';
    }

    // ---------------------------------------------------------------------
    // CA11
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA11: sin nombre devuelve los 3 empleados con `ventas.ve_el_listado` true / true / false y `ventas.dias_anteriores` false /
     * true / false (Camilo / Darian / Leonardo), y la cantidad de permisos de cada uno. Los empleados de OTRO dueño nunca aparecen.
     *
     * @test
     */
    public function test_resumen_de_ventas_de_cada_empleado()
    {
        $this->empleado_con('AJENO U269 SECRETO', ['sale.index'], User::create([
            'name'     => 'Otro dueño U269',
            'email'    => 'u269-otro-dueno-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ])->id);

        $cuerpo = $this->permisos([]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayHasKey('empleados', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertCount(3, $cuerpo['empleados'], 'Los tres del dueño y ninguno de otro: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));

        $por_nombre = [];

        foreach ($cuerpo['empleados'] as $fila) {
            $por_nombre[$this->nombre_de($fila)] = $fila;
        }

        $this->assertSame(['CAMILO', 'DARIAN', 'LEONARDO'], array_values(array_intersect(['CAMILO', 'DARIAN', 'LEONARDO'], array_keys($por_nombre))), json_encode(array_keys($por_nombre)));

        $this->assertTrue($por_nombre['CAMILO']['ventas']['ve_el_listado']);
        $this->assertFalse($por_nombre['CAMILO']['ventas']['dias_anteriores']);

        $this->assertTrue($por_nombre['DARIAN']['ventas']['ve_el_listado']);
        $this->assertTrue($por_nombre['DARIAN']['ventas']['dias_anteriores']);

        $this->assertFalse($por_nombre['LEONARDO']['ventas']['ve_el_listado']);
        $this->assertFalse($por_nombre['LEONARDO']['ventas']['dias_anteriores']);

        $this->assertSame(1, (int) $por_nombre['CAMILO']['cantidad_de_permisos']);
        $this->assertSame(2, (int) $por_nombre['DARIAN']['cantidad_de_permisos']);
        $this->assertSame(0, (int) $por_nombre['LEONARDO']['cantidad_de_permisos']);

        $this->assertStringNotContainsString('AJENO U269', json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 'Los empleados de otro dueño nunca aparecen.');
    }

    /**
     * 🔴 CA11: con «darian» trae sus `permisos` agrupados con el grupo «Ventas» y los nombres del catálogo («Ver el listado de ventas»,
     * «Ver ventas de días anteriores (sin esto solo ve las de hoy)»), SIN ningún slug.
     *
     * @test
     */
    public function test_detalle_en_lenguaje_llano()
    {
        $cuerpo = $this->permisos(['empleado' => 'darian']);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));

        $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('DARIAN', $json);
        $this->assertStringNotContainsString('CAMILO', $json, 'Con nombre trae sólo a quien se pidió.');
        $this->assertStringNotContainsString('LEONARDO', $json);

        $this->assertStringContainsString('"permisos"', $json, 'El detalle trae `permisos`: ' . $json);
        $this->assertStringContainsString('"Ventas"', $json, 'Agrupados por módulo: el grupo «Ventas».');
        $this->assertStringContainsString('Ver el listado de ventas', $json);
        $this->assertStringContainsString('Ver ventas de días anteriores (sin esto solo ve las de hoy)', $json);

        // Ningún slug: la persona nunca lee «sale.index».
        $this->assertStringNotContainsString('sale.index', $json, 'Nunca los slugs.');
        $this->assertStringNotContainsString('previus_days', $json, 'Nunca los slugs.');
    }

    /**
     * 🔴 CA11: sólo el dueño la usa: un empleado que la pide recibe el rechazo del PLAN y ninguna lista de permisos; y la herramienta
     * está registrada justo después de `exportar_ventas_excel` (el orden del registro es el prefijo del caché).
     *
     * @test
     */
    public function test_solo_el_dueno()
    {
        $nombres = array_column((new AsistenteIaService())->build_tools(false), 'name');

        $this->assertContains('exportar_ventas_excel', $nombres, 'Precondición: la herramienta anterior de la misión.');
        $this->assertContains(self::HERRAMIENTA, $nombres, 'La herramienta está registrada.');
        $this->assertSame(
            array_search('exportar_ventas_excel', $nombres, true) + 1,
            array_search(self::HERRAMIENTA, $nombres, true),
            'Va al final del registro de lectura, justo después de exportar_ventas_excel.'
        );

        $cuerpo = $this->permisos([], $this->darian);

        $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString(self::MENSAJE_SOLO_DUENO, $json, 'Un empleado no ve los permisos de los demás: ' . $json);
        $this->assertArrayNotHasKey('empleados', $cuerpo);
        $this->assertArrayNotHasKey('permisos', $cuerpo);
    }
}
