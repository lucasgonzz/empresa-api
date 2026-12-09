<?php

namespace Tests\Feature\ApiDatos;

use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA12: ningun secreto sale por la API.
 *
 * El plan resuelve esto con LISTA BLANCA de columnas (nunca `select *`) y sin tocar `users`, `afip_information`
 * ni las tablas de integraciones. Este archivo lo prueba de dos maneras y las dos cuentan:
 *  1. Por el RESULTADO: se cargan valores centinela unicos en todas las columnas sensibles que el sistema guarda
 *     (claves de ARCA y de integraciones, contraseñas, tokens, CBU, SOAP crudo, claves de exportacion...) y se
 *     recorren TODAS las paginas de los 11 datasets, en JSON y en CSV: ningun centinela puede aparecer.
 *  2. Por el CODIGO: ningun archivo de la API de datos lee `users`, `afip_information`, `platform_connectors` ni las
 *     tablas de integraciones, ni usa `select *`, ni `UserHelper`, `Auth` o la sesion (el dueño sale de la clave, y
 *     nunca del `USER_ID` del .env).
 * Y se fija el CONTRATO de nombres de columna: ninguno parece un secreto, y son exactamente los del plan.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Columnas_sensibles_Test extends ApiDatosTestCase
{
    /** Nombres de columna que NO pueden existir en ningun dataset (CA12 del plan). */
    const NOMBRE_PROHIBIDO = '/pass|token|secret|clave|api_key|cbu|cae|session|request|response/i';

    /**
     * Los centinelas: valor => donde esta guardado. Cada uno es un texto unico que no puede aparecer en ninguna
     * respuesta de ningun dataset.
     *
     * @var array
     */
    protected $centinelas = [];

    /**
     * Carga los valores sensibles del dueño A (y datos "normales" en todos los datasets, para que las filas
     * existan) y arma la lista de centinelas.
     *
     * @return void
     */
    protected function cargar_secretos_en_a()
    {
        $a = $this->dueno_a;

        $this->dar_extension($a, 'contabilidad');
        $this->dar_extension($a, self::SLUG_LOTES);

        /* Datos normales en los 11 datasets. */
        $this->sembrar_escenario_completo($a, 'MARCA-A');

        /* Columnas sensibles del dueño. */
        DB::table('users')->where('id', $a->id)->update([
            'visible_password'            => 'secreto-visible-ZXC1',
            'prev_password'               => 'clave-previa-ZXC2',
            'remember_token'              => 'remember-token-ZXC3',
            'session_id'                  => 'session-id-ZXC4',
            'google_custom_search_api_key' => 'google-cse-key-ZXC5',
            'clave_eliminar_article'      => 'clave-borrar-ZXC6',
            'articles_export_key'         => 'export-key-ZXC7',
            'serper_api_key'              => 'sk-serper-x-ZXC8',
        ]);

        $hash = (string) DB::table('users')->where('id', $a->id)->value('password');

        $this->assertNotSame('', $hash, 'Precondicion: el dueño tiene un hash de contraseña.');

        $this->centinelas = [
            $hash                  => 'users.password',
            'secreto-visible-ZXC1' => 'users.visible_password',
            'clave-previa-ZXC2'    => 'users.prev_password',
            'remember-token-ZXC3'  => 'users.remember_token',
            'session-id-ZXC4'      => 'users.session_id',
            'google-cse-key-ZXC5'  => 'users.google_custom_search_api_key',
            'clave-borrar-ZXC6'    => 'users.clave_eliminar_article',
            'export-key-ZXC7'      => 'users.articles_export_key',
            'sk-serper-x-ZXC8'     => 'users.serper_api_key',
        ];

        /* Conectores de plataformas (tokens). */
        DB::table('platform_connectors')->insert([
            'user_id' => $a->id, 'access_token' => 'tok-plataforma-ZXC9', 'refresh_token' => 'refresh-plataforma-ZXC10',
            'auth_code' => 'auth-code-ZXC11', 'public_key' => 'public-key-ZXC12',
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $this->centinelas['tok-plataforma-ZXC9'] = 'platform_connectors.access_token';
        $this->centinelas['refresh-plataforma-ZXC10'] = 'platform_connectors.refresh_token';
        $this->centinelas['auth-code-ZXC11'] = 'platform_connectors.auth_code';

        /* Datos fiscales: CBU y alias. */
        DB::table('afip_information')->insert([
            'user_id' => $a->id, 'cuit' => '20-99999999-9', 'razon_social' => 'Razon fiscal secreta ZXC13', 'punto_venta' => 7,
            'cbu' => '0000003100000000000001', 'cbu_alias' => 'alias.secreto.zxc14',
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $this->centinelas['0000003100000000000001'] = 'afip_information.cbu';
        $this->centinelas['alias.secreto.zxc14'] = 'afip_information.cbu_alias';
        $this->centinelas['Razon fiscal secreta ZXC13'] = 'afip_information.razon_social';

        /* Comprobante de ARCA con el SOAP crudo y el CAE. */
        $venta = (int) DB::table('sales')->where('user_id', $a->id)->value('id');

        DB::table('sales')->where('id', $venta)->update(['observations_ocultas' => 'observacion-oculta-ZXC15', 'observations' => 'observacion-interna-ZXC16']);

        DB::table('afip_tickets')->insert([
            'sale_id' => $venta, 'cbte_letra' => 'A', 'punto_venta' => 7, 'cbte_numero' => 321, 'cae' => '74123456789012',
            'request' => '<soap>secreto</soap>', 'response' => '<soap>respuesta-secreta-ZXC17</soap>',
            'cuit_negocio' => '20999999999', 'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $this->centinelas['74123456789012'] = 'afip_tickets.cae';
        $this->centinelas['<soap>secreto</soap>'] = 'afip_tickets.request';
        $this->centinelas['respuesta-secreta-ZXC17'] = 'afip_tickets.response';
        $this->centinelas['observacion-oculta-ZXC15'] = 'sales.observations_ocultas';
        $this->centinelas['observacion-interna-ZXC16'] = 'sales.observations (no es parte del contrato)';
        $this->centinelas['20999999999'] = 'afip_tickets.cuit_negocio';

        /* Contactos del cliente: no estan en el contrato de ningun dataset. */
        DB::table('clients')->where('user_id', $a->id)->update(['email' => 'privado-ZXC18@cliente.test', 'phone' => '1155550018', 'address' => 'Calle-secreta-ZXC19 123']);

        $this->centinelas['privado-ZXC18@cliente.test'] = 'clients.email';
        $this->centinelas['1155550018'] = 'clients.phone';
        $this->centinelas['Calle-secreta-ZXC19 123'] = 'clients.address';

        DB::table('providers')->where('user_id', $a->id)->update(['email' => 'proveedor-ZXC20@proveedor.test']);

        $this->centinelas['proveedor-ZXC20@proveedor.test'] = 'providers.email';
    }

    /**
     * Falla si el texto contiene alguno de los centinelas, tal cual o con las barras escapadas como las escribe el
     * JSON (`/` -> `\/`): un hash o un SOAP con barras no puede esconderse detras del escape.
     *
     * @param string $texto
     * @param string $contexto
     * @return void
     */
    protected function assertSinSecretos($texto, $contexto)
    {
        foreach ($this->centinelas as $secreto => $origen) {
            $this->assertStringNotContainsString($secreto, $texto, $contexto . ': salio ' . $origen);
            $this->assertStringNotContainsString(str_replace('/', '\\/', $secreto), $texto, $contexto . ' (con barras escapadas): salio ' . $origen);
        }
    }

    /**
     * CA12: con todos los secretos cargados, el JSON y el CSV de los 11 datasets (TODAS las paginas) no contienen
     * ninguno; y las filas de cada dataset traen solo las columnas del contrato.
     *
     * @group api_datos
     * @test
     */
    public function test_ningun_secreto_en_ningun_dataset()
    {
        $this->exigir_esquema();

        $this->cargar_secretos_en_a();

        $clave = $this->crear_clave($this->dueno_a)['clave'];

        foreach (self::DATASETS as $dataset) {

            /* JSON: todas las paginas, de a una fila por pagina para cruzar cursores. */
            $filas = $this->todas_las_filas($dataset, $clave, ['limite' => 1]);

            $this->assertNotEmpty($filas, $dataset . ': el escenario trae filas (si no, la prueba no mide nada).');

            $crudo = json_encode($filas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $this->assertSinSecretos($crudo, $dataset . ' (JSON)');

            foreach ($filas as $fila) {
                $this->assertSame(self::COLUMNAS[$dataset], array_keys($fila), $dataset . ': cada fila trae solo las columnas del contrato, en orden.');
            }

            /* JSON de la primera pagina completa (con encabezado, columnas y links). */
            $pagina = $this->datos($dataset, [], $clave);

            $pagina->assertStatus(200);

            $this->assertSinSecretos($this->cuerpo_de($pagina), $dataset . ' (pagina JSON)');

            /* CSV completo. */
            $csv = $this->datos($dataset, ['formato' => 'csv'], $clave);

            $csv->assertStatus(200);

            $cuerpo_csv = $this->cuerpo_de($csv);

            $this->assertNotSame('', $cuerpo_csv);

            $this->assertSinSecretos($cuerpo_csv, $dataset . ' (CSV)');

            $this->assertStringNotContainsString($clave, $cuerpo_csv, $dataset . ' (CSV): la clave de acceso no se devuelve.');
        }
    }

    /**
     * CA12: ningun nombre de columna de ningun dataset parece un secreto, y todos son EXACTAMENTE los del contrato
     * v1 (tanto en cada respuesta como en el catalogo que ve la pantalla). Sumar o renombrar una columna es una
     * decision de contrato: tiene que tocar este test a conciencia.
     *
     * @group api_datos
     * @test
     */
    public function test_nombres_de_columnas()
    {
        $this->exigir_esquema();

        $this->dar_extension($this->dueno_a, 'contabilidad');
        $this->dar_extension($this->dueno_a, self::SLUG_LOTES);

        $clave = $this->crear_clave($this->dueno_a)['clave'];

        foreach (self::DATASETS as $dataset) {
            $r = $this->datos($dataset, [], $clave);

            $r->assertStatus(200);

            $nombres = array_column($r->json('columnas'), 'nombre');

            $this->assertSame(self::COLUMNAS[$dataset], $nombres, $dataset . ': las columnas del contrato v1, en su orden.');

            foreach ($r->json('columnas') as $columna) {
                $this->assertNotEmpty($columna['tipo'], $dataset . '.' . $columna['nombre'] . ' declara su tipo.');
            }

            foreach ($nombres as $nombre) {
                $this->assertDoesNotMatchRegularExpression(self::NOMBRE_PROHIBIDO, $nombre, $dataset . '.' . $nombre . ' parece un dato sensible.');
            }
        }

        /* El catalogo de la pantalla declara lo mismo. */
        $catalogo = $this->como_persona($this->dueno_a)->getJson('api/data-api-keys/datasets')->assertStatus(200);

        foreach ($catalogo->json('models') as $dataset) {
            $this->assertSame(self::COLUMNAS[$dataset['slug']], array_column($dataset['columnas'], 'nombre'), 'Catalogo: ' . $dataset['slug']);

            foreach ($dataset['columnas'] as $columna) {
                $this->assertDoesNotMatchRegularExpression(self::NOMBRE_PROHIBIDO, $columna['nombre']);
            }
        }
    }

    /**
     * CA12 (codigo): el codigo de los datasets no puede leer lo sensible. Se escanea el codigo fuente de la API de
     * datos (middleware, controladores, helpers y datasets): nada de `users`, `afip_information`,
     * `platform_connectors` ni tablas de integraciones; nada de `select *` ni de `->get()` sin limite sobre la tabla
     * que manda; y nada que lea la sesion, `Auth` o `UserHelper` (el dueño sale SOLO de la clave).
     *
     * @group api_datos
     * @test
     */
    public function test_el_codigo_de_los_datasets_no_lee_lo_sensible_ni_la_sesion()
    {
        $archivos = [
            app_path('Http/Middleware/DataApiKeyAuth.php'),
            app_path('Http/Controllers/DataApiController.php'),
        ];

        $carpeta = app_path('Http/Controllers/Helpers/data_api');

        $this->assertDirectoryExists($carpeta, 'Falta app/Http/Controllers/Helpers/data_api (el catalogo, el responder y los datasets).');

        $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($carpeta, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterador as $archivo) {
            if (substr($archivo->getFilename(), -4) === '.php') {
                $archivos[] = $archivo->getPathname();
            }
        }

        $this->assertGreaterThanOrEqual(14, count($archivos), 'Middleware + controlador + catalogo + responder + base + 11 datasets.');

        $prohibido_en_datasets = [
            "/DB::table\\(\\s*['\"]users['\"]/"              => 'lee la tabla users',
            "/['\"]users['\"]/"                              => 'nombra la tabla users',
            '/afip_information/'                             => 'lee los datos fiscales (CBU)',
            '/platform_connectors/'                          => 'lee tokens de plataformas',
            '/online_configurations/'                        => 'lee la configuracion de la tienda (tokens de pago)',
            '/whatsapp_bot_configs/'                         => 'lee las credenciales de Kapso',
            '/(?<![a-z_])payment_methods/'                   => 'lee los medios de pago (access_token)',
            '/mercado_libre_tokens|print_agents|acceso_soporte_tokens|personal_access_tokens/' => 'lee tokens',
            '/select\\s*\\*|[\'"]\\*[\'"]|\\.\\*[\'"]/i'     => 'usa select * o tabla.*',
            '/UserHelper|(?<![A-Za-z])Auth::|\\bauth\\(|\\bsession\\(|Session::|USER_ID/' => 'lee la sesion, Auth, UserHelper o USER_ID',
            '/articles_export_key|visible_password|serper_api_key|clave_eliminar_article/' => 'nombra una columna sensible',
        ];

        foreach ($archivos as $ruta) {
            $this->assertFileExists($ruta);

            $fuente = file_get_contents($ruta);

            /* Sin los comentarios: una frase de documentacion no es una lectura. */
            $codigo = preg_replace('#/\*.*?\*/#s', '', $fuente);
            $codigo = preg_replace('#^\s*//.*$#m', '', $codigo);

            foreach ($prohibido_en_datasets as $patron => $motivo) {
                $this->assertSame(0, preg_match($patron, $codigo), basename($ruta) . ' ' . $motivo . ' (patron ' . $patron . ').');
            }
        }
    }

    /**
     * Los modelos de la clave nunca serializan el hash: `token_hash` esta en `$hidden` y la fila de uso no tiene
     * ninguna columna que pueda guardar la clave.
     *
     * @group api_datos
     * @test
     */
    public function test_los_modelos_no_serializan_el_hash()
    {
        $this->exigir_esquema();

        $clave = $this->crear_clave($this->dueno_a, ['ventas']);

        $modelo = \App\Models\DataApiKey::find($clave['id']);

        $this->assertNotNull($modelo);
        $this->assertArrayNotHasKey('token_hash', $modelo->toArray(), 'toArray no incluye token_hash.');
        $this->assertStringNotContainsString(hash('sha256', $clave['clave']), $modelo->toJson(), 'toJson no incluye el hash.');
        $this->assertStringNotContainsString($clave['clave'], $modelo->toJson());
        $this->assertTrue(method_exists($modelo, 'scopeWithAll'), 'DataApiKey declara scopeWithAll.');
        $this->assertTrue(method_exists(\App\Models\DataApiRequest::class, 'scopeWithAll'), 'DataApiRequest declara scopeWithAll.');

        /* La tabla de uso no tiene ninguna columna donde guardar una clave, una URL o un header. */
        $columnas = \Illuminate\Support\Facades\Schema::getColumnListing('data_api_requests');

        foreach ($columnas as $columna) {
            $this->assertDoesNotMatchRegularExpression('/key_value|token|secret|url|query|header|clave|authorization/i', $columna, 'data_api_requests.' . $columna . ' podria guardar la clave.');
        }
    }
}
