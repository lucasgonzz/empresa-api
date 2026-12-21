<?php

namespace Tests\Feature\ApiDatos;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Http\Controllers\Helpers\asistente_ia\EsquemaDeDatosIaHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA16: la extension `api_datos`, el esquema
 * de las dos tablas nuevas, su clasificacion en los catalogos (reset, lectura y escritura del asistente de IA), las
 * rutas con sus middlewares y que un comercio SIN la extension no pague nada.
 *
 * Lo que protege este archivo: que la extension siga la regla del repo (seeder general mas standalone idempotente,
 * padron de 104); que las tablas nuevas no tengan foreign keys y lleven los indices del plan; que el reset conserve
 * las claves (son configuracion del dueño) y vacie el uso; que el asistente de IA NO pueda leer `token_hash` ni el
 * uso (`TABLAS_EXCLUIDAS`) ni escribir claves (`EXCLUIDAS`); que la ruta de datos sea solo GET y no pase por
 * `auth:sanctum`, y las de administracion si, con extension y dueño-o-admin; y que vender en un comercio sin la
 * extension no toque ni una vez las tablas `data_api_*`.
 *
 * Los tests de conteo del padron (103 a 104) se actualizan en este mismo commit: `Extenciones/2_...`,
 * `Contabilidad/18_...`, `FormulasProduccion/9_...` y `FceMipyme/8_...`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * Cambio de contrato (misión soporte-t250-m82): el padrón suma `nota_credito_proveedor_a_compra` y pasa de 108 a 109 filas.
 */
class Seeders_reset_y_catalogos_Test extends ApiDatosTestCase
{
    /** @var array Consultas capturadas por el listener. */
    protected $capturadas = [];

    /**
     * Corre un seeder por Artisan, como en produccion (`php artisan db:seed --class=...`).
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase]);
    }

    /**
     * Los indices de una tabla, agrupados por nombre, con sus columnas en orden y si son unicos.
     *
     * @param string $tabla
     * @return array  nombre => ['columnas' => [...], 'unico' => bool]
     */
    protected function indices_de($tabla)
    {
        $filas = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $tabla)
            ->orderBy('INDEX_NAME')
            ->orderBy('SEQ_IN_INDEX')
            ->get();

        $indices = [];

        foreach ($filas as $fila) {

            if (!isset($indices[$fila->INDEX_NAME])) {
                $indices[$fila->INDEX_NAME] = ['columnas' => [], 'unico' => (int) $fila->NON_UNIQUE === 0];
            }

            $indices[$fila->INDEX_NAME]['columnas'][] = $fila->COLUMN_NAME;
        }

