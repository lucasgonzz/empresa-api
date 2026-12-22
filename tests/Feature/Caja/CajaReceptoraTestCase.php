<?php

namespace Tests\Feature\Caja;

use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\MovimientoEntreCaja;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Escenario compartido de la misión soporte-t249-m84 (ticket 249 de Trama, 22/12/2026).
 *
 * Pedido: todos los empleados tienen que poder transferir desde las cajas de su sucursal hacia
 * «Caja Principal» SIN ver su saldo y SIN poder sacar plata de ahí. La solución es una opción por caja
 * (`cajas.recibe_transferencias_de_empleados`, apagada por defecto) que sólo habilita la caja como
 * DESTINO de «Movimientos entre cajas» para un empleado no administrador que no la ve en Tesorería.
 *
 * Esta clase agrega al escenario de m81 (`TesoreriaPorSucursalTestCase`) la «Caja Principal»:
 * sin sucursal, abierta, saldo 50000, moneda 1, Tesorería = [Admin] (Brisa, Carla, Beto y Dani no la ven).
 * El flag arranca APAGADO; cada test lo enciende con `encender_receptora()` si lo necesita.
 *
 * Esta clase es abstracta y su nombre no termina en `Test.php`: PHPUnit no la corre sola.
 *
 * @group caja
 */
abstract class CajaReceptoraTestCase extends TesoreriaPorSucursalTestCase
{
    /** Saldo inicial de la Caja Principal. */
    const SALDO_PRINCIPAL = 50000;

    /** Importe de la transferencia estándar de los escenarios (Caja A 1000 → 700, Principal 50000 → 50300). */
    const MONTO_A_PRINCIPAL = 300;

    /** Concepto de movimiento de caja que usan las transferencias entre cajas. */
    const CONCEPTO_TRANSFERENCIA = 5;

    /** Mensaje del 422 cuando el importe no es un número mayor a cero (texto del plan §2). */
    const MENSAJE_IMPORTE_INVALIDO = 'El importe de la transferencia tiene que ser mayor a cero.';

    /** Mensaje del 422 cuando falta o es inválido el id de origen o de destino. */
    const MENSAJE_CAJAS_DE_TRANSFERENCIA = 'Elegí la caja de origen y la de destino.';

    /** Plantilla del 422 por monedas distintas; los dos `%s` llevan el nombre entre «». */
    const MENSAJE_MONEDAS_DISTINTAS = 'No se puede transferir de %s a %s: son cajas de monedas distintas.';

    /** Mensaje del 404 de GET caja/{id} cuando la caja no es de la cuenta. */
    const MENSAJE_CAJA_FUERA_DE_CUENTA = 'La caja no existe en tu cuenta. Actualizá la pantalla y elegí otra.';

    /** @var \App\Models\Caja Caja Principal: sin sucursal, abierta, saldo 50000, la ve sólo el Admin. */
    protected $caja_principal;

    /**
     * Arma el escenario de m81 y le suma la Caja Principal.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Las aperturas se hacen como dueño (el helper toma el usuario autenticado como empleado de apertura).
        $this->actuar_como($this->owner);

        $this->caja_principal = $this->crear_caja_abierta('Caja Principal', null, self::SALDO_PRINCIPAL);

        // Tesorería = [Admin]: Brisa, Carla, Beto y Dani NO la ven.
        $this->caja_principal->treasury_users()->attach($this->admin_empleada->id);
    }

    /**
     * Suma la Caja Principal a las cajas de la foto «antes / después» (saldos incluidos).
     *
     * @return array<string, \App\Models\Caja>
     */
    protected function todas_las_cajas()
    {
        return array_merge(parent::todas_las_cajas(), ['principal' => $this->caja_principal]);
    }

    // ------------------------------------------------------------------
    // Flag `recibe_transferencias_de_empleados`
    // ------------------------------------------------------------------

    /**
     * Falla con un motivo explícito si la columna del flag todavía no existe (la migración
     * `2026_12_31_120000_add_recibe_transferencias_de_empleados_to_cajas_table.php` llega en el commit de implementación).
     *
     * @return void
     */
    protected function exigir_columna_del_flag()
    {
        if (!Schema::hasColumn('cajas', 'recibe_transferencias_de_empleados')) {
            $this->fail('falta la columna recibe_transferencias_de_empleados');
        }
    }

    /**
     * Enciende o apaga el flag de una caja escribiendo directo en la base (no pasa por el controlador).
     *
     * @param \App\Models\Caja $caja
     * @param bool $valor true = la caja recibe transferencias de empleados que no la ven.
     * @return void
     */
    protected function poner_flag_receptora($caja, $valor)
    {
        $this->exigir_columna_del_flag();

        DB::table('cajas')->where('id', $caja->id)->update(['recibe_transferencias_de_empleados' => $valor ? 1 : 0]);
    }

    /**
     * Enciende el flag de la Caja Principal.
     *
     * @return void
     */
    protected function encender_receptora()
    {
        $this->poner_flag_receptora($this->caja_principal, true);
    }

