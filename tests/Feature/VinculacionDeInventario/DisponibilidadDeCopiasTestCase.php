<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\Client;
use App\Models\Image;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Exception\CommandNotFoundException;

/**
 * Base de los tests de la misión `soporte-t222-m61` (ticket #222, Galván Mayorista): la copia de un
 * artículo vinculado (Article.provider_article_id = id del origen) tiene que reflejar la DISPONIBILIDAD
 * del origen (no sus cantidades) cuando el origen se repone o se agota por el motor de stock.
 *
 * Extiende `VinculacionDeInventarioTestCase` (sin modificarlo): reutiliza el escenario Fénix (proveedor,
 * dueño del origen) → Galván (cliente, dueño de la copia) y suma:
 *  - las sucursales principales de cada cuenta (el motor de stock reparte por depósito);
 *  - el origen "agotado con depósito" y la copia "afectada" tal como está en producción (stock 0, fila de
 *    depósito en 0, sin movimientos propios, `stock_updated_at` NULL, online, activa y con una imagen);
 *  - la reposición por el endpoint real (`POST api/stock-movement`, que es el carril de
 *    `StockMovementController::store` → `crear()` → `SetArticleStock`);
 *  - lecturas de la base que distinguen NULL de 0 y el predicado de visibilidad de la tienda.
 *
 * Contrato de API que fijan estos tests para la implementación (PLAN §2), sobre
 * `App\Http\Controllers\Helpers\InventoryLinkageAvailabilityHelper`:
 *  - `propagate_from_origin($article)` devuelve la cantidad total (int) de copias cuyo stock cambió;
 *  - `find_candidates($owner_id, array $client_user_ids, $origin_ids = null)` devuelve una lista de filas
 *    (arrays) con `copy_id`, `origin_id`, `client_user_id`, `stock_before`, `stock_after`;
 *  - `apply(array $candidates)` devuelve un array con las claves `disponible` (copias pasadas a NULL),
 *    `agotado` (copias pasadas a 0) y `en_el_medio` (candidatas que cambiaron antes de escribir y no se
 *    tocaron);
 *  - el comando `vinculacion:disponibilidad-de-copias` escribe el respaldo como `respaldo.json` dentro de
 *    la carpeta que se le pasa en `--salida`.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 */
abstract class DisponibilidadDeCopiasTestCase extends VinculacionDeInventarioTestCase
{
    /** Clase del helper que crea la misión (se resuelve con app() para poder sustituirla). */
    const HELPER_DISPONIBILIDAD = 'App\\Http\\Controllers\\Helpers\\InventoryLinkageAvailabilityHelper';

    /** Nombre del comando de detección y reparación de la misión. */
    const COMANDO_DISPONIBILIDAD = 'vinculacion:disponibilidad-de-copias';

    /** `updated_at` fijo con el que nacen las copias del escenario, para detectar si alguien lo toca. */
    const UPDATED_AT_FIJO = '2020-01-01 00:00:00';

    /** @var \App\Models\Address Sucursal principal de Fénix (dueño de los orígenes). */
    protected $sucursal_fenix;

    /** @var \App\Models\Address Sucursal principal de Galván (dueño de las copias). */
    protected $sucursal_galvan;

    /**
     * Crea las sucursales principales de Fénix y de Galván (los dueños nuevos no tienen ninguna) y deja
     * `actingAs` en Fénix, que es quien repone el origen.
     *
     * @return void
     */
    protected function armar_sucursales()
    {
        $this->sucursal_fenix = Address::create([
            'street'          => 'zz Deposito Fenix disponibilidad',
            'user_id'         => $this->fenix->id,
            'default_address' => 1,
        ]);

        $this->sucursal_galvan = Address::create([
            'street'          => 'zz Deposito Galvan disponibilidad',
            'user_id'         => $this->galvan->id,
            'default_address' => 1,
        ]);

        $this->actingAs(User::find($this->fenix->id), 'web');
    }

    /**
     * Un origen de Fénix agotado: `stock = 0` y una fila de depósito en 0 en la sucursal principal.
     *
     * @return \App\Models\Article
     */
    protected function origen_en_cero_con_deposito()
    {
        $origen = $this->crear_fuente();

        DB::table('articles')->where('id', $origen->id)->update(['stock' => 0]);

        DB::table('address_article')->insert([
            'article_id' => $origen->id,
            'address_id' => $this->sucursal_fenix->id,
            'amount'     => 0,
        ]);

        return Article::find($origen->id);
    }

