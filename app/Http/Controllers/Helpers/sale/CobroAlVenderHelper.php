<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\caja\CajaVisibilidadHelper;
use App\Http\Controllers\Helpers\caja\CajaSucursalHelper;
use App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper;
use App\Http\Controllers\Helpers\business_units\MultiempresaGate;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoAltaHelper;
use App\Http\Controllers\Helpers\currentAcount\CurrentAcountPagoMonedaHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Caja;
use App\Models\Client;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\PuntosReglaDeVenta;
use App\Models\Sale;
use App\Models\SistemaDePuntos;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Recibe un cobro inmediato y lo imputa al débito de la venta que se está creando. */
class CobroAlVenderHelper
{
    /**
     * Valida el cobro antes de escribir la venta.
     *
     * @param Request $request Datos de Vender.
     * @param int $owner_id Dueño del comercio que registra la venta.
     * @return array|null Cuerpo del 422 o null si puede continuar.
     */
    public static function validar(Request $request, int $owner_id): ?array
    {
        $raw_rows = $request->input('cobro_al_vender');
        if ($raw_rows === null || $raw_rows === []) {
            return null;
        }

        // Se puede cobrar al vender con un programa de puntos por medio de pago o, sin él, con la opción
        // del comercio "cobros por entregar en fecha de cobro" prendida.
        if (!self::programa_por_medio_activo($owner_id) && !CobrosPorEntregarHelper::activo($owner_id)) {
            return self::error('El cobro al vender requiere un programa activo que dé puntos según el medio de pago.');
        }

        if ($request->omitir_en_cuenta_corriente || !SaleHelper::get_save_current_acount_de_venta_nueva($request)
            || $request->to_check || $request->checked) {
            return self::error('El cobro al vender se puede registrar en una venta confirmada a cuenta corriente.');
        }

        $client_id = self::id_positivo($request->client_id);
        $client = $client_id ? Client::where('id', $client_id)->where('user_id', $owner_id)->first() : null;
        if (!$client) {
            return self::error('Elegí un cliente de este comercio para registrar el cobro al vender.');
        }

        if (UserHelper::hasExtencion('guardad_cuenta_corriente_despues_de_facturar')
            && !$client->pasar_ventas_a_la_cuenta_corriente_sin_esperar_a_facturar) {
            return self::error('Este cliente pasa a cuenta corriente después de facturar. Registrá el cobro desde su cuenta una vez facturada la venta.');
        }

        try {
            $rows = self::normalizar_filas($raw_rows, (int) $request->moneda_id);
            self::validar_importe($rows, $request->total);
            self::validar_cajas($rows, $owner_id);
        } catch (ValidationException $e) {
            return self::error($e->errors()['cobro_al_vender'][0]);
        }

        return null;
    }

