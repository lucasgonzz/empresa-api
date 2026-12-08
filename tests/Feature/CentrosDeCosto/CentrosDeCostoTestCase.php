<?php

namespace Tests\Feature\CentrosDeCosto;

use App\Models\ExtencionEmpresa;
use App\Models\Expense;
use App\Models\ProviderOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Contabilidad\ContabilidadTestCase;

/**
 * Base comun de los tests de "Centros de costo y multi-imputacion" (mision centros-de-costo, d1).
 *
 * Extiende `ContabilidadTestCase` (fecha fija 01/06/2030, `activar_contabilidad`, `procesar`,
 * `conciliar`, `compra_con_factura`, `crear_caja_abierta`, `crear_concepto_de_gasto`,
 * `lineas_por_cuenta`...) y suma lo propio de la mision: extension `centros_de_costo`, centros de
 * costo, gastos y compras con distribucion y lectura de los renglones de asiento por centro.
 *
 * CONTRATO DE LA API QUE FIJAN ESTOS TESTS (el plan no define las claves JSON de las respuestas; los
 * mensajes y las rutas son los del plan, seccion 2.3 y 2.4)
 *  - Clave de entrada en `POST|PUT api/expense` y `POST|PUT api/provider-order`:
 *    `cost_center_allocations: [{cost_center_id, percentage} | {cost_center_id, amount}]`.
 *  - `GET api/cost-center`                       -> `models`: id, code, name, is_active (activos e inactivos).
 *  - `POST|PUT api/cost-center`                  -> `model` (fullModel): id, code, name, is_active.
 *  - `GET api/cost-center-allocations/{tipo}/{id}` -> `models`: una fila por centro, en el orden en que se
 *    guardaron, con cost_center_id, percentage, amount e `imputed_amount` (lo que le toca hoy al centro).
 *  - `GET api/cost-center-report?desde&hasta`    -> `models` (cost_center_id, code, name, moneda_id, gastos,
 *    compras, total) y `totales_por_moneda` ({moneda_id: {gastos, compras, total}}).
 *  - `GET api/contabilidad/resultados-por-centro` -> `models` (cost_center_id|null, code, name, ingresos,
 *    egresos, resultado) y `total` (ingresos, egresos, resultado).
 *  - `GET api/contabilidad/mayor|estado-de-resultados` aceptan `cost_center_id` (0 = sin centro).
 *  - `GET api/contabilidad/diario` trae `cost_center_id` en cada renglon (`lines[]`).
 *  - Errores de validacion: 422 con `message`.
 *
 * ESCENARIO BASE DE LOS CA CONTABLES (`escenario_base()`): dueño con `contabilidad` y `centros_de_costo`,
 * centros HEL "Helados" y POL "Polvos", concepto de gasto "Luz" y caja abierta "Mostrador".
 *
 * Los centros y las distribuciones de los tests de gastos, compras y asientos se siembran directo en
 * las tablas nuevas (con `exigir_esquema()` antes, que da un mensaje claro si la migracion falta) para
 * que cada test caiga por SU criterio y no por la falta del ABM. El ABM se mide solo en `1_Abm`.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
abstract class CentrosDeCostoTestCase extends ContabilidadTestCase
{
    /** Slug de la extension nueva. */
    const SLUG_CENTROS = 'centros_de_costo';

    /** Mensaje exacto del middleware cuando falta la extension. */
    const MENSAJE_SIN_EXTENSION = 'No tenés acceso a esta funcionalidad. Extensión requerida: centros_de_costo';

    /** Mensaje exacto cuando se manda una imputacion sin la extension (plan 2.4). */
    const MENSAJE_NO_HABILITADO = 'Los centros de costo no están habilitados para tu comercio.';

    /** Mensaje exacto de un centro inexistente o ajeno (plan 2.4). */
    const MENSAJE_CENTRO_INVALIDO = 'Elegí un centro de costo válido en cada renglón.';

    // ------------------------------------------------------------------------------------------
    // Esquema y extension
    // ------------------------------------------------------------------------------------------

    /**
     * Falla con un mensaje claro si falta el esquema de la mision (las dos tablas y la bandera por
     * documento). Es la precondicion de los tests que miden "cero SQL" y "no cambia nada": sin el
     * esquema esas mediciones pasarian por la razon equivocada (nada que consultar).
     *
     * @return void
     */
    protected function exigir_esquema()
    {
        $this->assertTrue(Schema::hasTable('cost_centers'), 'Falta la tabla cost_centers (migracion de la mision).');
        $this->assertTrue(Schema::hasTable('cost_center_allocations'), 'Falta la tabla cost_center_allocations (migracion de la mision).');
        $this->assertTrue(Schema::hasColumn('expenses', 'cost_center_allocated'), 'Falta la columna expenses.cost_center_allocated (migracion de la mision).');
        $this->assertTrue(Schema::hasColumn('provider_orders', 'cost_center_allocated'), 'Falta la columna provider_orders.cost_center_allocated (migracion de la mision).');
    }

    /**
     * Le da la extension `centros_de_costo` a un dueño (la crea en el catalogo si falta) y limpia el gate
     * de contabilidad.
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function dar_extension_centros($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_CENTROS)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_CENTROS,
                'name' => 'Centros de costo',
            ]);
        }

        $user->extencions()->syncWithoutDetaching([$extension->id]);

        $this->olvidar_el_gate();
    }

    /**
     * Le saca la extension `centros_de_costo` a un dueño (precondicion de los tests "sin extension").
     *
     * @param \App\Models\User|null $user  null = dueño del fixture.
     * @return void
     */
    protected function quitar_extension_centros($user = null)
    {
        $user = is_null($user) ? $this->usuario() : $user;

        $extension = ExtencionEmpresa::where('slug', self::SLUG_CENTROS)->first();

        if (!is_null($extension)) {
            $user->extencions()->detach($extension->id);
        }

        $this->olvidar_el_gate();
    }

    // ------------------------------------------------------------------------------------------
    // Escenario
    // ------------------------------------------------------------------------------------------

    /**
     * Escenario base de los CA contables: contabilidad activada, extension de centros, centros HEL y
     * POL, concepto "Luz" y caja "Mostrador".
     *
     * @return array  [centro HEL, centro POL, concepto Luz, caja Mostrador]
     */
    protected function escenario_base()
    {
        $this->exigir_esquema();

        $this->activar_contabilidad();
        $this->dar_extension_centros();

        $hel = $this->crear_centro('HEL', 'Helados');
        $pol = $this->crear_centro('POL', 'Polvos');
        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');

        return [$hel, $pol, $luz, $caja];
    }

    /**
     * Siembra un centro de costo directo en la tabla (no por el ABM).
     *
     * @param string $code
     * @param string $name
     * @param int $activo  1 = activo, 0 = desactivado.
     * @param int|null $user_id  null = dueño del fixture.
     * @return object  Fila de `cost_centers` (id, user_id, code, name, is_active).
     */
    protected function crear_centro($code, $name, $activo = 1, $user_id = null)
    {
        $this->assertTrue(Schema::hasTable('cost_centers'), 'Falta la tabla cost_centers (migracion de la mision).');

        $id = DB::table('cost_centers')->insertGetId([
            'user_id'    => is_null($user_id) ? $this->usuario()->id : $user_id,
            'code'       => $code,
            'name'       => $name,
            'is_active'  => $activo,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('cost_centers')->where('id', $id)->first();
    }

    /**
     * Crea otro dueño (usuario sin `owner_id`) para probar que un centro ajeno no se ve ni se usa.
     *
     * @return \App\Models\User
     */
    protected function otro_duenio()
    {
        return User::create([
            'name'         => 'Otro dueño de centros '.uniqid(),
            'company_name' => 'Otro comercio',
            'email'        => 'otro-duenio-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
        ]);
    }

    /**
     * Renglon de distribucion por porcentaje o por importe, como lo manda la SPA.
     *
     * @param object $centro  Fila de `cost_centers`.
     * @param float|null $porcentaje
     * @param float|null $importe
     * @return array
     */
    protected function imputacion($centro, $porcentaje = null, $importe = null)
    {
        $fila = ['cost_center_id' => $centro->id];

        if (!is_null($porcentaje)) {
            $fila['percentage'] = $porcentaje;
        }

        if (!is_null($importe)) {
            $fila['amount'] = $importe;
        }

        return $fila;
    }

    // ------------------------------------------------------------------------------------------
    // Gastos
    // ------------------------------------------------------------------------------------------

    /**
     * Payload de un gasto pagado en efectivo de una caja, con o sin distribucion.
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto  Total pagado (IVA incluido).
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @param array|null $imputaciones  null = sin la clave.
     * @param string|null $fecha  'Y-m-d H:i:s'; null = ahora (reloj fijo del test).
     * @return array
     */
    protected function payload_de_gasto($concepto, $monto, $iva, $caja, $imputaciones = null, $fecha = null)
    {
        $payload = [
            'expense_concept_id' => $concepto->id,
            'amount'             => $monto,
            'moneda_id'          => 1,
            'importe_iva'        => $iva,
            'observations'       => 'Gasto de la suite de centros de costo',
            'created_at'         => is_null($fecha) ? \Carbon\Carbon::now()->format('Y-m-d H:i:s') : $fecha,
            'payment_methods'    => [[
                'current_acount_payment_method_id' => $this->metodo_de_pago('Efectivo')->id,
                'amount'                           => $monto,
                'caja_id'                          => $caja->id,
            ]],
        ];

        if (!is_null($imputaciones)) {
            $payload['cost_center_allocations'] = $imputaciones;
        }

        return $payload;
    }

    /**
     * `POST api/expense` con distribucion (devuelve la respuesta cruda para medir 201 y 422).
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @param array|null $imputaciones
     * @param string|null $fecha
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_gasto($concepto, $monto, $iva, $caja, $imputaciones = null, $fecha = null)
    {
        $this->avanzar_reloj();

        return $this->postJson('api/expense', $this->payload_de_gasto($concepto, $monto, $iva, $caja, $imputaciones, $fecha));
    }

    /**
     * Gasto creado con distribucion (201 exigido) y devuelto como modelo.
     *
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @param array|null $imputaciones
     * @param string|null $fecha
     * @return \App\Models\Expense
     */
    protected function gasto_con_centros($concepto, $monto, $iva, $caja, $imputaciones = null, $fecha = null)
    {
        $respuesta = $this->postear_gasto($concepto, $monto, $iva, $caja, $imputaciones, $fecha);

        $respuesta->assertStatus(201);

        $gasto = Expense::find($respuesta->json('model.id'));

        $this->assertNotNull($gasto, 'El POST no dejo el gasto.');

        return $gasto;
    }

    /**
     * `PUT api/expense/{id}` con el payload entero del gasto (con o sin la clave de distribucion).
     *
     * @param \App\Models\Expense $gasto
     * @param \App\Models\ExpenseConcept $concepto
     * @param float $monto
     * @param float $iva
     * @param \App\Models\Caja $caja
     * @param array|null $imputaciones  null = sin la clave.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_gasto($gasto, $concepto, $monto, $iva, $caja, $imputaciones = null)
    {
        $this->avanzar_reloj();

        $payload = $this->payload_de_gasto($concepto, $monto, $iva, $caja, $imputaciones, $gasto->created_at->format('Y-m-d H:i:s'));

        /* El PUT de gastos no remanda los medios de pago (Gasto_Test del modulo contable). */
        unset($payload['payment_methods']);

        return $this->putJson('api/expense/'.$gasto->id, $payload);
    }

    // ------------------------------------------------------------------------------------------
    // Compras
    // ------------------------------------------------------------------------------------------

    /**
     * Payload de una compra en pesos de UN articulo al 21% de IVA, en modo de facturacion automatico
     * (la compra arma sola su factura con el IVA y el total sale de ahi): neto 10.000 -> IVA 2.100 ->
     * total 12.100 apenas se guarda.
     *
     * @param \App\Models\Provider $proveedor
     * @param \App\Models\Article $articulo  Articulo con `iva_id` del 21%.
     * @param float $neto  Costo unitario sin IVA (cantidad 1).
     * @param array|null $imputaciones  null = sin la clave.
     * @return array
     */
    protected function payload_de_compra($proveedor, $articulo, $neto, $imputaciones = null)
    {
        $payload = [
            'provider_id'                            => $proveedor->id,
            'address_id'                             => $this->sucursal()->id,
            'modo_facturacion'                       => 'automatico',
            'update_prices'                          => 0,
            'update_stock'                           => 0,
            'total_with_iva'                         => 1,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => 1,
            'generate_current_acount'                => 1,
            'total_from_provider_order_afip_tickets' => 0,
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
        ];

        if (!is_null($imputaciones)) {
            $payload['cost_center_allocations'] = $imputaciones;
        }

        return $payload;
    }

    /**
     * Articulo propio con una alicuota de IVA dada para las compras del escenario.
     *
     * @param string $porcentaje  Alicuota como esta en la tabla `ivas` ('21', '0'...).
     * @return \App\Models\Article
     */
    protected function articulo_con_iva($porcentaje)
    {
        $iva = DB::table('ivas')->where('percentage', $porcentaje)->first();

        $this->assertNotNull($iva, 'La base de testing tiene que tener la alicuota '.$porcentaje.'.');

        return $this->crear_articulo('zz Articulo de compra con centros '.uniqid(), [
            'cost'   => 100,
            'stock'  => 0,
            'iva_id' => $iva->id,
        ]);
    }

    /**
     * Articulo propio al 21% de IVA para las compras del escenario.
     *
     * @return \App\Models\Article
     */
    protected function articulo_al_21()
    {
        return $this->articulo_con_iva('21');
    }

    /**
     * Caja propia en dolares con turno abierto (para un gasto en dolares).
     *
     * @param string $nombre
     * @return \App\Models\Caja
     */
    protected function crear_caja_en_dolares($nombre)
    {
        $caja = \App\Models\Caja::create([
            'name'      => $nombre,
            'num'       => (int) \App\Models\Caja::max('num') + 1,
            'user_id'   => $this->usuario()->id,
            'saldo'     => 0,
            'moneda_id' => 2,
        ]);

        (new \App\Http\Controllers\Helpers\caja\CajaAperturaHelper($caja->id))->abrir_caja();

        return $caja->fresh();
    }

    /**
     * `POST api/provider-order` de neto 10.000 (total 12.100) con distribucion; respuesta cruda.
     *
     * @param \App\Models\Provider $proveedor
     * @param \App\Models\Article $articulo
     * @param array|null $imputaciones
     * @param float $neto  Costo unitario sin IVA (cantidad 1); 10.000 por defecto.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_compra($proveedor, $articulo, $imputaciones = null, $neto = 10000)
    {
        $this->avanzar_reloj();

        return $this->postJson('api/provider-order', $this->payload_de_compra($proveedor, $articulo, $neto, $imputaciones));
    }

    /**
     * Compra de total 12.100 creada con distribucion (201 exigido).
     *
     * @param \App\Models\Provider $proveedor
     * @param \App\Models\Article $articulo
     * @param array|null $imputaciones
     * @return \App\Models\ProviderOrder
     */
    protected function compra_con_centros($proveedor, $articulo, $imputaciones = null)
    {
        $respuesta = $this->postear_compra($proveedor, $articulo, $imputaciones);

        $respuesta->assertStatus(201);

        $compra = ProviderOrder::find($respuesta->json('model.id'));

        $this->assertNotNull($compra, 'El POST no dejo la compra.');
        $this->assertEqualsWithDelta(12100, (float) $compra->total, self::DELTA, 'Precondicion: la compra del escenario tiene total 12.100.');

        return $compra;
    }

    /**
     * Ids de las facturas de compra (`provider_order_afip_tickets`) de una compra. En modo automatico la
     * compra arma sola su factura principal con el IVA.
     *
     * @param \App\Models\ProviderOrder $compra
     * @return array
     */
    protected function facturas_de($compra)
    {
        return DB::table('provider_order_afip_tickets')
            ->where('provider_order_id', $compra->id)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Filas de distribucion de un documento, en el orden en que se guardaron.
     *
     * @param string $tipo  'expense' | 'provider_order'
     * @param int $id
     * @return \Illuminate\Support\Collection
     */
    protected function filas_de_imputacion($tipo, $id)
    {
        return DB::table('cost_center_allocations')
            ->where('allocatable_type', $tipo)
            ->where('allocatable_id', $id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Cantidad de filas de las tablas que un 422 no puede tocar (gastos, movimientos de caja,
     * distribuciones, compras y movimientos de cuenta corriente).
     *
     * @return array
     */
    protected function foto_de_documentos()
    {
        return [
            'expenses'                => DB::table('expenses')->count(),
            'movimiento_cajas'        => DB::table('movimiento_cajas')->count(),
            'cost_center_allocations' => DB::table('cost_center_allocations')->count(),
            'provider_orders'         => DB::table('provider_orders')->count(),
            'current_acounts'         => DB::table('current_acounts')->count(),
        ];
    }

    /**
     * Renglones de un asiento con su centro, ordenados por cuenta, centro y debe/haber:
     * `[['code' => ..., 'name' => ..., 'debit' => ..., 'credit' => ..., 'centro' => 'HEL'|null], ...]`.
     *
     * @param int $asiento_id
     * @return array
     */
    protected function lineas_con_centro($asiento_id)
    {
        $filas = DB::table('journal_entry_lines as l')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.accounting_account_id')
            ->leftJoin('cost_centers as c', 'c.id', '=', 'l.cost_center_id')
            ->where('l.journal_entry_id', $asiento_id)
            ->orderBy('l.id')
            ->get(['a.code', 'a.name', 'l.debit', 'l.credit', 'c.code as centro']);

        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[] = [
                'code'   => $fila->code,
                'name'   => $fila->name,
                'debit'  => round((float) $fila->debit, 2),
                'credit' => round((float) $fila->credit, 2),
                'centro' => $fila->centro,
            ];
        }

        usort($resultado, function ($a, $b) {
            return strcmp($a['code'].'|'.(string) $a['centro'], $b['code'].'|'.(string) $b['centro']);
        });

        return $resultado;
    }

    /**
     * Saldo (debe - haber) de una cuenta SOLO de los renglones de un centro (todos los asientos:
     * originales, contraasientos y nuevos).
     *
     * @param int $cuenta_id
     * @param int|null $centro_id  null = renglones sin centro.
     * @return float
     */
    protected function saldo_de_cuenta_por_centro($cuenta_id, $centro_id)
    {
        $query = DB::table('journal_entry_lines')->where('accounting_account_id', $cuenta_id);

        if (is_null($centro_id)) {
            $query->whereNull('cost_center_id');
        } else {
            $query->where('cost_center_id', $centro_id);
        }

        $fila = $query->selectRaw('COALESCE(SUM(debit), 0) as debe, COALESCE(SUM(credit), 0) as haber')->first();

        return round((float) $fila->debe - (float) $fila->haber, 2);
    }

    /**
     * Eventos contables pendientes (sin procesar) de un documento.
     *
     * @param string $tipo  Nombre de la tabla del origen (`expenses`, `provider_orders`...).
     * @param int $id
     * @return int
     */
    protected function eventos_pendientes_de($tipo, $id)
    {
        return DB::table('accounting_events')
            ->where('source_type', $tipo)
            ->where('source_id', $id)
            ->whereNull('processed_at')
            ->count();
    }

    /**
     * Estado de resultados por el endpoint real (`GET api/contabilidad/estado-de-resultados`). Lo usa
     * `8_Resultados_por_centro_Test`: el helper vive en LibrosYCierreTestCase y esta base no lo hereda.
     *
     * @param string $desde
     * @param string $hasta
     * @return array
     */
    protected function estado_de_resultados($desde, $hasta)
    {
        $respuesta = $this->getJson('api/contabilidad/estado-de-resultados?desde='.$desde.'&hasta='.$hasta);

        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    /**
     * Ejecuta un bloque con un listener de SQL y devuelve las sentencias que vio.
     *
     * @param callable $bloque
     * @return array  Textos de las sentencias.
     */
    protected function sql_de($bloque)
    {
        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $bloque();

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
}
