<?php

namespace App\Http\Controllers\Helpers\import_dispatches;

use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountRole;

/**
 * Cuentas contables de importaciones (mision importaciones-despachos, d3): los cinco roles nuevos y la cuenta por
 * defecto de cada uno, que nace la primera vez que se usa (sin seeder: sirve a los dueños que ya tienen contabilidad).
 *
 * Se usan roles PROPIOS (no `vat_input`, `vat_perceptions` ni `iibb_perceptions`) porque esos los consume el cuadre del
 * libro de IVA compras, que compara el mayor contra el libro por documento: un despacho no esta en el libro, asi que
 * asentarlo ahi lo haria "no cuadrar". La posicion de IVA suma los roles de importacion explicitamente.
 */
class ImportDispatchAccountsHelper
{
    /** Roles contables de importaciones. */
    const ROLES = [
        'goods_in_transit',
        'import_vat',
        'import_vat_perceptions',
        'income_tax_perceptions',
        'import_iibb_perceptions',
    ];

    /**
     * Por rol: [codigo preferido, nombre, codigo del padre].
     *
     * @var array
     */
    const DEFINITIONS = [
        'goods_in_transit'        => ['1.1.06.02', 'Mercadería en tránsito (importaciones)', '1.1.06'],
        'import_vat'              => ['1.1.05.05', 'IVA crédito fiscal de importación', '1.1.05'],
        'import_vat_perceptions'  => ['1.1.05.06', 'Percepciones de IVA en aduana', '1.1.05'],
        'income_tax_perceptions'  => ['1.1.05.07', 'Percepciones de Ganancias sufridas', '1.1.05'],
        'import_iibb_perceptions' => ['1.1.05.08', 'Percepciones de IIBB en aduana', '1.1.05'],
    ];

    /**
     * Crea la cuenta por defecto de un rol (y su fila de rol general) y devuelve su id. Se llama desde
     * `ChartOfAccountsHelper::account_for` cuando el rol todavia no tiene cuenta.
     *
     * @param int $owner_id
     * @param string $role  Uno de ROLES.
     * @return int  Id de la cuenta.
     */
    public static function create_default_account($owner_id, $role)
    {
        // Las cuentas por codigo necesitan el plan sembrado.
        if (!AccountingAccount::where('user_id', $owner_id)->where('code', '1.1.06')->exists()) {
            ChartOfAccountsHelper::seed_if_missing($owner_id);
        }

        $definition = self::DEFINITIONS[$role];

        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', $definition[2])->first();

        $account = AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => self::free_code($owner_id, $definition[0], $definition[2]),
            'name'        => $definition[1],
            'type'        => 'asset',
            'parent_id'   => is_null($parent) ? null : $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => $role,
            'accounting_account_id' => $account->id,
        ]);

        ChartOfAccountsHelper::forget_memo();

        return (int) $account->id;
    }

    /**
     * Id de la cuenta de un rol SIN crearla: null si todavia no existe. Lo usa la posicion de IVA para no darle cuentas
     * ni consultas de saldo a un dueño sin importaciones.
     *
     * @param int $owner_id
     * @param string $role  Uno de ROLES.
     * @return int|null
     */
    public static function existing_account_id($owner_id, $role)
    {
        $row = AccountingAccountRole::where('user_id', $owner_id)
            ->where('role', $role)
            ->whereNull('reference_type')
            ->first();

        return is_null($row) ? null : (int) $row->accounting_account_id;
    }

    /**
     * Codigo libre bajo un padre: el preferido si esta libre; si no, "<padre>.NN" con NN = mayor sufijo + 1.
     *
     * @param int $owner_id
     * @param string $preferred
     * @param string $parent_code
     * @return string
     */
    protected static function free_code($owner_id, $preferred, $parent_code)
    {
        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', $parent_code.'.%')->pluck('code')->all();

        if (!in_array($preferred, $codes, true)) {
            return $preferred;
        }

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
