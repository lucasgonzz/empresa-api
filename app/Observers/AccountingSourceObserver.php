<?php

namespace App\Observers;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Illuminate\Support\Facades\Log;

/**
 * Observer de los documentos que generan asientos contables (mision contabilidad-nucleo, b1).
 *
 * Registrado en `AppServiceProvider` para Sale, AfipTicket, CurrentAcount, ProviderOrder,
 * ProviderOrderAfipTicket, Expense, Cheque, MovimientoCaja, MovimientoEntreCaja y DeliveryNote (solo la
 * muestra asienta). NO arma
 * asientos: solo deja una fila en la bandeja `accounting_events` (outbox transaccional), y solo si
 * el dueño tiene la extension `contabilidad`.
 *
 * REGLA DE COSTO CERO: todo lo que decide si encola se resuelve con los atributos YA cargados del
 * modelo y con el gate en memoria. Sin la extension, este observer no hace ninguna consulta ni
 * escritura. Un error contable nunca rompe la operacion (se registra y se sigue).
 */
class AccountingSourceObserver
{
    /**
     * Campos cuyo cambio puede alterar el asiento, por tabla. En `updated` solo se encola si cambio
     * alguno (`saldo` de las cuentas corrientes, por ejemplo, se reescribe en cadena y no cuenta).
     *
     * @var array
     */
    const RELEVANT_FIELDS = [
        'sales'                       => ['total', 'total_cost', 'client_id', 'created_at', 'terminada', 'to_check', 'checked', 'omitir_en_cuenta_corriente', 'save_current_acount', 'moneda_id', 'valor_dolar', 'is_consolidacion_facturacion', 'deleted_at'],
        'afip_tickets'                => ['resultado', 'importe_iva', 'afip_fecha_emision', 'sale_id', 'nota_credito_id', 'deleted_at'],
        'current_acounts'             => ['debe', 'haber', 'status', 'client_id', 'provider_id', 'created_at'],
        'provider_orders'             => ['total', 'moneda_id', 'created_at', 'generate_current_acount'],
        'provider_order_afip_tickets' => ['total_iva', 'total', 'percepcion_iva', 'percepcion_iibb', 'issued_at', 'provider_order_id'],
        'expenses'                    => ['amount', 'importe_iva', 'expense_concept_id', 'created_at', 'moneda_id'],
        'cheques'                     => ['estado_manual', 'cobrado_en', 'rechazado_en', 'caja_id', 'amount', 'tipo', 'endosado_a_provider_id', 'endosado_en_expense_id'],
        'movimiento_cajas'            => ['ingreso', 'egreso', 'caja_id', 'concepto_movimiento_caja_id', 'created_at'],
        'movimiento_entre_cajas'      => ['amount', 'from_caja_id', 'to_caja_id', 'created_at'],
        'delivery_notes'              => ['type', 'annulled_at', 'created_at'],
    ];

    /**
     * Conceptos de movimiento de caja que nacen de otro documento (venta, gasto, cobro, pago, entre
     * cajas y las compensaciones de eliminacion): la contabilidad los asienta desde el documento.
     *
     * @var array
     */
    const DERIVED_CASH_CONCEPTS = [1, 2, 3, 4, 5, 7, 8, 9, 10];

    /**
     * Estados de cuenta corriente que son DEUDA nacida de una venta o una compra.
     *
     * @var array
     */
    const DEBT_STATUSES = ['saldo_inicial', 'sin_pagar', 'pagandose', 'pagado'];

    /**
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return void
     */
    public function created($model)
    {
        $this->handle($model, 'created');
    }

    /**
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return void
     */
    public function updated($model)
    {
        $this->handle($model, 'updated');
    }

    /**
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return void
     */
    public function deleted($model)
    {
        $this->handle($model, 'deleted');
    }

    /**
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return void
     */
    public function restored($model)
    {
        $this->handle($model, 'restored');
    }

    /**
     * Decide si el cambio se encola y, si corresponde, lo anota.
     *
     * @param \Illuminate\Database\Eloquent\Model $model
     * @param string $reason  created | updated | deleted | restored
     * @return void
     */
    protected function handle($model, $reason)
    {
        try {
            $table = $model->getTable();

            if (!isset(self::RELEVANT_FIELDS[$table])) {
                return;
            }

            // Dueño conocido por los atributos ya cargados; si no, alcanza con que alguno tenga la extension.
            $owner_id = $model->getAttribute('user_id');

            if (is_null($owner_id) || $owner_id === '') {
                if (!AccountingGate::any_owner_enabled()) {
                    return;
                }
                $owner_id = null;
            } elseif (!AccountingGate::owner_enabled($owner_id)) {
                return;
            }

            if ($reason === 'updated' && !$model->wasChanged(self::RELEVANT_FIELDS[$table])) {
                return;
            }

            if ($this->is_derived($table, $model)) {
                return;
            }

            AccountingEventRecorder::record($table, $model->getKey(), $owner_id, $reason);
        } catch (\Throwable $e) {
            Log::warning('Contabilidad: el observer de '.get_class($model).' fallo y se ignora: '.$e->getMessage());
        }
    }

    /**
     * ¿El documento es un derivado que NO genera asiento propio? Mira solo atributos ya cargados.
     *
     * @param string $table
     * @param \Illuminate\Database\Eloquent\Model $model
     * @return bool
     */
    protected function is_derived($table, $model)
    {
        if ($table === 'current_acounts') {

            $status = (string) $model->getAttribute('status');

            if ($status === 'pago_for_commissioner') {
                return true;
            }

            // La deuda de una venta o de una compra la asienta el comprobante, no su cuenta corriente.
            $from_document = $model->getAttribute('sale_id') || $model->getAttribute('provider_order_id');

            return $from_document && in_array($status, self::DEBT_STATUSES, true);
        }

        // Remitos (a3a): solo la muestra genera asiento; la entrega la asienta su venta.
        if ($table === 'delivery_notes') {
            return $model->getAttribute('type') !== 'sample';
        }

        if ($table === 'movimiento_cajas') {

            if ($model->getAttribute('sale_id') || $model->getAttribute('expense_id') || $model->getAttribute('current_acount_id')) {
                return true;
            }

            return in_array((int) $model->getAttribute('concepto_movimiento_caja_id'), self::DERIVED_CASH_CONCEPTS, true);
        }

        return false;
    }
}
