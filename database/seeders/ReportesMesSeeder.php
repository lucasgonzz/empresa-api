<?php

namespace Database\Seeders;

use App\Http\Controllers\CurrentAcountController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\CurrentAcountPagoHelper;
use App\Http\Controllers\Helpers\DeleteModelsHelper;
use App\Http\Controllers\Helpers\Seeders\SaleSeederHelper;
use App\Http\Controllers\SaleController;
use App\Models\Address;
use App\Models\AfipTicket;
use App\Models\CompanyPerformance;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Expense;
use App\Models\ProviderOrder;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Seeder que puebla datos de varios meses para testear el módulo de reportes con rangos de fechas.
 * Genera ventas mostrador, ventas a cuenta corriente, pagos de clientes,
 * compras a proveedores, pagos a proveedores y gastos por cada mes configurado.
 *
 * ⚠️ DESENGANCHADO de `DatabaseSeeder` desde el grupo 321 (prompt 05, 3/8/2026). Lo reemplaza
 * `php artisan semilla:datos`, que corrige tres límites de este archivo: (a) fechaba los
 * movimientos de caja en el día de la corrida, no en la fecha de cada operación, porque no
 * movía `Carbon::setTestNow()` antes de llamar a los helpers de caja; (b) todo el dinero
 * entraba por un solo método de pago (efectivo, id 3) en vez de repartirse entre los seis; (c)
 * usaba siempre el cliente 1 y el proveedor 1, así que nunca ejercitaba el resto del catálogo
 * ni los filtros por cliente/proveedor de los reportes. Sigue existiendo (no se borra: en
 * `develop` sigue viva y borrarla acá generaría un conflicto modify/delete en el próximo sync
 * `develop` → `refractor`), y `distribuir()` pasó a `public static` porque `semilla:datos` la
 * reusa (mismo criterio de reparto, no reescrito).
 */
