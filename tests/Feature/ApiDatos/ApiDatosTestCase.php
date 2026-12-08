<?php

namespace Tests\Feature\ApiDatos;

use App\Models\ExtencionEmpresa;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\ContabilidadTestCase;

/**
 * Base comun de los tests de "Acceso a datos para tableros externos" (mision api-datos-tableros, f2).
 *
 * Extiende `ContabilidadTestCase` (que a su vez extiende `Tests\EmpresaTestCase`) por UNA razon: el dataset
 * `asientos` se mide con el generador REAL de contabilidad (b1), que solo se arma sobre el fixture de
 * testing. Todo lo demas usa dos dueños propios (A y B, los dos `owner_id` null) creados en cada test, con
 * datos insertados por query builder: asi los conteos son exactos y no dependen de lo que traiga el fixture.
 *
 * REGLAS DE ESTA BASE
 *  - `EmpresaTestCase::setUp()` deja autenticado por sesion (`actingAs web`) al dueño del fixture. Un
 *    request con clave de datos NUNCA se manda con esa sesion encima: `sin_sesion()` suelta los guards antes de
 *    cada request de clave (si no, el "no entra" de los tests de seguridad pasaria por el motivo equivocado, o un
 *    "si entra" pasaria por la sesion y no por la clave). Los requests de administracion de claves (cookie del
 *    sistema) se hacen con `como_dueño()`, que vuelve a autenticar al dueño pedido.
 *  - El reloj NO se congela (se descongela despues del setUp de contabilidad): los datasets calculan contra la
 *    fecha real ("dias_para_vencer") y el limitador de tasa tambien. El test de asientos lo congela por su cuenta.
 *  - Una clave de prueba se crea por query builder (`crear_clave`), con el mismo formato y el mismo hash que debe
 *    producir la API (`ccd_` + 48 caracteres, sha256). Los tests de CA1-CA4 usan la API de administracion de verdad.
 *  - Cada test que necesita las tablas nuevas llama a `exigir_esquema()`: si falta la migracion, falla con un
 *    mensaje que lo dice (y no con un error de SQL que se confunde con otra cosa).
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define todas las claves JSON; esto es lo que se asume)
 *  - Errores: JSON `{code, message}` con el `code` del plan (`clave_invalida`, `fuera_de_alcance`, ...).
 *  - `GET api/data-api-keys`           -> `models`: claves con id, name, token_prefix, scopes (arreglo), revoked_at,
 *    created_at, ultimo_uso_at, ultimo_uso_ip, consultas_30_dias, filas_30_dias. Nunca `token_hash` ni `clave`.
 *  - `GET api/data-api-keys/datasets`  -> `base_url` y `models`: UN item por cada dataset de la plataforma (los 11),
 *    con slug, nombre, descripcion, columnas [{nombre,tipo,descripcion}], filtro_fecha (columna o null) y
 *    `disponible` (bool: falso si el dueño no tiene la extension que el dataset requiere).
 *  - `POST api/data-api-keys` {nombre, alcances[]} -> 201 {model, clave}; `DELETE api/data-api-keys/{id}` -> 200.
 *  - `GET api/datos/v1/{dataset}` -> {dataset, version, filtro_fecha, columnas[{nombre,tipo}], filas[], cantidad,
 *    siguiente, siguiente_url}.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class ApiDatosTestCase extends ContabilidadTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG_DATOS = 'api_datos';

    /** Slug de la extension de lotes (dataset `lotes`). */
    const SLUG_LOTES = 'lotes_vencimientos';

    /** Los 11 datasets del contrato v1, en el orden del plan (§2.3). */
    const DATASETS = [
        'ventas', 'ventas_renglones', 'compras', 'compras_renglones', 'stock', 'lotes',
        'cuentas_corrientes', 'saldos', 'tesoreria', 'asientos', 'produccion',
    ];

    /**
     * Columnas EXACTAS de cada dataset, en el orden del contrato (§2.3 del plan). Es el contrato que ve el usuario
     * de Power BI: renombrar o sacar una columna rompe tableros de clientes; sumar una al final es compatible pero
     * tiene que tocar este test a conciencia.
     */
    const COLUMNAS = [
        'ventas' => [
            'venta_id', 'numero', 'fecha', 'cliente_id', 'cliente', 'cliente_cuit', 'empleado_id', 'vendedor_id',
            'moneda_id', 'cotizacion_dolar', 'subtotal', 'descuento_porcentaje', 'total', 'costo_total', 'ganancia',
            'total_facturado', 'terminada', 'comprobante_letra', 'punto_venta', 'comprobante_numero',
        ],
        'ventas_renglones' => [
            'renglon_id', 'venta_id', 'fecha', 'cliente_id', 'tipo', 'item_id', 'codigo', 'nombre', 'cantidad',
            'devuelto', 'precio_unitario', 'descuento_porcentaje', 'costo_unitario', 'importe',
        ],
        'compras' => [
            'compra_id', 'numero', 'fecha', 'proveedor_id', 'proveedor', 'estado_id', 'moneda_id', 'subtotal',
            'total_iva', 'descuento', 'total', 'comprobante_numero', 'comprobante_fecha',
        ],
        'compras_renglones' => [
            'renglon_id', 'compra_id', 'fecha', 'proveedor_id', 'articulo_id', 'codigo', 'nombre', 'cantidad',
            'cantidad_pedida', 'recibida', 'costo_unitario', 'descuento_porcentaje', 'iva_id', 'lote',
            'lote_vencimiento',
        ],
        'stock' => [
            'fila_id', 'articulo_id', 'codigo', 'nombre', 'deposito_id', 'deposito', 'cantidad', 'stock_minimo',
            'stock_maximo', 'costo', 'precio_final', 'valorizado_costo',
        ],
        'lotes' => [
            'fila_id', 'lote_id', 'articulo_id', 'codigo_articulo', 'articulo', 'lote', 'vencimiento',
            'fecha_produccion', 'dias_para_vencer', 'deposito_id', 'deposito', 'cantidad', 'costo', 'proveedor_id',
            'sin_identificar',
        ],
        'cuentas_corrientes' => [
            'movimiento_id', 'fecha', 'tipo_cuenta', 'cliente_id', 'proveedor_id', 'nombre', 'detalle', 'debe',
            'haber', 'saldo', 'estado', 'moneda_id', 'venta_id', 'compra_id', 'numero_recibo',
        ],
        'saldos' => ['cuenta_id', 'tipo', 'entidad_id', 'nombre', 'moneda_id', 'saldo'],
        'tesoreria' => [
            'movimiento_id', 'fecha', 'caja_id', 'caja', 'moneda_id', 'concepto_id', 'concepto', 'ingreso', 'egreso',
            'saldo', 'venta_id', 'gasto_id', 'movimiento_cc_id',
        ],
        'asientos' => [
            'linea_id', 'asiento_id', 'numero', 'fecha', 'descripcion', 'estado', 'manual', 'origen_tipo',
            'origen_id', 'cuenta_id', 'cuenta_codigo', 'cuenta_nombre', 'cuenta_tipo', 'debe', 'haber', 'moneda_id',
            'cotizacion', 'importe_moneda', 'detalle',
        ],
        'produccion' => [
            'orden_id', 'numero', 'es_orden_de_produccion', 'fecha_produccion', 'articulo_id', 'articulo',
            'receta_id', 'estado_id', 'estado', 'cantidad_planificada', 'cantidad_obtenida', 'lote', 'vencimiento',
            'costo_materiales', 'costo_total', 'costo_unitario', 'deposito_id', 'cancelada_at',
        ],
    ];

    /**
     * Columna por la que cada dataset se compara entre dueños (identifica "de quien es" cada fila) y que no depende
     * de decisiones de formato del plan (ids numericos de la tabla que manda).
     */
    const COLUMNA_DE_IDENTIDAD = [
        'ventas'             => 'venta_id',
        'ventas_renglones'   => 'venta_id',
        'compras'            => 'compra_id',
        'compras_renglones'  => 'compra_id',
        'stock'              => 'articulo_id',
        'lotes'              => 'lote_id',
        'cuentas_corrientes' => 'movimiento_id',
        'saldos'             => 'cuenta_id',
        'tesoreria'          => 'movimiento_id',
        'asientos'           => 'asiento_id',
        'produccion'         => 'orden_id',
    ];

    /** @var \App\Models\User Dueño A: el de las claves de la prueba. Tiene `api_datos`. */
    protected $dueno_a;

    /** @var \App\Models\User Dueño B: otro comercio en la misma base, con datos propios. Tiene `api_datos`. */
    protected $dueno_b;

    /** @var \App\Models\User Empleado de A sin `admin_access`. */
    protected $empleado_a;

    /**
     * setUp: descongela el reloj que fija contabilidad, crea los dueños A y B (con la extension) y el empleado de A,
     * y suelta la sesion del fixture para que ningun request de clave la herede.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(null);

        $this->dueno_a = $this->crear_dueno('A');
        $this->dueno_b = $this->crear_dueno('B');

        $this->dar_extension($this->dueno_a, self::SLUG_DATOS);
        $this->dar_extension($this->dueno_b, self::SLUG_DATOS);

        $this->empleado_a = User::create([
            'name'         => 'Empleado de A',
            'email'        => 'datos-empleado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->dueno_a->id,
            'admin_access' => 0,
        ]);

        $this->sin_sesion();
    }

    // ------------------------------------------------------------------------------------------
    // Dueños, extensiones y sesion
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un dueño (`owner_id` null) con nombre y mail unicos.
     *
     * @param string $etiqueta  'A', 'B'... para reconocerlo en los mensajes.
     * @return \App\Models\User
     */
    protected function crear_dueno($etiqueta)
    {
        return User::create([
            'name'         => 'Dueño ' . $etiqueta,
            'company_name' => 'Comercio ' . $etiqueta . ' ' . uniqid(),
            'email'        => 'datos-' . strtolower($etiqueta) . '-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /**
     * Le da una extension a un dueño (la crea en el catalogo si falta) y limpia el gate de contabilidad.
     *
     * @param \App\Models\User $dueno
     * @param string $slug
     * @return void
     */
    protected function dar_extension($dueno, $slug)
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => 'Extension ' . $slug]);
        }

        $dueno->extencions()->syncWithoutDetaching([$extension->id]);
        $dueno->load('extencions');

        $this->olvidar_el_gate();
    }

    /**
     * Le saca una extension a un dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $slug
     * @return void
     */
    protected function quitar_extension($dueno, $slug)
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first();

        if (!is_null($extension)) {
            $dueno->extencions()->detach($extension->id);
        }

        $dueno->load('extencions');

        $this->olvidar_el_gate();
    }

    /**
     * Suelta los guards de autenticacion: el proximo request no trae sesion ni usuario heredado.
     *
     * @return void
     */
    protected function sin_sesion()
    {
        $this->app['auth']->forgetGuards();
    }

    /**
     * Autentica por la cookie del sistema a una persona (dueño o empleado) soltando antes cualquier otra.
     *
     * @param \App\Models\User $persona
     * @return $this
     */
    protected function como_persona($persona)
    {
        $this->sin_sesion();

        return $this->actingAs($persona, 'web');
    }

    // ------------------------------------------------------------------------------------------
    // Esquema y claves
    // ------------------------------------------------------------------------------------------

    /**
     * Falla con un mensaje claro si la migracion de la mision no esta aplicada (tablas y columnas del plan §3).
     *
     * @return void
     */
    protected function exigir_esquema()
    {
        $this->assertTrue(Schema::hasTable('data_api_keys'), 'Falta la tabla data_api_keys (migracion create_data_api_keys_table).');
        $this->assertTrue(Schema::hasTable('data_api_requests'), 'Falta la tabla data_api_requests (migracion create_data_api_requests_table).');

        $this->assertTrue(Schema::hasColumns('data_api_keys', [
            'id', 'user_id', 'created_by_user_id', 'name', 'token_hash', 'token_prefix', 'scopes', 'last_used_at',
            'last_used_ip', 'revoked_at', 'created_at', 'updated_at',
        ]), 'data_api_keys no tiene las columnas del plan.');

        $this->assertTrue(Schema::hasColumns('data_api_requests', [
            'id', 'user_id', 'data_api_key_id', 'dataset', 'format', 'rows', 'status', 'ip', 'duration_ms', 'created_at',
        ]), 'data_api_requests no tiene las columnas del plan.');
    }

    /**
     * Crea una clave de datos por query builder, con el formato y el hash del contrato (`ccd_` + 48 aleatorios,
     * sha256), y devuelve la clave en claro (que en produccion solo se ve una vez).
     *
     * @param \App\Models\User $dueno
     * @param array $alcances  Slugs de datasets. Por defecto, los 11.
     * @param string $nombre
     * @return array  ['id' => int, 'clave' => string].
     */
    protected function crear_clave($dueno, array $alcances = null, $nombre = 'Tablero de prueba')
    {
        $this->exigir_esquema();

        $alcances = is_null($alcances) ? self::DATASETS : $alcances;

        $clave = 'ccd_' . Str::random(48);

        $id = DB::table('data_api_keys')->insertGetId([
            'user_id'            => $dueno->id,
            'created_by_user_id' => $dueno->id,
            'name'               => $nombre,
            'token_hash'         => hash('sha256', $clave),
            'token_prefix'       => substr($clave, 0, 10),
            'scopes'             => json_encode(array_values($alcances)),
            'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
            'updated_at'         => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        return ['id' => (int) $id, 'clave' => $clave];
    }

    /**
     * Revoca una clave por query builder (lo mismo que hace `DELETE api/data-api-keys/{id}`).
     *
     * @param int $id
     * @return void
     */
    protected function revocar_clave($id)
    {
        DB::table('data_api_keys')->where('id', $id)->update(['revoked_at' => Carbon::now()->format('Y-m-d H:i:s')]);
    }

    // ------------------------------------------------------------------------------------------
    // Requests al endpoint de datos
    // ------------------------------------------------------------------------------------------

    /**
     * GET api/datos/v1/{dataset} con la clave por `Authorization: Bearer`, sin sesion.
     *
     * @param string $dataset
     * @param array $query  Parametros de la query (desde, hasta, limite, despues_de, formato...).
     * @param string|null $clave  null = sin clave.
     * @param array $headers  Headers extra (pisan a los de siempre).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function datos($dataset, array $query = [], $clave = null, array $headers = [])
    {
        $this->sin_sesion();

        $cabeceras = $headers;

        if (!is_null($clave) && !isset($cabeceras['Authorization'])) {
            $cabeceras['Authorization'] = 'Bearer ' . $clave;
        }

        return $this->get($this->url_de_datos($dataset, $query), $cabeceras);
    }

    /**
     * La URL relativa de un dataset con su query.
     *
     * @param string $dataset
     * @param array $query
     * @return string
     */
    protected function url_de_datos($dataset, array $query = [])
    {
        return 'api/datos/v1/' . $dataset . (count($query) ? '?' . http_build_query($query) : '');
    }

    /**
     * El cuerpo de una respuesta aunque sea un StreamedResponse (el CSV se arma por bloques).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return string
     */
    protected function cuerpo_de($respuesta)
    {
        $base = $respuesta->baseResponse;

        if ($base instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            return $respuesta->streamedContent();
        }

        return (string) $respuesta->getContent();
    }

    /**
     * Pide TODAS las paginas JSON de un dataset siguiendo `siguiente` y devuelve las filas juntas.
     *
     * @param string $dataset
     * @param string $clave
     * @param array $query  Filtros que se repiten en cada pagina.
     * @return array  Filas (arreglos asociativos).
     */
    protected function todas_las_filas($dataset, $clave, array $query = [])
    {
        $filas = [];
        $cursor = null;
        $vueltas = 0;

        do {
            $parametros = $query;

            if (!is_null($cursor)) {
                $parametros['despues_de'] = $cursor;
            }

            $respuesta = $this->datos($dataset, $parametros, $clave);
            $respuesta->assertStatus(200);

            $pagina = $respuesta->json();

            foreach ($pagina['filas'] as $fila) {
                $filas[] = $fila;
            }

            $cursor = $pagina['siguiente'];
            $vueltas++;

            $this->assertLessThan(200, $vueltas, 'La paginacion de ' . $dataset . ' no termina: el cursor no avanza.');
        } while (!is_null($cursor));

        return $filas;
    }

    /**
     * Valores de una columna de un conjunto de filas, sin repetidos y como strings.
     *
     * @param array $filas
     * @param string $columna
     * @return array
     */
    protected function valores_de($filas, $columna)
    {
        $valores = [];

        foreach ($filas as $fila) {
            $valores[(string) $fila[$columna]] = true;
        }

        return array_map('strval', array_keys($valores));
    }

    /**
     * Parsea un CSV RFC 4180 (con comillas y saltos de linea embebidos) a un arreglo de arreglos.
     *
     * @param string $texto
     * @return array  Cada elemento es una fila (arreglo de strings); la 0 es el encabezado.
     */
    protected function parsear_csv($texto)
    {
        $lector = fopen('php://memory', 'r+');
        fwrite($lector, $texto);
        rewind($lector);

        $filas = [];

        while (($fila = fgetcsv($lector, 0, ',', '"', '')) !== false) {

            // Una linea vacia final no es una fila.
            if ($fila === [null]) {
                continue;
            }

            $filas[] = $fila;
        }

        fclose($lector);

        return $filas;
    }

    /**
     * El texto de un error (message + errors) para buscar frases sin depender de la forma del JSON ni del
     * escape de unicode.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @return string
     */
    protected function texto_de_error($respuesta)
    {
        return json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ------------------------------------------------------------------------------------------
    // Datos de prueba por query builder (siempre con el user_id del DUEÑO)
    // ------------------------------------------------------------------------------------------

    /**
     * Fecha y hora actuales como la guarda MySQL.
     *
     * @return string
     */
    protected function ahora()
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    /**
     * Cliente del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre
     * @param string|null $cuit
     * @param array $extra  Columnas extra (email, phone...).
     * @return int  id
     */
    protected function nuevo_cliente($dueno, $nombre, $cuit = null, array $extra = [])
    {
        return (int) DB::table('clients')->insertGetId(array_merge([
            'name'       => $nombre,
            'cuit'       => $cuit,
            'user_id'    => $dueno->id,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ], $extra));
    }

    /**
     * Proveedor del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre
     * @param array $extra
     * @return int  id
     */
    protected function nuevo_proveedor($dueno, $nombre, array $extra = [])
    {
        return (int) DB::table('providers')->insertGetId(array_merge([
            'name'       => $nombre,
            'user_id'    => $dueno->id,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ], $extra));
    }

    /**
     * Articulo del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre
     * @param array $extra  Pisa los defaults (cost, stock, bar_code, final_price...).
     * @return int  id
     */
    protected function nuevo_articulo($dueno, $nombre, array $extra = [])
    {
        return (int) DB::table('articles')->insertGetId(array_merge([
            'name'        => $nombre,
            'bar_code'    => 'COD-' . strtoupper(substr(md5($nombre . uniqid()), 0, 8)),
            'cost'        => 100,
            'final_price' => 150,
            'stock'       => 0,
            'user_id'     => $dueno->id,
            'created_at'  => $this->ahora(),
            'updated_at'  => $this->ahora(),
        ], $extra));
    }

    /**
     * Deposito (sucursal) del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre  Va a `addresses.street`.
     * @return int  id
     */
    protected function nuevo_deposito($dueno, $nombre)
    {
        return (int) DB::table('addresses')->insertGetId([
            'street'     => $nombre,
            'user_id'    => $dueno->id,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ]);
    }

    /**
     * Venta del dueño (sin renglones).
     *
     * @param \App\Models\User $dueno
     * @param string $fecha  'Y-m-d H:i:s' de `created_at`.
     * @param array $extra  Pisa los defaults (client_id, total, num...).
     * @return int  id
     */
    protected function nueva_venta($dueno, $fecha, array $extra = [])
    {
        return (int) DB::table('sales')->insertGetId(array_merge([
            'user_id'    => $dueno->id,
            'num'        => (int) DB::table('sales')->where('user_id', $dueno->id)->max('num') + 1,
            'total'      => 1000,
            'sub_total'  => 1000,
            'terminada'  => 1,
            'created_at' => $fecha,
            'updated_at' => $fecha,
        ], $extra));
    }

    /**
     * Renglon de articulo de una venta.
     *
     * @param int $venta_id
     * @param int $articulo_id
     * @param float $cantidad
     * @param float $precio
     * @param array $extra  discount, cost, returned_amount, name...
     * @return int  id de `article_sale`
     */
    protected function renglon_de_articulo($venta_id, $articulo_id, $cantidad, $precio, array $extra = [])
    {
        return (int) DB::table('article_sale')->insertGetId(array_merge([
            'sale_id'    => $venta_id,
            'article_id' => $articulo_id,
            'amount'     => $cantidad,
            'price'      => $precio,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ], $extra));
    }

    /**
     * Compra (pedido a proveedor) del dueño.
     *
     * @param \App\Models\User $dueno
     * @param int $proveedor_id
     * @param string $fecha
     * @param array $extra
     * @return int  id
     */
    protected function nueva_compra($dueno, $proveedor_id, $fecha, array $extra = [])
    {
        return (int) DB::table('provider_orders')->insertGetId(array_merge([
            'user_id'     => $dueno->id,
            'provider_id' => $proveedor_id,
            'num'         => (int) DB::table('provider_orders')->where('user_id', $dueno->id)->max('num') + 1,
            'total'       => 1000,
            'created_at'  => $fecha,
            'updated_at'  => $fecha,
        ], $extra));
    }

    /**
     * Caja del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre
     * @return int  id
     */
    protected function nueva_caja($dueno, $nombre)
    {
        return (int) DB::table('cajas')->insertGetId([
            'name'       => $nombre,
            'num'        => (int) DB::table('cajas')->where('user_id', $dueno->id)->max('num') + 1,
            'user_id'    => $dueno->id,
            'moneda_id'  => 1,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ]);
    }

    /**
     * Movimiento de una caja.
     *
     * @param int $caja_id
     * @param int $concepto_id
     * @param float $ingreso
     * @param float $egreso
     * @param string $fecha
     * @return int  id
     */
    protected function nuevo_movimiento_de_caja($caja_id, $concepto_id, $ingreso, $egreso, $fecha)
    {
        return (int) DB::table('movimiento_cajas')->insertGetId([
            'caja_id'                   => $caja_id,
            'apertura_caja_id'          => 0,
            'concepto_movimiento_caja_id' => $concepto_id,
            'ingreso'                   => $ingreso,
            'egreso'                    => $egreso,
            'saldo'                     => $ingreso - $egreso,
            'created_at'                => $fecha,
            'updated_at'                => $fecha,
        ]);
    }

    /**
     * Concepto de movimiento de caja del dueño.
     *
     * @param \App\Models\User $dueno
     * @param string $nombre
     * @return int  id
     */
    protected function nuevo_concepto_de_caja($dueno, $nombre)
    {
        return (int) DB::table('concepto_movimiento_cajas')->insertGetId([
            'name'       => $nombre,
            'user_id'    => $dueno->id,
            'created_at' => $this->ahora(),
            'updated_at' => $this->ahora(),
        ]);
    }

    /**
     * Inserta `$cantidad` ventas del dueño de a bloques (para las pruebas de volumen), una por minuto desde
     * `$desde`, y devuelve sus ids en orden.
     *
     * @param \App\Models\User $dueno
     * @param int $cantidad
     * @param string $desde  'Y-m-d H:i:s' de la primera.
     * @param array $extra  Columnas comunes a todas.
     * @return array  ids ascendentes.
     */
    protected function ventas_en_lote($dueno, $cantidad, $desde = '2026-10-01 08:00:00', array $extra = [])
    {
        $inicio = Carbon::parse($desde);
        $filas = [];

        for ($i = 0; $i < $cantidad; $i++) {
            $fecha = $inicio->copy()->addMinutes($i)->format('Y-m-d H:i:s');

            $filas[] = array_merge([
                'user_id'    => $dueno->id,
                'num'        => $i + 1,
                'total'      => 1000 + $i,
                'sub_total'  => 1000 + $i,
                'terminada'  => 1,
                'created_at' => $fecha,
                'updated_at' => $fecha,
            ], $extra);
        }

        foreach (array_chunk($filas, 500) as $bloque) {
            DB::table('sales')->insert($bloque);
        }

        return DB::table('sales')->where('user_id', $dueno->id)->orderBy('id')->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /**
     * Un renglon de articulo por venta, para todas las ventas dadas (volumen).
     *
     * @param array $venta_ids
     * @param int $articulo_id
     * @return void
     */
    protected function un_renglon_por_venta(array $venta_ids, $articulo_id)
    {
        $filas = [];

        foreach ($venta_ids as $venta_id) {
            $filas[] = [
                'sale_id'    => $venta_id,
                'article_id' => $articulo_id,
                'amount'     => 1,
                'price'      => 100,
                'created_at' => $this->ahora(),
                'updated_at' => $this->ahora(),
            ];
        }

        foreach (array_chunk($filas, 500) as $bloque) {
            DB::table('article_sale')->insert($bloque);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Escenario completo: una fila en cada uno de los 11 datasets para un dueño
    // ------------------------------------------------------------------------------------------

    /**
     * Siembra para un dueño UNA fila (o las minimas) en cada uno de los 11 datasets, con una MARCA de texto unica
     * en los nombres (para detectar filtraciones de un dueño en el cuerpo de la respuesta del otro).
     *
     * Los asientos se insertan directo (el test de isolation mide pertenencia, no el generador): el valor de los
     * asientos del generador real se mide en `4_Datasets_Test`.
     *
     * @param \App\Models\User $dueno
     * @param string $marca  Texto unico del dueño ('MARCA-A', 'MARCA-B').
     * @return array  Por dataset, los valores esperados de `COLUMNA_DE_IDENTIDAD`, como strings; mas `__marca`.
     */
    protected function sembrar_escenario_completo($dueno, $marca)
    {
        $esperado = [];

        $cliente_id = $this->nuevo_cliente($dueno, 'Cliente ' . $marca, '20-11111111-1');
        $proveedor_id = $this->nuevo_proveedor($dueno, 'Proveedor ' . $marca);
        $articulo_id = $this->nuevo_articulo($dueno, 'Articulo ' . $marca, ['cost' => 100, 'stock' => 12, 'usa_lotes' => 1]);
        $deposito_id = $this->nuevo_deposito($dueno, 'Deposito ' . $marca);

        DB::table('address_article')->insert([
            'article_id' => $articulo_id, 'address_id' => $deposito_id, 'amount' => 5, 'stock_min' => 1, 'stock_max' => 9,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $esperado['stock'] = [(string) $articulo_id];

        /* Venta con los cuatro tipos de renglon. */
        $venta_id = $this->nueva_venta($dueno, '2026-11-10 12:00:00', ['client_id' => $cliente_id, 'total' => 1210]);

        $servicio_id = (int) DB::table('services')->insertGetId(['name' => 'Servicio ' . $marca, 'price' => 500, 'user_id' => $dueno->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $combo_id = (int) DB::table('combos')->insertGetId(['name' => 'Combo ' . $marca, 'num' => 1, 'price' => 150, 'user_id' => $dueno->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $promocion_id = (int) DB::table('promocion_vinotecas')->insertGetId(['name' => 'Promocion ' . $marca, 'user_id' => $dueno->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $this->renglon_de_articulo($venta_id, $articulo_id, 1, 100, ['name' => 'Articulo ' . $marca]);
        DB::table('sale_service')->insert(['sale_id' => $venta_id, 'service_id' => $servicio_id, 'price' => 500, 'amount' => 1]);
        DB::table('combo_sale')->insert(['sale_id' => $venta_id, 'combo_id' => $combo_id, 'price' => 150, 'amount' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        DB::table('promocion_vinoteca_sale')->insert(['sale_id' => $venta_id, 'promocion_vinoteca_id' => $promocion_id, 'price' => 80, 'amount' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $esperado['ventas'] = [(string) $venta_id];
        $esperado['ventas_renglones'] = [(string) $venta_id];

        /* Compra con un renglon. */
        $compra_id = $this->nueva_compra($dueno, $proveedor_id, '2026-11-11 09:00:00');

        DB::table('article_provider_order')->insert([
            'provider_order_id' => $compra_id, 'article_id' => $articulo_id, 'amount' => 3, 'cost' => 100,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $esperado['compras'] = [(string) $compra_id];
        $esperado['compras_renglones'] = [(string) $compra_id];

        /* Lote con existencia en el deposito. */
        $lote_id = (int) DB::table('article_lots')->insertGetId([
            'user_id' => $dueno->id, 'article_id' => $articulo_id, 'code' => 'L-' . $marca,
            'expiration_date' => Carbon::today()->addDays(30)->format('Y-m-d'), 'cost' => 100,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        DB::table('article_lot_address')->insert([
            'article_lot_id' => $lote_id, 'address_id' => $deposito_id, 'amount' => 4,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $esperado['lotes'] = [(string) $lote_id];

        /* Cuenta corriente y saldo del cliente. */
        $movimiento_id = (int) DB::table('current_acounts')->insertGetId([
            'user_id' => $dueno->id, 'client_id' => $cliente_id, 'sale_id' => $venta_id, 'detalle' => 'Venta ' . $marca,
            'debe' => 1210, 'haber' => null, 'saldo' => 1210, 'status' => 'sin_pagar',
            'created_at' => '2026-11-10 12:00:01', 'updated_at' => '2026-11-10 12:00:01',
        ]);

        $esperado['cuentas_corrientes'] = [(string) $movimiento_id];

        $cuenta_id = (int) DB::table('credit_accounts')->insertGetId([
            'model_name' => 'client', 'model_id' => $cliente_id, 'moneda_id' => 1, 'saldo' => 1210, 'user_id' => $dueno->id,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $esperado['saldos'] = [(string) $cuenta_id];

        /* Tesoreria. */
        $caja_id = $this->nueva_caja($dueno, 'Caja ' . $marca);
        $concepto_id = $this->nuevo_concepto_de_caja($dueno, 'Concepto ' . $marca);
        $mov_caja_id = $this->nuevo_movimiento_de_caja($caja_id, $concepto_id, 500, 0, '2026-11-12 10:00:00');

        $esperado['tesoreria'] = [(string) $mov_caja_id];

        /* Asiento con dos lineas (insertado directo). */
        $cuenta_debe = (int) DB::table('accounting_accounts')->insertGetId([
            'user_id' => $dueno->id, 'code' => '9.9.1', 'name' => 'Cuenta debe ' . $marca, 'type' => 'asset',
            'is_postable' => 1, 'is_active' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $cuenta_haber = (int) DB::table('accounting_accounts')->insertGetId([
            'user_id' => $dueno->id, 'code' => '9.9.2', 'name' => 'Cuenta haber ' . $marca, 'type' => 'income',
            'is_postable' => 1, 'is_active' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $asiento_id = (int) DB::table('journal_entries')->insertGetId([
            'user_id' => $dueno->id, 'num' => 1, 'date' => '2026-11-13', 'description' => 'Asiento ' . $marca,
            'status' => 'active', 'version' => 1, 'is_manual' => 1, 'hash' => md5($marca),
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $asiento_id, 'accounting_account_id' => $cuenta_debe, 'debit' => 100, 'credit' => 0, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
            ['journal_entry_id' => $asiento_id, 'accounting_account_id' => $cuenta_haber, 'debit' => 0, 'credit' => 100, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()],
        ]);

        $esperado['asientos'] = [(string) $asiento_id];

        /* Produccion. */
        $estado_id = (int) DB::table('production_batch_statuses')->insertGetId([
            'name' => 'Estado ' . $marca, 'slug' => 'estado-' . strtolower($marca) . '-' . uniqid(), 'user_id' => $dueno->id,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $orden_id = (int) DB::table('production_batches')->insertGetId([
            'user_id' => $dueno->id, 'article_id' => $articulo_id, 'production_batch_status_id' => $estado_id,
            'is_production_run' => 1, 'run_number' => 1, 'planned_amount' => 50, 'obtained_amount' => 40, 'total_cost' => 1200,
            'created_at' => '2026-11-14 08:00:00', 'updated_at' => '2026-11-14 08:00:00',
        ]);

        $esperado['produccion'] = [(string) $orden_id];

        $esperado['__marca'] = $marca;

        return $esperado;
    }
}
