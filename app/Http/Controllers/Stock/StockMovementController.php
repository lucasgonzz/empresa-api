<?php

namespace App\Http\Controllers\Stock;

use App\Http\Controllers\CommonLaravel\Helpers\RequestHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CartArticleAmountInsificienteHelper;
use App\Http\Controllers\Helpers\GlobalHelper;
use App\Http\Controllers\Helpers\InventoryLinkageHelper;
use App\Http\Controllers\Helpers\StockMovementSearchHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Http\Controllers\Helpers\lotes\ActivarLotesHelper;
use App\Http\Controllers\Helpers\lotes\LoteStockHelper;
use App\Http\Controllers\Stock\SetArticleStock\MaterializarGlobal;
use App\Http\Controllers\Stock\SetArticleStock\SetArticleStock;
use App\Http\Controllers\Stock\SetConcepto;
use App\Http\Controllers\Stock\SetProvider;
use App\Http\Controllers\Stock\SetStockUpdatedAt;
use App\Jobs\ProcessSyncArticleToTiendaNube;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\ConceptoStockMovement;
use App\Models\StockMovement;
use App\Services\MercadoLibre\ProductService;
use App\Services\TiendaNube\TiendaNubeSyncArticleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StockMovementController extends Controller
{

    function __construct($update_tienda_nube = true) {
        $this->update_tienda_nube = $update_tienda_nube;
    }

    
    /**
     * Historial de movimientos de stock de un artículo, con búsqueda avanzada opcional por query string
     * (address_id, fecha_desde, fecha_hasta, cantidad_min/max, stock_resultante_min/max y
     * stock_resultante_en). La lógica vive en StockMovementSearchHelper.
     *
     * @param \Illuminate\Http\Request $request  Aporta el query string con los filtros.
     * @param int $article_id
     * @param int $ultimos_movimientos  Límite, aplicado después de filtrar.
     * @param int $concepto_id  0 = todos los conceptos.
     * @return \Illuminate\Http\JsonResponse  {models: [...]}
     */
    function index(Request $request, $article_id, $ultimos_movimientos, $concepto_id) {
        $models = StockMovementSearchHelper::search($article_id, $ultimos_movimientos, $concepto_id, $request->query());

        return response()->json(['models' => $models], 200);
    }

    // function index($article_id) {
    //     $models = StockMovement::where('article_id', $article_id)
    //                             ->orderBy('id', 'DESC')
    //                             ->with('article_variant')
    //                             ->get();
                                
    //     return response()->json(['models' => $models], 200);
    // }

    /*
        * Store solo se llama desde el modal de stock del Listado
    */

    function store(Request $request, $set_updated_at = true, $owner = null, $auth_user_id = null, $segundos_para_agregar = null) {

        /*
         * Alta MANUAL con una sucursal que ya no existe (misión eliminar-sucursal-con-stock,
         * 5/10/2026): el usuario la eligió explícitamente en el modal, así que no se le cambia por
         * otra en silencio (eso hace crear() con los comprobantes): se le avisa. Pasa con una
         * pestaña abierta desde antes de que alguien borrara la sucursal. Con el criterio del motor
         * (existe_para_stock): la fila de un domicilio de comprador que dejó un pedido de la tienda se
         * tiene que poder corregir a mano desde este mismo modal.
         */
        // El dueño que recibe store() si lo pasan (la firma lo admite), si no el de la sesión.
        $owner_id = is_null($owner) ? $this->userId() : $owner->id;

        foreach (['from_address_id', 'to_address_id'] as $clave) {

            $address_id = $request->input($clave);

            if (!SucursalVigenteHelper::es_vacio($address_id)
                && !SucursalVigenteHelper::existe_para_stock($address_id, $owner_id)) {

                return response()->json([
                    'message' => 'La sucursal ya no existe. Recargá la página y elegí otra.',
                ], 422);
            }
        }

        $data = [
            'model_id'              => $request->model_id,
            'amount'                => $request->amount,
            'provider_id'           => $request->provider_id,
            'from_address_id'       => $request->from_address_id,
            'to_address_id'         => $request->to_address_id,
            'article_variant_id'    => $request->article_variant_id,
            'observations'          => $request->observations,
            // Lotes elegidos en el ajuste manual (extension lotes_vencimientos); null = reparto automatico.
            'lots'                  => $request->lots,
            'concepto_stock_movement_id'            => $request->concepto_stock_movement_id,
            'concepto_stock_movement_name'          => Self::resolver_nombre_de_concepto($request),
        ];

        $this->crear($data, false);

        Log::info('Se creo stock movement para article_id: '.$request->model_id);

        return response(null, 201);

    }

    /**
     * Nombre de concepto que trae el request, aceptando tambien la clave vieja `concepto`.
     *
     * El modal de crear depositos de la SPA (`create-article-addresses`) manda
     * `concepto: 'Creacion de deposito'`, y este endpoint solo leia `concepto_stock_movement_name`:
     * el movimiento caia en el concepto por defecto ("Ingreso manual"), que ademas multiplica la
     * cantidad por `unidades_individuales` (auditoria de stock, 5/9/2026). La clave vieja se acepta
     * solo cuando su texto es un concepto real de la tabla; cualquier otro texto (los llamadores
     * viejos mandaban descripciones libres como "Pedido Proveedor N° 12") se ignora y el
     * comportamiento queda como estaba.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    static function resolver_nombre_de_concepto(Request $request) {

        if (!is_null($request->concepto_stock_movement_name) && $request->concepto_stock_movement_name !== '') {
            return $request->concepto_stock_movement_name;
        }

        if (!is_null($request->concepto) && $request->concepto !== '') {

            $existe = ConceptoStockMovement::where('name', $request->concepto)->exists();

            if ($existe) {
                return $request->concepto;
            }
        }

        return null;
    }

    function crear($data, $set_updated_at = false, $owner = null, $auth_user_id = null, $segundos_para_agregar = null) {

        if (!is_null($owner)) {
            $this->user_id = $owner->id;
        } else {
            $this->user_id = UserHelper::userId();
        }

        if (!is_null($auth_user_id)) {
            $employee_id = $auth_user_id;
        } else {
            $employee_id = UserHelper::userId(false);
        }

        $article = Article::find($data['model_id']);

        if (!$article) return;

        $concepto_id = SetConcepto::get_concepto($data);

        /*
         * 🔴 Guarda contra sucursales muertas (misión eliminar-sucursal-con-stock, 5/10/2026, D12).
         * Un id de una sucursal borrada (cookie de la SPA, empleado, venta vieja que se anula...)
         * hacía que CheckFromAddress / CheckToAddress / CheckVariants le abrieran al artículo una
         * fila de depósito para esa sucursal: invisible en pantalla, pero sumada en articles.stock.
         * Ver SucursalVigenteHelper::aplicar_guarda_del_motor(). null = no se mueve nada.
         */
        $data = SucursalVigenteHelper::aplicar_guarda_del_motor($data, $concepto_id, $this->user_id, $employee_id);

        if (is_null($data)) return null;

        /*
         * Lotes y vencimientos: un articulo con lotes nunca lleva stock global ni saldos sin deposito.
         * Si se quedo sin depositos (dato anterior o sucursal eliminada) su stock pasa a la principal
         * ANTES de la red de la principal, asi un movimiento sin deposito termina ahi. Sin lotes: 0 consultas.
         */
        if ($article->usa_lotes && empty($data['sin_materializar']) && empty($data['article_variant_id'])) {

            if (ActivarLotesHelper::pasar_stock_a_principal($article->id, $this->user_id, $employee_id)) {
                $article = Article::find($data['model_id']);
            }
        }

        /*
         * Misión sucursal-siempre (23/10/2026). Los dos pasos van DESPUÉS de la guarda de sucursales
         * muertas (trabajan sobre sucursales ya resueltas) y ANTES de crear el renglón del libro (así
         * la materialización queda primero en el libro y la foto de "antes" del movimiento ya la ve).
         *
         *  - D3, la red: sin sucursal sobre un artículo que reparte → la principal, en vez de perderse.
         *    Ver SucursalVigenteHelper::aplicar_red_de_la_principal().
         *  - D4: con sucursal sobre un artículo que todavía lleva stock global → primero el global
         *    entero a la principal ("Creacion de deposito"), después el movimiento. Ver MaterializarGlobal.
         */
        $data = SucursalVigenteHelper::aplicar_red_de_la_principal($data, $article, $concepto_id, $this->user_id);

        if (MaterializarGlobal::materializar_si_hace_falta($data, $article, $concepto_id, $this->user_id, $employee_id, $set_updated_at)) {

            // La materialización le abrió la fila: el modelo en memoria (y sus relaciones) quedó viejo.
            $article = Article::find($data['model_id']);

            if (!$article) return;
        }

        $amount = $this->check_unidades_individuales($article, (float)$data['amount'], $concepto_id, $data);

        // Log::info('observations: '.$data['observations']);
        $stock_movement = StockMovement::create([
            'article_id'                => $data['model_id'],
            'amount'                    => $amount,
            'sale_id'                   => GlobalHelper::isset_dist_0($data, 'sale_id'),
            'order_id'                  => GlobalHelper::isset_dist_0($data, 'order_id'),
            'provider_order_id'         => GlobalHelper::isset_dist_0($data, 'provider_order_id'),
            'deposit_movement_id'       => GlobalHelper::isset_dist_0($data, 'deposit_movement_id'),
            'nota_credito_id'           => GlobalHelper::isset_dist_0($data, 'nota_credito_id'),
            'provider_id'               => $this->get_provider_id($data),
            'from_address_id'           => $this->getFromAddressId($data),
            'to_address_id'             => $this->getToAddressId($data),
            'article_variant_id'        => $this->get_article_variant_id($data),
            'observations'              => GlobalHelper::isset_dist_0($data, 'observations'),
            'employee_id'               => $employee_id,
            'user_id'                   => $this->user_id,
            'created_at'                => $this->get_created_at($segundos_para_agregar),
        ]);

        Log::info('stock_movement->observations: '.$stock_movement->observations);

        $stock_movement = SetConcepto::set_concepto($stock_movement, $data);

        // Foto de los depositos ANTES de aplicar el movimiento: stock_anterior y el "anterior" de
        // cada deposito en stock_por_deposito (ver SetStockPorDeposito).
        $foto_antes = SetStockPorDeposito::foto($article->id, $stock_movement->article_variant_id);

        SetArticleStock::set_article_stock($stock_movement, $article, $set_updated_at, $this->user_id);

        /*
         * Lotes y vencimientos (mision lotes-formulas-remitos): reparte el movimiento entre los lotes
         * del articulo. Con `usa_lotes = 0` (todos los articulos que no activaron la extension) el
         * helper corta en su primera linea y no ejecuta ninguna consulta.
         */
        LoteStockHelper::aplicar($stock_movement, $article, $data);

        // Y la de DESPUES, sin releer articles.stock (lo lee SetStockResultante). Solo se asigna
        // al modelo: viaja en el save() de SetStockResultante.
        $foto_despues = SetStockPorDeposito::foto($article->id, $stock_movement->article_variant_id, false);

        SetStockPorDeposito::guardar($stock_movement, $foto_antes, $foto_despues);

        SetStockResultante::set_stock_resultante($stock_movement, $article);

        SetProvider::set_provider($stock_movement, $article, $data);

        /*
         * `sin_stock_updated_at` (misión sucursal-siempre): la materialización del global en la principal
         * y la migración a sucursal principal no cambian el stock, así que no pisan la fecha de "stock
         * actualizado" del artículo.
         */
        if (empty($data['sin_stock_updated_at'])) {
            SetStockUpdatedAt::set_stock_updated_at($stock_movement, $article);
        }

        /*
         * `sin_sincronizar` (misión sucursal-siempre): para los movimientos que NO cambian el stock
         * publicado —la materialización del global en la principal y la migración a sucursal principal
         * (`sucursales:migrar-a-principal`)—. El stock total queda igual, así que encolar a Tienda Nube
         * y Mercado Libre sería trabajo (y llamadas a la API) para nada. No se usa el `$update_tienda_nube`
         * del constructor porque la importación ya lo pasa en false y hoy sincroniza igual: cambiarle el
         * sentido le cortaría la sincronización.
         */
        if (empty($data['sin_sincronizar'])) {
            ProductService::add_article_to_sync($article);
            TiendaNubeSyncArticleService::add_article_to_sync($article);
        }

        return $stock_movement;
    }

    /**
     * En un articulo con `unidades_individuales` (se compra por bulto y se vende por unidad), los
     * ingresos se cargan en bultos y aca se pasan a unidades. Solo para los conceptos de ingreso;
     * una venta o una devolucion ya vienen en unidades.
     *
     * `sin_unidades_individuales` en `$data` lo saltea: es para el llamador que ya calculo la
     * cantidad en unidades (la actualizacion masiva del listado, que escribe el stock final).
     *
     * @param  \App\Models\Article|null  $article
     * @param  float                     $amount
     * @param  int|null                  $concepto_id
     * @param  array                     $data
     * @return float
     */
    function check_unidades_individuales($article, $amount, $concepto_id, $data = []) {

        if (isset($data['sin_unidades_individuales']) && $data['sin_unidades_individuales']) {
            return $amount;
        }

        $concepto = ConceptoStockMovement::find($concepto_id);

        if (is_null($concepto)) {
            return $amount;
        }

        if (
            $article
            && !is_null($article->unidades_individuales)
        ) {

            if (
                // Ingreso manual
                $concepto->name == 'Ingreso manual'
                // Compra a proveedor
                || $concepto->name == 'Compra a proveedor'
                // Act. Compra a proveedor
                || $concepto->name == 'Act Compra a proveedor'
                || $concepto->name == 'Eliminacion Compra a proveedor'
                // Devolución de compra (misión devoluciones-compras-y-rediseno, 1/10/2026): la nota
                // de crédito a proveedor se carga en la MISMA unidad que la compra (bultos), así
                // que sale del stock con la misma conversión con la que entró. Sin esto, devolver
                // 1 caja de 12 sacaba 1 unidad y dejaba 11 en el stock que ya no están.
                || $concepto->name == 'Nota de credito proveedor'
            ) {
                $amount *= $article->unidades_individuales;
            }
        }

        return $amount;
    }

    function get_provider_id($data) {
        if (
            $data['amount'] >= 1 
            && isset($data['provider_id']) 
            && $data['provider_id'] != 0
        ) {
            return $data['provider_id'];
        }
        return null;
    }

    function get_created_at($segundos_para_agregar) {

        if (!is_null($segundos_para_agregar)) {
            Log::info('sumando '.$segundos_para_agregar.' segundos, queda en'.Carbon::now()->addSeconds($segundos_para_agregar));
            return Carbon::now()->addSeconds($segundos_para_agregar);
        }

        return Carbon::now();
    }

    function get_article_variant_id($data) {
        if (
            isset($data['article_variant_id']) 
            && $data['article_variant_id'] != 0
        ) {

            return $data['article_variant_id'];
        }
        return null;
    }

    // function setStockResultante() {


    //     // Si el movimiento es porque se esta repartiendo el stock en depositos
    //     // Se pone de stock actual el mismo que el stock del articulo
    //     if (
    //             isset($this->request->from_create_article_addresses)
    //             || isset($this->request->is_movimiento_de_depositos)
    //             || isset($this->request->from_excel_import)
    //         ) {
            
    //         $this->stock_movement->stock_resultante = $this->article->stock;
    //         $this->stock_movement->save();

    //         Log::info('Se esta repartiendo stock, se puso stock_resultante con el stock actual de: '.$this->article->stock);

    //         $this->set_stock_actual_in_observations();
    //         return;
    //     }

    //     if (!is_null($this->article)) {

    //         $stock_movement_anterior = StockMovement::where('article_id', $this->article->id)
    //                                                 ->orderBy('id', 'DESC')
    //                                                 ->where('id', '<', $this->stock_movement->id)
    //                                                 ->first();

    //         if (!is_null($stock_movement_anterior)) {

    //             $stock_resultante = (float)$stock_movement_anterior->stock_resultante + (float)$this->stock_movement->amount;

    //             $this->stock_movement->stock_resultante = $stock_resultante;

    //         } else {
    //             $this->stock_movement->stock_resultante = $this->stock_movement->amount;
    //         }

    //         $this->stock_movement->save();
    //     } else {
    //         $this->stock_movement->stock_resultante = $this->stock_movement->amount;
    //         $this->stock_movement->save();
    //     }

    //     $this->set_stock_actual_in_observations();

    // }

    // function set_stock_resultante_por_creacion_de_depositos() {

    //     $last_stock_movement = StockMovement::where('article_id', $this->article_id)
    //                                         ->where('concepto', '!=', 'Creacion de deposito')
    //                                         ->orderBy('created_at', 'DESC')
    //                                         ->first();

    //     if (!is_null($last_stock_movement)) {

    //         $this->stock_movement->stock_resultante = $last_stock_movement->stock_resultante;
    //         $this->stock_movement->save();

    //     }

    // }

    // function set_stock_actual_in_observations() {

    //     if (!is_null($this->article)) {
    //         if (!is_null($this->stock_movement->observations)) {
    //             $this->stock_movement->observations .= ' - '.$this->article->stock;
    //         } else {
    //             $this->stock_movement->observations = $this->article->stock;
    //         }
    //         $this->stock_movement->save();
    //     }

    // }

    function getFromAddressId($data) {
        // Log::info('getFromAddressId: '.$data['from_address_id']);
        // Log::info(gettype($data['from_address_id']));
        if (
            isset($data['from_address_id'])
            && !is_null($data['from_address_id'])
            && $data['from_address_id'] != 0
        ) {

             return $data['from_address_id'];
        }
        return null;
    }

    function getToAddressId($data) {
        if (
            isset($data['to_address_id'])
            && !is_null($data['to_address_id'])
            && $data['to_address_id'] != 0
        ) {

             return $data['to_address_id'];
        }
        return null;
    }

    // function getFromAddressId() {
    //     if (isset($this->request->from_address_id) 
    //         && $this->request->from_address_id != 0 
    //         && (
    //                 $this->articleHasAddresses()
    //                 || $this->request->article_variant_id 
    //             )) 
    //     {
    //         return $this->request->from_address_id;
    //     }
    //     return null;
    // }

    // function getToAddressId() {
    //     if (isset($this->request->to_address_id) 
    //             && $this->request->to_address_id != 0 
    //             && (
    //                     $this->articleHasAddresses()
    //                     || $this->request->article_variant_id 
    //                     || (
    //                         is_null($this->article->stock)
    //                         || $this->article->stock == 0
    //                     )
    //                 )
    //         ) {
    //         return $this->request->to_address_id;
    //     }
    //     return null;
    // }

    function articleHasAddresses() {
        if (is_null($this->article) || count($this->article->addresses) >= 1 || isset($this->request->from_create_article_addresses)) {
            // Log::info('Tiene articleHasAddresses');
            return true;
        }
        // Log::info('isset '.isset($this->request->from_create_article_addresses));
        return false;
    }

    function sendUpdateNotification() {
        if (!is_null($this->article) && !is_null(Auth()->user()) && (!isset($this->request->from_excel_import))) {
            $this->sendAddModelNotification('Article', $this->article->id, false, null, true);
        }
    }

    // function setConcepto() {
    //     if (is_null($this->stock_movement->concepto)) {
    //         if (isset($this->request->from_excel_import)) {
    //             $this->stock_movement->concepto = 'Importacion Excel';
    //         } else if (!is_null($this->stock_movement->provider_id)) {
    //             $this->stock_movement->concepto = 'Compra a proveedor';
    //         } else if (!is_null($this->stock_movement->sale_id)) {
    //             if (!is_null($this->stock_movement->to_address_id)) {
    //                 $this->stock_movement->concepto = 'Eliminacion de Venta N° '.$this->stock_movement->sale->num;
    //             } else {
    //                 $this->stock_movement->concepto = 'Venta N° '.$this->stock_movement->sale->num;
    //             }
    //         } else if (!is_null($this->stock_movement->from_address_id)) {
    //             $this->stock_movement->concepto = 'Movimiento de depositos';
    //         } else if (!is_null($this->stock_movement->amount) && $this->stock_movement->amount < 0) {
    //             $this->stock_movement->concepto = 'Resta de Stock';
    //         }
    //         $this->stock_movement->save();
    //     }
    // }

    function setArticleStock() {
        if (!is_null($this->article)) {
            // Stock previo al movimiento (normalizado a float), necesario para que checkAdvises
            // pueda detectar la transición sin-stock -> con-stock y no dispare el mail en
            // cualquier actualización de stock (ej: una venta).
            $stock_anterior = is_null($this->article->stock) ? 0 : (float) $this->article->stock;

            $this->checkFromAddress();

            $this->checkToAddress();

            $this->checkArticleVariant();

            $this->checkGlobalStock();

            // checkGlobalStock() solo actualiza $article->stock para artículos sin depósitos y
            // sin variantes. Para los que sí usan depósitos/variantes, el stock real recién queda
            // calculado después de setArticleStockFromAddresses(). Por eso checkAdvises debe ir
            // DESPUÉS de esa llamada (antes corría antes y el mail nunca se mandaba para esos
            // artículos, porque leía el stock viejo).
            ArticleHelper::setArticleStockFromAddresses($this->article, false);

            ArticleHelper::checkAdvises($this->article, $stock_anterior);

            if ($this->stock_movement->concepto != 'Movimiento de depositos'
                && !isset($this->request->from_excel_import) 
                && (
                    is_null($this->stock_movement->observations)
                    || substr($this->stock_movement->observations, 0, 1) != '.'
                )
                ) {
                CartArticleAmountInsificienteHelper::checkCartsAmounts($this->article);
            }
        } 
    }

    function setArticleProvider() {
        if (!is_null($this->article) && !is_null($this->stock_movement->provider)
            && !isset($this->request->not_save_provider)) {
            $this->article->provider_id = $this->stock_movement->provider_id;
            $this->article->save();
        }
    }

    function checkGlobalStock() {

        if (is_null($this->article->stock)) {
            $this->article->stock = 0;
            $this->article->save();
        }

        if (!is_null($this->article->stock) 
            && !count($this->article->addresses) >= 1
            && !count($this->article->article_variants) >= 1) {

            /*
                Se aumenta el stock del articulo con la amount del stock_movement
                Ya que, si es una venta, amount va a ser negativo
            */
                
            $this->article->stock += (float)$this->stock_movement->amount;

            if (!$this->set_updated_at) {
                $this->article->timestamps = false;
            }
            
            $this->article->save();

            if (!isset($this->request->from_excel_import) || !$this->request->from_excel_import) {
                $ct = new InventoryLinkageHelper(null, $this->user_id);
                $ct->check_is_agotado($this->article);
            }

        }
    }


    function checkArticleVariant() {

        if (!is_null($this->stock_movement->article_variant_id)) {

            Log::info('entro en checkArticleVariant para '.$this->stock_movement->article->name);

            
            $article_variant = ArticleVariant::find($this->stock_movement->article_variant_id);
            
            // Log::info('addresses de variant'. $article_variant->variant_description .': ');
            // Log::info($article_variant->addresses);

            if (!is_null($this->stock_movement->from_address_id)
                && count($article_variant->addresses) >= 1) {

                Log::info('Va con from_address_id: '.$this->stock_movement->from_address_id);
                
                $article_variant_address = null;

                foreach ($article_variant->addresses as $address) {

                    if ($address->id == $this->stock_movement->from_address_id) {
                        $article_variant_address = $address;
                    }
                }
                
                $amount = $this->get_amount_for_from_address();
                
                if (is_null($article_variant_address)) {


                    Log::info('No tenia nada en la direccion, se le va a agregar con la cantidad de '.$amount);

                    /*
                        Si la direccion destino es null  
                        se le attach esa direccion y se le pone como cantidad inicial la cantidad del movimineto 
                        de deposito
                        Ya que siempre va a ser positiva
                    */
                    $article_variant->addresses()->attach($this->stock_movement->from_address_id, [
                        'amount'    => $amount,
                    ]);

                } else {

                    $new_amount = $article_variant_address->pivot->amount + $amount;

                    $article_variant->addresses()->updateExistingPivot($this->stock_movement->from_address_id, [
                        'amount'    => $new_amount,
                    ]);
                    Log::info('Ya tenia en la direccion, se va a actualizar la cantidad con '.$new_amount);
                }
            } 

            if (!is_null($this->stock_movement->to_address_id)) {

                Log::info('Va con to_address_id: '.$this->stock_movement->to_address_id);
                
                $article_variant_address = null;

                foreach ($article_variant->addresses as $address) {

                    if ($address->id == $this->stock_movement->to_address_id) {
                        $article_variant_address = $address;
                    }
                }
                
                if (is_null($article_variant_address)) {

                    Log::info('No tenia nada en la direccion, se le va a agregar con la cantidad de '.$this->stock_movement->amount);

                    /*
                        Si la direccion destino es null  
                        se le attach esa direccion y se le pone como cantidad inicial la cantidad del movimineto 
                        de deposito
                        Ya que siempre va a ser positiva
                    */
                    $article_variant->addresses()->attach($this->stock_movement->to_address_id, [
                        'amount'    => $this->stock_movement->amount,
                    ]);

                } else {

                    $new_amount = $article_variant_address->pivot->amount + $this->stock_movement->amount;

                    $article_variant->addresses()->updateExistingPivot($this->stock_movement->to_address_id, [
                        'amount'    => $new_amount,
                    ]);
                    Log::info('Ya tenia en la direccion, se va a actualizar la cantidad con '.$new_amount);
                }
            } 

            if (
                (
                    is_null($this->stock_movement->from_address_id)
                    && is_null($this->stock_movement->to_address_id)
                )
                || !count($article_variant->addresses) >= 1
            ) {

                Log::info('No entro en address: ');

                $article_variant->stock += $this->stock_movement->amount;
                $article_variant->save();
            }

        }
    }



    /*
        *   Aca se aumenta el stock del deposito destino
            En caso de que sea:

            * Modificacion de stock (desde el modal de article)
            * Un pedido de proveedor
            * Movimiento de depositos
            * Importacion de excel
    */
    function checkToAddress() {

        Log::info('checkToAddress para '.$this->article->name);
        Log::info('stock actual: '.$this->article->stock);
        Log::info('tiene 0: '.$this->article->stock == 0);

        if (
                !is_null($this->stock_movement->to_address_id)
                && is_null($this->stock_movement->article_variant_id)
                && (
                    $this->articleHasAddresses()
                    || (
                        is_null($this->article->stock)
                        || $this->article->stock == 0
                    )
                )
            ) {

            Log::info('entro en las direcciones');
            
            $this->article->load('addresses');
            
            $to_address = null;
            foreach ($this->article->addresses as $address) {
                if ($address->id == $this->stock_movement->to_address_id) {
                    $to_address = $address;
                }
            }
            
            if (is_null($to_address)) {

                /*
                    Si la direccion destino es null  
                    se le attach esa direccion y se le pone como cantidad inicial la cantidad del movimineto 
                    de deposito
                    Ya que siempre va a ser positiva
                */
                $this->article->addresses()->attach($this->stock_movement->to_address_id, [
                    'amount'    => $this->stock_movement->amount,
                ]);

            } else {

                $new_amount = $to_address->pivot->amount + $this->stock_movement->amount;
                Log::info('se puso new_amount de '.$new_amount);
                $this->article->addresses()->updateExistingPivot($this->stock_movement->to_address_id, [
                    'amount'    => $new_amount,
                ]);
            }
        }
    }


    /*
        *   Aca se descuenta el stock del deposito de origen
            En caso de que sea:

            * Una venta
            * Un movimiento de deposito
            * Movimiento de produccion
    */
    function checkFromAddress() {
        if (!is_null($this->stock_movement->from_address_id) && count($this->article->addresses) >= 1) {
            
            $this->article->load('addresses');

            Log::info('checkFromAddress addresses: ');
            
            $from_address = null;

            foreach ($this->article->addresses as $address) {

                if ($address->id == $this->stock_movement->from_address_id) {
                    $from_address = $address;
                }
            }

            if (!is_null($from_address)) {

                /* 
                    Ahora se va a sumar la cantidad
                    Porque si es una venta, va a ser un valor negativo
                */
                $new_amount = (float)$from_address->pivot->amount + $this->get_amount_for_from_address();

                Log::info('from_address: '.$from_address->pivot->amount);
                Log::info('+ : '.$this->stock_movement->amount);

                $this->article->addresses()->updateExistingPivot($from_address->id, [
                    'amount'    => $new_amount,
                ]);

            } else {

                $this->article->addresses()->attach($this->stock_movement->from_address_id, [
                    'amount'    => $this->get_amount_for_from_address(),
                ]);
            }
        }
    }

    function get_amount_for_from_address() {

        if (isset($this->request->is_movimiento_de_depositos)) {
            return (float)-$this->stock_movement->amount;
        }

        return $this->stock_movement->amount;
    }
}
