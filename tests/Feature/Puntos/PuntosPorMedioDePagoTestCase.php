<?php

namespace Tests\Feature\Puntos;

use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use App\Models\Caja;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\MovimientoPunto;
use App\Models\SistemaDePuntos;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;

/**
 * Base común de los tests de ACEPTACIÓN de la misión masquito-puntos-por-metodo-de-pago.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  QUÉ SE DECIDIÓ (PLAN.md §2) Y CÓMO SE MIDE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  El programa de puntos gana un filtro opcional por medio de pago (apagado por defecto). Con el
 *  filtro prendido sólo suman los medios elegidos, cada uno con la tasa del programa o con una
 *  propia, y lo que queda a cuenta corriente nunca suma. Todo se prueba contra el endpoint real
 *  y se lee de la BASE: nunca se llama a un helper nuevo para "armar" el escenario ni para
 *  conocer el resultado.
 *
 *  Los números del encargo de Masquito (ticket #165) son los de este fixture:
 *
 *    - tramo de $1.000 (`puntos_cada`), 1 punto por tramo en el programa;
 *    - una venta de $2.420 con IVA 21% tiene un NETO SIN IVA de $2.000, que es la base;
 *    - Efectivo con tasa propia 2 -> $2.000 de base = 4 puntos;
 *    - un medio no elegido -> 0 puntos;
 *    - mitad a 2 y mitad a 1 -> 3 puntos;
 *    - transferencia $1.210 + cuenta corriente $1.210 -> sólo por la mitad cobrada = 1 punto.
 *
 *  Estas clases no usan ningún nombre que no esté en el PLAN: el contrato que fijan es el de la
 *  tabla del §2.6 (claves `filtrar_por_medio_de_pago`, `current_acount_payment_methods` con su
 *  `pivot.puntos_por_tramo`, `cobro_al_vender` y `filtra_por_medio_de_pago`) y el esquema del §2.1
 *  y §2.2 (columnas y tablas nuevas).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  TRES COSAS QUE HAY QUE SABER DEL FIXTURE
 * ─────────────────────────────────────────────────────────────────────────────
 *
 *  1. 🔴 El guard anti-duplicado de `SaleController::venta_ya_cread()` descarta en silencio una
 *     venta con el mismo cliente, empleado y total creada en los últimos 5 segundos. Estos tests
 *     crean varias ventas de $2.420 seguidas, así que ANTES de cada venta se corre el reloj 10
 *     segundos (`avanzar_reloj()`). El reloj se restaura en el tearDown de `PuntosTestCase`.
 *
 *  2. 🔴 El fixture tiene cajas, y `SaleHelper::motivo_por_el_que_no_se_puede_editar()` rechaza
 *     con 409 la edición de una venta cobrada en un comercio con cajas. Los tests que editan
 *     ventas de contado dejan al comercio SIN cajas dentro de su transacción
 *     (`dejar_al_comercio_sin_cajas()`); no se relaja ninguna regla de producción.
 *
 *  3. El programa se crea y se edita por `api/sistema-de-puntos` (no con `SistemaDePuntos::create`):
 *     la columna `filtro_medio_de_pago_desde` la escribe el controlador al prender el filtro y es
 *     la que decide qué ventas nacen con una regla aplicada.
 */
abstract class PuntosPorMedioDePagoTestCase extends PuntosTestCase
{
    use EscenariosDePlata;

    /** Total con IVA de la venta de referencia: neto sin IVA = $2.000. */
    const TOTAL_VENTA = 2420;

    /** Neto sin IVA de la venta de referencia: la base sobre la que se calculan los puntos. */
    const BASE_VENTA = 2000;

    /** La mitad de la venta de referencia, para los repartos en dos medios. */
    const MITAD_VENTA = 1210;

    /** Nombres de los medios del catálogo (los siembra `CurrentAcountPaymentMethodSeeder`). */
    const EFECTIVO = 'Efectivo';
    const TRANSFERENCIA = 'Transferencia';
    const MERCADO_PAGO = 'Mercado Pago';
    const DEBITO = 'Debito';

