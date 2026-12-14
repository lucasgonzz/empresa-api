<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\DesglosePrecioHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\VentaEnDolaresHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Models\Moneda;
use App\Models\PriceType;
use Illuminate\Support\Facades\Log;

class ArticlePriceTypeMonedaHelper {

    // Solo adjunto los datos que vienen del front, no calculo ningun precio ni porcentaje
    static function attach_price_type_monedas($article, $price_type_monedas, $user = null, $price_types = null) {
        $argumentos = func_get_args();
        return \App\Services\HistorialPreciosService::ejecutar([(int) $article->id], null, 'ficha_moneda', function () use ($argumentos) {
            return call_user_func_array([self::class, 'attach_price_type_monedas_sin_historial'], $argumentos);
        });
    }

    static function attach_price_type_monedas_sin_historial($article, $price_type_monedas, $user = null, $price_types = null) {

        if (empty($price_type_monedas)) return;

        if (!$user) {
            $user = UserHelper::user();
        }

        // $cost = $article->cost;

        // $cost = ArticlePricesHelper::aplicar_iva($article, $cost, $user);

        /*
         * La lista «Precio final» (misión prueba-listas-siempre, 3/11/2026): sus filas por moneda son
         * un espejo del precio del artículo, así que lo que la persona edita en esa tarjeta se
         * escribe en el ARTÍCULO (margen y precio manual) y el espejo vuelve a escribir las filas al
         * recalcular. Ver write_through_precio_final() y ArticleHelper::espejar_lista_precio_final().
         */
        $lista_precio_final = PriceTypeHelper::lista_precio_final((int) $article->user_id);

        /*
         * Misión venta-en-dolares (14/12/2026): en una cuenta híbrida (vende en dólares sin la extensión) los
         * pesos los manda la pivot y las filas por moneda se guardan con otra regla (ver
         * guardar_fila_de_la_ficha_hibrida()). La lista «Precio final» sigue por su camino de siempre.
         */
        $hibrido = UserHelper::listas_en_dolares_sobre_pesos($user);
        $dueno_hibrido = $hibrido ? \App\Models\User::find($article->user_id) : null;

        foreach ($price_type_monedas as $ptm) {

            $moneda_id = $ptm['moneda_id'];

            if (
                $hibrido
                && !is_null($dueno_hibrido)
                && (is_null($lista_precio_final) || (int) $ptm['price_type_id'] !== (int) $lista_precio_final->id)
            ) {
                self::guardar_fila_de_la_ficha_hibrida($article, $dueno_hibrido, $ptm);
                continue;
            }

            if (!is_null($lista_precio_final) && (int) $ptm['price_type_id'] === (int) $lista_precio_final->id) {
                $final_price_payload = collect($price_types)->firstWhere('id', $lista_precio_final->id);
                $preference = CatalogoPorListaHelper::sanear_booleano($final_price_payload['pivot']['use_provider_margin'] ?? null);
                if (is_null($preference)) {
                    $preference = ArticlePriceTypeHelper::provider_margin_preference($article, $lista_precio_final->id);
                }

                self::write_through_precio_final($article, $user, $ptm, (int) $moneda_id, $preference);
            }
            
            $setear_precio_final = 0;

            if (
                isset($ptm['setear_precio_final'])
                && (
                    $ptm['setear_precio_final'] == 1
                    || $ptm['setear_precio_final'] == '1'
                )
            ) {

                $setear_precio_final = 1;
            }

            

            $cotizar_desde_otra_moneda = 0;

            if (
                isset($ptm['cotizar_desde_otra_moneda'])
                && (
                    $ptm['cotizar_desde_otra_moneda'] == 1
                    || $ptm['cotizar_desde_otra_moneda'] == '1'
                )
            ) {
                $cotizar_desde_otra_moneda = 1;
            }

            $percentage = (float)$ptm['percentage'];
            $final_price = (float)$ptm['final_price'];

            $article->price_type_monedas()->updateOrCreate(
                [
                    'price_type_id' => $ptm['price_type_id'],
                    'moneda_id'     => $moneda_id,
                ],
                [
                    'percentage'                     => $percentage,
                    'final_price'                    => $final_price,
                    'setear_precio_final'            => $setear_precio_final,
                    'cotizar_desde_otra_moneda'      => $cotizar_desde_otra_moneda,
                ]
            );
        }
    }
        
    /*
        Con las relaciones y valores ya almacenados por attach_price_type_monedas, calculo y guardo el precio final.
        Recibo el costo SEGUN LA CONDICION FISCAL de la cuenta, no "con IVA" (prompt 379/02: hasta ese
        prompt el docblock decia "con iva", literalmente falso desde el grupo 231 para las cuentas
        migradas). Ver ArticlePricesHelper::iva_va_al_costo(): para una cuenta MIGRADA (RRII o MT) el
        costo llega NETO de este paso; para una cuenta legacy con aplicar_iva_al_costo=1 llega CON el
        IVA ya adentro. Ojo: desde el 21/8/2026 el costo de un MT migrado ya trae el IVA que pago
        adentro por otro motivo -se guarda tal cual se cargo- pero el pipeline no le suma ninguno
        (se lo suma antes ArticleHelper::aplicar_descuentos_e_iva(), al calcular costo_real). Por eso
        el parametro se llama `$cost_base` (generico), no `$cost_sin_iva` ni `$cost_con_iva`:
        ninguno de esos dos nombres es cierto siempre, y un nombre que miente en la mitad de los
        casos es peor que uno generico.
        El IVA se aplica adentro, en calc_normal(), con el MISMO criterio que el otro camino de listas
        (ArticlePricesHelper::aplicar_precios_segun_listas_de_precios()): despues del margen, solo si
        iva_va_al_costo($user) da false, y solo para las entradas cuyo precio se calcula desde el costo
        (las de setear_precio_final = 1 ya traen el precio armado a mano, con el IVA que corresponda
        adentro, y no se tocan). Los dos caminos de listas TIENEN que decidir el IVA igual -- si se
        cambia el criterio de uno, cambiar el otro.

        Orden IVA vs. cotizacion (verificado, no es un supuesto): el IVA se aplica DESPUES de
        $get_cost_for_moneda() (que solo multiplica/divide por el tipo de cambio). Es indistinto
        matematicamente porque ninguna de las dos operaciones redondea -- $get_cost_for_moneda() es
        una multiplicacion/division pura y ArticlePricesHelper::aplicar_iva() tampoco llama a
        Numbers::redondear() ni a round() en ningun punto de esta cadena (el unico uso de Numbers aca
        es para texto de $des, que esta funcion ni arma). Sin redondeo intermedio, (costo x tipo de
        cambio) x (1 + iva) y (costo x (1 + iva)) x tipo de cambio dan bit a bit el mismo resultado.
    */
    /**
     * Recalcula los precios por lista y moneda, y despues ESPEJA el precio en pesos de cada lista
     * en la pivot `article_price_type`.
     *
     * 🔴 POR QUE EL ESPEJO, Y POR QUE ACA. `ArticleHelper` elige entre este helper y
     * `ArticlePricesHelper::aplicar_precios_segun_listas_de_precios()` con un if/else EXCLUYENTE
     * sobre la extension `ventas_en_dolares`. O sea que en una cuenta con la extension prendida la
     * pivot `article_price_type` no se volvia a escribir NUNCA — y esa pivot es la que lee la
     * TIENDA (`tienda-api`, `ArticleHelper::checkPriceTypes()`).
     *
     * Consecuencia, medida en pantalla el 30/8/2026 sobre la demo: se le subio el costo un 20% al
     * articulo 45, `price_type_monedas` paso de 10.116,80 a 12.140,15 (y el ERP mostro el numero
     * nuevo), la pivot quedo en 10.429,69, y **la tienda siguio publicando 10.429,69**. No es que
     * tardara en actualizarse: no se actualizaba nunca. Cualquier comercio con `ventas_en_dolares`
     * prendida estaba publicando en su tienda precios distintos de los de su sistema, sin ninguna
     * señal en pantalla.
     *
     * ⚠️ SE ARREGLA DE ESTE LADO Y NO EN LA TIENDA, a proposito. Las dos puntas nunca llegan a
     * produccion al mismo tiempo: `empresa` sale por release a los 40 clientes y cada `tienda` la
     * despliega Lucas a mano, cliente por cliente. Si el arreglo fuera "que la tienda lea
     * price_type_monedas", cada cliente seguiria publicando mal hasta que le toque su despliegue.
     * Espejando acá, **la tienda no se toca**: sigue leyendo exactamente la misma columna de
     * siempre, y empieza a ver el numero correcto apenas el comercio actualiza su ERP.
     *
     * El espejo va envolviendo al calculo y no adentro, porque el calculo tiene varios `return` y
     * `continue`: envolviendolo, ningun camino de salida se puede olvidar de espejar.
     *
     * @param mixed $article Articulo con `price_type_monedas` cargada.
     * @param mixed $_cost   Costo base, o null.
     * @param mixed $user    Dueño de la cuenta.
     *
     * @return void
     */
    public static function aplicar_precios_por_price_type_y_moneda($article, $_cost, $user)
    {
        self::calcular_precios_por_price_type_y_moneda($article, $_cost, $user);

        self::espejar_precio_en_pesos_en_la_pivot($article, PriceTypeHelper::lista_precio_final($user));
    }