class ReportesMesSeeder extends Seeder
{
    /**
     * Ejecuta el seeder de datos históricos por mes.
     * Itera sobre la configuración de $meses y crea 4 registros distribuidos
     * en días distintos del mes para cada categoría.
     *
     * @return void
     */
    public function run()
    {
        /*
            GUARDA DE ENTORNO — no sacar.

            El primer paso de este seeder es truncate_data(), que borra TODAS las ventas, pedidos a
            proveedor, gastos y movimientos de cuenta corriente del user_id configurado. Eso esta
            bien para regenerar datos de prueba y es fatal contra la base de un cliente.

            Hasta el 3/8/2026 la unica proteccion era que DatabaseSeeder lo llamara desde el lugar
            correcto, y de hecho lo llamaba desde el bloque general, sin ningun if de entorno.
            La guarda vive aca adentro porque es el unico lugar que no depende de que el proximo
            que mueva el call se acuerde de esto.
        */
        if (config('app.env') !== 'local' && config('app.FOR_USER') !== 'demo') {

            Log::warning('ReportesMesSeeder omitido: solo corre en local o en la instancia demo. Entorno actual: '.config('app.env'));

            return;
        }

        $this->truncate_data();

        // Id del usuario demo/owner desde .env; los helpers (ArticleHelper, UserHelper) lo requieren en CLI
        $user_id = config('app.USER_ID');

        // Sin sesión ni Auth, ProviderOrderHelper::updateArticleStock() falla al recalcular precios del artículo
        DeleteModelsHelper::setup_auth_context($user_id);

        // Configuración de cada mes a poblar:
        // meses_atras = cuántos meses hacia atrás respecto al actual (0 = mes actual)
        // los demás campos son los totales deseados para ese mes
        $meses = [
            [
                'meses_atras'           => 5,
                'ventas_mostrador'      => 80000,
                'ventas_cc'             => 120000,
                'pagos_clientes'        => 90000,
                'compras_proveedores'   => 60000,
                'pagos_proveedores'     => 40000,
                'gastos'                => 15000,
            ],
            [
                'meses_atras'           => 4,
                'ventas_mostrador'      => 95000,
                'ventas_cc'             => 140000,
                'pagos_clientes'        => 110000,
                'compras_proveedores'   => 70000,
                'pagos_proveedores'     => 55000,
                'gastos'                => 18000,
            ],
            [
                'meses_atras'           => 3,
                'ventas_mostrador'      => 110000,
                'ventas_cc'             => 160000,
                'pagos_clientes'        => 130000,
                'compras_proveedores'   => 80000,
                'pagos_proveedores'     => 65000,
                'gastos'                => 20000,
            ],
            [
                'meses_atras'           => 2,
                'ventas_mostrador'      => 130000,
                'ventas_cc'             => 180000,
                'pagos_clientes'        => 150000,
                'compras_proveedores'   => 90000,
                'pagos_proveedores'     => 75000,
                'gastos'                => 22000,
            ],
            [
                'meses_atras'           => 1,
                'ventas_mostrador'      => 150000,
                'ventas_cc'             => 200000,
                'pagos_clientes'        => 170000,
                'compras_proveedores'   => 100000,
                'pagos_proveedores'     => 85000,
                'gastos'                => 25000,
            ],
        ];

        // Contador de num para ventas; arranca en 5000 para no colisionar con datos del demo
        $num = 5000;

        // Contador de num para pagos y pedidos a proveedor; arranca en 5000 por la misma razón
        $num_pago = 5000;

        // Cantidad fija de registros por categoría para distribuir los totales del mes
        $cant_registros = 4;

        // Cuenta corriente del cliente 1 en pesos, usada para pagos recibidos y ventas CC
        $credit_account_cliente = CreditAccount::where('model_name', 'client')
                                               ->where('model_id', 1)
                                               ->where('moneda_id', 1)
                                               ->first();

        // Cuenta corriente del proveedor 1 en pesos, usada para pagos a proveedor
        $credit_account_proveedor = CreditAccount::where('model_name', 'provider')
                                                  ->where('model_id', 1)
                                                  ->where('moneda_id', 1)
                                                  ->first();

        $addresses = Address::all();

        foreach ($meses as $mes) {

            // Offsets de días para distribuir los registros a lo largo del mes;
            // se incrementan de a 4-6 días por registro para evitar fechas repetidas
            $dia_mostrador  = 0;
            $dia_cc         = 0;
            $dia_pagos_cl   = 0;
            $dia_compras    = 0;
            $dia_pagos_prov = 0;
            $dia_gastos     = 0;

            // ---------------------------------------------------------------
            // Ventas en mostrador (sin cuenta corriente, client_id = null)
            // ---------------------------------------------------------------
            $montos_mostrador = $this->distribuir($mes['ventas_mostrador'], $cant_registros);

            // Acumulamos las ventas en un array para pasarlas al helper en bloque
            $ventas_mostrador = [];

            // IDs de sucursales para repartir ventas mostrador de forma rotativa (1 por sucursal, ciclando si hay más de 4)
            $sucursal_ids = [1, 2, 3, 4];

            foreach ($montos_mostrador as $indice_mostrador => $monto) {
                // Avanzar entre 4 y 6 días para distribuir las ventas en el mes
                $dia_mostrador += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_mostrador);

                // address_id rota entre las 4 sucursales: registro 0 → 1, 1 → 2, …, 4 → 1, etc.
                $address_id = $sucursal_ids[$indice_mostrador % count($sucursal_ids)];

                $ventas_mostrador[] = [
                    'num'             => $num,
                    'total'           => $monto,
                    'employee_id'     => config('app.USER_ID'),
                    'address_id'      => $address_id,
                    'client_id'       => null,
                    'moneda_id'       => 1,
                    'articles'        => [
                        [
                            'id'           => 1,
                            // Precio igual al monto total ya que es 1 unidad
                            'price_vender' => $monto,
                            // Costo = mitad del precio de venta
                            'cost'         => $monto / 2,
                            'amount'       => 1,
                        ],
                    ],
                    // Pago en efectivo (current_acount_payment_method_id = 3) por el total completo.
                    // La clave tiene que ser 'current_acount_payment_method_id': con 'id' a secas,
                    // PaymentMethodHelper::attach_payment_methods() saltea el elemento entero (ver
                    // grupo 321, prompt 03) y la venta queda cobrada pero sin movimiento de caja.
                    'payment_methods' => [
                        [
                            'current_acount_payment_method_id' => 3,
                            'amount'                            => $monto,
                        ],
                    ],
                    'created_at' => $fecha,
                ];

                $num++;
            }

            SaleSeederHelper::create_sales($ventas_mostrador);

            // ---------------------------------------------------------------
            // Ventas a cuenta corriente (client_id = 1, sin payment_methods)
            // ---------------------------------------------------------------
            $montos_cc = $this->distribuir($mes['ventas_cc'], $cant_registros);

            // Acumulamos las ventas CC para pasarlas al helper en bloque
            $ventas_cc = [];

            foreach ($montos_cc as $monto) {
                $dia_cc += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_cc);

                $ventas_cc[] = [
                    'num'             => $num,
                    'total'           => $monto,
                    'employee_id'     => config('app.USER_ID'),
                    'address_id'      => count($addresses) >= 1 ? rand(1, count($addresses)) : null,
                    'client_id'       => 1,
                    'moneda_id'       => 1,
                    'articles'        => [
                        [
                            'id'           => 1,
                            'price_vender' => $monto,
                            'cost'         => $monto / 2,
                            'amount'       => 1,
                        ],
                    ],
                    // Sin métodos de pago: queda registrado como deuda en cuenta corriente
                    'payment_methods' => [],
                    'created_at'      => $fecha,
                ];

                $num++;
            }

