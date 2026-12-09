<?php

namespace Tests\Feature\BienesDeUso;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetGate;
use App\Models\ExtencionEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Contabilidad\LibrosYCierreTestCase;

/**
 * Base de los tests de "Bienes de uso y amortizaciones" (mision bienes-de-uso, d2).
 *
 * Extiende `LibrosYCierreTestCase` (b2), que a su vez extiende `ContabilidadTestCase` (b1): de ahi salen el reloj
 * (`mover_reloj`), la activacion de la contabilidad, `procesar`, los empleados con permisos, las lecturas de
 * asientos y los ejercicios. Aca se suman la extension `bienes_de_uso`, los armadores de rubros y bienes por el
 * endpoint real y el comando de amortizacion.
 *
 * REGLAS DE ESTA BASE
 *  - Cada test crea lo que usa (rubros por el primer GET, bienes por POST, cuotas por el comando): nada supone
 *    residuos de la base. Los rubros y bienes de OTRO dueño, o las filas que ningun endpoint produce, se arman
 *    directo en la base dentro de la transaccion del test.
 *  - Los asientos NO se generan al guardar (los observers con `$afterCommit` no corren dentro de
 *    `DatabaseTransactions`): se disparan con `procesar()`. Se verifican leyendo la BASE.
 *  - Las cuentas se identifican por NOMBRE (`lineas_por_nombre`) porque los codigos de las cuentas que nacen la
 *    primera vez que se usan dependen de lo que ya haya en el plan (plan §2.1-8).
 *  - Las tablas se validan con una precondicion de esquema (`assert_esquema()`): los tests que miden que "algo no
 *    cambia" fallan en rojo por la ausencia de la funcionalidad y no pasan por vacio.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON de las respuestas).
 * Todas las rutas cuelgan de `api/fixed-assets`; los importes son numeros y las fechas 'Y-m-d' (los tests miran
 * los primeros 10 caracteres); los periodos son 'AAAA-MM'. Errores: 422 con `message`; 403 con `message`.
 *
 *  GET fixed-assets?date=AAAA-MM-DD&status=active|disposed|all&category_id=
 *    - `models`: bienes con `id`, `name`, `fixed_asset_category_id`, `acquired_at`, `origin_value`, `monthly_amount`,
 *      `accumulated` (teorica hasta el mes de la fecha inclusive), `book_value`, `registered_accumulated`,
 *      `registered_until` ('AAAA-MM' o null) y `pending` (bool). `totals`: {origin_value, accumulated, book_value}.
 *      Sin `status` se listan los vigentes (no dados de baja).
 *  POST fixed-assets  (name, identification, fixed_asset_category_id, acquired_at, origin_value,
 *      useful_life_months, residual_value, notes) -> 201 `model` (con `monthly_amount`).
 *  GET fixed-assets/{id} -> `model` con `depreciations` [{period, amount}].
 *  PUT fixed-assets/{id} (mismo cuerpo que el alta) -> 200 `model`. DELETE fixed-assets/{id} -> 200.
 *  GET fixed-assets/{id}/disposal-preview?date=&type=sale|write_off&price= -> `accumulated`, `book_value`, `result`
 *      (precio - valor de libro: negativo = perdida).
 *  POST fixed-assets/{id}/dispose (date, type, price, notes) -> 200 `model` (`disposed_at`, `disposal_type`,
 *      `disposal_price`, `disposal_notes`). POST fixed-assets/{id}/undo-disposal -> 200.
 *  POST fixed-assets/depreciate {period} -> 200 `created` (cuotas nuevas).
 *  GET|PUT fixed-assets/settings -> `model.frequency` ('monthly'|'annual').
 *  GET fixed-assets/categories -> `models` [{id, name, default_useful_life_months}]; POST (201) / PUT / DELETE
 *      categories/{id}. El PUT acepta ademas `asset_account_id`, `accumulated_account_id`, `expense_account_id`.
 *
 *  Comando `bienes-uso:amortizar {--periodo=AAAA-MM} {--user_id=}`: por cada dueño con la extension imprime
 *  `BIENES_USO_AMORTIZADOS owner=<id> periodo=<AAAA-MM> cuotas=<n>`; con un periodo del mes en curso o futuro sale
 *  con codigo distinto de 0 y el texto "Solo se puede amortizar hasta el mes anterior al actual (mm/aaaa).", donde
 *  mm/aaaa es el ULTIMO mes que se puede amortizar.
 *
 *  Tablas: `fixed_asset_categories`, `fixed_assets`, `fixed_asset_depreciation_runs` (user_id, period, entry_date,
 *  frequency), `fixed_asset_depreciations` (user_id, fixed_asset_id, fixed_asset_depreciation_run_id, period, amount).
 *  Asientos: `journal_entries.source_type` = 'fixed_asset_depreciation_runs' (source_id = id de la corrida) y
 *  'fixed_assets' (source_id = id del bien, la baja). Roles contables: `fixed_assets`, `accumulated_depreciation`,
 *  `depreciation_expense`, `fixed_asset_disposal_result`, `fixed_asset_sale_receivable`, con referencia
 *  ('fixed_asset_category', rubro_id) para los tres primeros. Compuerta: `FixedAssetGate::owner_enabled($owner)` con
 *  memo por proceso y `FixedAssetGate::forget()` (los tests la llaman al dar o quitar la extension).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class BienesDeUsoTestCase extends LibrosYCierreTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG_BIENES = 'bienes_de_uso';

    /** Nombres de las cuentas que nacen la primera vez que se usan (plan §2.1-8). */
    const CUENTA_BIENES = 'Bienes de uso';
    const CUENTA_AMORT_ACUMULADA = 'Amortizaciones acumuladas de bienes de uso';
    const CUENTA_AMORT_GASTO = 'Amortizaciones de bienes de uso';
    const CUENTA_RESULTADO = 'Resultado por venta o baja de bienes de uso';
    const CUENTA_DEUDORES = 'Deudores por venta de bienes de uso';

    /**
     * Salida de texto de la ultima corrida del comando de amortizacion.
     *
     * @var string
     */
    protected $salida_del_comando = '';

    // ------------------------------------------------------------------------------------------
    // Extension y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Descarta la lista memorizada de dueños con la extension, si la clase de la compuerta ya existe (contrato:
     * `FixedAssetGate::forget()`, igual que `AccountingGate::forget()`).
     *
     * @return void
     */
    protected function olvidar_el_gate_de_bienes()
    {
        if (class_exists(FixedAssetGate::class)) {
            FixedAssetGate::forget();
        }
    }

    /**
     * Le da la extension `bienes_de_uso` a un dueño (la crea en el catalogo si falta) y limpia la compuerta.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_bienes($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_BIENES)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_BIENES,
                'name' => 'Bienes de uso y amortizaciones',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);

        $this->olvidar_el_gate_de_bienes();
    }

    /**
     * Le saca la extension `bienes_de_uso` a un dueño (precondicion de los tests "sin extension") y limpia la
     * compuerta.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_bienes($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_BIENES)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }

        $this->olvidar_el_gate_de_bienes();
    }

    /**
     * Precondicion de esquema: las cuatro tablas de la funcionalidad existen. Los tests que miden "no se toca
     * nada" la llaman primero para fallar en rojo por la ausencia de la funcionalidad, no pasar por vacio.
     *
     * @return void
     */
    protected function assert_esquema()
    {
        foreach (['fixed_asset_categories', 'fixed_assets', 'fixed_asset_depreciation_runs', 'fixed_asset_depreciations'] as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), 'Falta la tabla '.$tabla.' (migraciones de bienes de uso).');
        }
    }

    /**
     * Activa la contabilidad el dia indicado (el primer ejercicio y la fecha de inicio de los asientos salen de
     * ahi), da la extension de bienes de uso y deja el reloj en `$hoy`.
     *
     * @param string $activacion  'Y-m-d' del dia de activacion.
     * @param string $hoy  'Y-m-d' en que queda el reloj despues.
     * @return void
     */
    protected function escenario_contable($activacion, $hoy)
    {
        $this->mover_reloj($activacion);

        $this->activar_contabilidad();

        $this->dar_extension_bienes();

        $this->mover_reloj($hoy);
    }

    // ------------------------------------------------------------------------------------------
    // Rubros y bienes por el endpoint real
    // ------------------------------------------------------------------------------------------

    /**
     * Id de un rubro del dueño por nombre (el primer GET siembra los seis rubros por defecto).
     *
     * @param string $nombre
     * @return int
     */
    protected function rubro_id($nombre = 'Maquinarias y equipos')
    {
        $respuesta = $this->getJson('api/fixed-assets/categories');

        $respuesta->assertStatus(200);

        foreach ($respuesta->json('models') as $rubro) {

            if ($rubro['name'] === $nombre) {
                return (int) $rubro['id'];
            }
        }

        $this->fail('No existe el rubro "'.$nombre.'".');
    }

    /**
     * Cuerpo del alta del "Freezer horizontal" del escenario base del plan (§6), con los cambios que pida el test.
     *
     * @param array $cambios  Claves a pisar.
     * @return array
     */
    protected function datos_de_bien($cambios = [])
    {
        $base = [
            'name'                    => 'Freezer horizontal',
            'identification'          => 'FZ-0001',
            'fixed_asset_category_id' => $this->rubro_id('Maquinarias y equipos'),
            'acquired_at'             => '2027-01-01',
            'origin_value'            => 1200000,
            'useful_life_months'      => 60,
            'residual_value'          => 0,
            'notes'                   => null,
        ];

        return array_merge($base, $cambios);
    }

    /**
     * Da de alta un bien por el endpoint real y devuelve el `model` de la respuesta.
     *
     * @param array $cambios  Claves a pisar del escenario base.
     * @return array
     */
    protected function crear_bien($cambios = [])
    {
        $respuesta = $this->postJson('api/fixed-assets', $this->datos_de_bien($cambios));

        $respuesta->assertStatus(201);

        $modelo = $respuesta->json('model');

        $this->assertNotEmpty($modelo['id'], 'El alta devuelve el id del bien.');

        return $modelo;
    }

    /**
     * Corre el comando de amortizacion como el programador de tareas. Guarda la salida en `$salida_del_comando`.
     *
     * @param string|null $periodo  'AAAA-MM' o null (por defecto, el mes anterior al actual).
     * @param int|null $user_id  Solo ese dueño, o null (todos los que tienen la extension).
     * @return int  Codigo de salida.
     */
    protected function amortizar($periodo = null, $user_id = null)
    {
        $parametros = [];

        if (!is_null($periodo)) {
            $parametros['--periodo'] = $periodo;
        }

        if (!is_null($user_id)) {
            $parametros['--user_id'] = $user_id;
        }

        $codigo = Artisan::call('bienes-uso:amortizar', $parametros);

        $this->salida_del_comando = Artisan::output();

        return $codigo;
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Cuotas de un bien ordenadas por periodo.
     *
     * @param int $bien_id
     * @return \Illuminate\Support\Collection
     */
    protected function cuotas_de($bien_id)
    {
        return DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $bien_id)->orderBy('period')->get();
    }

    /**
     * Periodos de las cuotas de un bien, en orden.
     *
     * @param int $bien_id
     * @return array
     */
    protected function periodos_de($bien_id)
    {
        $periodos = [];

        foreach ($this->cuotas_de($bien_id) as $cuota) {
            $periodos[] = $cuota->period;
        }

        return $periodos;
    }

    /**
     * Suma de los importes de las cuotas de un bien.
     *
     * @param int $bien_id
     * @return float
     */
    protected function suma_de_cuotas($bien_id)
    {
        return round((float) DB::table('fixed_asset_depreciations')->where('fixed_asset_id', $bien_id)->sum('amount'), 2);
    }

    /**
     * Corridas de amortizacion del dueño del fixture como [periodo => id].
     *
     * @return array
     */
    protected function corridas_por_periodo()
    {
        $corridas = [];

        $filas = DB::table('fixed_asset_depreciation_runs')->where('user_id', $this->usuario()->id)->orderBy('period')->get();

        foreach ($filas as $fila) {
            $corridas[$fila->period] = (int) $fila->id;
        }

        return $corridas;
    }

    /**
     * Cantidad de filas de las tres tablas de negocio de un dueño (para probar "no se escribio nada").
     *
     * @param int|null $user_id  null = dueño del fixture.
     * @return array
     */
    protected function foto_de_bienes($user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        return [
            'bienes'  => DB::table('fixed_assets')->where('user_id', $user_id)->count(),
            'cuotas'  => DB::table('fixed_asset_depreciations')->where('user_id', $user_id)->count(),
            'corridas' => DB::table('fixed_asset_depreciation_runs')->where('user_id', $user_id)->count(),
        ];
    }

    /**
     * Lineas de un asiento como `[nombre_de_cuenta => ['code', 'debit', 'credit']]` (si una cuenta aparece en dos
     * lineas del mismo asiento las suma).
     *
     * @param int $asiento_id
     * @return array
     */
    protected function lineas_por_nombre($asiento_id)
    {
        $filas = DB::table('journal_entry_lines')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entry_lines.journal_entry_id', $asiento_id)
            ->select('accounting_accounts.code', 'accounting_accounts.name', 'journal_entry_lines.debit', 'journal_entry_lines.credit')
            ->get();

        $resultado = [];

        foreach ($filas as $fila) {

            if (!isset($resultado[$fila->name])) {
                $resultado[$fila->name] = ['code' => $fila->code, 'debit' => 0.0, 'credit' => 0.0];
            }

            $resultado[$fila->name]['debit'] += (float) $fila->debit;
            $resultado[$fila->name]['credit'] += (float) $fila->credit;
        }

        return $resultado;
    }

    /**
     * Verifica que un asiento tenga EXACTAMENTE las lineas esperadas, por nombre de cuenta, y que balancee.
     *
     * @param int $asiento_id
     * @param array $esperado  [nombre_de_cuenta => [debe, haber]]
     * @param string $contexto
     * @return void
     */
    protected function assert_lineas_por_nombre($asiento_id, $esperado, $contexto)
    {
        $reales = $this->lineas_por_nombre($asiento_id);

        $nombres_esperados = array_keys($esperado);
        $nombres_reales = array_keys($reales);

        sort($nombres_esperados);
        sort($nombres_reales);

        $this->assertEquals($nombres_esperados, $nombres_reales, $contexto.': cuentas distintas a las esperadas.');

        foreach ($esperado as $nombre => $importes) {

            $this->assertEqualsWithDelta($importes[0], $reales[$nombre]['debit'], self::DELTA, $contexto.': debe de '.$nombre);
            $this->assertEqualsWithDelta($importes[1], $reales[$nombre]['credit'], self::DELTA, $contexto.': haber de '.$nombre);
        }

        $this->assert_balancea($asiento_id);
    }

    /**
     * Asientos de un tipo de origen con su estado, para ver originales, contraasientos y versiones nuevas.
     *
     * @param string $tipo
     * @param int $id
     * @param string $estado  'active' | 'reversed' | 'reversal'
     * @return int
     */
    protected function cantidad_de_asientos($tipo, $id, $estado)
    {
        return $this->asientos_de($tipo, $id)->where('status', $estado)->count();
    }

    /**
     * Asiento vigente (unico) de una corrida de amortizacion; falla si no hay exactamente uno.
     *
     * @param int $corrida_id
     * @return object
     */
    protected function asiento_vigente_de_corrida($corrida_id)
    {
        $activos = $this->activos_de('fixed_asset_depreciation_runs', $corrida_id);

        $this->assertCount(1, $activos, 'La corrida '.$corrida_id.' tiene que tener exactamente un asiento vigente.');

        return $activos[0];
    }

    /**
     * Fecha 'Y-m-d' de un valor de la base.
     *
     * @param mixed $valor
     * @return string
     */
    protected function dia($valor)
    {
        return substr((string) $valor, 0, 10);
    }

    /**
     * Crea otro dueño (sin la extension, sin contabilidad) con un rubro propio, para los tests de aislamiento.
     *
     * @return array  ['user' => User, 'rubro_id' => int]
     */
    protected function otro_duenio_con_rubro()
    {
        $otro = \App\Models\User::create([
            'name'         => 'Otro dueño '.uniqid(),
            'company_name' => 'Comercio ajeno',
            'email'        => 'ajeno-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);

        $rubro_id = DB::table('fixed_asset_categories')->insertGetId([
            'user_id'                    => $otro->id,
            'name'                       => 'Rubro ajeno',
            'default_useful_life_months' => 60,
            'created_at'                 => Carbon::now(),
            'updated_at'                 => Carbon::now(),
        ]);

        return ['user' => $otro, 'rubro_id' => (int) $rubro_id];
    }
}