    /**
     * Apaga el flag de la Caja Principal.
     *
     * @return void
     */
    protected function apagar_receptora()
    {
        $this->poner_flag_receptora($this->caja_principal, false);
    }

    /**
     * Lee el flag de una caja directo de la base (0/1 como entero).
     *
     * @param \App\Models\Caja $caja
     * @return int
     */
    protected function flag_de($caja)
    {
        $this->exigir_columna_del_flag();

        return (int) DB::table('cajas')->where('id', $caja->id)->value('recibe_transferencias_de_empleados');
    }

    // ------------------------------------------------------------------
    // Pedidos y lecturas de uso común
    // ------------------------------------------------------------------

    /**
     * Cuerpo de edición de una caja que conserva su configuración y fija el flag (o no manda la clave si es null).
     * Mantiene la lista de Tesorería de la Caja Principal en [Admin] para no abrirla a nadie sin querer.
     *
     * @param \App\Models\Caja $caja
     * @param bool|null $flag Valor del flag; null = no mandar la clave (una SPA vieja).
     * @return array
     */
    protected function cuerpo_de_edicion($caja, $flag)
    {
        $cuerpo = [
            'name'                           => $caja->name,
            'notas'                          => $caja->notas,
            'moneda_id'                      => $caja->moneda_id,
            'address_id'                     => $caja->address_id,
            'current_acount_payment_methods' => [],
            'users'                          => [],
            'treasury_users'                 => [['id' => $this->admin_empleada->id]],
        ];

        if (!is_null($flag)) {
            $cuerpo['recibe_transferencias_de_empleados'] = $flag;
        }

        return $cuerpo;
    }

    /**
     * Fila de una caja dentro de la respuesta de GET api/caja (listado), o null si no vino.
     *
     * @param \App\Models\Caja $caja
     * @return array|null
     */
    protected function fila_de_caja_en_listado($caja)
    {
        $filas = $this->getJson('api/caja')->assertStatus(200)->json('models');

        foreach ((array) $filas as $fila) {
            if ((int) $fila['id'] === (int) $caja->id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Ids de las transferencias que ve el actor actual por el listado del día.
     *
     * @return int[]
     */
    protected function ids_de_transferencias_visibles()
    {
        return $this->ids_de($this->getJson('api/movimiento-entre-caja/from-date/' . date('Y-m-d'))->assertStatus(200));
    }

    /**
     * Ids de transferencias que devuelve el buscador por filtros (search).
     *
     * @return int[]
     */
    protected function ids_de_transferencias_en_search()
    {
        return $this->ids_de($this->postJson('api/search/movimiento_entre_caja', ['filters' => []])->assertStatus(200));
    }

    /**
     * Ids de transferencias que devuelve el buscador global por importe.
     *
     * @param float $monto Importe a buscar.
     * @return int[]
     */
    protected function ids_de_transferencias_en_global_search($monto)
    {
        return $this->ids_de($this->postJson('api/global-search/movimiento_entre_caja', [
            'query_value' => (string) $monto,
            'props'       => ['amount'],
        ])->assertStatus(200));
    }

    /**
     * Los movimientos de caja generados por una transferencia.
     *
     * @param int $movimiento_entre_caja_id
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function movimientos_de_la_transferencia($movimiento_entre_caja_id)
    {
        // `crear_movimiento` no persiste `movimiento_entre_caja_id` (comportamiento histórico que esta misión no
        // cambia: alteraría la contabilidad de todas las transferencias), así que se reconocen por caja, importe y nota.
        $transferencia = \App\Models\MovimientoEntreCaja::findOrFail($movimiento_entre_caja_id);

        return MovimientoCaja::where(function ($q) use ($transferencia) {
            $q->where('caja_id', $transferencia->from_caja_id)
                ->where('egreso', $transferencia->amount)
                ->where('notas', 'like', 'Transferencia HACIA%');
        })->orWhere(function ($q) use ($transferencia) {
            $q->where('caja_id', $transferencia->to_caja_id)
                ->where('ingreso', $transferencia->amount)
                ->where('notas', 'like', 'Transferencia DESDE%');
        })->get();
    }

    /**
     * Brisa (sucursal A, no ve la Principal) transfiere Caja A → Principal por el importe estándar y se devuelve
     * el modelo creado. Exige 201: es el paso previo de varios escenarios.
     *
     * @return \App\Models\MovimientoEntreCaja
     */
    protected function transferencia_de_brisa_a_principal()
    {
        $this->actuar_como($this->brisa);

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(201);

        return MovimientoEntreCaja::findOrFail($response->json('model.id'));
    }

    /**
     * Mensaje del 422 por monedas distintas con los nombres de las dos cajas entre «».
     *
     * @param \App\Models\Caja $origen
     * @param \App\Models\Caja $destino
     * @return string
     */
    protected function mensaje_monedas_distintas($origen, $destino)
    {
        return sprintf(self::MENSAJE_MONEDAS_DISTINTAS, '«' . $origen->name . '»', '«' . $destino->name . '»');
    }
}