    /**
     * Lo que la persona edita en la tarjeta de la lista «Precio final» de una cuenta con precios por
     * moneda se escribe en el artículo (misión prueba-listas-siempre, 3/11/2026, decisión D2):
     *
     *  - el `percentage` de la fila que se edita → `articles.percentage_gain`;
     *  - `setear_precio_final` + `final_price` de esa misma fila → `articles.price` (o null al
     *    destildar), llevado a la moneda del artículo si la fila está en otra.
     *
     * Solo la fila SIN el tilde «Cotizar desde la otra moneda» (PriceTypeHelper::moneda_que_se_cotiza(),
     * la regla de Lucas), que es la única que la tarjeta deja editar. Casi siempre coincide con la
     * moneda nativa del artículo; la excepción es un artículo en pesos de un dueño que NO cotiza: la
     * tarjeta edita la fila en dólares y el manual del artículo, que está en pesos, se convierte con el
     * dólar de la cuenta. Y SOLO si el valor que llega difiere del que esa fila tiene GUARDADO: la ficha manda
     * siempre todas las filas, también cuando la persona editó el margen del artículo en el recuadro
     * de siempre (una sola lista: la tarjeta ni se dibuja); si se tomara el valor del espejo viejo se
     * pisaría lo que acaba de escribir. Un cambio en la fila se persiste en el artículo en el acto:
     * setFinalPrice() corre después, lee el modelo y espeja.
     *
     * @param  mixed  $article
     * @param  mixed  $user
     * @param  array  $ptm        Una fila del request: price_type_id, moneda_id, percentage, final_price, setear_precio_final.
     * @param  int    $moneda_id
     * @param  int|null $provider_margin_preference  Preferencia explícita de la lista o modo anterior.
     * @return void
     */
    private static function write_through_precio_final($article, $user, array $ptm, $moneda_id, $provider_margin_preference)
    {
        $owner = (!is_null($user) && !is_null($user->owner_id)) ? \App\Models\User::find($user->owner_id) : $user;

        if (is_null($owner) || $moneda_id === PriceTypeHelper::moneda_que_se_cotiza($owner)) {
            return;
        }

        $guardada = $article->price_type_monedas()
                            ->where('price_type_id', $ptm['price_type_id'])
                            ->where('moneda_id', $moneda_id)
                            ->first();

        $percentage = (!isset($ptm['percentage']) || $ptm['percentage'] === '' || is_null($ptm['percentage']))
                        ? null
                        : (float) $ptm['percentage'];

        $final_price = (!isset($ptm['final_price']) || $ptm['final_price'] === '' || is_null($ptm['final_price']))
                        ? null
                        : (float) $ptm['final_price'];

        $setear = isset($ptm['setear_precio_final']) && ($ptm['setear_precio_final'] == 1 || $ptm['setear_precio_final'] == '1');

        $percentage_guardado = (is_null($guardada) || is_null($guardada->percentage)) ? null : (float) $guardada->percentage;
        $final_guardado      = (is_null($guardada) || is_null($guardada->final_price)) ? null : (float) $guardada->final_price;
        $setear_guardado     = !is_null($guardada) && (int) $guardada->setear_precio_final === 1;

        $cambio = false;

        if ((!$setear || !is_null($provider_margin_preference)) && self::distinto($percentage, $percentage_guardado)) {
            $article->percentage_gain = $percentage;
            $cambio = true;
        }

        if ($setear !== $setear_guardado || ($setear && self::distinto($final_price, $final_guardado))) {

            $precio_del_articulo = $final_price;

            // La fila editada está en dólares y el precio del artículo en pesos (ver el docblock).
            if ($setear && !is_null($final_price)) {
                $precio_del_articulo = PriceTypeHelper::precio_en_moneda(
                    $final_price,
                    $moneda_id,
                    PriceTypeHelper::moneda_nativa_del_precio($article, $owner),
                    $owner->dollar
                );
            }

            // Sin dólar en la cuenta no hay cómo convertir: el precio queda como está, nunca en $0.
            $sin_cotizacion = $setear && !is_null($final_price) && is_null($precio_del_articulo);

            if (!$sin_cotizacion) {

                $article->price = $setear ? (is_null($precio_del_articulo) ? null : round($precio_del_articulo, 2)) : null;

                // Un precio fijado a mano no convive con un margen del artículo (setFinalPrice() lo
                // borraría): ver ArticlePriceTypeHelper::write_through_precio_final().
                if ($setear && is_null($provider_margin_preference)) {
                    $article->percentage_gain = null;
                }

                $cambio = true;
            }
        }

        if ($cambio) {
            $article->save();
        }
    }

    /**
     * @param  float|null  $a
     * @param  float|null  $b
     * @return bool
     */
    private static function distinto($a, $b)
    {
        if (is_null($a) || is_null($b)) {
            return !(is_null($a) && is_null($b));
        }

        return abs((float) $a - (float) $b) > 0.000001;
    }

    /* ------------------------------------------------------------------------------------------
     * Cuenta HÍBRIDA (misión venta-en-dolares, 14/12/2026, D3): vende en dólares SIN la extensión.
     *
     * Los pesos los calcula el motor en pesos de siempre (margen, percepciones, IVA, redondeo) y escribe
     * la pivot `article_price_type`, que es la que lee la tienda. Estos métodos agregan los dólares POR
     * ENCIMA, en `article_price_type_monedas`, sin tocar el motor legado de más arriba.
     * ---------------------------------------------------------------------------------------- */

    /**
     * Ediciones de la fila de la moneda nativa (pesos) hechas por la ficha, pendientes de pasar a la
     * pivot: `[article_id => [price_type_id => ['percentage', 'final_price', 'setear']]]`.
     *
     * La ficha guarda las filas por moneda ANTES que la pivot (ArticleController::update), y la pivot se
     * escribe con lo que trae el request (el valor viejo), así que lo editado en pesos se anota acá y
     * setFinalPrice() lo aplica sobre la pivot justo antes del motor en pesos.
     *
     * @var array
     */
    protected static $ediciones_nativas = array();

    /**
     * Guarda UNA fila por moneda que manda la ficha en una cuenta híbrida.
     *
     *  - Fila de la moneda nativa (pesos): lo que se edita (margen, precio fijo, tilde de manual) se anota
     *    para la pivot, que es la autoridad de los pesos; el motor en pesos lo usa. Si la fila lleva
     *    «cotizar desde la otra moneda» no se anota nada: sus pesos salen de los dólares.
     *  - Fila de la otra moneda: se guarda tal cual (margen propio, precio fijo o cotizada).
     *  - Un `percentage` o `final_price` vacío ('' o null) NO pisa lo guardado: `(float) ''` es 0 y
     *    dejaría el precio de la lista en el costo.
     *
     * @param  mixed  $article  El artículo.
     * @param  mixed  $owner    El dueño de la cuenta.
     * @param  array  $ptm      Una fila del request: price_type_id, moneda_id, percentage, final_price, setear_precio_final, cotizar_desde_otra_moneda.
     * @return void
     */
    private static function guardar_fila_de_la_ficha_hibrida($article, $owner, array $ptm)
    {
        $price_type_id = (int) $ptm['price_type_id'];
        $moneda_id     = (int) $ptm['moneda_id'];

        $nativa = (int) PriceTypeHelper::moneda_nativa_del_precio($article, $owner);

        // Lo que ya está guardado de esta fila (null si la fila no existe todavía).
        $guardada = $article->price_type_monedas()
                            ->where('price_type_id', $price_type_id)
                            ->where('moneda_id', $moneda_id)
                            ->first();

        $vacio = function ($valor) {
            return !isset($valor) || $valor === '' || is_null($valor);
        };

        $percentage  = $vacio(isset($ptm['percentage']) ? $ptm['percentage'] : null) ? null : (float) $ptm['percentage'];
        $final_price = $vacio(isset($ptm['final_price']) ? $ptm['final_price'] : null) ? null : (float) $ptm['final_price'];

        $setear = isset($ptm['setear_precio_final']) && ($ptm['setear_precio_final'] == 1 || $ptm['setear_precio_final'] == '1');
        $cotiza = isset($ptm['cotizar_desde_otra_moneda']) && ($ptm['cotizar_desde_otra_moneda'] == 1 || $ptm['cotizar_desde_otra_moneda'] == '1');

        /*
         * Normalización D3.3 (hallazgo H1 de la ronda 1): PriceTypeMonedas.vue arma, cuando el artículo que tiene
         * en memoria no trae filas por moneda, la fila en PESOS con «cotizar desde la otra moneda» marcado y
         * margen y precio vacíos. Nadie eligió ese tilde: si se respetara, los pesos (y con ellos la pivot que lee
         * la tienda) pasarían a salir de los dólares, salteando margen, redondeo y percepciones.
         *
         * Regla: la fila de la moneda NATIVA que llega con el tilde y SIN valores propios (percentage y final_price
         * vacíos) sólo conserva el tilde si la fila ya estaba guardada con él (el usuario lo eligió antes). Una fila
         * nueva, o guardada sin el tilde, llega con el tilde de fábrica y se guarda SIN él. Elegirlo a propósito
         * sobre una fila con valores (la ficha manda los de la base) sigue funcionando como siempre.
         */
        if ($cotiza && $moneda_id === $nativa && is_null($percentage) && is_null($final_price)
            && (is_null($guardada) || (int) $guardada->cotizar_desde_otra_moneda !== 1)) {
            $cotiza = false;
        }

        if ($moneda_id === $nativa && !$cotiza) {

            if (is_null($guardada)) {
                /*
                 * Fila nativa que todavía no existe (ALTA, o ficha sin filas): manda sobre la pivot de la lista si
                 * trae valores propios, igual que la edición de una fila guardada. Sin valores (la fila «de fábrica»
                 * ya quedó normalizada arriba) no manda: la pivot sigue siendo la del motor en pesos.
                 */
                $cambio = $setear ? !is_null($final_price) : !is_null($percentage);
            } else {

                $percentage_guardado = is_null($guardada->percentage) ? null : (float) $guardada->percentage;
                $final_guardado      = is_null($guardada->final_price) ? null : (float) $guardada->final_price;
                $setear_guardado     = (int) $guardada->setear_precio_final === 1;

                $cambio = $setear !== $setear_guardado
                    || (!$setear && !is_null($percentage) && self::distinto($percentage, $percentage_guardado))
                    || ($setear && !is_null($final_price) && self::distinto($final_price, $final_guardado));
            }

            if ($cambio) {
                self::$ediciones_nativas[(int) $article->id][$price_type_id] = array(
                    'percentage'  => $percentage,
                    'final_price' => $final_price,
                    'setear'      => $setear,
                );
            }
        }

        $article->price_type_monedas()->updateOrCreate(
            array(
                'price_type_id' => $price_type_id,
                'moneda_id'     => $moneda_id,
            ),
            array(
                'percentage'                => is_null($percentage) ? (is_null($guardada) ? null : $guardada->percentage) : $percentage,
                'final_price'               => is_null($final_price) ? (is_null($guardada) ? null : $guardada->final_price) : $final_price,
                'setear_precio_final'       => $setear ? 1 : 0,
                'cotizar_desde_otra_moneda' => $cotiza ? 1 : 0,
            )
        );
    }