        return $indices;
    }

    /**
     * CA16: el seeder standalone crea la extension una sola vez (dos corridas = 1 fila) con nombre, modulo y
     * descripcion; el seeder general y el padron la incluyen (104 en total, sin cambiar las 18 en desuso).
     *
     * @group api_datos
     * @test
     */
    public function test_extension_idempotente()
    {
        $this->assertStringContainsString(
            "'api_datos'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug api_datos.'
        );

        $entrada = null;
        $en_desuso = 0;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'api_datos') {
                $entrada = $fila;
            }

            if ($fila['en_desuso']) {
                $en_desuso++;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer api_datos.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion.');
        $this->assertNotEmpty($entrada['modulo'], 'La extension lleva modulo.');
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');
        $this->assertCount(109, ExtencionEmpresaDescriptionSeeder::padron(), 'El padron suma api_datos, centros_de_costo, bienes_de_uso e importaciones y multiempresa y nota_credito_proveedor_a_compra (103 a 109).');
        $this->assertSame(18, $en_desuso, 'Las 18 en desuso no cambian.');

        $this->assertTrue(class_exists(\Database\Seeders\ExtencionApiDatosSeeder::class), 'Falta el seeder standalone ExtencionApiDatosSeeder.');
        $this->assertSame('api_datos', \Database\Seeders\ExtencionApiDatosSeeder::SLUG);

        /* Precondicion armada dentro de la transaccion: una base de produccion "vieja", sin la extension. */
        ExtencionEmpresa::where('slug', 'api_datos')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'api_datos')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionApiDatosSeeder');
        $this->sembrar('ExtencionApiDatosSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'api_datos')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertSame('Acceso a datos para tableros', $extensiones[0]->name);
        $this->assertNotEmpty($extensiones[0]->modulo, 'La extension lleva modulo en la base.');
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $extensiones[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA16: `data_api_keys` es configuracion del dueño (el reset la CONSERVA, igual que `print_agents`) y
     * `data_api_requests` es dato de negocio (el reset la VACIA); cada tabla esta en UNA sola lista.
     *
     * @group api_datos
     * @test
     */
    public function test_el_reset_conserva_las_claves_y_vacia_el_uso()
    {
        $this->exigir_esquema();

        $this->assertContains('data_api_keys', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION, 'Las claves se conservan en el reset.');
        $this->assertNotContains('data_api_keys', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
        $this->assertNotContains('data_api_keys', CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);

        $this->assertContains('data_api_requests', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'El registro de uso se vacia en el reset.');
        $this->assertNotContains('data_api_requests', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
        $this->assertNotContains('data_api_requests', CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
    }

    /**
     * CA16: el asistente de IA no puede ESCRIBIR claves (`EXCLUIDAS` del catalogo de escritura, con motivo, y la
     * guarda de rutas sin revisar en verde) ni LEER las dos tablas (`TABLAS_EXCLUIDAS` del esquema de lectura: sin
     * eso el asistente podria consultar `token_hash` y el uso).
     *
     * @group api_datos
     * @test
     */
    public function test_el_asistente_de_ia_no_lee_ni_escribe_las_tablas_nuevas()
    {
        $this->exigir_esquema();

        $this->assertArrayHasKey('data_api_keys', CatalogoIa::EXCLUIDAS, 'data_api_keys tiene que estar en EXCLUIDAS de escritura.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['data_api_keys'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('data_api_keys'), 'El asistente no crea claves de acceso a datos.');
        $this->assertArrayNotHasKey('data_api_keys', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar (la de claves esta excluida con su motivo).');

        foreach (['data_api_keys', 'data_api_requests'] as $tabla) {
            $this->assertArrayHasKey($tabla, EsquemaDeDatosIaHelper::TABLAS_EXCLUIDAS, $tabla . ' tiene que estar en TABLAS_EXCLUIDAS de lectura.');
            $this->assertNotEmpty(EsquemaDeDatosIaHelper::TABLAS_EXCLUIDAS[$tabla], 'La exclusion de ' . $tabla . ' lleva su motivo.');
        }

        EsquemaDeDatosIaHelper::olvidar();

        $entidades = EsquemaDeDatosIaHelper::entidades();

        $this->assertArrayNotHasKey('data_api_keys', $entidades, 'La IA no puede consultar las claves (token_hash).');
        $this->assertArrayNotHasKey('data_api_requests', $entidades, 'La IA no puede consultar el registro de uso.');
        $this->assertFalse(EsquemaDeDatosIaHelper::existe('data_api_keys'));
        $this->assertFalse(EsquemaDeDatosIaHelper::existe('data_api_requests'));
    }

    /**
     * Esquema de las tablas nuevas (PLAN §3): columnas con sus longitudes acotadas, indices de nombre corto con las
     * columnas del plan, un unico unique de UNA columna (el hash), sin foreign keys y modelos con `scopeWithAll`.
     *
     * @group api_datos
     * @test
     */
    public function test_esquema_de_las_tablas_nuevas()
    {
        $this->exigir_esquema();

        $base = DB::connection()->getDatabaseName();

        $tipos = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['data_api_keys', 'data_api_requests'])
            ->get()
            ->mapWithKeys(function ($columna) {
                return [$columna->TABLE_NAME . '.' . $columna->COLUMN_NAME => strtolower($columna->COLUMN_TYPE)];
            })
            ->all();

        $this->assertSame('char(64)', $tipos['data_api_keys.token_hash'], 'sha256 en hexa: char(64).');
        $this->assertSame('varchar(60)', $tipos['data_api_keys.name']);
        $this->assertSame('varchar(12)', $tipos['data_api_keys.token_prefix']);
        $this->assertSame('varchar(45)', $tipos['data_api_keys.last_used_ip'], 'Cabe una IPv6.');
        $this->assertSame('varchar(45)', $tipos['data_api_requests.ip']);
        $this->assertSame('varchar(40)', $tipos['data_api_requests.dataset']);
        $this->assertSame('varchar(4)', $tipos['data_api_requests.format']);

        $claves = $this->indices_de('data_api_keys');

        $this->assertArrayHasKey('dak_hash_uq', $claves, 'Unique del hash.');
        $this->assertSame(['token_hash'], $claves['dak_hash_uq']['columnas'], 'El unique es de UNA sola columna.');
        $this->assertTrue($claves['dak_hash_uq']['unico'], 'Es unique de verdad.');
        $this->assertArrayHasKey('dak_user_idx', $claves, 'Indice por dueño.');
        $this->assertSame(['user_id'], $claves['dak_user_idx']['columnas']);

        $uso = $this->indices_de('data_api_requests');

        $this->assertArrayHasKey('dar_key_created_idx', $uso);
        $this->assertSame(['data_api_key_id', 'created_at'], $uso['dar_key_created_idx']['columnas']);
        $this->assertArrayHasKey('dar_user_created_idx', $uso);
        $this->assertSame(['user_id', 'created_at'], $uso['dar_user_created_idx']['columnas']);

        /* Sin foreign keys en la base ni en el codigo de las migraciones. */
        $this->assertSame(0, DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['data_api_keys', 'data_api_requests'])
            ->count(), 'Las tablas no llevan foreign keys.');

        foreach (['2026_12_07_100000_create_data_api_keys_table.php', '2026_12_07_100100_create_data_api_requests_table.php', '2026_12_07_100200_add_data_api_indexes.php'] as $archivo) {

            $ruta = database_path('migrations/' . $archivo);

            $this->assertFileExists($ruta);

            $this->assertDoesNotMatchRegularExpression('/->foreign\(|foreignId|constrained\(|->references\(/', file_get_contents($ruta), $archivo . ' no usa claves foraneas.');
        }

        $this->assertTrue(method_exists(\App\Models\DataApiKey::class, 'scopeWithAll'), 'DataApiKey declara scopeWithAll.');
        $this->assertTrue(method_exists(\App\Models\DataApiRequest::class, 'scopeWithAll'), 'DataApiRequest declara scopeWithAll.');

        $this->assertArrayHasKey('datos.api.clave', app('router')->getMiddleware(), 'El alias del middleware esta en el Kernel.');
        $this->assertSame(\App\Http\Middleware\DataApiKeyAuth::class, app('router')->getMiddleware()['datos.api.clave']);
    }

    /**
     * Rutas: la de datos es SOLO GET, sin `auth:sanctum` (la clave no es una sesion) y con el middleware de clave;
     * las de administracion estan dentro de `auth:sanctum`, con la extension `api_datos` y dueño-o-administrador, y
     * no hay ninguna ruta que edite una clave (solo crear, listar y revocar).
     *
     * @group api_datos
     * @test
     */
    public function test_rutas_y_middlewares()
    {
        $datos = [];
        $administracion = [];

        foreach (Route::getRoutes() as $ruta) {

            if (strpos($ruta->uri(), 'api/datos/') === 0 || $ruta->uri() === 'api/datos') {
                $datos[] = $ruta;
            }

            if (strpos($ruta->uri(), 'api/data-api-keys') === 0) {
                $administracion[] = $ruta;
            }
        }

        $this->assertCount(1, $datos, 'Una sola ruta de datos: api/datos/v1/{dataset}.');
        $this->assertSame('api/datos/v1/{dataset}', $datos[0]->uri());

        $metodos = array_values(array_diff($datos[0]->methods(), ['HEAD']));

        $this->assertSame(['GET'], $metodos, 'La ruta de datos es de solo lectura.');

        $middleware = $datos[0]->gatherMiddleware();

        $this->assertContains('datos.api.clave', $middleware, 'La ruta de datos pasa por el middleware de la clave.');
        $this->assertNotContains('auth:sanctum', $middleware, 'La clave de datos no es una sesion de Sanctum.');
        $this->assertNotContains('check_extencion_empresa:api_datos', $middleware, 'La extension se mira con el dueño de la clave dentro del middleware, no con UserHelper.');
        $this->assertContains('api', $middleware, 'Pasa por el grupo api (la frontera de tokens de Sanctum corre antes).');

        /* Administracion. */
        $esperadas = [
            'GET api/data-api-keys', 'GET api/data-api-keys/datasets', 'POST api/data-api-keys', 'DELETE api/data-api-keys/{id}',
        ];

        $reales = [];

        foreach ($administracion as $ruta) {
            foreach (array_diff($ruta->methods(), ['HEAD']) as $metodo) {
                $reales[] = $metodo . ' ' . $ruta->uri();
            }

            $gather = $ruta->gatherMiddleware();

            $this->assertContains('auth:sanctum', $gather, $ruta->uri() . ' va dentro de auth:sanctum (cookie del sistema).');
            $this->assertContains('check_extencion_empresa:api_datos', $gather, $ruta->uri() . ' exige la extension api_datos.');
            $this->assertContains('solo_el_dueno_ia', $gather, $ruta->uri() . ' es solo del dueño o de un administrador.');
            $this->assertNotContains('datos.api.clave', $gather, $ruta->uri() . ' no se administra con una clave de datos.');
        }

        sort($esperadas);
        sort($reales);

        $this->assertSame($esperadas, $reales, 'Solo listar, ver el catalogo, crear y revocar: no hay ruta para editar una clave.');
    }

    /**
     * CA16: un comercio SIN la extension no paga nada: guardar una venta (POST api/sale) no ejecuta ni una SQL sobre
     * las tablas `data_api_*`. (Precondicion de esquema: las tablas existen, si no la ausencia no probaria nada.)
     *
     * @group api_datos
     * @test
     */
    public function test_sin_extension_no_ejecuta_sql_sobre_data_api()
    {
        $this->exigir_esquema();

        $dueno = $this->usuario();

        $this->quitar_extension($dueno, self::SLUG_DATOS);

        $this->assertSame(0, $dueno->extencions()->where('slug', self::SLUG_DATOS)->count(), 'Precondicion: el comercio no tiene api_datos.');

        $this->como_persona($dueno);

        $articulo = $this->articulo_con_costo('zz Articulo sin api datos', 100);

        $this->capturadas = [];

        DB::listen(function ($consulta) {
            $this->capturadas[] = $consulta->sql;
        });

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 150);

        $this->assertNotNull($venta->id, 'Precondicion: la venta se guardo.');
        $this->assertGreaterThan(20, count($this->capturadas), 'Precondicion: el listener vio las consultas del guardado de la venta.');

        foreach ($this->capturadas as $sql) {
            $this->assertSame(0, preg_match('/data_api_/i', $sql), 'Un comercio sin api_datos no toca las tablas de la API de datos: ' . $sql);
        }
    }
}
