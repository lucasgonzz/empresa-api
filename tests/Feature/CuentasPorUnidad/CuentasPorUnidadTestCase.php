<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ProviderOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\CuentaCorriente\ArmaCadenas;
use Tests\Feature\UnidadesDeNegocio\UnidadesDeNegocioTestCase;

/**
 * Base de los tests de "Cuentas por unidad" (mision cuentas-por-unidad, bloque c3 de gestion-industrial-y-contabilidad).
 *
 * Extiende `UnidadesDeNegocioTestCase` (de ahi salen la extension `multiempresa`, las sucursales, las cajas y las unidades por
 * el endpoint real, y por encima el reloj fijo, el dueño del fixture, el armado de ventas y la contabilidad) y suma el
 * escenario base del plan §6 y los armadores de cobros y lecturas del saldo por unidad.
 *
 * REGLAS DE ESTA BASE
 *  - Las ventas y los cobros nacen por los endpoints reales (`POST api/sale`, `POST api/current-acount/pago`); el reloj se
 *    fija en la fecha del escenario antes de cada operacion (la venta toma la hora del reloj).
 *  - La cadena se verifica con `assert_cadena_cierra()` de `ArmaCadenas` (recorre las filas con su propia suma, no usa el
 *    codigo bajo prueba). El saldo consolidado que devuelve la API se compara siempre contra `credit_accounts.saldo` y contra
 *    el saldo del ultimo movimiento: el consolidado ES el saldo de siempre.
 *  - `assert_esquema_cc()` es la precondicion de esquema (columna `business_unit_id` en `current_acounts`): los tests de "no
 *    cambia nada" fallan en rojo por la ausencia de la funcionalidad y no pasan por vacio.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan define los numeros; las claves JSON salen de aca):
 *
 *  GET api/business-units/opciones
 *    -> 200 `[{id, name, color}, ...]` (lista plana, sin envoltorio) con las unidades del dueño; no pide permiso
 *    `unidades_negocio.index`. Sin la extension `multiempresa`: 403.
 *  GET api/business-units/credit-account/{credit_account_id}/saldos
 *    -> 200 `{credit_account_id, moneda_id, unidades: [{id, name, color, saldo}, ...], sin_unidad, consolidado}` con importes
 *    numericos (todas las unidades del dueño, saldo 0 si no tiene movimientos). `consolidado` = `credit_accounts.saldo` y
 *    `sin_unidad` = consolidado - suma de las unidades. Cuenta de otro dueño: 404 `{message: "No existe esa cuenta corriente"}`;
 *    sin la extension: 403.
 *  POST api/current-acount/pago | nota-credito | nota-debito | saldo-inicial
 *    aceptan `business_unit_id` (opcional). Unidad ajena o dueño sin la extension: 422 `{message:
 *    "La unidad de negocio elegida no es de este negocio."}` sin escribir nada.
 *  POST api/current-acount/pago con `to_pay` / `to_pay_ids` de otra unidad: 422 `{message: "El movimiento elegido es de la
 *    unidad «Local» y el pago es de «Fábrica». Elegí la misma unidad."}`.
 *  Columna `current_acounts.business_unit_id` (nullable, sin indice ni FK).
 *  GET api/business-units/dashboard: cada fila de unidad (y `sin_unidad`) trae `deuda_clientes_pesos` y
 *    `deuda_clientes_dolares`.
 *  `journal_entries.business_unit_id` lo escribe la contabilidad (fuera del hash) cuando el dueño tiene `multiempresa`, y
 *    `GET api/contabilidad/estado-de-resultados?business_unit_id=N` filtra por unidad (0 = sin unidad).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class CuentasPorUnidadTestCase extends UnidadesDeNegocioTestCase
{
    use ArmaCadenas;

    /** Textos exactos de los 422 (plan §6, CA6 y CA7). */
    const MSG_UNIDAD_AJENA = 'La unidad de negocio elegida no es de este negocio.';
    const MSG_CUENTA_INEXISTENTE = 'No existe esa cuenta corriente';

    /** Fechas del escenario base (plan §6): la venta de Local es MAS VIEJA a proposito, asi FIFO y unidad dan distinto. */
    const FECHA_VENTA_LOCAL = '2026-11-01';
    const FECHA_VENTA_FABRICA = '2026-11-02';
    const FECHA_COBRO = '2026-11-03';

    /** Tolerancia para comparar plata. */
    const CENTAVO = 0.005;

    /**
     * Escenario armado por `armar_escenario()`: ids de sucursales, cajas y unidades, el cliente, su cuenta y las dos ventas.
     *
     * @var array
     */
    protected $e = [];

    /**
     * Descarta el gate cacheado de `multiempresa` (si la clase existe) antes de cada test: el estado del test anterior no
     * puede colarse. Si la mision todavia no lo construyo, no se rompe el setUp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_el_gate_de_multiempresa();

        /*
         * La fecha de activacion de las unidades es ESTABLE (cache persistente por dueño, ronda 3) y la cache de los tests es de
         * archivo: la fecha que dejo un test anterior (con su transaccion ya deshecha) no puede correr el corte de este.
         */
        \Illuminate\Support\Facades\Cache::forget('cuentas_por_unidad:activacion:'.$this->usuario()->id);
    }

    // ------------------------------------------------------------------------------------------
    // Extension y esquema
    // ------------------------------------------------------------------------------------------

    /**
     * Invalida la memoria del gate de `multiempresa` si la clase ya existe.
     *
     * @return void
     */
    protected function olvidar_el_gate_de_multiempresa()
    {
        $clase = '\\App\\Http\\Controllers\\Helpers\\business_units\\MultiempresaGate';

        if (class_exists($clase)) {
            $clase::forget();
        }
    }

    /**
     * Le da la extension `multiempresa` a un dueño y limpia el gate.
     *
     * @param \App\Models\User|null $user
     * @return void
     */
    protected function dar_extension_multiempresa($user = null)
    {
        parent::dar_extension_multiempresa($user);

        $this->olvidar_el_gate_de_multiempresa();
    }

    /**
     * Le saca la extension `multiempresa` a un dueño y limpia el gate.
     *
     * @param \App\Models\User|null $user
     * @return void
     */
    protected function quitar_extension_multiempresa($user = null)
    {
        parent::quitar_extension_multiempresa($user);

        $this->olvidar_el_gate_de_multiempresa();
    }

    /**
     * Precondicion de esquema de c3: existe la columna `business_unit_id` en `current_acounts`. Falla con un mensaje claro
     * (rojo por la ausencia de la funcionalidad).
     *
     * @return void
     */
    protected function assert_esquema_cc()
    {
        $this->assertTrue(
            Schema::hasColumn('current_acounts', 'business_unit_id'),
            'Falta la columna business_unit_id en current_acounts (migracion de cuentas por unidad).'
        );
    }

    // ------------------------------------------------------------------------------------------
    // Escenario base (plan §6)
    // ------------------------------------------------------------------------------------------

    /**
     * Fija el reloj en un dia y hora (la venta y el cobro toman la hora del reloj).
     *
     * @param string $fecha  'Y-m-d'.
     * @param string $hora  'H:i:s'.
     * @return void
     */
    protected function en_fecha($fecha, $hora = '10:00:00')
    {
        Carbon::setTestNow(Carbon::parse($fecha.' '.$hora));
    }

    /**
     * Arma el escenario base del plan §6: extension `multiempresa`, unidades Fabrica (sucursal "Deposito Fabrica", "Caja
     * Fabrica") y Local (sucursal "Local Centro", "Caja Local"), cliente "Juan" con su cuenta en pesos, venta V-B de 500 en
     * Local Centro (01/11, la mas vieja) y venta V-A de 1.000 en Deposito Fabrica (02/11), ambas a cuenta corriente por el
     * endpoint real. Deja todo en `$this->e`.
     *
     * @param bool $con_esquema  true = exige la columna nueva (precondicion); false = la omite (para medir el escenario solo).
     * @param array $fechas  Pisa las fechas de las dos ventas: ['local' => 'Y-m-d', 'fabrica' => 'Y-m-d'].
     * @return array
     */
    protected function armar_escenario($con_esquema = true, $fechas = [])
    {
        $this->dar_extension_multiempresa();

        if ($con_esquema) {
            $this->assert_esquema_cc();
        }

        $fecha_local = isset($fechas['local']) ? $fechas['local'] : self::FECHA_VENTA_LOCAL;
        $fecha_fabrica = isset($fechas['fabrica']) ? $fechas['fabrica'] : self::FECHA_VENTA_FABRICA;

        $this->en_fecha($fecha_local);

        $sucursal_fabrica = $this->crear_sucursal('Depósito Fábrica');
        $sucursal_local = $this->crear_sucursal('Local Centro');

        $caja_fabrica = $this->crear_caja_abierta('Caja Fábrica');
        $caja_local = $this->crear_caja_abierta('Caja Local');

        $unidad_fabrica = $this->crear_unidad('Fábrica', [$sucursal_fabrica->id], [$caja_fabrica->id]);
        $unidad_local = $this->crear_unidad('Local', [$sucursal_local->id], [$caja_local->id]);

        list($cliente, $cuenta) = $this->cliente_con_cuenta($this->usuario()->id, 'Juan');

        $articulo = $this->articulo_con_costo('zz Articulo de cuentas por unidad', 10, 100000);

        $this->e = [
            'sucursal_fabrica' => $sucursal_fabrica,
            'sucursal_local'   => $sucursal_local,
            'caja_fabrica'     => $caja_fabrica,
            'caja_local'       => $caja_local,
            'unidad_fabrica'   => (int) $unidad_fabrica['id'],
            'unidad_local'     => (int) $unidad_local['id'],
            'cliente'          => $cliente,
            'cuenta'           => $cuenta,
            'articulo'         => $articulo,
        ];

        $this->e['venta_b'] = $this->vender($cliente, $sucursal_local, 500, $fecha_local);
        $this->e['venta_a'] = $this->vender($cliente, $sucursal_fabrica, 1000, $fecha_fabrica);

        return $this->e;
    }

    /**
     * Venta a cuenta corriente por el endpoint real, en una sucursal y en una fecha.
     *
     * @param \App\Models\Client $cliente
     * @param \App\Models\Address $sucursal
     * @param float $monto  Total de la venta (una unidad al precio del monto).
     * @param string $fecha  'Y-m-d'.
     * @param \App\Models\Article|null $articulo  null = el del escenario.
     * @return \App\Models\Sale
     */
    protected function vender($cliente, $sucursal, $monto, $fecha, $articulo = null)
    {
        $articulo = is_null($articulo) ? (isset($this->e['articulo']) ? $this->e['articulo'] : $this->articulo_con_costo('zz Articulo cc '.uniqid(), 10, 100000)) : $articulo;

        $this->en_fecha($fecha);

        return $this->crear_venta(
            [$this->renglon($articulo, 1, $monto)],
            ['client_id' => $cliente->id, 'address_id' => $sucursal->id]
        );
    }

    /**
     * El movimiento de cuenta corriente (debito) de una venta.
     *
     * @param \App\Models\Sale $venta
     * @return \App\Models\CurrentAcount
     */
    protected function debito_de($venta)
    {
        $debito = CurrentAcount::where('sale_id', $venta->id)->whereNotNull('debe')->first();

        $this->assertNotNull($debito, 'La venta '.$venta->id.' no dejo su debito en la cuenta corriente.');

        return $debito;
    }

    // ------------------------------------------------------------------------------------------
    // Cobros, notas y saldo inicial por los endpoints reales
    // ------------------------------------------------------------------------------------------

    /**
     * Cuerpo de `POST api/current-acount/pago` de un cobro (o pago) en efectivo.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param \App\Models\Caja|null $caja
     * @param array $extra  Claves a pisar o sumar (business_unit_id, to_pay, to_pay_ids...).
     * @return array
     */
    protected function cuerpo_de_pago($cuenta, $monto, $caja, $extra = [])
    {
        return array_merge([
            'credit_account_id'              => $cuenta->id,
            'model_name'                     => $cuenta->model_name,
            'model_id'                       => $cuenta->model_id,
            'current_date'                   => true,
            'description'                    => 'Pago de cuentas por unidad',
            'created_at'                     => '',
            'haber'                          => $monto,
            'is_provisorio'                  => 0,
            'current_acount_payment_methods' => [$this->fila_de_pago('Efectivo', $monto, is_null($caja) ? null : $caja->id)],
            'to_pay'                         => null,
            'payment_plan_cuota'             => null,
        ], $extra);
    }

    /**
     * Cobra (o paga) por el endpoint real, en una fecha. NO exige un status: devuelve la respuesta para que cada test decida.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param \App\Models\Caja|null $caja
     * @param string $fecha  'Y-m-d'.
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cobrar($cuenta, $monto, $caja, $fecha, $extra = [])
    {
        $this->en_fecha($fecha);

        return $this->postJson('api/current-acount/pago', $this->cuerpo_de_pago($cuenta, $monto, $caja, $extra));
    }

    /**
     * Cobra y exige 201; devuelve el movimiento del pago.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param \App\Models\Caja|null $caja
     * @param string $fecha
     * @param array $extra
     * @return \App\Models\CurrentAcount
     */
    protected function cobrar_ok($cuenta, $monto, $caja, $fecha, $extra = [])
    {
        $respuesta = $this->cobrar($cuenta, $monto, $caja, $fecha, $extra);

        $respuesta->assertStatus(201);

        $pago = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertNotNull($pago, 'El POST de pago no dejo el movimiento.');

        return $pago;
    }

    /**
     * Nota de credito de monto libre por el endpoint real.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param string $fecha
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function nota_de_credito($cuenta, $monto, $fecha, $extra = [])
    {
        $this->en_fecha($fecha);

        return $this->postJson('api/current-acount/nota-credito', array_merge([
            'credit_account_id' => $cuenta->id,
            'model_name'        => $cuenta->model_name,
            'model_id'          => $cuenta->model_id,
            'form'              => ['nota_credito' => $monto, 'description' => 'NC de cuentas por unidad'],
        ], $extra));
    }

    /**
     * Nota de debito manual por el endpoint real.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param string $fecha
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function nota_de_debito($cuenta, $monto, $fecha, $extra = [])
    {
        $this->en_fecha($fecha);

        return $this->postJson('api/current-acount/nota-debito', array_merge([
            'credit_account_id' => $cuenta->id,
            'model_name'        => $cuenta->model_name,
            'model_id'          => $cuenta->model_id,
            'description'       => 'ND de cuentas por unidad',
            'debe'              => $monto,
        ], $extra));
    }

    /**
     * Saldo inicial por el endpoint real (en el debe).
     *
     * @param \App\Models\CreditAccount $cuenta
     * @param float $monto
     * @param array $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function saldo_inicial_de($cuenta, $monto, $extra = [])
    {
        return $this->postJson('api/current-acount/saldo-inicial', array_merge([
            'credit_account_id' => $cuenta->id,
            'model_name'        => $cuenta->model_name,
            'model_id'          => $cuenta->model_id,
            'is_for_debe'       => true,
            'saldo_inicial'     => $monto,
        ], $extra));
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas
    // ------------------------------------------------------------------------------------------

    /**
     * Pide el saldo por unidad de una cuenta por el endpoint real.
     *
     * @param int $credit_account_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_saldos($credit_account_id)
    {
        return $this->getJson('api/business-units/credit-account/'.$credit_account_id.'/saldos');
    }

    /**
     * Exige 200 y verifica los saldos por unidad de una cuenta: `[nombre_de_unidad => saldo]` (Fabrica, Local...), mas
     * `sin_unidad` y `consolidado`. Ademas verifica SIEMPRE que el consolidado sea el saldo de siempre (`credit_accounts.saldo` y
     * el saldo del ultimo movimiento de la cadena, sumada en el test) y que `sin_unidad` sea consolidado - suma de unidades.
     *
     * @param int $credit_account_id
     * @param array $esperado  ['Fábrica' => 700, 'Local' => 500, 'sin_unidad' => 0, 'consolidado' => 1200]
     * @param string $contexto
     * @return array  El cuerpo JSON.
     */
    protected function assert_saldos($credit_account_id, $esperado, $contexto = '')
    {
        $respuesta = $this->pedir_saldos($credit_account_id);

        $respuesta->assertStatus(200);

        $cuerpo = $respuesta->json();

        $por_nombre = [];
        $suma = 0.0;

        foreach ($cuerpo['unidades'] as $unidad) {
            $por_nombre[$unidad['name']] = (float) $unidad['saldo'];
            $suma += (float) $unidad['saldo'];
        }

        foreach ($esperado as $clave => $valor) {

            if ($clave === 'sin_unidad' || $clave === 'consolidado') {
                $this->assertEqualsWithDelta($valor, (float) $cuerpo[$clave], self::CENTAVO, $contexto.': '.$clave);
                continue;
            }

            $this->assertArrayHasKey($clave, $por_nombre, $contexto.': la respuesta no trae la unidad '.$clave);
            $this->assertEqualsWithDelta($valor, $por_nombre[$clave], self::CENTAVO, $contexto.': saldo de '.$clave);
        }

        $saldo_de_la_cuenta = (float) DB::table('credit_accounts')->where('id', $credit_account_id)->value('saldo');
        $saldo_de_la_cadena = $this->assert_cadena_cierra($credit_account_id, $contexto);

        $this->assertEqualsWithDelta($saldo_de_la_cuenta, (float) $cuerpo['consolidado'], self::CENTAVO, $contexto.': el consolidado es credit_accounts.saldo');
        $this->assertEqualsWithDelta($saldo_de_la_cadena, (float) $cuerpo['consolidado'], self::CENTAVO, $contexto.': el consolidado es el saldo del ultimo movimiento');
        $this->assertEqualsWithDelta((float) $cuerpo['consolidado'] - $suma, (float) $cuerpo['sin_unidad'], self::CENTAVO, $contexto.': sin_unidad = consolidado - suma de las unidades');

        return $cuerpo;
    }

    /**
     * Foto del estado de imputacion de un debito: `status` y `pagandose`.
     *
     * @param \App\Models\CurrentAcount $debito
     * @return array  ['status' => ..., 'pagandose' => float]
     */
    protected function estado_de($debito)
    {
        $fila = DB::table('current_acounts')->where('id', $debito->id)->first();

        return ['status' => $fila->status, 'pagandose' => (float) $fila->pagandose];
    }

    /**
     * Exige el estado de imputacion de un debito.
     *
     * @param \App\Models\CurrentAcount $debito
     * @param string $status
     * @param float $pagandose
     * @param string $contexto
     * @return void
     */
    protected function assert_imputacion($debito, $status, $pagandose, $contexto)
    {
        $estado = $this->estado_de($debito);

        $this->assertSame($status, $estado['status'], $contexto.': status del debito '.$debito->id);
        $this->assertEqualsWithDelta($pagandose, $estado['pagandose'], self::CENTAVO, $contexto.': pagandose del debito '.$debito->id);
    }

    /**
     * Filas de `pagado_por` de un pago: `[[debe_id, pagado], ...]` ordenadas por debe_id.
     *
     * @param int $haber_id
     * @return array
     */
    protected function imputaciones_de($haber_id)
    {
        $filas = DB::table('pagado_por')->where('haber_id', $haber_id)->orderBy('debe_id')->get();

        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[] = [(int) $fila->debe_id, (float) $fila->pagado];
        }

        return $resultado;
    }

    /**
     * Foto de lo que un POST rechazado NO tiene que haber escrito: filas de movimientos de cuenta, de caja y de imputaciones.
     *
     * @return array
     */
    protected function foto_de_escrituras()
    {
        return [
            'current_acounts'  => DB::table('current_acounts')->count(),
            'movimiento_cajas' => DB::table('movimiento_cajas')->count(),
            'pagado_por'       => DB::table('pagado_por')->count(),
            'saldo_cuenta'     => isset($this->e['cuenta']) ? (float) DB::table('credit_accounts')->where('id', $this->e['cuenta']->id)->value('saldo') : null,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Otros dueños, proveedores y escritura en la base
    // ------------------------------------------------------------------------------------------

    /**
     * Crea una unidad de negocio de OTRO dueño directo en la base (el endpoint solo opera sobre el dueño de la sesion).
     *
     * @param int $user_id
     * @param string $nombre
     * @return int  id de la unidad.
     */
    protected function unidad_de_otro_duenio($user_id, $nombre = 'Unidad ajena')
    {
        return (int) DB::table('business_units')->insertGetId([
            'user_id'    => $user_id,
            'name'       => $nombre,
            'color'      => '#ff3b30',
            'created_at' => '2026-11-01 00:00:00',
            'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    /**
     * Compra a proveedor a cuenta corriente sembrada directo (la unidad de la compra sale de su sucursal): la compra, su
     * debito en la cuenta del proveedor y el recalculo de saldos. El alta de compras no es lo que mide c3.
     *
     * @param \App\Models\Provider $proveedor
     * @param \App\Models\Address $sucursal
     * @param float $monto
     * @param string $fecha  'Y-m-d'.
     * @return \App\Models\CurrentAcount  El debito.
     */
    protected function sembrar_compra_a_cuenta($proveedor, $sucursal, $monto, $fecha)
    {
        $cuenta = $this->cuenta_corriente_de('provider', $proveedor->id);

        $compra = ProviderOrder::create([
            'user_id'     => $this->usuario()->id,
            'provider_id' => $proveedor->id,
            'address_id'  => $sucursal->id,
            'total'       => $monto,
            'moneda_id'   => 1,
            'created_at'  => $fecha.' 10:00:00',
        ]);

        $debito = $this->movimiento($cuenta, [
            'provider_order_id' => $compra->id,
            'detalle'           => 'Compra N°'.$compra->id,
            'debe'              => $monto,
            'status'            => 'sin_pagar',
            'created_at'        => $fecha.' 10:00:00',
        ]);

        CurrentAcountHelper::checkSaldos($cuenta->id);

        return $debito->fresh();
    }

    /**
     * Sentencias SQL que ejecuta un bloque.
     *
     * @param callable $bloque
     * @return array
     */
    protected function sql_de($bloque)
    {
        $consultas = [];
        $grabando = true;

        DB::listen(function ($consulta) use (&$consultas, &$grabando) {

            if ($grabando) {
                $consultas[] = $consulta->sql;
            }
        });

        $bloque();

        $grabando = false;

        return $consultas;
    }

    /**
     * Sentencias de una lista que coinciden con una expresion regular (sin delimitadores).
     *
     * @param array $consultas
     * @param string $patron
     * @return array
     */
    protected function sentencias_que_tocan(array $consultas, $patron)
    {
        $coinciden = [];

        foreach ($consultas as $sql) {

            if (preg_match('/'.$patron.'/i', $sql)) {
                $coinciden[] = $sql;
            }
        }

        return $coinciden;
    }

    /**
     * Nodo de un arbol de cuentas por codigo (recorre los hijos).
     *
     * @param array $nodos
     * @param string $codigo
     * @return array|null
     */
    protected function nodo_de_cuenta($nodos, $codigo)
    {
        foreach ($nodos as $nodo) {

            if ((string) $nodo['code'] === $codigo) {
                return $nodo;
            }

            if (!empty($nodo['children'])) {

                $hijo = $this->nodo_de_cuenta($nodo['children'], $codigo);

                if (!is_null($hijo)) {
                    return $hijo;
                }
            }
        }

        return null;
    }
}
