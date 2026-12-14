<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Models\Article;
use App\Models\Provider;
use App\Models\SaleTax;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ListasSiempre\ListasSiempreTestCase;

/**
 * Base de los tests de la misión venta-en-dolares (14/12/2026): la configuración «Vendo en dólares»
 * (columna `users.vende_en_dolares`, ver PLAN D1-D6) y lo que cuelga de ella.
 *
 * Cada test arma SU PROPIO comercio (nada del fixture 500: trae cuatro listas, una percepción y
 * extensiones que ensuciarían la cuenta). La cuenta de referencia es la del criterio CA3 del plan:
 *   dólar 1000, IVA 21 % sobre el precio de venta, costo 10.000, lista A con margen 30 %
 *   (pivot 15.730,00) y lista B con precio manual 20.000,00. Sin la extensión `ventas_en_dolares`.
 *
 * Las variantes de `armar_cuenta()` son la matriz del CA3 (i a vi): el motor en pesos de siempre
 * tiene que dar el MISMO número antes y después de prender la opción en cada una.
 *
 * Mientras no exista la columna, todo helper que la toca falla con un mensaje claro
 * (`exigir_columna()`): ése es el primer rojo esperado de la misión.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 */
abstract class VentaEnDolaresBase extends ListasSiempreTestCase
{
    /** Id de la tabla ivas sembrada: 21 %. */
    const IVA_21 = 2;

    /** Monedas, tal como las usa article_price_type_monedas. */
    const PESOS = 1;
    const DOLARES = 2;

    /** @var \App\Models\User|null Dueño de la cuenta armada por armar_cuenta(). */
    protected $dueno;

    /** @var \App\Models\Article|null Artículo de la cuenta armada. */
    protected $articulo;

    /** @var \App\Models\PriceType|null Lista A (margen 30 %). */
    protected $lista_a;

    /** @var \App\Models\PriceType|null Lista B (precio manual 20.000). */
    protected $lista_b;

    /** @var \App\Models\PriceType|null Lista «Precio final» (variante de una sola lista). */
    protected $lista_precio_final;

    /**
     * Vacía lo que vive en estáticas del proceso y la transacción del test no revierte.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        ArticlePricesHelper::$sale_taxes_cache = [];
        PreciosEnLote::descartar();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        ArticlePricesHelper::$sale_taxes_cache = [];
        PreciosEnLote::descartar();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------------------------------
     * La columna y la extensión
     * ---------------------------------------------------------------------------------------- */

    /**
     * Falla con un mensaje claro si la migración de D1 todavía no corrió.
     *
     * @return void
     */
    protected function exigir_columna()
    {
        $this->assertTrue(
            Schema::hasColumn('users', 'vende_en_dolares'),
            'Falta la columna users.vende_en_dolares (D1 del plan: migración tinyint NULL default NULL).'
        );
    }

    /**
     * Escribe la columna directo en la base (como lo haría el comando de migración de datos).
     *
     * @param  int       $user_id
     * @param  int|null  $valor  0, 1 o null.
     * @return \App\Models\User  Releído.
     */
    protected function fijar_flag($user_id, $valor)
    {
        $this->exigir_columna();

        DB::table('users')->where('id', $user_id)->update(['vende_en_dolares' => $valor]);

        return User::find($user_id);
    }

