<?php

namespace App\Http\Controllers\Helpers\fixed_assets;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Logica de negocio de bienes de uso (mision bienes-de-uso, d2): rubros, alta, edicion, borrado, listado a una
 * fecha, baja / venta y configuracion. Las cuotas y corridas viven en `FixedAssetDepreciationHelper`; el calculo,
 * en `FixedAssetDepreciationCalculator`. Los errores de validacion son `\DomainException` con el texto exacto que
 * ve el usuario (422); un bien o rubro ajeno es 404.
 */
class FixedAssetHelper
{
    /** Rubros por defecto: nombre => vida util sugerida (meses). */
    const DEFAULT_CATEGORIES = [
        'Inmuebles (edificios)'  => 600,
        'Rodados'                => 60,
        'Maquinarias y equipos'  => 120,
        'Muebles y útiles'       => 120,
        'Instalaciones'          => 120,
        'Equipos de computación' => 36,
    ];

    // ------------------------------------------------------------------------------------------
    // Rubros
    // ------------------------------------------------------------------------------------------

    /**
     * Rubros del dueño. El primer pedido de un dueño sin rubros siembra los seis por defecto (bajo candado).
     *
     * @param int $owner_id
     * @return array  Lista de rubros (arreglos) con sus cuentas si el dueño tiene contabilidad.
     */
    public static function categories($owner_id)
    {
        if (!FixedAssetCategory::where('user_id', $owner_id)->exists()) {

            DB::transaction(function () use ($owner_id) {

                DB::table('users')->where('id', $owner_id)->lockForUpdate()->first(['id']);

                if (FixedAssetCategory::where('user_id', $owner_id)->exists()) {
                    return;
                }

                foreach (self::DEFAULT_CATEGORIES as $name => $months) {
                    FixedAssetCategory::create(['user_id' => $owner_id, 'name' => $name, 'default_useful_life_months' => $months]);
                }
            });
        }

        $result = [];

        foreach (FixedAssetCategory::where('user_id', $owner_id)->orderBy('id')->get() as $category) {
            $result[] = self::category_to_array($owner_id, $category);
        }

        return $result;
    }

    /**
     * Rubro como arreglo, con sus cuentas propias si el dueño usa contabilidad.
     *
     * @param int $owner_id
     * @param \App\Models\FixedAssetCategory $category
     * @return array
     */
    public static function category_to_array($owner_id, $category)
    {
        $data = $category->toArray();

        if (AccountingGate::owner_enabled($owner_id)) {
            $data = array_merge($data, FixedAssetAccountsHelper::category_accounts($owner_id, $category->id));
        }

        return $data;
    }

    /**
     * Rubro del dueño o 404.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\FixedAssetCategory
     *
     * @throws \DomainException
     */
    public static function own_category($owner_id, $id)
    {
        $category = FixedAssetCategory::where('user_id', $owner_id)->where('id', (int) $id)->first();

        if (is_null($category)) {
            throw new \DomainException('No encontramos el rubro.', 404);
        }

        return $category;
    }

    /**
     * Alta de un rubro.
     *
     * @param int $owner_id
     * @param array $data  name, default_useful_life_months.
     * @return \App\Models\FixedAssetCategory
     */
    public static function store_category($owner_id, array $data)
    {
        $clean = self::validate_category($data);

        return FixedAssetCategory::create(array_merge($clean, ['user_id' => $owner_id]));
    }

    /**
     * Edicion de un rubro y de sus cuentas propias (si vienen).
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data
     * @return \App\Models\FixedAssetCategory
     */
    public static function update_category($owner_id, $id, array $data)
    {
        $category = self::own_category($owner_id, $id);
        $clean = self::validate_category($data);

        DB::transaction(function () use ($owner_id, $category, $clean, $data) {

            // Primero las cuentas: si alguna no sirve (422) no se cambia nada.
            FixedAssetAccountsHelper::set_category_accounts($owner_id, $category->id, $data);

            $category->fill($clean);
            $category->save();
        });

        return $category->fresh();
    }