            SaleSeederHelper::create_sales($ventas_cc);

            // ---------------------------------------------------------------
            // Pagos recibidos de clientes (abonos a la cuenta corriente del cliente 1)
            // ---------------------------------------------------------------
            $montos_pagos_cl = $this->distribuir($mes['pagos_clientes'], $cant_registros);

            foreach ($montos_pagos_cl as $monto) {
                $dia_pagos_cl += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_pagos_cl);

                // Crear el movimiento de cuenta corriente como pago recibido del cliente
                $pago_cliente = CurrentAcount::create([
                    'haber'             => $monto,
                    'detalle'           => 'Pago N°' . $num_pago,
                    'description'       => null,
                    'status'            => 'pago_from_client',
                    'user_id'           => config('app.USER_ID'),
                    'num_receipt'       => $num_pago,
                    'client_id'         => 1,
                    'created_at'        => $fecha,
                    'employee_id'       => config('app.USER_ID'),
                    'credit_account_id' => $credit_account_cliente->id,
                ]);

                $num_pago++;

                // Asociar el método de pago: efectivo (id = 3) por el total completo
                CurrentAcountPagoHelper::attachPaymentMethods($pago_cliente, [
                    [
                        'amount'                           => $monto,
                        'current_acount_payment_method_id' => 3,
                        'bank'                             => null,
                        'fecha_emision'                    => null,
                        'fecha_pago'                       => null,
                        'cobrado_at'                       => null,
                        'num'                              => null,
                        'credit_card_id'                   => null,
                        'credit_card_payment_plan_id'      => null,
                    ],
                ]);

                // Calcular y guardar el saldo resultante después del pago
                $pago_cliente->saldo = CurrentAcountHelper::getSaldo($credit_account_cliente->id, $pago_cliente) - $pago_cliente->haber;
                $pago_cliente->save();