    /**
     * La copia "afectada" del caso de producción: la copia de Galván por el alta real de la vinculación,
     * con `stock = 0`, fila de depósito en 0, `stock_updated_at` NULL, online, activa, una imagen, sin
     * movimientos propios y `updated_at` fijo.
     *
     * @param  \App\Models\Article $origen
     * @return \App\Models\Article
     */
    protected function copia_afectada($origen)
    {
        $copia = $this->crear_copia($origen);

        DB::table('articles')->where('id', $copia->id)->update([
            'stock'            => 0,
            'online'           => 1,
            'status'           => 'active',
            'stock_updated_at' => null,
            'updated_at'       => self::UPDATED_AT_FIJO,
        ]);

        DB::table('address_article')->insert([
            'article_id' => $copia->id,
            'address_id' => $this->sucursal_galvan->id,
            'amount'     => 0,
        ]);

        // El origen del escenario no tiene imágenes: la copia necesita la suya (publicación de la tienda).
        if ((int) DB::table('images')->where('imageable_type', 'article')->where('imageable_id', $copia->id)->count() === 0) {
            Image::create([
                'hosting_url'    => 'https://test.local/zz-disp-' . $copia->id . '.jpg',
                'imageable_id'   => $copia->id,
                'imageable_type' => 'article',
            ]);
        }

        // Precondición del caso: la copia nace sin historial propio (el escenario del ticket).
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'Precondición: la copia afectada no tiene movimientos.');

