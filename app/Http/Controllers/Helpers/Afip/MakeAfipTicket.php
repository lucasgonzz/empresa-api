<?php

namespace App\Http\Controllers\Helpers\Afip;

use App\Http\Controllers\AfipWsController;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\BillingThirdPartyHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Models\AfipInformation;
use App\Models\AfipError;
use App\Models\AfipTicket;
use App\Models\AfipTipoComprobante;
use App\Models\Sale;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MakeAfipTicket {
	
	function make_afip_ticket($data) {
        $venta_id = $data['sale_id'] ?? null;
        if (!FacturaDeVentaHelper::es_id($venta_id)) {
            FacturaDeVentaHelper::rechazar('Elegí una venta válida para facturar.');
        }
        return CandadoDeFacturaHelper::ventas([$venta_id], function () use ($data) {
            // Lectura actual: espera una baja/edición transaccional anterior aunque su caller ya
            // haya soltado el candado asesor del helper común, antes del commit real.
            $venta = Sale::where('id', $data['sale_id'])->lockForUpdate()->first();
            if (!$venta) {
                FacturaDeVentaHelper::rechazar('La venta no existe o ya fue eliminada.');
            }
            $preparada = FacturaDeVentaHelper::preparar($data, $venta->user_id);
            if (array_key_exists('firma_fiscal_ia', $data)) {
                FacturaDeVentaHelper::verificar_firma($preparada, $data['firma_fiscal_ia']);
            }
            return CandadoDeFacturaHelper::emisor($preparada['emisor'], function () use ($preparada) {
                return $this->emitir_con_candados($preparada);
            });
        });
    }

    private function emitir_con_candados(array $preparada): array
    {
        $data = $preparada['data'];
        $sale = $preparada['venta'];
        $afip_information = $preparada['emisor'];
        $afip_tipo_comprobante = $preparada['tipo'];
        $afip_fecha_emision = $data['afip_fecha_emision'];
        $facturar_importe_personalizado = $data['facturar_importe_personalizado'];
        $forma_de_pago = $data['forma_de_pago'];
        $permiso_existente = $data['permiso_existente'] ?: 'N';

        // El número se persiste ANTES de pedir CAE. Sin R ni CAE puede haber salido allá aunque
        // se perdiera la respuesta: reintentar consulta ESA fila, jamás crea otra factura.
        $pendiente = FacturaDeVentaHelper::intento_incierto($sale->id);
        if ($pendiente) {
            if (!$pendiente->firma_datos_fiscales) {
                FacturaDeVentaHelper::rechazar('El intento anterior necesita una consulta y revisión de su comprobante antes de volver a emitir. No hay evidencia fiscal suficiente para conciliarlo automáticamente.');
            }
            if (!hash_equals((string) $pendiente->firma_datos_fiscales, $preparada['firma_contenido'])) {
                FacturaDeVentaHelper::rechazar('Los datos fiscales cambiaron desde el intento pendiente. Revisá ese comprobante antes de volver a emitir.');
            }
            if (preg_replace('/\D/', '', (string) $pendiente->cuit_negocio) !== preg_replace('/\D/', '', (string) $afip_information->cuit)
                || (int) $pendiente->punto_venta !== (int) $afip_information->punto_venta) {
                FacturaDeVentaHelper::rechazar('La configuración del emisor cambió desde el intento pendiente. Revisá ese comprobante antes de consultar o emitir otro.');
            }
            if ((int) $pendiente->afip_information_id !== (int) $afip_information->id) {
                FacturaDeVentaHelper::rechazar('La venta tiene una emisión pendiente de verificar con otro emisor. Consultá ese comprobante antes de emitir otro.');
            }
            foreach (['afip_tipo_comprobante_id', 'afip_fecha_emision', 'facturar_importe_personalizado', 'forma_de_pago'] as $campo) {
                $coincide = (string) $pendiente->{$campo} === (string) $data[$campo];
                if ($campo === 'facturar_importe_personalizado' && is_numeric($pendiente->{$campo}) && is_numeric($data[$campo])) {
                    $coincide = abs((float) $pendiente->{$campo} - (float) $data[$campo]) < 0.01;
                }
                if (!$coincide) {
                    FacturaDeVentaHelper::rechazar('La venta tiene un intento pendiente con otros datos fiscales. Consultá el comprobante anterior antes de cambiar el tipo, la fecha o el importe.');
                }
            }
            if ($pendiente->imp_total_enviado !== null && abs((float) $pendiente->imp_total_enviado - $preparada['importe']) > 0.01) {
                FacturaDeVentaHelper::rechazar('El importe de la venta cambió y hay un intento pendiente en ARCA. Consultá el comprobante anterior antes de volver a facturar.');
            }
            // El documento del receptor sale de la foto del intento si fue a un tercero (sin tercero, get_doc_client).
            $documento = InvoiceRecipientHelper::document_for($pendiente, $sale);
            if ((string) $pendiente->cuit_cliente !== (string) $documento['doc_client'] || $pendiente->iva_negocio !== $afip_information->iva_condition->name) {
                FacturaDeVentaHelper::rechazar('Los datos fiscales cambiaron desde el intento pendiente. Revisá ese comprobante antes de volver a emitir.');
            }
            $this->fijar_contexto_fiscal($pendiente, $preparada);
            return $this->contactar_arca($pendiente, $sale, true);
        }

        if ($sale->is_consolidacion_facturacion) {
            if ($facturar_importe_personalizado !== null) {
                self::rechazar_consolidada('La factura consolidada debe emitirse por el total de la venta.');
            }
            self::validar_total_consolidado($sale, (int) $data['afip_information_id'], (int) $data['afip_tipo_comprobante_id']);
        }

		$campos_ticket = [
            'cuit_negocio'      				=> $afip_information->cuit,
            'iva_negocio'       				=> $afip_information->iva_condition->name,
            'punto_venta'       				=> $afip_information->punto_venta,

            'iva_cliente'       				=> !is_null($sale->client) && !is_null($sale->client->iva_condition) ? $sale->client->iva_condition->name : '',
            'cuit_cliente'                  => AfipSolicitarCaeHelper::get_doc_client($sale)['doc_client'],
            'sale_id'           				=> $sale->id,
            'afip_information_id'       		=> $afip_information->id,
            'afip_tipo_comprobante_id'  		=> $afip_tipo_comprobante->id,
            'afip_fecha_emision'        		=> $afip_fecha_emision,
            'facturar_importe_personalizado'    => $facturar_importe_personalizado,
            'importe_personalizado_ivas_json'   => $this->normalizar_importe_personalizado_ivas($data, $facturar_importe_personalizado),
            'forma_de_pago'                     => $forma_de_pago,
            'permiso_existente'                 => $permiso_existente,
        ];
        // Nullable y compatible con una API que arranque antes de migrar: sin columna no se intenta
        // conciliar automáticamente un timeout; nunca se reutiliza request/response para otro propósito.
        if (Schema::hasColumn('afip_tickets', 'firma_datos_fiscales')) {
            $campos_ticket['firma_datos_fiscales'] = $preparada['firma_contenido'];
        }
        // Facturar a terceros: el ticket guarda la foto del receptor (pisa iva_cliente y cuit_cliente del cliente).
        // Sin tercero $campos_ticket queda exactamente como siempre.
        if (!is_null($preparada['tercero'] ?? null)) {
            $campos_ticket = array_merge($campos_ticket, InvoiceRecipientHelper::snapshot_from_third_party($preparada['tercero']));
            BillingThirdPartyHelper::touch_last_used($preparada['tercero']);
        }
        $afip_ticket = AfipTicket::create($campos_ticket);
        $this->fijar_contexto_fiscal($afip_ticket, $preparada);

        Log::info('Incoterms: '.$data['incoterms']);
        if ($data['incoterms']) {
            $sale->incoterms = $data['incoterms'];
            $sale->timestamps = false;
            $sale->save();
            Log::info('Se puso incoterms a sale: '.$sale->incoterms);
        }

            

        return $this->contactar_arca($afip_ticket, $sale, false);
	}

    private function fijar_contexto_fiscal($ticket, array $preparada): void
    {
        // Vale para emitir y conciliar: jamás recargar emisor/receptor después de comprobar su firma.
        FacturaDeVentaHelper::fijar_contexto($ticket, $preparada);
    }

    private function contactar_arca($ticket, $sale, bool $conciliar): array
    {
        // Verdadero si la excepción atrapada fue la falta del certificado de ARCA: en ese caso no se
        // envió nada a ARCA y el aviso tiene que decirlo (antes se informaba como «sin confirmar»).
        $sin_certificado = false;
        try {
            $transporte = app(TransporteDeFacturaHelper::class);
            if ($conciliar) {
                $transporte->conciliar($ticket);
            } else {
                $transporte->emitir($ticket);
            }
        } catch (\Throwable $e) {
            $sin_certificado = $e instanceof \App\Exceptions\CertificadoDeArcaFaltanteException;
            // No se revierte ni se borra evidencia de un pedido que pudo llegar a ARCA.
            Log::error('No se pudo confirmar la respuesta fiscal del ticket '.$ticket->id.': '.$e->getMessage());
        }
        $ticket = $ticket->fresh();
        $this->recalcular_ganancia_facturada($sale);
        if (IntentosDeFacturaFallidosHelper::tiene_cae($ticket)) {
            $aviso = TotalFacturadoDeVentaHelper::aviso($sale->fresh());
            return ['estado' => 'emitida', 'message' => 'Factura emitida y autorizada por ARCA.'.($aviso ? ' '.$aviso : ''),
                'afip_ticket_id' => $ticket->id, 'saldo_facturado_en_revision' => $aviso !== null];
        }
        if ($ticket->resultado === 'R') {
            if (!$ticket->afip_errors()->exists()) {
                AfipError::create([
                    'sale_id' => $sale->id, 'afip_ticket_id' => $ticket->id, 'code' => 0,
                    'message' => 'ARCA rechazó el comprobante. Revisá los datos de la factura antes de volver a emitir.',
                ]);
            }
            return ['estado' => 'rechazada', 'message' => 'ARCA rechazó el comprobante. Revisá los errores de facturación de la venta; no se confirmó una factura emitida.', 'afip_ticket_id' => $ticket->id];
        }
        if ($sin_certificado && !$conciliar) {
            // Sin certificado la excepción salió antes de la red (sólo al emitir: al conciliar un intento ya
            // numerado el envío original pudo llegar a ARCA y se conserva el texto genérico). Se mantiene el estado
            // `pendiente_verificacion` (lo leen listas cerradas del asistente IA) y se suma `motivo`.
            $ambiente = $ticket->afip_information && $ticket->afip_information->afip_ticket_production
                ? 'producción' : 'homologación';
            $mensaje_sin_certificado = 'No se envió nada a ARCA: este sistema no tiene cargado el certificado de ARCA para '
                .$ambiente.'. Avisá a soporte; podés volver a facturar la venta cuando esté cargado.';
            if (!$ticket->afip_errors()->exists()) {
                AfipError::create([
                    'sale_id' => $sale->id, 'afip_ticket_id' => $ticket->id, 'code' => 0,
                    'message' => $mensaje_sin_certificado,
                ]);
            }
            return ['estado' => 'pendiente_verificacion', 'motivo' => 'sin_certificado',
                'message' => $mensaje_sin_certificado, 'afip_ticket_id' => $ticket->id];
        }
        if (!$ticket->afip_errors()->exists()) {
            AfipError::create([
                'sale_id' => $sale->id, 'afip_ticket_id' => $ticket->id, 'code' => 0,
                'message' => 'La respuesta de ARCA no quedó confirmada. Consultá el intento guardado antes de emitir otro comprobante.',
            ]);
        }
        return ['estado' => 'pendiente_verificacion', 'message' => 'No se pudo confirmar la emisión ante ARCA. El intento quedó guardado para consultar su resultado antes de emitir otro comprobante.', 'afip_ticket_id' => $ticket->id];
    }

    /**
     * Recalcula `sales.ganancia` después de emitir el comprobante (misión saneo-ganancia-ventas,
     * 17/9/2026).
     *
     * 🔴 Sin esto, la fórmula nueva de `SaleHelper::set_sale_ganancia()` no cambiaría NADA en el
     * camino en vivo. La ganancia se calcula dentro de `SaleHelper::attachProperies()`, que corre
     * al guardar la venta — o sea SIEMPRE antes de que exista el comprobante: en
     * `SaleController::store()` la facturación va después (`set_total_a_facturar()` solo calcula
     * cuánto facturar), y el camino normal de facturar es un request aparte
     * (`SaleController::makeAfipTicket()`), a veces días más tarde. Medido así el 17/9/2026: la
     * venta se guardaba con IVA declarado 0 —correcto en ese instante— y ese número quedaba
     * congelado aunque después se facturara.
     *
     * Se recarga la venta de la base en vez de usar la instancia de arriba: entre medio
     * `AfipWsController` ya le escribió columnas propias (`total_facturado`, `incoterms`), y
     * guardar una instancia vieja las pisaría.
     *
     * Si la venta es una consolidación de facturación, el comprobante que se acaba de emitir es el
     * de TODAS las ventas que contiene: sus ganancias también quedan viejas, y se recalculan acá
     * (`IvaDeVentaHelper` les prorratea la parte que les toca).
     *
     * @param  \App\Models\Sale|null $sale Venta sobre la que se emitió el comprobante.
     * @return void
     */
    private function recalcular_ganancia_facturada($sale)
    {
        if (is_null($sale)) {
            return;
        }

        $venta = Sale::find($sale->id);

        if (is_null($venta)) {
            return;
        }

        SaleHelper::set_sale_ganancia($venta);

        if (!$venta->is_consolidacion_facturacion) {
            return;
        }

        $consolidadas = Sale::where('consolidacion_facturacion_id', $venta->id)->get();

        foreach ($consolidadas as $consolidada) {
            SaleHelper::set_sale_ganancia($consolidada);
        }
    }

    /**
     * Claves internas de alicuota que entiende `AfipImportesCalculator::default_ivas()`.
     *
     * 🔴 Son claves INTERNAS, no porcentajes: '10' significa 10,5 % y '2' significa 2,5 %.
     * Un cliente de la API que mande '10.5' o '2.5' esta mandando una clave INVALIDA y tiene
     * que recibir un 422, nunca un descarte silencioso (ver validar_filas_importe_personalizado).
     *
     * 🔴 La lista NO se escribe aca: sale de `AfipImportesResolver::alicuotas()`, que es la fuente
     * unica de la tabla de alicuotas. Este metodo sigue existiendo porque es el CONTRATO de API
     * con `empresa-spa` y el 422 cuelga de el: `['27','21','10','5','2','0']`, en ese orden.
     *
     * @return array
     */
    public static function keys_de_alicuota_validas()
    {
        return AfipImportesResolver::keys();
    }

    /**
     * Criterio UNICO de validacion y normalizacion del reparto por alicuota.
     *
     * 🔴 Por que vive en un solo lugar: antes `SaleController` validaba que la suma de TODAS
     * las filas del request diera el importe, y despues el normalizador DESCARTABA en silencio
     * las filas con clave desconocida o importe <= 0. Lo que quedaba guardado ya no sumaba, y el
     * calculador le encajaba toda la diferencia a la ultima fila del orden fijo — que es la
     * alicuota MAS BAJA viva. Con `[{'10.5', 90000}, {'0', 10000}]` sobre 100000, se guardaba
     * solo la fila del 0 %, y a ARCA le salia una factura de 100.000 con IVA CERO.
     * Ahora las dos capas llaman a este metodo y no pueden volver a divergir.
     *
     * Reglas: todo o nada. Cualquier fila con clave fuera de `keys_de_alicuota_validas()` o con
     * importe no positivo hace fallar la validacion entera, en vez de descartarse.
     *
     * Ademas fuerza el redondeo a 2 decimales de cada importe. `facturar_importe_personalizado`
     * es `decimal(30,2)` en base, pero el reparto viaja en un `longText`: sin esta cuantizacion,
     * una fila de 3 decimales dejaba `ImpTotal != facturar_importe_personalizado` y podia generar
     * un `BaseImp` NEGATIVO al absorber el descuadre.
     *
     * @param mixed $filas Valor crudo de `importe_personalizado_ivas` (puede ser null o cualquier cosa).
     * @return array ['error' => string|null, 'filas' => array] con los importes ya redondeados.
     */
    public static function validar_filas_importe_personalizado($filas)
    {
        // Sin reparto no hay nada que validar: el calculador liquida todo al 21 %, como siempre.
        if (is_null($filas) || !is_array($filas) || count($filas) == 0) {
            return ['error' => null, 'filas' => []];
        }

        /** @var array $keys_validas Claves internas de alicuota aceptadas. */
        $keys_validas = self::keys_de_alicuota_validas();
        /** @var array $normalizadas Filas ya validadas y redondeadas a 2 decimales. */
        $normalizadas = [];

        foreach ($filas as $fila) {

            if (!is_array($fila) || !isset($fila['key'])) {
                return [
                    'error' => 'El reparto por alicuota tiene una fila sin alicuota indicada.',
                    'filas' => [],
                ];
            }

            /** @var string $key Clave interna de la alicuota. */
            $key = (string) $fila['key'];

            if (!in_array($key, $keys_validas, true)) {
                return [
                    'error' => 'La alicuota "'.$key.'" no es valida. Las alicuotas validas son: '.implode(', ', $keys_validas).'. Ojo: la clave 10 es 10,5 % y la clave 2 es 2,5 %.',
                    'filas' => [],
                ];
            }

            if (!isset($fila['importe']) || !is_numeric($fila['importe'])) {
                return [
                    'error' => 'La alicuota "'.$key.'" del reparto no tiene un importe valido.',
                    'filas' => [],
                ];
            }

            /** @var float $importe_fila Total de esa alicuota CON IVA, ya cuantizado a 2 decimales. */
            $importe_fila = round((float) $fila['importe'], 2);

            if ($importe_fila <= 0) {
                return [
                    'error' => 'La alicuota "'.$key.'" del reparto tiene un importe de '.$importe_fila.'. Sacala del reparto en vez de mandarla en cero.',
                    'filas' => [],
                ];
            }

            $normalizadas[] = [
                'key'     => $key,
                'importe' => $importe_fila,
            ];
        }

        return ['error' => null, 'filas' => $normalizadas];
    }

    /**
     * Normaliza el reparto por alicuota que viene del front para guardarlo en el ticket.
     *
     * Se guarda con `json_encode()` a mano (y se lee con `json_decode()` en
     * `AfipImportesCalculator`) para no tener que agregarle un cast a `App\Models\AfipTicket`.
     * `$guarded = []` hace que el mass-assign funcione igual.
     *
     * 🔴 NO descarta filas: usa el mismo criterio que `SaleController::makeAfipTicket()`
     * (`validar_filas_importe_personalizado()`), asi que lo que ya paso el 422 del controller
     * llega entero. Si igual llegara un reparto invalido — solo posible desde un llamador que
     * saltee el controller — se loguea como error y se guarda null, o sea que el importe entero
     * se liquida al 21 %. Es la caida CONSERVADORA: declara el maximo debito fiscal posible,
     * nunca menos.
     *
     * @param array $data Payload crudo de make_afip_ticket().
     * @param float|null $importe Importe personalizado ya normalizado (null si no hay).
     * @return string|null JSON con las filas validas, o null.
     */
    private function normalizar_importe_personalizado_ivas($data, $importe)
    {
        if (is_null($importe)) {
            return null;
        }

        if (!isset($data['importe_personalizado_ivas'])) {
            return null;
        }

        /** @var array $validacion Resultado del criterio unico de validacion. */
        $validacion = self::validar_filas_importe_personalizado($data['importe_personalizado_ivas']);

        if (!is_null($validacion['error'])) {
            Log::error(
                'MakeAfipTicket: llego un reparto por alicuota invalido que no paso por la validacion '.
                'del controller ('.$validacion['error'].'). Se ignora el reparto y el importe se '.
                'liquida entero al 21 %.'
            );

            return null;
        }

        if (count($validacion['filas']) == 0) {
            return null;
        }

        return json_encode(array_values($validacion['filas']));
    }

    /**
     * Tope en PESOS del importe personalizado: es el total que el propio AfipHelper
     * facturaria para esa venta SIN importe personalizado.
     *
     * Se recalcula en el momento y NO se lee `sales.total_a_facturar`: esa columna la
     * escribe `SaleHelper::set_total_a_facturar()` unicamente en `SaleController::store()`,
     * asi que queda vieja apenas se edita la venta, y queda en null si al crear la venta
     * no habia afip_information_id.
     *
     * `facturar_importe_personalizado` va en null a proposito: si se dejara seteado, el
     * tope seria el propio importe personalizado y la validacion pasaria siempre.
     *
     * El total ya viene en pesos: `AfipItemCalculator::get_article_price_raw()` cotiza
     * cada item cuando la venta esta en dolares.
     *
     * @param \App\Models\Sale $sale Venta sobre la que se va a facturar.
     * @param int $afip_information_id Configuracion fiscal elegida en el modal.
     * @param int $afip_tipo_comprobante_id Tipo de comprobante elegido en el modal.
     * Devuelve null cuando el tope NO se puede determinar (hoy: configuracion fiscal
     * inexistente). Con null, el llamador tiene que SALTEAR la validacion, no rechazar:
     * antes de este guard, un `ventas_afip_information_id` invalido reventaba con
     * "Trying to get property 'iva_condition' of non-object" — un 500 — en vez de dejar
     * seguir al flujo, que mas adelante falla con su propio error.
     *
     * @return float|null Total en pesos que se facturaria sin importe personalizado, o null.
     */
    public static function validar_total_consolidado(Sale $sale, int $afip_information_id, int $afip_tipo_comprobante_id): void
    {
        $tipo = AfipTipoComprobante::find($afip_tipo_comprobante_id);
        if (!$tipo || !AfipInformation::where('user_id', $sale->user_id)->find($afip_information_id)) {
            self::rechazar_consolidada('Elegí un punto de venta y un tipo de comprobante válidos.');
        }

        if ($tipo->codigo == 19) {
            // Factura E envía los importes en la moneda de venta y toma los renglones sin IVA.
            $total_fiscal = $sale->articles->concat($sale->services)->sum(function ($item) {
                return $item->pivot->price * $item->pivot->amount;
            });
            $cotizacion = 1;
        } else {
            $total_fiscal = self::get_tope_en_pesos($sale, $afip_information_id, $afip_tipo_comprobante_id);
            $cotizacion = $sale->moneda_id == 2 ? (float) $sale->valor_dolar : 1;
        }

        $total_esperado = round((float) $sale->total * $cotizacion, 2);
        if ($total_fiscal === null || $cotizacion <= 0 || round($total_fiscal, 2) !== $total_esperado) {
            self::rechazar_consolidada('El importe de la factura no coincide con el total de la venta consolidada. Revisá los ajustes de las ventas antes de facturar.');
        }
    }

    private static function rechazar_consolidada(string $mensaje): void
    {
        $error = ValidationException::withMessages(['message' => $mensaje]);
        $error->response = response()->json(['error' => true, 'message' => $mensaje], 422);
        throw $error;
    }

    public static function get_tope_en_pesos($sale, $afip_information_id, $afip_tipo_comprobante_id, $metodos_fiscales = null)
    {
        if (is_null(AfipInformation::find($afip_information_id))) {
            Log::warning(
                'MakeAfipTicket::get_tope_en_pesos: no existe la afip_information id='.$afip_information_id.'. '.
                'No se puede calcular el tope, se saltea la validacion del importe personalizado.'
            );

            return null;
        }

        $afip_ticket = new AfipTicket();
        $afip_ticket->afip_information_id = $afip_information_id;
        $afip_ticket->afip_tipo_comprobante_id = $afip_tipo_comprobante_id;
        $afip_ticket->facturar_importe_personalizado = null;
        $afip_ticket->sale = $sale;
        if ($metodos_fiscales !== null) {
            $afip_ticket->setRelation('metodos_fiscales_confirmados', $metodos_fiscales);
        }

        $afip_helper = new AfipHelper($afip_ticket, null, null, $sale->user);
        $importes = $afip_helper->getImportes();

        return (float) $importes['total'];
    }
}
