<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\Iva;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Compras\ComprasTestCase;

/**
 * Base comun de los tests de la mision aviso-precio-compras (f1 de gestion-industrial-y-contabilidad):
 * aviso de costo anterior vs nuevo al cargar una compra (a mano o por escaneo) y decision "Actualizar
 * costo" por renglon.
 *
 * ---------------------------------------------------------------------------------------------
 * CONTRATO DE LA API que fijan estos tests (el PLAN §2.1 define los campos de cada renglon pero no
 * el sobre de la respuesta; se fija aca)
 * ---------------------------------------------------------------------------------------------
 *
 *  `POST api/provider-order/price-warnings` (middleware `check_extencion_empresa:aviso_precio_compras`)
 *   - Entrada: `provider_order_id` (opcional), `provider_id`, `precios_incluyen_iva`, `moneda_id`,
 *     `rows` = [{`article_id`, `cost`, `cost_in_dollars`}].
 *   - Respuesta 200, JSON: `umbral`, `update_prices`, `can_see_cost` y `rows` = un objeto por renglon
 *     con `article_id`, `costo_nuevo`, `costo_actual`, `ultimo_costo_proveedor`, `ultima_compra_fecha`,
 *     `variacion_porcentaje`, `variacion_proveedor_porcentaje`, `sentido` (`sube|baja|igual`),
 *     `supera_umbral`, `motivo_sin_variacion` (`sin_costo_anterior|sin_costo_nuevo|sin_cotizacion|null`),
 *     `formulas` (lista de NOMBRES de producto, hasta 3) y `formulas_total` (entero).
 *   - Los renglones de articulos que no son del dueño NO aparecen en `rows` (no hay 404 ni se filtra
 *     su existencia).
 *   - Mas de 300 renglones: 422 con `message` = "Podés revisar hasta 300 artículos por vez.".
 *   - Sin permiso de costos (`can_see_cost` false) los importes (`costo_nuevo`, `costo_actual`,
 *     `ultimo_costo_proveedor`) viajan con la clave y valor null; `variacion_porcentaje`, `sentido` y
 *     `supera_umbral` siguen viajando.
 *   - Todos los importes y las variaciones se comparan en PESOS (los dolares se multiplican por
 *     `users.dollar` del dueño).
 *
 *  Decision por renglon: el pivot de `POST/PUT api/provider-order` acepta `update_cost` y
 *  `update_cost_explicit`; un renglon con explicit=1 y update_cost=0 no toca el articulo.
 *
 * ---------------------------------------------------------------------------------------------
 * Escenario base del PLAN (§6): dueño RRII con la extension, `dollar` 1000, umbral por defecto (10),
 * azucar (IVA 21 %) con costo 1.350 en pesos y una compra anterior del azucar al proveedor P a 1.300
 * (oferta `compra`, fecha 2026-11-20). P es "Rosario": no tiene bonificaciones de catalogo que
 * contaminen los totales.
 *
 * Reglas: los articulos del escenario son propios de cada test (se crean dentro de la transaccion y se
 * revierten solos); nada se supone de la base; todo se verifica leyendo la BASE.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 * ---------------------------------------------------------------------------------------------
 */
abstract class AvisoPrecioComprasTestCase extends ComprasTestCase
{
    /** Slug de la extension que gatea todo lo nuevo. */
    const SLUG = 'aviso_precio_compras';

    /** Fecha de la compra anterior que arma `oferta_previa()` por defecto. */
    const FECHA_COMPRA_ANTERIOR = '2026-11-20';

    /**
     * Si el setUp le da al dueño la extension. Las clases de "sin extension" lo apagan.
     *
     * @var bool
     */
    protected $con_extension = true;

    /**
     * Dueño del fixture (usuario autenticado por `EmpresaTestCase`).
     *
     * @var \App\Models\User
     */
    protected $owner;

    /**
     * Proveedor P del escenario (Rosario).
     *
     * @var \App\Models\Provider
     */
    protected $proveedor_p;

    /**
     * Contador para generar codigos de barra distintos dentro del test.
     *
     * @var int
     */
    protected $contador_de_articulos = 0;

