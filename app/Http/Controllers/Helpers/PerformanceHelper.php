<?php

namespace App\Http\Controllers\Helpers;

use App\Exports\ArticleSalesExport;
use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Http\Controllers\Helpers\contabilidad\EstadoResultadosHelper;
use App\Http\Controllers\Helpers\ProviderOrderHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Pdf\Reportes\ClientesPdf;
use App\Http\Controllers\Pdf\Reportes\InventarioPdf;
use App\Models\Address;
use App\Models\AfipInformation;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\ArticlePerformance;
use App\Models\Client;
use App\Models\CompanyPerformance;
use App\Models\CompanyPerformanceInfoFacturacion;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseConcept;
use App\Models\PriceType;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderAfipTicket;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class PerformanceHelper
{

    public $sales;
    public $articulos_vendidos;
    public $total_vendido;

    /**
     * @param int|null    $month              Mes (1-12) o null para reporte del día actual
     * @param int|null    $year               Año del reporte
     * @param int         $user_id            Usuario dueño del reporte
     * @param string|null $from_day           Inicio del período en Y-m-d (fecha específica o inicio de rango)
     * @param bool        $from_current_month Si es el mes corriente (evita crear article_performances)
     * @param string|null $until_day          Fin del período en Y-m-d; null = mismo día que from_day
     */
    function __construct($month, $year, $user_id, $from_day = null, $from_current_month = false, $until_day = null) {

        $this->user_id = $user_id;
        
        $this->month = $month;
        $this->year = $year;
        $this->from_day = $from_day;
        $this->until_day = $until_day;
        $this->from_current_month = $from_current_month;


        if (!is_null($month) && !is_null($year)) {

            $this->mes_inicio = Carbon::createFromFormat('Y-m', "$year-$month")->startOfMonth();
            $this->from_today = 0;
        } else {

            $this->mes_inicio = Carbon::now()->startOfDay();
            $this->from_today = 1;
        }

        if (!is_null($from_day)) {

            $this->mes_inicio = Carbon::parse($from_day)->startOfDay();

            /* Cuando hay until_day se usa como fin del rango; si no, es solo el día from_day */
            if (!is_null($until_day)) {
                $this->mes_fin = Carbon::parse($until_day)->endOfDay();
            } else {
                $this->mes_fin = Carbon::parse($from_day)->endOfDay();
            }

        } else if ($this->from_today) {

            $this->mes_fin = Carbon::now()->endOfDay();

        } else {

            $mes_inicio = $this->mes_inicio->copy();
            $this->mes_fin = $mes_inicio->endOfMonth();
        }

        Log::info('PerformanceHelper __construct');

    }

    /**
     * Persiste el día solo cuando el reporte es de una única fecha (sin until_day).
     */
    function set_day() {

        if (!is_null($this->from_day) && is_null($this->until_day)) {

            $this->company_performance->day = $this->mes_inicio->day;
            $this->company_performance->save();
        }
    }


    function create_company_performance() {


        $this->company_performance = CompanyPerformance::create([
            'month'      => $this->month,
            'year'       => $this->year,
            'from_today' => $this->from_today,
            'user_id'    => $this->user_id,
        ]);

        Log::info('mes_inicio: '.$this->mes_inicio->format('d/m/Y'));
        Log::info('mes_fin: '.$this->mes_fin->format('d/m/Y'));

        $this->set_day();

        $this->set_sales();

        $this->set_compras_a_proveedores();

        $this->set_pagos_a_proveedores();

        $this->set_pagos_a_proveedores_de_pedidos_sin_cc();

        $this->set_total_iva_comprado();

        $this->init_ingresos_brutos_price_types();
        
        if (!$this->from_current_month 
            && is_null($this->from_day)
            && !$this->from_today) {

            Log::info('Se llamo set_article_performances para el mes '.$this->mes_inicio->format('d/m/Y'));

            Log::info('from_day: ');
            Log::info($this->from_day);
            Log::info(gettype($this->from_day));
            Log::info(is_null($this->from_day));
            Log::info(!$this->from_day);

            // $this->set_article_performances();
        }


        $this->set_users_payment_methods();

        $this->set_addresses_payment_methods();



        $this->procesar_sales();

        $this->procesar_facturas();

        $this->procesar_pagos();

        $this->procesar_devoluciones();

        $this->procesar_gastos();

        $this->set_company_performance_props();

        $this->attach_ingresos_por_metodos_de_pago();
        
        if (is_null($this->from_day)) {

            $this->set_deuda_clientes();

            $this->set_deuda_proveedores();
        }



        $this->attach_users_payment_methods();

        $this->attach_users_total_vendido();

        $this->attach_addresses_payment_methods();

        $this->attach_ingresos_brutos_price_types();



        $this->attach_gastos_por_conceptos();

        $this->attach_gastos_metodos_de_pago();

        $this->attach_info_facturacion();

        return $this->company_performance;
    }

    function attach_ingresos_brutos_price_types() {
        foreach ($this->ingresos_brutos_price_types as $price_type_id => $total) {
            $this->company_performance->ingresos_brutos_price_types()->attach($price_type_id, [
                'total_vendido' => $total,
            ]);
        }
    }

    function init_ingresos_brutos_price_types() {
        
        $this->ingresos_brutos_price_types = [];

        $price_types = PriceType::where('user_id', $this->user_id)
                                ->get();

        foreach ($price_types as $price_type) {
            $this->ingresos_brutos_price_types[$price_type->id] = 0;
        }
    }

    function set_compras_a_proveedores() {

        $this->total_comprado = 0;
        $this->total_comprado_usd = 0;

        $provider_orders = ProviderOrder::where('user_id', $this->user_id)
                                    ->whereDate('created_at', '>=', $this->mes_inicio)
                                    ->whereDate('created_at', '<=', $this->mes_fin)
                                    ->get();

        // Log::info('provider_orders id:');
        // Log::info($provider_orders);

        foreach ($provider_orders as $provider_order) {
            
            if (is_object($provider_order)) {

                $total = $provider_order->total;

                if (is_null($total)) {

                    $total = ProviderOrderHelper::getTotal($provider_order->id);
                }

                if ($provider_order->moneda_id == 2) {

                    $this->total_comprado_usd += $total;
                } else {

                    $this->total_comprado += $total;
                }

            } else {

            }

        }
    }

    function set_total_iva_comprado() {

        $this->total_iva_comprado = 0;

        /*
         * `deCompraExistente()` (misión factura-compra-tres-defectos, 9/10/2026): el IVA comprado
         * del rendimiento del mes no puede sumar facturas de compras borradas ni facturas que nunca
         * llegaron a colgar de una compra. Es la misma regla que la Posición Fiscal; ver el scope.
         */
        $provider_order_afip_tickets = ProviderOrderAfipTicket::where('user_id', $this->user_id)
                                    ->deCompraExistente()
                                    ->whereDate('issued_at', '>=', $this->mes_inicio)
                                    ->whereDate('issued_at', '<=', $this->mes_fin)
                                    ->get();

        foreach ($provider_order_afip_tickets as $afip_ticket) {

            $this->total_iva_comprado += $afip_ticket->total_iva;
        }

    }

    function set_pagos_a_proveedores() {

        $pagos = CurrentAcount::where('user_id', $this->user_id)
                                ->whereNotNull('haber')
                                ->whereNotNull('provider_id')
                                ->where('status', 'pago_from_client')
                                ->whereDate('created_at', '>=', $this->mes_inicio)
                                ->whereDate('created_at', '<=', $this->mes_fin)
                                ->get();

        $this->total_pagado_a_proveedores = 0;
        $this->total_pagado_a_proveedores_usd = 0;

        $this->pagos_a_proveedores = $this->get_payment_methods();

        foreach ($pagos as $pago) {

            // Soporte t177: los pagos viejos pueden no tener cuenta corriente (credit_account_id NULL).
            // Sin cuenta se cuentan como pesos, igual que hace ContabilidadRepository
            // (aplicar_filtro_moneda_current_acount). Si se "simplifica" a ->credit_account->moneda_id,
            // buscar ese período en Reportes devuelve "Server Error".
            $cuenta_del_pago = $pago->credit_account;

            if (!is_null($cuenta_del_pago) && $cuenta_del_pago->moneda_id == 2) {

                $this->total_pagado_a_proveedores_usd += $pago->haber;
            } else {

                $this->total_pagado_a_proveedores += $pago->haber;
            }


            if (count($pago->current_acount_payment_methods) >= 1) {

                foreach ($pago->current_acount_payment_methods as $payment_method) {

                    $total = (float)$payment_method->pivot->amount;

                    if ($total == 0) {
                      
                        $total = (float)$pago->haber;
                    } 

                    // Reparto por método sin depender de que el id exista (ticket 177).
                    ReportPaymentMethodHelper::add_amount($this->pagos_a_proveedores, $payment_method->id, $total);

                } 
            } else {

                // Sin método: Efectivo si existe, si no bucket Otros (ticket 177).
                ReportPaymentMethodHelper::add_amount($this->pagos_a_proveedores, null, $pago->haber);
            }

        }

    }

    function set_pagos_a_proveedores_de_pedidos_sin_cc() {

        Log::info('set_pagos_a_proveedores_de_pedidos_sin_cc');

        $provider_orders = ProviderOrder::where('user_id', $this->user_id)
                                    ->whereDate('created_at', '>=', $this->mes_inicio)
                                    ->whereDate('created_at', '<=', $this->mes_fin)
                                    ->where('generate_current_acount', 0)
                                    ->get();

        foreach ($provider_orders as $provider_order) {
            
            if (is_object($provider_order)) {

                $total = $provider_order->total;

                if (is_null($total)) {

                    $total = ProviderOrderHelper::getTotal($provider_order);
                }

                if ($provider_order->moneda_id == 2) {

                    $this->total_pagado_a_proveedores_usd += $total;
                } else {

                    $this->total_pagado_a_proveedores += $total;
                }

            } 

        }

    }

    function set_deuda_clientes() {
        $credit_accounts_clients = CreditAccount::where('user_id', $this->user_id)
                                ->where('model_name', 'client')
                                ->get();

        $deuda_clientes = 0;
        $deuda_clientes_usd = 0;

        // Log::info('set_deuda_clientes');
        // Log::info('Deuda clientes');

        foreach ($credit_accounts_clients as $credit_account) {
            // Log::info($credit_account->saldo);

            if ($credit_account->moneda_id == 2) {

                $deuda_clientes_usd += $credit_account->saldo;    
            } else {

                $deuda_clientes += $credit_account->saldo;    
            }
        }


        // Log::info('deuda_clientes: '.$deuda_clientes);
        // Log::info('deuda_clientes_usd: '.$deuda_clientes_usd);
        
        $this->company_performance->deuda_clientes = $deuda_clientes;
        $this->company_performance->deuda_clientes_usd = $deuda_clientes_usd;
        $this->company_performance->save();
    }

    function set_deuda_proveedores() {
        $credit_accounts_providers = CreditAccount::where('user_id', $this->user_id)
                                ->where('model_name', 'provider')
                                ->get();

        $deuda_proveedores = 0;
        $deuda_proveedores_usd = 0;

        // Log::info('Deuda proveedores');
        foreach ($credit_accounts_providers as $credit_account) {

            // Log::info($credit_account->saldo);

            if ($credit_account->moneda_id == 2) {

                $deuda_proveedores_usd += $credit_account->saldo;    
            } else {

                $deuda_proveedores += $credit_account->saldo;    
            }
        }


        // Log::info('deuda_proveedores: '.$deuda_proveedores);
        // Log::info('deuda_proveedores_usd: '.$deuda_proveedores_usd);

        $this->company_performance->deuda_proveedores = $deuda_proveedores;
        $this->company_performance->deuda_proveedores_usd = $deuda_proveedores_usd;
        
        $this->company_performance->save();
    }

    function attach_ingresos_por_metodos_de_pago() {

        $this->attach_ingresos_mostrador();

        $this->attach_ingresos_cuenta_corriente();
    }

    function attach_users_payment_methods() {

        foreach ($this->users_payment_methods as $user_payment_methods) {
            
            foreach ($user_payment_methods['payment_methods'] as $payment_method) {

                // El bucket Otros no se guarda por empleado: los gráficos de empleado de la SPA indexan
                // por el catálogo de métodos y un id 0 los rompe (ticket 177).
                if (ReportPaymentMethodHelper::is_no_method($payment_method['id'])) {
                    continue;
                }
                
                $this->company_performance->users_payment_methods()->attach($payment_method['id'], [
                    'amount'     => $payment_method['total'],
                    'user_id'    => $user_payment_methods['user_id'],
                ]);
            }
        }
    }

    function attach_users_total_vendido() {

        foreach ($this->users_payment_methods as $user_payment_methods) {
                
            $this->company_performance->users_total_vendido()->attach($user_payment_methods['user_id'], [
                'total_vendido'     => $user_payment_methods['total_vendido'],
            ]);
        }
    }

    function attach_addresses_payment_methods() {

        foreach ($this->addresses_payment_methods as $address_payment_methods) {
            
            foreach ($address_payment_methods['payment_methods'] as $payment_method) {

                // Idem empleados: el gráfico por sucursal de la SPA no tolera el id 0 (ticket 177).
                if (ReportPaymentMethodHelper::is_no_method($payment_method['id'])) {
                    continue;
                }
                
                $this->company_performance->addresses_payment_methods()->attach($payment_method['id'], [
                    'amount'        => $payment_method['total'],
                    'address_id'    => $address_payment_methods['address_id'],
                ]);
            }
        }
    }

    function attach_gastos_por_conceptos() {

        foreach ($this->expense_concepts as $expense_concept) {
            $this->company_performance->expense_concepts()->attach($expense_concept['id'], [
                'amount'    => $expense_concept['total'],
            ]);
        }

        foreach ($this->expense_concepts_usd as $expense_concept) {
            $this->company_performance->expense_concepts_usd()->attach($expense_concept['id'], [
                'amount'    => $expense_concept['total'],
            ]);
        }
    }

    function attach_gastos_metodos_de_pago() {

        foreach ($this->payment_methods_gastos as $payment_method) {
            $this->company_performance->gastos()->attach($payment_method['id'], [
                'amount'    => $payment_method['total'],
            ]);
        }

        // foreach ($this->payment_methods_gastos as $payment_method) {
        //     $this->company_performance->gastos()->attach($payment_method['id'], [
        //         'amount'    => $payment_method['total'],
        //     ]);
        // }
    }

    function attach_info_facturacion() {
        foreach ($this->afip_informations as $afip_information_id => $tipo_comprobantes) {

            foreach ($tipo_comprobantes as $tipo_comprobantes_id => $info) {

                if ($info['total_facturado'] > 0) {
                    
                    CompanyPerformanceInfoFacturacion::create([
                        'company_performance_id'    => $this->company_performance->id,
                        'afip_information_id'       => $afip_information_id,
                        'afip_tipo_comprobante_id'  => $tipo_comprobantes_id,
                        'total_facturado'           => $info['total_facturado'],
                        'total_iva'                 => $info['total_iva'],
                    ]);
                }

            }
            
        }
    }

    function attach_ingresos_mostrador() {

        foreach ($this->ingresos_mostrador as $metodos_de_pago) {
            $this->company_performance->ingresos_mostrador()->attach($metodos_de_pago['id'], [
                'amount'    => $metodos_de_pago['total'],
            ]);
        }
    }

    function attach_ingresos_cuenta_corriente() {

        foreach ($this->ingresos_cuenta_corriente as $metodos_de_pago) {
            $this->company_performance->ingresos_cuenta_corriente()->attach($metodos_de_pago['id'], [
                'amount'    => $metodos_de_pago['total'],
            ]);
        }
    }

    /**
     * Ventas del periodo para Rendimiento.
     *
     * 🔴 EL UNICO SITIO DE LA MISION QUE NO ENTRA ENTERO EN EL SCOPE, y el `if` va explicito aca y
     * no escondido adentro: el scope resuelve el caso simple (un rango sobre una fecha) y este es el
     * unico que no lo es. Meterlo adentro obligaria al scope a saber de `terminada_at`, que no es su
     * asunto.
     *
     * Lo que lo hace especial es que su filtro historico es un OR: la venta entra si `created_at` O
     * `terminada_at` cae en el mes. Con la preferencia de fecha de pedido prendida, esa segunda rama
     * vuelve a meter en el mes exactamente lo que el cambio saca —`terminada_at` sigue la fecha de
     * carga; en 228 de las 299 ventas de agosto de 2026 de Truvari cae el mismo dia que `created_at`—
     * y Rendimiento quedaria peleado con el listado, que es el defecto que esta mision viene a cerrar.
     *
     * @return void
     */
    function set_sales() {
        $query = Sale::where('user_id', $this->user_id)
                            /** Excluye ventas contenedoras de facturación: no son ventas reales. */
                            ->soloVentasReales();

        if (Sale::fechaDeReportePorPedido($this->user_id)) {

            /* Comercio que fecha por fecha de pedido: una sola condicion, la misma del listado. */
            $query = $query->enRangoDeFechas($this->mes_inicio, $this->mes_fin, $this->user_id);

        } else {

            /* Camino de siempre, intacto: entra por created_at O por terminada_at. */
            $query = $query->where(function ($query) {

                                $query->where(function ($subQuery) {
                                    $subQuery->whereDate('created_at', '>=', $this->mes_inicio)
                                             ->whereDate('created_at', '<=', $this->mes_fin);
                                })
                                ->orWhere(function ($subQuery) {
                                    $subQuery->whereDate('terminada_at', '>=', $this->mes_inicio)
                                             ->whereDate('terminada_at', '<=', $this->mes_fin);
                                });
                            });
        }

        $this->sales = $query->where('terminada', 1)
                            ->with('articles')
                            ->get();
    }


    function procesar_sales() {

        $this->total_vendido = 0;
        $this->total_vendido_usd = 0;

        $this->total_vendido_costos = 0;
        $this->total_vendido_costos_usd = 0;

        $this->total_pagado_mostrador = 0;
        $this->total_pagado_mostrador_usd = 0;

        $this->cantidad_ventas = 0;

        $this->total_vendido_a_cuenta_corriente = 0;
        $this->total_vendido_a_cuenta_corriente_usd = 0;

        $this->ingresos_mostrador = $this->get_payment_methods();

        foreach ($this->sales as $sale) {

            $this->cantidad_ventas++;

            $this->sale = $sale;

            $this->total_sale = $sale->total;

            $this->add_ingresos_brutos_price_type();

            if (is_null($this->total_sale)
                ||  $this->total_sale == 0) {

                $this->total_sale = $sale->total;
                
                $sale->total = $this->total_sale;
                $sale->timestamps = false;
                $sale->save();
            }

            
            if ($this->sale->moneda_id == 2) {

                $this->total_vendido_usd += $this->total_sale;
                $this->total_vendido_costos_usd += $sale->total_cost;
            } else {

                $this->total_vendido += $this->total_sale;
                $this->total_vendido_costos += $sale->total_cost;
            }

            // if (!is_null($sale->afip_information_id) 
            //     && $sale->afip_information_id != 0 
            //     && count($sale->afip_tickets) >= 1
            // ) {

            //     foreach ($sale->afip_tickets as $afip_ticket) {
                    
            //         if ($afip_ticket->resultado == 'A') {

            //             $this->total_facturado += $sale->afip_ticket->importe_iva;

            //             $this->afip_informations[$sale->afip_information_id][$sale->afip_tipo_comprobante_id]['total_facturado'] += $sale->afip_ticket->importe_total;
            //             $this->afip_informations[$sale->afip_information_id][$sale->afip_tipo_comprobante_id]['total_iva'] += $sale->afip_ticket->importe_iva;
            //         }
            //     }
            // } 


            if (is_null($sale->client_id) || $sale->omitir_en_cuenta_corriente) {

                if ($sale->moneda_id == 2) {

                    $this->total_pagado_mostrador_usd += $this->total_sale;
                } else {

                    $this->total_pagado_mostrador += $this->total_sale;
                }


                if (count($sale->current_acount_payment_methods) >= 1) {

                    foreach ($sale->current_acount_payment_methods as $payment_method) {

                        $total = $payment_method->pivot->amount;

                        if (!is_null($payment_method->pivot->discount_amount)) {

                            $total -= $payment_method->pivot->discount_amount;
                        }

                        ReportPaymentMethodHelper::add_amount($this->ingresos_mostrador, $payment_method->id, $total);
                    }

                } else {

                    // Método de la cabecera de la venta: null/0 va a Efectivo si existe (si no, a Otros)
                    // y un id inexistente va a Otros (ticket 177).
                    $current_acount_payment_method_id = $sale->current_acount_payment_method_id;

                    ReportPaymentMethodHelper::add_amount($this->ingresos_mostrador, $current_acount_payment_method_id, $this->total_sale);
                }



                
            } else if (!is_null($sale->current_acount)) {

                if ($this->sale->moneda_id == 2) {

                    $this->total_vendido_a_cuenta_corriente_usd += $this->total_sale;
                } else {

                    $this->total_vendido_a_cuenta_corriente += $this->total_sale;
                }

            } else {
                // Log::info('ENTRO ACA LA VENTA N° '.$this->sale->num. ' de '.$this->total_sale);
                /* 
                    Aca entrarian las ventas a los clientes que tienen desactivado
                    pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar
                    y todavia no se han facturado
                */
            }


            $this->set_employee_payment_methods();

            $this->set_address_payment_methods();

        }

    }

    function procesar_facturas() {

        $this->total_facturado = 0;

        $this->set_afip_informations();

        $user_id = $this->user_id;

        $afip_tickets = AfipTicket::whereHas('sale', function ($query) use ($user_id) {
                                    $query->where('user_id', $user_id);
                                })
                                ->whereDate('created_at', '>=', $this->mes_inicio)
                                ->whereDate('created_at', '<=', $this->mes_fin)
                                ->get();


        foreach ($afip_tickets as $afip_ticket) {
            
            if ($afip_ticket->resultado == 'A') {

                $this->total_facturado += $afip_ticket->importe_iva;

                if (
                    isset($this->afip_informations[$afip_ticket->afip_information_id])
                    && isset($this->afip_informations[$afip_ticket->afip_information_id][$afip_ticket->afip_tipo_comprobante_id])
                ) {
                    
                    $this->afip_informations[$afip_ticket->afip_information_id][$afip_ticket->afip_tipo_comprobante_id]['total_facturado'] += $afip_ticket->importe_total;

                    $this->afip_informations[$afip_ticket->afip_information_id][$afip_ticket->afip_tipo_comprobante_id]['total_iva'] += $afip_ticket->importe_iva;
                }

            }
        }
    }

    function set_afip_informations() {

        $this->afip_informations = [];

        $afip_informations = AfipInformation::where('user_id', $this->user_id)
                                            ->get();


        $afip_tipo_comprobantes = AfipTipoComprobante::all();

        Log::info('afip_tipo_comprobantes:');
        Log::info($afip_tipo_comprobantes);

        foreach ($afip_informations as $afip_information) {
            
            $this->afip_informations[$afip_information->id] = [];

            foreach ($afip_tipo_comprobantes as $afip_tipo_comprobante) {

                $this->afip_informations[$afip_information->id][$afip_tipo_comprobante->id] = [
                    'total_facturado'   => 0,
                    'total_iva'   => 0,
                ];
            }
        }
    }

    function add_ingresos_brutos_price_type() {
        if (!is_null($this->sale->price_type_id)) {
            if (isset($this->ingresos_brutos_price_types[$this->sale->price_type_id])) {
                $this->ingresos_brutos_price_types[$this->sale->price_type_id] += $this->sale->total;
            }
        }
    }

    function set_users_payment_methods() {

        $this->users_payment_methods = [];

        $employees = User::where('owner_id', $this->user_id)
                            ->get();

        foreach ($employees as $employee) {
            
            $this->users_payment_methods[$employee->id] = [
                'user_id'           => $employee->id,
                'total_vendido'     => 0,
                'payment_methods'   => $this->get_payment_methods(),
            ];
        }

        $this->users_payment_methods[$this->user_id] = [
            'user_id'         => $this->user_id,
            'total_vendido'   => 0,
            'payment_methods' => $this->get_payment_methods(),
        ];
    }

    function set_addresses_payment_methods() {

        $this->addresses_payment_methods = [];

        $addresses = Address::where('user_id', $this->user_id)
                                ->get();

        foreach ($addresses as $address) {
            
            $this->addresses_payment_methods[$address->id] = [
                'payment_methods'   => $this->get_payment_methods(),
                'address_id'        => $address->id,
            ];
        }
    }

    function set_employee_payment_methods() {

        if (!is_null($this->sale->employee_id)) {

            $employee_id = $this->sale->employee_id;
        } else {

            $employee_id = $this->user_id;
        }

        if (isset($this->users_payment_methods[$employee_id])) {
            $this->users_payment_methods[$employee_id]['total_vendido'] += (float)$this->total_sale;
        }
        
        if (is_null($this->sale->client_id) || $this->sale->omitir_en_cuenta_corriente) {

            $payment_method_id = $this->sale->current_acount_payment_method_id;

            if (!is_null($payment_method_id) && $payment_method_id != 0) {

                if (isset($this->users_payment_methods[$employee_id])) {
                    ReportPaymentMethodHelper::add_amount($this->users_payment_methods[$employee_id]['payment_methods'], $payment_method_id, (float)$this->total_sale);
                }
            
            } else if (count($this->sale->current_acount_payment_methods) >= 1) {

                foreach ($this->sale->current_acount_payment_methods as $payment_method) {
                
                    $total = (float)$payment_method->pivot->amount;
                    
                    if (!is_null($payment_method->pivot->discount_amount)) {

                        $total -= (float)$payment_method->pivot->discount_amount;
                    }

                    if (isset($this->users_payment_methods[$employee_id])) {
                        ReportPaymentMethodHelper::add_amount($this->users_payment_methods[$employee_id]['payment_methods'], $payment_method->id, $total);
                    }
                }
            }
        }


    }

    function set_address_payment_methods() {

        $address_id = $this->sale->address_id;

        if (!is_null($address_id) && $address_id != 0 && isset($this->addresses_payment_methods[$address_id])) {

            $payment_method_id = $this->sale->current_acount_payment_method_id;

            if (!is_null($payment_method_id) && $payment_method_id != 0) {

                ReportPaymentMethodHelper::add_amount($this->addresses_payment_methods[$address_id]['payment_methods'], $payment_method_id, (float)$this->total_sale);
            
            } else if (count($this->sale->current_acount_payment_methods) >= 1) {

                foreach ($this->sale->current_acount_payment_methods as $payment_method) {
                
                    $total = (float)$payment_method->pivot->amount;
                    
                    if (!is_null($payment_method->pivot->discount_amount)) {

                        $total -= (float)$payment_method->pivot->discount_amount;
                    }

                    ReportPaymentMethodHelper::add_amount($this->addresses_payment_methods[$address_id]['payment_methods'], $payment_method->id, $total);
                }
            }
        }

    }

    function set_company_performance_props() {

        // Log::info('set_company_performance_props: ');
        // Log::info('total_vendido: '.$this->total_vendido);
        // Log::info('total_pagado_mostrador: '.$this->total_pagado_mostrador);
        // Log::info('total_vendido_a_cuenta_corriente: '.$this->total_vendido_a_cuenta_corriente);
        // Log::info('total_pagado_a_cuenta_corriente: '.$this->total_pagado_a_cuenta_corriente);
        // Log::info('total_facturado: '.$this->total_facturado);


        $this->company_performance->total_vendido = $this->total_vendido;
        $this->company_performance->total_vendido_usd = $this->total_vendido_usd;
        
        $this->company_performance->total_facturado = $this->total_facturado;

        $this->company_performance->total_comprado = $this->total_comprado;
        $this->company_performance->total_comprado_usd = $this->total_comprado_usd;

        $this->company_performance->total_pagado_a_proveedores = $this->total_pagado_a_proveedores;
        $this->company_performance->total_pagado_a_proveedores_usd = $this->total_pagado_a_proveedores_usd;

        $this->company_performance->total_iva_comprado = $this->total_iva_comprado;
        
        $this->company_performance->total_vendido_costos = $this->total_vendido_costos;
        $this->company_performance->total_vendido_costos_usd = $this->total_vendido_costos_usd;

        // Ingresos = Utilidad en el front
        $this->company_performance->ingresos_brutos = $this->total_vendido - $this->total_vendido_costos;
        $this->company_performance->ingresos_brutos_usd = $this->total_vendido_usd - $this->total_vendido_costos_usd;


        
        /*
         * Utilidad neta = vendido neto menos costo de mercadería vendida,
         * sumando de nuevo el costo de lo devuelto (costos_devolucion).
         */
        $this->company_performance->ingresos_netos = $this->total_vendido - $this->total_devolucion - $this->total_vendido_costos + $this->costos_devolucion;
        $this->company_performance->ingresos_netos_usd = $this->total_vendido_usd - $this->total_devolucion_usd - $this->total_vendido_costos_usd + $this->costos_devolucion_usd;

        /*
         * Ingresos netos del reporte = utilidad neta menos gastos del período.
         */
        $this->company_performance->rentabilidad = $this->company_performance->ingresos_netos - $this->total_gastos;
        $this->company_performance->rentabilidad_usd = $this->company_performance->ingresos_netos_usd - $this->total_gastos_usd;

        $this->company_performance->total_pagado_mostrador = $this->total_pagado_mostrador;
        $this->company_performance->total_pagado_mostrador_usd = $this->total_pagado_mostrador_usd;

        $this->company_performance->total_vendido_a_cuenta_corriente = $this->total_vendido_a_cuenta_corriente;
        $this->company_performance->total_vendido_a_cuenta_corriente_usd = $this->total_vendido_a_cuenta_corriente_usd;

        $this->company_performance->total_pagado_a_cuenta_corriente = $this->total_pagado_a_cuenta_corriente;
        $this->company_performance->total_pagado_a_cuenta_corriente_usd = $this->total_pagado_a_cuenta_corriente_usd;

        $this->company_performance->total_devolucion = $this->total_devolucion;
        $this->company_performance->total_devolucion_usd = $this->total_devolucion_usd;

        $this->company_performance->total_ingresos = $this->total_pagado_mostrador + $this->total_pagado_a_cuenta_corriente;
        $this->company_performance->total_ingresos_usd = $this->total_pagado_mostrador_usd + $this->total_pagado_a_cuenta_corriente_usd;


        $this->company_performance->total_gastos = $this->total_gastos;
        $this->company_performance->total_gastos_usd = $this->total_gastos_usd;

        $this->company_performance->cantidad_ventas = $this->cantidad_ventas;

        // Snapshot aditivo del Estado de Resultados nuevo (Grupo 225 · Prompt 01). Se guarda ADEMÁS
        // de todo lo de arriba, nunca en reemplazo: la escritura vieja de este método no se toca.
        // 'consolidado' es seguro pedirlo siempre: EstadoResultadosHelper cae solo a 'pesos' cuando
        // el usuario no tiene activa la extensión de ventas en dólares (ver
        // EstadoResultadosHelper::estado_resultados()).
        //
        // Envuelto en try/catch a propósito: si algo falla acá (owner recién creado sin datos,
        // etc.), el snapshot nuevo queda null pero el resto del reporte viejo (todo lo asignado
        // arriba en este método) se guarda igual — un fallo en la estructura nueva no puede tumbar
        // el cron que sostiene la pantalla vieja.
        try {
            $this->company_performance->estado_resultados_snapshot = EstadoResultadosHelper::estado_resultados(
                $this->user_id,
                $this->mes_inicio->format('Y-m-d'),
                $this->mes_fin->format('Y-m-d'),
                'consolidado'
            );
        } catch (\Throwable $e) {
            Log::info('No se pudo calcular estado_resultados_snapshot: '.$e->getMessage());
        }

        $this->company_performance->save();
    }

    function set_article_performances() {

        $this->articulos_vendidos = [];

        foreach ($this->sales as $sale) {

            foreach ($sale->articles as $article) {

                // $cost = $article->pivot->cost;

                // if (!is_null($cost) || (is_null($article->pivot->price) || $article->pivot->price == 0)) {

                //     $this->total_vendido_costos += $cost * $article->pivot->amount;
                // } 

                $this->add_to_articles($article, $sale);
            }
        }

        foreach ($this->articulos_vendidos as $article) {
            ArticlePerformance::create([
                'article_id'                => $article['id'],
                'article_name'              => $article['name'],
                'cost'                      => $article['cost'],
                'price'                     => $article['price'],
                'amount'                    => $article['amount'],
                'provider_id'               => $article['provider_id'],
                'category_id'               => $article['category_id'],
                'performance_date'          => $this->mes_inicio,

                // Este $article['sale_created_at'] es la fecha de la venta, ver cuando se agregar a $this->articulos_vendidos
                'created_at'                => $article['sale_created_at'],
                'company_performance_id'    => $this->company_performance->id,
            ]);
            // Log::info('se creo ArticlePerformance para '.$article['name'].' con performance_date = '.$this->mes_inicio->format('d/m/Y'));
        }
    }

    function add_to_articles($article, $sale) {
        $index = array_search($article->id, array_column($this->articulos_vendidos, 'id'));
        if ($index !== false) {
            $this->articulos_vendidos[$index]['amount']   += (float)$article->pivot->amount;
            $this->articulos_vendidos[$index]['cost']     += (float)$article->pivot->cost;
            $this->articulos_vendidos[$index]['price']    += (float)$article->pivot->price;
        } else {
            $this->articulos_vendidos[] = [
                'id'            => $article->id,
                'name'          => $article->name,
                'amount'        => (float)$article->pivot->amount,
                'cost'          => (float)$article->pivot->cost,
                'price'         => (float)$article->pivot->price,
                'provider_id'   => $article->provider_id,
                'category_id'   => $article->category_id,
                'sale_created_at'    => $sale->created_at,
            ]; 
        }
    }

    function sumar_metodos_de_pago($metodos_de_pago_ventas_mostrador, $metodos_de_pago_cc) {
        $metodos_de_pago = $this->get_payment_methods();
        foreach ($metodos_de_pago as $id => $metodo_de_pago) {
            // Log::info('sumando '.$metodo_de_pago['nombre'].' en mostrador de '.$metodos_de_pago_ventas_mostrador[$id]['total']);
            // Log::info('y '.$metodo_de_pago['nombre'].' en cc de '.$metodos_de_pago_cc[$id]['total']);
            $metodos_de_pago[$id]['total'] += $metodos_de_pago_ventas_mostrador[$id]['total'] + $metodos_de_pago_cc[$id]['total'];
            // Log::info('_______________________________');    
        }
        return $metodos_de_pago;
    }

    function procesar_pagos() {

        $pagos = CurrentAcount::where('user_id', $this->user_id)
                                ->whereNotNull('haber')
                                ->whereNotNull('client_id')
                                ->where('status', 'pago_from_client')
                                ->whereDate('created_at', '>=', $this->mes_inicio)
                                ->whereDate('created_at', '<=', $this->mes_fin)
                                ->get();

        $this->total_pagado_a_cuenta_corriente = 0;
        $this->total_pagado_a_cuenta_corriente_usd = 0;

        $this->ingresos_cuenta_corriente = $this->get_payment_methods();

        $delta = 0.00001; // Margen de error para la comparación

        foreach ($pagos as $pago) {

            // Log::info('Pago de '.$pago->client->name.' por '.$pago->haber);
            // Soporte t177: un cobro viejo puede no tener cuenta corriente (credit_account_id NULL);
            // sin cuenta se cuenta como pesos (mismo criterio que ContabilidadRepository).
            $cuenta_del_pago = $pago->credit_account;

            if (!is_null($cuenta_del_pago) && $cuenta_del_pago->moneda_id == 2) {

                // Log::info('DOLARES');

                $this->total_pagado_a_cuenta_corriente_usd += $pago->haber;
            } else {

                // Log::info('PESOS');
                $this->total_pagado_a_cuenta_corriente += $pago->haber;
            }

            $suma_payment_methods = 0;

            if (!is_null($pago->employee_id)) {

                $employee_id = $pago->employee_id;
            } else {

                $employee_id = $this->user_id;
            }

            if (count($pago->current_acount_payment_methods) >= 1) {

                foreach ($pago->current_acount_payment_methods as $payment_method) {

                    $total = (float)$payment_method->pivot->amount;

                    if ($total == 0 && count($pago->current_acount_payment_methods) == 1) {
                      
                        $total = (float)$pago->haber;
                    } else {

                        // Log::info('El total estaba en 0 y tiene mas de un metodo de pago');
                    }

                    $suma_payment_methods += $total;

                    // El alta perezosa de métodos ausentes la resuelve el helper central (ticket 177).
                    ReportPaymentMethodHelper::add_amount($this->ingresos_cuenta_corriente, $payment_method->id, $total);

                    if (!isset($this->users_payment_methods[$employee_id])) {
                        
                        $this->users_payment_methods[$employee_id] = [
                            'user_id'           => $employee_id,
                            'total_vendido'     => 0,
                            'payment_methods'   => $this->get_payment_methods(),
                        ];
                    }

                    ReportPaymentMethodHelper::add_amount($this->users_payment_methods[$employee_id]['payment_methods'], $payment_method->id, $total);
                } 
            } else {

                $suma_payment_methods = null;

                // Sin método: Efectivo si existe, si no bucket Otros (ticket 177).
                ReportPaymentMethodHelper::add_amount($this->ingresos_cuenta_corriente, null, $pago->haber);

                // Soporte t177: el $employee_id del cobro puede no ser un empleado del dueño (usuario
                // borrado, 0). Se inicializa su fila igual que en la rama con métodos de pago de
                // arriba; sin esto, "Undefined offset" tira el reporte entero. La plata no se descarta:
                // ya entró al reparto de ingresos_cuenta_corriente y PaymentMethodsHelper::set_users_relation
                // omite después a quien no es empleado.
                if (!isset($this->users_payment_methods[$employee_id])) {

                    $this->users_payment_methods[$employee_id] = [
                        'user_id'           => $employee_id,
                        'total_vendido'     => 0,
                        'payment_methods'   => $this->get_payment_methods(),
                    ];
                }

                ReportPaymentMethodHelper::add_amount($this->users_payment_methods[$employee_id]['payment_methods'], null, $pago->haber);
            }

        }

    }

    function procesar_devoluciones() {

        $notas_de_credito = CurrentAcount::where('user_id', $this->user_id)
                                        ->whereNotNull('haber')
                                        ->where('status', 'nota_credito')
                                        // Solo devoluciones de VENTA: una NC a proveedor
                                        // (provider_id cargado, misión
                                        // devoluciones-compras-y-rediseno, 1/10/2026) no es una
                                        // devolución de un cliente, y sus costos no tienen que
                                        // restar de la utilidad.
                                        ->whereNull('provider_id')
                                        ->whereDate('created_at', '>=', $this->mes_inicio)
                                        ->whereDate('created_at', '<=', $this->mes_fin);

        // Tampoco las devoluciones de ventas eliminadas (vuelven a contar si la venta se restaura).
        NotaCreditoHelper::excluir_notas_de_ventas_eliminadas($notas_de_credito);

        $notas_de_credito = $notas_de_credito->get();

        Log::info('procesar_devoluciones mes_inicio '.$this->mes_inicio);
        Log::info('procesar_devoluciones mes_fin '.$this->mes_fin);

        Log::info('Notas de credito:');
        Log::info($notas_de_credito);
        
        $this->total_devolucion = 0;
        $this->total_devolucion_usd = 0;

        $this->costos_devolucion = 0;
        $this->costos_devolucion_usd = 0;


        foreach ($notas_de_credito as $nota_de_credito) {

            $moneda_id = 1;

            if (
                !is_null($nota_de_credito->credit_account)
            ) {

                if ($nota_de_credito->credit_account->moneda_id == 2) {
                    $moneda_id = $nota_de_credito->credit_account->moneda_id;
                }


            } else if (
                !is_null($nota_de_credito->moneda_id)
            ) {

                $moneda_id = $nota_de_credito->moneda_id;
            } 

            if ($moneda_id == 1) {
                $this->total_devolucion += $nota_de_credito->haber;

            } else if ($moneda_id == 2) {
                // Aca tengo que dividir por la cotizacion
                $this->total_devolucion_usd += $nota_de_credito->haber;
            }


            /* 
                Si estra, es porque la nota de credito se creo desde el modulo de devoluciones
                entonces se descuentan los costos de esos articulos devueltos para calcular bien la utilidad
            */
            if (count($nota_de_credito->articles) >= 1) {

                foreach ($nota_de_credito->articles as $article) {

                    if ($article->pivot->cost) {

                        if ($moneda_id == 1) {

                            $this->costos_devolucion += (float)$article->pivot->cost * (float)$article->pivot->amount;

                            Log::info('sumando costo costos_devolucion '.(float)$article->pivot->cost.' de '.$article->name.', cant: '.(float)$article->pivot->amount);
                            // $this->total_vendido_costos -= (float)$article->pivot->cost * (float)$article->pivot->amount;

                        } else if ($moneda_id == 2) {
                            $this->costos_devolucion_usd += (float)$article->pivot->cost * (float)$article->pivot->amount;
                            // $this->total_vendido_costos_usd -= (float)$article->pivot->cost * (float)$article->pivot->amount;
                        }

                    }
                }
            }

        }

    }

    /**
     * Suma los gastos (Expense) del período para totales, gráficos por concepto y por método de pago.
     *
     * @return void
     */
    function procesar_gastos() {
        $expenses = Expense::where('user_id', $this->user_id)
                            ->whereDate('created_at', '>=', $this->mes_inicio)
                            ->whereDate('created_at', '<=', $this->mes_fin)
                            ->with('current_acount_payment_methods')
                            ->get();

        $this->total_gastos = 0;
        $this->total_gastos_usd = 0;

        $this->expense_concepts = $this->get_expense_concepts();
        $this->expense_concepts_usd = $this->get_expense_concepts();

        $this->payment_methods_gastos = $this->get_payment_methods();

        foreach ($expenses as $expense) {

            $amount = (float) $expense->amount;

            if ($amount <= 0) {
                continue;
            }

            /*
             * Solo moneda_id=2 es USD explícito.
             * 0/null/1 se tratan como pesos (0 suele venir del alta sin extensión ventas_en_dolares).
             */
            $es_usd = (int) $expense->moneda_id === 2;

            if ($es_usd) {
                $this->total_gastos_usd += $amount;
            } else {
                $this->total_gastos += $amount;
            }

            if (
                !is_null($expense->expense_concept_id)
                && $expense->expense_concept_id != 0
                && isset($this->expense_concepts[$expense->expense_concept_id])
            ) {
                if ($es_usd) {
                    if (isset($this->expense_concepts_usd[$expense->expense_concept_id])) {
                        $this->expense_concepts_usd[$expense->expense_concept_id]['total'] += $amount;
                    }
                } else {
                    $this->expense_concepts[$expense->expense_concept_id]['total'] += $amount;
                }
            }

            $this->sumar_gasto_en_metodos_de_pago($expense, $amount, !$es_usd);

            if (!is_null($expense->importe_iva)) {
                $this->total_iva_comprado += $expense->importe_iva;
            }

        }
    }

    /**
     * Distribuye el monto de un gasto entre métodos de pago (pivot o campo legacy).
     *
     * @param \App\Models\Expense $expense
     * @param float $amount
     * @param bool $es_pesos
     * @return void
     */
    function sumar_gasto_en_metodos_de_pago($expense, $amount, $es_pesos) {

        if (!$es_pesos) {
            return;
        }

        if (count($expense->current_acount_payment_methods) > 0) {

            foreach ($expense->current_acount_payment_methods as $payment_method) {

                $monto_metodo = (float) $payment_method->pivot->amount;

                if ($monto_metodo <= 0) {
                    continue;
                }

                $payment_method_id = $payment_method->id;

                ReportPaymentMethodHelper::add_amount($this->payment_methods_gastos, $payment_method_id, $monto_metodo);
            }

            return;
        }

        $payment_method_id = $expense->current_acount_payment_method_id;

        // null/0 va a Efectivo si existe (si no, a Otros); inexistente va a Otros (ticket 177).
        ReportPaymentMethodHelper::add_amount($this->payment_methods_gastos, $payment_method_id, $amount);
    }

    function get_expense_concepts() {
        $_expense_concepts = ExpenseConcept::where('user_id', $this->user_id)
                                                        ->get();

        $expense_concepts = [];

        foreach ($_expense_concepts as $expense_concept) {
            $expense_concepts[$expense_concept->id] = [
                'id'        => $expense_concept->id,
                'nombre'    => $expense_concept->name,
                'total'     => 0,
            ];
        }

        return $expense_concepts;
    }
 
    function total_vendido($_mes_inicio, $_mes_fin) {


        if (!is_null($_mes_inicio)) {

            $mes_inicio = $_mes_inicio->copy();
            $mes_fin = $_mes_fin->copy();

            $ventas_por_mes = [];

            $metodos_de_pago = $this->get_payment_methods();

            $mes_inicio->subMonth();

            $total_vendido = $this->get_total_sales($sales);

            $datos_del_mes = [];

            $nombre_del_mes = $this->mes_es_espanol($mes_inicio->formatLocalized('%B'));

            $datos_del_mes['mes']                   = $nombre_del_mes;
            $datos_del_mes['total_vendido']         = $total_vendido['total_vendido'];
            $datos_del_mes['articulos_vendidos']    = $total_vendido['articulos_vendidos'];
            $datos_del_mes['cantidad_ventas']       = $total_vendido['cantidad_ventas'];
            $datos_del_mes['pagado_en_mostrador']       = $total_vendido['pagado_en_mostrador'];
            
            $datos_del_mes['a_cuentas_corrientes']       = $total_vendido['a_cuentas_corrientes'];

            $ventas_por_mes[] = $datos_del_mes;

            foreach ($metodos_de_pago as $metodo_de_pago) {
                $metodo_de_pago['total'] += $total_vendido['metodos_de_pago'][$metodo_de_pago['id']]['total'];
            }

            $mes_inicio->addMonth();

            $total_vendido = 0;
            $articulos_vendidos = 0;
            $cantidad_ventas = 0;
            $pagado_en_mostrador = 0;
            $a_cuentas_corrientes = 0;

            foreach ($ventas_por_mes as $datos_del_mes) {
                $total_vendido          += $datos_del_mes['total_vendido'];
                $articulos_vendidos     += $datos_del_mes['articulos_vendidos'];
                $cantidad_ventas        += $datos_del_mes['cantidad_ventas'];
                $pagado_en_mostrador    += $datos_del_mes['pagado_en_mostrador'];
                $a_cuentas_corrientes    += $datos_del_mes['a_cuentas_corrientes'];
            }

            return [
                'total_vendido'         => $total_vendido,
                'articulos_vendidos'    => $articulos_vendidos,
                'pagado_en_mostrador'   => $pagado_en_mostrador,
                'a_cuentas_corrientes'  => $a_cuentas_corrientes,
                'cantidad_ventas'       => $cantidad_ventas,
                'ventas_por_mes'        => $ventas_por_mes,
                'metodos_de_pago'       => $metodos_de_pago,
            ];

        } else {

            $sales = $this->get_ventas_del_dia();

            return $this->get_total_sales($sales);

        }

    }

    function get_ventas_del_dia() {
        return Sale::where('user_id', $this->user_id)
                            /** Excluye ventas contenedoras de facturación: no son ventas reales. */
                            ->soloVentasReales()
                            ->whereDate('created_at', Carbon::today())
                            ->get();
    }

    // function get_gastos($mes_inicio, $mes_fin) {
    //     if (!is_null($mes_inicio)) {

    //         $gastos_por_mes = [];

    //         // Log::info('mes inicio: '.$mes_inicio);
    //         // Log::info('mes fin: '.$mes_fin);

    //         while ($mes_inicio->lte($mes_fin)) {
    //             // Log::info('entro con mes inicio = '.$mes_inicio);

    //             $provider_orders = ProviderOrder::where('user_id', $this->user_id)
    //                                             ->whereDate('created_at', '>=', $mes_inicio)
    //                                             ->whereDate('created_at', '<=', $mes_inicio->addMonth())
    //                                             ->get();

    //             $mes_inicio->subMonth();

    //             $datos_del_mes = [];

    //             $nombre_del_mes = $this->mes_es_espanol($mes_inicio->formatLocalized('%B'));

    //             $datos_del_mes['mes']                   = $nombre_del_mes;
    //             $datos_del_mes['total_gastado']         = $this->get_total_provider_orders($provider_orders);

    //             $gastos_por_mes[] = $datos_del_mes;

    //             $mes_inicio->addMonth();
    //         }

    //         $total_gastado = 0;

    //         foreach ($gastos_por_mes as $datos_del_mes) {
    //             $total_gastado      += $datos_del_mes['total_gastado'];
    //         }

    //         return [
    //             'total_gastado'         => $total_gastado,
    //             'gastos_por_mes'        => $gastos_por_mes,
    //         ];

    //     } else {

    //         $provider_orders = ProviderOrder::where('user_id', $this->user_id)
    //                                             ->whereDate('created_at', Carbon::today())
    //                                             ->get();

    //         $total = 0;

    //         foreach ($provider_orders as $provider_order) {
    //             $total += ProviderOrderHelper::getTotal($provider_order->id);
    //         }

    //         return [
    //             'total_gastado' => $total,
    //         ];

    //     }
    // }

    function get_total_sales($sales) {

        $total_vendido = 0;

        $pagado_en_mostrador = 0;

        $a_cuentas_corrientes = 0;

        $articulos_vendidos = 0;

        $metodos_de_pago = $this->get_payment_methods();

        foreach ($sales as $sale) {
            $total_sale = $sale->total;
            
            $total_vendido += $total_sale;

            if (is_null($sale->client_id)) {
                $pagado_en_mostrador += $total_sale;

                $current_acount_payment_method_id = $sale->current_acount_payment_method_id;

                ReportPaymentMethodHelper::add_amount($metodos_de_pago, $current_acount_payment_method_id, $total_sale);
            } else {
                $a_cuentas_corrientes += $total_sale;
            }

            foreach ($sale->articles as $article) {
                
            }

        }

        return [
            'total_vendido'         => $total_vendido,
            'pagado_en_mostrador'   => $pagado_en_mostrador,
            'a_cuentas_corrientes'  => $a_cuentas_corrientes,
            'articulos_vendidos'    => $articulos_vendidos,
            'metodos_de_pago'       => $metodos_de_pago,
            'cantidad_ventas'       => count($sales),
        ];

    }

    function get_payment_methods() {
        $current_acount_payment_methods = CurrentAcountPaymentMethod::all();

        $metodos_de_pago = [];

        foreach ($current_acount_payment_methods as $payment_method) {
            $metodos_de_pago[$payment_method->id] = [
                'id'        => $payment_method->id,
                'nombre'    => $payment_method->name,
                'total'     => 0,
            ];
        }

        return $metodos_de_pago;
    }

    function mes_es_espanol($mes) {
        $months = [
            'January' => 'Enero',
            'February' => 'Febrero',
            'March' => 'Marzo',
            'April' => 'Abril',
            'May' => 'Mayo',
            'June' => 'Junio',
            'July' => 'Julio',
            'August' => 'Agosto',
            'September' => 'Septiembre',
            'October' => 'Octubre',
            'November' => 'Noviembre',
            'December' => 'Diciembre',
        ];
        return $months[$mes];
    }

    function inventario($company_name, $periodo) {
        $pdf = new InventarioPdf($company_name, $periodo);
    }

    function clientes($company_name, $periodo) {
        $pdf = new ClientesPdf($company_name, $periodo);
    }

    function excel_articulos($company_name, $mes) {
        return Excel::download(new ArticleSalesExport($company_name), 'cc-articulos-ventas-'.$mes.'.xlsx');
    }
}