    /**
     * Pasa a la pivot lo que la ficha editó en la fila en pesos de cada lista (ver $ediciones_nativas) y
     * olvida lo anotado. Lo llama ArticleHelper::setFinalPrice() antes del motor en pesos, sólo en una
     * cuenta híbrida.
     *
     *  - Con precio fijo: la pivot queda manual con ese precio.
     *  - Sin precio fijo: la pivot queda con el margen editado (el motor en pesos recalcula el precio).
     *
     * @param  mixed  $article  El artículo que se va a recalcular.
     * @return void
     */
    public static function aplicar_ediciones_pendientes_a_la_pivot($article)
    {
        $article_id = (int) $article->id;

        if (!isset(self::$ediciones_nativas[$article_id])) {
            return;
        }

        $ediciones = self::$ediciones_nativas[$article_id];

        unset(self::$ediciones_nativas[$article_id]);

        foreach ($ediciones as $price_type_id => $edicion) {

            $columnas = array('setear_precio_final' => $edicion['setear'] ? 1 : 0);

            if ($edicion['setear']) {
                if (!is_null($edicion['final_price'])) {
                    $columnas['final_price'] = $edicion['final_price'];
                }
            } else if (!is_null($edicion['percentage'])) {
                $columnas['percentage'] = $edicion['percentage'];
            }

            // Sólo si el artículo está atado a la lista (no se ata desde acá).
            ArticlePricesHelper::escribir_pivot_de_lista($article, $price_type_id, $columnas, false);
        }

        // El motor en pesos puede recibir este mismo modelo con la relación cargada.
        $article->unsetRelation('price_types');
    }

    /**
     * Lleva un monto de una moneda a la otra con el dólar de la cuenta (pesos / dólar = dólares;
     * dólares x dólar = pesos). Null si el monto es null o hay que dividir por un dólar sin cargar.
     *
     * @param  float|null  $monto
     * @param  int         $moneda_origen   1 pesos, 2 dólares.
     * @param  int         $moneda_destino  1 pesos, 2 dólares.
     * @param  float       $rate            `users.dollar`.
     * @return float|null
     */
    private static function convertir_monto($monto, $moneda_origen, $moneda_destino, $rate)
    {
        if (is_null($monto)) {
            return null;
        }

        if ((int) $moneda_origen === (int) $moneda_destino) {
            return (float) $monto;
        }

        if ($rate <= 0) {
            return null;
        }

        return (int) $moneda_destino === 2 ? (float) $monto / $rate : (float) $monto * $rate;
    }

    /**
     * La fila de `article_price_type_monedas` de una lista y moneda: la que el artículo ya tiene cargada o,
     * si falta, una nueva (se crea acá, una sola vez por artículo) con `cotizar_desde_otra_moneda` como se
     * pida. La fila nueva se suma a la relación en memoria para que el resto del request la vea.
     *
     * @param  mixed  $article
     * @param  int    $price_type_id
     * @param  int    $moneda_id
     * @param  int    $cotizar_al_crear  Valor de `cotizar_desde_otra_moneda` si hay que crearla.
     * @return \App\Models\ArticlePriceTypeMoneda
     */
    private static function fila_por_moneda($article, $price_type_id, $moneda_id, $cotizar_al_crear)
    {
        $fila = $article->price_type_monedas->first(function ($e) use ($price_type_id, $moneda_id) {
            return (int) $e->price_type_id === (int) $price_type_id && (int) $e->moneda_id === (int) $moneda_id;
        });

        if (!is_null($fila)) {
            return $fila;
        }

        $fila = $article->price_type_monedas()->create(array(
            'price_type_id'             => $price_type_id,
            'moneda_id'                 => $moneda_id,
            'percentage'                => null,
            'final_price'               => null,
            'setear_precio_final'       => 0,
            'cotizar_desde_otra_moneda' => $cotizar_al_crear,
        ));

        $article->price_type_monedas->push($fila);

        return $fila;
    }

    /**
     * Calcula la fila de UNA moneda de una lista por su cuenta, sin mirar su tilde de cotizar: o es un precio
     * fijado a mano (se conserva y se deriva el margen que implica) o sale del costo llevado a esa moneda
     * más el margen propio de la fila (o el del proveedor) y el IVA, con la misma cuenta que `calc_normal`
     * del motor por moneda. Sin costo ni dólar para llevarlo a la moneda, no toca nada.
     *
     * @param  mixed                               $article
     * @param  mixed                               $owner
     * @param  \App\Models\ArticlePriceTypeMoneda  $fila
     * @param  float|null                          $costo_en_su_moneda  Costo base ya llevado a la moneda de la fila (null = no se puede).
     * @param  float|null                          $provider_percentage Margen del proveedor si la lista lo usa.
     * @return void
     */
    private static function calcular_fila_por_su_cuenta($article, $owner, $fila, $costo_en_su_moneda, $provider_percentage)
    {
        if ((int) $fila->setear_precio_final === 1) {

            // Precio fijado a mano: el IVA que corresponda ya está adentro. Sólo se deriva el margen.
            if (!is_null($costo_en_su_moneda) && $costo_en_su_moneda > 0 && is_null($provider_percentage) && !is_null($fila->final_price)) {
                $fila->percentage = ((float) $fila->final_price - $costo_en_su_moneda) / $costo_en_su_moneda * 100;
            }

            self::guardar_entrada($fila);

            return;
        }

        if (is_null($costo_en_su_moneda) || $costo_en_su_moneda <= 0) {
            return;
        }

        $porcentaje = !is_null($provider_percentage) ? (float) $provider_percentage : (float) $fila->percentage;

        // Costo + margen + IVA (si no va al costo): la misma cuenta que calc_normal del motor por moneda.
        $fila->final_price = VentaEnDolaresHelper::precio_de_lista_desde_el_costo($article, $owner, $costo_en_su_moneda, $porcentaje);

        self::guardar_entrada($fila);
    }