    /**
     * La configuración de los criterios CA2 a CA8: Efectivo con tasa propia 2, Transferencia y
     * Mercado Pago con la tasa del programa (null), y Debito NO elegido.
     *
     * @var array  Lista de [nombre del medio, tasa propia o null].
     */
    const MEDIOS_DE_MASQUITO = [
        [self::EFECTIVO, 2],
        [self::TRANSFERENCIA, null],
        [self::MERCADO_PAGO, null],
    ];

    /*
     * ---------------------------------------------------------------------------------------
     *  Reloj, cajas y medios del catálogo
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Corre el reloj de la aplicación hacia adelante.
     *
     * Sirve para dos cosas: esquivar el guard anti-duplicado de ventas idénticas (ver el docblock
     * de la clase) y poner una fecha clara entre "antes" y "después" de prender el filtro, que es
     * lo que `filtro_medio_de_pago_desde` compara contra `sales.created_at`.
     *
     * @param  int  $segundos
     * @return void
     */
    protected function avanzar_reloj($segundos = 10)
    {
        // Carbon::now() respeta el setTestNow() vigente, así que el avance es acumulativo.
        Carbon::setTestNow(Carbon::now()->addSeconds($segundos));
    }

    /**
     * Deja al comercio sin cajas, para poder editar ventas de contado ya cobradas (409 si hay).
     * Todo corre dentro de la transacción del test, que se revierte sola.
     *
     * @return void
     */
    protected function dejar_al_comercio_sin_cajas()
    {
        Caja::where('user_id', $this->comercio()->id)->delete();
    }

    /**
     * La caja de efectivo del fixture, abierta (si no lo estaba, se abre por el endpoint real).
     *
     * @return \App\Models\Caja
     */
    protected function caja_abierta()
    {
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $this->asegurar_caja_abierta($caja);

        return $caja->fresh();
    }

