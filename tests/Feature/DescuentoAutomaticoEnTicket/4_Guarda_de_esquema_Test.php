<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\Helpers\sale\DescuentoAutomaticoDelTicketHelper;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivo 4 — CA10: la guarda de esquema de las columnas `auto_discount_*` del pivot.
 *
 * Un deploy de empresa SUBE LOS ARCHIVOS ANTES DE MIGRAR: entre una cosa y la otra el cliente tiene
 * el codigo nuevo y NO tiene las columnas. En esa ventana no se puede caer nada: ni leer una venta
 * con `withAll()` (el `withPivot` de `Sale::current_acount_payment_methods()` pediria una columna
 * que no existe), ni guardar un mixto (`conservar_descuentos_del_reparto` no escribe ni falla), ni
 * imprimir el ticket (sale sin la linea del mixto; la del medio unico, que se calcula, sigue).
 *
 * Tecnica de ForzarTotal/9: las columnas se RENOMBRAN por una conexion PDO APARTE (el DDL de MySQL
 * hace commit implicito y cerraria la transaccion del test), se cierra la transaccion del trait
 * antes del rename y se abre una nueva despues. Si las columnas todavia no existen (antes de
 * implementar), el escondido no hace nada y el test cae en el primer control: la clase helper no
 * existe.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group descuento_automatico_ticket
 */
class Guarda_de_esquema_Test extends DescuentoAutomaticoEnTicketTestCase
{
    /** Tabla del pivote. */
    const TABLA = 'current_acount_payment_method_sale';

    /** Columnas nuevas del pivote. */
    const COLUMNAS = ['auto_discount_amount', 'auto_discount_percentage'];

    /** Sufijo con el que se esconden. */
    const SUFIJO = '_escondida_por_el_test';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurar_columnas_si_quedaron_escondidas();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if (class_exists(DescuentoAutomaticoDelTicketHelper::class)) {
            DescuentoAutomaticoDelTicketHelper::olvidar_esquema();
        }

