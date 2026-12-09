<?php

namespace Tests\Feature\ApiDatos;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA5, CA6 y CA7: como se autentica el
 * endpoint de datos, que NUNCA devuelva datos de otro dueño, y el alcance de cada clave, la extension y los
 * bloqueos del comercio.
 *
 * Lo que protege este archivo: que la clave se acepte por Bearer, Basica y `?clave=` y por nada mas; que una
 * clave inventada y una revocada den EXACTAMENTE la misma respuesta (no se filtra cual es cual); que una sesion
 * del sistema sin clave no abra el endpoint y que sin clave NO se caiga al `USER_ID` del `.env` (la trampa de
 * `UserHelper::userId()`); que el endpoint sea de solo lectura; que la clave de un dueño no devuelva ni una fila
 * de otro en NINGUNO de los 11 datasets (ni forzando parametros); que una clave solo sirva para los datasets de su
 * alcance; que quitar la extension, bloquear el sistema o estar actualizandose corte el acceso; y que la clave de
 * datos no autentique ninguna otra ruta (`auth:sanctum` no la conoce).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Autenticacion_y_aislamiento_Test extends ApiDatosTestCase
{
    /**
     * Cuantas filas debe devolver cada dataset para UN dueño con el escenario completo (una venta con sus cuatro
     * renglones, un asiento de dos lineas, etc.).
     */
    const FILAS_POR_DUENO = [
        'ventas' => 1, 'ventas_renglones' => 4, 'compras' => 1, 'compras_renglones' => 1, 'stock' => 1, 'lotes' => 1,
        'cuentas_corrientes' => 1, 'saldos' => 1, 'tesoreria' => 1, 'asientos' => 2, 'produccion' => 1,
    ];

    /**
     * Los 11 datasets como casos de un dataProvider.
     *
     * @return array
     */
    public function datasets()
    {
        $casos = [];

        foreach (self::DATASETS as $slug) {
            $casos[$slug] = [$slug];
        }

        return $casos;
    }

    /**
     * CA5: la clave se acepta por `Authorization: Bearer` (Power BI), por HTTP Basica con la clave como contraseña
     * y cualquier usuario (Excel y Power BI), y por `?clave=` (Google Sheets, `IMPORTDATA`). Las tres dan lo mismo.
     *
     * @group api_datos
     * @test
     */
    public function test_formas_de_enviar_la_clave()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 3);

        /* Bearer. */
        $r = $this->datos('ventas', [], $clave);

        $r->assertStatus(200);
        $this->assertSame('ventas', $r->json('dataset'));
        $this->assertSame(1, $r->json('version'));
        $this->assertSame(3, $r->json('cantidad'));
        $this->assertCount(3, $r->json('filas'));
        $this->assertSame(self::COLUMNAS['ventas'], array_column($r->json('columnas'), 'nombre'));

        $esperadas = $this->valores_de($r->json('filas'), 'venta_id');

        /* Basica: cualquier usuario, la clave como contraseña. */
        foreach (['x', 'power-bi', 'cualquiera'] as $usuario) {
            $r = $this->datos('ventas', [], null, ['Authorization' => 'Basic ' . base64_encode($usuario . ':' . $clave)]);

            $r->assertStatus(200);
            $this->assertEqualsCanonicalizing($esperadas, $this->valores_de($r->json('filas'), 'venta_id'), 'Basica con usuario ' . $usuario);
        }

        /* Por la URL. */
        $r = $this->datos('ventas', ['clave' => $clave]);

        $r->assertStatus(200);
        $this->assertEqualsCanonicalizing($esperadas, $this->valores_de($r->json('filas'), 'venta_id'), 'Con ?clave=');

        /* La clave en la contraseña Basica con la clave equivocada: 401. */
        $this->datos('ventas', [], null, ['Authorization' => 'Basic ' . base64_encode('x:' . $clave . 'mal')])->assertStatus(401);

        /* Nunca una cache publica: son datos del negocio. */
        $this->assertStringNotContainsString('public', (string) $this->datos('ventas', [], $clave)->headers->get('Cache-Control'));
    }

    /**
     * CA5: sin clave, con una clave inventada, con una revocada, con una mal formada o con una clave de otro
     * sistema: 401 con el MISMO codigo y el MISMO mensaje, sin una sola fila. Y sin clave no se cae al `USER_ID`
     * del `.env` (el dueño por defecto del sistema).
     *
     * @group api_datos
     * @test
     */
    public function test_sin_clave_o_invalida_401()
    {
        $this->ventas_en_lote($this->dueno_a, 2);

        $buena = $this->crear_clave($this->dueno_a, ['ventas']);
        $revocada = $this->crear_clave($this->dueno_a, ['ventas'], 'Revocada');
        $this->revocar_clave($revocada['id']);

        $inventada = 'ccd_' . Str::random(48);

        /* Una buena con un caracter cambiado: a un hash distinto. */
        $adulterada = $buena['clave'];
        $adulterada[10] = $adulterada[10] === 'a' ? 'b' : 'a';

        $mcp = $this->dueno_a->createToken('mcp', ['mcp'])->plainTextToken;

        $casos = [
            'sin clave'               => [[], null, []],
            'Bearer vacio'            => [[], null, ['Authorization' => 'Bearer ']],
            'clave inventada'         => [[], $inventada, []],
            'clave revocada'          => [[], $revocada['clave'], []],
            'clave adulterada'        => [[], $adulterada, []],
            'clave corta'             => [[], 'ccd_', []],
            'sin prefijo'             => [[], substr($buena['clave'], 4), []],
            'clave inventada en URL'  => [['clave' => $inventada], null, []],
            'revocada en URL'         => [['clave' => $revocada['clave']], null, []],
            'URL vacia'               => [['clave' => ''], null, []],
            'esquema raro'            => [[], null, ['Authorization' => 'Token ' . $buena['clave']]],
        ];

        $mensajes = [];

        foreach ($casos as $nombre => $caso) {
            $r = $this->datos('ventas', $caso[0], $caso[1], $caso[2]);

            $r->assertStatus(401);
            $this->assertSame('clave_invalida', $r->json('code'), $nombre);
            $this->assertArrayNotHasKey('filas', (array) $r->json(), $nombre . ': ni una fila.');

            $mensajes[$nombre] = $r->json('message');
        }

        $this->assertCount(1, array_unique($mensajes), 'Todas las claves malas dan el mismo mensaje (no se filtra si la clave existio o se revoco).');

        /* Una clave de Sanctum (MCP) no es una clave de datos: no entra ni como Bearer ni por la URL. */
        $r = $this->datos('ventas', [], $mcp);

        $this->assertContains($r->status(), [401, 403], 'Una clave MCP no abre el endpoint de datos.');
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        $r = $this->datos('ventas', ['clave' => $mcp]);

        $this->assertContains($r->status(), [401, 403]);
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        /* Sin clave NO se cae al USER_ID del .env: aunque apunte al dueño A, el endpoint no le devuelve nada. */
        config(['app.USER_ID' => $this->dueno_a->id]);

        $r = $this->datos('ventas');

        $r->assertStatus(401);
        $this->assertArrayNotHasKey('filas', (array) $r->json(), 'Sin clave no se usa USER_ID.');

        /* La clave buena sigue andando: ninguno de los intentos la dañó. */
        $this->datos('ventas', [], $buena['clave'])->assertStatus(200)->assertJsonPath('cantidad', 2);
    }

    /**
     * CA5: la sesion del sistema NO abre el endpoint sin clave: ni autenticado por la cookie, ni con el dueño en
     * la sesion, ni con `USER_ID`. Es un endpoint de claves, no de la interfaz.
     *
     * @group api_datos
     * @test
     */
    public function test_sesion_sin_clave_401()
    {
        $this->exigir_esquema();

        $this->ventas_en_lote($this->dueno_a, 2);

        config(['app.USER_ID' => $this->dueno_a->id]);

        $this->sin_sesion();

        $r = $this->actingAs($this->dueno_a, 'web')
            ->withSession(['auth_user' => $this->dueno_a, 'owner' => $this->dueno_a])
            ->getJson($this->url_de_datos('ventas'));

        $r->assertStatus(401);
        $this->assertSame('clave_invalida', $r->json('code'));
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        /* Con la sesion del dueño A y la clave de B: manda la clave (B), nunca la sesion. */
        $clave_b = $this->crear_clave($this->dueno_b, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_b, 1);

        $r = $this->actingAs($this->dueno_a, 'web')
            ->withSession(['auth_user' => $this->dueno_a, 'owner' => $this->dueno_a])
            ->getJson($this->url_de_datos('ventas'), ['Authorization' => 'Bearer ' . $clave_b]);

        $r->assertStatus(200);
        $this->assertSame(1, $r->json('cantidad'), 'Con la sesion de A y la clave de B, se ven los datos de B y solo de B.');
    }

    /**
     * CA5: el endpoint es de SOLO lectura: POST, PUT, PATCH y DELETE con una clave valida dan 405 y no cambian
     * nada en la base.
     *
     * @group api_datos
     * @test
     */
    public function test_metodos_de_escritura_405()
    {
        $clave = $this->crear_clave($this->dueno_a)['clave'];

        $this->ventas_en_lote($this->dueno_a, 2);

        $antes = [
            'sales'         => DB::table('sales')->count(),
            'data_api_keys' => DB::table('data_api_keys')->count(),
            'articles'      => DB::table('articles')->count(),
            'clients'       => DB::table('clients')->count(),
            'users'         => DB::table('users')->count(),
        ];

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $metodo) {
            foreach (['ventas', 'ventas_renglones', 'stock', 'foo'] as $dataset) {
                $this->sin_sesion();

                $r = $this->json($metodo, $this->url_de_datos($dataset), ['nombre' => 'cambio', 'total' => 1], ['Authorization' => 'Bearer ' . $clave]);

                $r->assertStatus(405);
                $this->assertContains('GET', array_map('trim', explode(',', (string) $r->headers->get('Allow'))), $metodo . ' ' . $dataset . ': el 405 informa que solo se puede GET.');
            }
        }

        $this->assertSame($antes, [
            'sales'         => DB::table('sales')->count(),
            'data_api_keys' => DB::table('data_api_keys')->count(),
            'articles'      => DB::table('articles')->count(),
            'clients'       => DB::table('clients')->count(),
            'users'         => DB::table('users')->count(),
        ], 'Ningun metodo de escritura cambio la base.');
    }

    /**
     * CA6: con dos dueños cargados en TODOS los datasets, la clave de A devuelve exactamente las filas de A y
     * ninguna de B (ni por identidad, ni por la marca de texto de B en el cuerpo), en cada uno de los 11. Tambien
     * forzando parametros (`user_id`, `owner_id`...) y el cursor.
     *
     * @group api_datos
     * @test
     * @dataProvider datasets
     * @param string $dataset
     */
    public function test_ningun_dataset_devuelve_datos_de_otro_dueno($dataset)
    {
        $this->exigir_esquema();

        foreach ([$this->dueno_a, $this->dueno_b] as $dueno) {
            $this->dar_extension($dueno, 'contabilidad');
            $this->dar_extension($dueno, self::SLUG_LOTES);
        }

        $de_a = $this->sembrar_escenario_completo($this->dueno_a, 'MARCA-A');
        $de_b = $this->sembrar_escenario_completo($this->dueno_b, 'MARCA-B');

        $clave_a = $this->crear_clave($this->dueno_a)['clave'];
        $columna = self::COLUMNA_DE_IDENTIDAD[$dataset];

        $filas = $this->todas_las_filas($dataset, $clave_a);

        $this->assertCount(self::FILAS_POR_DUENO[$dataset], $filas, $dataset . ': las filas de A (y solo las de A).');
        $this->assertEqualsCanonicalizing($de_a[$dataset], $this->valores_de($filas, $columna), $dataset . ': la identidad de cada fila es de A.');
        $this->assertSame([], array_values(array_intersect($this->valores_de($filas, $columna), $de_b[$dataset])), $dataset . ': ninguna fila de B.');

        $cuerpo = json_encode($filas, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('MARCA-A', $cuerpo, $dataset . ': las filas traen el texto de A.');
        $this->assertStringNotContainsString('MARCA-B', $cuerpo, $dataset . ': ninguna fila trae texto de B.');

        /* Forzar el dueño por parametros no cambia nada: la clave es lo unico que manda. */
        $forzado = $this->datos($dataset, [
            'user_id' => $this->dueno_b->id, 'owner_id' => $this->dueno_b->id, 'dueno' => $this->dueno_b->id,
            'usuario' => $this->dueno_b->id, 'despues_de' => 0, 'limite' => 1000,
        ], $clave_a);

        $forzado->assertStatus(200);
        $this->assertStringNotContainsString('MARCA-B', $this->cuerpo_de($forzado), $dataset . ': forzar user_id no abre los datos de B.');
        $this->assertSame(self::FILAS_POR_DUENO[$dataset], $forzado->json('cantidad'));

        /* Y al reves: la clave de B ve lo de B y nada de A. */
        $clave_b = $this->crear_clave($this->dueno_b)['clave'];
        $filas_b = $this->todas_las_filas($dataset, $clave_b);

        $this->assertEqualsCanonicalizing($de_b[$dataset], $this->valores_de($filas_b, $columna), $dataset . ': B ve lo suyo.');
        $this->assertStringNotContainsString('MARCA-A', json_encode($filas_b, JSON_UNESCAPED_UNICODE), $dataset . ': B no ve nada de A.');
    }

    /**
     * CA6 (borde): las claves de un dueño se acotan por la clave, no por el empleado que la creo; y un registro
     * propio de A que apunta a una entidad de B (cliente de otro dueño) no filtra datos de B.
     *
     * @group api_datos
     * @test
     */
    public function test_un_renglon_de_a_que_apunta_a_un_cliente_de_b_no_filtra_a_b()
    {
        $clave_a = $this->crear_clave($this->dueno_a, ['ventas', 'ventas_renglones'])['clave'];

        $cliente_de_b = $this->nuevo_cliente($this->dueno_b, 'Cliente-secreto-de-B MARCA-B', '30-99999999-9');
        $articulo_de_b = $this->nuevo_articulo($this->dueno_b, 'Articulo-secreto-de-B MARCA-B');

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-10 10:00:00', ['client_id' => $cliente_de_b]);
        $this->renglon_de_articulo($venta, $articulo_de_b, 1, 10);

        foreach (['ventas', 'ventas_renglones'] as $dataset) {
            $r = $this->datos($dataset, [], $clave_a);

            $r->assertStatus(200);
            $this->assertStringNotContainsString('MARCA-B', $this->cuerpo_de($r), $dataset . ': un dato de B referenciado desde A no se expone.');
            $this->assertStringNotContainsString('30-99999999-9', $this->cuerpo_de($r), $dataset . ': ni el CUIT de B.');
        }
    }

    /**
     * CA7: alcance, extension y bloqueos. La clave solo sirve para sus datasets (403 `fuera_de_alcance`); un dataset
     * que no existe es 404 (pero solo para quien trae una clave valida); sin la extension 403; asientos y lotes sin
     * su extension 403 `dataset_no_disponible`; el comercio bloqueado 403 y el que se esta actualizando 503.
     *
     * @group api_datos
     * @test
     */
    public function test_alcance_extension_y_bloqueo()
    {
        $this->ventas_en_lote($this->dueno_a, 2);

        $solo_ventas = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        /* Fuera del alcance de la clave. */
        $r = $this->datos('compras', [], $solo_ventas);

        $r->assertStatus(403);
        $this->assertSame('fuera_de_alcance', $r->json('code'));
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        /* Dentro: andando. */
        $this->datos('ventas', [], $solo_ventas)->assertStatus(200);

        /* Un dataset que no existe: 404 con clave valida; con clave invalida, 401 (no se filtra que existe o no). */
        $r = $this->datos('foo', [], $solo_ventas);

        $r->assertStatus(404);
        $this->assertSame('dataset_inexistente', $r->json('code'));

        $this->datos('foo', [], 'ccd_' . Str::random(48))->assertStatus(401);
        $this->datos('usuarios', [], $solo_ventas)->assertStatus(404);
        $this->datos('users', [], $solo_ventas)->assertStatus(404);

        /* Asientos y lotes sin su extension, aunque la clave los tenga en el alcance (se dio cuando la tenia). */
        $con_todo = $this->crear_clave($this->dueno_a)['clave'];

        $this->quitar_extension($this->dueno_a, 'contabilidad');
        $this->quitar_extension($this->dueno_a, self::SLUG_LOTES);

        foreach (['asientos', 'lotes'] as $dataset) {
            $r = $this->datos($dataset, [], $con_todo);

            $r->assertStatus(403);
            $this->assertSame('dataset_no_disponible', $r->json('code'), $dataset);
            $this->assertArrayNotHasKey('filas', (array) $r->json());
        }

        $this->datos('ventas', [], $con_todo)->assertStatus(200);

        /* Con las extensiones, esos datasets responden (vacios o no, pero 200). */
        $this->dar_extension($this->dueno_a, 'contabilidad');
        $this->dar_extension($this->dueno_a, self::SLUG_LOTES);

        $this->datos('asientos', [], $con_todo)->assertStatus(200);
        $this->datos('lotes', [], $con_todo)->assertStatus(200);

        /* Quitar `api_datos` corta TODAS las claves del dueño. */
        $this->quitar_extension($this->dueno_a, self::SLUG_DATOS);

        foreach ([$solo_ventas, $con_todo] as $clave) {
            $r = $this->datos('ventas', [], $clave);

            $r->assertStatus(403);
            $this->assertSame('extension_inactiva', $r->json('code'));
            $this->assertArrayNotHasKey('filas', (array) $r->json());
        }

        $this->dar_extension($this->dueno_a, self::SLUG_DATOS);

        $this->datos('ventas', [], $solo_ventas)->assertStatus(200);

        /* Comercio bloqueado por el admin. */
        DB::table('users')->where('id', $this->dueno_a->id)->update(['sistema_bloqueado' => 1]);
        Cache::flush();

        $r = $this->datos('ventas', [], $solo_ventas);

        $r->assertStatus(403);
        $this->assertSame('sistema_bloqueado', $r->json('code'));
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        DB::table('users')->where('id', $this->dueno_a->id)->update(['sistema_bloqueado' => 0]);
        Cache::flush();

        $this->datos('ventas', [], $solo_ventas)->assertStatus(200);

        /* Comercio en medio de una actualizacion del sistema. */
        DB::table('actualizaciones_del_sistema')->insert([
            'owner_id'   => $this->dueno_a->id,
            'estado'     => 'actualizando',
            'vence_at'   => Carbon::now()->addHour()->format('Y-m-d H:i:s'),
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ]);
        Cache::flush();

        $r = $this->datos('ventas', [], $solo_ventas);

        $r->assertStatus(503);
        $this->assertSame('sistema_actualizando', $r->json('code'));
        $this->assertArrayNotHasKey('filas', (array) $r->json());

        /* Lo de un dueño no corta al otro: B sigue andando. */
        $this->ventas_en_lote($this->dueno_b, 1);

        $this->datos('ventas', [], $this->crear_clave($this->dueno_b, ['ventas'])['clave'])->assertStatus(200)->assertJsonPath('cantidad', 1);
    }

    /**
     * Seguridad: la clave de datos NO autentica ninguna otra ruta del sistema (por Bearer, por Basica ni por
     * `?clave=`), y las rutas con autenticacion propia (impresion) tampoco se abren con ella.
     *
     * @group api_datos
     * @test
     */
    public function test_la_clave_de_datos_no_autentica_ninguna_otra_ruta()
    {
        $clave = $this->crear_clave($this->dueno_a)['clave'];

        $rutas = [
            ['GET', 'api/article/1'], ['GET', 'api/sale'], ['GET', 'api/ai-conversations'],
            ['GET', 'api/mcp/conexion'], ['POST', 'api/mcp/conexion'], ['GET', 'api/ia-app/yo'], ['GET', 'api/data-api-keys'],
            ['POST', 'api/data-api-keys'], ['POST', 'api/sale'], ['GET', 'api/print-agents'], ['GET', 'api/client'],
        ];

        foreach ($rutas as $ruta) {

            $variantes = [
                'Bearer' => [$ruta[1], ['Authorization' => 'Bearer ' . $clave]],
                'Basica' => [$ruta[1], ['Authorization' => 'Basic ' . base64_encode('x:' . $clave)]],
                'URL'    => [$ruta[1] . '?clave=' . $clave, []],
            ];

            foreach ($variantes as $forma => $variante) {
                $this->sin_sesion();

                $r = $this->json($ruta[0], $variante[0], [], $variante[1]);

                $this->assertSame(401, $r->status(), $ruta[0] . ' ' . $ruta[1] . ' (' . $forma . '): la clave de datos no autentica rutas del sistema.');
            }
        }

        /* Rutas con autenticacion propia: la clave tampoco las abre. */
        foreach (['api/print-agent/heartbeat', 'api/admin-sync/ia-app/token'] as $ruta) {
            $this->sin_sesion();

            $r = $this->postJson($ruta, [], ['Authorization' => 'Bearer ' . $clave]);

            $this->assertContains($r->status(), [401, 403], $ruta . ': la clave de datos no abre rutas con autenticacion propia.');
        }
    }
}
