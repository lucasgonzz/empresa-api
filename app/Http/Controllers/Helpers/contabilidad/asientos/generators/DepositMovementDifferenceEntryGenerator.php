<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos\generators;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferAccountsHelper;
use Illuminate\Support\Facades\DB;

/**
 * Asiento de una MERMA de una transferencia entre unidades (mision transferencias-entre-unidades, c2). Solo lectura.
 *
 * Solo la fila `kind = 'merma'` de la bitacora de diferencias asienta: Mermas de mercaderia (debe) contra Mercaderias
 * (haber) por cantidad x costo unitario del renglon, fechado el dia en que se registro la merma (la recepcion, o la
 * resolucion de un faltante). Cualquier otro tipo (faltante, devolucion, llego, sobrante) devuelve null: la mercaderia
 * sigue siendo del negocio y la contabilidad entre unidades es de c3.
 */
class DepositMovementDifferenceEntryGenerator
{
    /**
     * Arma lo que se espera asentar para la fila de la bitacora.
     *
     * @param int $owner_id
     * @param int $id  Id de `deposit_movement_differences`.
     * @param object $settings  Configuracion contable del dueño.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft|null  null = sin asiento.
     */
    public static function build($owner_id, $id, $settings)
    {
        $difference = DB::table('deposit_movement_differences')->where('id', $id)->first();

        if (is_null($difference) || (int) $difference->user_id !== (int) $owner_id || $difference->kind !== 'merma') {
            return null;
        }

        $date = PaymentRowsResolver::date_of($difference->created_at);

        // Antes del inicio de la contabilidad no se asienta (mismo criterio que la baja de bienes de uso).
        if (!empty($settings->start_date) && $date < substr((string) $settings->start_date, 0, 10)) {
            return null;
        }

        $amount = round((float) $difference->amount * (float) $difference->unit_cost, 2);

        if ($amount <= 0) {
            return null;
        }

        // La cuenta nace la primera vez que hace falta (y con ella su rol).
        UnitTransferAccountsHelper::ensure_shrinkage_account($owner_id);

        $draft = new EntryDraft($date, self::description($difference));

        $draft->add_line('transfer_shrinkage', $amount, 0);
        $draft->add_line('inventory', 0, $amount);

        return $draft;
    }

    /**
     * Leyenda del asiento: "Merma en transferencia N° {num}: {articulo} (lote {codigo})".
     *
     * @param object $difference
     * @return string
     */
    protected static function description($difference)
    {
        $movement = DB::table('deposit_movements')->where('id', $difference->deposit_movement_id)->first();
        $line = DB::table('deposit_movement_lines')->where('id', $difference->deposit_movement_line_id)->first();

        $text = 'Merma en transferencia N° '.(is_null($movement) ? $difference->deposit_movement_id : $movement->num);

        if (!is_null($line)) {

            $article = DB::table('articles')->where('id', $line->article_id)->value('name');
            $text .= ': '.$article;

            if (!empty($line->article_lot_id)) {
                $text .= ' (lote '.DB::table('article_lots')->where('id', $line->article_lot_id)->value('code').')';
            }
        }

        return $text;
    }
}
