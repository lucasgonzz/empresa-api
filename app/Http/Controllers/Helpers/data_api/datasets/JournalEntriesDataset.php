<?php

namespace App\Http\Controllers\Helpers\data_api\datasets;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Illuminate\Support\Facades\DB;

/**
 * Dataset `asientos` (requiere la extension `contabilidad`): una fila por linea de asiento contable, con los
 * datos de su asiento y de su cuenta. Incluye los asientos anulados y sus contraasientos (la suma neta da bien);
 * la columna `estado` los distingue.
 *
 * `journal_entry_lines` no guarda el dueño: se acota por `journal_entries.user_id`. La contabilidad se genera con
 * un retraso de hasta un minuto respecto de la operacion.
 */
class JournalEntriesDataset extends BaseDataset
{
    public function slug()
    {
        return 'asientos';
    }

    public function name()
    {
        return 'Asientos contables';
    }

    public function description()
    {
        return 'Una fila por línea de asiento contable (debe y haber) con su cuenta y el documento que lo originó. Incluye anulados y contraasientos. Requiere la extensión de contabilidad y se genera con hasta 1 minuto de demora.';
    }

    public function date_column()
    {
        return 'fecha';
    }

    public function required_extension()
    {
        return AccountingGate::SLUG;
    }

    public function columns()
    {
        return [
            $this->col('linea_id', 'entero', 'Identificador de la línea del asiento.'),
            $this->col('asiento_id', 'entero', 'Identificador del asiento.'),
            $this->col('numero', 'entero', 'Número del asiento.'),
            $this->col('fecha', 'fecha', 'Fecha del asiento.'),
            $this->col('descripcion', 'texto', 'Descripción del asiento.'),
            $this->col('estado', 'texto', 'active si está vigente, reversed si fue anulado.'),
            $this->col('manual', 'booleano', '1 si el asiento se cargó a mano, 0 si lo generó el sistema.'),
            $this->col('origen_tipo', 'texto', 'Tabla del documento que originó el asiento (sales, afip_tickets, expenses...).'),
            $this->col('origen_id', 'entero', 'Identificador del documento que originó el asiento.'),
            $this->col('cuenta_id', 'entero', 'Identificador de la cuenta contable.'),
            $this->col('cuenta_codigo', 'texto', 'Código de la cuenta contable.'),
            $this->col('cuenta_nombre', 'texto', 'Nombre de la cuenta contable.'),
            $this->col('cuenta_tipo', 'texto', 'Tipo de la cuenta (activo, pasivo, patrimonio, ingreso, egreso).'),
            $this->col('debe', 'importe', 'Importe al debe.'),
            $this->col('haber', 'importe', 'Importe al haber.'),
            $this->col('moneda_id', 'entero', 'Identificador de la moneda original de la línea.'),
            $this->col('cotizacion', 'cantidad', 'Cotización aplicada.'),
            $this->col('importe_moneda', 'importe', 'Importe en la moneda original.'),
            $this->col('detalle', 'texto', 'Detalle de la línea.'),
        ];
    }

    public function page($owner_id, array $filters, $cursor, $limit)
    {
        $owner_id = (int) $owner_id;

        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->leftJoin('accounting_accounts', function ($join) use ($owner_id) {
                $join->on('accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')->where('accounting_accounts.user_id', '=', $owner_id);
            })
            ->where('journal_entries.user_id', $owner_id)
            ->where('journal_entry_lines.id', '>', (int) $cursor);

        $this->apply_dates($query, 'journal_entries.date', $filters);

        $registros = $query->orderBy('journal_entry_lines.id')->limit($limit + 1)->get([
            'journal_entry_lines.id as id', 'journal_entries.id as asiento_id', 'journal_entries.num as numero',
            'journal_entries.date as fecha', 'journal_entries.description as descripcion', 'journal_entries.status as estado',
            'journal_entries.is_manual as manual', 'journal_entries.source_type as origen_tipo', 'journal_entries.source_id as origen_id',
            'journal_entry_lines.accounting_account_id as cuenta_id', 'accounting_accounts.code as cuenta_codigo',
            'accounting_accounts.name as cuenta_nombre', 'accounting_accounts.type as cuenta_tipo',
            'journal_entry_lines.debit as debe', 'journal_entry_lines.credit as haber', 'journal_entry_lines.currency_id as moneda_id',
            'journal_entry_lines.exchange_rate as cotizacion', 'journal_entry_lines.currency_amount as importe_moneda',
            'journal_entry_lines.detail as detalle',
        ])->all();

        list($incluidos, $siguiente) = $this->cut_by_id($registros, $limit);

        $filas = [];

        foreach ($incluidos as $r) {
            $filas[] = [
                'linea_id'       => $r->id,
                'asiento_id'     => $r->asiento_id,
                'numero'         => $r->numero,
                'fecha'          => $r->fecha,
                'descripcion'    => $r->descripcion,
                'estado'         => $r->estado,
                'manual'         => $r->manual,
                'origen_tipo'    => $r->origen_tipo,
                'origen_id'      => $r->origen_id,
                'cuenta_id'      => $r->cuenta_id,
                'cuenta_codigo'  => $r->cuenta_codigo,
                'cuenta_nombre'  => $r->cuenta_nombre,
                'cuenta_tipo'    => $r->cuenta_tipo,
                'debe'           => $this->number($r->debe),
                'haber'          => $this->number($r->haber),
                'moneda_id'      => $r->moneda_id,
                'cotizacion'     => $r->cotizacion,
                'importe_moneda' => $r->importe_moneda,
                'detalle'        => $r->detalle,
            ];
        }

        return ['rows' => $filas, 'next' => $siguiente];
    }
}
