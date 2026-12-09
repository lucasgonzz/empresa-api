<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use App\Models\AfipTicket;
use App\Models\Caja;
use App\Models\Cheque;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\ExpenseConcept;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * Base comun de los tests de "Contabilidad por partida doble - nucleo" (mision contabilidad-nucleo,
 * bloque b1).
 *
 * Extiende `AuditoriaStockTestCase` (que a su vez extiende `Tests\EmpresaTestCase`): de ahi salen el
 * guard de base de testing, `DatabaseTransactions`, el usuario del fixture, los articulos propios
 * ("zz") y el armado de ventas por el endpoint real.
 *
 * REGLAS DE ESTA BASE
 *  - Fecha fija: junio de 2030 (`Carbon::setTestNow`). Ningun dato sembrado cae en ese rango, asi que
 *    "sumas y saldos" de junio de 2030 mide solo lo que arma cada test.
 *  - Los asientos NO se generan al guardar (los observers con `$afterCommit` no corren dentro de
 *    `DatabaseTransactions`): se disparan de forma explicita con `procesar()`
 *    (`artisan contabilidad:procesar`) o `conciliar()` (`artisan contabilidad:conciliar`).
 *  - Todo se verifica leyendo la BASE (tablas `journal_entries` / `journal_entry_lines`), nunca el
 *    retorno de un helper. Los saldos se miden por DIFERENCIA contra la foto que `activar_contabilidad()`
 *    saca justo despues de activar: el asiento de "Saldos iniciales" del fixture mete deudores,
 *    proveedores y mercaderias del dueño de testing y no tiene que ensuciar las aserciones.
 *  - Las operaciones que se miden van por el endpoint real; lo que ningun endpoint produce sin hablar
 *    con ARCA (la factura autorizada) se siembra como en `Reportes/2_Posicion_Fiscal_Test`.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON de las respuestas)
 *  - `source_type` de `journal_entries` / `accounting_events` = NOMBRE DE LA TABLA del documento de
 *    origen (`sales`, `afip_tickets`, `current_acounts`, `provider_orders`, `provider_order_afip_tickets`,
 *    `expenses`, `cheques`, `movimiento_cajas`, `movimiento_entre_cajas`).
 *  - `GET contabilidad/cuentas`            -> `models`: cuentas con id, code, name, type, parent_id,
 *    is_postable, is_active, is_system.
 *  - `GET contabilidad/roles`              -> `models`: id, role, reference_type, reference_id, accounting_account_id.
 *  - `GET contabilidad/diario`             -> `models`: asientos (id, num, date, description, status, version,
 *    is_manual, lines[]), mas `total`, `per_page`, `current_page`, `last_page`; cada linea trae
 *    debit, credit y el codigo y el nombre de la cuenta.
 *  - `GET contabilidad/mayor`              -> `opening_balance` (saldo anterior, debe - haber) y `models`
 *    con date, debit, credit y `balance` (saldo corrido, debe - haber).
 *  - `GET contabilidad/sumas-y-saldos`     -> `models`: filas con code, name, debit, credit, debit_balance,
 *    credit_balance; `totals` {debit, credit}; `balancea` (bool).
 *  - `GET contabilidad/pendientes`         -> `models`: id, source_type, source_id, attempts, error.
 *  - `POST contabilidad/asientos`          -> `model` con lines[]; `PUT/DELETE contabilidad/asientos/{id}`.
 *  - `GET|PUT contabilidad/configuracion`  -> `model` con `locked_until`.
 *  - Errores de validacion: 422 con `message`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class ContabilidadTestCase extends AuditoriaStockTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG = 'contabilidad';

    /** Fecha fija de "hoy" para todos los tests. */
    const HOY = '2030-06-01 10:00:00';

    /** Rango por defecto de los reportes: todo junio de 2030. */
    const DESDE = '2030-06-01';
    const HASTA = '2030-06-30';

    /** Tolerancia para comparar plata. */
    const DELTA = 0.005;

    /**
     * Foto de saldos (debe - haber) por codigo de cuenta, tomada por `activar_contabilidad()`.
     *
     * @var array
     */
    protected $saldos_base = [];

    /**
     * setUp: fija la fecha y descarta la cache del gate de la extension (el estado del test anterior
     * no puede colarse). La extension NO se da aca: cada test decide cuando activar.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::HOY));

        $this->olvidar_el_gate();
    }

    /**
     * tearDown: suelta la fecha fija para no contaminar a otras suites del mismo proceso.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow(null);

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Extension, activacion y procesos
    // ------------------------------------------------------------------------------------------

    /**
     * Invalida la lista cacheada de dueños con contabilidad. Si la clase todavia no existe (la
     * mision no la construyo), no se rompe el setUp: cada test cae en su propio punto de falla.
     *
     * @return void
     */
    protected function olvidar_el_gate()
    {
        if (class_exists(AccountingGate::class)) {
            AccountingGate::forget();
        }
    }

    /**
     * Le da la extension `contabilidad` a un dueño (la crea en el catalogo si falta) y limpia el
     * gate. `forceCreate` porque el modelo no declara `$fillable`.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_contabilidad($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG,
                'name' => 'Contabilidad',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);

        $this->olvidar_el_gate();
    }

    /**
     * Le saca la extension `contabilidad` a un dueño (precondicion de los tests "sin extension":
     * se arma dentro de la transaccion, sin suponer nada de la base) y limpia el gate.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_contabilidad($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }

        $this->olvidar_el_gate();
    }

    /**
     * Activa la contabilidad del dueño del fixture: le da la extension, pide el plan de cuentas
     * (primer contacto: siembra el plan y graba el asiento de saldos iniciales) y saca la foto de
     * saldos contra la que miden `delta()` y `delta_por_nombre()`.
     *
     * @return void
     */
    protected function activar_contabilidad()
    {
        $this->dar_extension_contabilidad();

        $this->getJson('api/contabilidad/cuentas')->assertStatus(200);

        $this->tomar_foto_de_saldos();
    }

    /**
     * Guarda en `$saldos_base` el saldo (debe - haber) actual de cada cuenta del dueño del fixture.
     *
     * @return void
     */
    protected function tomar_foto_de_saldos()
    {
        $this->saldos_base = [];

        $cuentas = DB::table('accounting_accounts')->where('user_id', $this->usuario()->id)->get();

        foreach ($cuentas as $cuenta) {
            $this->saldos_base[$cuenta->id] = $this->saldo_de_cuenta_id($cuenta->id);
        }
    }

    /**
     * Genera los asientos de lo pendiente (el mismo comando que corre el programador de tareas).
     *
     * @return int  Codigo de salida del comando.
     */
    protected function procesar()
    {
        return Artisan::call('contabilidad:procesar');
    }

    /**
     * Corre la conciliacion (regeneracion por documento) desde una fecha y despues procesa.
     *
     * @param string $desde  'Y-m-d'.
     * @return int  Codigo de salida del comando.
     */
    protected function conciliar($desde = self::DESDE)
    {
        return Artisan::call('contabilidad:conciliar', ['--desde' => $desde]);
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base contable
    // ------------------------------------------------------------------------------------------

    /**
     * Id de una cuenta del dueño por codigo.
     *
     * @param string $codigo
     * @param int|null $user_id  null = dueño del fixture.
     * @return int|null
     */
    protected function cuenta_id($codigo, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        $id = DB::table('accounting_accounts')->where('user_id', $user_id)->where('code', $codigo)->value('id');

        return is_null($id) ? null : (int) $id;
    }

    /**
     * Id de una cuenta del dueño por nombre (las subcuentas automaticas se llaman como la caja o
     * el concepto de gasto).
     *
     * @param string $nombre
     * @param int|null $user_id  null = dueño del fixture.
     * @return int|null
     */
    protected function cuenta_id_por_nombre($nombre, $user_id = null)
    {
        $user_id = is_null($user_id) ? $this->usuario()->id : $user_id;

        $id = DB::table('accounting_accounts')->where('user_id', $user_id)->where('name', $nombre)->value('id');

        return is_null($id) ? null : (int) $id;
    }

    /**
     * Saldo (debe - haber) de una cuenta sumando TODAS las lineas de sus asientos (originales,
     * contraasientos y nuevos), con filtro opcional de fechas del asiento.
     *
     * @param int|null $cuenta_id
     * @param string|null $desde  'Y-m-d' (inclusive) o null.
     * @param string|null $hasta  'Y-m-d' (inclusive) o null.
     * @return float
     */
    protected function saldo_de_cuenta_id($cuenta_id, $desde = null, $hasta = null)
    {
        if (is_null($cuenta_id)) {
            return 0.0;
        }

        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.accounting_account_id', $cuenta_id);

        if (!is_null($desde)) {
            $query->where('journal_entries.date', '>=', $desde);
        }

        if (!is_null($hasta)) {
            $query->where('journal_entries.date', '<=', $hasta);
        }

        $fila = $query->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as debe, COALESCE(SUM(journal_entry_lines.credit), 0) as haber')->first();

        return round((float) $fila->debe - (float) $fila->haber, 2);
    }

    /**
     * Cuanto cambio (debe - haber) el saldo de una cuenta por codigo desde la foto de
     * `activar_contabilidad()`. Positivo = saldo deudor, negativo = acreedor.
     *
     * @param string $codigo
     * @return float
     */
    protected function delta($codigo)
    {
        $cuenta_id = $this->cuenta_id($codigo);

        $this->assertNotNull($cuenta_id, 'No existe la cuenta '.$codigo.' en el plan del dueño.');

        return $this->delta_de_cuenta_id($cuenta_id);
    }

    /**
     * Idem `delta()` pero buscando la cuenta por nombre (subcuentas automaticas).
     *
     * @param string $nombre
     * @return float
     */
    protected function delta_por_nombre($nombre)
    {
        $cuenta_id = $this->cuenta_id_por_nombre($nombre);

        $this->assertNotNull($cuenta_id, 'No existe la subcuenta "'.$nombre.'" en el plan del dueño.');

        return $this->delta_de_cuenta_id($cuenta_id);
    }

    /**
     * Cambio de saldo de una cuenta por id desde la foto (cuentas nacidas despues de la foto parten de 0).
     *
     * @param int $cuenta_id
     * @return float
     */
    protected function delta_de_cuenta_id($cuenta_id)
    {
        $base = isset($this->saldos_base[$cuenta_id]) ? $this->saldos_base[$cuenta_id] : 0.0;

        return round($this->saldo_de_cuenta_id($cuenta_id) - $base, 2);
    }

    /**
     * Asientos de un documento de origen, del mas viejo al mas nuevo.
     *
     * @param string $tipo  Nombre de la tabla del origen (`sales`, `expenses`...).
     * @param int $id
     * @return \Illuminate\Support\Collection
     */
    protected function asientos_de($tipo, $id)
    {
        return DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->where('source_type', $tipo)
            ->where('source_id', $id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Asientos `active` de un origen.
     *
     * @param string $tipo
     * @param int $id
     * @return \Illuminate\Support\Collection
     */
    protected function activos_de($tipo, $id)
    {
        return $this->asientos_de($tipo, $id)->where('status', 'active')->values();
    }

    /**
     * Lineas de un asiento como `[codigo_de_cuenta => ['debit' => d, 'credit' => h]]` (si una cuenta
     * aparece en dos lineas del mismo asiento, las suma).
     *
     * @param int $asiento_id
     * @return array
     */
    protected function lineas_por_cuenta($asiento_id)
    {
        $filas = DB::table('journal_entry_lines')
            ->join('accounting_accounts', 'accounting_accounts.id', '=', 'journal_entry_lines.accounting_account_id')
            ->where('journal_entry_lines.journal_entry_id', $asiento_id)
            ->select('accounting_accounts.code', 'accounting_accounts.name', 'journal_entry_lines.debit', 'journal_entry_lines.credit')
            ->get();

        $resultado = [];

        foreach ($filas as $fila) {

            if (!isset($resultado[$fila->code])) {
                $resultado[$fila->code] = ['name' => $fila->name, 'debit' => 0.0, 'credit' => 0.0];
            }

            $resultado[$fila->code]['debit'] += (float) $fila->debit;
            $resultado[$fila->code]['credit'] += (float) $fila->credit;
        }

        return $resultado;
    }

    /**
     * Verifica que un asiento tenga EXACTAMENTE las lineas esperadas por codigo de cuenta.
     *
     * @param int $asiento_id
     * @param array $esperado  [codigo => [debe, haber]]
     * @param string $contexto
     * @return void
     */
    protected function assert_lineas($asiento_id, $esperado, $contexto)
    {
        $reales = $this->lineas_por_cuenta($asiento_id);

        $codigos_esperados = array_map('strval', array_keys($esperado));
        $codigos_reales = array_map('strval', array_keys($reales));

        sort($codigos_esperados);
        sort($codigos_reales);

        $this->assertEquals($codigos_esperados, $codigos_reales, $contexto.': cuentas distintas a las esperadas.');

        foreach ($esperado as $codigo => $importes) {

            $this->assertEqualsWithDelta($importes[0], $reales[$codigo]['debit'], self::DELTA, $contexto.': debe de '.$codigo);
            $this->assertEqualsWithDelta($importes[1], $reales[$codigo]['credit'], self::DELTA, $contexto.': haber de '.$codigo);
        }
    }

    /**
     * Verifica que un asiento balancee (suma del debe = suma del haber) y que tenga al menos una linea.
     *
     * @param int $asiento_id
     * @return void
     */
    protected function assert_balancea($asiento_id)
    {
        $fila = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $asiento_id)
            ->selectRaw('COUNT(*) as cantidad, COALESCE(SUM(debit), 0) as debe, COALESCE(SUM(credit), 0) as haber')
            ->first();

        $this->assertGreaterThan(0, (int) $fila->cantidad, 'El asiento '.$asiento_id.' no tiene lineas.');
        $this->assertEqualsWithDelta((float) $fila->debe, (float) $fila->haber, self::DELTA, 'El asiento '.$asiento_id.' no balancea.');
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios: entidades
    // ------------------------------------------------------------------------------------------

    /**
     * Mueve el reloj 10 segundos hacia adelante (la venta identica creada hace menos de 5 segundos
     * se descarta en silencio: `SaleController::venta_ya_cread`).
     *
     * @return void
     */
    protected function avanzar_reloj()
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
    }

    /**
     * Crea una caja propia del dueño del fixture, con turno abierto.
     *
     * @param string $nombre
     * @param float $saldo
     * @return \App\Models\Caja
     */
    protected function crear_caja_abierta($nombre, $saldo = 0)
    {
        $caja = Caja::create([
            'name'      => $nombre,
            'num'       => (int) Caja::max('num') + 1,
            'user_id'   => $this->usuario()->id,
            'saldo'     => $saldo,
            'moneda_id' => 1,
        ]);

        (new CajaAperturaHelper($caja->id))->abrir_caja();

        return $caja->fresh();
    }

    /**
     * Cliente propio con su cuenta corriente en pesos (una venta con `save_current_acount` la necesita).
     *
     * @param string $nombre
     * @return \App\Models\Client
     */
    protected function crear_cliente_cc($nombre)
    {
        $user_id = $this->usuario()->id;

        $cliente = Client::create(['name' => $nombre, 'user_id' => $user_id]);

        CreditAccount::create([
            'model_name' => 'client',
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'user_id'    => $user_id,
            'saldo'      => 0,
        ]);

        return $cliente;
    }

    /**
     * Proveedor propio con sus cuentas corrientes.
     *
     * @param string $nombre
     * @return \App\Models\Provider
     */
    protected function crear_proveedor_cc($nombre)
    {
        $user_id = $this->usuario()->id;

        $proveedor = Provider::create(['name' => $nombre, 'user_id' => $user_id, 'status' => 'active']);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $user_id);

        return $proveedor;
    }

    /**
     * Articulo propio con costo y stock (sin IVA, asi el costo neto es el costo).
     *
     * @param string $nombre
     * @param float $costo
     * @param float $stock
     * @return \App\Models\Article
     */
    protected function articulo_con_costo($nombre, $costo, $stock = 100)
    {
        return $this->crear_articulo($nombre, ['cost' => $costo, 'stock' => $stock]);
    }

    /**
     * Concepto de gasto propio.
     *
     * @param string $nombre
     * @return \App\Models\ExpenseConcept
     */
    protected function crear_concepto_de_gasto($nombre)
    {
        return ExpenseConcept::forceCreate([
            'num'     => (int) ExpenseConcept::where('user_id', $this->usuario()->id)->max('num') + 1,
            'name'    => $nombre,
            'user_id' => $this->usuario()->id,
        ]);
    }

    /**
     * Metodo de pago del catalogo por nombre ('Efectivo', 'Transferencia', 'Cheque', 'Retención'...).
     *
     * @param string $nombre
     * @return \App\Models\CurrentAcountPaymentMethod
     */
    protected function metodo_de_pago($nombre)
    {
        $metodo = CurrentAcountPaymentMethod::where('name', $nombre)->first();

        $this->assertNotNull($metodo, 'El catalogo no tiene el metodo de pago "'.$nombre.'".');

        return $metodo;
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios: ventas, facturas y devoluciones
    // ------------------------------------------------------------------------------------------

    /**
     * Renglon de venta con el costo unitario del articulo (Vender lo manda en `cost`: sin esa clave
     * `article_sale.cost` queda en null y el costo de ventas da cero).
     *
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $precio  Precio unitario.
     * @return array
     */
    protected function renglon($articulo, $cantidad, $precio)
    {
        return ['article' => $articulo, 'amount' => $cantidad, 'price' => $precio, 'cost' => (float) $articulo->cost];
    }

    /**
     * Edita una venta de una sola linea por el endpoint real (`PUT api/sale/{id}`): remanda el
     * payload entero con la cantidad y el precio nuevos.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $precio  Precio unitario.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_venta_de_una_linea($venta, $articulo, $cantidad, $precio)
    {
        $this->avanzar_reloj();

        return $this->actualizar_venta(
            $venta,
            [$this->renglon($articulo, $cantidad, $precio)],
            ['client_id' => $venta->client_id]
        );
    }

    /**
     * Venta a cuenta corriente por el endpoint real (`POST api/sale`).
     *
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $precio  Precio unitario.
     * @param \App\Models\Client|null $cliente  null = cliente propio nuevo.
     * @param array $extra  Claves del payload a pisar.
     * @return \App\Models\Sale
     */
    protected function venta_a_cuenta_corriente($articulo, $cantidad, $precio, $cliente = null, $extra = [])
    {
        $cliente = is_null($cliente) ? $this->crear_cliente_cc('zz Cliente contable '.uniqid()) : $cliente;

        $this->avanzar_reloj();

        return $this->crear_venta(
            [$this->renglon($articulo, $cantidad, $precio)],
            array_merge(['client_id' => $cliente->id], $extra)
        );
    }

    /**
     * Venta de contado, sin cliente, cobrada en una caja con el metodo indicado.
     *
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $precio  Precio unitario.
     * @param \App\Models\Caja $caja
     * @param string $metodo  Nombre del metodo de pago.
     * @param array $extra
     * @return \App\Models\Sale
     */
    protected function venta_de_contado($articulo, $cantidad, $precio, $caja, $metodo = 'Efectivo', $extra = [])
    {
        $this->avanzar_reloj();

        $total = $cantidad * $precio;

        return $this->crear_venta(
            [$this->renglon($articulo, $cantidad, $precio)],
            array_merge([
                'client_id'                  => null,
                'save_current_acount'        => 0,
                'omitir_en_cuenta_corriente' => 1,
                'selected_payment_methods'   => [[
                    'current_acount_payment_method_id' => $this->metodo_de_pago($metodo)->id,
                    'amount'                           => $total,
                    'caja_id'                          => $caja->id,
                ]],
            ], $extra)
        );
    }

    /**
     * "Factura" una venta: siembra su comprobante autorizado (`resultado = A`) sin hablar con ARCA,
     * igual que `Reportes/2_Posicion_Fiscal_Test`.
     *
     * @param \App\Models\Sale $venta
     * @param float $importe_iva
     * @param string|null $fecha  'Y-m-d' de emision; null = hoy.
     * @return \App\Models\AfipTicket
     */
    protected function facturar_venta($venta, $importe_iva, $fecha = null)
    {
        return AfipTicket::create([
            'sale_id'            => $venta->id,
            'resultado'          => 'A',
            'importe_iva'        => $importe_iva,
            'importe_total'      => $venta->total,
            'afip_fecha_emision' => is_null($fecha) ? Carbon::now()->format('Y-m-d') : $fecha,
            'cbte_numero'        => (string) $venta->id,
            'cbte_letra'         => 'A',
            'cbte_tipo'          => 1,
            'cuit_negocio'       => '20000000000',
            'cae'                => '00000000000000',
        ]);
    }

    /**
     * Devolucion de unidades de una venta a cuenta corriente por el modulo de Devoluciones
     * (`POST api/devoluciones`), con vuelta de stock: deja una nota de credito en la cuenta del
     * cliente y las lineas `article_current_acount` con el costo.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @param float $cantidad_vendida  Unidades de la venta.
     * @param float $cantidad_devuelta
     * @param float $precio  Precio unitario de la venta.
     * @return \App\Models\CurrentAcount  La nota de credito.
     */
    protected function devolver_unidades($venta, $articulo, $cantidad_vendida, $cantidad_devuelta, $precio)
    {
        $this->avanzar_reloj();

        $renglon = [
            'is_article'         => true,
            'id'                 => $articulo->id,
            'name'               => $articulo->name,
            'price_vender'       => $precio,
            'amount'             => $cantidad_vendida,
            'returned_amount'    => $cantidad_devuelta,
            'unidades_devueltas' => $cantidad_devuelta,
            'discount'           => null,
            'costo_real'         => $articulo->costo_real,
            'stock'              => $this->stock($articulo),
        ];

        $this->postJson('api/devoluciones', [
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'generar_current_acount'    => true,
            'total_devolucion'          => $cantidad_devuelta * $precio,
            'observaciones'             => 'Devolucion de la suite contable',
            'items'                     => [$renglon],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => true,
            'update_unidades_devueltas' => false,
            'facturar_nota_credito'     => null,
        ])->assertStatus(201);

        $nota = CurrentAcount::where('status', 'nota_credito')->where('sale_id', $venta->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($nota, 'La devolucion no dejo la nota de credito.');

        return $nota;
    }

    /**
     * "Factura" una nota de credito: siembra su comprobante autorizado como lo deja
     * `AfipNotaCreditoHelper` (`nota_credito_id` + `sale_nota_credito_id`, sin `sale_id`).
     *
     * @param \App\Models\CurrentAcount $nota
     * @param \App\Models\Sale $venta
     * @param float $importe_iva
     * @return \App\Models\AfipTicket
     */
    protected function facturar_nota_de_credito($nota, $venta, $importe_iva)
    {
        return AfipTicket::create([
            'sale_id'              => null,
            'nota_credito_id'      => $nota->id,
            'sale_nota_credito_id' => $venta->id,
            'resultado'            => 'A',
            'importe_iva'          => $importe_iva,
            'importe_total'        => $nota->haber,
            'afip_fecha_emision'   => Carbon::now()->format('Y-m-d'),
            'cbte_numero'          => (string) $nota->id,
            'cbte_letra'           => 'A',
            'cbte_tipo'            => 3,
            'cuit_negocio'         => '20000000000',
            'cae'                  => '00000000000000',
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios: compras, cobros, pagos y gastos
    // ------------------------------------------------------------------------------------------

    /**
     * Compra con factura por los endpoints reales: crea la compra (el total sale de sus facturas y
     * genera cuenta corriente), la factura con su fecha y percepciones, y una alicuota del 21%.
     *
     * @param \App\Models\Provider $proveedor
     * @param float $neto
     * @param float $iva
     * @param float $percepcion_iva
     * @param float $percepcion_iibb
     * @param string $fecha  'Y-m-d' de emision de la factura.
     * @return \App\Models\ProviderOrder
     */
    protected function compra_con_factura($proveedor, $neto, $iva, $percepcion_iva, $percepcion_iibb, $fecha)
    {
        $articulo = $this->articulo_con_costo('zz Articulo de compra contable '.uniqid(), 100, 0);

        $respuesta = $this->postJson('api/provider-order', [
            'provider_id'                            => $proveedor->id,
            'address_id'                             => $this->sucursal()->id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 0,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => 1,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 1,
            'provider_order_status_id'               => 1,
            'days_to_advise'                         => null,
            'numero_comprobante'                     => null,
            'articles'                               => [[
                'id'            => $articulo->id,
                'bar_code'      => $articulo->bar_code,
                'provider_code' => $articulo->provider_code,
                'pivot'         => [
                    'cost'            => $neto,
                    'amount'          => 1,
                    'received'        => 1,
                    'price'           => null,
                    'discount'        => null,
                    'iva_id'          => $articulo->iva_id,
                    'cost_in_dollars' => 0,
                    'update_provider' => 0,
                ],
            ]],
        ]);

        $respuesta->assertStatus(201);

        $compra = ProviderOrder::find($respuesta->json('model.id'));

        $this->assertNotNull($compra, 'El POST no dejo la compra.');

        $factura = $this->postJson('api/provider-order-afip-ticket', [
            'model_id'        => $compra->id,
            'code'            => '0001-00000001',
            'issued_at'       => $fecha,
            'percepcion_iibb' => $percepcion_iibb,
            'percepcion_iva'  => $percepcion_iva,
            'total'           => 0,
        ]);

        $factura->assertStatus(201);

        $iva_21 = DB::table('ivas')->where('percentage', '21')->first();

        $this->assertNotNull($iva_21, 'La base de testing tiene que tener la alicuota 21%.');

        $this->postJson('api/provider-order-afip-ticket-iva', [
            'model_id'    => $factura->json('model.id'),
            'iva_id'      => $iva_21->id,
            'neto'        => $neto,
            'iva_importe' => $iva,
        ])->assertStatus(201);

        return $compra->fresh();
    }

    /**
     * Fila de metodo de pago como la manda el modal de pago de cuenta corriente.
     *
     * @param string $metodo  Nombre del metodo.
     * @param float $monto
     * @param int|null $caja_id
     * @param array $extra  Claves a pisar (numero, banco, fecha_pago, cheque_id...).
     * @return array
     */
    protected function fila_de_pago($metodo, $monto, $caja_id = null, $extra = [])
    {
        return array_merge([
            '__row_id'                         => '1900000000000_'.uniqid(),
            'current_acount_payment_method_id' => $this->metodo_de_pago($metodo)->id,
            'amount'                           => $monto,
            'bank'                             => '',
            'payment_date'                     => '',
            'num'                              => '',
            'credit_card_id'                   => 0,
            'credit_card_payment_plan_id'      => 0,
            'caja_id'                          => is_null($caja_id) ? 0 : $caja_id,
            'moneda_id'                        => 1,
            'cotizacion'                       => 0,
            'amount_cotizado'                  => '',
            'numero'                           => '',
            'banco'                            => '',
            'cheque_banco_id'                  => 0,
            'fecha_emision'                    => '',
            'fecha_pago'                       => '',
            'es_echeq'                         => 0,
            'notes'                            => '',
            'cheque_id'                        => 0,
            'cuota_id'                         => 0,
        ], $extra);
    }

    /**
     * Fila de un cheque NUEVO (recibido en un cobro o emitido en un pago).
     *
     * @param float $monto
     * @param string $numero
     * @return array
     */
    protected function fila_de_cheque($monto, $numero)
    {
        return $this->fila_de_pago('Cheque', $monto, null, [
            'numero'        => $numero,
            'banco'         => 'Banco Nación',
            'fecha_emision' => Carbon::now()->format('Y-m-d'),
            'fecha_pago'    => Carbon::now()->addDays(10)->format('Y-m-d'),
        ]);
    }

    /**
     * Cuenta corriente en pesos de un cliente o proveedor.
     *
     * @param string $model_name  'client' | 'provider'
     * @param int $model_id
     * @return \App\Models\CreditAccount
     */
    protected function cuenta_corriente_de($model_name, $model_id)
    {
        $cuenta = CreditAccount::where('model_name', $model_name)->where('model_id', $model_id)->where('moneda_id', 1)->first();

        $this->assertNotNull($cuenta, 'No hay cuenta corriente en pesos de '.$model_name.' '.$model_id);

        return $cuenta;
    }

    /**
     * Registra un pago o cobro de cuenta corriente por el endpoint real (`POST api/current-acount/pago`).
     *
     * @param string $model_name  'client' (cobro) | 'provider' (pago)
     * @param int $model_id
     * @param array $filas  Filas de metodos de pago.
     * @return \App\Models\CurrentAcount  El pago.
     */
    protected function registrar_pago($model_name, $model_id, $filas)
    {
        $cuenta = $this->cuenta_corriente_de($model_name, $model_id);

        $haber = 0;

        foreach ($filas as $fila) {
            $haber += (float) $fila['amount'];
        }

        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/current-acount/pago', [
            'credit_account_id'              => $cuenta->id,
            'model_name'                     => $model_name,
            'model_id'                       => $model_id,
            'current_date'                   => true,
            'description'                    => 'Pago de la suite contable',
            'created_at'                     => '',
            'haber'                          => $haber,
            'is_provisorio'                  => 0,
            'current_acount_payment_methods' => $filas,
            'to_pay'                         => null,
            'payment_plan_cuota'             => null,
        ]);

        $respuesta->assertStatus(201);

        $pago = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNotNull($pago, 'El POST de pago no dejo el movimiento de cuenta corriente.');

        return $pago;
    }

    /**
     * Cobra a un cliente con un cheque nuevo y devuelve el cheque recibido que quedo en cartera.
     *
     * @param \App\Models\Client $cliente
     * @param float $monto
     * @param string $numero
     * @return \App\Models\Cheque
     */
    protected function cobrar_con_cheque($cliente, $monto, $numero)
    {
        $pago = $this->registrar_pago('client', $cliente->id, [$this->fila_de_cheque($monto, $numero)]);

        $cheque = Cheque::where('current_acount_id', $pago->id)->where('tipo', 'recibido')->first();

        $this->assertNotNull($cheque, 'El cobro con cheque no dejo un cheque recibido.');

        return $cheque;
    }

    /**
     * Gasto por el endpoint real, pagado con efectivo de una caja.
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto  Total pagado (IVA incluido).
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @return \App\Models\Expense
     */
    protected function crear_gasto_en_efectivo($concepto, $monto, $iva, $caja)
    {
        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/expense', [
            'expense_concept_id' => $concepto->id,
            'amount'             => $monto,
            'moneda_id'          => 1,
            'importe_iva'        => $iva,
            'observations'       => 'Gasto de la suite contable',
            'created_at'         => Carbon::now()->format('Y-m-d H:i:s'),
            'payment_methods'    => [[
                'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
                'amount'                           => $monto,
                'caja_id'                          => $caja->id,
            ]],
        ]);

        $respuesta->assertStatus(201);

        $gasto = \App\Models\Expense::find($respuesta->json('model.id'));

        $this->assertNotNull($gasto, 'El POST no dejo el gasto.');

        return $gasto;
    }

    // ------------------------------------------------------------------------------------------
    // Empleados y otros dueños
    // ------------------------------------------------------------------------------------------

    /**
     * Empleado del dueño del fixture con los permisos indicados (los crea si la base no los tiene).
     *
     * @param array $slugs
     * @return \App\Models\User
     */
    protected function crear_empleado($slugs)
    {
        $empleado = User::create([
            'name'         => 'Empleado contable '.uniqid(),
            'company_name' => 'Ferreteria contabilidad',
            'email'        => 'contable-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
            'owner_id'     => $this->usuario()->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Contabilidad']);
            }

            $ids[] = $permiso->id;
        }

        if (count($ids)) {
            $empleado->permissions()->sync($ids);
        }

        return $empleado->fresh();
    }

    /**
     * Cambia el usuario de la sesion (olvida los guards para que no quede el anterior cacheado).
     *
     * @param \App\Models\User $user
     * @return void
     */
    protected function actuar_como($user)
    {
        Auth::forgetGuards();

        $this->actingAs($user, 'web');
    }

    /**
     * Vuelve a la sesion del dueño del fixture.
     *
     * @return void
     */
    protected function volver_al_duenio()
    {
        $this->actuar_como($this->usuario());
    }

    // ------------------------------------------------------------------------------------------
    // Asientos manuales
    // ------------------------------------------------------------------------------------------

    /**
     * Alta de un asiento manual por el endpoint (`POST api/contabilidad/asientos`).
     *
     * @param string $fecha  'Y-m-d'
     * @param string $descripcion
     * @param array $lineas  [[codigo_de_cuenta, debe, haber], ...]
     * @return \Illuminate\Testing\TestResponse
     */
    protected function alta_manual($fecha, $descripcion, $lineas)
    {
        $payload_lineas = [];

        foreach ($lineas as $linea) {

            $cuenta_id = $this->cuenta_id($linea[0]);

            $this->assertNotNull($cuenta_id, 'No existe la cuenta '.$linea[0]);

            $payload_lineas[] = [
                'accounting_account_id' => $cuenta_id,
                'debit'                 => $linea[1],
                'credit'                => $linea[2],
            ];
        }

        return $this->postJson('api/contabilidad/asientos', [
            'date'        => $fecha,
            'description' => $descripcion,
            'lines'       => $payload_lineas,
        ]);
    }

    /**
     * Cantidad de filas de las tablas contables que guardan asientos (para probar que un 422 no
     * escribio nada).
     *
     * @return array
     */
    protected function foto_de_asientos()
    {
        return [
            'asientos' => DB::table('journal_entries')->count(),
            'lineas'   => DB::table('journal_entry_lines')->count(),
        ];
    }
}
