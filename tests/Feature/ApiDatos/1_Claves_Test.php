<?php

namespace Tests\Feature\ApiDatos;

use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA1 a CA4: la administracion de las
 * claves de acceso (crear, ver una sola vez, validar, topar, listar, revocar) y quien puede hacerla.
 *
 * Lo que protege este archivo: que la clave en claro salga UNA sola vez (en el 201) y nunca quede en la base ni
 * vuelva en un GET; que no se pueda pedir un dataset que no existe o que el dueño no tiene (ni un comodin); que
 * un empleado raso o un comercio sin la extension no administren claves; que una clave MCP o una clave de datos
 * NO sirvan para administrar claves (la administracion es solo de la cookie del sistema); y que revocar corte la
 * clave al instante y que un dueño no pueda tocar las del otro.
 *
 * Las rutas de administracion viven dentro de `auth:sanctum` (cookie del SPA): se entra con `actingAs('web')`. Los
 * tests con Bearer van SIN sesion (`sin_sesion()`): con una sesion encima Sanctum autentica tambien al Bearer por
 * el guard web y el "no entra" pasaria por el motivo equivocado.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Claves_Test extends ApiDatosTestCase
{
    /**
     * Todas las columnas de texto de una fila de `data_api_keys`, para buscar la clave en claro en cualquiera.
     *
     * @param int $id
     * @return string
     */
    protected function fila_de_clave_como_texto($id)
    {
        return json_encode((array) DB::table('data_api_keys')->where('id', $id)->first());
    }

    /**
     * CA1: crear una clave la devuelve UNA sola vez, con formato `ccd_` + 48 (52 caracteres); en la base queda el
     * sha256 y el prefijo de 10, y ninguna columna contiene la clave; el GET no la devuelve ni el hash.
     *
     * @group api_datos
     * @test
     */
    public function test_crea_clave_y_la_muestra_una_sola_vez()
    {
        $this->exigir_esquema();

        $respuesta = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', [
            'nombre'   => 'Power BI',
            'alcances' => ['ventas'],
        ]);

        $respuesta->assertStatus(201);

        $clave = $respuesta->json('clave');

        $this->assertIsString($clave, 'El 201 trae la clave en claro en `clave`.');
        $this->assertStringStartsWith('ccd_', $clave);
        $this->assertSame(52, strlen($clave), 'ccd_ + 48 caracteres aleatorios.');
        $this->assertMatchesRegularExpression('/^ccd_[A-Za-z0-9]{48}$/', $clave);

        $id = (int) $respuesta->json('model.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame('Power BI', $respuesta->json('model.name'));
        $this->assertArrayNotHasKey('token_hash', $respuesta->json('model'), 'El modelo nunca expone el hash.');
        $this->assertStringNotContainsString($clave, json_encode($respuesta->json('model')), 'El modelo no contiene la clave en claro.');

        /* En la base: el hash sha256, el prefijo y el dueño; la clave en claro no esta en NINGUNA columna. */
        $fila = DB::table('data_api_keys')->where('id', $id)->first();

        $this->assertSame(hash('sha256', $clave), $fila->token_hash, 'token_hash = sha256 de la clave.');
        $this->assertSame(substr($clave, 0, 10), $fila->token_prefix, 'token_prefix = primeros 10 caracteres.');
        $this->assertSame((int) $this->dueno_a->id, (int) $fila->user_id, 'La clave es del dueño.');
        $this->assertSame((int) $this->dueno_a->id, (int) $fila->created_by_user_id, 'Se guarda quien la creo.');
        $this->assertNull($fila->revoked_at);
        $this->assertSame(['ventas'], json_decode($fila->scopes, true), 'Los alcances quedan como lista de slugs.');
        $this->assertStringNotContainsString($clave, $this->fila_de_clave_como_texto($id), 'La clave en claro no se guarda en ninguna columna.');

        /* El GET la lista sin la clave ni el hash, con el prefijo. */
        $listado = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys');

        $listado->assertStatus(200);

        $contenido = json_encode($listado->json());

        $this->assertStringNotContainsString($clave, $contenido, 'El GET no devuelve la clave en claro.');
        $this->assertStringNotContainsString($fila->token_hash, $contenido, 'El GET no devuelve el hash.');
        $this->assertStringNotContainsString('token_hash', $contenido, 'El GET no tiene ni la columna token_hash.');

        $modelos = $listado->json('models');

        $this->assertCount(1, $modelos);
        $this->assertSame($id, (int) $modelos[0]['id']);
        $this->assertSame(substr($clave, 0, 10), $modelos[0]['token_prefix']);
        $this->assertSame('Power BI', $modelos[0]['name']);
        $this->assertSame(['ventas'], $modelos[0]['scopes']);
        $this->assertNull($modelos[0]['revoked_at']);
        $this->assertArrayHasKey('ultimo_uso_at', $modelos[0]);
        $this->assertArrayHasKey('ultimo_uso_ip', $modelos[0]);
        $this->assertSame(0, (int) $modelos[0]['consultas_30_dias']);
        $this->assertSame(0, (int) $modelos[0]['filas_30_dias']);

        /* Dos claves nunca coinciden (ni en clave, ni en hash, ni en prefijo). */
        $otra = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Excel', 'alcances' => ['stock']]);

        $otra->assertStatus(201);

        $this->assertNotSame($clave, $otra->json('clave'));
        $this->assertNotSame(substr($clave, 0, 10), substr($otra->json('clave'), 0, 10), 'Los prefijos de dos claves distintas no deberian coincidir.');
    }

    /**
     * CA2: validacion en el backend (es frontera de seguridad): alcance inexistente, no disponible, comodin, nombre
     * vacio o largo, y el tope de 10 claves activas (las revocadas no cuentan).
     *
     * @group api_datos
     * @test
     */
    public function test_valida_alcances_nombre_y_tope()
    {
        $this->exigir_esquema();

        /* Un dataset que no existe. */
        $r = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Mala', 'alcances' => ['usuarios']]);

        $r->assertStatus(422);
        $this->assertStringContainsString("El conjunto de datos 'usuarios' no existe o no está disponible", $this->texto_de_error($r));

        /* Un comodin no es un alcance: los alcances son una lista explicita. */
        foreach ([['*'], ['ventas', '*'], ['todos']] as $alcances) {
            $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Comodin', 'alcances' => $alcances])->assertStatus(422);
        }

        /* Un dataset que existe pero el dueño no puede usar: asientos sin contabilidad, lotes sin lotes_vencimientos. */
        $this->quitar_extension($this->dueno_a, 'contabilidad');
        $this->quitar_extension($this->dueno_a, self::SLUG_LOTES);

        $r = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Asientos', 'alcances' => ['asientos']]);

        $r->assertStatus(422);
        $this->assertStringContainsString("El conjunto de datos 'asientos' no existe o no está disponible", $this->texto_de_error($r));

        $r = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Lotes', 'alcances' => ['ventas', 'lotes']]);

        $r->assertStatus(422);
        $this->assertStringContainsString("El conjunto de datos 'lotes' no existe o no está disponible", $this->texto_de_error($r));

        /* Con la extension, el mismo pedido entra. */
        $this->dar_extension($this->dueno_a, 'contabilidad');

        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Asientos', 'alcances' => ['asientos']])->assertStatus(201);

        /* Nombre vacio, ausente o de mas de 60 caracteres. */
        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => '', 'alcances' => ['ventas']])->assertStatus(422);
        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['alcances' => ['ventas']])->assertStatus(422);
        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => str_repeat('n', 61), 'alcances' => ['ventas']])->assertStatus(422);
        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => str_repeat('n', 60), 'alcances' => ['ventas']])->assertStatus(201);

        /* Ninguno de los pedidos rechazados dejo una fila: solo hay las dos claves que entraron (asientos y el nombre de 60). */
        $this->assertSame(2, DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->count());

        /* El tope: 10 claves activas por dueño. Ya hay 2; se completan 8 mas por la base. */
        for ($i = 0; $i < 8; $i++) {
            $this->crear_clave($this->dueno_a, ['ventas'], 'Relleno ' . $i);
        }

        $r = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'La once', 'alcances' => ['ventas']]);

        $r->assertStatus(422);
        $this->assertStringContainsString('Podés tener hasta 10 claves activas: revocá una para crear otra', $this->texto_de_error($r));
        $this->assertSame(10, DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->count(), 'La clave 11 no se crea.');

        /* Las revocadas no cuentan: revocar una deja crear otra. */
        $primera = DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->orderBy('id')->value('id');

        $this->como_persona($this->dueno_a)->deleteJson('api/data-api-keys/' . $primera)->assertStatus(200);

        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'La once ahora si', 'alcances' => ['ventas']])->assertStatus(201);

        /* El tope es por dueño: B crea la suya sin problema. */
        $this->como_persona($this->dueno_b)->postJson('api/data-api-keys', ['nombre' => 'De B', 'alcances' => ['ventas']])->assertStatus(201);
    }

    /**
     * El catalogo de datasets que ve la pantalla: los 11, con su descripcion y columnas, y `disponible` segun las
     * extensiones del dueño; la URL base la da la API.
     *
     * @group api_datos
     * @test
     */
    public function test_catalogo_de_datasets_y_disponibilidad()
    {
        $this->exigir_esquema();

        $this->quitar_extension($this->dueno_a, 'contabilidad');
        $this->quitar_extension($this->dueno_a, self::SLUG_LOTES);

        $r = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys/datasets');

        $r->assertStatus(200);

        $this->assertSame(url('api/datos/v1'), $r->json('base_url'), 'La API da la URL base: la SPA no la arma.');

        $por_slug = [];

        foreach ($r->json('models') as $dataset) {
            $por_slug[$dataset['slug']] = $dataset;
        }

        $this->assertEqualsCanonicalizing(self::DATASETS, array_keys($por_slug), 'El catalogo trae los 11 datasets.');

        foreach (self::DATASETS as $slug) {
            $this->assertNotEmpty($por_slug[$slug]['nombre'], $slug . ' tiene nombre.');
            $this->assertNotEmpty($por_slug[$slug]['descripcion'], $slug . ' tiene descripcion.');
            $this->assertSame(self::COLUMNAS[$slug], array_column($por_slug[$slug]['columnas'], 'nombre'), 'Columnas de ' . $slug);

            foreach ($por_slug[$slug]['columnas'] as $columna) {
                $this->assertNotEmpty($columna['tipo'], $slug . '.' . $columna['nombre'] . ' tiene tipo.');
                $this->assertNotEmpty($columna['descripcion'], $slug . '.' . $columna['nombre'] . ' tiene descripcion.');
            }
        }

        $this->assertSame('fecha', $por_slug['ventas']['filtro_fecha']);
        $this->assertSame('vencimiento', $por_slug['lotes']['filtro_fecha']);
        $this->assertNull($por_slug['stock']['filtro_fecha'], 'stock no tiene fecha.');
        $this->assertNull($por_slug['saldos']['filtro_fecha'], 'saldos no tiene fecha.');

        $this->assertFalse((bool) $por_slug['asientos']['disponible'], 'Sin contabilidad, asientos no esta disponible.');
        $this->assertFalse((bool) $por_slug['lotes']['disponible'], 'Sin lotes_vencimientos, lotes no esta disponible.');
        $this->assertTrue((bool) $por_slug['ventas']['disponible']);
        $this->assertTrue((bool) $por_slug['produccion']['disponible']);

        $this->dar_extension($this->dueno_a, 'contabilidad');
        $this->dar_extension($this->dueno_a, self::SLUG_LOTES);

        $r = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys/datasets');

        foreach ($r->json('models') as $dataset) {
            $this->assertTrue((bool) $dataset['disponible'], $dataset['slug'] . ' queda disponible con las extensiones.');
        }
    }

    /**
     * CA3 (personas): un empleado sin admin_access queda afuera de las tres operaciones; un empleado con
     * admin_access entra; un comercio sin `api_datos` queda afuera; y nada de eso crea o toca una clave.
     *
     * @group api_datos
     * @test
     */
    public function test_solo_dueno_o_admin_con_la_extension()
    {
        $this->exigir_esquema();

        $clave = $this->crear_clave($this->dueno_a, ['ventas']);

        /* Empleado sin admin_access: 403 en GET, POST y DELETE. */
        $this->como_persona($this->empleado_a)->getJson('api/data-api-keys')->assertStatus(403);
        $this->como_persona($this->empleado_a)->getJson('api/data-api-keys/datasets')->assertStatus(403);
        $this->como_persona($this->empleado_a)->postJson('api/data-api-keys', ['nombre' => 'X', 'alcances' => ['ventas']])->assertStatus(403);
        $this->como_persona($this->empleado_a)->deleteJson('api/data-api-keys/' . $clave['id'])->assertStatus(403);

        $this->assertSame(1, DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->count(), 'El empleado no creo nada.');
        $this->assertNull(DB::table('data_api_keys')->where('id', $clave['id'])->value('revoked_at'), 'El empleado no revoco nada.');

        /* Empleado con admin_access: administra las claves del comercio. */
        $this->empleado_a->admin_access = 1;
        $this->empleado_a->save();

        $r = $this->como_persona($this->empleado_a)->postJson('api/data-api-keys', ['nombre' => 'Del admin', 'alcances' => ['ventas']]);

        $r->assertStatus(201);

        $this->assertSame((int) $this->dueno_a->id, (int) DB::table('data_api_keys')->where('id', $r->json('model.id'))->value('user_id'), 'La clave es del comercio, no de la persona.');
        $this->assertSame((int) $this->empleado_a->id, (int) DB::table('data_api_keys')->where('id', $r->json('model.id'))->value('created_by_user_id'), 'Queda registrado quien la creo.');

        $this->como_persona($this->empleado_a)->getJson('api/data-api-keys')->assertStatus(200);

        /* Un comercio sin la extension: 403 aunque sea el dueño. */
        $this->quitar_extension($this->dueno_a, self::SLUG_DATOS);

        $this->como_persona($this->dueno_a)->getJson('api/data-api-keys')->assertStatus(403);
        $this->como_persona($this->dueno_a)->getJson('api/data-api-keys/datasets')->assertStatus(403);
        $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'Sin extension', 'alcances' => ['ventas']])->assertStatus(403);
        $this->como_persona($this->dueno_a)->deleteJson('api/data-api-keys/' . $clave['id'])->assertStatus(403);

        $this->assertSame(2, DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->count());
        $this->assertNull(DB::table('data_api_keys')->where('id', $clave['id'])->value('revoked_at'));
    }

    /**
     * CA3 (claves): la administracion es SOLO de la cookie del sistema. Una clave MCP no administra (403
     * `fuera_del_mcp`), una clave de la app tampoco, y una clave de datos como Bearer tampoco (401: Sanctum no la
     * conoce). Ninguna deja una fila ni revoca nada.
     *
     * @group api_datos
     * @test
     */
    public function test_ninguna_clave_administra_claves()
    {
        $this->exigir_esquema();

        $clave = $this->crear_clave($this->dueno_a, ['ventas']);
        $mcp = $this->dueno_a->createToken('mcp', ['mcp'])->plainTextToken;
        $app = $this->dueno_a->createToken('ia-app:prueba', ['ia-app'])->plainTextToken;
        $general = $this->dueno_a->createToken('general', ['*'])->plainTextToken;

        $this->sin_sesion();

        /* Clave MCP: 403 fuera_del_mcp en las cuatro rutas. */
        $r = $this->postJson('api/data-api-keys', ['nombre' => 'Por MCP', 'alcances' => ['ventas']], ['Authorization' => 'Bearer ' . $mcp]);
        $r->assertStatus(403);
        $this->assertSame('fuera_del_mcp', $r->json('code'));

        $this->sin_sesion();
        $this->getJson('api/data-api-keys', ['Authorization' => 'Bearer ' . $mcp])->assertStatus(403)->assertJsonPath('code', 'fuera_del_mcp');

        $this->sin_sesion();
        $this->deleteJson('api/data-api-keys/' . $clave['id'], [], ['Authorization' => 'Bearer ' . $mcp])->assertStatus(403)->assertJsonPath('code', 'fuera_del_mcp');

        $this->sin_sesion();
        $this->getJson('api/data-api-keys/datasets', ['Authorization' => 'Bearer ' . $mcp])->assertStatus(403)->assertJsonPath('code', 'fuera_del_mcp');

        /* Clave de la app y clave generica de Sanctum: tampoco. */
        $this->sin_sesion();
        $this->postJson('api/data-api-keys', ['nombre' => 'Por la app', 'alcances' => ['ventas']], ['Authorization' => 'Bearer ' . $app])->assertStatus(403);

        $this->sin_sesion();
        $this->postJson('api/data-api-keys', ['nombre' => 'Por token general', 'alcances' => ['ventas']], ['Authorization' => 'Bearer ' . $general])->assertStatus(403);

        /* Una clave de datos como Bearer en la administracion: 401 (Sanctum no la conoce). */
        foreach ([['GET', 'api/data-api-keys'], ['GET', 'api/data-api-keys/datasets'], ['POST', 'api/data-api-keys'], ['DELETE', 'api/data-api-keys/' . $clave['id']]] as $ruta) {
            $this->sin_sesion();

            $r = $this->json($ruta[0], $ruta[1], ['nombre' => 'Por clave de datos', 'alcances' => ['ventas']], ['Authorization' => 'Bearer ' . $clave['clave']]);

            $r->assertStatus(401);
            $this->assertNotSame(200, $r->status());
        }

        $this->assertSame(1, DB::table('data_api_keys')->where('user_id', $this->dueno_a->id)->count(), 'Ninguna de esas claves creo una clave.');
        $this->assertNull(DB::table('data_api_keys')->where('id', $clave['id'])->value('revoked_at'), 'Ninguna revoco una clave.');
    }

    /**
     * CA4: revocar corta la clave AL INSTANTE (el middleware lee la base en cada request, sin cache), deja la
     * fila con `revoked_at` y sigue en el listado marcada; otro dueño no puede revocar la clave ajena (404) y la
     * clave inexistente tambien da 404.
     *
     * @group api_datos
     * @test
     */
    public function test_revocacion_inmediata_y_de_otro_dueno_404()
    {
        $this->exigir_esquema();

        $creada = $this->como_persona($this->dueno_a)->postJson('api/data-api-keys', ['nombre' => 'A revocar', 'alcances' => ['ventas']]);

        $creada->assertStatus(201);

        $clave = $creada->json('clave');
        $id = (int) $creada->json('model.id');

        /* Andando. */
        $this->datos('ventas', [], $clave)->assertStatus(200);

        /* B intenta revocar la clave de A: 404 y la clave sigue andando. */
        $this->como_persona($this->dueno_b)->deleteJson('api/data-api-keys/' . $id)->assertStatus(404);

        $this->assertNull(DB::table('data_api_keys')->where('id', $id)->value('revoked_at'), 'B no pudo revocar la clave de A.');
        $this->datos('ventas', [], $clave)->assertStatus(200);

        /* Una clave que no existe: 404. */
        $this->como_persona($this->dueno_a)->deleteJson('api/data-api-keys/99999999')->assertStatus(404);

        /* A la revoca: la siguiente consulta con la misma clave es 401, sin esperar nada. */
        $this->como_persona($this->dueno_a)->deleteJson('api/data-api-keys/' . $id)->assertStatus(200);

        $respuesta = $this->datos('ventas', [], $clave);

        $respuesta->assertStatus(401);
        $this->assertSame('clave_invalida', $respuesta->json('code'));
        $this->assertArrayNotHasKey('filas', $respuesta->json(), 'Una clave revocada no devuelve datos.');

        $this->assertNotNull(DB::table('data_api_keys')->where('id', $id)->value('revoked_at'), 'La fila queda con revoked_at (no se borra).');

        /* La clave revocada sigue en el listado, marcada como revocada. */
        $listado = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys')->assertStatus(200)->json('models');

        $this->assertCount(1, $listado);
        $this->assertNotNull($listado[0]['revoked_at']);

        /* El listado de B no tiene ni la clave de A. */
        $this->assertSame([], $this->como_persona($this->dueno_b)->getJson('api/data-api-keys')->assertStatus(200)->json('models'));
    }
}