                // Ejecutar el helper de pago para procesar imputaciones en la cuenta corriente
                $pago_helper = new CurrentAcountPagoHelper($credit_account_cliente->id, 'client', 1, $pago_cliente);
                $pago_helper->init();
            }

            // ---------------------------------------------------------------
            // Compras a proveedores (pedidos al proveedor 1)
            // ---------------------------------------------------------------
            $montos_compras = $this->distribuir($mes['compras_proveedores'], $cant_registros);

            foreach ($montos_compras as $monto) {
                $dia_compras += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_compras);

                // Crear el pedido al proveedor con estado inicial (id = 1)
                $order = ProviderOrder::create([
                    'num'                                    => $num_pago,
                    'total_with_iva'                         => 0,
                    'total_from_provider_order_afip_tickets' => 0,
                    'provider_id'                            => 1,
                    'provider_order_status_id'               => 1,
                    'days_to_advise'                         => 2,
                    'created_at'                             => $fecha,
                    'user_id'                                => config('app.USER_ID'),
                ]);

                $num_pago++;

                // Adjuntar artículo y débito en CC sin ProviderOrderHelper (usa getSaldo con firma vieja)
                $this->crear_compra_proveedor($order, $monto, $fecha, $credit_account_proveedor);
            }

            // ---------------------------------------------------------------
            // Pagos realizados a proveedores (egresos de la cuenta corriente del proveedor 1)
            // ---------------------------------------------------------------
            $montos_pagos_prov = $this->distribuir($mes['pagos_proveedores'], $cant_registros);

            foreach ($montos_pagos_prov as $monto) {
                $dia_pagos_prov += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_pagos_prov);

                // Crear el movimiento de cuenta corriente como pago al proveedor
                $pago_proveedor = CurrentAcount::create([
                    'haber'             => $monto,
                    'detalle'           => 'Pago N°' . $num_pago,
                    'description'       => null,
                    'status'            => 'pago_from_client',
                    'user_id'           => config('app.USER_ID'),
                    'num_receipt'       => $num_pago,
                    'provider_id'       => 1,
                    'created_at'        => $fecha,
                    'employee_id'       => config('app.USER_ID'),
                    'credit_account_id' => $credit_account_proveedor->id,
                ]);

                $num_pago++;

                // Asociar el método de pago: efectivo (id = 3) por el total completo
                CurrentAcountPagoHelper::attachPaymentMethods($pago_proveedor, [
                    [
                        'amount'                           => $monto,
                        'current_acount_payment_method_id' => 3,
                        'bank'                             => null,
                        'fecha_emision'                    => null,
                        'fecha_pago'                       => null,
                        'cobrado_at'                       => null,
                        'num'                              => null,
                        'credit_card_id'                   => null,
                        'credit_card_payment_plan_id'      => null,
                    ],
                ]);

                // Calcular y guardar el saldo resultante después del pago
                $pago_proveedor->saldo = CurrentAcountHelper::getSaldo($credit_account_proveedor->id, $pago_proveedor) - $pago_proveedor->haber;
                $pago_proveedor->save();

                // Ejecutar el helper de pago para procesar imputaciones en la cuenta corriente del proveedor
                $pago_helper = new CurrentAcountPagoHelper($credit_account_proveedor->id, 'provider', 1, $pago_proveedor);
                $pago_helper->init();
            }

            // ---------------------------------------------------------------
            // Gastos del mes
            // ---------------------------------------------------------------
            $montos_gastos = $this->distribuir($mes['gastos'], $cant_registros);

            foreach ($montos_gastos as $monto) {
                $dia_gastos += rand(4, 6);
                $fecha = Carbon::now()->startOfMonth()->subMonths($mes['meses_atras'])->addDays($dia_gastos);

                Expense::create([
                    'expense_concept_id'               => 1,
                    'amount'                           => $monto,
                    'current_acount_payment_method_id' => 3,
                    'user_id'                          => config('app.USER_ID'),
                    'created_at'                       => $fecha,
                ]);
            }
        }
    }

    /**
     * Elimina datos previos del usuario actual para poder re-ejecutar el seeder sin duplicar registros.
     * Respeta el orden de borrado para no dejar relaciones huérfanas ni inconsistencias en cuenta corriente.
     *
     * @return void
     */
    private function truncate_data()
    {
        // Id del owner cuyos datos de reportes se van a regenerar
        $user_id = config('app.USER_ID');

        // Auth y sesión requeridos por SaleController::destroy y CurrentAcountController::delete
        DeleteModelsHelper::setup_auth_context($user_id);

        // Request vacío: mismo criterio que DeleteModelsHelper en eliminaciones sin compensar caja
        // Sin compensar caja a propósito: el reset borra después los movimientos de caja (y destroy() compensa por defecto).
        $request = Request::create('/', 'GET', ['compensar_caja' => 0]);

        // Evitar notificaciones broadcast al borrar en bloque (mismo flag que DeleteModelsHelper::process_delete)
        config(['app.suppress_delete_notifications' => true]);

        try {
            /*
                0) Los comprobantes de las ventas, ANTES que las ventas (misión
                venta-facturada-no-se-borra, 5/10/2026): SaleController::destroy rechaza con 422 la
                venta con un AfipTicket vivo (factura o nota de crédito), y el lazo de abajo tira la
                respuesta. Sin esto las ventas facturadas sobrevivían al truncado.
            */
            AfipTicket::where(function ($q) use ($user_id) {
                $q->whereHas('sale', function ($q) use ($user_id) {
                    $q->where('user_id', $user_id);
                })->orWhereHas('sale_nota_credito', function ($q) use ($user_id) {
                    $q->where('user_id', $user_id);
                });
            })->delete();

            // 1) Ventas del usuario con el flujo completo de SaleController::destroy (relaciones, CC, stock)
            $sale_controller = new SaleController();
            $sale_ids = Sale::where('user_id', $user_id)->pluck('id')->toArray();

            foreach ($sale_ids as $sale_id) {
                $sale_controller->destroy($request, $sale_id);
            }

            // 2) Pedidos a proveedor vía DeleteModelsHelper (ProviderOrderController::destroy)
            $provider_order_ids = ProviderOrder::where('user_id', $user_id)->pluck('id')->toArray();

            if (count($provider_order_ids)) {
                DeleteModelsHelper::process_delete('provider_order', $provider_order_ids, true);
            }

            // 3) Gastos del usuario con ExpenseController::destroy
            $expense_controller = new ExpenseController();
            $expense_ids = Expense::where('user_id', $user_id)->pluck('id')->toArray();

            foreach ($expense_ids as $expense_id) {
                $expense_controller->destroy($request, $expense_id);
            }

            // 4) Movimientos de cuenta corriente restantes (pagos, débitos de pedidos, etc.)
            $current_acount_controller = new CurrentAcountController();
            $current_acounts = CurrentAcount::where('user_id', $user_id)
                                             ->orderBy('created_at', 'DESC')
                                             ->get();

            foreach ($current_acounts as $current_acount) {
                // Tipo de entidad para recalcular saldos tras el delete (cliente o proveedor)
                $model_name = !is_null($current_acount->client_id) ? 'client' : 'provider';

                $current_acount_controller->delete($request, $model_name, $current_acount->id);
            }

            // 5) Reportes de performance precalculados del usuario
            CompanyPerformance::where('user_id', $user_id)->delete();
        } finally {
            config(['app.suppress_delete_notifications' => false]);
        }
    }

    /**
     * Vincula el artículo al pedido y crea el débito en cuenta corriente del proveedor.
     * Evita ProviderOrderHelper::attachArticles() porque recalcula stock y llama getSaldo con firma obsoleta.
     *
     * @param  ProviderOrder   $order                    Pedido ya persistido
     * @param  int             $monto                    Costo total del pedido (1 unidad)
     * @param  Carbon          $fecha                    Fecha del movimiento
     * @param  CreditAccount   $credit_account_proveedor Cuenta corriente del proveedor en pesos
     * @return void
     */
    private function crear_compra_proveedor($order, $monto, $fecha, $credit_account_proveedor)
    {
        // Artículo del pedido: 1 unidad recibida al costo indicado
        $order->articles()->attach(1, [
            'amount'          => 1,
            'notes'           => null,
            'received'        => 1,
            'cost'            => $monto,
            'price'           => null,
            'received_cost'   => null,
            'update_cost'     => null,
            'update_provider' => null,
            'cost_in_dollars' => null,
            'add_to_articles' => null,
            'address_id'      => null,
            'iva_id'          => null,
        ]);

        // Débito en cuenta corriente del proveedor (mismo criterio que createCurrentAcount, con getSaldo actual)
        $current_acount = CurrentAcount::create([
            'detalle'             => $order->detalle_current_acount(),
            'debe'                => $monto,
            'status'              => 'sin_pagar',
            'user_id'             => config('app.USER_ID'),
            'provider_id'         => 1,
            'provider_order_id'   => $order->id,
            'credit_account_id'   => $credit_account_proveedor->id,
            'created_at'          => $fecha,
        ]);

        $current_acount->saldo = CurrentAcountHelper::getSaldo($credit_account_proveedor->id, $current_acount) + $monto;
        $current_acount->save();

        CurrentAcountHelper::checkSaldos($credit_account_proveedor->id);
    }

    /**
     * Distribuye un total en $cant_registros enteros que sumen exactamente $total.
     * Aplica un factor aleatorio entre 0.6 y 1.4 para dar variación realista entre partes.
     * El último elemento se ajusta para cerrar la suma exacta independientemente del redondeo.
     *
     * @param  int  $total           Total entero a distribuir
     * @param  int  $cant_registros  Cantidad de partes a generar
     * @return array<int>            Array de $cant_registros enteros que suman $total
     */
    // public static (grupo 321, prompt 05): SembrarDatosDePrueba reusa este criterio de reparto
    // en vez de reescribirlo. La visibilidad es el único cambio; el cuerpo queda intacto.
    public static function distribuir(int $total, int $cant_registros): array
    {
        // Array resultante con los montos de cada parte
        $partes = [];

        // Acumulador parcial para calcular el residuo del último elemento
        $suma = 0;

        for ($i = 0; $i < $cant_registros - 1; $i++) {
            // Factor aleatorio entre 0.6 y 1.4 para evitar que todas las partes sean iguales
            $factor = mt_rand(60, 140) / 100;
            $parte = (int) round(($total / $cant_registros) * $factor);

            $partes[] = $parte;
            $suma += $parte;
        }

        // El último elemento absorbe la diferencia para que la suma cierre exacto
        $partes[] = $total - $suma;

        return $partes;
    }
}