    /**
     * Un medio del catálogo por nombre.
     *
     * @param  string  $nombre
     * @return \App\Models\CurrentAcountPaymentMethod
     */
    protected function medio($nombre)
    {
        return $this->resolver_metodo_pago_por_nombre($nombre);
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Programa de puntos, por el ABM real
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Arma la lista `current_acount_payment_methods` tal como la manda el ABM: un objeto del
     * catálogo por medio, con la tasa propia en `pivot.puntos_por_tramo` (cadena vacía = "la tasa
     * del programa").
     *
     * @param  array  $medios  Lista de [nombre, tasa|null].
     * @return array
     */
    protected function medios_para_el_abm($medios)
    {
        $filas = [];

        foreach ($medios as $medio) {

            $filas[] = [
                'id'    => $this->medio($medio[0])->id,
                'pivot' => [
                    'puntos_por_tramo' => is_null($medio[1]) ? '' : $medio[1],
                ],
            ];
        }

        return $filas;
    }

    /**
     * El cuerpo del ABM de un programa.
     *
     * Con `$filtrar` en null y `$medios` en null el cuerpo es el de la SPA ANTERIOR (sin ninguna de
     * las dos claves nuevas): el servidor tiene que tratar la ausencia como "conservá lo guardado".
     *
     * @param  int|bool|null  $filtrar  Valor de `filtrar_por_medio_de_pago`, o null para no mandarlo.
     * @param  array|null     $medios   Lista de [nombre, tasa|null], o null para no mandar la clave.
     * @param  array          $extra    Claves a pisar o agregar.
     * @return array
     */
    protected function cuerpo_del_programa($filtrar = null, $medios = null, $extra = [])
    {
        $cuerpo = [
            'nombre'           => 'Programa por medio de pago',
            'activo'           => 1,
            'puntos_cada'      => 1000,
            'puntos_por_tramo' => 1,
            'valor_punto'      => 10,
            'minimo_canje'     => 500,
            'tope_porcentaje'  => 20,
            'price_types'      => [],
        ];

        if (!is_null($filtrar)) {
            $cuerpo['filtrar_por_medio_de_pago'] = $filtrar;
        }

        if (!is_null($medios)) {
            $cuerpo['current_acount_payment_methods'] = $this->medios_para_el_abm($medios);
        }

        return array_merge($cuerpo, $extra);
    }

    /**
     * Crea un programa por `POST api/sistema-de-puntos` y devuelve el modelo leído de la base.
     *
     * Si el cuerpo trae `filtrar_por_medio_de_pago`, se exige que la respuesta lo devuelva y que
     * devuelva también la cantidad de medios mandada: así, con la API sin la funcionalidad, todos
     * los tests que dependen de ella fallan acá con el motivo escrito y no más abajo con un
     * número de puntos que no dice nada.
     *
     * @param  int|bool|null  $filtrar
     * @param  array|null     $medios  Lista de [nombre, tasa|null].
     * @param  array          $extra
     * @return \App\Models\SistemaDePuntos
     */
    protected function crear_programa_por_el_abm($filtrar = null, $medios = null, $extra = [])
    {
        $response = $this->postJson('api/sistema-de-puntos', $this->cuerpo_del_programa($filtrar, $medios, $extra));

        $response->assertStatus(201);

        $model = json_decode($response->getContent(), true)['model'];

        $this->exigir_configuracion_devuelta($model, $filtrar, $medios);

        PuntosConfigHelper::limpiar_memo();

        return SistemaDePuntos::find($model['id']);
    }

    /**
     * Edita un programa por `PUT api/sistema-de-puntos/{id}` y devuelve la respuesta cruda (para
     * que el test decida si espera 200 o 422).
     *
     * @param  \App\Models\SistemaDePuntos  $sistema
     * @param  int|bool|null                $filtrar
     * @param  array|null                   $medios
     * @param  array                        $extra
     * @return \Illuminate\Testing\TestResponse
     */
    protected function editar_programa_por_el_abm($sistema, $filtrar = null, $medios = null, $extra = [])
    {
        $response = $this->putJson(
            'api/sistema-de-puntos/'.$sistema->id,
            $this->cuerpo_del_programa($filtrar, $medios, $extra)
        );

        PuntosConfigHelper::limpiar_memo();

        return $response;
    }

    /**
     * El programa de los criterios CA2 a CA8: filtro prendido, Efectivo a 2, Transferencia y
     * Mercado Pago con la tasa del programa, Debito sin elegir.
     *
     * @param  array  $extra
     * @return \App\Models\SistemaDePuntos
     */
    protected function programa_de_masquito($extra = [])
    {
        return $this->crear_programa_por_el_abm(1, self::MEDIOS_DE_MASQUITO, $extra);
    }

    /**
     * Exige que el modelo devuelto por el ABM eche lo que se mandó (ver `crear_programa_por_el_abm`).
     *
     * @param  array          $model
     * @param  int|bool|null  $filtrar
     * @param  array|null     $medios
     * @return void
     */
    protected function exigir_configuracion_devuelta($model, $filtrar, $medios)
    {
        if (is_null($filtrar)) {
            return;
        }

        $this->assertArrayHasKey(
            'filtrar_por_medio_de_pago',
            $model,
            'El ABM no devolvió `filtrar_por_medio_de_pago`: la columna nueva de sistemas_de_puntos todavía no existe.'
        );
        $this->assertEquals((int) $filtrar, (int) $model['filtrar_por_medio_de_pago']);

        if (!is_null($medios)) {

            $this->assertArrayHasKey(
                'current_acount_payment_methods',
                $model,
                'El ABM no devolvió la relación `current_acount_payment_methods` del programa.'
            );
            $this->assertCount(
                count($medios),
                $model['current_acount_payment_methods'],
                'El ABM no devolvió los medios que se le mandaron.'
            );
        }
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Lecturas de la base
     * ---------------------------------------------------------------------------------------
     */

    /**
     * La fila cruda del programa, como array. Se lee por `DB::table` para no depender de ningún
     * cast ni de ningún atributo del modelo.
     *
     * @param  int  $sistema_id
     * @return array
     */
    protected function fila_del_programa($sistema_id)
    {
        $fila = DB::table('sistemas_de_puntos')->where('id', $sistema_id)->first();

        $this->assertNotNull($fila, 'El programa '.$sistema_id.' no existe en sistemas_de_puntos.');

        return (array) $fila;
    }

    /**
     * Los medios elegidos de un programa, leídos del pivot nuevo: `medio_id => tasa propia|null`.
     *
     * @param  int  $sistema_id
     * @return array
     */
    protected function medios_guardados($sistema_id)
    {
        $filas = DB::table('current_acount_payment_method_sistema_de_puntos')
                    ->where('sistema_de_puntos_id', $sistema_id)
                    ->orderBy('current_acount_payment_method_id', 'ASC')
                    ->get();

        $medios = [];

        foreach ($filas as $fila) {
            $medios[(int) $fila->current_acount_payment_method_id] = is_null($fila->puntos_por_tramo)
                ? null
                : round((float) $fila->puntos_por_tramo, 2);
        }

        return $medios;
    }

    /**
     * Los puntos vigentes que sumó una venta: la suma de sus lotes `ganados` no anulados.
     *
     * @param  \App\Models\Sale|int  $sale
     * @return float
     */
    protected function puntos_de_la_venta($sale)
    {
        $sale_id = is_object($sale) ? $sale->id : $sale;

        return round((float) MovimientoPunto::where('sale_id', $sale_id)
                                            ->where('tipo', 'ganados')
                                            ->whereNull('anulado_at')
                                            ->sum('puntos'), 2);
    }

    /**
     * El único lote `ganados` de una venta. Falla con el motivo escrito si no hay exactamente uno.
     *
     * @param  \App\Models\Sale  $sale
     * @return \App\Models\MovimientoPunto
     */
    protected function lote_de_la_venta($sale)
    {
        $ganados = $this->movimientos_de_la_venta($sale, 'ganados');

        $this->assertCount(1, $ganados, 'La venta '.$sale->id.' tenía que tener UN lote de puntos ganados.');

        return $ganados->first();
    }

    /**
     * Cuántas filas de la regla aplicada hay para la venta (tabla `puntos_reglas_de_venta`).
     *
     * @param  int  $sale_id
     * @return int
     */
    protected function reglas_de_la_venta($sale_id)
    {
        return DB::table('puntos_reglas_de_venta')->where('sale_id', $sale_id)->count();
    }

    /*
     * ---------------------------------------------------------------------------------------
     *  Ventas
     * ---------------------------------------------------------------------------------------
     */

    /**
     * Un renglón del reparto de cobro tal como lo arma el modal de Vender (`selected_payment_methods`).
     *
     * @param  string  $nombre_del_medio
     * @param  float   $importe
     * @return array
     */
    protected function renglon_de_cobro($nombre_del_medio, $importe)
    {
        return [
            'current_acount_payment_method_id' => $this->medio($nombre_del_medio)->id,
            'amount'                           => $importe,
            'caja_id'                          => 0,
            'amount_cotizado'                  => null,
            'cotizacion'                       => null,
            'moneda_id'                        => 1,
        ];
    }

    /**
     * Crea por `POST api/sale` una venta de CONTADO (cliente del fixture con la venta omitida de la
     * cuenta corriente) cobrada con el reparto indicado, sin caja: no hace falta para medir puntos.
     *
     * @param  array   $reparto  Lista de [nombre del medio, importe].
     * @param  array   $overrides  Claves a pisar del payload.
     * @param  float   $total
     * @return \App\Models\Sale
     */
    protected function vender_de_contado($reparto, $overrides = [], $total = self::TOTAL_VENTA)
    {
        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $selected = [];

        foreach ($reparto as $fila) {
            $selected[] = $this->renglon_de_cobro($fila[0], $fila[1]);
        }

        $this->avanzar_reloj();

        return $this->crear_venta($this->payload_venta($cliente->id, $total, array_merge([
            'save_current_acount'        => 0,
            'omitir_en_cuenta_corriente' => 1,
            'selected_payment_methods'   => $selected,
        ], $overrides)));
    }

    /**
     * El cliente con cuenta corriente del fixture, con su cuenta ya creada.
     *
     * @return \App\Models\Client
     */
    protected function cliente_de_cuenta_corriente()
    {
        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CC);

        $this->asegurar_cuenta_corriente($cliente);

        return $cliente;
    }

    /**
     * El cobro al vender de una venta mixta: una fila con el medio, el importe y la caja.
     *
     * @param  string  $nombre_del_medio
     * @param  float   $importe
     * @param  int     $caja_id
     * @return array
     */
    protected function cobro_al_vender($nombre_del_medio, $importe, $caja_id)
    {
        return [
            'current_acount_payment_method_id' => $this->medio($nombre_del_medio)->id,
            'amount'                           => $importe,
            'caja_id'                          => $caja_id,
        ];
    }

    /**
     * El payload de una venta a CUENTA CORRIENTE del cliente del fixture, con o sin cobro al vender.
     *
     * @param  array|null  $cobro_al_vender  Lista de filas de `cobro_al_vender()`, o null para no mandar la clave.
     * @param  array       $overrides
     * @param  float       $total
     * @return array
     */
    protected function payload_de_cuenta_corriente($cobro_al_vender = null, $overrides = [], $total = self::TOTAL_VENTA)
    {
        $cliente = $this->cliente_de_cuenta_corriente();

        $payload = $this->payload_venta($cliente->id, $total, $overrides);

        if (!is_null($cobro_al_vender)) {
            $payload['cobro_al_vender'] = $cobro_al_vender;
        }

        return $payload;
    }

    /**
     * Crea por `POST api/sale` una venta a CUENTA CORRIENTE, con o sin cobro al vender.
     *
     * @param  array|null  $cobro_al_vender
     * @param  array       $overrides
     * @param  float       $total
     * @return \App\Models\Sale
     */
    protected function vender_a_cuenta_corriente($cobro_al_vender = null, $overrides = [], $total = self::TOTAL_VENTA)
    {
        $this->avanzar_reloj();

        return $this->crear_venta($this->payload_de_cuenta_corriente($cobro_al_vender, $overrides, $total));
    }

    /**
     * La venta mixta de CA4: $2.420 a cuenta corriente con $1.210 cobrados al vender por
     * Transferencia, en la caja de efectivo abierta.
     *
     * @return \App\Models\Sale
     */
    protected function vender_mixta()
    {
        $caja = $this->caja_abierta();

        return $this->vender_a_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ]);
    }

