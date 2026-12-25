<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Models\Article;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Misión asistente-diario-20261214 (K9, Truvari conv. 139): «que el precio de venta quede en $ 9.000».
 *
 * El modelo dividía 9.000 / 6.700 = 1,343, mandaba `percentage_gain` 34,3 y afirmaba que el precio quedaba en $ 9.000,
 * cuando el sistema guarda 8.998,10. Este helper hace lo que el modelo no puede: SIMULAR la cadena real del precio
 * (descuentos, IVA, márgenes, impuestos sobre ventas, redondeo) con ArticleHelper::setFinalPrice_sin_historial() y
 * buscar el margen, con los 2 decimales que guarda `articles.percentage_gain` (decimal 8,2, columna compartida con la
 * tienda: el esquema no se toca), que deja el precio guardado más cercano al pedido.
 *
 * Toda simulación corre dentro de UNA transacción que se deshace: setFinalPrice escribe pivotes de listas y encola
 * sincronizaciones aunque se le pida no guardar el artículo.
 */
class PrecioFinalObjetivoIaHelper
{
    /** El margen más alto que se busca, en centésimas de punto (99.999 = 999,99 %, el tope de decimal(8,2) acotado). */
    const MARGEN_MAXIMO_EN_CENTESIMAS = 99999;

    /** Un precio dentro de este margen del pedido cuenta como «exacto» (medio centavo). */
    const TOLERANCIA_DE_EXACTO = 0.005;

    /** Las columnas del artículo que mueven su precio de venta: si una edición toca alguna, la tarjeta muestra el precio. */
    const CAMPOS_QUE_MUEVEN_EL_PRECIO = [
        'percentage_gain', 'cost', 'price', 'aplicar_iva', 'iva_id', 'apply_provider_percentage_gain', 'cost_in_dollars',
    ];

    /**
     * El precio de venta que tendría el artículo con los cambios dados, calculado por el sistema y SIN guardar nada.
     * Es la simulación única del asistente: la usan la caja de vinoteca, el renglón «Precio de venta» y la búsqueda del
     * margen.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  int  $article_id
     * @param  array  $payload  [columna => valor] que se le pisan a una copia del artículo.
     * @return float|null  null si no se pudo calcular o si el precio no es positivo.
     */
    public static function simular_precio(ContextoDeCargaIa $contexto, int $article_id, array $payload)
    {
        $precio = null;

        DB::beginTransaction();

        try {

            $precio = self::precio_dentro_de_la_transaccion($contexto, $article_id, $payload);

        } catch (\Throwable $e) {

            $precio = null;
        }

        DB::rollBack();

        return is_null($precio) || $precio <= 0 ? null : $precio;
    }

    /** Columnas que la simulación de un ALTA nunca copia: identidad, fechas y las que encolan sincronizaciones externas. */
    const COLUMNAS_QUE_NO_SE_SIMULAN = [
        'id', 'user_id', 'created_at', 'updated_at', 'deleted_at', 'embedding',
        'mercado_libre', 'me_li_id', 'disponible_tienda_nube', 'tiendanube_product_id',
    ];

    /**
     * Si la tabla `articles` admite deshacer una inserción: null hasta que se consulta, una vez por proceso.
     *
     * @var bool|null
     */
    protected static $articulos_es_transaccional = null;

    /**
     * El precio de venta que tendría un artículo que TODAVÍA NO EXISTE, calculado por el sistema y sin dejar nada.
     *
     * Misión asistente-diario-20261225 (AC1; Truvari, conv. 226: «Cerveza Corona Cero pack x 24» quedó en $ 1.254.000 y la
     * tarjeta del alta no había mostrado ningún precio). `simular_precio()` necesita un artículo guardado; acá se inserta
     * una fila provisoria dentro de una transacción que SIEMPRE se deshace (también ante una excepción).
     *
     * La fila se inserta con el constructor de consultas y el cálculo corre sin eventos: no se despacha el embedding
     * (ArticleObserver) ni ninguna sincronización. Si el motor de `articles` no es InnoDB no hay forma de deshacer la
     * inserción, así que no se inserta nada y la tarjeta sale sin el número.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payload  El payload del alta ([columna => valor]); lo que no es columna de `articles` se ignora.
     * @return float|null  null si no se pudo calcular, si el precio no es positivo o si la tabla no es transaccional.
     */
    public static function simular_precio_de_alta(ContextoDeCargaIa $contexto, array $payload)
    {
        if (!self::tabla_de_articulos_es_transaccional()) {

            return null;
        }

        // Las columnas reales de la tabla que la propuesta trae con un valor.
        $fila = [];

        $columnas = array_diff(Schema::getColumnListing('articles'), self::COLUMNAS_QUE_NO_SE_SIMULAN);

        foreach ($columnas as $columna) {

            if (!isset($payload[$columna]) || !is_scalar($payload[$columna]) || $payload[$columna] === '') {

                continue;
            }

            $fila[$columna] = is_bool($payload[$columna]) ? (int) $payload[$columna] : $payload[$columna];
        }

        $fila['user_id'] = $contexto->owner_id;

        $precio = null;

        // El nivel de antes: si algo de adentro deja una transacción abierta, se deshace también.
        $nivel = DB::transactionLevel();

        DB::beginTransaction();

        try {

            $precio = Article::withoutEvents(function () use ($contexto, $fila) {

                $id = DB::table('articles')->insertGetId($fila);

                return self::precio_dentro_de_la_transaccion($contexto, (int) $id, []);
            });

        } catch (\Throwable $e) {

            Log::warning('No se pudo simular el precio de un alta: '.$e->getMessage());

            $precio = null;

        } finally {

            DB::rollBack($nivel);
        }

        return is_null($precio) || $precio <= 0 ? null : $precio;
    }

