<?php

namespace App\Http\Controllers\Helpers\fce;

use Carbon\Carbon;

/**
 * Reglas de calculo PURAS del seguimiento de FCE MiPyME (mision fce-mipyme): sin base de datos ni peticiones.
 * Es la unica fuente de los plazos (30 dias para aceptar, 7 de aviso) y de las cuentas de fechas, anulacion y alertas.
 * Todas las fechas viajan como 'Y-m-d'.
 */
class FceTrackingStatusResolver
{
    /** Dias corridos que tiene el comprador para aceptar o rechazar (pasado el plazo se acepta tacitamente). */
    const DIAS_PARA_ACEPTAR = 30;

    /** Ventana de aviso: vence hoy o dentro de este numero de dias. */
    const DIAS_DE_AVISO = 7;

    /** Diferencia tolerada entre el total de la factura y lo anulado por notas de credito. */
    const TOLERANCIA_DE_ANULACION = 0.01;

    /**
     * Lee el vencimiento de pago (`FchVtoPago`) del XML del pedido a ARCA, con o sin prefijo de namespace.
     *
     * @param string|null $request_xml  Contenido de `afip_tickets.request`.
     * @return string|null  'Y-m-d', o null si no esta o la fecha es imposible.
     */
    public static function read_payment_due_date($request_xml)
    {
        if (!is_string($request_xml) || $request_xml === '') {
            return null;
        }

        if (!preg_match('/FchVtoPago>(\d{8})</', $request_xml, $coincidencia)) {
            return null;
        }

        $anio = (int) substr($coincidencia[1], 0, 4);
        $mes = (int) substr($coincidencia[1], 4, 2);
        $dia = (int) substr($coincidencia[1], 6, 2);

        if (!checkdate($mes, $dia, $anio)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
    }

    /**
     * Ultimo dia del plazo de aceptacion: la emision mas 30 dias corridos.
     *
     * @param string $issue_date  'Y-m-d' de emision.
     * @return string  'Y-m-d'.
     */
    public static function acceptance_deadline($issue_date)
    {
        return Carbon::parse($issue_date)->startOfDay()->addDays(self::DIAS_PARA_ACEPTAR)->format('Y-m-d');
    }

    /**
     * Estado efectivo frente al comprador: lo registrado manda; si sigue pendiente y paso el plazo es 'tacit'.
     *
     * @param string $saved_status  'pending' | 'accepted' | 'rejected' (lo guardado).
     * @param string|null $acceptance_deadline  'Y-m-d'.
     * @param string $today  'Y-m-d'.
     * @return string  'pending' | 'accepted' | 'rejected' | 'tacit'.
     */
    public static function effective_acceptance($saved_status, $acceptance_deadline, $today)
    {
        if ($saved_status === 'pending' && !is_null($acceptance_deadline) && $today > $acceptance_deadline) {
            return 'tacit';
        }

        return $saved_status;
    }

    /**
     * ¿Las notas de credito autorizadas anulan la factura? (con tolerancia de un centavo).
     *
     * @param float|string $invoice_total
     * @param float|string $credit_notes_total
     * @return bool
     */
    public static function is_cancelled_by_credit_note($invoice_total, $credit_notes_total)
    {
        $notas = (float) $credit_notes_total;

        if ($notas <= 0) {
            return false;
        }

        return round((float) $invoice_total - $notas, 2) <= self::TOLERANCIA_DE_ANULACION;
    }

    /**
     * Dias hasta el vencimiento de pago (negativo si ya vencio).
     *
     * @param string $payment_due_date  'Y-m-d'.
     * @param string $today  'Y-m-d'.
     * @return int
     */
    public static function days_to_due($payment_due_date, $today)
    {
        return (int) Carbon::parse($today)->startOfDay()->diffInDays(Carbon::parse($payment_due_date)->startOfDay(), false);
    }

    /**
     * Alertas de una factura.
     *
     * @param array $fila  payment_due_date, acceptance_deadline, acceptance (efectivo), collection (efectivo),
     *                     cancelled_by_credit_note.
     * @param string $today  'Y-m-d'.
     * @return array  Subconjunto de: overdue, due_soon, acceptance_soon, rejected_without_credit_note.
     */
    public static function alerts($fila, $today)
    {
        if (!empty($fila['cancelled_by_credit_note'])) {
            return [];
        }

        $alertas = [];

        $limite = Carbon::parse($today)->addDays(self::DIAS_DE_AVISO)->format('Y-m-d');

        $sin_cobrar = $fila['collection'] !== 'collected';

        if ($sin_cobrar && !empty($fila['payment_due_date'])) {

            if ($fila['payment_due_date'] < $today) {
                $alertas[] = 'overdue';
            } elseif ($fila['payment_due_date'] <= $limite) {
                $alertas[] = 'due_soon';
            }
        }

        if ($sin_cobrar && $fila['acceptance'] === 'pending' && !empty($fila['acceptance_deadline'])
            && $fila['acceptance_deadline'] >= $today && $fila['acceptance_deadline'] <= $limite) {
            $alertas[] = 'acceptance_soon';
        }

        if ($fila['acceptance'] === 'rejected') {
            $alertas[] = 'rejected_without_credit_note';
        }

        return $alertas;
    }
}
