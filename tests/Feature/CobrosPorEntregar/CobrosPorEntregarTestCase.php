<?php

namespace Tests\Feature\CobrosPorEntregar;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\AperturaCaja;
use App\Models\Article;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\MovimientoCaja;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Base común de los tests de ACEPTACIÓN de la misión soporte-t211-m85 (ticket #211, San Cayetano):
 * "contar en la caja del día lo cobrado de las ventas pendientes de entrega".
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUÉ SE PRUEBA (PLAN.md §2 y §6)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  El comercio gana una opción propia, `users.cobros_por_entregar_en_fecha_de_cobro` (apagada por
 *  defecto). Con la opción PRENDIDA:
 *
 *    1. Una venta de CONTADO con fecha de entrega (`terminada = 0`) cuenta en el día en que se vende
 *       (Ventas del día, Flujo de caja y caja vieja), y marcarla entregada no mueve ningún día.
 *    2. En una venta a CUENTA CORRIENTE lo cobrado al vender entra por "Cobrar una parte ahora"
 *       (`cobro_al_vender`) SIN necesitar un programa de puntos, y queda marcado en
 *       `current_acounts.cobro_al_vender_sale_id`; lo demás entra el día real en que se cobra.
 *    3. Tesorería (`movimiento_cajas`) no cambia: ya fecha el día real de cada cobro.
 *
 *  Con la opción APAGADA todo se comporta exactamente como antes (CA1).
 *
 *  Todo se mide contra los endpoints REALES (`POST api/sale`, `PUT api/sale-set-terminada/{id}`,
 *  `POST api/current-acount/pago`, `DELETE api/sale/{id}`, `GET api/reportes/flujo-caja`,
 *  `GET api/sale/from-date/ventas/{d}`, `GET api/report/from-date/{d}/0/{emp}`) y se lee el estado
 *  resultante de la BASE. Nunca se llama a un helper nuevo para armar el escenario ni para conocer
 *  el resultado: la única escritura directa es la de la opción (`prender_opcion()`), que equivale a
 *  que el dueño tilde el control de Configuración.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  FECHAS DEL ESCENARIO
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  Lunes 14/12/2026 10:00 (venta o anticipo), martes 15/12/2026, miércoles 16/12/2026 09:00 (entrega).
 *  El reloj se mueve SIEMPRE con `fijar_reloj_en()` de `EscenariosDePlata`.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  POR QUÉ ESTOS TESTS FALLAN HOY (antes de implementar)
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  La columna `users.cobros_por_entregar_en_fecha_de_cobro` y `current_acounts.cobro_al_vender_sale_id`
 *  no existen todavía, `terminada = 1` filtra los reportes, y `CobroAlVenderHelper::validar()` rechaza
 *  el cobro al vender sin programa de puntos. `exigir_columna()` convierte la primera falta en un
 *  mensaje que lo dice con todas las letras, en vez de un error de SQL.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
abstract class CobrosPorEntregarTestCase extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Columna nueva de `users` con la opción del comercio. */
    const COLUMNA = 'cobros_por_entregar_en_fecha_de_cobro';

    /** Columna nueva de `current_acounts` con la marca del pago hecho por "Cobrar una parte ahora". */
    const COLUMNA_MARCA = 'cobro_al_vender_sale_id';

    /** Lunes: día de la venta y del anticipo. */
    const LUNES = '2026-12-14';

    /** Martes: día de un eventual segundo cobro antes de entregar. */
    const MARTES = '2026-12-15';

    /** Miércoles: día de la entrega programada y del cobro del saldo. */
    const MIERCOLES = '2026-12-16';

    /** Total de la venta de referencia: $1.000.000. */
    const TOTAL = 1000000;

    /** Anticipo cobrado al vender: $400.000. */
    const ANTICIPO = 400000;

    /** Saldo que queda en cuenta corriente: $600.000. */
    const SALDO = 600000;

    /** Tolerancia para comparar importes. */
    const DELTA = 0.01;

    /** Mensaje de hoy del 422 cuando se manda `cobro_al_vender` sin programa de puntos. */
    const MENSAJE_SIN_PROGRAMA = 'El cobro al vender requiere un programa activo que dé puntos según el medio de pago.';

    /**
     * Dueño del comercio de prueba (el usuario del fixture).
     *
     * @var \App\Models\User
     */
    protected $dueno;

    /**
     * Cliente con cuenta corriente del fixture.
     *
     * @var \App\Models\Client
     */
    protected $cliente_cc;

    /**
     * Saldo de la cuenta corriente del cliente ANTES de cada escenario: los saldos se miden como
     * diferencia contra este valor para no depender de lo que traiga el fixture.
     *
     * @var float
     */
    protected $saldo_base_cc = 0.0;

    /**
     * Prepara el comercio: sin reloj fijado, con la extensión de fecha de entrega, con la opción
     * apagada (estado de fábrica) y con la cuenta corriente del cliente creada y su saldo medido.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(null);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->assertNotNull($this->dueno, 'Falta el usuario del fixture.');

        $this->dar_extension_de_fecha_de_entrega();

        $this->cliente_cc = Client::where('name', TestingFerreteriaSeeder::CLIENTE_CC)
                                    ->where('user_id', $this->dueno->id)
                                    ->first();

        $this->assertNotNull($this->cliente_cc, 'Falta el cliente con cuenta corriente del fixture.');

        $this->saldo_base_cc = $this->saldo_bruto_cc();
    }

    /**
     * Libera lo que dejaron los escenarios de plata y suelta el reloj.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        Carbon::setTestNow(null);

        parent::tearDown();
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Opción del comercio y fixture
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Falla con un mensaje claro si la columna todavía no existe (motivo esperado del rojo).
     *
     * @param  string  $tabla
     * @param  string  $columna
     * @return void
     */
    protected function exigir_columna($tabla, $columna)
    {
        $this->assertTrue(
            Schema::hasColumn($tabla, $columna),
            'La columna '.$tabla.'.'.$columna.' todavía no existe: falta la migración de la misión.'
        );
    }

    /**
     * Prende o apaga la opción del dueño escribiendo la columna directo (equivale al tilde de
     * Configuración; los tests de activación usan el endpoint real, ver `6_…`).
     *
     * @param  int  $valor  1 = prendida, 0 = apagada.
     * @return void
     */
    protected function prender_opcion($valor = 1)
    {
        $this->exigir_columna('users', self::COLUMNA);

        DB::table('users')->where('id', $this->dueno->id)->update([self::COLUMNA => $valor]);
    }

    /**
     * El valor crudo de la opción de un usuario, leído de la base.
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        $this->exigir_columna('users', self::COLUMNA);

        return (int) DB::table('users')->where('id', $user_id)->value(self::COLUMNA);
    }

    /**
     * Le da al comercio la extensión `ventas_con_fecha_de_entrega` (sin ella una venta con fecha de
     * entrega nace terminada) y recarga al usuario autenticado para que la vea.
     *
     * @return void
     */
    protected function dar_extension_de_fecha_de_entrega()
    {
        $extencion = ExtencionEmpresa::where('slug', 'ventas_con_fecha_de_entrega')->first();

        if (is_null($extencion)) {
            // forceCreate: el modelo no declara $fillable.
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => 'ventas_con_fecha_de_entrega',
                'name' => 'Ventas con fecha de entrega',
            ]);
        }

        $user = User::find($this->dueno->id);

        $user->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->actuar_como($this->dueno);
    }

    /**
     * Pasa a actuar como la persona indicada, con el usuario fresco de la base (extensiones y
     * permisos incluidos) y sin la sesión del request anterior.
     *
     * @param  \App\Models\User  $persona
     * @return \App\Models\User
     */
    protected function actuar_como($persona)
    {
        session()->forget(['auth_user', 'owner']);

        $this->app['auth']->forgetGuards();

        $fresco = User::find($persona->id);

        $this->actingAs($fresco, 'web');

        return $fresco;
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Reloj
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Lunes 14/12/2026 a las 10:00.
     *
     * @return void
     */
    protected function en_lunes()
    {
        $this->fijar_reloj_en(self::LUNES.' 10:00:00');
    }

    /**
     * Martes 15/12/2026 a las 10:00.
     *
     * @return void
     */
    protected function en_martes()
    {
        $this->fijar_reloj_en(self::MARTES.' 10:00:00');
    }

    /**
     * Miércoles 16/12/2026 a las 09:00.
     *
     * @return void
     */
    protected function en_miercoles()
    {
        $this->fijar_reloj_en(self::MIERCOLES.' 09:00:00');
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Ventas (siempre por POST api/sale)
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Venta de CONTADO con fecha de entrega el miércoles, cobrada por la caja y el medio indicados.
     * Verifica que nazca pendiente de entrega (`terminada = 0`): si no, el fixture está roto.
     *
     * @param  float   $total
     * @param  array   $overrides  Claves del payload a pisar (ej. `address_id`, `employee_id`).
     * @param  string  $caja_nombre
     * @param  string  $medio_nombre
     * @return \App\Models\Sale
     */
    protected function vender_contado_pendiente($total = self::TOTAL, $overrides = [], $caja_nombre = TestingFerreteriaSeeder::CAJA_EFECTIVO, $medio_nombre = TestingFerreteriaSeeder::PAGO_EFECTIVO)
    {
        $venta = $this->crear_venta_cobrada($caja_nombre, $medio_nombre, $total, array_merge([
            'fecha_entrega' => self::MIERCOLES,
        ], $overrides));

        $this->assertEquals(0, (int) $venta->terminada, 'La venta con fecha de entrega tiene que nacer pendiente de entrega.');

        return $venta;
    }

    /**
     * Arma el payload de una venta a CUENTA CORRIENTE del cliente del fixture, con fecha de entrega
     * el miércoles y, opcionalmente, el cobro inmediato de "Cobrar una parte ahora".
     *
     * @param  array|null  $cobro_al_vender  Lista de filas de `fila_de_cobro()`, o null para no mandar la clave.
     * @param  array       $overrides        Claves del payload a pisar.
     * @param  float       $total
     * @return array
     */
    protected function payload_cc_pendiente($cobro_al_vender = null, $overrides = [], $total = self::TOTAL)
    {
        $articulo = Article::where('name', TestingFerreteriaSeeder::ARTICULO_CENTINELA)
                            ->where('user_id', $this->dueno->id)
                            ->first();

        $this->assertNotNull($articulo, 'Falta el artículo del fixture.');

        // Asegura la cuenta corriente en pesos del cliente antes de vender.
        $this->cuenta_cc();

        $payload = [
            'client_id'                  => $this->cliente_cc->id,
            'address_id'                 => null,
            'save_current_acount'        => 1,
            'omitir_en_cuenta_corriente' => 0,
            'to_check'                   => 0,
            'discounts_in_services'      => 1,
            'surchages_in_services'      => 1,
            'employee_id'                => null,
            'sub_total'                  => $total,
            'total'                      => $total,
            'terminada'                  => 1,
            'seller_id'                  => null,
            'cantidad_cuotas'            => null,
            'cuota_descuento'            => 0,
            'cuota_recargo'              => 0,
            'caja_id'                    => null,
            'afip_tipo_comprobante_id'   => null,
            'descuento'                  => null,
            'moneda_id'                  => 1,
            'fecha_entrega'              => self::MIERCOLES,
            'discounts'                  => [],
            'surchages'                  => [],
            'items'                      => [
                [
                    'is_article'   => true,
                    'id'           => $articulo->id,
                    'price_vender' => $total,
                    'amount'       => 1,
                ],
            ],
        ];

        if (!is_null($cobro_al_vender)) {
            $payload['cobro_al_vender'] = $cobro_al_vender;
        }

        return array_merge($payload, $overrides);
    }

    /**
     * Postea una venta a cuenta corriente pendiente y devuelve la RESPUESTA cruda (para los tests
     * que esperan un 422). Corre el reloj 10 segundos antes para esquivar el guard anti-duplicado.
     *
     * @param  array|null  $cobro_al_vender
     * @param  array       $overrides
     * @param  float       $total
     * @return \Illuminate\Testing\TestResponse
     */
    protected function postear_venta_cc($cobro_al_vender = null, $overrides = [], $total = self::TOTAL)
    {
        $this->avanzar_reloj_de_ventas();

        return $this->postJson('api/sale', $this->payload_cc_pendiente($cobro_al_vender, $overrides, $total));
    }

    /**
     * Crea una venta a cuenta corriente pendiente, exigiendo el 201, y la devuelve leída de la base.
     * Registra los movimientos de caja nuevos para que el cleanup los borre.
     *
     * @param  array|null  $cobro_al_vender
     * @param  array       $overrides
     * @param  float       $total
     * @return \App\Models\Sale
     */
    protected function vender_cc_pendiente($cobro_al_vender = null, $overrides = [], $total = self::TOTAL)
    {
        $antes = $this->max_id_movimiento_caja();

        $respuesta = $this->postear_venta_cc($cobro_al_vender, $overrides, $total);

        $this->registrar_movimientos_caja_nuevos($antes);

        $this->assertEquals(
            201,
            $respuesta->getStatusCode(),
            'POST api/sale (venta a CC pendiente) devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.$respuesta->getContent()
        );

        $venta = Sale::find($respuesta->json('model.id'));

        $this->assertNotNull($venta, 'POST api/sale no devolvió la venta creada. Cuerpo: '.$respuesta->getContent());
        $this->assertEquals(0, (int) $venta->terminada, 'La venta con fecha de entrega tiene que nacer pendiente de entrega.');

        return $venta;
    }

    /**
     * Una fila del cobro al vender, tal como la manda el panel "Cobrar una parte ahora".
     *
     * @param  string  $medio_nombre
     * @param  float   $importe
     * @param  string  $caja_nombre
     * @return array
     */
    protected function fila_de_cobro($medio_nombre, $importe, $caja_nombre = TestingFerreteriaSeeder::CAJA_EFECTIVO)
    {
        $caja = $this->resolver_caja_por_nombre($caja_nombre);

        $this->asegurar_caja_abierta($caja);

        return [
            'current_acount_payment_method_id' => $this->resolver_metodo_pago_por_nombre($medio_nombre)->id,
            'amount'                           => $importe,
            'caja_id'                          => $caja->id,
        ];
    }

    /**
     * El escenario base de CA3: venta a CC de $1.000.000 con entrega el miércoles y $400.000 de
     * anticipo en efectivo, cargada el lunes.
     *
     * @return \App\Models\Sale
     */
    protected function vender_con_anticipo()
    {
        $this->en_lunes();

        return $this->vender_cc_pendiente([$this->fila_de_cobro(TestingFerreteriaSeeder::PAGO_EFECTIVO, self::ANTICIPO)]);
    }

    /**
     * Marca la venta como entregada por el endpoint real y exige el 201.
     *
     * @param  \App\Models\Sale  $venta
     * @return void
     */
    protected function marcar_entregada($venta)
    {
        $this->putJson('api/sale-set-terminada/'.$venta->id)->assertStatus(201);
    }

    /**
     * Cobra un importe de la cuenta corriente del cliente por `POST api/current-acount/pago`, con
     * medio efectivo y caja, y exige el 201.
     *
     * @param  float   $monto
     * @param  string  $caja_nombre
     * @return \App\Models\CurrentAcount  El pago creado.
     */
    protected function cobrar_saldo($monto, $caja_nombre = TestingFerreteriaSeeder::CAJA_EFECTIVO)
    {
        $caja = $this->resolver_caja_por_nombre($caja_nombre);

        $this->asegurar_caja_abierta($caja);

        $antes = $this->max_id_movimiento_caja();

        $respuesta = $this->postJson('api/current-acount/pago', [
            'description'                    => 'Cobro del saldo de una venta por entregar',
            'credit_account_id'              => $this->cuenta_cc()->id,
            'is_provisorio'                  => 0,
            'model_name'                     => 'client',
            'model_id'                       => $this->cliente_cc->id,
            'haber'                          => $monto,
            'current_date'                   => 1,
            'current_acount_payment_methods' => [
                [
                    'current_acount_payment_method_id' => $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO)->id,
                    'amount'                           => $monto,
                    'caja_id'                          => $caja->id,
                ],
            ],
        ]);

        $this->registrar_movimientos_caja_nuevos($antes);

        $respuesta->assertStatus(201);

        $pago = CurrentAcount::find($respuesta->json('current_acount.id'));

        $this->assertNotNull($pago, 'POST api/current-acount/pago no devolvió el pago. Cuerpo: '.$respuesta->getContent());

        $this->cobros_cc_creados_por_escenarios[] = $pago->id;

        return $pago;
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Cuenta corriente
     * ---------------------------------------------------------------------------------------
     */

    /**
     * La cuenta corriente en pesos del cliente (se crea si no existe).
     *
     * @return \App\Models\CreditAccount
     */
    protected function cuenta_cc()
    {
        $cuenta = CreditAccount::where('model_name', 'client')
                                ->where('model_id', $this->cliente_cc->id)
                                ->where('moneda_id', 1)
                                ->first();

        if (is_null($cuenta)) {
            CreditAccountHelper::crear_credit_accounts('client', $this->cliente_cc->id);

            $cuenta = CreditAccount::where('model_name', 'client')
                                    ->where('model_id', $this->cliente_cc->id)
                                    ->where('moneda_id', 1)
                                    ->first();
        }

        $this->assertNotNull($cuenta, 'No se pudo resolver la cuenta corriente del cliente del fixture.');

        return $cuenta;
    }

    /**
     * El saldo crudo de la cuenta corriente del cliente, leído de la base.
     *
     * @return float
     */
    protected function saldo_bruto_cc()
    {
        return round((float) CreditAccount::find($this->cuenta_cc()->id)->saldo, 2);
    }

    /**
     * Lo que el cliente debe por las ventas de este escenario: el saldo actual menos el que había
     * antes de empezar. 600.000 = "queda en cuenta corriente"; -400.000 = "saldo a favor".
     *
     * @return float
     */
    protected function saldo_del_escenario()
    {
        return round($this->saldo_bruto_cc() - $this->saldo_base_cc, 2);
    }

    /**
     * El débito (el "debe", no un pago) de una venta en la cuenta corriente.
     *
     * @param  \App\Models\Sale  $venta
     * @return \App\Models\CurrentAcount|null
     */
    protected function debito_de($venta)
    {
        return CurrentAcount::where('sale_id', $venta->id)->whereNull('haber')->first();
    }

    /**
     * Los pagos marcados como "cobro al vender" de una venta (columna nueva).
     *
     * @param  \App\Models\Sale|int  $venta
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function pagos_al_vender_de($venta)
    {
        $venta_id = is_object($venta) ? $venta->id : $venta;

        $this->exigir_columna('current_acounts', self::COLUMNA_MARCA);

        return CurrentAcount::where(self::COLUMNA_MARCA, $venta_id)->orderBy('id', 'ASC')->get();
    }

    /**
     * Los pagos (haber) de la cuenta corriente del cliente, en orden de creación.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function haberes_del_cliente()
    {
        return CurrentAcount::where('credit_account_id', $this->cuenta_cc()->id)
                            ->whereNotNull('haber')
                            ->orderBy('id', 'ASC')
                            ->get();
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Las tres superficies de reporte
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Pega a `GET api/reportes/flujo-caja` para un día (o un rango) y devuelve `flujo_caja`.
     *
     * @param  string  $desde
     * @param  string|null  $hasta  Null = el mismo día.
     * @param  string  $moneda
     * @param  array   $extra  Query params extra (`address_id`, `caja_id`).
     * @return array
     */
    protected function flujo($desde, $hasta = null, $moneda = 'pesos', $extra = [])
    {
        $query = array_merge(['desde' => $desde, 'hasta' => is_null($hasta) ? $desde : $hasta, 'moneda' => $moneda], $extra);

        $respuesta = $this->getJson('api/reportes/flujo-caja?'.http_build_query($query));

        $this->assertEquals(200, $respuesta->getStatusCode(), 'GET api/reportes/flujo-caja falló: '.$respuesta->getContent());

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertArrayHasKey('flujo_caja', $cuerpo);

        return $cuerpo['flujo_caja'];
    }

    /**
     * "Cobros en mostrador" del Flujo de caja de un día.
     *
     * @param  string  $dia
     * @return float
     */
    protected function cobros_mostrador($dia)
    {
        return round((float) $this->flujo($dia)['cobros_mostrador'], 2);
    }

    /**
     * "Cobranzas de cuenta corriente" del Flujo de caja de un día.
     *
     * @param  string  $dia
     * @return float
     */
    protected function cobranzas_cc($dia)
    {
        return round((float) $this->flujo($dia)['cobranzas_cuenta_corriente'], 2);
    }

    /**
     * Total de ingresos del Flujo de caja de un día.
     *
     * @param  string  $dia
     * @return float
     */
    protected function total_ingresos($dia)
    {
        return round((float) $this->flujo($dia)['total_ingresos'], 2);
    }

    /**
     * Ids de las ventas que la pantalla "Ventas del día" muestra para un día.
     *
     * @param  string  $dia
     * @return array
     */
    protected function ids_de_ventas_del($dia)
    {
        $respuesta = $this->getJson('api/sale/from-date/ventas/'.$dia);

        $this->assertEquals(200, $respuesta->getStatusCode(), 'GET api/sale/from-date/ventas/'.$dia.' falló: '.$respuesta->getContent());

        $ids = [];

        foreach ($respuesta->json('models') as $modelo) {
            $ids[] = (int) $modelo['id'];
        }

        return $ids;
    }

    /**
     * La fila de una venta en "Ventas del día", o null si no aparece.
     *
     * @param  string  $dia
     * @param  int     $venta_id
     * @return array|null
     */
    protected function fila_de_ventas_del($dia, $venta_id)
    {
        $respuesta = $this->getJson('api/sale/from-date/ventas/'.$dia);

        foreach ($respuesta->json('models') as $modelo) {
            if ((int) $modelo['id'] === (int) $venta_id) {
                return $modelo;
            }
        }

        return null;
    }

    /**
     * Total de ingresos de la caja vieja de un día (`GET api/report/from-date/{d}/0/{empleado}`).
     *
     * @param  string      $dia
     * @param  int|string  $empleado  'todos' o un id de empleado.
     * @return float
     */
    protected function caja_vieja($dia, $empleado = 'todos')
    {
        $respuesta = $this->getJson('api/report/from-date/'.$dia.'/0/'.$empleado);

        $this->assertEquals(200, $respuesta->getStatusCode(), 'GET api/report/from-date falló: '.$respuesta->getContent());

        return round((float) $respuesta->json('models.ingresos.total'), 2);
    }

    /**
     * Ids de las ventas de la pantalla Por entregar con fecha de entrega en el rango que rodea al miércoles.
     *
     * @return array
     */
    protected function ids_por_entregar()
    {
        $respuesta = $this->getJson('api/sale/por-entregar/2026-12-01/2026-12-31');

        $this->assertEquals(200, $respuesta->getStatusCode(), 'GET api/sale/por-entregar falló: '.$respuesta->getContent());

        $ids = [];

        foreach ($respuesta->json('models') as $modelo) {
            $ids[] = (int) $modelo['id'];
        }

        return $ids;
    }

    /**
     * Ids de las ventas que la tarjeta de ruta ofrece para entregar el miércoles.
     *
     * @return array
     */
    protected function ids_de_la_ruta_del_miercoles()
    {
        $respuesta = $this->getJson('api/road-map/search-sales/'.self::MIERCOLES);

        $this->assertEquals(200, $respuesta->getStatusCode(), 'GET api/road-map/search-sales falló: '.$respuesta->getContent());

        $ids = [];

        foreach ($respuesta->json('models') as $modelo) {
            $ids[] = (int) $modelo['id'];
        }

        return $ids;
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Lecturas de la base (plata)
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Los movimientos de caja de una venta, en orden de creación.
     *
     * @param  \App\Models\Sale|int  $venta
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function movimientos_de($venta)
    {
        $venta_id = is_object($venta) ? $venta->id : $venta;

        return MovimientoCaja::where('sale_id', $venta_id)->orderBy('id', 'ASC')->get();
    }

    /**
     * Foto del estado de la plata: cuántas filas hay y cuánto suman. Dos fotos iguales prueban que
     * una operación no creó ni borró ni modificó nada de plata.
     *
     * @return array
     */
    protected function foto_de_plata()
    {
        return [
            'ventas'             => Sale::count(),
            'current_acounts'    => CurrentAcount::count(),
            'suma_haber'         => round((float) CurrentAcount::sum('haber'), 2),
            'suma_debe'          => round((float) CurrentAcount::sum('debe'), 2),
            'movimientos'        => MovimientoCaja::count(),
            'suma_ingresos'      => round((float) MovimientoCaja::sum('ingreso'), 2),
            'suma_egresos'       => round((float) MovimientoCaja::sum('egreso'), 2),
            'saldo_de_cuenta'    => $this->saldo_bruto_cc(),
        ];
    }

    /**
     * Foto de las aperturas de caja de una caja (para probar que un día cerrado no se toca).
     *
     * @param  int  $caja_id
     * @return array
     */
    protected function foto_de_aperturas($caja_id)
    {
        return AperturaCaja::where('caja_id', $caja_id)->orderBy('id', 'ASC')->get()->toArray();
    }
}
