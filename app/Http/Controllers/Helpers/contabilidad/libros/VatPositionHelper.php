<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchAccountsHelper;
use Carbon\Carbon;

/**
 * Posicion de IVA mensual con arrastre (mision contabilidad-libros-cierre, b2).
 *
 * Una cadena de meses desde el de la activacion de la contabilidad hasta el pedido. Cada mes sale del mayor
 * (UNA SOLA FUENTE): debito fiscal = haber de IVA debito, notas de credito = debe de IVA debito, credito fiscal
 * = saldo de IVA credito y percepciones = saldo de percepciones de IVA. La unica excepcion son las retenciones de
 * IVA: el mayor no las separa por impuesto, asi que se toman de los certificados (`retenciones_origen`).
 *
 * Formula del F.2002: el saldo tecnico (debito menos notas de credito, menos credito, menos el saldo tecnico a
 * favor del mes anterior) da el IVA determinado o un nuevo saldo tecnico a favor; al determinado se le restan las
 * percepciones, las retenciones y el saldo de libre disponibilidad anterior, y da el saldo a pagar o un nuevo
 * saldo de libre disponibilidad. No genera ningun asiento de liquidacion.
 */
class VatPositionHelper
{
    /**
     * Posicion mes a mes hasta el mes pedido.
     *
     * @param int $owner_id
     * @param string $month  'AAAA-MM'.
     * @return array  models (un renglon por mes), retenciones_origen.
     */
    public static function position($owner_id, $month)
    {
        $settings = OpeningBalanceHelper::ensure_activated($owner_id);

        AccountingProcessor::process_pending($owner_id);

        list($requested_from, $unused) = VatSalesBookHelper::month_range($month);

        $first = Carbon::parse(substr((string) $settings->start_date, 0, 7).'-01')->startOfMonth();
        $last = Carbon::parse($requested_from)->startOfMonth();

        $vat_output = ChartOfAccountsHelper::account_for($owner_id, 'vat_output');
        $vat_input = ChartOfAccountsHelper::account_for($owner_id, 'vat_input');
        $vat_perceptions = ChartOfAccountsHelper::account_for($owner_id, 'vat_perceptions');

        // Importaciones (d3): el IVA y las percepciones de IVA de aduana viven en roles propios (no ensucian el cuadre del
        // libro de compras). Se leen SIN crear la cuenta: un dueño sin importaciones no gana cuentas ni consultas.
        $import_vat = ImportDispatchAccountsHelper::existing_account_id($owner_id, 'import_vat');
        $import_vat_perceptions = ImportDispatchAccountsHelper::existing_account_id($owner_id, 'import_vat_perceptions');

        $models = [];
        $technical_before = 0.0;
        $free_before = 0.0;
        $guard = 0;

        for ($cursor = $first->copy(); $cursor->lte($last) && $guard++ < 600; $cursor->addMonth()->startOfMonth()) {

            $from = $cursor->format('Y-m-d');
            $to = $cursor->copy()->endOfMonth()->format('Y-m-d');

            $balances = LedgerBalanceQuery::balances_by_account($owner_id, $from, $to);

            $debit_output = isset($balances[$vat_output]) ? $balances[$vat_output]['debit'] : 0.0;
            $credit_output = isset($balances[$vat_output]) ? $balances[$vat_output]['credit'] : 0.0;

            $row = self::month_row(
                substr($from, 0, 7),
                $credit_output,
                $debit_output,
                self::net($balances, $vat_input) + self::net($balances, $import_vat),
                self::net($balances, $vat_perceptions) + self::net($balances, $import_vat_perceptions),
                (float) ContabilidadRepository::retenciones_sufridas($owner_id, $from, $to)['iva'],
                $technical_before,
                $free_before
            );

            $technical_before = $row['tecnico_a_favor'];
            $free_before = $row['libre_a_favor'];

            $models[] = $row;
        }

        return ['models' => $models, 'retenciones_origen' => 'certificados'];
    }

    /**
     * Calcula un mes de la posicion.
     *
     * @param string $month  'AAAA-MM'.
     * @param float $output  Debito fiscal del mes.
     * @param float $credit_notes  Notas de credito del mes.
     * @param float $input  Credito fiscal del mes.
     * @param float $perceptions  Percepciones de IVA sufridas.
     * @param float $withholdings  Retenciones de IVA sufridas.
     * @param float $technical_before  Saldo tecnico a favor del mes anterior.
     * @param float $free_before  Saldo de libre disponibilidad del mes anterior.
     * @return array
     */
    protected static function month_row($month, $output, $credit_notes, $input, $perceptions, $withholdings, $technical_before, $free_before)
    {
        // Saldo tecnico: si es negativo queda a favor del contribuyente para el mes siguiente.
        $gross = round($output - $credit_notes - $input - $technical_before, 2);

        $technical_in_favor = $gross < 0 ? round(-$gross, 2) : 0.0;
        $determined = $gross < 0 ? 0.0 : $gross;

        // Saldo de libre disponibilidad: percepciones, retenciones y el saldo anterior se aplican al determinado.
        $balance = round($determined - $perceptions - $withholdings - $free_before, 2);

        $free_in_favor = $balance < 0 ? round(-$balance, 2) : 0.0;
        $to_pay = $balance < 0 ? 0.0 : $balance;

        return [
            'mes'              => $month,
            'debito_fiscal'    => round($output, 2),
            'notas_credito'    => round($credit_notes, 2),
            'credito_fiscal'   => round($input, 2),
            'tecnico_anterior' => round($technical_before, 2),
            'tecnico_a_favor'  => $technical_in_favor,
            'determinado'      => $determined,
            'percepciones'     => round($perceptions, 2),
            'retenciones'      => round($withholdings, 2),
            'libre_anterior'   => round($free_before, 2),
            'libre_a_favor'    => $free_in_favor,
            'a_pagar'          => $to_pay,
        ];
    }

    /**
     * Debe menos haber de una cuenta en los saldos de un mes.
     *
     * @param array $balances  De `LedgerBalanceQuery::balances_by_account`.
     * @param int $account_id
     * @return float
     */
    protected static function net(array $balances, $account_id)
    {
        return isset($balances[$account_id]) ? round($balances[$account_id]['debit'] - $balances[$account_id]['credit'], 2) : 0.0;
    }
}