        parent::tearDown();
    }

    /**
     * Conexion PDO aparte contra la MISMA base, armada con la config de Laravel.
     *
     * @return \PDO
     */
    protected function conexion_aparte()
    {
        $config = config('database.connections.'.config('database.default'));

        $dsn = 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];

        $pdo = new \PDO($dsn, $config['username'], $config['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        $pdo->exec('SET SESSION lock_wait_timeout = 10');

        return $pdo;
    }

    /**
     * Renombra cada columna presente a su nombre escondido (las que no existen se saltean).
     *
     * @return void
     */
    protected function esconder_columnas()
    {
        $pdo = $this->conexion_aparte();

        foreach (self::COLUMNAS as $columna) {
            if (Schema::hasColumn(self::TABLA, $columna)) {
                $pdo->exec('ALTER TABLE `'.self::TABLA.'` RENAME COLUMN `'.$columna.'` TO `'.$columna.self::SUFIJO.'`');
            }
        }

        if (class_exists(DescuentoAutomaticoDelTicketHelper::class)) {
            DescuentoAutomaticoDelTicketHelper::olvidar_esquema();
        }
    }

    /**
     * Devuelve cada columna escondida a su nombre.
     *
     * @return void
     */
    protected function devolver_columnas()
    {
        $pdo = $this->conexion_aparte();

        foreach (self::COLUMNAS as $columna) {
            /* Solo se devuelven las que realmente se escondieron (antes de implementar no hay ninguna). */
            if (Schema::hasColumn(self::TABLA, $columna.self::SUFIJO)) {
                $pdo->exec('ALTER TABLE `'.self::TABLA.'` RENAME COLUMN `'.$columna.self::SUFIJO.'` TO `'.$columna.'`');
            }
        }

        if (class_exists(DescuentoAutomaticoDelTicketHelper::class)) {
            DescuentoAutomaticoDelTicketHelper::olvidar_esquema();
        }
    }

    /**
     * Red de seguridad: si una corrida anterior murio entre los dos renames, las columnas quedaron
     * con el nombre escondido. Se devuelven solas antes de que ningun test las necesite.
     *
     * @return void
     */
    protected function restaurar_columnas_si_quedaron_escondidas()
    {
        $pdo = null;

        foreach (self::COLUMNAS as $columna) {
            if (Schema::hasColumn(self::TABLA, $columna.self::SUFIJO)) {
                $pdo = $pdo ?: $this->conexion_aparte();
                $pdo->exec('ALTER TABLE `'.self::TABLA.'` RENAME COLUMN `'.$columna.self::SUFIJO.'` TO `'.$columna.'`');
            }
        }
    }

    /**
     * Corre el cuerpo con la base SIN las columnas, verificando antes el escenario con dos
     * controles (sin ellos, un rename que no se hizo daria verde sin probar nada).
     *
     * @param  \Closure  $cuerpo
     * @return void
     */
    protected function sin_las_columnas($cuerpo)
    {
        DB::rollBack();

        $this->esconder_columnas();

        DB::beginTransaction();

        try {

            $this->assertFalse(
                DescuentoAutomaticoDelTicketHelper::hay_columnas(),
                'El escenario no se armo: la guarda sigue viendo las columnas del pivote.'
            );

            $this->assertFalse(
                Schema::hasColumn(self::TABLA, 'auto_discount_amount'),
                'El escenario no se armo: la columna sigue en la base.'
            );

            $cuerpo();

        } finally {

            DB::rollBack();

            $this->devolver_columnas();

            /* Para que el rollback del tearDown del trait tenga una transaccion que cerrar. */
            DB::beginTransaction();
        }
    }

    /**
     * CA10 — sin las columnas: cargar una venta con `withAll()` no falla, `conservar_descuentos_del_reparto`
     * no escribe ni falla, guardar un mixto por el endpoint real sigue andando, y el ticket sale sin
     * la linea del mixto mientras la del medio unico (calculada) sigue apareciendo.
     *
     * @test
     */
    public function test_sin_columnas_no_falla()
    {
        $self = $this;

        $this->sin_las_columnas(function () use ($self) {

            $self->opcion(true);

            /* 1. Leer una venta con todo: el withPivot no pide columnas que no existen. */
            $integra = $self->crear_venta_en_base(95, 95, [
                'metodo'              => self::METODO_EFECTIVO,
                'amount'              => 95,
                'discount_percentage' => 5,
            ]);

            $leida = Sale::withAll()->find($integra->id);

            $self->assertNotNull($leida, 'withAll() no falla sin las columnas.');
            $self->assertCount(1, $leida->current_acount_payment_methods);

            /* 2. La conservacion del reparto no escribe ni falla. */
            /* Total distinto del POST de abajo: con el mismo total la guarda de 5 segundos descarta el POST (200 vacío). */
            $sale = $self->crear_venta_en_base(100, 90, null);

            DescuentoAutomaticoDelTicketHelper::conservar_descuentos_del_reparto($sale, [
                $self->fila_reparto(self::METODO_EFECTIVO, 47.50, 2.5),
            ]);

            /* 3. Guardar un mixto por el endpoint real sigue andando. */
            $mixta = $self->crear_venta_por_endpoint($self->payload_mixto(100, 97.50, [
                $self->fila_reparto(self::METODO_EFECTIVO, 47.50, 2.5),
                $self->fila_reparto(self::METODO_CREDITO, 50, null),
            ]));

            $self->assertCount(2, $self->pivotes($mixta->id), 'El mixto se guarda igual, con sus dos pivotes.');

            /* 4. El ticket: sin linea para el mixto, con linea para el medio unico (R3, calculado). */
            $renglones_mixta = $self->renglones_del_ticket($self->venta_releida($mixta->id));

            $self->assertSame([], $self->lineas_incluye($renglones_mixta), 'Sin las columnas el mixto sale sin la linea.');

            $renglones_integra = $self->renglones_del_ticket($self->venta_releida($integra->id));

            $self->assertSame(
                [$self->texto_esperado('Efectivo', '5', 5)],
                $self->lineas_incluye($renglones_integra),
                'La venta de medio unico se calcula con lo que ya hay y sigue mostrando la linea.'
            );
        });
    }
}
