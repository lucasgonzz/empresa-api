<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\Afip\CandadoDeFacturaHelper;
use App\Http\Controllers\CommonLaravel\Helpers\GeneralHelper;
use App\Http\Controllers\Helpers\Afip\AfipNotaCreditoHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\currentAcount\CuentaCorrienteLock;
use App\Http\Controllers\Helpers\Devoluciones\RegresarStockHelper;
use App\Http\Controllers\Helpers\Devoluciones\UpdateSaleHelper;
use App\Http\Controllers\Helpers\Devoluciones\DevolucionExcedidaException;
use App\Http\Controllers\Helpers\Devoluciones\NotaCreditoProveedorHelper;
use App\Http\Controllers\Helpers\Devoluciones\NotasExistentesDeLaVentaHelper;
use App\Http\Controllers\Helpers\Devoluciones\ValidarDevolucionHelper;
use App\Http\Controllers\Helpers\sale\DevolucionesDeLaVentaHelper;
use App\Models\AfipTicket;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class DevolucionesController extends Controller
{
    function search_sale($num) {
        $sale = Sale::where('user_id', $this->userId())
                    ->where('num', $num)
                    ->withAll()
                    ->first();

        return response()->json(['sale' => $sale], 200);
    }

    /**
     * Busca una compra del usuario por su número, para devolverla al proveedor desde el módulo de
     * Devoluciones (misión devoluciones-compras-y-rediseno, 1/10/2026). Contrato en el plan, §4.1:
     * `{ provider_order: <ProviderOrder withAll> | null }`, y cada artículo trae además
     * `cantidad_efectiva`, `ya_devueltas` y `costo_unitario_devolucion`, calculados en el servidor
     * (ver NotaCreditoProveedorHelper::agregar_datos_de_devolucion).
     *
     * @param  string|int  $num
     * @return \Illuminate\Http\JsonResponse
     */
    function search_provider_order($num) {
        $provider_order = ProviderOrder::where('user_id', $this->userId())
                                        ->where('num', $num)
                                        ->withAll()
                                        ->first();

        if (!is_null($provider_order)) {
            $provider_order = NotaCreditoProveedorHelper::agregar_datos_de_devolucion($provider_order);
        }

        return response()->json(['provider_order' => $provider_order], 200);
    }

    function store(Request $request) {
        // Compra no usa la venta; la devolución de venta comparte su exclusión fiscal.
        $ventas_fiscales = $request->tipo !== 'compra' && $request->sale_id ? [$request->sale_id] : [];
        return CandadoDeFacturaHelper::ventas($ventas_fiscales, function () use ($request) {

        /*
            Devolución de COMPRA (nota de crédito a proveedor, 1/10/2026): todo su camino vive en
            NotaCreditoProveedorHelper. La bifurcación va PRIMERA y devuelve, así el camino de venta
            de acá abajo queda intacto. Sin `tipo` (la pantalla vieja, el panel de Vender, los
            tests) es una devolución de venta, como siempre.
        */
        if ($request->tipo == 'compra') {
            return NotaCreditoProveedorHelper::store($request);
        }

        /*
            🔴 Aviso de nota de crédito existente (misión nc-aviso-existente-y-sin-cliente, 8/10/2026).
            Si la venta YA tiene una nota de crédito que devolvió estas unidades, se responde 409 con
            las notas para que la pantalla ofrezca facturar la existente, crear otra igual
            (`confirmar_duplicada`) o cancelar. Es OPT-IN (`verificar_notas_existentes`, que manda solo
            la SPA nueva): sin ese campo el camino es el de siempre, así una pantalla vieja contra esta
            API se comporta igual. Va ANTES del tope de stock: ese sigue siendo el bloqueo duro, y
            corre igual si el usuario confirma la duplicada.
        */
        if (
            $request->boolean('verificar_notas_existentes')
            && !$request->boolean('confirmar_duplicada')
            && $request->sale_id
        ) {

            $notas_existentes = NotasExistentesDeLaVentaHelper::buscar($request->sale_id, $request->items);

            if (count($notas_existentes)) {

                $primera = $notas_existentes[0];

                return response()->json([
                    'message'         => 'Esta venta ya tiene una nota de crédito que devuelve esas unidades ('.$primera['detalle'].'). Elegí si querés facturarla, crear otra igual o cancelar.',
                    'nota_existente'  => true,
                    'notas'           => $notas_existentes,
                ], 409);
            }
        }

        /*
            🔴 No se puede devolver más de lo que la venta tiene sin devolver (auditoría de stock,
            5/9/2026). Es el freno contra la NC DUPLICADA por doble clic: la segunda intenta devolver
            unidades que la primera ya devolvió, y se rechaza con el detalle. Va ANTES de abrir la
            transacción porque no escribe nada. Ver ValidarDevolucionHelper.
        */
        if ($request->regresar_stock || $request->update_unidades_devueltas) {

            $motivo = ValidarDevolucionHelper::motivo_por_el_que_no_se_puede_devolver($request->sale_id, $request->items);

            if (!is_null($motivo)) {
                return response()->json(['message' => $motivo, 'devolucion_excedida' => true], 422);
            }
        }

        DB::beginTransaction();

        try {

            /*
                🔴 Primero el candado de la VENTA y enseguida el de la CUENTA CORRIENTE del cliente,
                antes de cualquier lectura común (misión cuenta-corriente-carrera-y-velocidad,
                23/9/2026). La nota de crédito entra a la cadena de saldos del cliente y se imputa
                contra sus débitos: sin el candado de la cuenta podía intercalarse con otra escritura
                sobre la misma cuenta, que es la carrera de Fenix. Mismo orden que la edición de venta:
                venta, después cuenta. La venta se bloquea acá, y no recién en exigir(), porque
                exigir() lee el concepto de stock "Nota de credito" con una lectura común antes de sus
                lecturas con candado: el candado de la cuenta tiene que ir antes que esa lectura.
                Ver CuentaCorrienteLock.
            */
            if ($request->sale_id) {
                Sale::withTrashed()->where('id', $request->sale_id)->lockForUpdate()->first(['id']);
            }

            if ($request->generar_current_acount && !is_null($request->client_id)) {
                CuentaCorrienteLock::bloquear('client', $request->client_id);
            }

            /*
                🔴 Re-validación CON candado (auditoría de stock, 5/9/2026). El chequeo de arriba
                frena el reintento secuencial; éste frena el doble clic simultáneo: el segundo request
                espera al primero en el candado de la venta y recién entonces cuenta lo ya devuelto
                (con lecturas FOR UPDATE, que ven lo último commiteado y no la foto de la
                transacción). Si no cierra, la excepción propia cae en su catch y responde 422 con el
                motivo.
            */
            if ($request->sale_id && ($request->regresar_stock || $request->update_unidades_devueltas)) {
                ValidarDevolucionHelper::exigir($request->sale_id, $request->items);
            }

            $model_id = null;
            $credit_account_id = null;

            // Validar que el client_id recibido corresponda al cliente real de la venta.
            // Evita que un client_id residual del frontend (de una búsqueda anterior)
            // quede asignado a una nota de crédito de una venta sin cliente.
            // Esta validación SOLO aplica cuando la devolución está atada a una venta
            // (request->sale_id presente). Cuando la devolución se crea desde cero (módulo
            // de Devoluciones sin venta de origen) no hay sale_client_id contra el cual
            // comparar, y el client_id elegido a mano por el usuario es el válido.
            // FIX 17/7/2026 (Lucas): antes, sin sale_id, $sale_client_id quedaba en null y
            // "$request->client_id == null" daba siempre false -- se saltaba la carga de
            // model_id/credit_account_id y la NC se creaba sin cliente asignado y sin
            // movimiento en cuenta corriente, en silencio, aunque el checkbox estuviera activo.
            $sale_client_id = null;
            $hay_venta_asociada = (bool) $request->sale_id;
            if ($hay_venta_asociada) {
                $sale_for_validation = Sale::find($request->sale_id);
                if ($sale_for_validation) {
                    $sale_client_id = $sale_for_validation->client_id;
                }
            }

            $client_id_valido = $hay_venta_asociada
                ? $request->client_id == $sale_client_id
                : true;

            if ($request->generar_current_acount && !is_null($request->client_id)) {

                if (!$client_id_valido) {
                    // Antes esto se ignoraba en silencio (ver comentario arriba): se
                    // guardaba una NC sin cliente ni movimiento en CC y se devolvía 201
                    // como si hubiese salido bien. Ahora corta explícito -- si hay venta
                    // asociada y el cliente no coincide es un dato inconsistente del
                    // frontend (client_id residual) y no debe generar una NC a medias sin
                    // avisar. Cae en el catch(\Throwable $e) de más abajo -> rollback + 500.
                    throw new \Exception('El cliente seleccionado no corresponde al cliente de la venta indicada. No se generó el movimiento en cuenta corriente.');
                }

                $model_id = $request->client_id;

                $moneda_id = $this->get_moneda_id($request);

                $credit_account_id = CreditAccount::where('model_name', 'client')
                                                    ->where('model_id', $model_id)
                                                    ->where('moneda_id', $moneda_id)
                                                    ->first()
                                                    ->id;
            }


            $nota_credito = CurrentAcountHelper::notaCredito(
                $credit_account_id,
                $request->total_devolucion, 
                $request->observaciones, 
                'client', 
                $model_id, 
                $request->sale_id, 
                $request->items,
                $request->descriptions,
            );

            /*
                Vínculo informativo para el historial de devoluciones del cliente (misión
                historial-devoluciones-cliente): sólo si la nota nació sin venta y sin cliente contable, y el
                cliente elegido es del comercio (si no, se omite y el POST responde igual). No mueve la cuenta
                corriente. Con guarda de esquema por la ventana de migración.
            */
            if (
                is_null($request->sale_id)
                && is_null($nota_credito->client_id)
                && !is_null($request->client_id)
                && DevolucionesDeLaVentaHelper::hay_columna_de_cliente_informativo()
                && Client::where('user_id', $this->userId())->where('id', $request->client_id)->exists()
            ) {
                $nota_credito->devolucion_client_id = $request->client_id;
                $nota_credito->save();
            }

            $discounts = $this->set_pivot_percentage($request, 'discounts');
            $surchages = $this->set_pivot_percentage($request, 'surchages');
            GeneralHelper::attachModels($nota_credito, 'discounts', $discounts, ['percentage']);
            GeneralHelper::attachModels($nota_credito, 'surchages', $surchages, ['percentage']);

            if (
                $request->sale_id
                && $request->update_unidades_devueltas
            ) {
                UpdateSaleHelper::update_sale_returned_items($request);
            }

            if ($request->regresar_stock) {
                RegresarStockHelper::regresar_stock($request, $nota_credito);
            }

            if ($request->facturar_nota_credito) {
                
                $afip_ticket = AfipTicket::find($request->facturar_nota_credito);
                // makeWith y no `new`: los tests lo reemplazan por un doble que no sale a la red (igual que
                // FacturarNotaCreditoExistenteHelper).
                $afip_helper = app()->makeWith(AfipNotaCreditoHelper::class, [
                    'afip_ticket'   => $afip_ticket,
                    'nota_credito'  => $nota_credito,
                ]);

                try {

                    $afip_helper->init();

                } catch (\Throwable $e) {

                    /*
                     * 🔴 Si ARCA ya autorizo la nota (el comprobante tiene CAE) y lo que fallo es algo
                     * posterior, el rollback de abajo borraria el unico rastro de una nota que YA existe
                     * en ARCA y el "volve a intentar" empujaria a emitir una segunda (Los Pena,
                     * 15/10/2026). Se conserva lo escrito, se reporta el fallo aparte y la devolucion
                     * sigue. Sin CAE no hay nada que conservar: se relanza y revierte como siempre.
                     * Mismo criterio que FacturarNotaCreditoExistenteHelper.
                     */
                    if (!AfipNotaCreditoHelper::nota_credito_con_cae($nota_credito->id)) {
                        throw $e;
                    }

                    report($e);
                }
            }
            
            DB::commit();

            if ($request->facturar_nota_credito && AfipNotaCreditoHelper::nota_credito_con_cae($nota_credito->id)) {
                $venta_fiscal = Sale::find($request->sale_id);
                $aviso = $venta_fiscal ? \App\Http\Controllers\Helpers\Afip\TotalFacturadoDeVentaHelper::aviso($venta_fiscal) : null;
                if ($aviso) {
                    return response()->json(['message' => 'Nota de crédito autorizada por ARCA. '.$aviso, 'saldo_facturado_en_revision' => true], 201);
                }
            }
            return response(null, 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            $errores = $e->errors();
            if (isset($errores['cuenta_corriente'])) {
                throw $e;
            }
            return response()->json(['message' => $errores['facturacion'][0] ?? $e->getMessage()], 422);

        } catch (DevolucionExcedidaException $e) {

            DB::rollBack();

            Log::info('Devolucion rechazada: '.$e->getMessage());

            return response()->json(['message' => $e->getMessage(), 'devolucion_excedida' => true], 422);

        } catch(\Throwable $e) {

            DB::rollBack();

            Log::info('Error enn nota de credito');
            // El reporter de errores esta enganchado al handler global (Handler::register ->
            // reportable), que Laravel solo invoca para excepciones NO manejadas. Como esta la
            // capturamos nosotros para poder hacer rollback y responder 500, hay que empujarla a
            // mano con report(): sin esta linea el fallo no llega a errores/ y no existe para
            // nadie. Ya paso: dos actualizaciones de venta de Fenix que murieron por lock wait
            // timeout el 7/8/2026 no dejaron rastro fuera de este archivo de log.
            report($e);

            return response(null, 500);
        }
        });
    }

    function set_pivot_percentage($request, $relation) {
        $models = [];
        foreach ($request->{$relation} as $model) {
            $models[] = [
                'id'    => $model['id'],
                'pivot' => [
                    'percentage'    => $model['percentage'],
                ]
            ];
        }
        return $models;
    }

    function get_moneda_id($request) {
        $moneda_id = 1;
        if ($request->sale_id) {
            $sale = Sale::find($request->sale_id);
            $moneda_id = $sale->moneda_id;
        }
        return $moneda_id;
    }
}
