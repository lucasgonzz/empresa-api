<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountRole;

/**
 * Cuenta contable de las mermas de las transferencias entre unidades (mision transferencias-entre-unidades, c2).
 *
 * "Mermas de mercaderia" no esta en el plan base: nace la primera vez que una merma la necesita, como gasto bajo 5.2, con
 * el rol `transfer_shrinkage`. Mismo patron que `FixedAssetAccountsHelper` (sin tocar `ChartOfAccountsHelper`).
 */
class UnitTransferAccountsHelper
{
    /** Rol contable de la cuenta de mermas. */
    const ROLE = 'transfer_shrinkage';

    /** Nombre de la cuenta. */
    const ACCOUNT_NAME = 'Mermas de mercadería';

    /**
     * Garantiza que el dueño tenga la cuenta de mermas (y su rol) y devuelve su id. Se puede llamar muchas veces: crea una sola.
     *
     * @param int $owner_id
     * @return int  Id de la cuenta.
     */
    public static function ensure_shrinkage_account($owner_id)
    {
        $role = AccountingAccountRole::where('user_id', $owner_id)->where('role', self::ROLE)->whereNull('reference_type')->first();

        if (!is_null($role)) {
            return (int) $role->accounting_account_id;
        }

        // Las cuentas por codigo necesitan el plan sembrado.
        if (!AccountingAccount::where('user_id', $owner_id)->where('code', '5.2')->exists()) {
            ChartOfAccountsHelper::seed_if_missing($owner_id);
        }

        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', '5.2')->first();

        $account = AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => self::free_code($owner_id, '5.2'),
            'name'        => self::ACCOUNT_NAME,
            'type'        => 'expense',
            'parent_id'   => is_null($parent) ? null : $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => self::ROLE,
            'accounting_account_id' => $account->id,
        ]);

        // El mapa de roles esta en memoria: se descarta para que el generador vea la cuenta nueva.
        ChartOfAccountsHelper::forget_memo();

        return (int) $account->id;
    }

    /**
     * Primer codigo "<padre>.NN" libre bajo un padre (NN = mayor sufijo + 1).
     *
     * @param int $owner_id
     * @param string $parent_code
     * @return string
     */
    protected static function free_code($owner_id, $parent_code)
    {
        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', $parent_code.'.%')->pluck('code')->all();

        $prefix = $parent_code.'.';
        $max = 0;

        foreach ($codes as $code) {

            $suffix = substr($code, strlen($prefix));

            if (ctype_digit($suffix) && (int) $suffix > $max) {
                $max = (int) $suffix;
            }
        }

        do {
            $max++;
            $candidate = $prefix.str_pad((string) $max, 2, '0', STR_PAD_LEFT);
        } while (in_array($candidate, $codes, true));

        return $candidate;
    }
}