    /**
     * ¿La tabla `articles` es InnoDB? Es la condición para insertar una fila provisoria: en MyISAM el rollback no la borra
     * y la simulación dejaría artículos fantasma en el catálogo del cliente.
     *
     * @return bool  false también si no se puede averiguar.
     */
    protected static function tabla_de_articulos_es_transaccional(): bool
    {
        if (is_null(self::$articulos_es_transaccional)) {

            try {

                $tabla = DB::selectOne(
                    'select engine as motor from information_schema.tables where table_schema = ? and table_name = ?',
                    [DB::getDatabaseName(), DB::getTablePrefix().'articles']
                );

                self::$articulos_es_transaccional = !is_null($tabla) && strtolower((string) $tabla->motor) === 'innodb';

            } catch (\Throwable $e) {

                return false;
            }
        }

        return self::$articulos_es_transaccional;
    }

    /**
     * Busca el margen (2 decimales) que deja el precio guardado más cercano al pedido.
     *
     * Búsqueda binaria sobre centésimas enteras k de 0 a 99.999: el menor k con P(k) >= objetivo y, después, el más
     * cercano entre ese y el anterior (empate: el que no deja el precio por debajo). Son a lo sumo 19 simulaciones,
     * todas en una transacción que se deshace.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  object  $fila  El artículo tal como lo ubicó la edición (id, price, aplicar_iva…).
     * @param  array  $payload  Los campos que cambia la edición, ya validados y sin `percentage_gain`.
     * @param  mixed  $objetivo  El precio final que pidió la persona.
     * @return array  `['margen' => float, 'precio' => float, 'exacto' => bool, 'lleva_iva' => bool]` o un error de carga.
     */
    public static function margen_para(ContextoDeCargaIa $contexto, $fila, array $payload, $objetivo)
    {
        if (!is_numeric($objetivo) || (float) $objetivo <= 0) {

            return RespuestaDeCargaIa::error('precio_final_objetivo tiene que ser un número mayor que cero (el precio de venta final que pide la persona). Volvé a llamar con ese número.');
        }

        $objetivo = round((float) $objetivo, 2);

        $articulo = Article::find((int) $fila->id);

        if (is_null($articulo)) {

            return RespuestaDeCargaIa::error('No encontré el artículo para calcular el margen.');
        }

        // El precio manual manda tal cual: el margen no lo mueve.
        $precio_manual = array_key_exists('price', $payload) ? (float) $payload['price'] : (float) $articulo->price;

        if ($precio_manual > 0) {

            return RespuestaDeCargaIa::error('El artículo "'.$articulo->name.'" tiene precio manual ('.FormatoIaHelper::monto($precio_manual).'): el margen no mueve su precio. '
                .'Para que quede en '.FormatoIaHelper::monto($objetivo).' hay que cambiar el precio manual; preguntale a la persona si quiere eso.');
        }

        // Las simulaciones ya hechas: centésimas de margen => precio (null si no se pudo calcular).
        $memoria = [];

        $precio_con = function ($centesimas) use ($contexto, $articulo, $payload, &$memoria) {

            if (!array_key_exists($centesimas, $memoria)) {

                $con_el_margen = array_merge($payload, ['percentage_gain' => round($centesimas / 100, 2)]);

                $memoria[$centesimas] = self::precio_dentro_de_la_transaccion($contexto, (int) $articulo->id, $con_el_margen);
            }

            return $memoria[$centesimas];
        };

        $precio_en_cero = null;
        $precio_en_tope = null;
        $centesimas = null;

        DB::beginTransaction();

        try {

            $precio_en_cero = $precio_con(0);
            $precio_en_tope = $precio_con(self::MARGEN_MAXIMO_EN_CENTESIMAS);

            if (!is_null($precio_en_cero) && !is_null($precio_en_tope) && $precio_en_cero < $objetivo - self::TOLERANCIA_DE_EXACTO && $precio_en_tope >= $objetivo) {

                // $bajo: centésimas cuyo precio queda por debajo del pedido; $alto: las que lo alcanzan.
                $bajo = 0;
                $alto = self::MARGEN_MAXIMO_EN_CENTESIMAS;

                while ($alto - $bajo > 1) {

                    $medio = intdiv($bajo + $alto, 2);

                    $precio_medio = $precio_con($medio);

                    if (is_null($precio_medio)) {

                        break;
                    }

                    if ($precio_medio >= $objetivo) {

                        $alto = $medio;

                    } else {

                        $bajo = $medio;
                    }
                }

                // El más cercano entre el que alcanza y el anterior; empate: el que no queda por debajo.
                $centesimas = $alto;

                if (!is_null($precio_con($alto)) && !is_null($precio_con($bajo)) && abs($precio_con($bajo) - $objetivo) < abs($precio_con($alto) - $objetivo)) {

                    $centesimas = $bajo;
                }
            }

        } catch (\Throwable $e) {

            $centesimas = null;
            $precio_en_cero = null;
        }

        DB::rollBack();

        if (is_null($precio_en_cero) || is_null($precio_en_tope)) {

            return RespuestaDeCargaIa::error('No pude calcular el precio de este artículo con el sistema, así que no puedo buscar el margen. Decile a la persona que lo cargue desde la ficha.');
        }

        // El margen no mueve el precio (costo de lista con IVA del proveedor, sin costo…).
        if (abs($precio_en_tope - $precio_en_cero) < self::TOLERANCIA_DE_EXACTO) {

            return RespuestaDeCargaIa::error('El precio de este artículo no sale de su margen (con margen 0 o con margen alto queda igual en '.FormatoIaHelper::monto($precio_en_cero)
                .'): no puedo llegar a '.FormatoIaHelper::monto($objetivo).' con el margen. Preguntale a la persona si quiere fijarlo como precio manual.');
        }

        // Con margen 0 ya supera lo pedido: nunca un margen negativo.
        if ($precio_en_cero > $objetivo + self::TOLERANCIA_DE_EXACTO) {

            return RespuestaDeCargaIa::error('Con margen 0 el artículo ya queda en '.FormatoIaHelper::monto($precio_en_cero).' (costo más impuestos): para venderlo a '
                .FormatoIaHelper::monto($objetivo).' habría que fijar un precio manual. Preguntale a la persona si quiere eso.');
        }

        if ($precio_en_tope < $objetivo - self::TOLERANCIA_DE_EXACTO) {

            return RespuestaDeCargaIa::error('Ni con el margen más alto ('.number_format(self::MARGEN_MAXIMO_EN_CENTESIMAS / 100, 2, ',', '.').' %) el artículo llega a '
                .FormatoIaHelper::monto($objetivo).' (queda en '.FormatoIaHelper::monto($precio_en_tope).'). Revisá con la persona si el número es ese.');
        }

        // El pedido coincide con el precio con margen 0 (o la búsqueda no pudo seguir): se queda en el margen 0.
        if (is_null($centesimas)) {

            $centesimas = 0;
        }

        $precio = $memoria[$centesimas];

        return [
            'margen'    => round($centesimas / 100, 2),
            'precio'    => $precio,
            'exacto'    => abs($precio - $objetivo) < self::TOLERANCIA_DE_EXACTO,
            'lleva_iva' => self::lleva_iva_en_el_precio($articulo, $contexto->owner, $payload),
        ];
    }