    /**
     * Borra un rubro sin bienes.
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     */
    public static function destroy_category($owner_id, $id)
    {
        $category = self::own_category($owner_id, $id);

        if (FixedAsset::where('user_id', $owner_id)->where('fixed_asset_category_id', $category->id)->exists()) {
            throw new \DomainException('El rubro tiene bienes cargados: no se puede borrar.', 422);
        }

        DB::transaction(function () use ($owner_id, $category) {

            DB::table('accounting_account_roles')
                ->where('user_id', $owner_id)
                ->where('reference_type', FixedAssetAccountsHelper::REFERENCE_TYPE)
                ->where('reference_id', $category->id)
                ->delete();

            $category->delete();
        });
    }

    /**
     * Valida y normaliza los datos de un rubro.
     *
     * @param array $data
     * @return array
     */
    protected static function validate_category(array $data)
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : '';

        if ($name === '') {
            throw new \DomainException('Poné el nombre del rubro.', 422);
        }

        $months = isset($data['default_useful_life_months']) ? $data['default_useful_life_months'] : 60;

        if (!self::is_whole_number_at_least($months, 1)) {
            throw new \DomainException('La vida útil tiene que ser de al menos 1 mes.', 422);
        }

        return ['name' => mb_substr($name, 0, 80), 'default_useful_life_months' => (int) $months];
    }

    // ------------------------------------------------------------------------------------------
    // Bienes
    // ------------------------------------------------------------------------------------------

    /**
     * ¿Es un numero entero mayor o igual a un minimo? (acepta texto numerico).
     *
     * @param mixed $value
     * @param int $min
     * @return bool
     */
    protected static function is_whole_number_at_least($value, $min)
    {
        return is_numeric($value) && floor((float) $value) == (float) $value && (float) $value >= $min;
    }

    /**
     * Bien del dueño o 404.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\FixedAsset
     *
     * @throws \DomainException
     */
    public static function own_asset($owner_id, $id)
    {
        $asset = FixedAsset::where('user_id', $owner_id)->where('id', (int) $id)->first();

        if (is_null($asset)) {
            throw new \DomainException('No encontramos el bien.', 404);
        }

        return $asset;
    }

    /**
     * Valida los datos de un bien (alta o edicion) con los textos del plan, en el orden del formulario.
     *
     * @param int $owner_id
     * @param array $data
     * @return array  Datos normalizados listos para guardar.
     *
     * @throws \DomainException  422 con el texto del primer error.
     */
    public static function validate_asset($owner_id, array $data)
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : '';

        if ($name === '') {
            throw new \DomainException('Poné el nombre del bien.', 422);
        }

        $category_id = isset($data['fixed_asset_category_id']) ? (int) $data['fixed_asset_category_id'] : 0;

        if ($category_id < 1 || !FixedAssetCategory::where('user_id', $owner_id)->where('id', $category_id)->exists()) {
            throw new \DomainException('Elegí el rubro.', 422);
        }

        $acquired_at = isset($data['acquired_at']) ? substr(trim((string) $data['acquired_at']), 0, 10) : '';

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $acquired_at) || !checkdate((int) substr($acquired_at, 5, 2), (int) substr($acquired_at, 8, 2), (int) substr($acquired_at, 0, 4))) {
            throw new \DomainException('Poné la fecha de alta.', 422);
        }

        $origin = isset($data['origin_value']) ? $data['origin_value'] : null;

        if (!is_numeric($origin) || (float) $origin <= 0) {
            throw new \DomainException('El valor de origen tiene que ser mayor a cero.', 422);
        }

        $life = isset($data['useful_life_months']) ? $data['useful_life_months'] : null;

        if (!self::is_whole_number_at_least($life, 1)) {
            throw new \DomainException('La vida útil tiene que ser de al menos 1 mes.', 422);
        }

        $residual = (isset($data['residual_value']) && $data['residual_value'] !== '') ? $data['residual_value'] : 0;

        if (!is_numeric($residual) || (float) $residual < 0 || (float) $residual >= (float) $origin) {
            throw new \DomainException('El valor residual tiene que ser menor al valor de origen.', 422);
        }

        $identification = isset($data['identification']) ? trim((string) $data['identification']) : '';
        $notes = isset($data['notes']) ? trim((string) $data['notes']) : '';

        return [
            'fixed_asset_category_id' => $category_id,
            'name'                    => mb_substr($name, 0, 120),
            'identification'          => $identification === '' ? null : mb_substr($identification, 0, 60),
            'acquired_at'             => $acquired_at,
            'origin_value'            => round((float) $origin, 2),
            'useful_life_months'      => (int) $life,
            'residual_value'          => round((float) $residual, 2),
            'notes'                   => $notes === '' ? null : $notes,
        ];
    }

    /**
     * Alta de un bien (no crea cuotas: las crea el comando).
     *
     * @param int $owner_id
     * @param array $data
     * @return \App\Models\FixedAsset
     */
    public static function store_asset($owner_id, array $data)
    {
        $clean = self::validate_asset($owner_id, $data);

        return FixedAsset::create(array_merge($clean, ['user_id' => $owner_id, 'method' => 'linear']));
    }

    /**
     * Mensaje del 422 cuando el bien tiene cuotas en un periodo cerrado.
     *
     * @param string $limit  'AAAA-MM'.
     * @return string
     */
    protected static function closed_message($limit)
    {
        return 'El bien tiene amortizaciones en períodos cerrados (hasta '.Carbon::createFromFormat('Y-m-d', $limit.'-01')->format('m/Y').'): solo se pueden cambiar el nombre, la identificación y las notas.';
    }

    /**
     * Verifica que ninguna cuota del bien caiga en un periodo cerrado.
     *
     * @param int $owner_id
     * @param int $asset_id
     * @return void
     *
     * @throws \DomainException  422 con el texto exacto.
     */
    protected static function assert_not_closed($owner_id, $asset_id)
    {
        $limit = FixedAssetDepreciationHelper::closed_limit_period($owner_id);

        if (!is_null($limit) && DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset_id)->where('period', '<=', $limit)->exists()) {
            throw new \DomainException(self::closed_message($limit), 422);
        }
    }

    /**
     * Edicion de un bien. Los datos economicos recalculan las cuotas y re-sincronizan los asientos; con cuotas en
     * un periodo cerrado solo se pueden cambiar nombre, identificacion y notas.
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data
     * @return \App\Models\FixedAsset
     */
    public static function update_asset($owner_id, $id, array $data)
    {
        $asset = self::own_asset($owner_id, $id);
        $clean = self::validate_asset($owner_id, $data);

        $economic = ['fixed_asset_category_id', 'acquired_at', 'origin_value', 'useful_life_months', 'residual_value'];
        $changed = false;

        foreach ($economic as $field) {

            $before = $asset->{$field};
            $after = $clean[$field];

            if ($field === 'acquired_at') {
                $same = substr((string) $before, 0, 10) === $after;
            } elseif (in_array($field, ['origin_value', 'residual_value'], true)) {
                $same = abs((float) $before - (float) $after) < 0.005;
            } else {
                $same = (int) $before === (int) $after;
            }

            if (!$same) {
                $changed = true;
            }
        }

        $run_ids = [];

        DB::transaction(function () use ($owner_id, $asset, $clean, $changed, &$run_ids) {

            if ($changed) {
                self::assert_not_closed($owner_id, $asset->id);
            }

            $asset->fill($clean);
            $asset->save();

            if ($changed) {
                $run_ids = FixedAssetDepreciationHelper::recalculate($owner_id, $asset->id);

                // Si ya estaba dado de baja, el asiento de la baja cambia con el valor de origen.
                if (!empty($asset->disposed_at)) {
                    FixedAssetDepreciationHelper::notify_disposal($owner_id, $asset->id);
                }
            }
        });

        FixedAssetDepreciationHelper::notify_runs($owner_id, $run_ids);

        return $asset->fresh();
    }

    /**
     * Borra un bien con sus cuotas (si ninguna cae en un periodo cerrado). Las corridas que tocaba quedan
     * re-sincronizadas por el motor (contraasiento).
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     */
    public static function destroy_asset($owner_id, $id)
    {
        $asset = self::own_asset($owner_id, $id);

        $run_ids = [];

        DB::transaction(function () use ($owner_id, $asset, &$run_ids) {

            self::assert_not_closed($owner_id, $asset->id);

            foreach (DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->pluck('fixed_asset_depreciation_run_id')->all() as $run_id) {
                $run_ids[(int) $run_id] = (int) $run_id;
            }

            DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->delete();

            if (!empty($asset->disposed_at)) {
                FixedAssetDepreciationHelper::notify_disposal($owner_id, $asset->id);
            }

            $asset->delete();
        });

        FixedAssetDepreciationHelper::notify_runs($owner_id, $run_ids);
    }

    /**
     * Detalle de un bien con sus cuotas registradas.
     *
     * @param int $owner_id
     * @param int $id
     * @return array  ['asset' => FixedAsset, 'depreciations' => [[period, amount]]].
     */
    public static function depreciations_of($owner_id, $id)
    {
        $asset = self::own_asset($owner_id, $id);

        $rows = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->orderBy('period')->get(['period', 'amount']);

        $list = [];

        foreach ($rows as $row) {
            $list[] = ['period' => $row->period, 'amount' => (float) $row->amount];
        }

        return $list;
    }

    // ------------------------------------------------------------------------------------------
    // Listado a una fecha
    // ------------------------------------------------------------------------------------------

    /**
     * Listado de bienes con su valor residual contable a una fecha.
     *
     * @param int $owner_id
     * @param string|null $date  'Y-m-d' (por defecto hoy).
     * @param string|null $status  'active' (por defecto) | 'disposed' | 'all'.
     * @param int|null $category_id
     * @return array  ['models' => [...], 'totals' => [...], 'date' => 'Y-m-d', 'amortize_until' => 'AAAA-MM'].
     */
    public static function listing($owner_id, $date = null, $status = null, $category_id = null)
    {
        $date = (!empty($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $date)) ? substr((string) $date, 0, 10) : Carbon::now()->format('Y-m-d');
        $period = substr($date, 0, 7);

        // Hasta que mes se puede registrar: el de la fecha pedida, sin pasar del ultimo mes amortizable (el anterior al
        // actual). El aviso de "sin registrar" se mide contra este tope y no contra el mes de la fecha.
        $register_cap = min($period, FixedAssetDepreciationHelper::last_allowed_period());
        $status = in_array($status, ['disposed', 'all'], true) ? $status : 'active';

        $query = DB::table('fixed_assets')->where('user_id', $owner_id)->where('acquired_at', '<=', $date);

        if (!empty($category_id)) {
            $query->where('fixed_asset_category_id', (int) $category_id);
        }

        if ($status === 'active') {
            $query->where(function ($sub) use ($date) {
                $sub->whereNull('disposed_at')->orWhere('disposed_at', '>', $date);
            });
        } elseif ($status === 'disposed') {
            $query->whereNotNull('disposed_at')->where('disposed_at', '<=', $date);
        }

        $assets = $query->orderBy('acquired_at')->orderBy('id')->get();

        $registered = DB::table('fixed_asset_depreciations')
            ->where('user_id', $owner_id)
            ->where('period', '<=', $period)
            ->groupBy('fixed_asset_id')
            ->selectRaw('fixed_asset_id, SUM(amount) as total, MAX(period) as last_period')
            ->get()
            ->keyBy('fixed_asset_id');

        $names = FixedAssetCategory::where('user_id', $owner_id)->pluck('name', 'id')->all();

        $models = [];
        $totals = ['origin_value' => 0.0, 'accumulated' => 0.0, 'book_value' => 0.0];

        foreach ($assets as $asset) {

            $accumulated = FixedAssetDepreciationCalculator::accumulated_until($asset, $period);
            $reg = isset($registered[$asset->id]) ? $registered[$asset->id] : null;
            $registered_total = is_null($reg) ? 0.0 : round((float) $reg->total, 2);
            // Lo registrable hasta el tope (las cuotas nunca pasan del ultimo mes amortizable, asi que lo registrado
            // hasta el mes de la fecha es lo registrado hasta el tope).
            $registrable = FixedAssetDepreciationCalculator::accumulated_until($asset, $register_cap);
            $origin = round((float) $asset->origin_value, 2);
            $book_value = round($origin - $accumulated, 2);

            $models[] = [
                'id'                      => (int) $asset->id,
                'name'                    => $asset->name,
                'identification'          => $asset->identification,
                'fixed_asset_category_id' => is_null($asset->fixed_asset_category_id) ? null : (int) $asset->fixed_asset_category_id,
                'category_name'           => isset($names[$asset->fixed_asset_category_id]) ? $names[$asset->fixed_asset_category_id] : null,
                'acquired_at'             => substr((string) $asset->acquired_at, 0, 10),
                'origin_value'            => $origin,
                'residual_value'          => round((float) $asset->residual_value, 2),
                'useful_life_months'      => (int) $asset->useful_life_months,
                'monthly_amount'          => FixedAssetDepreciationCalculator::monthly_amount($asset->origin_value, $asset->residual_value, $asset->useful_life_months),
                'accumulated'             => $accumulated,
                'book_value'              => $book_value,
                'registered_accumulated'  => $registered_total,
                'registered_until'        => is_null($reg) ? null : $reg->last_period,
                'pending'                 => $accumulated - $registered_total > 0.004,
                'pending_to_register'     => $registrable - $registered_total > 0.004,
                'disposed_at'             => empty($asset->disposed_at) ? null : substr((string) $asset->disposed_at, 0, 10),
                'disposal_type'           => $asset->disposal_type,
            ];

            $totals['origin_value'] += $origin;
            $totals['accumulated'] += $accumulated;
            $totals['book_value'] += $book_value;
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round($value, 2);
        }

        return ['models' => $models, 'totals' => $totals, 'date' => $date, 'amortize_until' => $register_cap];
    }

    // ------------------------------------------------------------------------------------------
    // Baja y venta
    // ------------------------------------------------------------------------------------------

    /**
     * Valida los datos de la baja o la vista previa.
     *
     * @param object $asset  El bien.
     * @param array $data  date, type, price.
     * @param bool $require_price  Si una venta exige precio (la vista previa lo tolera).
     * @return array  ['date', 'type', 'price'].
     *
     * @throws \DomainException
     */
    protected static function validate_disposal($asset, array $data, $require_price)
    {
        if (!empty($asset->disposed_at)) {
            throw new \DomainException('El bien ya está dado de baja.', 422);
        }

        $date = isset($data['date']) ? substr(trim((string) $data['date']), 0, 10) : '';

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new \DomainException('Poné la fecha de baja.', 422);
        }

        // Con fecha futura la vista previa (que corta en la fecha) y el asiento (que suma lo registrado) no coinciden.
        if ($date > Carbon::now()->format('Y-m-d')) {
            throw new \DomainException('La fecha de la baja no puede ser posterior a hoy', 422);
        }

        $acquired = substr((string) $asset->acquired_at, 0, 10);

        if ($date < $acquired) {
            throw new \DomainException('La fecha de baja no puede ser anterior a la fecha de alta ('.Carbon::parse($acquired)->format('d/m/Y').').', 422);
        }

        $type = isset($data['type']) ? (string) $data['type'] : '';

        if (!in_array($type, ['sale', 'write_off'], true)) {
            throw new \DomainException('Elegí si es una venta o una baja.', 422);
        }

        $price = null;

        if ($type === 'sale') {

            $raw = isset($data['price']) ? $data['price'] : null;

            if (is_null($raw) || $raw === '' || !is_numeric($raw) || (float) $raw < 0) {

                if ($require_price) {
                    throw new \DomainException('Poné el precio de venta.', 422);
                }

                $raw = 0;
            }

            $price = round((float) $raw, 2);
        }

        return ['date' => $date, 'type' => $type, 'price' => $price];
    }

    /**
     * Vista previa de la baja: lo amortizado, el valor de libro y el resultado (precio - valor de libro).
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data  date, type, price.
     * @return array  ['accumulated', 'book_value', 'result'].
     */
    public static function disposal_preview($owner_id, $id, array $data)
    {
        $asset = self::own_asset($owner_id, $id);
        $clean = self::validate_disposal($asset, $data, false);

        $copy = (object) [
            'acquired_at'        => substr((string) $asset->acquired_at, 0, 10),
            'origin_value'       => $asset->origin_value,
            'residual_value'     => $asset->residual_value,
            'useful_life_months' => $asset->useful_life_months,
            'disposed_at'        => $clean['date'],
        ];

        $accumulated = FixedAssetDepreciationCalculator::accumulated_until($copy, '9999-12');
        $book_value = round((float) $asset->origin_value - $accumulated, 2);
        $price = is_null($clean['price']) ? 0.0 : $clean['price'];

        return [
            'accumulated' => $accumulated,
            'book_value'  => $book_value,
            'result'      => round($price - $book_value, 2),
        ];
    }

    /**
     * Da de baja o vende un bien: pone al dia las cuotas hasta el mes anterior a la baja, borra las de ese mes en
     * adelante (si el comando ya las habia creado) y avisa al motor contable (la baja y las corridas tocadas).
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data  date, type, price, notes.
     * @return \App\Models\FixedAsset
     */
    public static function dispose($owner_id, $id, array $data)
    {
        $asset = self::own_asset($owner_id, $id);
        $run_ids = [];

        DB::transaction(function () use ($owner_id, $asset, $data, &$run_ids) {

            $locked = DB::table('fixed_assets')->where('id', $asset->id)->lockForUpdate()->first();
            $clean = self::validate_disposal($locked, $data, true);
            $notes = isset($data['notes']) ? trim((string) $data['notes']) : '';

            $asset->disposed_at = $clean['date'];
            $asset->disposal_type = $clean['type'];
            $asset->disposal_price = $clean['price'];
            $asset->disposal_notes = $notes === '' ? null : $notes;
            $asset->save();

            $disposal_period = substr($clean['date'], 0, 7);

            $later = DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->where('period', '>=', $disposal_period)->pluck('fixed_asset_depreciation_run_id')->all();

            foreach ($later as $run_id) {
                $run_ids[(int) $run_id] = (int) $run_id;
            }

            DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $asset->id)->where('period', '>=', $disposal_period)->delete();

            // Se ponen al dia las cuotas hasta el mes anterior a la baja (sin pasar del mes anterior al actual).
            $before = Carbon::createFromFormat('Y-m-d', $disposal_period.'-01')->subMonth()->format('Y-m');
            $until = min($before, FixedAssetDepreciationHelper::last_allowed_period());

            FixedAssetDepreciationHelper::depreciate_asset($owner_id, $asset->id, $until, FixedAssetDepreciationHelper::frequency($owner_id), $run_ids);
        });

        FixedAssetDepreciationHelper::notify_runs($owner_id, $run_ids);
        FixedAssetDepreciationHelper::notify_disposal($owner_id, $asset->id);

        return $asset->fresh();
    }

    /**
     * Anula la baja: el bien vuelve a estar vigente y el asiento de la baja se revierte. Las cuotas posteriores las
     * recrea el comando.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\FixedAsset
     */
    public static function undo_disposal($owner_id, $id)
    {
        $asset = self::own_asset($owner_id, $id);

        if (empty($asset->disposed_at)) {
            throw new \DomainException('El bien no está dado de baja.', 422);
        }

        $asset->disposed_at = null;
        $asset->disposal_type = null;
        $asset->disposal_price = null;
        $asset->disposal_notes = null;
        $asset->save();

        FixedAssetDepreciationHelper::notify_disposal($owner_id, $asset->id);

        return $asset->fresh();
    }

    // ------------------------------------------------------------------------------------------
    // Configuracion
    // ------------------------------------------------------------------------------------------

    /**
     * Cambia la frecuencia de los asientos de amortizacion (vale para las corridas que se creen despues).
     *
     * @param int $owner_id
     * @param string $frequency  'monthly' | 'annual'.
     * @return string
     */
    public static function set_frequency($owner_id, $frequency)
    {
        if (!in_array($frequency, ['monthly', 'annual'], true)) {
            throw new \DomainException('Elegí si los asientos son mensuales o anuales.', 422);
        }

        DB::table('users')->where('id', $owner_id)->update(['fixed_asset_entry_frequency' => $frequency]);

        return $frequency;
    }
}
