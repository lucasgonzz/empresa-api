<?php

namespace Tests\Feature\CentrosDeCosto;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - un comercio SIN la extension no ve nada, no puede imputar y no paga nada (CA15 y CA16).
 *
 * Cubre: los siete endpoints nuevos en 403; mandar imputaciones sin la extension da 422 y no escribe; cero SQL
 * de centros en gastos y compras sin extension (la guarda es la columna `cost_center_allocated` que el
 * documento ya trae cargada); cero SQL sobre las tablas de centros al asentar con contabilidad pero sin
 * centros; el hash de un borrador sin centros es el MISMO que el de develop (si cambiara, la conciliacion
 * nocturna re-asentaria todo lo existente de todos los clientes); y `contabilidad:conciliar` no re-asienta.
 *
 * Los tests de "cero SQL" y "no re-asienta" exigen primero el esquema de la mision (`exigir_esquema`): sin
 * las tablas y las columnas, "no hay SQL de centros" seria verdad por la razon equivocada (nada que consultar).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Sin_extension_no_cambia_nada_Test extends CentrosDeCostoTestCase
{
    /**
     * Hash que develop (0eeb0d67, antes de tocar EntryDraft) calcula para el borrador fijo de
     * `borrador_fijo()`. Se calculo corriendo `EntryDraft::hash()` de develop sobre ese borrador.
     */
    const HASH_DE_DEVELOP = 'e49f74ba9a324c9a607b443414b5805d007437c96f6579a0938b73db41060889';

    /** Hash que develop calcula para un borrador sin renglones (solo la fecha). */
    const HASH_DE_DEVELOP_VACIO = 'bf07d2ded1618bf2911bab254cf0e6d61535d1ea52d7f712a6411f588275f7bc';

    /**
     * Borrador fijo de un gasto repartido en renglones por rol, sin centros: el que fija CA16(c).
     *
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft
     */
    protected function borrador_fijo()
    {
        $borrador = new EntryDraft('2030-06-15', 'Gasto N° 7');

        $borrador->add_line('expenses', 6000, 0, 'expense_concept', 12)
            ->add_line('vat_input', 2100, 0)
            ->add_line('cash', 0, 8100, 'caja', 3);

        return $borrador;
    }

    /**
     * CA15: los endpoints nuevos contestan 403 con el mensaje del middleware cuando el dueño no tiene la
     * extension (aunque tenga contabilidad).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_endpoints_403()
    {
        $this->activar_contabilidad();
        $this->quitar_extension_centros();

        $llamadas = [
            ['GET', 'api/cost-center'],
            ['POST', 'api/cost-center'],
            ['PUT', 'api/cost-center/1'],
            ['DELETE', 'api/cost-center/1'],
            ['GET', 'api/cost-center-report?desde=2030-06-01&hasta=2030-06-30'],
            ['GET', 'api/cost-center-allocations/expense/1'],
            ['GET', 'api/contabilidad/resultados-por-centro?desde=2030-06-01&hasta=2030-06-30'],
        ];

        foreach ($llamadas as $llamada) {

            $respuesta = $this->json($llamada[0], $llamada[1], $llamada[0] === 'POST' ? ['code' => 'HEL', 'name' => 'Helados'] : []);

            $this->assertSame(403, $respuesta->getStatusCode(), $llamada[0].' '.$llamada[1].' sin la extension tiene que dar 403.');
            $this->assertSame(self::MENSAJE_SIN_EXTENSION, $respuesta->json('message'), $llamada[0].' '.$llamada[1].': mensaje del 403.');
        }
    }

    /**
     * CA15: `POST|PUT api/expense` y `POST|PUT api/provider-order` con `cost_center_allocations` no vacio y sin
     * la extension dan 422 con el mensaje exacto y no escriben nada; con `[]` el camino de hoy sigue andando.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_clave_con_datos_sin_extension_422()
    {
        $this->exigir_esquema();

        $this->quitar_extension_centros();

        $hel = $this->crear_centro('HEL', 'Helados');
        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor sin extension');
        $articulo = $this->articulo_al_21();

        $imputaciones = [$this->imputacion($hel, 100)];

        /* Gasto nuevo. */
        $antes = $this->foto_de_documentos();

        $respuesta = $this->postear_gasto($luz, 12100, 2100, $caja, $imputaciones);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_NO_HABILITADO, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 del gasto no escribe nada.');

        /* Compra nueva. */
        $respuesta = $this->postear_compra($proveedor, $articulo, $imputaciones);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_NO_HABILITADO, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 de la compra no escribe nada.');

        /* Edicion de un gasto y de una compra que existen. */
        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja);
        $compra = $this->compra_con_centros($proveedor, $articulo);

        $antes = $this->foto_de_documentos();

        $respuesta = $this->editar_gasto($gasto, $luz, 12100, 2100, $caja, $imputaciones);

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_NO_HABILITADO, $respuesta->json('message'));

        $this->avanzar_reloj();

        $respuesta = $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000, $imputaciones));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_NO_HABILITADO, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'Los 422 de edicion no escriben distribuciones.');

        /* Con [] (sin imputar) todo sigue como siempre. */
        $this->gasto_con_centros($luz, 12100, 2100, $caja, []);
        $this->compra_con_centros($proveedor, $articulo, []);

        $this->assertEquals(0, DB::table('cost_center_allocations')->count(), 'Sin la extension no se guarda ninguna distribucion.');
    }

    /**
     * CA16(a): sin la extension, `POST|PUT api/expense` y `POST|PUT api/provider-order` sin la clave no ejecutan
     * ninguna SQL que mencione `cost_center` (la bandera por documento viene en la fila que ya se leyo). Control
     * positivo: con la extension y una distribucion, el mismo listener SI ve SQL de centros.
     *
     * El Coordinador mide ademas la cantidad total de SQL contra develop (delta = 0).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_cero_sql_de_centros_sin_extension()
    {
        $this->exigir_esquema();

        $this->quitar_extension_centros();
        $this->quitar_extension_contabilidad();

        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor cero sql');
        $articulo = $this->articulo_al_21();

        /* Un gasto y una compra previos para editar. */
        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja);
        $compra = $this->compra_con_centros($proveedor, $articulo);

        $consultas = $this->sql_de(function () use ($luz, $caja, $proveedor, $articulo, $gasto, $compra) {

            $this->postear_gasto($luz, 12100, 2100, $caja)->assertStatus(201);
            $this->editar_gasto($gasto, $luz, 24200, 4200, $caja)->assertStatus(200);
            $this->postear_compra($proveedor, $articulo)->assertStatus(201);

            $this->avanzar_reloj();

            $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000))->assertStatus(200);
        });

        $this->assertGreaterThan(20, count($consultas), 'El listener tiene que haber visto las consultas de las cuatro operaciones.');

        $de_centros = $this->sentencias_que_tocan($consultas, 'cost_center');

        $this->assertCount(0, $de_centros, 'Sin la extension no puede haber SQL de centros de costo. Primera: '.(isset($de_centros[0]) ? $de_centros[0] : ''));

        /* Control positivo: con la extension y una distribucion el listener ve SQL de centros. */
        $this->dar_extension_centros();

        $hel = $this->crear_centro('HEL', 'Helados');

        $con_extension = $this->sql_de(function () use ($luz, $caja, $hel) {
            $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 100)]);
        });

        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($con_extension, 'cost_center_allocations')), 'Control: con la extension y una distribucion SI hay SQL de la distribucion.');
    }

    /**
     * CA16(b): un dueño con contabilidad y SIN centros asienta un gasto y una compra sin ejecutar ninguna SQL
     * sobre `cost_center_allocations` ni `cost_centers`, y las lineas quedan sin centro.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_contabilidad_sin_centros_cero_sql()
    {
        $this->exigir_esquema();

        $this->activar_contabilidad();
        $this->quitar_extension_centros();

        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor contable sin centros');
        $articulo = $this->articulo_al_21();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja);
        $compra = $this->compra_con_centros($proveedor, $articulo);

        $consultas = $this->sql_de(function () {
            $this->procesar();
        });

        $this->assertCount(1, $this->activos_de('expenses', $gasto->id), 'Precondicion: el gasto se asento.');
        $this->assertCount(1, $this->activos_de('provider_orders', $compra->id), 'Precondicion: la compra se asento.');
        $this->assertGreaterThan(10, count($consultas), 'El listener tiene que haber visto las consultas del proceso.');

        $de_centros = $this->sentencias_que_tocan($consultas, 'cost_center_allocations|cost_centers');

        $this->assertCount(0, $de_centros, 'Con contabilidad y sin centros, asentar no consulta las tablas de centros. Primera: '.(isset($de_centros[0]) ? $de_centros[0] : ''));

        $con_centro = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.user_id', $this->usuario()->id)
            ->whereNotNull('l.cost_center_id')
            ->count();

        $this->assertEquals(0, $con_centro, 'Ninguna linea del dueño lleva centro.');
    }

    /**
     * CA16(c): `EntryDraft::hash()` de un borrador sin centros es igual a la cadena que devuelve develop (guardia
     * de regresion). Si cambiara el formato del renglon para todos, la conciliacion nocturna re-asentaria todo lo
     * existente de todos los clientes con contabilidad.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_hash_sin_centros_igual_a_develop()
    {
        $this->assertSame(self::HASH_DE_DEVELOP, $this->borrador_fijo()->hash(), 'El hash de un borrador sin centros no puede cambiar.');
        $this->assertSame(self::HASH_DE_DEVELOP_VACIO, (new EntryDraft('2030-06-15', 'x'))->hash(), 'El hash de un borrador vacio no puede cambiar.');
    }

    /**
     * CA16(c), parte nueva: `add_line` acepta un 6.o parametro `$cost_center_id` y el renglon lo lleva (null por
     * defecto, clave siempre presente); el centro entra al hash SOLO cuando no es null, y centros distintos dan
     * hashes distintos.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_hash_con_centro_cambia_y_la_linea_lo_lleva()
    {
        $sin_centro = $this->borrador_fijo();

        $this->assertArrayHasKey('cost_center_id', $sin_centro->lines[0], 'Todo renglon lleva la clave cost_center_id.');
        $this->assertNull($sin_centro->lines[0]['cost_center_id'], 'Por defecto el centro es null.');

        $con_centro = new EntryDraft('2030-06-15', 'Gasto N° 7');
        $con_centro->add_line('expenses', 6000, 0, 'expense_concept', 12, 5)
            ->add_line('vat_input', 2100, 0)
            ->add_line('cash', 0, 8100, 'caja', 3);

        $this->assertSame(5, $con_centro->lines[0]['cost_center_id'], 'El 6.o parametro de add_line es el centro.');
        $this->assertNull($con_centro->lines[1]['cost_center_id']);
        $this->assertNotSame($sin_centro->hash(), $con_centro->hash(), 'Un renglon con centro cambia el hash.');

        $otro_centro = new EntryDraft('2030-06-15', 'Gasto N° 7');
        $otro_centro->add_line('expenses', 6000, 0, 'expense_concept', 12, 6)
            ->add_line('vat_input', 2100, 0)
            ->add_line('cash', 0, 8100, 'caja', 3);

        $this->assertNotSame($con_centro->hash(), $otro_centro->hash(), 'Dos centros distintos dan hashes distintos.');

        $null_explicito = new EntryDraft('2030-06-15', 'Gasto N° 7');
        $null_explicito->add_line('expenses', 6000, 0, 'expense_concept', 12, null)
            ->add_line('vat_input', 2100, 0)
            ->add_line('cash', 0, 8100, 'caja', 3);

        $this->assertSame(self::HASH_DE_DEVELOP, $null_explicito->hash(), 'Un centro null explicito no cambia el hash.');
    }

    /**
     * CA16(d): `contabilidad:conciliar` sobre asientos creados antes del cambio (documentos sin centros) no
     * agrega ni revierte ningun asiento.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_conciliar_no_reasienta()
    {
        $this->exigir_esquema();

        $this->activar_contabilidad();
        $this->dar_extension_centros();

        $luz = $this->crear_concepto_de_gasto('Luz');
        $caja = $this->crear_caja_abierta('Mostrador');
        $proveedor = $this->crear_proveedor_cc('zz Proveedor conciliar');
        $articulo = $this->articulo_al_21();

        $this->gasto_con_centros($luz, 12100, 2100, $caja);
        $this->compra_con_centros($proveedor, $articulo);
        $this->venta_a_cuenta_corriente($this->articulo_con_costo('zz Articulo conciliar', 600), 1, 1210);

        $this->procesar();

        $estados = function () {
            return DB::table('journal_entries')->where('user_id', $this->usuario()->id)->orderBy('id')->pluck('status', 'id')->all();
        };

        $antes = $estados();

        $this->assertGreaterThan(2, count($antes), 'Precondicion: hay asientos del gasto, la compra y la venta.');

        $this->conciliar();

        $this->assertEquals($antes, $estados(), 'Conciliar no agrega, no revierte ni cambia el estado de ningun asiento existente.');
    }
}