    /**
     * Agrega los dólares por lista a una cuenta híbrida, DESPUÉS de que el motor en pesos calculó y escribió la
     * pivot `article_price_type` (que no se toca, salvo el caso de «cotizar los pesos desde los dólares»).
     * Por cada lista a la que el artículo está atado (menos «Precio final», que la espeja
     * ArticleHelper::espejar_lista_precio_final()):
     *
     *  1. Asegura las dos filas por moneda (nativa y otra).
     *  2. Fila NATIVA := copia de la pivot (precio, margen, tilde de manual), salvo que lleve «cotizar desde
     *     la otra moneda».
     *  3. Fila de la OTRA moneda: si cotiza, el precio nativo llevado con el dólar de la cuenta; si es manual,
     *     se conserva; si no, costo llevado a esa moneda + margen propio + IVA.
     *  4. Si la fila nativa lleva «cotizar desde la otra moneda» (el usuario pidió los pesos a partir de los
     *     dólares): la nativa sale de la otra convertida y SÓLO en ese caso se escribe la pivot.
     *
     * En modo lote (PreciosEnLote) registra en vez de guardar, como el motor por moneda.
     *
     * Devuelve, si se pidió el «?» de una lista en la moneda que NO es la nativa, el desglose de esa fila
     * (describir_lista_en_moneda()); si no, null y queda el del motor en pesos.
     *
     * @param  mixed     $article
     * @param  float|null $base_cost   Base de las listas (antes de margen e IVA) en la moneda nativa del precio.
     * @param  mixed     $user         El dueño (o un usuario que resuelve a él).
     * @param  int|null  $price_type_id_para_descripcion
     * @param  int|null  $moneda_id_para_descripcion
     * @return array|null
     */
    public static function aplicar_otra_moneda_sobre_la_pivot($article, $base_cost, $user, $price_type_id_para_descripcion = null, $moneda_id_para_descripcion = null)
    {
        $owner = (!is_null($user) && !is_null($user->owner_id)) ? \App\Models\User::find($user->owner_id) : $user;

        if (is_null($owner) || empty($article->id)) {
            return null;
        }

        $en_lote = PreciosEnLote::esta_activo();

        $rate   = (float) $owner->dollar;
        $nativa = (int) PriceTypeHelper::moneda_nativa_del_precio($article, $owner);
        $otra   = $nativa === 1 ? 2 : 1;

        $lista_precio_final = PriceTypeHelper::lista_precio_final($owner);

        // Fuera del modo lote el cálculo de arriba escribió con save()/updateExistingPivot: se relee.
        if ($en_lote) {
            $article->loadMissing('price_type_monedas');
            $article->loadMissing('price_types');
            $listas = $article->price_types->map(function ($lista) use ($article) {
                return PreciosEnLote::pivot_actual($article, $lista->id);
            })->filter()->values();
        } else {
            $article->load('price_type_monedas');
            $listas = $article->price_types()->get();
        }

        $base = (!is_null($base_cost) && (float) $base_cost > 0) ? (float) $base_cost : null;

        $ya_vistas = array();

        foreach ($listas as $lista) {

            $price_type_id = (int) $lista->id;

            // Un par repetido en la pivot (herencia): se toma la primera fila, como el catálogo.
            if (isset($ya_vistas[$price_type_id])) {
                continue;
            }

            $ya_vistas[$price_type_id] = true;

            if (!is_null($lista_precio_final) && $price_type_id === (int) $lista_precio_final->id) {
                continue;
            }

            $pivot = $lista->pivot;

            $fila_nativa = self::fila_por_moneda($article, $price_type_id, $nativa, 0);
            $fila_otra   = self::fila_por_moneda($article, $price_type_id, $otra, 1);

            $nativa_se_cotiza_desde_la_otra = (int) $fila_nativa->cotizar_desde_otra_moneda === 1;

            // Margen del proveedor si la lista lo usa (igual que el motor por moneda).
            $usa_margen_de_proveedor = ArticlePriceTypeHelper::provider_margin_preference($article, $price_type_id) === 1;
            $porcentaje_de_proveedor = $usa_margen_de_proveedor ? ArticlePriceTypeHelper::provider_margin_percentage($article) : null;

            $costo_otra   = is_null($base) ? null : self::convertir_monto($base, $nativa, $otra, $rate);
            $costo_nativa = $base;

            if (!$nativa_se_cotiza_desde_la_otra) {

                // 2. La fila nativa es la pivot.
                $fila_nativa->final_price         = is_null($pivot->final_price) ? null : (float) $pivot->final_price;
                $fila_nativa->percentage          = is_null($pivot->percentage) ? null : (float) $pivot->percentage;
                $fila_nativa->setear_precio_final = (int) $pivot->setear_precio_final === 1 ? 1 : 0;
                self::guardar_entrada($fila_nativa);

                // 3. La otra moneda.
                if ((int) $fila_otra->cotizar_desde_otra_moneda === 1) {

                    $fila_otra->final_price         = self::convertir_monto($fila_nativa->final_price, $nativa, $otra, $rate);
                    $fila_otra->setear_precio_final = 0;

                    if (!is_null($fila_otra->final_price) && !is_null($costo_otra) && $costo_otra > 0 && !$usa_margen_de_proveedor) {
                        $fila_otra->percentage = ((float) $fila_otra->final_price - $costo_otra) / $costo_otra * 100;
                    } else if (!is_null($fila_nativa->percentage)) {
                        $fila_otra->percentage = $fila_nativa->percentage;
                    }

                    self::guardar_entrada($fila_otra);

                } else {
                    self::calcular_fila_por_su_cuenta($article, $owner, $fila_otra, $costo_otra, $porcentaje_de_proveedor);
                }

                continue;
            }

            // 4. Los pesos salen de los dólares: la otra se calcula por su cuenta y la nativa la sigue.
            self::calcular_fila_por_su_cuenta($article, $owner, $fila_otra, $costo_otra, $porcentaje_de_proveedor);

            $final_nativo = self::convertir_monto($fila_otra->final_price, $otra, $nativa, $rate);

            if (is_null($final_nativo)) {
                continue;
            }

            $fila_nativa->final_price         = $final_nativo;
            $fila_nativa->setear_precio_final = 0;

            if (!is_null($costo_nativa) && $costo_nativa > 0 && !$usa_margen_de_proveedor) {
                $fila_nativa->percentage = ($final_nativo - $costo_nativa) / $costo_nativa * 100;
            }

            self::guardar_entrada($fila_nativa);

            // Único caso en que los dólares escriben la pivot: la pivot es lo que lee la tienda.
            ArticlePricesHelper::escribir_pivot_de_lista($article, $price_type_id, array('final_price' => $final_nativo), false);
        }

        // El motor en pesos puede recibir este mismo modelo con la relación cargada.
        if (!$en_lote) {
            $article->unsetRelation('price_types');
        }

        // El «?» de una lista en la moneda que no es la nativa: el desglose de la fila por moneda.
        if (!is_null($price_type_id_para_descripcion) && !is_null($moneda_id_para_descripcion)
            && (int) $moneda_id_para_descripcion === $otra && empty($article->cost_in_dollars)) {
            return self::describir_lista_en_moneda($article, $base_cost, $owner, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
        }

        return null;
    }

    /**
     * El espejo de la lista «Precio final» en `article_price_type_monedas` (misión
     * prueba-listas-siempre, 3/11/2026, decisión D3 del plan): la fila de la moneda NATIVA del
     * artículo lleva `articles.final_price` tal cual, y la otra se deriva con el dólar de la cuenta
     * (`users.dollar`) y queda marcada con `cotizar_desde_otra_moneda = 1`. Nativa = dólares si el
     * costo está en dólares y el dueño NO cotiza los precios a pesos (ahí `final_price` está en
     * dólares); pesos en cualquier otro caso. Así «Precio final» existe en los dos motores y da el
     * mismo número que el precio del artículo, en su moneda, y la cotización cruzada en la otra.
     *
     * El tilde «Cotizar desde la otra moneda» NO sigue a la moneda nativa: sigue la regla de Lucas
     * (PriceTypeHelper::moneda_que_se_cotiza()), igual que una fila nueva de `PriceTypeMonedas.vue`. El
     * número de cada fila no depende del tilde: esta lista no pasa por el motor por moneda.
     *
     * Las dos filas se crean si no existen (un INSERT por fila, una sola vez por artículo) y después
     * se actualizan por guardar_entrada(), que en modo lote las registra para el volcado en bloque.
     * Sin dólar en la cuenta (0 o null) la fila derivada queda en null: no se inventa una cotización.
     *
     * Lo llama ArticleHelper::espejar_lista_precio_final(), siempre DESPUÉS de
     * aplicar_precios_por_price_type_y_moneda() (que saltea esta lista).
     *
     * @param  mixed                 $article
     * @param  mixed                 $user         El dueño.
     * @param  \App\Models\PriceType $lista        La lista «Precio final».
     * @param  float|null            $final_price  `articles.final_price`, ya redondeado.
     * @param  float|null            $percentage   `articles.percentage_gain`.
     * @param  bool                  $manual       Si el artículo tiene precio manual.
     * @return void
     */
    public static function espejar_precio_final_en_monedas($article, $user, $lista, $final_price, $percentage, $manual)
    {
        $ars_id = 1;
        $usd_id = 2;

        $nativa = PriceTypeHelper::moneda_nativa_del_precio($article, $user);
        $rate   = (float) $user->dollar;

        $article->loadMissing('price_type_monedas');

        foreach (array($ars_id, $usd_id) as $moneda_id) {

            $entrada = $article->price_type_monedas->first(function ($e) use ($lista, $moneda_id) {
                return (int) $e->price_type_id === (int) $lista->id && (int) $e->moneda_id === (int) $moneda_id;
            });

            if (is_null($entrada)) {

                $entrada = $article->price_type_monedas()->create([
                    'price_type_id'             => $lista->id,
                    'moneda_id'                 => $moneda_id,
                    'percentage'                => null,
                    'final_price'               => null,
                    'setear_precio_final'       => 0,
                    'cotizar_desde_otra_moneda' => 0,
                ]);

                // Para que el resto del request (el espejo en pesos de la pivot, un segundo
                // recálculo) vea la fila sin volver a consultar.
                $article->price_type_monedas->push($entrada);
            }

            $es_nativa = (int) $moneda_id === (int) $nativa;

            if ($es_nativa) {
                $valor = $final_price;
            } else if (is_null($final_price) || $rate <= 0) {
                $valor = null;
            } else if ((int) $nativa === $ars_id) {
                $valor = (float) $final_price / $rate;
            } else {
                $valor = (float) $final_price * $rate;
            }

            $entrada->percentage                = $percentage;
            $entrada->final_price               = $valor;
            $se_cotiza = (int) $moneda_id === PriceTypeHelper::moneda_que_se_cotiza($user);

            $entrada->setear_precio_final       = (!$se_cotiza && $manual) ? 1 : 0;
            $entrada->cotizar_desde_otra_moneda = $se_cotiza ? 1 : 0;

            self::guardar_entrada($entrada);
        }
    }

    /**
     * Espeja en `article_price_type` el precio EN PESOS que quedo en `price_type_monedas`.
     *
     * La pivot ya es, para una cuenta sin `ventas_en_dolares`, el precio en pesos de la lista: acá
     * se le mantiene ese mismo significado en vez de inventarle uno nuevo. Quien la lee —la tienda,
     * los Excel para clientes, los PDF— sigue encontrando lo mismo que esperaba.
     *
     * ⚠️ Solo escribe la fila que YA existe (`updateExistingPivot`): si el articulo no esta atado a
     * esa lista, no se lo ata desde acá. Atar listas es otra decision y tiene su propio camino
     * (`ArticlePriceTypeHelper::attach_price_types`).
     *
     * @param mixed $article Articulo recien recalculado.
     *
     * @return void
     */
    private static function espejar_precio_en_pesos_en_la_pivot($article, $lista_precio_final = null)
    {
        $ars_id = 1;

        // La lista «Precio final» la espeja ArticleHelper::espejar_lista_precio_final() con el precio
        // final ya armado (misión prueba-listas-siempre, 3/11/2026): acá se saltea para no pisar la
        // pivot con una fila en pesos que todavía es la vieja.
        $id_precio_final = is_null($lista_precio_final) ? null : (int) $lista_precio_final->id;

        if (PreciosEnLote::esta_activo()) {

            /*
             * Modo lote (misión recalculo-precios-motor-rapido, 28/9/2026): el cálculo de arriba no
             * guardó nada todavía —registró sus entradas en PreciosEnLote, que las escribe al
             * volcar—, así que releer de la base traería los precios VIEJOS. Las entradas en
             * memoria son los mismos objetos que el cálculo acaba de modificar, o sea exactamente
             * lo que save() hubiera escrito: se filtran igual que la consulta de abajo (moneda
             * pesos), en el mismo orden (por id, el de la relación cargada). Ver
             * PreciosEnLote::registrar_moneda() por qué el valor crudo en memoria deja en la
             * pivot el mismo número que el releído.
             */
            $entradas = $article->price_type_monedas->filter(function ($entrada) use ($ars_id) {
                return (int) $entrada->moneda_id === $ars_id;
            });

        } else {

            /* Se relee de la base: el calculo de arriba guardo fila por fila con `save()`, y la
             * coleccion que traia el articulo en memoria puede no reflejar lo ultimo. */
            $entradas = $article->price_type_monedas()
                ->where('moneda_id', $ars_id)
                ->get();
        }

        /*
         * 🔴 NO sacar: un guardado de la ficha que no cambió NADA de las listas ni del costo no completa las
         * columnas de la pivot que estaban en NULL (misión guardar-sin-cambios-listas-y-costo-real). Golden-
         * Breeze tiene las monedas cargadas y la pivot vacía (nunca se espejó): abrir y guardar un artículo
         * sin tocar nada la llenaba (-100/0.00, 220.18/1108.00, ...) y el comparador del humo de
         * actualización marcaba DIFERENCIAS. Es el mismo criterio de la 4.3.72 para `base_margen*`: la
         * columna que estaba NULL vuelve a NULL; la que tenía valor se espeja como siempre, y cualquier cambio
         * real (costo, IVA, proveedor, el precio o el margen de una lista) hace que se espeje todo como
         * siempre. «Sin cambio» es sobre lo persistido (ver ArticlePricesHelper::listas_sin_cambio_en_el_guardado()).
         * Sólo la ficha toma la foto; importación y recálculo nunca entran por acá.
         */
        $conservar_nulls = !PreciosEnLote::esta_activo() && ArticlePricesHelper::listas_sin_cambio_en_el_guardado($article);

        foreach ($entradas as $entrada) {

            if (is_null($entrada->final_price)) {
                continue;
            }

            if (!is_null($id_precio_final) && (int) $entrada->price_type_id === $id_precio_final) {
                continue;
            }

            /* En modo lote (importación, PreciosEnLote) la fila se lee de la relación cargada y el
             * espejo se registra para escribirlo en bloque; fuera de él, como siempre. Registrarlo
             * es además lo que hace que PriceChangeController::store() vea, en ese modo, el precio
             * en pesos recién espejado y no el que la relación cargada traía de antes. */
            $en_lote = PreciosEnLote::esta_activo();

            $relacion = $en_lote
                            ? PreciosEnLote::pivot_actual($article, $entrada->price_type_id)
                            : $article->price_types()->find($entrada->price_type_id);

            /* Sin fila en la pivot no hay nada que espejar. No se crea: ver el docblock. */
            if (is_null($relacion)) {
                continue;
            }

            $columnas_del_pivot = [
                'final_price' => $entrada->final_price,
                'percentage'  => $entrada->percentage,
            ];

            if ($conservar_nulls) {

                $pivot_antes = ArticlePricesHelper::pivot_antes_del_guardado($article, $entrada->price_type_id);

                if (!is_null($pivot_antes)) {

                    // Las columnas que la pivot tenía en NULL vuelven a NULL (y se escribe el NULL: el
                    // attach de la ficha pudo haberles puesto el margen por defecto de la lista).
                    foreach (['final_price', 'percentage'] as $columna) {
                        if (is_null($pivot_antes[$columna])) {
                            $columnas_del_pivot[$columna] = null;
                        }
                    }
                }
            }

            if ($en_lote) {
                PreciosEnLote::registrar_pivot($article, $entrada->price_type_id, $columnas_del_pivot, false);
                continue;
            }

            $article->price_types()->updateExistingPivot($entrada->price_type_id, $columnas_del_pivot);
        }
    }

    /**
     * Lleva el costo base a la moneda de una entrada: es la cuenta de `$get_cost_for_moneda` de
     * calcular_precios_por_price_type_y_moneda(), sacada a un metodo para que la explicacion del
     * precio (describir_lista_en_moneda()) use exactamente la misma formula que el calculo.
     *
     * - costo cargado en dolares y entrada en pesos: se multiplica por el dolar de la cuenta;
     * - costo cargado en pesos y entrada en dolares: se divide por el dolar de la cuenta (si es > 0);
     * - cualquier otro caso (misma moneda, u otra moneda distinta de pesos/dolares): sin cambio.
     *
     * @param mixed $article   Articulo (se mira `cost_in_dollars`).
     * @param mixed $cost_base Costo base segun la condicion fiscal de la cuenta.
     * @param int   $moneda_id Moneda de la entrada (1 pesos, 2 dolares).
     * @param float $rate      Dolar de la cuenta (`users.dollar`).
     *
     * @return float
     */
    public static function costo_en_moneda($article, $cost_base, $moneda_id, $rate)
    {
        $ars_id = 1;
        $usd_id = 2;

        $cost = (float) $cost_base;

        if ($article->cost_in_dollars && $moneda_id == $ars_id) {
            $cost *= $rate;

        } else if ((int)$article->cost_in_dollars === 0 && $moneda_id == $usd_id) {

            if ($rate > 0) {
                $cost /= $rate;
            }
        }

        return $cost;
    }

    /**
     * Desglose paso a paso del precio de UNA lista en UNA moneda, para el boton "?" de la tarjeta
     * del modal del articulo en una cuenta con `ventas_en_dolares`.
     *
     * En esas cuentas ArticleHelper::setFinalPrice() no pasa por
     * ArticlePricesHelper::aplicar_precios_segun_listas_de_precios() (que es el que describe la
     * lista en las cuentas sin dolares), asi que sin este metodo el "?" abria el calculo del precio
     * final unico y nada de la lista.
     *
     * 🔴 SOLO LEE. Se llama despues de aplicar_precios_por_price_type_y_moneda(), cuando las
     * entradas de `price_type_monedas` ya tienen el porcentaje y el precio finales, y narra de donde
     * salieron. No calcula ni guarda nada: el precio que muestra es el que quedo guardado, y los
     * pasos intermedios usan las mismas cuentas que calc_normal() (costo_en_moneda() y
     * ArticlePricesHelper::aplicar_iva()). Si algun dia se cambia calc_normal(), esto se cambia con el.
     *
     * Las ramas espejan las del calculo:
     *   - la moneda se cotiza desde la otra (y la otra no): precio de la otra x/÷ el dolar de la cuenta;
     *   - precio fijado a mano (`setear_precio_final`): se informa y se deriva el margen resultante;
     *   - normal: costo en esa moneda + margen (+ IVA si corresponde);
     *   - sin costo base: solo se puede explicar la cotizacion cruzada de un precio fijado a mano.
     *
     * @param mixed $article       Articulo con `price_type_monedas` cargada (la misma que el calculo).
     * @param mixed $_cost         Costo base, el mismo que recibio aplicar_precios_por_price_type_y_moneda().
     * @param mixed $user          Dueño de la cuenta.
     * @param int   $price_type_id Lista pedida.
     * @param int   $moneda_id     Moneda pedida.
     *
     * @return array Lineas de DesglosePrecioHelper; vacio si la lista, la moneda o la entrada no existen.
     */
    public static function describir_lista_en_moneda($article, $_cost, $user, $price_type_id, $moneda_id)
    {
        $price_type_id = (int) $price_type_id;
        $moneda_id     = (int) $moneda_id;

        // El "?" de la lista «Precio final» es el desglose del precio final único, que setFinalPrice()
        // devuelve entero cuando de acá no sale nada (misión prueba-listas-siempre, 3/11/2026).
        $lista_precio_final = PriceTypeHelper::lista_precio_final($user);

        if (!is_null($lista_precio_final) && (int) $lista_precio_final->id === $price_type_id) {
            return [];
        }

        $grupo   = $article->price_type_monedas->where('price_type_id', $price_type_id);
        $entrada = $grupo->firstWhere('moneda_id', $moneda_id);

        // La lista se acota a la cuenta: el id viene de la URL.
        $price_type = PriceType::where('id', $price_type_id)->where('user_id', $user->id)->first();
        $moneda     = Moneda::find($moneda_id);

        if (is_null($entrada) || is_null($price_type) || is_null($moneda)) {
            return [];
        }

        $rate      = (float) $user->dollar;
        $base_cost = (!is_null($_cost) && (float) $_cost > 0) ? (float) $_cost : null;

        $des = [];

        $des[] = DesglosePrecioHelper::seccion(
            DesglosePrecioHelper::CLAVE_LISTA,
            'Precio de la lista '.$price_type->name.' en '.$moneda->name,
            'CALCULO DEL PRECIO DE LA LISTA '.mb_strtoupper($price_type->name, 'UTF-8').' EN '.mb_strtoupper($moneda->name, 'UTF-8')
        );

        // La otra moneda del par pesos/dolares, que es con la que se cotiza.
        $otra = $grupo->first(function ($e) use ($moneda_id) {
            return (int) $e->moneda_id !== $moneda_id && in_array((int) $e->moneda_id, [1, 2]);
        });

        $cotiza      = (int) $entrada->cotizar_desde_otra_moneda === 1;
        $otra_cotiza = !is_null($otra) && (int) $otra->cotizar_desde_otra_moneda === 1;

        // Sin costo base el calculo SOLO cotiza de una moneda a la otra si hay dolar y la otra tiene
        // un precio fijado a mano mayor a cero ("MODO SIN COSTO" de calcular_precios_por_...). Si
        // no, no toca la entrada, y la explicacion no puede afirmar una cotizacion que no ocurrio.
        $cotiza_sin_costo = !is_null($otra)
                            && $rate > 0
                            && (int) $otra->setear_precio_final === 1
                            && (float) $otra->final_price > 0;

        if (
            $cotiza && !is_null($otra) && !$otra_cotiza && in_array($moneda_id, [1, 2])
            && (!is_null($base_cost) || $cotiza_sin_costo)
        ) {

            // Moneda derivada: el precio sale del de la otra moneda, cotizado con el dolar de la cuenta.
            $nombre_otra = Moneda::find($otra->moneda_id);
            $nombre_otra = is_null($nombre_otra) ? 'la otra moneda' : $nombre_otra->name;

            if (!is_null($base_cost)) {

                $des = array_merge($des, self::lineas_de_calculo_normal($article, $user, $otra, $nombre_otra, $base_cost, $rate));

            } else {

                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::PRECIO_MANUAL,
                    'Precio en '.$nombre_otra,
                    'fijado a mano',
                    Numbers::price($otra->final_price, true),
                    'El precio en '.$nombre_otra.' fijado a mano = '.Numbers::price($otra->final_price, true)
                );
            }

            $operacion = $moneda_id === 1 ? 'multiplicado por' : 'dividido por';

            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::COTIZACION,
                'Cotizado desde '.$nombre_otra,
                $operacion.' el dólar de la cuenta ('.Numbers::price($rate, true).')',
                Numbers::price($entrada->final_price, true),
                'Cotizado desde '.$nombre_otra.', '.$operacion.' el dolar de la cuenta ('.Numbers::price($rate, true).') = '.Numbers::price($entrada->final_price, true)
            );

            if (!is_null($base_cost)) {
                $cost_in_currency = self::costo_en_moneda($article, $base_cost, $moneda_id, $rate);
                $resulting_margin = self::resulting_margin($entrada->final_price, $cost_in_currency);

                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::MARGEN,
                    'Margen resultante',
                    'sale de ese precio contra el costo en '.$moneda->name,
                    round($resulting_margin, 2).'%',
                    'El margen de '.round($resulting_margin, 2).'% es el que resulta de ese precio contra el costo'
                );
            }

        } else if (!is_null($base_cost)) {

            $des = array_merge($des, self::lineas_de_calculo_normal($article, $user, $entrada, $moneda->name, $base_cost, $rate));

        } else {

            // Sin costo no hay cuenta que mostrar: el calculo no toca esta entrada.
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::NOTA,
                'Sin costo para calcular',
                'el precio de esta moneda queda como está cargado',
                null,
                'Sin costo para calcular: el precio de esta moneda queda como esta cargado'
            );
        }

        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::TOTAL,
            'Precio final de la lista',
            'en '.$moneda->name,
            Numbers::price($entrada->final_price, true),
            'Precio final de la lista en '.$moneda->name.' = '.Numbers::price($entrada->final_price, true)
        );

        return $des;
    }

    /**
     * Renglones de una entrada que se calcula "normal": costo en su moneda y despues, segun venga,
     * el precio fijado a mano o el margen mas el IVA. Espeja calc_normal() de
     * calcular_precios_por_price_type_y_moneda(); ver describir_lista_en_moneda().
     *
     * @param mixed  $article       Articulo.
     * @param mixed  $user          Dueño de la cuenta.
     * @param mixed  $entrada       Entrada de `price_type_monedas` ya calculada.
     * @param string $nombre_moneda Nombre de la moneda de la entrada, para los textos.
     * @param float  $base_cost     Costo base (> 0).
     * @param float  $rate          Dolar de la cuenta.
     *
     * @return array Lineas de DesglosePrecioHelper (sin el total: lo agrega quien llama).
     */
    private static function lineas_de_calculo_normal($article, $user, $entrada, $nombre_moneda, $base_cost, $rate)
    {
        $des = [];

        $costo = self::costo_en_moneda($article, $base_cost, (int) $entrada->moneda_id, $rate);

        // Si la cuenta de arriba cambio la moneda del costo, se dice: es lo que explica por que el
        // numero no coincide con el costo real del articulo.
        $detalle_costo = 'el costo real ya calculado arriba';

        if (abs($costo - $base_cost) > 0.0000001) {
            $detalle_costo .= ', llevado a '.$nombre_moneda.' con el dólar de la cuenta ('.Numbers::price($rate, true).')';
        }

        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::COSTO,
            'Costo de partida',
            $detalle_costo,
            Numbers::price($costo, true),
            'Costo de partida en '.$nombre_moneda.' = '.Numbers::price($costo, true)
        );

        if ((int) $entrada->setear_precio_final === 1) {

            // Precio cargado a mano: el IVA que corresponda ya esta adentro, el margen se deriva.
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::PRECIO_MANUAL,
                'Precio fijado a mano',
                'lo fijaste vos para esta lista en '.$nombre_moneda,
                Numbers::price($entrada->final_price, true),
                'El precio de esta lista en '.$nombre_moneda.' lo fijaste vos a mano = '.Numbers::price($entrada->final_price, true)
            );

            $resulting_margin = self::resulting_margin($entrada->final_price, $costo);
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::PRECIO_MANUAL,
                'Margen resultante',
                'sale de ese precio contra el costo, no al revés',
                round($resulting_margin, 2).'%',
                'El margen de '.round($resulting_margin, 2).'% es el que resulta de ese precio contra el costo, no al reves'
            );

            return $des;
        }

        $provider_percentage = ArticlePriceTypeHelper::provider_margin_preference($article, $entrada->price_type_id) === 1
            ? ArticlePriceTypeHelper::provider_margin_percentage($article) : null;
        $porcentaje = $provider_percentage ?? (float) $entrada->percentage;

        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::MARGEN,
            is_null($provider_percentage) ? 'Margen' : 'Margen del proveedor',
            'aplicado en esta lista para '.$nombre_moneda,
            $porcentaje.'%',
            (is_null($provider_percentage) ? 'Margen cargado en esta lista para ' : 'Margen del proveedor para ').$nombre_moneda.': '.$porcentaje.'%'
        );

        $precio = $costo + ($costo * $porcentaje / 100);

        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::MARGEN,
            'Precio con el margen aplicado',
            null,
            Numbers::price($precio, true),
            'Precio con el margen aplicado = '.Numbers::price($precio, true)
        );

        if (!ArticlePricesHelper::iva_va_al_costo($user)) {

            // Mismo criterio que calc_normal(): el IVA se suma DESPUES del margen y solo si no viene
            // ya adentro del costo real. aplicar_iva() emite sus propios renglones.
            $res = ArticlePricesHelper::aplicar_iva($article, $precio, $user, []);
            $des = array_merge($des, $res['des']);

        } else {

            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::NOTA,
                'Acá no se suma IVA',
                'esta cuenta tiene prendida la configuración vieja "aplicar IVA al costo", así que el IVA ya viene incluido dentro del costo real',
                null,
                'No se suma IVA aca: esta cuenta tiene la configuracion vieja "aplicar IVA al costo" prendida, asi que el IVA ya viene incluido dentro del costo real'
            );
        }

        return $des;
    }

    /**
     * Deriva el margen para describir un precio fijo o cotizado, sin releer el margen configurado.
     *
     * @param float|string|null $final_price
     * @param float $cost
     * @return float
     */
    private static function resulting_margin($final_price, $cost)
    {
        return $cost > 0 ? ((float) $final_price - $cost) / $cost * 100 : 0.0;
    }

    /**
     * Guarda una entrada de `price_type_monedas` recién calculada.
     *
     * Fuera del modo lote es el `save()` de siempre. En modo lote (PreciosEnLote: la importación y
     * el recálculo en segundo plano, misión recalculo-precios-motor-rapido, 28/9/2026) se registra
     * lo que ese save() hubiera escrito —columnas sucias más updated_at— y PreciosEnLote::volcar()
     * lo escribe en bloque al final de la tanda: un UPDATE por tanda en vez de uno por entrada.
     *
     * @param mixed $entrada ArticlePriceTypeMoneda del artículo, ya modificada.
     *
     * @return void
     */
    private static function guardar_entrada($entrada)
    {
        if (PreciosEnLote::esta_activo()) {
            PreciosEnLote::registrar_moneda($entrada);
            return;
        }

        $entrada->save();
    }

    /**
     * El calculo propiamente dicho. Era el cuerpo de
     * `aplicar_precios_por_price_type_y_moneda()` y no cambio: se separo para poder espejar en la
     * pivot despues de cualquiera de sus caminos de salida.
     *
     * @param mixed $article Articulo con `price_type_monedas` cargada.
     * @param mixed $_cost   Costo base, o null.
     * @param mixed $user    Dueño de la cuenta.
     *
     * @return void
     */
    private static function calcular_precios_por_price_type_y_moneda($article, $_cost, $user)
    {
        /*
         * Modo lote (PreciosEnLote: la importación y el recálculo en segundo plano, misión
         * recalculo-precios-motor-rapido, 28/9/2026): cada entrada se registra en PreciosEnLote en
         * vez de guardarse (ver guardar_entrada()), y no se loguea por artículo: el Log::info de
         * la colección entera la serializa aunque el nivel del log la descarte, en cada artículo.
         * Fuera del modo lote, todo igual que siempre.
         */
        $en_lote = PreciosEnLote::esta_activo();

        if (!$en_lote) {
            Log::info('entro 2');
        }
        $ars_id = 1;
        $usd_id = 2;

        $rate = (float) $user->dollar;

        // ✅ CAMBIO: si no viene _cost, NO inventamos costo base.
        // Solo permitimos cotización cruzada desde la moneda referencia con final fijo.
        $base_cost = null;

        if (!is_null($_cost) && (float)$_cost > 0) {
            $base_cost = (float) $_cost;
        }

        // La cuenta vive en `costo_en_moneda()`, que tambien usa describir_lista_en_moneda(): una sola
        // formula para el calculo y para su explicacion, que no pueden divergir.
        $get_cost_for_moneda = function ($cost_base, $moneda_id) use ($article, $rate) {

            return self::costo_en_moneda($article, $cost_base, $moneda_id, $rate);
        };

        $calc_normal = function ($entry, $cost_base, $provider_percentage) use ($get_cost_for_moneda, $article, $user) {

            $moneda_id = (int) $entry->moneda_id;

            $cost = $get_cost_for_moneda($cost_base, $moneda_id);

            $final_price = (float) $entry->final_price;
            $percentage  = (float) $entry->percentage;

            $setear_precio_final = (int) $entry->setear_precio_final;

            if ($setear_precio_final) {

                // Precio cargado a mano (prompt 379/02): el IVA que corresponda ya esta adentro
                // por definicion, igual que en el `else` de setFinalPrice() que respeta el precio
                // manual. No se le aplica IVA ni se recalcula nada mas que el percentage implicito.
                if ($cost > 0) {
                    $percentage = ($final_price - $cost) / $cost * 100;
                } else {
                    $percentage = 0;
                }

            } else {

                $calculated_percentage = $provider_percentage ?? $percentage;
                $final_price = $cost + ($cost * $calculated_percentage / 100);

                // Mismo criterio que ArticlePricesHelper::aplicar_precios_segun_listas_de_precios():
                // el IVA se suma DESPUES del margen de la lista, y solo si iva_va_al_costo($user) da
                // false (para MT, o una cuenta legacy con aplicar_iva_al_costo prendido, el IVA ya
                // viene adentro del costo real y sumarlo aca lo duplicaria).
                if (!ArticlePricesHelper::iva_va_al_costo($user)) {
                    $res = ArticlePricesHelper::aplicar_iva($article, $final_price, $user, []);
                    $final_price = $res['price'];
                }
            }

            return [
                'cost'        => $cost,
                'percentage'  => $percentage,
                'final_price' => $final_price,
            ];
        };

        $groups = $article->price_type_monedas->groupBy('price_type_id');

        /*
         * La lista «Precio final» no se calcula por esta cadena (misión prueba-listas-siempre,
         * 3/11/2026): la espeja ArticleHelper::espejar_lista_precio_final() con el precio del
         * artículo ya armado (ver espejar_precio_final_en_monedas()).
         */
        $lista_precio_final = PriceTypeHelper::lista_precio_final($user);

        if (!is_null($lista_precio_final)) {
            $groups = $groups->filter(function ($group, $price_type_id) use ($lista_precio_final) {
                return (int) $price_type_id !== (int) $lista_precio_final->id;
            });
        }

        if (!$en_lote) {
            Log::info('groups');
            Log::info($groups);
        }

        /**
         * ✅ MODO SIN COSTO: solo cotización cruzada usando final_price fijo de la moneda referencia
         */
        if (is_null($base_cost) || (float)$base_cost <= 0) {

            if ($rate <= 0) {
                return;
            }

            foreach ($groups as $price_type_id => $group) {

                $ars_entry = $group->firstWhere('moneda_id', $ars_id);
                $usd_entry = $group->firstWhere('moneda_id', $usd_id);

                if (!$ars_entry || !$usd_entry) {
                    continue;
                }

                $ars_cotiza = (int)($ars_entry->cotizar_desde_otra_moneda ?? 0);
                $usd_cotiza = (int)($usd_entry->cotizar_desde_otra_moneda ?? 0);

                // Evitar loops
                if ($ars_cotiza && $usd_cotiza) {
                    continue;
                }

                // ARS derivado desde USD (USD referencia debe tener final fijo)
                if ($ars_cotiza) {

                    if ((int)$usd_entry->setear_precio_final === 1 && (float)$usd_entry->final_price > 0) {

                        $ars_final = (float)$usd_entry->final_price * $rate;

                        $ars_entry->final_price = $ars_final;

                        // Sin costo base NO recalculamos percentage
                        self::guardar_entrada($ars_entry);
                        if (!$en_lote) {
                            Log::Info('ENTRO ACA para pesos');
                        }
                    }

                    continue;
                }

                // USD derivado desde ARS (ARS referencia debe tener final fijo)
                if ($usd_cotiza) {

                    if ((int)$ars_entry->setear_precio_final === 1 && (float)$ars_entry->final_price > 0) {

                        $usd_final = (float)$ars_entry->final_price / $rate;

                        $usd_entry->final_price = $usd_final;

                        // Sin costo base NO recalculamos percentage
                        self::guardar_entrada($usd_entry);
                    }

                    continue;
                }
            }

            return;
        }

        /**
         * ✅ MODO CON COSTO: lógica completa (normal + link + recálculo de %)
         */
        foreach ($groups as $price_type_id => $group) {
            $uses_provider_margin = ArticlePriceTypeHelper::provider_margin_preference($article, $price_type_id) === 1;
            $provider_percentage = $uses_provider_margin ? ArticlePriceTypeHelper::provider_margin_percentage($article) : null;

            $ars_entry = $group->firstWhere('moneda_id', $ars_id);
            $usd_entry = $group->firstWhere('moneda_id', $usd_id);

            $ars_cotiza = $ars_entry ? (int)($ars_entry->cotizar_desde_otra_moneda ?? 0) : 0;
            $usd_cotiza = $usd_entry ? (int)($usd_entry->cotizar_desde_otra_moneda ?? 0) : 0;

            // Si ambos están marcados, fallback a modo normal
            if ($ars_cotiza && $usd_cotiza) {
                foreach ($group as $entry) {
                    $res = $calc_normal($entry, $base_cost, $provider_percentage);
                    $entry->percentage  = $uses_provider_margin ? $entry->percentage : $res['percentage'];
                    $entry->final_price = $res['final_price'];
                    self::guardar_entrada($entry);
                }
                continue;
            }

            // ARS derivado desde USD
            if ($ars_entry && $usd_entry && $ars_cotiza) {

                $usd_res = $calc_normal($usd_entry, $base_cost, $provider_percentage);

                $usd_entry->percentage  = $uses_provider_margin ? $usd_entry->percentage : $usd_res['percentage'];
                $usd_entry->final_price = $usd_res['final_price'];
                self::guardar_entrada($usd_entry);

                $ars_final = $usd_res['final_price'] * $rate;

                $ars_cost = $get_cost_for_moneda($base_cost, $ars_id);

                $ars_percentage = 0;
                if ($ars_cost > 0) {
                    $ars_percentage = ($ars_final - $ars_cost) / $ars_cost * 100;
                }

                $ars_entry->final_price = $ars_final;
                $ars_entry->percentage  = $uses_provider_margin ? $ars_entry->percentage : $ars_percentage;
                self::guardar_entrada($ars_entry);

                foreach ($group as $entry) {
                    if ((int)$entry->moneda_id === $ars_id || (int)$entry->moneda_id === $usd_id) continue;
                    $res = $calc_normal($entry, $base_cost, $provider_percentage);
                    $entry->percentage  = $uses_provider_margin ? $entry->percentage : $res['percentage'];
                    $entry->final_price = $res['final_price'];
                    self::guardar_entrada($entry);
                }

                continue;
            }

            // USD derivado desde ARS
            if ($ars_entry && $usd_entry && $usd_cotiza) {

                $ars_res = $calc_normal($ars_entry, $base_cost, $provider_percentage);

                $ars_entry->percentage  = $uses_provider_margin ? $ars_entry->percentage : $ars_res['percentage'];
                $ars_entry->final_price = $ars_res['final_price'];
                self::guardar_entrada($ars_entry);

                $usd_final = $rate > 0 ? ($ars_res['final_price'] / $rate) : 0;

                $usd_cost = $get_cost_for_moneda($base_cost, $usd_id);

                $usd_percentage = 0;
                if ($usd_cost > 0) {
                    $usd_percentage = ($usd_final - $usd_cost) / $usd_cost * 100;
                }

                $usd_entry->final_price = $usd_final;
                $usd_entry->percentage  = $uses_provider_margin ? $usd_entry->percentage : $usd_percentage;
                self::guardar_entrada($usd_entry);

                foreach ($group as $entry) {
                    if ((int)$entry->moneda_id === $ars_id || (int)$entry->moneda_id === $usd_id) continue;
                    $res = $calc_normal($entry, $base_cost, $provider_percentage);
                    $entry->percentage  = $uses_provider_margin ? $entry->percentage : $res['percentage'];
                    $entry->final_price = $res['final_price'];
                    self::guardar_entrada($entry);
                }

                continue;
            }

            // Normal sin link
            foreach ($group as $entry) {
                $res = $calc_normal($entry, $base_cost, $provider_percentage);
                $entry->percentage  = $uses_provider_margin ? $entry->percentage : $res['percentage'];
                $entry->final_price = $res['final_price'];
                self::guardar_entrada($entry);
            }
        }
    }
    
    // public static function aplicar_precios_por_price_type_y_moneda($article, $_cost, $user)
    // {

    //     if (
    //         $_cost 
    //         && $_cost > 0
    //     ) {

    //         foreach ($article->price_type_monedas as $price_type_moneda) {

    //             $cost = $_cost;
                
    //             $final_price = $price_type_moneda->final_price;
    //             $percentage = $price_type_moneda->percentage;
    //             $setear_precio_final = $price_type_moneda->setear_precio_final;
    //             $moneda_id = $price_type_moneda->moneda_id;

    //             if (
    //                 $article->cost_in_dollars
    //                 && $moneda_id == 1
    //             ) {
    //                 $cost *= $user->dollar;

    //             } else if (
    //                 $article->cost_in_dollars == 0
    //                 && $moneda_id == 2
    //             ) {

    //                 $cost /= $user->dollar;
    //             }




    //             if ($setear_precio_final) {

    //                 $percentage = ($final_price - $cost) / $cost * 100;

    //             } else {

    //                 // if (!$percentage) {
    //                 //     $percentage = 
    //                 // }

    //                 $final_price = $cost + ($cost * (float)$percentage / 100);

    //             }

    //             $price_type_moneda->percentage = $percentage;
    //             $price_type_moneda->final_price = $final_price;
    //             $price_type_moneda->save();
    //         }

    //     }

        
    // }



    public static function VIEJO_aplicar_precios_por_price_type_y_moneda($article, $user)
    {
        // Traemos las relaciones con la moneda para identificar USD/ARS sin "id mágicos"
        $entries = $article->price_type_monedas;

        if ($entries->isEmpty()) {
            return;
        }

        // Resolver IDs de USD y ARS por código o nombre (ajustá si tu tabla Moneda usa otros campos)
        // Asumimos columnas: monedas.code ('USD'/'ARS') o name ('Dólar','Peso', etc.)
        $usd_id = 2;

        $ars_id = 1;

        // Cotización
        $rate = (!is_null($article->provider) && !is_null($article->provider->dolar) && (float)$article->provider->dolar > 0)
                ? (float)$article->provider->dolar
                : (float)$user->dollar;

        // Agrupamos por price_type_id
        $groups = $entries->groupBy('price_type_id');

        foreach ($groups as $price_type_id => $group) {

            // Buscamos las dos monedas si existen
            $usd_entry = $usd_id ? $group->firstWhere('moneda_id', $usd_id) : null;
            $ars_entry = $ars_id ? $group->firstWhere('moneda_id', $ars_id) : null;

            // Helpers internos
            $calc_from_cost = function ($base_cost, $entry) use ($article, $user) {
                // Columns: percentage, final_price, setear_precio_final
                $final_price = null;
                $percentage  = null;

                if ($entry->setear_precio_final && $entry->final_price !== null && $entry->final_price !== '') {
                    // Usuario fijó precio final → recalculamos percentage
                    $final_price = (float)$entry->final_price;
                    // Costo con IVA para que el % sea consistente con tus otras rutinas
                    $costo_con_iva = ArticlePricesHelper::aplicar_iva($article, $base_cost, $user);
                    if ($costo_con_iva > 0) {
                        $percentage = ($final_price - $costo_con_iva) / $costo_con_iva * 100;
                    } else {
                        $percentage = 0;
                    }
                } else {
                    // Usuario indicó porcentaje → calculamos final
                    $percentage = $entry->percentage !== null && $entry->percentage !== '' ? (float)$entry->percentage : 0;
                    $price_wo_iva = $base_cost + ($base_cost * $percentage / 100);
                    $final_price  = ArticlePricesHelper::aplicar_iva($article, $price_wo_iva, $user);
                }

                return [$percentage, $final_price];
            };

            $save_entry = function ($entry, $percentage, $final_price) {
                $entry->percentage  = $percentage;
                $entry->final_price = $final_price; // <- cambiar por $entry->precio_final si tu columna se llama así
                $entry->save();
            };

            if ($article->cost_in_dollars) {
                // El costo viene en USD

                // 1) USD: aplicar margen o setear final (sobre costo USD)
                if ($usd_entry) {
                    $cost_usd = (float)$article->cost;
                    [$usd_percentage, $usd_final] = $calc_from_cost($cost_usd, $usd_entry);
                    $save_entry($usd_entry, $usd_percentage, $usd_final);

                    // 2) ARS: cotizar desde el final USD → ARS
                    if ($ars_entry && $usd_final !== null) {
                        $ars_final = $usd_final * $rate;
                        // En la consigna pedís “simplemente cotizar”, sin recalcular %,
                        // pero si querés podés recalcular % con respecto al costo ARS con IVA:
                        // $cost_ars = $cost_usd * $rate;
                        // $costo_con_iva_ars = ArticlePricesHelper::aplicar_iva($article, $cost_ars, $user);
                        // $ars_percentage = $costo_con_iva_ars > 0 ? (($ars_final - $costo_con_iva_ars)/$costo_con_iva_ars*100) : 0;
                        $ars_percentage = $ars_entry->percentage; // mantenemos lo que tenga o null
                        $save_entry($ars_entry, $ars_percentage, $ars_final);
                    }
                } else {
                    // Si no hay USD pero sí ARS, calculamos “normal” sobre ARS partiendo de costo*rate
                    if ($ars_entry) {
                        $cost_ars = (float)$article->cost * $rate;
                        [$ars_percentage, $ars_final] = $calc_from_cost($cost_ars, $ars_entry);
                        $save_entry($ars_entry, $ars_percentage, $ars_final);
                    }
                }

            } else {
                // El costo viene en ARS

                // 1) ARS: aplicar margen o setear final (sobre costo ARS)
                if ($ars_entry) {
                    $cost_ars = (float)$article->cost;
                    [$ars_percentage, $ars_final] = $calc_from_cost($cost_ars, $ars_entry);
                    $save_entry($ars_entry, $ars_percentage, $ars_final);

                    // 2) USD: convertir desde final ARS → USD
                    if ($usd_entry && $ars_final !== null && $rate > 0) {
                        $usd_final = $ars_final / $rate;
                        $usd_percentage = $usd_entry->percentage; // mantenemos lo que tenga o null
                        $save_entry($usd_entry, $usd_percentage, $usd_final);
                    }
                } else {
                    // Si no hay ARS pero sí USD, calculamos “normal” sobre USD partiendo de costo/rate
                    if ($usd_entry && $rate > 0) {
                        $cost_usd = (float)$article->cost / $rate;
                        [$usd_percentage, $usd_final] = $calc_from_cost($cost_usd, $usd_entry);
                        $save_entry($usd_entry, $usd_percentage, $usd_final);
                    }
                }
            }

        }
    }



    // static function aplicar_precios_por_price_type_y_moneda($article, $user) {

    //     $entries = $article->price_type_monedas; // colección pivot como PivotModel

    //     foreach ($entries as $entry) {

    //         $cost = $article->cost;

    //         if (
    //             $article->cost_in_dollars
    //             && $entry->moneda_id == 1
    //         ) {
    //             $rate = (!is_null($article->provider) && $article->provider->dolar)
    //                   ? $article->provider->dolar
    //                   : $user->dollar;
    //             $cost = $cost * $rate;
    //         }

    //         $final_price = null;

    //         if ($entry->setear_precio_final && !is_null($entry->precio_final)) {
    //             $final_price = $entry->precio_final;
    //             $percentage = ($final_price - $cost) / $cost * 100;
    //         } elseif (!is_null($entry->percentage)) {
    //             $percentage = $entry->percentage;
    //             $price_wo_iva = $cost + ($cost * $percentage / 100);
    //             $final_price = ArticlePricesHelper::aplicar_iva($article, $price_wo_iva, $user);
    //         } else {
    //             continue;
    //         }

    //         $entry->percentage = $percentage;
    //         $entry->final_price = $final_price;
    //         $entry->save();
    //     }
    // }

}