    /**
     * setUp: dueño RRII, dolar a 1000, proveedor P y, si corresponde, la extension.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->set_condicion_iva('RRII');

        $this->owner = User::find(auth()->user()->id);

        $this->owner->dollar = 1000;
        $this->owner->save();

        $this->proveedor_p = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);

        if ($this->con_extension) {
            $this->dar_extension();
        }
    }

    /**
     * Crea (si falta) la fila de la extension en el catalogo, sin asignarla.
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function asegurar_extension_en_catalogo()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG,
                'name' => 'Aviso de precio en compras',
            ]);
        }

        return $extencion;
    }

    /**
     * Le asigna al dueño la extension `aviso_precio_compras` (y recarga la relacion, que es la que lee
     * el middleware).
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function dar_extension()
    {
        $extencion = $this->asegurar_extension_en_catalogo();

        $this->owner->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->owner->load('extencions');
        auth()->user()->load('extencions');

        return $extencion;
    }

    /**
     * Le saca al dueño la extension (para probar el comportamiento sin ella aunque la base ya la
     * tenga asignada).
     *
     * @return void
     */
    protected function quitar_extension()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!is_null($extencion)) {
            $this->owner->extencions()->detach($extencion->id);
        }

        $this->owner->load('extencions');
        auth()->user()->load('extencions');
    }

    /**
     * Crea un articulo propio del test (IVA 21 %, margen 30 %, proveedor P) y, si tiene costo, calcula
     * su precio final por el camino real.
     *
     * @param string $nombre
     * @param float|null $costo  Costo neto actual del articulo (null = sin costo cargado).
     * @param array $extra  Atributos a pisar (ej. `cost_in_dollars`, `user_id`).
     * @return \App\Models\Article
     */
    protected function crear_articulo($nombre, $costo, $extra = [])
    {
        $this->contador_de_articulos++;

        $articulo = new Article();

        $articulo->user_id         = isset($extra['user_id']) ? $extra['user_id'] : $this->owner->id;
        $articulo->name            = $nombre;
        $articulo->bar_code        = '77' . mt_rand(10000, 99999) . str_pad($this->contador_de_articulos, 4, '0', STR_PAD_LEFT);
        $articulo->provider_id     = $this->proveedor_p->id;
        $articulo->provider_code   = 'AP-' . $this->contador_de_articulos;
        $articulo->cost            = $costo;
        $articulo->percentage_gain = 30;
        $articulo->iva_id          = Iva::where('percentage', 21)->first()->id;
        $articulo->status          = 'active';

        foreach ($extra as $clave => $valor) {
            if ($clave !== 'user_id') {
                $articulo->$clave = $valor;
            }
        }

        $articulo->save();

        if (!is_null($costo) && empty($extra['cost_in_dollars'])) {
            ArticleHelper::setFinalPrice($articulo->fresh(), $articulo->user_id);
        }

        return $articulo->fresh();
    }

    /**
     * Inserta una oferta de compra previa del proveedor sobre el articulo (la que alimenta "ultimo
     * costo de este proveedor"), con la forma que deja `catalogar_costo_proveedor`.
     *
     * @param \App\Models\Article $articulo
     * @param float $costo  Costo neto.
     * @param string|null $fecha  Dia de la oferta (por defecto 2026-11-20).
     * @param array $extra  Columnas a pisar (`moneda_id`, `referencia_id`, ...).
     * @return void
     */
    protected function oferta_previa($articulo, $costo, $fecha = null, $extra = [])
    {
        DB::table('provider_price_offers')->insert(array_merge([
            'user_id'               => $articulo->user_id,
            'article_id'            => $articulo->id,
            'provider_id'           => $this->proveedor_p->id,
            'cost'                  => $costo,
            'moneda_id'             => 1,
            'origen'                => 'compra',
            'fecha'                 => is_null($fecha) ? self::FECHA_COMPRA_ANTERIOR : $fecha,
            'referencia_id'         => 900001,
            'updated_article_cost'  => 0,
            'created_at'            => now(),
            'updated_at'            => now(),
        ], $extra));
    }

    /**
     * Azucar del escenario base: costo 1.350 y una compra anterior al proveedor P a 1.300.
     *
     * @param string $nombre
     * @return \App\Models\Article
     */
    protected function azucar($nombre = 'Azucar aviso')
    {
        $azucar = $this->crear_articulo($nombre, 1350);

        $this->oferta_previa($azucar, 1300);

        return $azucar;
    }

    /**
     * Pide la vista previa del aviso por el endpoint real.
     *
     * @param array $rows  Renglones [{article_id, cost, cost_in_dollars}].
     * @param array $extra  Claves de cabecera a pisar (`provider_order_id`, `precios_incluyen_iva`, `moneda_id`, ...).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_avisos($rows, $extra = [])
    {
        return $this->postJson('api/provider-order/price-warnings', array_merge([
            'provider_id'          => $this->proveedor_p->id,
            'precios_incluyen_iva' => 0,
            'moneda_id'            => 1,
            'rows'                 => $rows,
        ], $extra));
    }

    /**
     * Arma un renglon del pedido de avisos.
     *
     * @param \App\Models\Article $articulo
     * @param float|null $costo
     * @param int $en_dolares
     * @return array
     */
    protected function renglon($articulo, $costo, $en_dolares = 0)
    {
        return ['article_id' => $articulo->id, 'cost' => $costo, 'cost_in_dollars' => $en_dolares];
    }

    /**
     * Fila de la respuesta para un articulo (null si no vino).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param int $article_id
     * @return array|null
     */
    protected function fila($respuesta, $article_id)
    {
        $filas = $respuesta->json('rows');

        $this->assertIsArray($filas, 'La respuesta tiene que traer la lista `rows`.');

        foreach ($filas as $fila) {

            if ((int) $fila['article_id'] === (int) $article_id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Pide el aviso de UN renglon y devuelve su fila (falla si no vino).
     *
     * @param \App\Models\Article $articulo
     * @param float|null $costo
     * @param array $extra  Cabecera a pisar.
     * @param int $en_dolares
     * @return array
     */
    protected function aviso_de($articulo, $costo, $extra = [], $en_dolares = 0)
    {
        $respuesta = $this->pedir_avisos([$this->renglon($articulo, $costo, $en_dolares)], $extra);

        $respuesta->assertStatus(200);

        $fila = $this->fila($respuesta, $articulo->id);

        $this->assertNotNull($fila, 'El renglon del articulo ' . $articulo->name . ' tiene que venir en `rows`.');

        return $fila;
    }

    /**
     * Da de alta, por el endpoint real, una compra a P en pesos con los renglones dados.
     *
     * @param array $items  Salida de `item()` (uno por renglon).
     * @param array $extra  Claves de la compra a pisar.
     * @return int  id de la compra.
     */
    protected function comprar($items, $extra = [])
    {
        $respuesta = $this->postJson('api/provider-order', $this->payload_compra(array_merge([
            'provider_id'    => $this->proveedor_p->id,
            'moneda_id'      => 1,
            'update_prices'  => 1,
            'total_with_iva' => 0,
            'articles'       => $items,
        ], $extra)));

        $respuesta->assertStatus(201);

        return (int) $respuesta->json('model.id');
    }

    /**
     * Fila cruda del pivot de un articulo en una compra.
     *
     * @param int $compra_id
     * @param int $article_id
     * @return \stdClass|null
     */
    protected function pivot($compra_id, $article_id)
    {
        return DB::table('article_provider_order')
            ->where('provider_order_id', $compra_id)
            ->where('article_id', $article_id)
            ->first();
    }

    /**
     * Cuenta las consultas SQL que dispara el callback (con el texto de cada una).
     *
     * @param callable $accion
     * @return array  Lista de SQL.
     */
    protected function consultas_de($accion)
    {
        $consultas = [];

        $escucha = function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        };

        DB::listen($escucha);

        $accion();

        /* Se deja de acumular (el listener sigue registrado, pero ya no escribe en este arreglo). */
        $consultas_finales = $consultas;
        $consultas = null;

        return $consultas_finales;
    }

    /**
     * Crea un empleado del dueño (sin permiso de costos salvo que se le pida admin).
     *
     * @param int $admin_access  1 = administrador.
     * @return \App\Models\User
     */
    protected function crear_empleado($admin_access = 0)
    {
        return User::create([
            'name'         => 'Empleado aviso precio',
            'email'        => uniqid('empleado_aviso_') . '@test.local',
            'owner_id'     => $this->owner->id,
            'admin_access' => $admin_access,
            'password'     => Hash::make(uniqid()),
        ]);
    }
}