        return Article::find($copia->id);
    }

    /**
     * Una copia armada a mano (sin pasar por el alta de la vinculación) de un origen, para un dueño dado.
     * Sirve para los casos de borde (stock propio, duplicadas, otro cliente).
     *
     * @param  \App\Models\Article   $origen
     * @param  \App\Models\User|null $dueno  Por defecto Galván.
     * @param  float|null            $stock  Stock de la copia (null = disponible sin cantidad).
     * @return \App\Models\Article
     */
    protected function copia_manual($origen, $dueno = null, $stock = 0)
    {
        $dueno = $dueno ?: $this->galvan;

        $copia = Article::create([
            'name'                => 'zz Copia manual ' . uniqid(),
            'user_id'             => $dueno->id,
            'status'              => 'active',
            'iva_id'              => self::IVA_21,
            'provider_article_id' => $origen->id,
        ]);

        DB::table('articles')->where('id', $copia->id)->update([
            'stock'      => $stock,
            'online'     => 1,
            'updated_at' => self::UPDATED_AT_FIJO,
        ]);

        return Article::find($copia->id);
    }

    /**
     * Sube el stock del origen por la vía real del movimiento: `POST api/stock-movement` con destino en
     * el depósito principal de Fénix (reposición por depósito). Devuelve la respuesta para que el test
     * decida qué verificar.
     *
     * @param  \App\Models\Article $origen
     * @param  float               $monto
     * @return \Illuminate\Testing\TestResponse
     */
    protected function reponer($origen, $monto = 10)
    {
        $this->actingAs(User::find($this->fenix->id), 'web');

        return $this->postJson('api/stock-movement', [
            'model_id'                    => $origen->id,
            'amount'                      => $monto,
            'to_address_id'               => $this->sucursal_fenix->id,
            'concepto_stock_movement_name' => 'Ingreso manual',
        ]);
    }

    /**
     * Baja el stock del origen por la vía real del movimiento (`from_address_id` en el depósito
     * principal de Fénix). El monto va negativo como lo manda el modal de stock.
     *
     * @param  \App\Models\Article $origen
     * @param  float               $monto  Cantidad positiva a sacar.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function sacar($origen, $monto = 10)
    {
        $this->actingAs(User::find($this->fenix->id), 'web');

        return $this->postJson('api/stock-movement', [
            'model_id'        => $origen->id,
            'amount'          => -1 * abs($monto),
            'from_address_id' => $this->sucursal_fenix->id,
        ]);
    }

    /**
     * El stock de un artículo leído de la base, distinguiendo NULL (disponible sin cantidad) de 0.
     *
     * @param  int $id
     * @return float|null
     */
    protected function stock_de($id)
    {
        $valor = DB::table('articles')->where('id', $id)->value('stock');

        return is_null($valor) ? null : (float) $valor;
    }

    /**
     * Cantidad de movimientos de stock propios de un artículo.
     *
     * @param  int $id
     * @return int
     */
    protected function movimientos_de($id)
    {
        return (int) DB::table('stock_movements')->where('article_id', $id)->count();
    }

    /**
     * Cantidad de una fila de depósito (`address_article`) de un artículo, o null si la fila no existe.
     *
     * @param  int $article_id
     * @param  int $address_id
     * @return float|null
     */
    protected function deposito_de($article_id, $address_id)
    {
        $fila = DB::table('address_article')->where('article_id', $article_id)->where('address_id', $address_id)->first();

        return is_null($fila) ? null : (float) $fila->amount;
    }

    /**
     * El predicado de visibilidad de la tienda de Galván (PLAN §1: `show_articles_without_stock = 0`,
     * `stock_null_equal_0 = 0`): se muestra con `stock > 0` o con `stock IS NULL`. Se evalúa con la
     * misma consulta que arma la tienda sobre la base compartida.
     *
     * @param  int $id
     * @return bool
     */
    protected function visible_en_tienda($id)
    {
        return DB::table('articles')
            ->where('id', $id)
            ->where(function ($consulta) {
                $consulta->where('stock', '>', 0)->orWhereNull('stock');
            })
            ->exists();
    }

    /**
     * Foto de lo que la propagación de disponibilidad NO puede tocar de una copia: depósitos, variantes,
     * movimientos, imágenes, publicación (`online`, `status`), `stock_updated_at` y `updated_at`.
     * Todo menos `articles.stock`.
     *
     * @param  int $id
     * @return array
     */
    protected function foto_de_copia($id)
    {
        $fila = DB::table('articles')->where('id', $id)->first();

        return [
            'stock_updated_at' => $fila->stock_updated_at,
            'updated_at'       => $fila->updated_at,
            'online'           => (int) $fila->online,
            'status'           => $fila->status,
            'depositos'        => DB::table('address_article')->where('article_id', $id)->orderBy('address_id')->get(['address_id', 'amount'])->map(function ($f) {
                return [(int) $f->address_id, (float) $f->amount];
            })->all(),
            'variantes'        => (int) DB::table('article_variants')->where('article_id', $id)->count(),
            'movimientos'      => $this->movimientos_de($id),
            'imagenes'         => (int) DB::table('images')->where('imageable_type', 'article')->where('imageable_id', $id)->count(),
        ];
    }

    /**
     * Un movimiento de stock propio de una copia, escrito por DB (no pasa por el motor, así no dispara
     * ninguna propagación): lo que convierte a la copia en "con inventario propio".
     *
     * @param  int   $article_id
     * @param  float $monto
     * @return void
     */
    protected function movimiento_propio($article_id, $monto)
    {
        StockMovement::create([
            'article_id' => $article_id,
            'amount'     => $monto,
            'user_id'    => $this->galvan->id,
            'concepto'   => 'zz movimiento propio de la copia',
        ]);
    }

    /**
     * Una variante propia de una copia (la hace "con variantes").
     *
     * @param  int $article_id
     * @return \App\Models\ArticleVariant
     */
    protected function variante_propia($article_id)
    {
        return ArticleVariant::create(['article_id' => $article_id]);
    }

    /**
     * Segundo cliente de Fénix con su propia vinculación y su propia cuenta (para probar alcance por
     * vínculo). Deja `actingAs` en Fénix.
     *
     * @return array [\App\Models\User $cuenta, \App\Models\InventoryLinkage $vinculacion]
     */
    protected function segundo_cliente()
    {
        $cuenta = $this->crear_dueno(['aplicar_iva_al_costo' => 1]);

        $cliente = Client::create([
            'user_id'               => $this->fenix->id,
            'name'                  => 'zz Segundo cliente de Fenix',
            'comercio_city_user_id' => $cuenta->id,
        ]);

        $vinculacion = $this->crear_vinculacion($cliente, true);

        $this->actingAs(User::find($this->fenix->id), 'web');

        return [$cuenta, $vinculacion];
    }

    /**
     * Pone el origen en `$stock` sin pasar por el motor (simula un escritor que no propaga: el estado
     * en que quedó el origen de producción tras la reposición del 21/11).
     *
     * @param  \App\Models\Article $origen
     * @param  float|null          $stock
     * @return \App\Models\Article
     */
    protected function fijar_stock_de_origen($origen, $stock)
    {
        DB::table('articles')->where('id', $origen->id)->update(['stock' => $stock]);

        return Article::find($origen->id);
    }

    /**
     * Falla con un mensaje claro si todavía no existe el helper de disponibilidad (lo crea la
     * implementación). Así el rojo dice "falta el helper" y no un error de clase inexistente.
     *
     * @return void
     */
    protected function exigir_helper()
    {
        if (!class_exists(self::HELPER_DISPONIBILIDAD)) {
            $this->fail('Falta ' . self::HELPER_DISPONIBILIDAD . ' (regla única de disponibilidad de copias, PLAN §2).');
        }
    }

    /**
     * La instancia del helper de disponibilidad resuelta por el contenedor (como lo hacen los ganchos).
     *
     * @return object
     */
    protected function helper_disponibilidad()
    {
        $this->exigir_helper();

        return app(self::HELPER_DISPONIBILIDAD);
    }

    /**
     * Corre el comando de la misión y devuelve [código de salida, salida]. Si el comando todavía no
     * existe falla con un mensaje claro.
     *
     * @param  array $parametros
     * @return array
     */
    protected function correr_disponibilidad(array $parametros = [])
    {
        try {
            $codigo = Artisan::call(self::COMANDO_DISPONIBILIDAD, $parametros);
        } catch (CommandNotFoundException $e) {
            $this->fail('Falta el comando ' . self::COMANDO_DISPONIBILIDAD . ' (PLAN §2): ' . $e->getMessage());
        }

        return [$codigo, Artisan::output()];
    }

    /**
     * Carpeta temporal vacía para el respaldo del comando (`--salida`). Se crea y se devuelve la ruta.
     *
     * @return string
     */
    protected function carpeta_de_respaldo()
    {
        $carpeta = sys_get_temp_dir() . '/disp_copias_' . uniqid();
        mkdir($carpeta);

        return $carpeta;
    }
}