    /**
     * Registra el haber dentro de la transacción de alta y devuelve sus datos para congelar la regla de puntos.
     *
     * @param Sale $sale Venta recién creada, con su débito ya registrado.
     * @param Request|object $request Datos de Vender o de un llamador interno de ventas.
     * @return array|null Pago y filas efectivas, o null si no hubo cobro inmediato.
     */
    public static function registrar(Sale $sale, $request): ?array
    {
        // Los seeders históricos llaman al alta con un stdClass sin campos de cobro.
        $raw_rows = $request instanceof Request ? $request->input('cobro_al_vender') : null;
        if ($raw_rows === null || $raw_rows === []) {
            return null;
        }

        $debit = self::debito_de_la_venta($sale);
        if (!$debit) {
            self::rechazar('La venta no tiene un débito en su cuenta corriente para imputar el cobro.');
        }

        // La regla de puntos congelada sólo existe (y sólo se exige) cuando hay programa por medio de pago.
        if (self::programa_por_medio_activo((int) $sale->user_id)
            && !PuntosReglaDeVenta::where('user_id', $sale->user_id)->where('sale_id', $sale->id)->exists()) {
            self::rechazar('No se pudo guardar la regla de puntos del cobro al vender.');
        }

        $rows = self::normalizar_filas($raw_rows, CotizacionDeVentaHelper::normalizar_moneda_id($sale->moneda_id));
        $amount = self::validar_importe($rows, min((float) $sale->total, (float) $debit->debe));
        self::validar_cajas($rows, (int) $sale->user_id, true);

        $to_pay = ['id' => $debit->id];
        [$currency_error, $rows] = CurrentAcountPagoMonedaHelper::validar_y_normalizar($debit->credit_account_id, $rows, $to_pay);
        if ($currency_error) {
            self::rechazar($currency_error);
        }

        $unit_id = MultiempresaGate::owner_enabled($sale->user_id)
            ? CuentaPorUnidadHelper::unidades_de_movimientos($sale->user_id, [$debit->id])[$debit->id] ?? null
            : null;

        // El ayudante de cuenta corriente toma sus candados y escribe caja y saldo en esta misma transacción.
        try {
            CajaSucursalHelper::validar_cajas_para_sucursal(array_column($rows, 'caja_id'), $sale->address_id);

            $payment = CurrentAcountPagoAltaHelper::registrar([
                'credit_account_id' => $debit->credit_account_id,
                'model_name' => 'client',
                'model_id' => $sale->client_id,
                'current_acount_payment_methods' => $rows,
                'haber' => $amount,
                'description' => 'Cobro al vender — Venta N° '.$sale->num,
                'is_provisorio' => false,
                'business_unit_id' => $unit_id,
                'current_date' => 1,
                'to_pay' => $to_pay,
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $first = reset($errors);
            self::rechazar($first[0] ?? 'No se pudo registrar el cobro al vender.');
        }

        // Marca explícita del pago: así edición, anulación y reintentos lo encuentran aunque no haya
        // programa de puntos. Sin la columna (deploy antes de migrar) no se escribe nada.
        if (CobrosPorEntregarHelper::hay_columna_de_cobro_al_vender()) {
            $payment->cobro_al_vender_sale_id = $sale->id;
            $payment->save();
        }

        return ['pago' => $payment, 'filas' => $rows];
    }

    /**
     * Indica si el comercio tiene un programa de puntos activo que filtra por medio de pago.
     *
     * @param int $owner_id Dueño del comercio.
     * @return bool
     */
    private static function programa_por_medio_activo(int $owner_id): bool
    {
        return PuntosConfigHelper::filtra_por_medio(PuntosConfigHelper::programa_activo($owner_id))
            && SistemaDePuntos::soporta_filtro_por_medio_de_pago();
    }

    /** Busca el cobro original mientras exista. El programa puede haberse apagado después de vender. */
    public static function cobro_vigente(Sale $sale): ?CurrentAcount
    {
        $payment_id = SistemaDePuntos::soporta_filtro_por_medio_de_pago()
            ? PuntosReglaDeVenta::where('user_id', $sale->user_id)->where('sale_id', $sale->id)->value('cobro_current_acount_id')
            : null;

        // Sin regla de puntos (comercio sin programa): se busca por la marca del pago.
        if (!$payment_id) {
            if (!CobrosPorEntregarHelper::hay_columna_de_cobro_al_vender()) {
                return null;
            }

            return CurrentAcount::where('cobro_al_vender_sale_id', $sale->id)->where('user_id', $sale->user_id)
                ->where('client_id', $sale->client_id)
                ->where('status', 'pago_from_client')->whereNotNull('haber')->lockForUpdate()->first();
        }

        return CurrentAcount::where('id', $payment_id)->where('user_id', $sale->user_id)
            ->where('status', 'pago_from_client')->whereNotNull('haber')->lockForUpdate()->first();
    }

    /** Una venta con dinero recibido solo puede seguir en la misma cuenta y sucursal. */
    public static function validar_edicion(Sale $sale, Request $request, $currency_id, $branch_id): void
    {
        $omit_account = $request->exists('omitir_en_cuenta_corriente')
            ? $request->omitir_en_cuenta_corriente
            : $sale->omitir_en_cuenta_corriente;

        if ((int) $request->client_id === (int) $sale->client_id
            && CotizacionDeVentaHelper::normalizar_moneda_id($currency_id) === CotizacionDeVentaHelper::normalizar_moneda_id($sale->moneda_id)
            && (int) $branch_id === (int) $sale->address_id
            && !$omit_account && $sale->save_current_acount && !$request->to_check && !$request->checked) {
            return;
        }

        if (self::cobro_vigente($sale)) {
            self::rechazar('Cancelá primero el cobro al vender desde la cuenta corriente para cambiar el cliente, la moneda, la sucursal o el modo de cuenta corriente.');
        }
    }

    /** Actualiza el mismo débito para conservar la imputación dirigida del cobro inmediato. */
    public static function actualizar_debito(Sale $sale, CurrentAcount $payment): void
    {
        if ((int) $payment->client_id !== (int) $sale->client_id || !SaleHelper::va_a_volver_a_la_cuenta_corriente($sale)) {
            self::rechazar('El cobro al vender tiene que quedar en su cuenta corriente original.');
        }

        if (round((float) $sale->total, 2) < round((float) $payment->haber, 2)) {
            self::rechazar('El total de la venta no puede quedar por debajo del cobro registrado al vender.');
        }

        $debit = self::debito_de_la_venta($sale);
        if (!$debit) {
            SaleHelper::create_current_acount($sale);
            $debit = self::debito_de_la_venta($sale);
        }

        if (!$debit || (int) $debit->credit_account_id !== (int) $payment->credit_account_id) {
            self::rechazar('No se pudo mantener el cobro al vender en su cuenta corriente original.');
        }

        $debit->fill([
            'debe' => $sale->total,
            'seller_id' => $sale->seller_id,
            'created_at' => $sale->created_at,
        ]);
        $debit->save();

        if (MultiempresaGate::owner_enabled($sale->user_id)) {
            $unit_id = CuentaPorUnidadHelper::unidades_de_movimientos($sale->user_id, [$debit->id])[$debit->id] ?? null;
            if ((int) $unit_id !== (int) $payment->business_unit_id) {
                self::rechazar('Cancelá primero el cobro al vender desde la cuenta corriente para cambiar la unidad de negocio.');
            }
        }

        if ((int) $payment->to_pay_id !== (int) $debit->id) {
            $payment->to_pay_id = $debit->id;
            $payment->save();
        }

        CurrentAcountHelper::check_saldos_y_pagos($debit->credit_account_id);
    }

    /** Lee el débito de la venta en la cuenta del cliente y de la moneda de la venta. */
    private static function debito_de_la_venta(Sale $sale): ?CurrentAcount
    {
        return CurrentAcount::where('sale_id', $sale->id)->where('client_id', $sale->client_id)
            ->whereNull('haber')->whereNotNull('debe')
            ->whereHas('credit_account', function ($query) use ($sale) {
                $query->where('user_id', $sale->user_id)->where('model_name', 'client')
                    ->where('model_id', $sale->client_id)
                    ->where('moneda_id', CotizacionDeVentaHelper::normalizar_moneda_id($sale->moneda_id));
            })
            ->lockForUpdate()->first();
    }

    /** Prepara los únicos campos permitidos en el cobro y fija la moneda de la venta. */
    private static function normalizar_filas($raw_rows, int $currency_id): array
    {
        if (!is_array($raw_rows) || array_values($raw_rows) !== $raw_rows) {
            self::rechazar('El cobro al vender debe incluir una lista de medios de pago.');
        }

        $rows = [];
        foreach ($raw_rows as $row) {
            if (!is_array($row)) {
                self::rechazar('Cada fila del cobro al vender debe incluir un medio de pago y un importe.');
            }

            $method_id = self::id_positivo($row['current_acount_payment_method_id'] ?? null);
            $method = $method_id ? CurrentAcountPaymentMethod::with('type')->find($method_id) : null;
            if (!$method) {
                self::rechazar('Elegí un medio de pago válido para el cobro al vender.');
            }

            // El formulario de cobro inmediato no carga cheques ni certificados de retención.
            $type = optional($method->type)->slug;
            if ($type === 'cheque' || $type === 'retencion') {
                self::rechazar('Cargá los datos del cheque o del certificado de retención desde la cuenta corriente.');
            }

            $raw_amount = $row['amount'] ?? null;
            if (!is_numeric($raw_amount) || !is_finite((float) $raw_amount) || round((float) $raw_amount, 2) <= 0) {
                self::rechazar('El importe de cada medio de pago debe ser mayor a cero.');
            }

            $raw_box_id = $row['caja_id'] ?? null;
            $box_id = self::id_positivo($raw_box_id);
            if (!in_array($raw_box_id, [null, '', 0, '0'], true) && !$box_id) {
                self::rechazar('Elegí una caja válida para el cobro al vender.');
            }

            $rows[] = [
                'current_acount_payment_method_id' => $method_id,
                'amount' => round((float) $raw_amount, 2),
                'caja_id' => $box_id,
                'moneda_id' => $currency_id ?: 1,
            ];
        }

        return $rows;
    }

    /** Comprueba que el importe redondeado no exceda el total que quedará registrado. */
    private static function validar_importe(array $rows, $total): float
    {
        $amount = round(array_sum(array_column($rows, 'amount')), 2);
        if (!is_numeric($total) || !is_finite((float) $total) || !is_finite($amount) || $amount > round((float) $total, 2)) {
            self::rechazar('El importe cobrado al vender no puede superar el total de la venta.');
        }

        return $amount;
    }

    /** Verifica permisos y moneda; al escribir, conserva el candado de la caja hasta el commit. */
    private static function validar_cajas(array $rows, int $owner_id, bool $lock = false): void
    {
        $ids = array_unique(array_filter(array_column($rows, 'caja_id')));
        if (!$ids) {
            return;
        }

        $query = Caja::where('user_id', $owner_id)->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $boxes = $query->get()->keyBy('id');
        $employee = UserHelper::user(false);
        foreach ($rows as $row) {
            if (!$row['caja_id']) {
                continue;
            }

            $box = $boxes->get($row['caja_id']);
            if (!$box || ($employee && !CajaVisibilidadHelper::opera_en_vender($box, $employee))) {
                self::rechazar('Elegí una caja de este comercio habilitada para tu usuario.');
            }
            if ((int) $box->abierta !== 1) {
                self::rechazar('Abrí la caja '.$box->name.' antes de registrar el cobro al vender.');
            }
            if ($box->moneda_id && (int) $box->moneda_id !== $row['moneda_id']) {
                self::rechazar('La caja debe estar en la misma moneda que la venta.');
            }
        }
    }

    /** Acepta un id positivo entero sin truncar decimales ni coercionar booleanos. */
    private static function id_positivo($value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /** Cuerpo de error para el 422 antes de escribir. */
    private static function error(string $message): array
    {
        return ['message' => $message, 'cobro_al_vender_invalido' => true];
    }

    /** Propaga el rechazo para revertir toda la transacción de la venta. */
    private static function rechazar(string $message): void
    {
        throw ValidationException::withMessages(['cobro_al_vender' => $message]);
    }
}