    /**
     * ¿Este artículo lleva IVA en el precio de venta? Es lo que decide si el asistente puede hablar del IVA: el IVA participa
     * del precio de la cuenta, el artículo lo aplica (o la cuenta es monotributista en cuenta sin migrar) y tiene una
     * alícuota gravada. Son las mismas condiciones con las que ArticlePricesHelper::aplicar_iva() lo suma.
     *
     * @param  \App\Models\Article  $article
     * @param  \App\Models\User|null  $owner
     * @param  array  $payload  Los cambios de la edición (pueden cambiar `aplicar_iva` o `iva_id`).
     * @return bool
     */
    public static function lleva_iva_en_el_precio($article, $owner, array $payload = []): bool
    {
        $copia = clone $article;

        foreach (['aplicar_iva', 'iva_id'] as $columna) {

            if (array_key_exists($columna, $payload)) {

                $copia->{$columna} = $payload[$columna];
            }
        }

        if (!ArticlePricesHelper::el_iva_participa_del_precio($owner)) {

            return false;
        }

        if (!$copia->aplicar_iva && !ArticlePricesHelper::es_monotributista_para_costeo($owner)) {

            return false;
        }

        ArticlePricesHelper::cargar_iva_vigente($copia);

        return ArticlePricesHelper::hasIva($copia);
    }

    /**
     * El precio de una copia del artículo con los cambios, SIN abrir ni cerrar transacción: lo llama quien ya abrió una
     * (margen_para() la comparte entre todas las simulaciones). Cada llamada parte de una copia nueva de la base.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  int  $article_id
     * @param  array  $payload
     * @return float|null  null si no existe el artículo.
     */
    protected static function precio_dentro_de_la_transaccion(ContextoDeCargaIa $contexto, int $article_id, array $payload)
    {
        $copia = Article::find($article_id);

        if (is_null($copia)) {

            return null;
        }

        foreach ($payload as $columna => $valor) {

            $copia->{$columna} = $valor;
        }

        ArticleHelper::setFinalPrice_sin_historial($copia, $contexto->owner_id, $contexto->owner, null, false);

        return round((float) $copia->final_price, 2);
    }
}
