<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\DesglosePrecioHelper;
use App\Http\Controllers\Helpers\InventoryLinkageHelper;
use App\Http\Controllers\Helpers\MessageHelper;
use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\RecipeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeMonedaHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\article\VinotecaPriceHelper;
use App\Http\Controllers\Helpers\combo\ComboCalculadoHelper;
use App\Http\Controllers\Helpers\import\article\motor\PreciosEnLote;
use App\Http\Controllers\PriceChangeController;
use App\Http\Controllers\Stock\StockMovementController;
use App\Jobs\ProcessSendAdviseMail;
use App\Mail\ArticleAdvise;
use App\Models\Address;
use App\Models\Advise;
use App\Models\Article;
use App\Models\ArticleDiscount;
use App\Models\Description;
use App\Models\PriceType;
use App\Models\Recipe;
use App\Models\Sale;
use App\Models\SpecialPrice;
use App\Models\User;
use App\Services\MercadoLibre\ProductService;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ArticleHelper {

    /**
     * Diferencia máxima para considerar que el precio calculado es "el mismo" que el guardado.
     * Es la misma convención de ArticlePriceTypeMonedaHelper::distinto() e InventoryLinkageHelper
     * (`> 0.000001` es "distinto"); en pesos o dólares es indistinguible de cero.
     */
    const TOLERANCIA_PRECIO_SIN_CAMBIO = 0.000001;

    static function checkRecipesForSetPirces($article, $instance) {
        $recipes = Self::get_recipes_que_tienen_este_articulo_como_insumo($article);
        foreach ($recipes as $recipe) {
            RecipeHelper::checkCostFromRecipe($recipe, $instance);
        }
    }

    static function check_recipes_despues_de_eliminar_articulo($recipes, $instance) {
        foreach ($recipes as $recipe) {
            RecipeHelper::checkCostFromRecipe($recipe, $instance);
        }
    }

    static function check_article_recipe_to_delete($article) {
        if (!is_null($article->recipe)) {
            $article->recipe->delete();
        }
    }

    static function get_recipes_que_tienen_este_articulo_como_insumo($article) {
        $article_id = $article->id;
        $recipes = Recipe::whereHas('articles', function(Builder $query) use ($article_id) {
                                $query->where('article_id', $article_id);
                            })
                            ->get();
        return $recipes;
    }

    static function setArticlesFinalPrice($company_name = null, $user_id = null) {

        if (is_null($user_id)) {

            if (!is_null($company_name)) {
                // echo ('company_name: '.$company_name);
                $user_id = User::where('company_name', $company_name)
                                ->first()->id;
            } else {
                $user_id = UserHelper::userId();
            }
        }
        
        $articles = Article::where('user_id', $user_id)
                            ->get();
        $index = 1;
        foreach ($articles as $article) {
            // echo('articulo '.$index.'</br>');
            Self::setFinalPrice($article, $user_id);
            $index++;
        }
    }

    /**
     * Pasos 1 a 5 de la cadena del precio final en modo normal: costo real, margen global de la
     * cuenta, unidades individuales y cotizacion. Extraido de setFinalPrice() (prompt 357/02) sin
     * cambiarle una linea, porque hace falta poder correr esta parte tambien cuando hay precio
     * manual — ahi la cadena no corre y sin embargo hay que saber cual seria la base del margen.
     *
     * No incluye los margenes de proveedor y categoria: entre medio va la llamada a las listas de
     * precio, que reciben como costo justamente el resultado de este metodo. Por eso son dos
     * metodos y no uno.
     *
     * @return array{price: float|null, des: array}
     */
    /**
     * Saca del desglose la seccion CALCULO DEL PRECIO FINAL, de su titulo hasta el final. Tarea 9.
     *
     * Se puede cortar hasta el final sin mirar nada mas porque los renglones de las listas viven en
     * $des_lista y recien se pegan DESPUES de este filtro, con el array_merge de setFinalPrice().
     * Si algun dia se agrega otra seccion despues de esta, hay que cambiar el corte.
     *
     * El titulo se busca por su IDENTIFICADOR de seccion (DesglosePrecioHelper::CLAVE_PRECIO_FINAL)
     * y no por su texto. Antes se comparaba contra el string exacto 'CALCULO DEL PRECIO FINAL', que
     * ya era mejor que la heuristica de "esta todo en mayusculas" -esa fallo con las listas de
     * nombre acentuado, hallazgo del 5/8/2026-, pero seguia siendo prosa: el titulo lo emiten TRES
     * sitios distintos de setFinalPrice(), asi que una tilde, un espacio de mas o una correccion de
     * ortografia en uno solo de esos tres dejaba el corte sin funcionar EN ESA RAMA UNICAMENTE, en
     * silencio y sin que ningun test de los otros caminos se enterara.
     *
     * Con la clave, el texto visible pasa a ser lo que es -texto- y se puede cambiar sin tocar
     * comportamiento.
     *
     * @param array $des
     * @return array
     */
    static function quitar_seccion_del_precio_final_unico($des) {

        if (!is_array($des)) {
            return $des;
        }

        /**
         * array_values primero: mas abajo se corta con array_slice(), que cuenta POSICIONES y no
         * claves. Hoy $des siempre es una lista (se arma con $des[] y array_merge), asi que daria
         * igual, pero si algun dia llega con claves salteadas el corte no cortaria nada y la
         * seccion volveria en silencio.
         */
        $des = array_values($des);

        $corte = null;

        foreach ($des as $posicion => $linea) {
            if (DesglosePrecioHelper::es_seccion($linea, DesglosePrecioHelper::CLAVE_PRECIO_FINAL)) {
                $corte = $posicion;
                break;
            }
        }

        if (is_null($corte)) {
            return $des;
        }

        return array_slice($des, 0, $corte);
    }

    static function calcular_base_antes_de_listas($article, $user, $des = []) {

        $cost = $article->costo_real;

        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::COSTO,
            'Costo real',
            null,
            Numbers::price($cost, true),
            'Comienza con costo real en = '.Numbers::price($cost, true)
        );

        if (!is_null($user->percentage_gain)) {
            $cost += $cost * $user->percentage_gain / 100;
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::MARGEN,
                'Ganancia general de la cuenta',
                $user->percentage_gain.'%',
                Numbers::price($cost, true),
                'Mas ganancia del usuario del '.$user->percentage_gain.'% = '.Numbers::price($cost, true)
            );
        }

        if ($article->unidades_individuales) {
            $cost = $cost / $article->unidades_individuales;
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::UNIDADES,
                'Dividido en unidades individuales',
                $article->unidades_individuales.' unidades individuales',
                Numbers::price($cost, true),
                'Dividido en '.$article->unidades_individuales.' unidades individuales = '.Numbers::price($cost, true)
            );
        }

        $price = $cost;

        if (
            UserHelper::uses_listas_de_precio($user)
            && UserHelper::motor_precios_por_moneda($user)
        ) {

        } else {
            $res = Self::cotizar($article, $user, $price, $des);
            $price = $res['price'];
            $des = $res['des'];
        }

        return [
            'price' => $price,
            'des'   => $des,
        ];
    }

    /**
     * Pasos 7 y 8 de la cadena del precio final: margen del proveedor (lista de precios del
     * proveedor o su margen general) y margen de la categoria. Extraido de setFinalPrice()
     * (prompt 357/02) tal cual estaba, por el mismo motivo que el metodo de arriba.
     *
     * @return array{price: float|null, des: array}
     */
    static function aplicar_margenes_de_proveedor_y_categoria($article, $price, $des = [], $provider_margin_preference = null, $provider_percentage = null) {

        if ($provider_margin_preference === 1) {
            $result = self::apply_provider_margin($price, $provider_percentage, $des);
            $price = $result['price'];
            $des = $result['des'];
        } else if (is_null($provider_margin_preference) && $article->apply_provider_percentage_gain) {


            if (!is_null($article->provider_price_list)) {
                $price = $price + ($price * $article->provider_price_list->percentage / 100);

            } else if ((!is_null($article->provider) && $article->provider->percentage_gain)) {
                $price = $price + ($price * $article->provider->percentage_gain / 100);
                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::MARGEN,
                    'Margen del proveedor',
                    $article->provider->percentage_gain.'%',
                    Numbers::price($price, true),
                    'Mas margen del proveedor del '.$article->provider->percentage_gain.'% = '.Numbers::price($price, true)
                );

                // Log::info('Aplicando margen del proveedor de '.$article->provider->percentage_gain.', quedo en '.$price);

            }
        }

        $res = ArticlePricesHelper::aplicar_category_percentage_gain($article, $price, $des);

        return [
            'price' => $res['price'],
            'des'   => $res['des'],
        ];
    }


    /**
     * Aplica el porcentaje vigente elegido en «Precio final» al precio previo a impuestos.
     *
     * @param float $price
     * @param float|null $provider_percentage
     * @param array $description
     * @return array
     */
    private static function apply_provider_margin($price, $provider_percentage, array $description)
    {
        if (!is_null($provider_percentage)) {
            $price += $price * $provider_percentage / 100;
            $description[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::MARGEN,
                'Margen del proveedor',
                $provider_percentage.'%',
                Numbers::price($price, true),
                'Mas margen del proveedor del '.$provider_percentage.'% = '.Numbers::price($price, true)
            );
        }

        return ['price' => $price, 'des' => $description];
    }

    /**
     * Calcula (y opcionalmente persiste) el costo real y el precio final de un articulo.
     *
     * @param $guardar_cambios bool Si es false, se pide una simulacion: no se debe escribir
     *        en la base. OJO: esto NO convierte a la funcion en pura. Aguas abajo,
     *        ArticlePricesHelper::aplicar_precios_segun_listas_de_precios() sigue haciendo
     *        syncWithoutDetaching()/updateExistingPivot() sobre los pivots de tipos de precio
     *        sin mirar esta bandera, asi que esos pivots se escriben igual aunque se pida
     *        $guardar_cambios = false. Quien necesite una simulacion realmente sin efectos
     *        secundarios debe envolver el llamado en una transaccion con rollback.
     * @param $price_type_id_para_descripcion int|null Con un id de lista de precio, ademas del
     *        desglose del costo real y del precio final unico se concatenan las lineas del calculo
     *        de ESA lista (prompt 357/01), asi el front recibe un solo array que cuenta la cadena
     *        completa. Con null el desglose sale identico al historico: no toca ningun calculo.
     * @param $moneda_id_para_descripcion int|null Solo cuenta junto con el anterior y en una cuenta
     *        con `ventas_en_dolares`, donde cada lista tiene un precio POR MONEDA: es la moneda de
     *        la lista cuyo desglose se pide (ArticlePriceTypeMonedaHelper::describir_lista_en_moneda()).
     *        Con null, o en una cuenta sin dolares, no cambia nada.
     */
    /**
     * true si el precio final del artículo sale del CÁLCULO (costo de lista + IVA, o el modo normal) y
     * no del precio cargado a mano (`price`). Es la condición de la rama de setFinalPrice_sin_historial(),
     * extraída tal cual (misión asistente-truvari-pedidos-fallidos, 13/11/2026) para que
     * presentacion_multiplica_el_precio() no la duplique.
     *
     * Misión prueba-listas-siempre (3/11/2026): con listas, el precio manual del artículo se ignoraba (el
     * precio de cada lista vive en su pivote). La cuenta con lista «Precio final» es la excepción: esa
     * lista ES el precio del artículo, y un precio cargado a mano tiene que seguir mandando, como mandaba
     * sin listas (decisión D2 del plan). Para una cuenta con listas propias y sin «Precio final» no
     * cambia nada.
     *
     * @param  \App\Models\Article  $article
     * @param  \App\Models\User|null  $user
     * @param int|null $provider_margin_preference  Preferencia explícita, si ya se resolvió.
     * @return bool
     */
    static function precio_sale_del_calculo($article, $user, $provider_margin_preference = null) {
        if (func_num_args() === 2) {
            $provider_margin_preference = self::final_list_provider_margin_preference($article, $user);
        }
        if (!is_null($provider_margin_preference)) {
            return is_null($article->price) || $article->price === '';
        }

        return (
                is_null($article->price)
                || $article->price == ''
            )
            || (
                UserHelper::uses_listas_de_precio($user)
                // && UserHelper::hasExtencion('ventas_en_dolares', $user)
                && !PriceTypeHelper::tiene_lista_precio_final($user)
            );
    }

    /**
     * Resuelve la preferencia solamente para la lista especial del precio base del artículo.
     *
     * @param \App\Models\Article $article
     * @param \App\Models\User|null $user
     * @return int|null
     */
    private static function final_list_provider_margin_preference($article, $user)
    {
        $list = UserHelper::uses_listas_de_precio($user) ? PriceTypeHelper::lista_precio_final($user) : null;

        return is_null($list) ? null : ArticlePriceTypeHelper::provider_margin_preference($article, $list->id);
    }

    /**
     * true si, dentro del cálculo, el precio sale del costo de lista del proveedor más IVA
     * (`providers.price_from_cost_mas_iva`) y no del modo normal. Extraída de
     * setFinalPrice_sin_historial() tal cual (13/11/2026).
     *
     * @param  \App\Models\Article  $article
     * @return bool
     */
    static function precio_sale_del_costo_de_lista_mas_iva($article) {
        return !is_null($article->provider)
            && (bool) $article->provider->price_from_cost_mas_iva
            && !is_null($article->cost);
    }

    /**
     * true si el precio final guardado del artículo YA está multiplicado por su presentación
     * (VinotecaPriceHelper::calcular_presentacion): solo en el modo normal del cálculo, con el módulo
     * Vinoteca y una presentación cargada. Con precio manual o con costo de lista + IVA la
     * multiplicación no se aplica, y el precio NO es el de la caja.
     *
     * Misión asistente-truvari-pedidos-fallidos (13/11/2026, B7): lo usa el asistente para decir
     * «1 × Malbec (caja de 6)» solo cuando el precio de verdad es el de la caja. Pregunta lo mismo que
     * setFinalPrice_sin_historial() con los dos métodos de arriba.
     *
     * @param  \App\Models\Article  $article
     * @param  \App\Models\User|null  $user
     * @return bool
     */
    static function presentacion_multiplica_el_precio($article, $user) {
        return UserHelper::hasExtencion('vinoteca', $user)
            && (bool) $article->presentacion
            && Self::precio_sale_del_calculo($article, $user)
            && !Self::precio_sale_del_costo_de_lista_mas_iva($article);
    }

    static function setFinalPrice($article, $user_id = null, $user = null, $auth_user_id = null, $guardar_cambios = true, $price_types = null, $return_description = false, $price_type_id_para_descripcion = null, $moneda_id_para_descripcion = null) {
        $argumentos = func_get_args();
        // Un llamador legacy puede manejar explícitamente PreciosEnLote y volcar
        // después. No tomar una foto "final" cuando esas escrituras aún no existen.
        // Los caminos de producto en lote tienen su unidad exterior completa.
        if (PreciosEnLote::esta_activo() && !\App\Services\HistorialPreciosService::activo()) {
            return call_user_func_array([self::class, 'setFinalPrice_sin_historial'], $argumentos);
        }
        return \App\Services\HistorialPreciosService::ejecutar([(int) $article->id], $auth_user_id, 'recalculo', function () use ($argumentos) {
            return call_user_func_array([self::class, 'setFinalPrice_sin_historial'], $argumentos);
        });
    }

    static function setFinalPrice_sin_historial($article, $user_id = null, $user = null, $auth_user_id = null, $guardar_cambios = true, $price_types = null, $return_description = false, $price_type_id_para_descripcion = null, $moneda_id_para_descripcion = null) {

        // Log::info('setFinalPrice para '.$article->name.' ,id: '.$article->id.' con costo de '.$article->cost.' y precio de '.$article->price);

        $costo_real = null;

        /*
         * 🔴 Lo que la base tiene ANTES de este cálculo (misión guardar-sin-cambios-derivados-null-20261121).
         * El request de la ficha no trae `costo_real` ni `base_margen*` (update() asigna campo por campo),
         * así que esto es lo guardado. Se usa al final para NO completar `base_margen*` vacíos cuando ni
         * el precio ni el costo real persistibles cambiaron.
         */
        $costo_real_guardado        = $article->costo_real;
        $base_margen_guardado       = $article->base_margen;
        $base_margen_final_guardado = $article->base_margen_final;

        // Prompt 379/01: evita que la rama price_from_cost_mas_iva (mas abajo) reciba el IVA dos
        // veces -- una vez adentro de esa rama y otra en el bloque comun de IVA de venta. Esa rama
        // ya deja el precio final CON IVA adentro por definicion de la modalidad; volver a
        // aplicarlo duplicaba el 21% para las cuentas que no llevan el IVA al costo (Responsable
        // Inscripto). No sacar la condicion que la consulta mas abajo: es la que evita la
        // duplicacion.
        $iva_ya_aplicado = false;

        /**
         * Precio manual (mision `precio-manual-no-suma-iva`, 10/9/2026): cuando el precio final
         * sale de $article->price cargado a mano (mas abajo, la rama que arma el "else"), no se le
         * suman impuestos sobre ventas ni IVA -- el precio manual es el que se cobra, tal cual lo
         * cargo la persona, sin importar la condicion fiscal de la cuenta ni si esta activo
         * "usar_condicion_fiscal_en_costeo". Antes de esta mision, el bloque comun de sale_taxes e
         * IVA (mas abajo) corria igual para esta rama: una cuenta Responsable Inscripto con
         * usar_condicion_fiscal_en_costeo activo (iva_va_al_costo() da false, el IVA se suma al
         * vender) terminaba cobrando precio_manual + IVA, y con un SaleTax activo tambien
         * precio_manual + impuesto sobre ventas. El mismo invariante ya estaba resuelto para las
         * listas de precio (ArticlePricesHelper::aplicar_precios_segun_listas_de_precios(), rama
         * setear_precio_final) pero nunca se replico para el precio unico del articulo.
         */
        $es_precio_manual = false;

        $des = [];

        // Desglose de la lista de precio pedida (prompt 357/01). Se acumula aparte y se pega al
        // final de $des, no en el lugar donde se calcula: los renglones que vienen despues de las
        // listas (margen del proveedor, de la categoria, del articulo) son del precio final unico y
        // NO participan del precio de la lista. Intercalarlos haria creer que si.
        $des_lista = [];

        /*
         * El usuario se resuelve ANTES del retorno temprano de abajo (misión prueba-listas-siempre,
         * 3/11/2026): ese retorno ahora pregunta por la lista «Precio final» de la cuenta y, si la
         * tiene, espeja el precio final que el artículo conserva. Hasta ahora se resolvía después del
         * retorno; para quien llega con $user cargado no cambia nada, y para quien llega con null es
         * la misma búsqueda, un renglón antes.
         */
        if (is_null($user)) {
            if (is_null($user_id)) {
                $user = UserHelper::user();
            } else {
                $user = User::find($user_id);
            }
        }

        /*
         * Misión venta-en-dolares: lo que la ficha editó en la fila de la moneda nativa (pesos) de una lista de
         * una cuenta que vende en dólares sin la extensión va a la pivot ANTES del motor en pesos, que es el que
         * la lee. Ver ArticlePriceTypeMonedaHelper::aplicar_ediciones_pendientes_a_la_pivot().
         */
        if (UserHelper::listas_en_dolares_sobre_pesos($user)) {
            ArticlePriceTypeMonedaHelper::aplicar_ediciones_pendientes_a_la_pivot($article);
        }

        if (
            is_null($article->cost)
            && is_null($article->price)
            && (
                (
                    !UserHelper::uses_listas_de_precio($user)
                    && !UserHelper::motor_precios_por_moneda($user)
                )
                /*
                 * Misión prueba-listas-siempre (3/11/2026): una cuenta con lista «Precio final» es una
                 * cuenta que hasta ayer no tenía listas, y para ella un artículo sin costo ni precio
                 * conservaba el precio final que tuviera (este mismo retorno). Con el flag prendido
                 * la cadena de abajo lo dejaría en 0,00 (ver el comentario sobre round(null) más
                 * abajo): el número que el cliente veía cambiaría. Se conserva el retorno, y la lista
                 * «Precio final» espeja lo que el artículo tiene. Las demás listas de esa cuenta, si
                 * las hubiera, no se tocan para este artículo (sin costo no hay nada que calcular).
                 */
                || PriceTypeHelper::tiene_lista_precio_final($user)
            )
        ) {

            if (PriceTypeHelper::tiene_lista_precio_final($user)) {
                Self::espejar_lista_precio_final($article, $user, $article->final_price);
            }

            if ($guardar_cambios) {
                return $article;
            }
            return [
                'costo_real'            => $costo_real,
                'final_price'           => null,
                'current_final_price'   => null,
                'base_margen'           => null,
                'base_margen_final'     => null,
            ];
        }


        if ($article->cost) {

            $des[] = DesglosePrecioHelper::seccion(
                DesglosePrecioHelper::CLAVE_COSTO_REAL,
                'Cálculo del costo real',
                'CALCULO DEL COSTO REAL'
            );
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::COSTO,
                'Costo de compra',
                null,
                Numbers::price($article->cost, true),
                'Comienza con costo de '.Numbers::price($article->cost, true)
            );

            $res = Self::aplicar_descuentos_e_iva($article, $article->cost, $user, $des);

            $costo_real = $res['price'];
            $des        = $res['des'];

            /*
             * 🔴 NO sacar: un guardado de la ficha SIN cambios en el costo, el IVA ni el proveedor conserva
             * el `costo_real` que el artículo ya tiene (misión guardar-sin-cambios-listas-y-costo-real).
             * MBMalizia (artículo 2689) lo tenía guardado sin la bonificación del proveedor (cost x 1,105)
             * aunque la fila de `article_discounts` de 15 % ya existía: el primer guardado «lo ponía al día»
             * (9.768.200) sin que nadie tocara nada, y el comparador del humo de actualización marcaba
             * DIFERENCIAS. La ficha avisa con ArticlePricesHelper::conservar_costo_real() sólo cuando ninguna
             * entrada del costo cambió; un cambio real de costo, IVA o proveedor llega acá sin el aviso y se
             * calcula como siempre. Los demás caminos (importación, recálculo, compras) nunca lo avisan. Sin
             * `costo_real` guardado no hay nada que conservar y se calcula.
             */
            if (!is_null($costo_real_guardado) && ArticlePricesHelper::debe_conservar_costo_real($article)) {
                $costo_real = (float) $costo_real_guardado;
            }

            // La asignacion en memoria queda siempre afuera del if: los callers que piden
            // simulacion ($guardar_cambios = false) necesitan el valor en el objeto en memoria,
            // y ActualizarBBDD lo toma del array de retorno que se arma mas abajo con esta misma
            // variable. Antes de este fix el save() era incondicional y pisaba en la base el
            // costo real de cuentas que solo habian pedido una simulacion, sin que nada lo avisara.
            $article->costo_real = $costo_real;

            if ($guardar_cambios) {
                $article->save();
            }

            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::TOTAL,
                'Costo real',
                null,
                Numbers::price($costo_real, true),
                'Costo Real queda en = '.Numbers::price($costo_real, true)
            );

        }


        $current_final_price = $article->final_price;


        $provider_margin_preference = self::final_list_provider_margin_preference($article, $user);
        $provider_percentage = $provider_margin_preference === 1
            ? ArticlePriceTypeHelper::provider_margin_percentage($article) : null;

        // El modo explícito de la tarjeta deja el dato del margen latente al fijar un precio.
        if (is_null($provider_margin_preference) && (
            (
                !is_null($article->percentage_gain)
                && (float)$article->percentage_gain > 0
            ) 
            || (
                    !is_null($article->cost) 
                    && $article->apply_provider_percentage_gain 
                    && !is_null($article->provider) 
                    && !is_null($article->provider->percentage_gain)
                )
            )) {

            /*
             * Misión importacion-excel-motor-rapido (24/9/2026): este save() era incondicional y,
             * con $guardar_cambios = false (la importación), era una consulta por artículo. Se
             * ejecuta solo cuando hay algo que escribir:
             *
             *  - `price` todavía no es null: hay que borrarlo, como siempre.
             *  - Fuera del modo lote, además, si el modelo tiene otra cosa sucia (costo_real de
             *    más arriba, o algo que dejó el llamador): hoy ese save() la escribía, y se sigue
             *    escribiendo. Cuando no hay nada sucio, el save() de hoy no emite consulta ni
             *    evento (Article no tiene listeners saving/saved), así que saltearlo es idéntico.
             *  - En modo lote (PreciosEnLote, la importación) con `price` ya en null no se guarda:
             *    lo único sucio es costo_real, y ActualizarBBDD::updateMasivo() lo escribe en
             *    bloque un momento después, junto con final_price.
             */
            if (
                !is_null($article->price)
                || (!PreciosEnLote::esta_activo() && $article->isDirty())
            ) {
                $article->price = null;
                $article->save();
                // Log::info('Se puso null el price');
            }
        }

        // Las dos condiciones de rama viven en métodos propios (misión asistente-truvari-pedidos-fallidos,
        // 13/11/2026) para que presentacion_multiplica_el_precio() pregunte exactamente lo mismo.
        if (self::precio_sale_del_calculo($article, $user, $provider_margin_preference)) {

            if (Self::precio_sale_del_costo_de_lista_mas_iva($article)) {

                // PRECIO DE VENTA = PRECIO LISTA (cost) + IVA
                $cost = (float) $article->cost;

                $des[] = DesglosePrecioHelper::seccion(
                    DesglosePrecioHelper::CLAVE_PRECIO_FINAL,
                    'Cálculo del precio final',
                    'CALCULO DEL PRECIO FINAL'
                );
                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::COSTO,
                    'Costo de lista',
                    'del proveedor',
                    Numbers::price($cost, true),
                    'Comienza con el costo de lista = '.Numbers::price($cost, true)
                );

                if ($article->unidades_individuales) {
                    $cost = $cost / $article->unidades_individuales;
                }

                // Reordenado (prompt 379/01): costo -> cotizacion -> listas de precio -> IVA, el
                // mismo orden que usa el modo normal (calcular_base_antes_de_listas() + el bloque
                // de listas de mas abajo). Antes el IVA se aplicaba primero y las listas nunca se
                // llamaban en esta rama, asi que los pivotes article_price_type quedaban con el
                // valor de la ultima vez que el articulo paso por el modo normal, o vacios.
                if (
                    !UserHelper::uses_listas_de_precio($user)
                    || !UserHelper::motor_precios_por_moneda($user)
                ) {
                    $res = Self::cotizar($article, $user, $cost, $des);
                    $cost = $res['price'];
                    $des  = $res['des'];
                }

                // La base que reciben los motores de listas: la de siempre (sin cotizar en el motor por
                // moneda, que cotiza cada fila por su cuenta).
                $base_para_las_listas = $cost;

                /*
                 * Misión prueba-listas-siempre (3/11/2026): en una cuenta con el motor por moneda, la
                 * cadena del ARTÍCULO no cotizaba el costo en dólares (el if de arriba) porque
                 * `articles.final_price` no se usaba: cada fila por moneda se cotiza sola. Con la lista
                 * «Precio final» ese precio vuelve a ser el que se cobra, así que la cadena del artículo
                 * cotiza como en una cuenta sin listas; los motores siguen recibiendo la base sin
                 * cotizar ($base_para_las_listas), exactamente como hasta hoy. Sin esto, migrar una
                 * cuenta que vende en dólares y tiene costos en dólares (2R) dejaba el precio final en
                 * dólares en vez de en pesos: otro número.
                 */
                if (
                    UserHelper::uses_listas_de_precio($user)
                    && UserHelper::motor_precios_por_moneda($user)
                    && PriceTypeHelper::tiene_lista_precio_final($user)
                ) {
                    $res = Self::cotizar($article, $user, $cost, $des);
                    $cost = $res['price'];
                    $des  = $res['des'];
                }

                // Se le pasa a las listas la base SIN IVA ($cost todavia no paso por
                // aplicar_iva() de mas abajo). Si se le pasara con IVA, aplicar_precios_segun_listas_de_precios()
                // se lo volveria a sumar y se reproduce el mismo bug adentro de cada lista.
                if (UserHelper::uses_listas_de_precio($user)) {

                    if (UserHelper::motor_precios_por_moneda($user)) {
                        // Calculamos por tipo de precio y por moneda. El bug propio de este camino
                        // (no aplica IVA ni consulta iva_va_al_costo) lo arregla el prompt 02 de
                        // este grupo; aca solo se preserva el mismo ruteo que el modo normal.
                        ArticlePriceTypeMonedaHelper::aplicar_precios_por_price_type_y_moneda($article, $base_para_las_listas, $user);

                        // El "?" de la tarjeta de una lista en una cuenta con dolares: se narra lo que
                        // el calculo de arriba acaba de dejar (no se vuelve a calcular nada).
                        if (!is_null($price_type_id_para_descripcion) && !is_null($moneda_id_para_descripcion)) {
                            $des_lista = ArticlePriceTypeMonedaHelper::describir_lista_en_moneda($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                        }

                    } else {
                        $des_lista = ArticlePricesHelper::aplicar_precios_segun_listas_de_precios($article, $base_para_las_listas, $user, $price_types, $price_type_id_para_descripcion);
                        // Misión venta-en-dolares: la cuenta que vende en dólares SIN la extensión calcula los pesos con el motor
                        // de arriba (que escribe la pivot que lee la tienda) y agrega los dólares por lista encima.
                        if (UserHelper::listas_en_dolares_sobre_pesos($user)) {
                            $des_otra_moneda = ArticlePriceTypeMonedaHelper::aplicar_otra_moneda_sobre_la_pivot($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                            if (!is_null($des_otra_moneda)) {
                                $des_lista = $des_otra_moneda;
                            }
                        }
                    }

                } else if (UserHelper::hasExtencion('lista_de_precios_por_categoria', $user)) {

                    // El $des_lista se captura igual que en el camino principal: sin esto, el "?"
                    // de la tarjeta de una lista en una cuenta de margenes por categoria devolvia
                    // el desglose del precio final UNICO (16/9/2026).
                    $des_lista = ArticlePricesHelper::aplicar_precios_segun_listas_de_precios_y_categorias($article, $base_para_las_listas, $user, $price_type_id_para_descripcion);
                }

                if (!is_null($provider_percentage)) {
                    $result = self::apply_provider_margin($cost, $provider_percentage, $des);
                    $cost = $result['price'];
                    $des = $result['des'];
                } else if (!is_null($provider_margin_preference) && !is_null($article->percentage_gain)) {
                    $cost += $cost * $article->percentage_gain / 100;
                    $des[] = DesglosePrecioHelper::linea(
                        DesglosePrecioHelper::MARGEN,
                        'Margen del artículo',
                        $article->percentage_gain.'%',
                        Numbers::price($cost, true),
                        'Mas margen del articulo del '.$article->percentage_gain.'% = '.Numbers::price($cost, true)
                    );
                }

                $res = ArticlePricesHelper::aplicar_iva($article, $cost, $user, $des);
                $final_price = $res['price'];
                $des         = $res['des'];

                // Marca que el IVA de esta modalidad ya quedo aplicado aca: evita que el bloque
                // comun de IVA de venta (mas abajo) lo vuelva a sumar para las cuentas que no
                // llevan el IVA al costo (Responsable Inscripto). Sacar esta bandera vuelve a
                // duplicar el IVA -- esta rama YA lo incorporo.
                $iva_ya_aplicado = true;

                // En esta modalidad el precio sale del costo de lista del proveedor mas IVA: no hay
                // margen del articulo que invertir, asi que no hay base que guardar. Se pone en null
                // en vez de dejar el valor de un calculo anterior, que ya no describiria nada.
                $article->base_margen = null;
                $article->base_margen_final = null;

            } else {

                // MODO NORMAL (actual): PRECIO = costo_real + margen + etc

                $des[] = DesglosePrecioHelper::seccion(
                    DesglosePrecioHelper::CLAVE_PRECIO_FINAL,
                    'Cálculo del precio final',
                    'CALCULO DEL PRECIO FINAL'
                );

                $res = Self::calcular_base_antes_de_listas($article, $user, $des);
                $final_price = $res['price'];
                $des = $res['des'];
                // if (
                //     $article->cost_in_dollars
                //     && $user->cotizar_precios_en_dolares
                // ) {
                //     if (!is_null($article->provider) && !is_null($article->provider->dolar) && (float)$article->provider->dolar > 0) {
                //         $final_price = $final_price * $article->provider->dolar;
                //     } else if ($article->cost_in_dollars > 0) {
                //         $final_price = $final_price * $user->dollar;
                //     }
                //     Log::info('Costo cotizado: '.$final_price);
                // }

                // La base que reciben los motores de listas: la de siempre (sin cotizar en el motor por
                // moneda, que cotiza cada fila por su cuenta).
                $base_para_las_listas = $final_price;

                /*
                 * Misión prueba-listas-siempre (3/11/2026): con el motor por moneda,
                 * calcular_base_antes_de_listas() no cotiza el costo en dólares (cada fila por moneda
                 * se cotiza sola) y `articles.final_price` quedaba en dólares, que no le importaba a
                 * nadie. Con la lista «Precio final» ese precio vuelve a ser el que se cobra, así que la
                 * cadena del artículo cotiza acá, como en una cuenta sin listas; los motores siguen
                 * recibiendo la base sin cotizar. Ver el mismo bloque en la rama de arriba.
                 */
                if (
                    UserHelper::uses_listas_de_precio($user)
                    && UserHelper::motor_precios_por_moneda($user)
                    && PriceTypeHelper::tiene_lista_precio_final($user)
                ) {
                    $res = Self::cotizar($article, $user, $final_price, $des);
                    $final_price = $res['price'];
                    $des = $res['des'];
                }


                if (UserHelper::uses_listas_de_precio($user)) {

                    // ArticlePricesHelper::aplicar_precios_segun_listas_de_precios($article, $final_price, $user, $price_types);

                    if (UserHelper::motor_precios_por_moneda($user)) {
                        // Calculamos por tipo de precio y por moneda
                        ArticlePriceTypeMonedaHelper::aplicar_precios_por_price_type_y_moneda($article, $base_para_las_listas, $user);

                        // Idem la rama de arriba: desglose de la lista y moneda pedidas.
                        if (!is_null($price_type_id_para_descripcion) && !is_null($moneda_id_para_descripcion)) {
                            $des_lista = ArticlePriceTypeMonedaHelper::describir_lista_en_moneda($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                        }

                    } else {
                        // El desglose de la lista pedida se concatena al $des que se viene armando,
                        // para que el front reciba un solo array con la cadena entera. Sin
                        // $price_type_id_para_descripcion esto devuelve [] y no cambia nada.
                        $des_lista = ArticlePricesHelper::aplicar_precios_segun_listas_de_precios($article, $base_para_las_listas, $user, $price_types, $price_type_id_para_descripcion);
                        // Misión venta-en-dolares: la cuenta que vende en dólares SIN la extensión calcula los pesos con el motor
                        // de arriba (que escribe la pivot que lee la tienda) y agrega los dólares por lista encima.
                        if (UserHelper::listas_en_dolares_sobre_pesos($user)) {
                            $des_otra_moneda = ArticlePriceTypeMonedaHelper::aplicar_otra_moneda_sobre_la_pivot($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                            if (!is_null($des_otra_moneda)) {
                                $des_lista = $des_otra_moneda;
                            }
                        }
                    }

                } else if (UserHelper::hasExtencion('lista_de_precios_por_categoria', $user)) {

                    // Mismo motivo que en la rama gemela de mas arriba (16/9/2026).
                    $des_lista = ArticlePricesHelper::aplicar_precios_segun_listas_de_precios_y_categorias($article, $base_para_las_listas, $user, $price_type_id_para_descripcion);

                }

                $res = Self::aplicar_margenes_de_proveedor_y_categoria($article, $final_price, $des, $provider_margin_preference, $provider_percentage);
                $final_price = $res['price'];
                $des         = $res['des'];

                // Base sobre la que se aplica el margen del articulo. Se guarda para que el front
                // pueda mostrar el margen que implica un precio cargado a mano (prompt 357/02).
                // Sin costo no hay base: null, para que nadie divida por cero del otro lado.
                if (!is_null($article->costo_real) && (float) $article->costo_real != 0.0) {
                    $article->base_margen = $final_price;
                    $article->base_margen_final = Self::base_margen_en_precio_de_venta($article, $final_price, $user);
                } else {
                    $article->base_margen = null;
                    $article->base_margen_final = null;
                }

                if (!is_null($article->percentage_gain) && is_null($provider_percentage)) {
                    // Log::info('Sumando percentage_gain, va en '.$final_price);
                    
                    $final_price += $final_price * $article->percentage_gain / 100;
                    $des[] = DesglosePrecioHelper::linea(
                        DesglosePrecioHelper::MARGEN,
                        'Margen del artículo',
                        $article->percentage_gain.'%',
                        Numbers::price($final_price, true),
                        'Mas margen del articulo del '.$article->percentage_gain.'% = '.Numbers::price($final_price, true)
                    );
                    // Log::info('Y quedo en '.$final_price);
                }

                if (UserHelper::hasExtencion('vinoteca', $user)) {

                    $final_price = VinotecaPriceHelper::calcular_presentacion($article, $final_price);
                }
            }



            // Log::info('final_price: '.$final_price);
        } else {

            $des[] = DesglosePrecioHelper::seccion(
                DesglosePrecioHelper::CLAVE_PRECIO_FINAL,
                'Cálculo del precio final',
                'CALCULO DEL PRECIO FINAL'
            );
            $final_price = $article->price;
            $es_precio_manual = true;

            /*
             * Misión prueba-listas-siempre (3/11/2026): hasta acá solo llegaba una cuenta SIN listas.
             * Ahora llega también la cuenta con lista «Precio final» (ver la condición del if), que
             * puede tener además otras listas: esas se calculan igual que en el modo normal, desde la
             * base de antes de los márgenes, porque el precio manual es del artículo —o sea, de la
             * lista «Precio final», que se espeja al final de este método— y no de las demás. Sin
             * esto, un artículo con precio manual dejaría los pivotes de las otras listas sin
             * recalcular. El desglose de esa base se descarta a propósito, como el de más abajo.
             */
            if (UserHelper::uses_listas_de_precio($user)) {

                $base_para_las_listas = Self::calcular_base_antes_de_listas($article, $user);
                $base_para_las_listas = $base_para_las_listas['price'];

                if (UserHelper::motor_precios_por_moneda($user)) {

                    ArticlePriceTypeMonedaHelper::aplicar_precios_por_price_type_y_moneda($article, $base_para_las_listas, $user);

                    if (!is_null($price_type_id_para_descripcion) && !is_null($moneda_id_para_descripcion)) {
                        $des_lista = ArticlePriceTypeMonedaHelper::describir_lista_en_moneda($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                    }

                } else {
                    $des_lista = ArticlePricesHelper::aplicar_precios_segun_listas_de_precios($article, $base_para_las_listas, $user, $price_types, $price_type_id_para_descripcion);
                    // Misión venta-en-dolares: la cuenta que vende en dólares SIN la extensión calcula los pesos con el motor
                    // de arriba (que escribe la pivot que lee la tienda) y agrega los dólares por lista encima.
                    if (UserHelper::listas_en_dolares_sobre_pesos($user)) {
                        $des_otra_moneda = ArticlePriceTypeMonedaHelper::aplicar_otra_moneda_sobre_la_pivot($article, $base_para_las_listas, $user, $price_type_id_para_descripcion, $moneda_id_para_descripcion);
                        if (!is_null($des_otra_moneda)) {
                            $des_lista = $des_otra_moneda;
                        }
                    }
                }
            }

            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::PRECIO_MANUAL,
                'Precio fijado a mano',
                null,
                Numbers::price($final_price, true),
                'Usando el precio manual de '.Numbers::price($final_price, true)
            );
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::NOTA,
                'Acá no se suman impuestos ni IVA',
                'el precio es manual: se vende exactamente por ese valor',
                null,
                'No se suman impuestos sobre ventas ni IVA: el precio es manual y se vende exactamente por ese valor'
            );

            // El precio manual manda y no se toca, pero la base se calcula igual: es lo que el
            // front necesita para mostrar que margen implica ese precio (prompt 357/02). Los $des
            // de estos dos metodos se DESCARTAN a proposito: contarian pasos que no se aplicaron.
            if (!is_null($article->costo_real) && (float) $article->costo_real != 0.0) {

                $res = Self::calcular_base_antes_de_listas($article, $user);
                $res = Self::aplicar_margenes_de_proveedor_y_categoria($article, $res['price'], [], $provider_margin_preference, $provider_percentage);

                $article->base_margen = $res['price'];
                $article->base_margen_final = Self::base_margen_en_precio_de_venta($article, $res['price'], $user);

                if ((float) $article->base_margen != 0.0) {

                    /*
                     * El precio manual es lo que paga el cliente: lleva el IVA y los impuestos sobre
                     * ventas adentro (no se le suma nada, ver $es_precio_manual). La base, en cambio,
                     * es neta. Se miden en la misma magnitud: al precio se le saca lo que se le debe
                     * a ARCA y a los fiscos, igual que hace el camino de las listas con un precio
                     * fijado a mano. Con costo 2.263,64 e IVA 21 %, un precio manual de 3.600 daba
                     * 59 % (3.600 contra 2.263,64) y el margen real es 31,45 %.
                     */
                    $precio_neto = ArticlePricesHelper::quitar_iva_y_sale_taxes($article, $final_price, $user);
                    $margen_implicito = ($precio_neto - $article->base_margen) / $article->base_margen * 100;
                    $des[] = DesglosePrecioHelper::linea(
                        DesglosePrecioHelper::MARGEN,
                        'Margen implícito',
                        // El monto de la base va en el detalle y el porcentaje en el valor, y no al
                        // reves: lo que este renglon informa es el margen, la base es contra que se
                        // lo midio.
                        'sobre una base de '.Numbers::price($article->base_margen, true),
                        round($margen_implicito, 2).'%',
                        'Ese precio implica un margen del '.round($margen_implicito, 2).'% sobre la base de '.Numbers::price($article->base_margen, true)
                            .(abs($precio_neto - $final_price) > 0.005 ? ' (sin el IVA ni los impuestos que lleva el precio)' : '')
                    );
                }

            } else {
                $article->base_margen = null;
                $article->base_margen_final = null;
            }
        }

        // $final_price = ArticlePricesHelper::aplicar_iva($article, $final_price, $user);

        $res = ArticlePricesHelper::aplicar_recargos($article, $final_price, true, $des);
        $final_price = $res['price'];
        $des = $res['des'];
        
        // Log::info('aplico iva y final_price: '.$final_price);


        if (!$user->aplicar_descuentos_en_articulos_antes_del_margen_de_ganancia) {

            $res = ArticlePricesHelper::aplicar_descuentos($article, $final_price, $des);
            $final_price = $res['price'];
            $des = $res['des'];

            /**
             * 🔴 Este llamado pasaba `$des` en la 3.ª posicion, que es la del flag
             * `$luego_del_precio_final` (firma: aplicar_recargos($article, $price,
             * $luego_del_precio_final = false, $des = [])). Dos consecuencias, las dos medidas el
             * 16/9/2026 contra la produccion de golonorte:
             *
             * 1. El desglose acumulado se DESCARTABA. El 4.º parametro quedaba en su default `[]`,
             *    asi que todo lo anterior -- las secciones del costo real y del precio final, el
             *    margen, el IVA -- desaparecia, y el modal del boton "?" quedaba con los renglones
             *    que se emiten despues de esta linea: redondeo y precio final. Dos renglones, que
             *    es exactamente lo que reporto Lucas. Este bloque corre cuando
             *    `aplicar_descuentos_en_articulos_antes_del_margen_de_ganancia` esta en 0.
             *
             * 2. El flag recibia un array no vacio, o sea truthy. Se pasa `true` explicito para
             *    conservar EXACTAMENTE el precio que esta cuenta calcula hoy: en este punto $des
             *    nunca esta vacio, asi que el comportamiento no cambia para nadie.
             *
             * ⚠️ Lo que ese `true` conserva es un segundo defecto, y queda a proposito para no mover
             * precios en esta mision: los recargos con `luego_del_precio_final = 1` ya los aplico la
             * linea de mas arriba, asi que se aplican DOS VECES, y los de flag 0 no se aplican nunca
             * por este camino. Corregirlo cambia el precio de las cuentas que tengan recargos de
             * articulo con ese flag y pide su propia medicion -- esta declarado en el informe
             * 20260916-redondeo-listas-de-precios.
             */
            $res = ArticlePricesHelper::aplicar_recargos($article, $final_price, true, $des);
            $final_price = $res['price'];
            $des = $res['des'];

            // Log::info('Aplicando recargos despues del margen de ganancia');
        }

        // Capa 2 (Prompt 261): sale_taxes (IIBB y afines) se aplican con fórmula de división,
        // después del margen/price_type_surchages y ANTES del IVA de venta. Aplica siempre
        // (Responsable Inscripto o Monotributista), ya que es un impuesto distinto del IVA --
        // EXCEPTO sobre un precio manual (ver $es_precio_manual mas arriba): ese precio ya es el
        // que se cobra, tal cual.
        if (!$es_precio_manual) {

            $res = ArticlePricesHelper::aplicar_sale_taxes($article, $final_price, $user, $des);
            $final_price = $res['price'];
            $des   = $res['des'];
        }

        // $iva_ya_aplicado lo pone en true la rama price_from_cost_mas_iva de arriba: esa
        // modalidad ya incorpora el IVA en su propio calculo (linea ~309), asi que este bloque
        // no tiene que volver a aplicarlo o el 21% se suma dos veces (bug real, prompt 379/01).
        // No sacar esta condicion "para simplificar": es lo unico que evita la duplicacion.
        // $es_precio_manual corta lo mismo para un precio cargado a mano: se respeta tal cual, sin
        // importar la condicion fiscal de la cuenta (mision `precio-manual-no-suma-iva`, 10/9/2026).
        if (!$es_precio_manual && !$iva_ya_aplicado && !ArticlePricesHelper::iva_va_al_costo($user)) {

            $res = ArticlePricesHelper::aplicar_iva($article, $final_price, $user, $des);
            $final_price = $res['price'];
            $des   = $res['des'];
        }

        $res = Self::redondear($final_price, $user, $des);
        $final_price = $res['price'];
        $des = $res['des'];

        /**
         * El precio final se cuantiza a 2 decimales ACA, una sola vez, y no en cada comparacion.
         *
         * `articles.final_price` es DECIMAL(22,2): la base guarda 2 decimales y se acabo. Si en
         * memoria se deja la cola larga que sale de la cadena -- con IIBB, que se aplica por
         * DIVISION (ArticlePricesHelper::aplicar_sale_taxes), 150 / 0,965 = 155,44041450777202 --
         * entonces memoria y base valen cosas distintas, y la comparacion de mas abajo da "cambio"
         * en CADA recalculo aunque nadie haya tocado nada: $current_final_price se leyo de la base
         * (2 decimales) y $article->final_price tiene la cola. Un price_change espurio por articulo
         * por corrida, previus_final_price y final_price_updated_at pisados siempre, y el modal
         * "Precios actualizados: N" contando el catalogo entero.
         *
         * Va DESPUES de redondear() -- que es la ultima transformacion de VALOR: sus modos son de
         * magnitud (miles, centenas, decenas, de a 50, centavos) y cualquiera de ellos pisaria una
         * cuantizacion anterior -- y ANTES de que el valor se use para algo: el renglon TOTAL del
         * desglose, la asignacion a $article, el array del modo simulacion y la comparacion.
         *
         * 🔴 NO mover esto a los puntos de comparacion (aca, ProcessChunkSetFinalPrices::handle(),
         * InventoryLinkageHelper). Parece mas prolijo y es peor por dos motivos: el que agregue la
         * proxima comparacion vuelve a tener el bug y nada se lo avisa, y ademas no arregla lo que
         * se GUARDA -- price_changes.final_price, el literal SQL que arma
         * ActualizarBBDD::updateMasivo() y el renglon del desglose seguirian mostrando un numero
         * que la base no tiene. Se redondea en el origen, una vez, y todo lo de abajo queda bien
         * de arrastre.
         *
         * 🔴 La guarda is_null es para que round() no invente un precio. round(null, 2) devuelve
         * 0.0 en PHP 7.4, o sea que sin el if un articulo sin precio pasaria de NULL -- "no tiene
         * precio" -- a 0.00 -- "es gratis" --, y nadie se enteraria: la comparacion de mas abajo
         * no lo denuncia porque en PHP null == 0 es verdadero.
         *
         * Pero OJO con cuanto protege, que se midio y es menos de lo que parece: para que el null
         * llegue hasta aca hace falta una cuenta que saltee el early-return del principio (listas
         * de precio o ventas_en_dolares) Y que no tenga sale_taxes activos Y que el articulo no
         * aplique IVA Y que la cuenta no tenga ningun modo de redondeo prendido. Si alguna de
         * esas TRES ULTIMAS no se da, el null muere antes, aguas arriba: aplicar_sale_taxes() lo divide
         * (null / 0,965 = 0.0), aplicar_iva() lo suma, y 4 de los 5 modos de redondear() lo
         * aplastan (round(null, -1), ceil(null / 50) * 50, etc.).
         *
         * O sea que en la configuracion normal el articulo sin costo ni precio termina en 0.00
         * IGUAL, con guarda y todo, y la comparacion tampoco lo registra como cambio. Eso es un
         * defecto propio, PREEXISTENTE y distinto del que arregla este bloque; esta declarado en
         * informes/20260902-recalculo-no-infla-precios-cambiados.md. No borres la guarda por eso:
         * en la configuracion estrecha donde el null si llega, es lo unico que lo preserva.
         *
         * Ver el test el_articulo_sin_costo_ni_precio_conserva_el_final_price_en_null(), que arma
         * esa configuracion estrecha a mano justamente porque no es la de una cuenta cualquiera.
         */
        /**
         * 🔴 PERO NO SE CUANTIZA UN PRECIO QUE NO CAMBIO (misión preservar-precision-legacy-20261121).
         *
         * El párrafo de arriba supone `articles.final_price` DECIMAL(22,2). Golden-Breeze tiene la
         * columna con 6 decimales (deriva de esquema vieja) y artículos guardados como 0.266200: al
         * abrirlos y guardarlos sin tocar nada (o recalcularlos), el round(…, 2) los pasaba a 0.270000
         * (+1,4 %), pisaba previus_final_price y final_price_updated_at y dejaba un evento de
         * historial, aunque nadie hubiera cambiado el precio. Medido igual en v4.3.27 y v4.3.70.
         *
         * Por eso, si lo calculado coincide con lo que la base ya tiene (a menos de
         * TOLERANCIA_PRECIO_SIN_CAMBIO), se conserva lo guardado con su precisión y no se cuantiza:
         * la comparación de más abajo no ve cambio y no se registra nada. Es el mismo criterio de
         * "se arregla en el origen, una vez" y reemplaza al round sólo en ese caso.
         *
         * - Columna sana DECIMAL(22,2): current "155.44" contra calculado 155.4404… difiere más que la
         *   tolerancia, se cuantiza como siempre y da 155.44 = lo guardado: mismo resultado que antes.
         * - Cambio legítimo (costo, margen, dólar, redondeo): el calculado se aleja de lo guardado, se
         *   cuantiza a 2 decimales y se registra como siempre. Un artículo con cola que cambia de
         *   verdad queda canónico.
         * - El (float) del valor guardado puede hacer que Eloquent marque la columna sucia ("0.2662"
         *   contra "0.266200") y reescriba el mismo número: inocuo, el save() va con timestamps apagados.
         *
         * 🔴 NO "simplificar" quitando la rama: sin ella vuelve el 0.266200 -> 0.270000. Tampoco
         * comparar en cada consumidor (ver el párrafo de arriba).
         */
        if (!is_null($final_price)) {

            if (
                !is_null($current_final_price)
                && abs((float) $current_final_price - (float) $final_price) <= self::TOLERANCIA_PRECIO_SIN_CAMBIO
            ) {
                $final_price = (float) $current_final_price;
            } else {
                // 🔴 Numbers::cuantizar y no round(): en PHP 8.4 un precio calculado en x,xx5
                // (3417.6449999999995) bajaba a 3417.64 contra el 3417.65 guardado, registraba un cambio
                // de precio y pisaba previus_final_price. Ver Numbers::cuantizar().
                $final_price = Numbers::cuantizar($final_price, 2);
            }
        }

        /**
         * Renglon de cierre de la seccion del precio final unico.
         *
         * Es el unico renglon NUEVO que esta mision agrega al desglose; todos los demas son la misma
         * emision de siempre, ahora estructurada. Se agrega porque el desglose ahora tiene un estilo
         * de cierre (tipo TOTAL: monto grande, en color, con linea divisoria) y las otras dos
         * secciones ya cerraban con el suyo -- 'Costo Real queda en' y 'Precio final de la lista'--,
         * mientras que esta terminaba en el ultimo paso que hubiera tocado. O sea que el numero que
         * la persona fue a buscar quedaba gris, pintado como "Redondeo", y era el menos destacado de
         * la lista entera.
         *
         * Va DESPUES de redondear() a proposito: es el precio final de verdad, el que se guarda en
         * la columna, no un valor intermedio. Y queda adentro de la seccion, asi que
         * quitar_seccion_del_precio_final_unico() se lo lleva junto con el resto cuando lo que se
         * pidio es el desglose de una lista.
         */
        $des[] = DesglosePrecioHelper::linea(
            DesglosePrecioHelper::TOTAL,
            'Precio final',
            null,
            Numbers::price($final_price, true),
            'Precio final queda en = '.Numbers::price($final_price, true)
        );

        $article->final_price = $final_price;

        /*
         * La lista «Precio final» (misión prueba-listas-siempre, 3/11/2026): su pivote se escribe ACÁ,
         * con el precio final ya calculado y redondeado, y no en los motores de listas de más arriba
         * (que la saltean). Es un ESPEJO: el número es exactamente `articles.final_price`, con los
         * cuatro márgenes (proveedor, categoría, artículo, manual), los recargos, los impuestos, el
         * IVA, el redondeo y la cotización del dólar adentro, porque es el mismo número. Ver
         * espejar_lista_precio_final(). Una cuenta sin esa lista no entra (el helper devuelve sin
         * hacer nada).
         */
        if (UserHelper::uses_listas_de_precio($user)) {
            Self::espejar_lista_precio_final($article, $user, $final_price);
        }

        // if (
        //     !is_null($current_final_price)
        //     && $current_final_price != $article->final_price
        // ) {
        // Comparación DESPUÉS de cuantizar y de la preservación legacy: es lo que decide «sin cambio».
        $cambio_el_precio = $current_final_price != $article->final_price;

        if ($cambio_el_precio) {

            $article->previus_final_price = $current_final_price; 
            $article->final_price_updated_at = Carbon::now();
            PriceChangeController::store($article, $auth_user_id);
        }

        /*
         * 🔴 NO sacar: un guardado (o recálculo) sin cambios no completa cachés que la importación dejó
         * vacíos. La importación calcula el precio pero no persiste `base_margen`/`base_margen_final`
         * (Plazoleta: 44.460 de 44.462 en NULL); sin esto el primer PUT sin tocar nada los llenaba y el
         * comparador del humo de actualización marcaba DIFERENCIAS. Sólo si NI el precio final
         * persistible NI el costo real persistible cambiaron, y por columna: la que estaba NULL vuelve a
         * NULL; la que tenía valor se recalcula como siempre (un valor viejo no se congela). Se compara
         * lo persistible (nunca la rama de tolerancia: 6.98775 calculado contra 6.99 guardado no entra a
         * la tolerancia y es «sin cambio» igual). Ver PLAN guardar-sin-cambios-derivados-null.
         */
        /*
         * 🔴 NO sacar: un `costo_real` guardado en NULL sigue en NULL cuando la ficha dice que ni el costo, ni el
         * IVA, ni el proveedor cambiaron y el precio final tampoco (misión guardar-sin-cambios-costo-real-nulo).
         * El Kiosco Verde (artículo 1, sin costo) lo veía pasar de NULL a 0.000000 y Candyguay (artículo
         * 222234, con costo cargado) de NULL a 4500, junto con base_margen y base_margen_final: el comparador
         * del humo marcaba DIFERENCIAS. El cálculo corre completo (el precio final se arma con el costo real
         * calculado, por eso no se mueve) y recién acá se restituye el NULL; un cambio real llega sin el aviso
         * de la ficha, o con el precio cambiado, y se calcula como siempre. Es el criterio de más abajo para
         * `base_margen*` aplicado al costo real.
         */
        if (
            !$cambio_el_precio
            && is_null($costo_real_guardado)
            && ArticlePricesHelper::debe_conservar_costo_real($article)
        ) {
            $article->costo_real = null;
        }

        if (!$cambio_el_precio && Self::costo_real_sin_cambio($costo_real_guardado, $article->costo_real)) {

            if (is_null($base_margen_guardado)) {
                $article->base_margen = null;
            }

            if (is_null($base_margen_final_guardado)) {
                $article->base_margen_final = null;
            }
        }


        if (UserHelper::hasExtencion('articulos_precios_en_blanco', $user)) {

            // Se pasa $user para poder aplicar sale_taxes tambien en el precio en blanco (Prompt 261)
            $article = ArticlePricesHelper::set_precios_en_blanco($article, $user);
        }

        ProductService::add_article_to_sync($article);
        TiendaNubeSyncArticleService::add_article_to_sync($article);
        
        if ($guardar_cambios) {
            $article->timestamps = false;
            $article->save();

            /*
             * Combos calculados (misión combos-calculados, 30/9/2026): el artículo acaba de quedar
             * con su costo y su precio (y los de cada lista) escritos, así que los combos calculados
             * que lo incluyen tienen que rehacer su cuenta. Una consulta indexada y nada más cuando
             * el artículo no está en ningún combo calculado, que es casi siempre.
             *
             * 🔴 NO CUANDO EL MODO LOTE ESTÁ ENCENDIDO (`PreciosEnLote`: importaciones y recálculos
             * masivos). En ese modo los pivots de las listas todavía NO están en la base (se
             * escriben en bloque al volcar el lote), y un combo calculado leería los precios de
             * lista viejos y quedaría mal hasta el próximo cambio. Esos procesos cierran con su
             * propio recálculo de combos (FinalizeSetFinalPrices, FinalizeArticleImport,
             * MasiveUpdateHelper, ArticleProviderDiscountHelper, RollbackArticleImportHistory), ya
             * con todo escrito y una sola vez por corrida en vez de una por artículo.
             *
             * Va DESPUÉS del save() y no antes: el helper lee los artículos de la base, y antes
             * del save() vería los valores viejos.
             */
            if (!PreciosEnLote::esta_activo()) {
                ComboCalculadoHelper::recalcular_por_articulos([$article->id]);
            }

            if ($return_description) {

                /**
                 * Tarea 9: en una cuenta con listas, la seccion CALCULO DEL PRECIO FINAL no
                 * pertenece al desglose que se muestra al tocar el "?" de una lista. El comentario
                 * de esta misma funcion lo dice mas arriba: los renglones posteriores a las listas
                 * -margen del proveedor, de la categoria, del articulo- son del precio final UNICO
                 * y NO participan del precio de la lista, que arranca del costo real.
                 *
                 * Mostrarla sugiere que el precio de la lista sale de ahi. No sale. Y cuando la
                 * lista tiene el mismo porcentaje que el articulo los dos numeros coinciden, lo
                 * que refuerza la confusion en vez de aclararla.
                 *
                 * El calculo no cambia: cambia que renglones se acumulan. El precio final unico se
                 * sigue calculando y guardando igual.
                 */
                /**
                 * Y solo cuando lo que se pidio es el desglose de UNA LISTA, que es lo que tiene
                 * $des_lista cargado. El "?" del articulo -sin lista- sigue mostrando su seccion
                 * completa: ahi el precio final unico SI es la respuesta a lo que la persona
                 * pregunto, y cortarsela la dejaba con tres renglones y sin el calculo que fue a
                 * buscar. Medido en la verificacion: pasaba de 7 renglones a 3.
                 */
                /**
                 * La guarda pregunta por las DOS formas de tener listas. Preguntaba solo por
                 * uses_listas_de_precio(), que en una cuenta de margenes por categoria da false
                 * (`listas_de_precio = 0` + la extension `lista_de_precios_por_categoria`, que es
                 * justo el caso de golonorte): el desglose de la lista se pegaba DESPUES de la
                 * seccion del precio final unico y el modal mostraba los dos calculos, uno atras
                 * del otro, como si el de la lista saliera del otro. 16/9/2026.
                 */
                if (
                    count($des_lista)
                    && (
                        UserHelper::uses_listas_de_precio($user)
                        || UserHelper::hasExtencion('lista_de_precios_por_categoria', $user)
                    )
                ) {
                    $des = Self::quitar_seccion_del_precio_final_unico($des);
                }

                if (count($des_lista)) {
                    $des = array_merge($des, $des_lista);
                }

                return $des;
            }

            // Capa 3 (Prompt 263, hotfix Prompt 313): `precios_por_metodo_pago` ahora es un accessor
            // del modelo Article (getPreciosPorMetodoPagoAttribute), no se asigna aca para evitar que
            // save() posteriores en la misma request intenten persistir una columna inexistente.

            return $article;
        } else {
            return [
                'costo_real'            => $costo_real,
                'final_price'           => $final_price,
                'current_final_price'   => $current_final_price,
                // Base del margen del articulo (prompt 357/02): con esto el front deriva en vivo el
                // margen que implica un precio cargado a mano, con una division.
                'base_margen'           => $article->base_margen,
                // La misma base, expresada en precio de venta (con el IVA y los impuestos que
                // lleva un precio): contra esa el front mide el margen de un precio manual.
                'base_margen_final'     => $article->base_margen_final,
                // Capa 3 (Prompt 263): desglose de precio equivalente por metodo de pago (null si el
                // flag `precio_base_incluye_tarjeta` esta apagado o no hay reglas de recargo configuradas).
                'precios_por_metodo_pago' => ArticlePricesHelper::calcular_precios_por_metodo_pago_con_tarjeta_incluida($final_price, $user->id),
            ];
        }

    }

    /**
     * Escribe el pivote de la lista «Precio final» del dueño como espejo del precio del artículo
     * (misión prueba-listas-siempre, 3/11/2026, decisión D1 del plan).
     *
     * ─── Por qué un espejo y no una cadena de listas ──────────────────────────────────────────
     *
     * La cadena de una lista común arranca de la base de ANTES de los márgenes del proveedor, de la
     * categoría y del artículo, e ignora el precio manual. Para un negocio que nunca tuvo listas,
     * `articles.final_price` sale de todo eso. Si la lista «Precio final» se calculara como las
     * demás, daría otro número en cuanto el artículo tuviera cualquiera de esos cuatro márgenes (o
     * recargos, descuentos, vinoteca, costo en dólares sin cotizar); y "meter" esos márgenes en la
     * cadena de listas le cambiaría el precio a todo cliente que ya trabaja con listas. Espejar es lo
     * único que da el MISMO número en todos los casos, también cuando un margen cambie mañana: el
     * precio final se recalcula como siempre y la lista lo sigue.
     *
     * ─── Qué escribe ─────────────────────────────────────────────────────────────────────────
     *
     *  - `final_price`: `articles.final_price`, tal cual (en la moneda nativa del artículo, igual
     *    que la columna: ver PriceTypeHelper::moneda_nativa_del_precio()).
     *  - `percentage`: el margen del artículo (`percentage_gain`), que es lo que la tarjeta de la
     *    lista muestra como "Margen de X%" cuando hay dos o más listas.
     *  - `setear_precio_final`: 1 si el artículo tiene precio manual (`articles.price`), que es el
     *    "precio fijado a mano" de esa lista.
     *  - `previus_final_price`: el precio que el pivote tenía, sólo si el precio cambió; si no, su
     *    `previus` de antes (ArticlePricesHelper::previus_del_pivot()).
     *  - `precio_luego_de_recargos` y `monto_ganancia`: por aplicar_price_type_surchages(), igual
     *    que las demás listas (recargos de la lista, si los tuviera; ganancia neta de IVA e
     *    impuestos contra la misma base que usan las otras listas). Sin costo real, ganancia null.
     *  - `incluir_en_excel_para_clientes`: solo al crear la fila, el default de la lista.
     *
     * Con la extensión `ventas_en_dolares` además deja las dos filas de `article_price_type_monedas`
     * (ArticlePriceTypeMonedaHelper::espejar_precio_final_en_monedas()).
     *
     * Se escribe aunque $guardar_cambios sea false, como el resto de los pivotes de listas (ver el
     * docblock de setFinalPrice()), y en modo lote se registra para el volcado en bloque
     * (escribir_pivot_de_lista() lo resuelve).
     *
     * @param  \App\Models\Article  $article
     * @param  \App\Models\User     $user         El dueño (o un usuario que resuelve a él).
     * @param  float|null           $final_price  El precio final ya calculado y redondeado.
     * @return void
     */
    static function espejar_lista_precio_final($article, $user, $final_price) {

        $lista = PriceTypeHelper::lista_precio_final($user);

        if (is_null($lista) || is_null($article) || empty($article->id)) {
            return;
        }

        $final_price = is_null($final_price) ? null : (float) $final_price;

        $percentage = (is_null($article->percentage_gain) || $article->percentage_gain === '')
                        ? null
                        : (float) $article->percentage_gain;

        $manual = !is_null($article->price) && $article->price !== '';

        $relacion = PreciosEnLote::esta_activo()
                        ? PreciosEnLote::pivot_actual($article, $lista->id)
                        : $article->price_types()->find($lista->id);

        // Sólo se mueve si cambió el precio persistible de la lista (ver previus_del_pivot()).
        $previus_final_price = ArticlePricesHelper::previus_del_pivot($article, $lista->id, $relacion, $final_price);

        /*
         * La base contra la que las demás listas miden su ganancia (la de antes de los márgenes):
         * misma vara para todas. Sin costo real no hay base y la ganancia queda en null, que es lo
         * que la tarjeta lee como "nada que mostrar".
         */
        $base = null;

        if (!is_null($article->costo_real) && (float) $article->costo_real != 0.0) {
            $res_base = Self::calcular_base_antes_de_listas($article, $user);
            $base = $res_base['price'];
        }

        $res = ArticlePricesHelper::aplicar_price_type_surchages(
            $lista,
            $final_price,
            is_null($base) ? 0 : $base,
            null,
            is_null($base) ? null : $article,
            $user
        );

        $columnas_del_pivot = [
            'percentage'                => $percentage,
            'final_price'               => $final_price,
            'previus_final_price'       => $previus_final_price,
            'setear_precio_final'       => $manual ? 1 : 0,
            'precio_luego_de_recargos'  => $res['precio_luego_de_recargos'],
            'monto_ganancia'            => is_null($base) ? null : $res['monto_ganancia'],
        ];

        if (is_null($relacion)) {
            $columnas_del_pivot['incluir_en_excel_para_clientes'] = is_null($lista->incluir_en_lista_de_precios_de_excel)
                ? 1
                : (int) $lista->incluir_en_lista_de_precios_de_excel;
        }

        ArticlePricesHelper::escribir_pivot_de_lista($article, $lista->id, $columnas_del_pivot, true);

        if (UserHelper::hasExtencion('ventas_en_dolares', $user)) {
            ArticlePriceTypeMonedaHelper::espejar_precio_final_en_monedas($article, $user, $lista, $final_price, $percentage, $manual);
        }
    }

    /**
     * ¿El costo real persistible es el mismo que el guardado? Compara lo que la base guardaría, no con
     * una tolerancia: se redondea a los decimales del valor guardado tal como lo devuelve la base
     * ('3.850000' -> 6; una columna legacy de 2 decimales -> 2). Los dos NULL cuentan como igual; uno
     * solo, no.
     *
     * @param  string|float|null $guardado  Lo que tenía el artículo antes de calcular.
     * @param  string|float|null $nuevo     Lo que quedó calculado.
     * @return bool
     */
    static function costo_real_sin_cambio($guardado, $nuevo) {

        if (is_null($guardado) || is_null($nuevo)) {
            return is_null($guardado) && is_null($nuevo);
        }

        $texto     = (string) $guardado;
        $posicion  = strpos($texto, '.');
        $decimales = $posicion === false ? 0 : strlen($texto) - $posicion - 1;

        return abs(round((float) $nuevo, $decimales) - round((float) $guardado, $decimales)) < 0.0000001;
    }

    /**
     * La base del margen expresada en PRECIO DE VENTA: la base neta llevada a la magnitud en la que
     * se carga un precio manual (con el IVA y los impuestos sobre ventas que le correspondan).
     *
     * Existe porque el front calcula en vivo el margen que implica un precio que se esta tipeando,
     * y ese precio es lo que paga el cliente mientras `base_margen` es neto. Comparar los dos tal
     * cual infla el margen en el IVA entero (3.600 sobre 2.263,64 decia ~59 % y el real es ~31 %).
     * Con esta base la division del front no cambia: (precio - base_final) / base_final.
     *
     * Se obtiene con el factor del par acoplado de quitar_iva_y_sale_taxes() (que es un producto de
     * escalares, asi que alcanza con medirlo sobre 1): si esa funcion cambia, esta cambia con ella.
     *
     * @param  mixed       $article
     * @param  float|null  $base_neta
     * @param  mixed       $user
     * @return float|null  null si no hay base o si el factor no permite dividir.
     */
    static function base_margen_en_precio_de_venta($article, $base_neta, $user) {

        if (is_null($base_neta)) {
            return null;
        }

        $factor = (float) ArticlePricesHelper::quitar_iva_y_sale_taxes($article, 1, $user);

        if ($factor <= 0) {
            return null;
        }

        return (float) $base_neta / $factor;
    }

    static function cotizar($article, $user, $price, $des) {

        if (
            $article->cost_in_dollars
            && $user->cotizar_precios_en_dolares
        ) {
            if (!is_null($article->provider) && !is_null($article->provider->dolar) && (float)$article->provider->dolar > 0) {
                $price = $price * $article->provider->dolar;
                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::COTIZACION,
                    'Cotización del dólar',
                    'dólar del proveedor '.Numbers::price($article->provider->dolar, true),
                    Numbers::price($price, true),
                    'Cotizando al dolar del proveedor '.Numbers::price($article->provider->dolar, true).' = '.Numbers::price($price, true)
                );
            } else if ($article->cost_in_dollars > 0) {
                $price = $price * $user->dollar;
                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::COTIZACION,
                    'Cotización del dólar',
                    'dólar global '.Numbers::price($user->dollar, true),
                    Numbers::price($price, true),
                    'Cotizando al dolar global '.Numbers::price($user->dollar, true).' = '.Numbers::price($price, true)
                );
            }
            // Un renglón por artículo en dólares: en modo lote (PreciosEnLote: importación y
            // recálculo en segundo plano, 28/9/2026) no se loguea; fuera de él, como siempre.
            if (!PreciosEnLote::esta_activo()) {
                Log::info('Costo cotizado: '.$price);
            }
        }
        return [
            'price' => $price,
            'des'   => $des,
        ];
    }

    static function aplicar_descuentos_e_iva($article, $price, $user, $des) {

        $res = ArticlePricesHelper::aplicar_descuentos($article, $price, $des);
        $price = $res['price'];
        $des   = $res['des'];

        $res = ArticlePricesHelper::aplicar_recargos($article, $price, false, $des);
        $price = $res['price'];
        $des   = $res['des'];

        // Prompt 261: se elimina aplicar_provider_discounts() de este flujo. Las bonificaciones
        // del proveedor ya no pisan el costo real "de catálogo" del artículo (Capa 1). Pasan a
        // pre-completar campos editables en la orden de compra (prompt 262), fuera de este cálculo.

        if (ArticlePricesHelper::iva_va_al_costo($user)) {

            $res = ArticlePricesHelper::aplicar_iva($article, $price, $user, $des);
            $price = $res['price'];
            $des   = $res['des'];
        }

        return [
            'price' => $price,
            'des'   => $des,
        ];
    }

    /**
     * Aplica reglas de redondeo del usuario sobre un precio.
     *
     * @param float|int $price Precio base a redondear.
     * @param \App\Models\User $user Usuario autenticado con flags de redondeo.
     * @param array $des Descripciones acumuladas de cada transformación.
     * @return array{price:float|int,des:array}
     */
    static function redondear($price, $user, $des = []) {

        if ($user->redondear_miles_en_vender) {
            $price = round($price / 1000) * 1000;
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::REDONDEO,
                'Redondeo',
                'por mil',
                Numbers::price($price, true),
                'Redondeando por mil = '.Numbers::price($price, true)
            );
        }

        if ($user->redondear_centenas_en_vender) {

            if ($price > 100) {

                // `redondear_centenas_para_arriba` cambia el sentido del redondeo: siempre hacia la
                // centena de arriba (ceil) en vez de la más cercana (round). Sola, sin centenas
                // prendido, no hace nada: este `if` no se ejecuta. Apagada es exactamente lo de antes.
                if ($user->redondear_centenas_para_arriba) {
                    $price = ceil($price / 100) * 100;
                    $sentido = 'por centenas, hacia arriba';
                } else {
                    $price = round($price, -2);
                    $sentido = 'por centenas';
                }

                $des[] = DesglosePrecioHelper::linea(
                    DesglosePrecioHelper::REDONDEO,
                    'Redondeo',
                    $sentido,
                    Numbers::price($price, true),
                    'Redondeando '.$sentido.' = '.Numbers::price($price, true)
                );
            }
        }

        if ($user->redondear_precios_en_decenas) {
            $price = round($price, -1);
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::REDONDEO,
                'Redondeo',
                'por decenas',
                Numbers::price($price, true),
                'Redondeando por decenas = '.Numbers::price($price, true)
            );
        }

        if ($user->redondear_de_a_50) {
            $price = ceil($price / 50) * 50;
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::REDONDEO,
                'Redondeo',
                'de a 50',
                Numbers::price($price, true),
                'Redondeando de a 50 = '.Numbers::price($price, true)
            );
        }

        if ($user->redondear_precios_en_centavos) {
            $price = round($price);
            $des[] = DesglosePrecioHelper::linea(
                DesglosePrecioHelper::REDONDEO,
                'Redondeo',
                'de centavos',
                Numbers::price($price, true),
                'Redondeando centavos = '.Numbers::price($price, true)
            );
        }
        return [
            'price' => $price,
            'des'   => $des,
        ];
    }

    static function setStockFromStockMovement($article) {
        Log::info($article->name. ' stock_movements: ');
        Log::info($article->stock_movements);
        if (count($article->stock_movements) == 1) {
            $fisrt_stock_movement = $article->stock_movements[0];
            if (is_null($fisrt_stock_movement->to_address_id)) {
                $article->stock = $fisrt_stock_movement->amount;
                $article->save();
            } else {
                $article->addresses()->attach($fisrt_stock_movement->to_address_id, [
                    'amount'    => $fisrt_stock_movement->amount,
                ]);
                Log::info('se agrego address '.$fisrt_stock_movement->to_address->street.' a '.$article->name);
                Self::setArticleStockFromAddresses($article);
            }
        }
    }

    static function clearCost($article) {
        $cost = substr($article->cost, 0, strpos($article->cost, '.'));
        $decimals = substr($article->cost, strpos($article->cost, '.')+1);
        if (substr($decimals, 2) == '0000') {
            $decimals = substr($decimals, 0, 2);
        }
        $article->cost = floatval($cost.'.'.$decimals);
    }

    static function getById($articles_ids) {
        $models = [];
        foreach ($articles_ids as $id) {
            $models[] = ArticleHelper::getFullArticle($id);
        }
        return $models;
    }

    static function getChartsFromArticle($id, $from_date, $until_date) {
        $result = [];
        $index = 0;
        $start = Carbon::parse($from_date);
        $end = Carbon::parse($until_date);
        while ($start <= $end) {
            $from_date = $start->format('Y-m-d H:i:s');
            $until_date = $start->addDay()->format('Y-m-d H:i:s');
            $sales = Sale::where('user_id', UserHelper::userId())
                            ->whereHas('articles', function(Builder $query) use ($id) {
                                $query->where('article_id', $id);
                            })
                            ->whereBetween('created_at', [$from_date, $until_date])
                            ->get();
            if (count($sales) >= 1) {
                $unidades_vendidas = 0;
                foreach ($sales as $sale) {
                    foreach ($sale->articles as $article) {
                        if ($article->id == $id) {
                            $unidades_vendidas += $article->pivot->amount;
                        }
                    }
                }
                $result[$index]['date'] = $from_date;
                $result[$index]['unidades_vendidas'] = $unidades_vendidas;
                $index++;
            }
        }
        return $result;
    }

    static function getSalesFromArticle($article_id, $from_date, $until_date) {
        $inicio = Carbon::parse($from_date)->startOfDay();
        $fin    = Carbon::parse($until_date)->endOfDay();

        $sales = Sale::query()
                ->where('user_id', UserHelper::userId())
                ->whereHas('articles', function (Builder $query) use ($article_id) {
                    $query->where('articles.id', $article_id);
                })
                ->whereBetween('sales.created_at', [$inicio, $fin])
                ->orderBy('created_at', 'DESC')
                ->withAll()
                ->get();


        return $sales;
    }

    static function lastProviderPercentageGain($article) {
        if (!is_null($article->provider) && $article->provider->percentage_gain) {
            return $article->provider->percentage_gain;
        } 
        return null;
        // $last_provider = Self::lastProvider($article);
        // if (!is_null($last_provider) && !is_null($last_provider->percentage_gain)) {
        //     return $last_provider->percentage_gain;
        // }
        // return null;
    }

    static function lastProvider($article) {
        if (count($article->providers) >= 1) {
            $last_provider = $article->providers[count($article->providers)-1];
            if (!is_null($last_provider)) {
                return $last_provider;
            }
        }
        return null;
    }

    static function hasIva($article) {
        return !is_null($article->iva) && $article->iva->percentage != '0' && $article->iva->percentage != 'Exento' && $article->iva->percentage != 'No Gravado'; 
    }

    static function setIva($articles) {
        $ct = new Controller();
        foreach ($articles as $article) {
            $article->iva_id = $ct->getModelBy('ivas', 'id', $article->iva_id, false, 'percentage'); 
        }
        return $articles;
    }

    static function attachProvider($request, $article, $actual_provider_id = null, $actual_stock = null) {
        if ($actual_provider_id != $request->provider_id || $actual_stock != $request->stock) {
            $article->providers()->attach($request->provider_id, [
                                            'amount' => $request->stock,
                                            'cost'   => $request->cost,
                                            'price'  => $article->final_price,
                                        ]);
            Log::info('Se agrego provider');
        }
    }

    static function saveProvider($article, $request) {
        if (
            // No tiene provedor y llega uno en request
            (count($article->providers) == 0 && $request->provider_id != 0) ||

            // Tiene provedores, llega provedor en request, y el ultimo proveedor que tiene es distinto del que llego
            (count($article->providers) >= 1 && $request->provider_id != 0 && $article->providers[count($article->providers)-1]->id != $request->provider_id) ||

            // Tiene proveedor, llega el mismo proveedor pero con otro costo
            (count($article->providers) >= 1 && $article->providers[count($article->providers)-1]->id == $request->provider_id && $article->cost != $request->cost) ||

            // Tiene proveedor, llega el mismo proveedor pero con otro stock
            (count($article->providers) >= 1 && $article->providers[count($article->providers)-1]->id == $request->provider_id && $article->stock != $request->stock)
        ) {
            Log::info('entro a guardar proveedor');
            $request_stock = (float)$request->stock;
            if ($request_stock > 0) {
                if (!is_null($article->stock)) {
                    $stock_actual = $article->stock;
                } else {
                    $stock_actual = 0;
                }
                $amount = $request_stock - $stock_actual;
            } else {
                $amount = null;
            }
            $article->providers()->attach($request->provider_id, [
                                    'amount'    => $amount,
                                    'cost'      => $request->cost,
                                    // 'price'     => $request->price,
                                ]);
        }
    }

    static function setDiscount($articles) {
        foreach ($articles as $article) {
            if (count($article->article_discounts) >= 1) {
                $article->slug = $article->article_discounts[0]->percentage;
            } else {
                $article->slug = 'no tinee';
            }
            // foreach ($article->article_discounts as $discount) {
            //     $article->slug .= $discount->percentage.' ';
            // }
        }
        return $articles;
    }

    /**
     * Chequea los avisos de "avisame cuando esté disponible" de un artículo y dispara el mail
     * correspondiente cuando corresponde.
     *
     * Regla de oro: notificar avisos NUNCA puede romper la operación de stock que la disparó
     * (setArticleStock corre en el mismo request con QUEUE_CONNECTION=sync). Por eso todo el
     * cuerpo va envuelto en un try/catch general que loguea y no relanza.
     *
     * @param \App\Models\Article|null $article Artículo cuyo stock se acaba de actualizar.
     * @param float|null $stock_anterior Stock que tenía el artículo ANTES del movimiento que
     *      disparó este chequeo. Se usa para detectar la transición sin-stock -> con-stock
     *      (0/negativo -> positivo). Si viene null (call sites viejos sin actualizar), se
     *      mantiene el comportamiento anterior: dispara con stock >= 1 sin mirar la transición.
     * @return void
     */
    static function checkAdvises($article, $stock_anterior = null) {
        try {
            // Sin artículo (o sin id), no hay nada que chequear.
            if (is_null($article) || is_null($article->id)) {
                return;
            }

            // Stock actual normalizado a float, contemplando null como 0.
            $stock_actual = is_null($article->stock) ? 0 : (float) $article->stock;

            // Si no hay stock, no hay nada que avisar.
            if ($stock_actual < 1) {
                return;
            }

            // Disparar solo en la transición sin-stock -> con-stock. Si ya tenía stock antes de
            // este movimiento, no es un "ingreso de stock" para el que estaba esperando (ej: una
            // venta que deja el stock en 3 no debe disparar el mail de "ingresó nuevo stock").
            if (!is_null($stock_anterior) && (float) $stock_anterior >= 1) {
                return;
            }

            // Avisos pendientes para este artículo.
            $advises = Advise::where('article_id', $article->id)->get();
            if (count($advises) < 1) {
                return;
            }

            // Gate por cliente (prompt 383, reemplaza a env('SEND_MAILS')). Se resuelve una sola vez
            // para todos los avisos de este articulo.
            // $article puede llegar como stdClass parcial desde algunos callers de stock, asi que el
            // user_id se resuelve del modelo real si el objeto no lo trae.
            $owner_id = (isset($article->user_id) && !is_null($article->user_id)) ? $article->user_id : null;

            if (is_null($owner_id)) {
                $article_model = Article::find($article->id);
                $owner_id = is_null($article_model) ? null : $article_model->user_id;
            }

            if (!MailNotificationConfigHelper::avisarIngresoStock($owner_id)) {
                // Avisos deshabilitados para este cliente: los avisos quedan PENDIENTES, no se
                // borran, para poder mandarlos si el comercio los habilita mas adelante.
                Log::info('checkAdvises: avisos de stock deshabilitados para el cliente, quedan pendientes', [
                    'article_id' => $article->id,
                    'user_id'    => $owner_id,
                    'advises'    => count($advises),
                ]);
                return;
            }

            foreach ($advises as $advise) {
                // Un advise roto (email inválido, etc.) no debe cortar a los demás.
                try {
                    // Normalizo el email antes de validarlo.
                    $email = trim((string) $advise->email);

                    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                        // Fila basura (endpoint sin validar antes de prompts 354/355): se borra.
                        Log::warning('checkAdvises: advise con email invalido, se borra', [
                            'advise_id'  => $advise->id,
                            'article_id' => $article->id,
                            'email'      => $email,
                        ]);
                        $advise->delete();
                        continue;
                    }

                    ProcessSendAdviseMail::dispatch($advise, $article);
                } catch (\Exception $e) {
                    Log::error('checkAdvises: error procesando advise individual', [
                        'advise_id'  => isset($advise->id) ? $advise->id : null,
                        'article_id' => $article->id,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Exception $e) {
            // Nunca dejar que un fallo de avisos rompa la operación de stock que lo disparó.
            Log::error('checkAdvises: error general, no se afecta el stock', [
                'article_id' => isset($article->id) ? $article->id : null,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    static function discountStock($id, $amount, $sale, $previus_articles, $se_esta_confirmando_por_primera_vez = false, $article_variant_id = null) {
        $article = new \stdClass();
        $article->id = $id;

        Log::info('discountStock');

        $res = Self::get_amount_for_stock_movement($sale, $article, $amount, $previus_articles, $se_esta_confirmando_por_primera_vez, $article_variant_id);

        $concepto = $res['concepto'];
        $amount = $res['amount'];

        Log::info('amount: '.$amount);
        if ($amount != 0) {
            Self::storeStockMovement($article, $sale->id, $amount, $sale->address_id, null, $concepto, $article_variant_id);
        }

    }



    /*
        Chequeo si hay previus_articles
            * Si hay, es porque se esta editando una venta
                Entonces busco la cantidad previa
                    Si la encuentro, obtengo la direfencia entre la cantidad previa y la nueva
                    Si no la encuentro, retorno la cantidad original y el concepto de Venta

            * Si no hay, retorno la cantidad original y el concepto de Venta

        🔴 La cantidad previa se busca por articulo Y variante, y SUMANDO todos los renglones que
        coincidan (auditoria de stock, 5/9/2026). Antes se comparaba solo el id y se quedaba con el
        ULTIMO renglon que matcheara: en una venta con dos variantes del mismo articulo (Remera M
        x2 y Remera L x3), al actualizarla sin tocar nada, la M leia "antes habia 3" y generaba un
        Act Venta de +1 que no correspondia; y con la extension `varios_precios` (un articulo con
        varios renglones de precio) se leia un solo renglon en vez de la suma.
    */

    static function get_amount_for_stock_movement($sale, $article, $amount, $previus_articles, $se_esta_confirmando_por_primera_vez, $article_variant_id = null) {
        if (!is_null($previus_articles) && !$se_esta_confirmando_por_primera_vez) {
            $previus_amount = null;
            $new_amount = null;

            foreach ($previus_articles as $previus_article) {
                if (
                    $previus_article->id == $article->id
                    && Self::misma_variante($previus_article->pivot->article_variant_id, $article_variant_id)
                ) {
                    $previus_amount = (float)$previus_amount + (float)$previus_article->pivot->amount;
                }
            }

            if (!is_null($previus_amount)) {
                $new_amount = (float)$previus_amount - (float)$amount;

                return [
                    'amount'    => $new_amount,
                    'concepto'  => 'Act Venta',
                ];
            }
        }
        return [
            'amount'    => -(float)$amount,
            'concepto'  => 'Venta',
        ];
    }

    /**
     * Si dos ids de variante son "la misma": null, 0 y '' cuentan como "sin variante".
     *
     * @param  mixed  $a
     * @param  mixed  $b
     * @return bool
     */
    static function misma_variante($a, $b) {
        $a = (is_null($a) || $a === '' || (int)$a == 0) ? null : (int)$a;
        $b = (is_null($b) || $b === '' || (int)$b == 0) ? null : (int)$b;
        return $a === $b;
    }

    static function storeStockMovement($article, $sale_id, $amount, $from_address_id = null, $to_address_id = null, $concepto = null, $article_variant_id = null) {

        $ct = new StockMovementController();

        $data = [

            'model_id'                      => $article->id,
            'from_address_id'               => $from_address_id,
            'to_address_id'                 => $to_address_id,
            'amount'                        => $amount,
            'sale_id'                       => $sale_id,
            'concepto_stock_movement_name'  => $concepto,
            'article_variant_id'            => $article_variant_id,
        ];

        $ct->crear($data, false);
    }

    static function setArticleStockFromAddresses($article, $check_linkage = true, $user_id = null) {

        if (is_null($user_id)) {
            $user_id = UserHelper::userId();
        }

        if (!is_object($article)) {
            $article = Article::find($article['id']);
        }

        $article->load('addresses');

        if (!is_null($article)
            && (
                    count($article->addresses) >= 1
                    || count($article->article_variants) >= 1
                )
            ) {

            $stock = 0;

            if (count($article->article_variants) >= 1) {
                
                Log::info('Se seteo stock de las direcciones con variants');

                $variants_con_addresses = false;

                $addresses = Self::get_addresses($user_id);
                
                foreach ($article->article_variants as $article_variant) {
                    
                    if (count($article_variant->addresses) >= 1) {

                        $variants_con_addresses = true;

                        // $addresses = Self::get_addresses($user_id);

                        $article_variant_stock = 0;

                        foreach ($article_variant->addresses as $variant_address) {

                            $addresses[$variant_address->pivot->address_id] += (float)$variant_address->pivot->amount;

                            $article_variant_stock += (float)$variant_address->pivot->amount;

                            $stock += (float)$variant_address->pivot->amount;
                        }

                        $article_variant->stock = $article_variant_stock;
                        $article_variant->save();

                    } else {

                        // Log::info('Sumando '.$article_variant->stock.' de la variante '.$article_variant->variant_description);

                        $stock += (float)$article_variant->stock;

                    }

                }

                if ($variants_con_addresses) {

                    Self::actualizar_article_addresses($article, $addresses);
                    Log::info('Se actualizaron las addresses en base a las direcciones de las variantes');
                }

                /*
                    Con variantes la suma se hizo en PHP: se escribe con una sentencia directa, sin
                    pasar por save(), que arrastraria cualquier otro atributo sucio del modelo.
                    🔴 Tiene que estar ADENTRO de esta rama: cuando la variante reparte por depositos,
                    CheckGlobalStock no toca `articles.stock` (el articulo tiene depositos) y este es
                    el unico lugar que lo deja igual a la suma de sus variantes.
                */
                DB::table('articles')
                    ->where('id', $article->id)
                    ->update(['stock' => $stock]);

            } else if (count($article->addresses) >= 1) {

                /*
                    La suma la hace el SQL en la misma sentencia que escribe: `stock = SUM(depositos)`.
                    Sumar en PHP y guardar despues dejaba una ventana en la que otro movimiento del
                    mismo articulo ya habia tocado un deposito, y el ultimo en escribir pisaba con una
                    suma vieja. Asi el numero que queda es la suma de lo que hay en la base en el
                    instante de escribir.
                */
                DB::table('articles')
                    ->where('id', $article->id)
                    ->update([
                        'stock' => DB::raw('(SELECT COALESCE(SUM(aa.amount), 0) FROM address_article aa WHERE aa.article_id = '.(int)$article->id.')'),
                    ]);

                $stock = (float)DB::table('articles')->where('id', $article->id)->value('stock');

                Log::info('Se seteo stock con direcciones = '.$stock);
            }

            /*
                El modelo en memoria queda al dia y con el stock marcado como ORIGINAL: asi ningun
                save() posterior sobre este mismo modelo (SetProvider, SetStockUpdatedAt, los
                helpers de precio) vuelve a escribir el stock desde memoria y pisa lo que otro
                movimiento pudo sumar en el medio. Antes aca habia un save() del modelo entero.
            */
            $article->stock = $stock;
            $article->syncOriginalAttribute('stock');

            if ($check_linkage) {
                $ct = new InventoryLinkageHelper();
                $ct->check_is_agotado($article);
            }
        } 
    }

    static function actualizar_article_addresses($article, $addresses) {
            
        $article->addresses()->sync([]);

        Log::info('actualizar_article_addresses:');
        Log::info($addresses);
        
        foreach ($addresses as $address_id => $amount) {

            $_address = Address::find($address_id);  
            
            // $this->info($_address->street.' = '.$amount);
            
            $article->addresses()->attach($address_id, [
                'amount'    => $amount,
            ]); 
        }
    }

    static function get_addresses($user_id) {

        $addresses = [];

        $user_addresses = Address::where('user_id', $user_id)
                                    ->get();

        foreach ($user_addresses as $address) {
            
            $addresses[$address->id] = 0;
        }

        return $addresses;
    }

    static function resetStock($article, $amount, $sale) {
        Self::storeStockMovement($article, $sale->id, $amount, null, $sale->address_id, 'Se elimino la venta', $article->pivot->article_variant_id);
    }

    static function getShortName($name, $length) {
        if (strlen($name) > $length) {
            $name = substr($name, 0, $length) . '..';
        }
        return $name;
    }

    static function setSpecialPrices($article, $request) {
        $special_prices = SpecialPrice::where('user_id', UserHelper::userId())->get();
        if ($special_prices) {
            $article->specialPrices()->sync([]);
            foreach ($special_prices as $special_price) {
                if ($request->{$special_price->name} != '') {
                    $article->specialPrices()
                    ->attach(
                        $special_price->id, 
                        ['price' => (double)$request->{$special_price->name}]
                    );
                }
            }
        }
    }

    static function setDeposits($article, $request) {
        $article->deposits()->detach();
        if (isset($request->deposits)) {
            foreach ($request->deposits as $deposit) {
                if (isset($deposit['pivot']) && $deposit['pivot']['value'] != '') {
                    $article->deposits()->attach($deposit['id'], [
                                                    'value' => $deposit['pivot']['value'],
                                                ]);
                }
            }
        }
    }

    static function setTags($article, $tags) {
        $article->tags()->sync([]);
        if (isset($tags)) {
            foreach ($tags as $tag) {
                $article->tags()->attach($tag['id']);
            }
        }
    }

    static function setDescriptions($article, $descriptions) {
        $article_descriptions = Description::where('article_id', $article->id)
                                            ->get();
        foreach ($article_descriptions as $article_description) {
            $article_description->delete();
        }
        if ($descriptions) {
            foreach ($descriptions as $description) {
                // $description = (array) $description;
                if (isset($description['content']) && !is_null($description['content'])) {
                    Description::create([
                        'title'      => isset($description['title']) ? StringHelper::onlyFirstWordUpperCase($description['title']) : null,
                        'content'    => $description['content'],
                        'article_id' => $article->id,
                    ]);
                }
            }
        }
    }

    static function setSizes($article, $sizes_id) {
        $article->sizes()->sync([]);
        if ($sizes_id) {
            foreach ($sizes_id as $size_id) {
                $article->sizes()->attach($size_id);
            }
        }
    }

    static function setColors($article, $colors) {
        $article->colors()->sync([]);
        if ($colors) {
            foreach ($colors as $color) {
                $article->colors()->attach($color['id']);
            }
        }
    }

    static function setCondition($article, $condition_id) {
        if ($condition_id) {
            $article->condition_id = $condition_id;
            $article->save();
        }
    }

    static function deleteVariants($article) {
        foreach ($article->variants as $variant) {
            $variant->delete();
        }
    }

    static function getStockVariantToAdd($variant) {
        if (isset($variant['stock_to_add']) && $variant['stock_to_add'] != '') {
            return $variant['stock'] + $variant['stock_to_add'];
        }
        return $variant['stock'];
    }

    /**
     * Slug único (por dueño) para el nombre de un artículo: `x`, y si está tomado `x-1`, `x-2`…
     *
     * El slug es la URL pública del artículo en la tienda, así que tiene que ser estable.
     *
     * @param string $name Nombre del artículo.
     * @param int|null $ignore_id Id del artículo que se está editando: no cuenta como "tomado"
     *                            (si no, el artículo choca consigo mismo y el slug alterna).
     * @param int|null $user_id Dueño; por defecto el del usuario logueado.
     * @return string
     */
    static function slug($name, $ignore_id = null, $user_id = null) {
        if (is_null($user_id)) {
            $user_id = UserHelper::userId();
        }

        // Base del slug: cada candidato se arma desde acá, nunca desde el candidato anterior
        $base = Str::slug($name);
        $slug = $base;
        $index = 1;

        while (self::slug_tomado($slug, $ignore_id, $user_id)) {
            $slug = $base.'-'.$index;
            $index++;
        }
        return $slug;
    }

    /**
     * Dice si otro artículo del dueño ya usa ese slug. Un solo lugar para la primera
     * comprobación y para las del bucle, así todas aplican el mismo dueño y el mismo `$ignore_id`.
     *
     * @param string $slug
     * @param int|null $ignore_id Artículo que no se cuenta (el que se está editando).
     * @param int $user_id
     * @return bool
     */
    private static function slug_tomado($slug, $ignore_id, $user_id) {
        $consulta = Article::where('user_id', $user_id)
                            ->where('slug', $slug);

        if (!is_null($ignore_id)) {
            $consulta->where('id', '!=', $ignore_id);
        }

        return !is_null($consulta->first());
    }

    static function setArticlesKey($articles) {
        foreach ($articles as $article) {
            if ($article->pivot->variant_id) {
                $article->key = $article->id . '-' . $article->pivot->variant_id;
            } else {
                $article->key = $article->id;
            }
        }
        return $articles;
    }

    static function setArticlesKeyAndVariant($articles) {
        foreach ($articles as $article) {
            if (isset($article->pivot) && $article->pivot->variant_id) {
                foreach ($article->variants as $variant) {
                    if ($variant->id == $article->pivot->variant_id) {
                        $article->variant = $variant;
                    }
                }
                $article->key = $article->id . '-' . $article->pivot->variant_id;
            } else {
                $article->key = $article->id;
            }
        }
        return $articles;
    }

    static function getFullArticle($article_id) {
        $article = Article::where('id', $article_id)
                            ->withAll()
                            ->first();
        // $article = Self::setPrices([$article])[0];
        return $article;
    }

    static function price($price) {
        /* Mismo formato de siempre; `Numbers::price()` tolera lo que no es un número (PHP 8: TypeError). */
        return Numbers::price($price, true);
    }

    /**
     * La primera imagen del articulo, tal como quedo guardada.
     *
     * ⚠️ HASTA EL 21/9/2026 ESTA FUNCION DEVOLVIA UNA URL ROTA EN PRODUCCION: reprocesaba la
     * hosting_url insertando "public/" y terminaba en `"public/https://..."` o en
     * `.../public/public/storage/...` (404). Por eso la mision asistente-omnisciente escribio
     * primera_imagen_publica() al lado, que es la que usa el asistente. El mismo dia, y en
     * paralelo, la mision del logo del Ticket 2.0 saco ese reprocesado de aca (ver el comentario
     * de adentro): las dos ahora devuelven lo mismo para una URL guardada por ImageController.
     *
     * primera_imagen_publica() se queda igual y sigue siendo la que usa el asistente: normaliza
     * ademas las formas que esta no cubre (una ruta relativa, un data:, una URL de otro host) y
     * garantiza que lo que sale es absoluto o null, que es lo que necesita quien la manda afuera
     * del sistema (Meta rechaza cualquier otra cosa).
     */
    static function getFirstImage($article) {
        if (count($article->images) >= 1) {
            $first_image = $article->images[0]->hosting_url;
            foreach ($article->images as $image) {
                if ($image->first != 0) {
                    $first_image = $image->hosting_url;
                }
            }
            // hosting_url ya es la URL publica final: ImageController la arma con
            // ApiUrlHelper::storage(), que es el unico lugar que decide si corresponde /public
            // segun VPS/APP_ENV (grupos 230 y 237). Reprocesarla aca con otra regla (antes:
            // insertar "public/" antes de "storage" si APP_ENV era exactamente "production")
            // duplicaba el segmento en instalaciones que ya lo tenian (.../public/public/storage/...,
            // 404) y lo agregaba de mas en las que no lo necesitaban. No volver a tocarla.
            return $first_image;
        }
        return null;
    }

    /**
     * La foto que representa al articulo, como URL publica ABSOLUTA y lista para usarse afuera
     * del sistema: la miniatura del chat del asistente, la imagen que el admin le manda al dueno
     * por WhatsApp y la ficha de una mencion.
     *
     * Elige la misma imagen que getFirstImage() --la marcada con `first`, o la primera-- y resuelve
     * la URL con ApiUrlHelper::url_publica_de_imagen(), que es el unico lugar del repo que sabe
     * cuando esta instalacion sirve desde `/public` y cuando desde la raiz. Devuelve null cuando el
     * articulo no tiene foto o cuando la que tiene no da para armar una URL.
     *
     * 🔴 POR QUE ES UNA FUNCION NUEVA Y NO UN ARREGLO DE getFirstImage(). Esa funcion la sigue
     * consumiendo el Mostrador (`Services/Mostrador/RecolectorBase.php:392`), que esta en
     * produccion y no es de esta mision. Se arregla el llamador del asistente, que es el que le
     * muestra la foto al dueno, y se deja la vieja quieta hasta que alguien mida de que depende su
     * salida actual. La regla de eleccion esta copiada a proposito: es el precio de no tocarla.
     * Cuando el Mostrador migre tambien, getFirstImage() se borra y la copia se va con ella.
     *
     * @param  \App\Models\Article  $article  Con la relacion `images` cargada.
     * @return string|null
     */
    static function primera_imagen_publica($article) {
        if (count($article->images) < 1) {
            return null;
        }
        $hosting_url = $article->images[0]->hosting_url;
        foreach ($article->images as $image) {
            if ($image->first != 0) {
                $hosting_url = $image->hosting_url;
            }
        }
        return ApiUrlHelper::url_publica_de_imagen($hosting_url);
    }
}