    /**
     * La columna `vende_en_dolares` leída de la base: null, 0 o 1.
     *
     * @param  int  $user_id
     * @return int|null
     */
    protected function flag_de($user_id)
    {
        $this->exigir_columna();

        $valor = DB::table('users')->where('id', $user_id)->value('vende_en_dolares');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * Le da al dueño la extensión `ventas_en_dolares` (la fila cruda de extencion_empresa_user).
     *
     * @param  \App\Models\User  $dueno
     * @return \App\Models\User  Releído.
     */
    protected function con_ventas_en_dolares($dueno)
    {
        return $this->con_extension($dueno, 'ventas_en_dolares');
    }

    /* ------------------------------------------------------------------------------------------
     * Armado de la cuenta de referencia
     * ---------------------------------------------------------------------------------------- */

    /**
     * Un dueño con el costeo «neutro» de la cuenta de referencia: listas prendidas, IVA al precio de
     * venta, dólar 1000, sin redondeos. Queda logueado.
     *
     * @param  string  $etiqueta
     * @param  array   $flags     Columnas de users a pisar.
     * @return \App\Models\User
     */
    protected function dueno_de_dolares($etiqueta, array $flags = [])
    {
        $dueno = $this->dueno_nuevo('vd-' . $etiqueta, ['listas_de_precio' => 1, 'cotizar_precios_en_dolares' => 0]);

        DB::table('users')->where('id', $dueno->id)->update(array_merge([
            'listas_de_precio'                => 1,
            'aplicar_iva_al_costo'            => 0,
            'usar_condicion_fiscal_en_costeo' => 0,
            'condicion_iva_precios'           => User::CONDICION_RRII,
            'percentage_gain'                 => null,
            'dollar'                          => 1000,
            'cotizar_precios_en_dolares'      => 0,
            'redondear_precios_en_centavos'   => 0,
            'redondear_miles_en_vender'       => 0,
            'redondear_centenas_en_vender'    => 0,
            'redondear_precios_en_decenas'    => 0,
            'redondear_de_a_50'               => 0,
        ], $flags));

        $dueno = User::find($dueno->id);

        $this->actingAs($dueno, 'web');

        return $dueno;
    }

    /**
     * Arma la cuenta de referencia (sin la extensión y con el flag sin tocar) en una de las variantes
     * de la matriz del CA3 y deja el precio YA calculado por el motor en pesos de siempre.
     *
     *  - simple            : costo 10.000, A margen 30 % (15.730), B manual 20.000.
     *  - redondeo          : lo mismo con redondeo por centenas prendido (A = 15.700).
     *  - percepcion        : lo mismo con una percepción IIBB 3,5 % para todos los artículos.
     *  - proveedor         : A toma el margen del proveedor (50 %): 10.000 x 1,5 x 1,21 = 18.150.
     *  - costo_en_dolares  : costo USD 10 cotizado a pesos (cotizar_precios_en_dolares = 1).
     *  - precio_final      : una sola lista, «Precio final» (el precio del artículo espejado).
     *
     * @param  string  $variante
     * @return void
     */
    protected function armar_cuenta($variante = 'simple')
    {
        $flags = [];

        if ($variante === 'redondeo') {
            $flags['redondear_centenas_en_vender'] = 1;
        }

        if ($variante === 'costo_en_dolares') {
            $flags['cotizar_precios_en_dolares'] = 1;
        }

        $this->dueno = $this->dueno_de_dolares($variante, $flags);

        if ($variante === 'percepcion') {
            SaleTax::create([
                'user_id'      => $this->dueno->id,
                'name'         => 'zz IIBB 3,5 venta-en-dolares',
                'percentage'   => 3.5,
                'apply_to_all' => 1,
                'activo'       => 1,
            ]);

            ArticlePricesHelper::$sale_taxes_cache = [];
        }

        $atributos_del_articulo = [
            'cost'            => 10000,
            'percentage_gain' => 30,
            'iva_id'          => self::IVA_21,
            'aplicar_iva'     => 1,
        ];

        if ($variante === 'costo_en_dolares') {
            $atributos_del_articulo['cost']            = 10;
            $atributos_del_articulo['cost_in_dollars'] = 1;
        }

        if ($variante === 'proveedor') {
            $proveedor = Provider::create(['user_id' => $this->dueno->id, 'name' => 'zz Proveedor venta-en-dolares', 'percentage_gain' => 50]);

            $atributos_del_articulo['provider_id']                    = $proveedor->id;
            $atributos_del_articulo['apply_provider_percentage_gain'] = 1;
        }

        $this->articulo = $this->articulo($this->dueno, 'venta en dolares ' . $variante, $atributos_del_articulo);

        if ($variante === 'precio_final') {
            list($this->dueno, $this->lista_precio_final) = $this->con_precio_final($this->dueno);

            $this->actingAs($this->dueno, 'web');

            $this->lista_a = null;
            $this->lista_b = null;

            $this->recalcular($this->articulo, $this->dueno);

            return;
        }

        $this->lista_a = $this->otra_lista($this->dueno, 'zz Lista A dolares', 30, 1);
        $this->lista_b = $this->otra_lista($this->dueno, 'zz Lista B dolares', 100, 2);

        $pivot_a = ['percentage' => 30, 'setear_precio_final' => 0];

        if ($variante === 'proveedor') {
            $pivot_a['use_provider_margin'] = true;
        }

        ArticlePriceTypeHelper::attach_price_types($this->articulo, [
            ['id' => $this->lista_a->id, 'pivot' => $pivot_a],
            ['id' => $this->lista_b->id, 'pivot' => ['percentage' => 0, 'setear_precio_final' => 1, 'final_price' => 20000]],
        ]);

        $this->recalcular($this->articulo, $this->dueno);
    }

    /**
     * Las listas de la cuenta armada (A y B, o sólo «Precio final»).
     *
     * @return \App\Models\PriceType[]
     */
    protected function listas_de_la_cuenta()
    {
        if (!is_null($this->lista_precio_final)) {
            return [$this->lista_precio_final];
        }

        return [$this->lista_a, $this->lista_b];
    }

    /**
     * Lo que importa de precios del artículo de la cuenta armada, leído de la base: el precio del
     * artículo y la pivot `article_price_type` de cada lista (que es lo que lee la tienda).
     *
     * @return array  ['final_price' => float, 'pivot' => [lista_id => float|null]]
     */
    protected function foto_de_precios()
    {
        $foto = [
            'final_price' => $this->final_price_de($this->articulo),
            'pivot'       => [],
        ];

        foreach ($this->listas_de_la_cuenta() as $lista) {
            $fila = $this->pivote($this->articulo, $lista);

            $foto['pivot'][$lista->id] = is_null($fila) || is_null($fila->final_price) ? null : (float) $fila->final_price;
        }

        return $foto;
    }

    /**
     * Compara dos fotos de precios (a 2 decimales): el precio del artículo y cada pivot.
     *
     * @param  array   $esperada
     * @param  array   $real
     * @param  string  $contexto
     * @return void
     */
    protected function assertMismaFoto(array $esperada, array $real, $contexto = '')
    {
        $this->assertMismoPrecio($esperada['final_price'], $real['final_price'], $contexto . ' articles.final_price cambió.');

        foreach ($esperada['pivot'] as $lista_id => $precio) {
            $this->assertMismoPrecio($precio, $real['pivot'][$lista_id], $contexto . ' la pivot de la lista ' . $lista_id . ' cambió: la tienda publicaría otro precio.');
        }
    }

    /**
     * Prende «Vendo en dólares» como lo hace el dueño: `PUT api/user/{id}` con el modelo entero (lo
     * que postea el ModelForm de Configuración) y la clave en 1. Exige que haya quedado guardado.
     *
     * @return void
     */
    protected function prender_por_api()
    {
        $this->actingAs(User::find($this->dueno->id), 'web');

        $this->putJson('api/user/' . $this->dueno->id, $this->payload_de_usuario($this->dueno, ['vende_en_dolares' => 1]))
             ->assertStatus(200);

        $this->assertSame(1, $this->flag_de($this->dueno->id), 'El PUT del dueño con vende_en_dolares = 1 no lo guardó.');

        $this->dueno = User::find($this->dueno->id);
    }

    /**
     * Lo que postea el ModelForm de Configuración: el modelo entero más lo que se cambia.
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_de_usuario($user, array $cambios = [])
    {
        return array_merge(User::find($user->id)->toArray(), $cambios);
    }

    /**
     * Las filas de article_price_type_monedas del artículo como las manda la ficha (una por lista y
     * moneda), con los cambios que se le pidan: clave `"{lista_id}:{moneda_id}"`.
     *
     * @param  \App\Models\Article  $articulo
     * @param  array                $cambios
     * @return array
     */
    protected function filas_por_moneda_de_la_ficha($articulo, array $cambios = [])
    {
        $filas = [];

        $actuales = DB::table('article_price_type_monedas')
            ->where('article_id', $articulo->id)
            ->orderBy('price_type_id')->orderBy('moneda_id')
            ->get();

        foreach ($actuales as $fila) {
            $clave = $fila->price_type_id . ':' . $fila->moneda_id;

            $filas[] = array_merge([
                'price_type_id'             => (int) $fila->price_type_id,
                'moneda_id'                 => (int) $fila->moneda_id,
                'percentage'                => $fila->percentage,
                'final_price'               => $fila->final_price,
                'setear_precio_final'       => (int) $fila->setear_precio_final,
                'cotizar_desde_otra_moneda' => (int) $fila->cotizar_desde_otra_moneda,
            ], isset($cambios[$clave]) ? $cambios[$clave] : []);
        }

        return $filas;
    }

    /**
     * El body de `PUT api/article/{id}` de la ficha: el artículo, sus listas con el pivote actual y
     * las filas por moneda (con los cambios pedidos).
     *
     * @param  \App\Models\Article  $articulo
     * @param  array                $cambios_por_fila  `"{lista}:{moneda}" => [campos]`.
     * @param  array                $cambios_de_pivot  `lista_id => [campos del pivote]`.
     * @return array
     */
    protected function ficha_del_articulo($articulo, array $cambios_por_fila = [], array $cambios_de_pivot = [])
    {
        $articulo = Article::find($articulo->id);

        $listas = [];

        foreach ($articulo->price_types as $lista) {
            $listas[] = [
                'id'    => $lista->id,
                'pivot' => array_merge($lista->pivot->toArray(), isset($cambios_de_pivot[$lista->id]) ? $cambios_de_pivot[$lista->id] : []),
            ];
        }

        return array_merge($articulo->getAttributes(), [
            'id'                 => $articulo->id,
            'price_types'        => $listas,
            'price_type_monedas' => $this->filas_por_moneda_de_la_ficha($articulo, $cambios_por_fila),
            'cost_incluye_iva'   => 0,
            'tags'               => [],
        ]);
    }

    /**
     * Guarda la ficha por el endpoint real y exige 200.
     *
     * @param  array  $cambios_por_fila
     * @param  array  $cambios_de_pivot
     * @return \Illuminate\Testing\TestResponse
     */
    protected function guardar_ficha(array $cambios_por_fila = [], array $cambios_de_pivot = [])
    {
        $this->actingAs(User::find($this->dueno->id), 'web');

        $respuesta = $this->putJson('api/article/' . $this->articulo->id, $this->ficha_del_articulo($this->articulo, $cambios_por_fila, $cambios_de_pivot));

        $this->assertEquals(200, $respuesta->getStatusCode(), 'PUT api/article no devolvió 200. Cuerpo: ' . substr($respuesta->getContent(), 0, 600));

        return $respuesta;
    }

    /**
     * Exige que la fila por moneda exista y devuelve sus columnas.
     *
     * @param  int  $lista_id
     * @param  int  $moneda_id
     * @return object
     */
    protected function exigir_fila($lista_id, $moneda_id)
    {
        $fila = $this->fila_moneda($this->articulo, $lista_id, $moneda_id);

        $this->assertNotNull($fila, 'Falta la fila article_price_type_monedas (lista ' . $lista_id . ', moneda ' . $moneda_id . ') del artículo ' . $this->articulo->id . '.');

        return $fila;
    }

    /**
     * Cuenta las filas de article_price_type_monedas de un artículo.
     *
     * @param  int  $article_id
     * @return int
     */
    protected function cantidad_de_filas_por_moneda($article_id)
    {
        return (int) DB::table('article_price_type_monedas')->where('article_id', $article_id)->count();
    }

    /**
     * Un empleado del dueño (administrador, para pasar el middleware de Configuración).
     *
     * @param  \App\Models\User  $dueno
     * @return \App\Models\User
     */
    protected function empleado_de($dueno)
    {
        return User::create([
            'name'         => 'zz Empleado venta-en-dolares',
            'email'        => 'zz-vd-empleado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $dueno->id,
            'admin_access' => 1,
        ]);
    }
}
