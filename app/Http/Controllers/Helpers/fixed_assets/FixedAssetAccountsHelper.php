<?php

namespace App\Http\Controllers\Helpers\fixed_assets;

use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountRole;

/**
 * Cuentas contables de bienes de uso (mision bienes-de-uso, d2): los cinco roles nuevos, la cuenta por defecto
 * de cada uno (que nace la primera vez que se usa, como `samples`) y las cuentas propias de cada rubro.
 *
 * Rol `fixed_assets` -> la cuenta `1.2.01 Bienes de uso` que trae el plan base (se le agrega el rol).
 * Un rubro puede tener sus propias cuentas: filas de rol con referencia `('fixed_asset_category', rubro_id)`;
 * si no las tiene, `ChartOfAccountsHelper::account_for` cae al rol general.
 */
class FixedAssetAccountsHelper
{
    /** Roles contables de bienes de uso. */
    const ROLES = [
        'fixed_assets',
        'accumulated_depreciation',
        'depreciation_expense',
        'fixed_asset_disposal_result',
        'fixed_asset_sale_receivable',
    ];

    /** Tipo de referencia de las cuentas por rubro. */
    const REFERENCE_TYPE = 'fixed_asset_category';

    /** Rol de cada cuenta que se elige en el rubro, segun la clave del cuerpo del pedido. */
    const ACCOUNT_KEYS = [
        'asset_account_id'       => 'fixed_assets',
        'accumulated_account_id' => 'accumulated_depreciation',
        'expense_account_id'     => 'depreciation_expense',
    ];

    /** Mensaje del 422 por una cuenta que no sirve. */
    const MESSAGE_INVALID_ACCOUNT = 'Elegí una cuenta imputable del plan de cuentas.';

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
        if (!AccountingAccount::where('user_id', $owner_id)->where('code', '1.2')->exists()) {
            ChartOfAccountsHelper::seed_if_missing($owner_id);
        }

        if ($role === 'fixed_assets') {

            $account = AccountingAccount::where('user_id', $owner_id)->where('code', '1.2.01')->first();

            if (is_null($account)) {
                $account = self::create_account($owner_id, '1.2.01', 'Bienes de uso', 'asset', '1.2');
            }

        } elseif ($role === 'accumulated_depreciation') {
            $account = self::create_account($owner_id, self::free_code($owner_id, '1.2.02', '1.2'), 'Amortizaciones acumuladas de bienes de uso', 'asset', '1.2');
        } elseif ($role === 'depreciation_expense') {
            $account = self::create_account($owner_id, self::free_code($owner_id, null, '5.2'), 'Amortizaciones de bienes de uso', 'expense', '5.2');
        } elseif ($role === 'fixed_asset_disposal_result') {
            $account = self::create_account($owner_id, self::free_code_top_level($owner_id, '4', 3), 'Resultado por venta o baja de bienes de uso', 'income', '4');
        } else {
            $account = self::create_account($owner_id, self::free_code($owner_id, '1.1.07', '1.1'), 'Deudores por venta de bienes de uso', 'asset', '1.1');
        }

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => $role,
            'accounting_account_id' => $account->id,
        ]);

        ChartOfAccountsHelper::forget_memo();

        return (int) $account->id;
    }

    /**
     * Crea una cuenta imputable de sistema bajo un padre (por codigo).
     *
     * @param int $owner_id
     * @param string $code
     * @param string $name
     * @param string $type
     * @param string $parent_code
     * @return \App\Models\AccountingAccount
     */
    protected static function create_account($owner_id, $code, $name, $type, $parent_code)
    {
        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', $parent_code)->first();

        return AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => $code,
            'name'        => $name,
            'type'        => $type,
            'parent_id'   => is_null($parent) ? null : $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);
    }

    /**
     * Codigo libre bajo un padre: el preferido si esta libre; si no, "<padre>.NN" con NN = mayor sufijo + 1.
     *
     * @param int $owner_id
     * @param string|null $preferred
     * @param string $parent_code
     * @return string
     */
    protected static function free_code($owner_id, $preferred, $parent_code)
    {
        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', $parent_code.'.%')->pluck('code')->all();

        if (!is_null($preferred) && !in_array($preferred, $codes, true)) {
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

    /**
     * Codigo "<raiz>.N" con el primer N libre desde un minimo (4.3, 4.4...).
     *
     * @param int $owner_id
     * @param string $root
     * @param int $from
     * @return string
     */
    protected static function free_code_top_level($owner_id, $root, $from)
    {
        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', $root.'.%')->pluck('code')->all();

        $number = $from;

        while (in_array($root.'.'.$number, $codes, true)) {
            $number++;
        }

        return $root.'.'.$number;
    }

    /**
     * Guarda las cuentas propias de un rubro. Las claves que vienen en `$input` se aplican (vacio = vuelve a la
     * cuenta general); las que no vienen no se tocan. Valida TODAS antes de escribir.
     *
     * @param int $owner_id
     * @param int $category_id
     * @param array $input  asset_account_id, accumulated_account_id, expense_account_id.
     * @return void
     *
     * @throws \DomainException  422 si una cuenta no es del dueño o no es imputable.
     */
    public static function set_category_accounts($owner_id, $category_id, array $input)
    {
        $changes = [];

        foreach (self::ACCOUNT_KEYS as $key => $role) {

            if (!array_key_exists($key, $input)) {
                continue;
            }

            if (empty($input[$key])) {
                $changes[$role] = null;
                continue;
            }

            $account = AccountingAccount::where('user_id', $owner_id)->where('id', (int) $input[$key])->first();

            if (is_null($account) || !(int) $account->is_postable || !(int) $account->is_active) {
                throw new \DomainException(self::MESSAGE_INVALID_ACCOUNT, 422);
            }

            $changes[$role] = $account;
        }

        foreach ($changes as $role => $account) {

            $query = AccountingAccountRole::where('user_id', $owner_id)
                ->where('role', $role)
                ->where('reference_type', self::REFERENCE_TYPE)
                ->where('reference_id', $category_id);

            if (is_null($account)) {
                $query->delete();
                continue;
            }

            $row = $query->first();

            if (is_null($row)) {
                AccountingAccountRole::create([
                    'user_id'               => $owner_id,
                    'role'                  => $role,
                    'reference_type'        => self::REFERENCE_TYPE,
                    'reference_id'          => $category_id,
                    'accounting_account_id' => $account->id,
                ]);
            } else {
                $row->accounting_account_id = $account->id;
                $row->save();
            }

            // La cuenta que un rol usa pasa a ser de sistema (no se borra), como en "A que cuenta va cada operacion".
            if (!(int) $account->is_system) {
                $account->is_system = 1;
                $account->save();
            }
        }

        ChartOfAccountsHelper::forget_memo();
    }

    /**
     * Cuentas propias de un rubro como [clave del cuerpo => id de cuenta o null].
     *
     * @param int $owner_id
     * @param int $category_id
     * @return array
     */
    public static function category_accounts($owner_id, $category_id)
    {
        $rows = AccountingAccountRole::where('user_id', $owner_id)
            ->where('reference_type', self::REFERENCE_TYPE)
            ->where('reference_id', $category_id)
            ->pluck('accounting_account_id', 'role')
            ->all();

        $result = [];

        foreach (self::ACCOUNT_KEYS as $key => $role) {
            $result[$key] = isset($rows[$role]) ? (int) $rows[$role] : null;
        }

        return $result;
    }
}