    /**
     * El payload de una edición con un medio único de contado, para editar ventas de contado.
     *
     * @param  \App\Models\Sale  $sale
     * @param  float             $total
     * @param  string            $nombre_del_medio
     * @param  array             $overrides
     * @return array
     */
    protected function payload_de_edicion_de_contado($sale, $total, $nombre_del_medio, $overrides = [])
    {
        return $this->payload_actualizar($sale, $total, array_merge([
            'selected_payment_methods' => [$this->renglon_de_cobro($nombre_del_medio, $total)],
        ], $overrides));
    }

    /**
     * El saldo de la cuenta corriente en pesos del cliente, leído de la base.
     *
     * @param  \App\Models\Client  $cliente
     * @return float
     */
    protected function saldo_de_cuenta_corriente($cliente)
    {
        return round((float) CreditAccount::find($this->credit_account($cliente)->id)->saldo, 2);
    }

    /**
     * Los pagos (haber) de la cuenta corriente del cliente, en orden de creación.
     *
     * @param  \App\Models\Client  $cliente
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function haberes_de_la_cuenta($cliente)
    {
        return CurrentAcount::where('credit_account_id', $this->credit_account($cliente)->id)
                            ->whereNotNull('haber')
                            ->orderBy('id', 'ASC')
                            ->get();
    }

    /**
     * Prende `users.cuenta_corriente_como_medio_de_pago` del comercio (la cuenta corriente pasa a
     * ser una opción EXCLUSIVA del selector de Vender).
     *
     * El controlador lee al dueño fresco en cada request (`User::find`), así que alcanza con
     * escribirlo por query.
     *
     * @param  int  $valor
     * @return void
     */
    protected function cuenta_corriente_como_medio_de_pago($valor)
    {
        User::where('id', $this->comercio()->id)->update(['cuenta_corriente_como_medio_de_pago' => $valor]);
    }
}
