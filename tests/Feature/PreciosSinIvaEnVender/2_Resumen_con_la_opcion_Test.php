<?php

namespace Tests\Feature\PreciosSinIvaEnVender;

/**
 * CA18 de la misión soporte-t251-m83: el gate de `POST api/sale-fiscal-preview`.
 *
 * Hoy el endpoint responde 403 `opcion_apagada` si `vender_factura_a_iva_summary` está apagada. Con la misión
 * responde si CUALQUIERA de las dos opciones (`vender_factura_a_iva_summary` o `vender_net_unit_prices`) está
 * prendida: el desglose neto de Vender necesita el total acumulado que da el preview aunque el dueño no haya
 * pedido el resumen de m75. Con las dos apagadas sigue siendo 403.
 *
 * Los tests fijan las dos columnas de forma explícita en cada caso. Hoy fallan porque la columna nueva no existe
 * (y, aun con ella, porque el gate sólo mira la vieja).
 */
class Resumen_con_la_opcion_Test extends PreciosSinIvaEnVenderTestCase
{
    /**
     * Deja las dos opciones del dueño del fixture en el estado pedido.
     *
     * @param  bool  $resumen  Opción vieja (`vender_factura_a_iva_summary`).
     * @param  bool  $neta     Opción nueva (`vender_net_unit_prices`).
     * @return void
     */
    protected function fijar_opciones($resumen, $neta)
    {
        $this->opcion($resumen);
        $this->prender_opcion_neta($neta);
    }

    /**
     * CA18: con sólo la opción nueva prendida el preview responde 200 `ok` con los importes de E1.
     *
     * @return void
     */
    public function test_con_solo_la_opcion_neta_responde_ok()
    {
        $this->fijar_opciones(false, true);

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1()));

        $this->assertSame('ok', $cuerpo['estado'], 'Con la opción nueva sola, el preview calcula: '.json_encode($cuerpo));
        $this->assertEqualsWithDelta(4104.00, (float) $cuerpo['importes']['total'], self::DELTA, 'Total de E1 con IVA.');
        $this->assertEqualsWithDelta(504.00, (float) $cuerpo['importes']['iva_total'], self::DELTA, 'IVA de E1.');
    }

    /**
     * CA18: con las dos opciones apagadas el preview responde 403 `opcion_apagada`, sin importes y sin escribir.
     *
     * @return void
     */
    public function test_con_las_dos_apagadas_da_403()
    {
        $this->fijar_opciones(false, false);

        $filas_antes = $this->conteo_de_filas();

        $response = $this->previsualizar($this->payload($this->items_e1()));

        $response->assertStatus(403);
        $response->assertJson(['estado' => 'opcion_apagada', 'secuencia' => 1]);

        $this->assertArrayNotHasKey('importes', json_decode($response->getContent(), true), 'Apagadas no se calcula nada.');
        $this->assertSame($filas_antes, $this->conteo_de_filas(), 'Apagadas tampoco escribe nada.');
    }

    /**
     * CA18: con sólo la opción vieja (m75) el preview sigue respondiendo ok, igual que hoy.
     *
     * @return void
     */
    public function test_con_solo_m75_sigue_ok()
    {
        $this->fijar_opciones(true, false);

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1()));

        $this->assertSame('ok', $cuerpo['estado']);
        $this->assertEqualsWithDelta(4104.00, (float) $cuerpo['importes']['total'], self::DELTA, 'Total de E1 con IVA.');
    }

    /**
     * CA18: un empleado del dueño con la opción nueva prendida recibe 200 (el gate lee la fila del dueño), y la
     * cuenta de otro dueño con la opción apagada recibe 403 aunque la del fixture esté prendida.
     *
     * @return void
     */
    public function test_empleado_y_otra_cuenta()
    {
        $this->fijar_opciones(false, true);

        $payload = $this->payload($this->items_e1());

        // Empleado del dueño: lee la opción del dueño, no la suya (que está apagada).
        $empleado = $this->crear_empleado();

        $this->assertSame(0, $this->valor_de_la_opcion_neta($empleado->id), 'La fila del empleado tiene la opción apagada.');

        $this->actingAs($empleado, 'web');

        $del_empleado = $this->previsualizar($payload);

        $del_empleado->assertStatus(200);
        $this->assertSame('ok', json_decode($del_empleado->getContent(), true)['estado']);

        // Otra cuenta (dueño B) con las dos opciones apagadas: 403, aunque la del fixture esté prendida.
        $b = $this->crear_cuenta_b();

        $this->assertSame(0, $this->valor_de_la_opcion_neta($b['dueno']->id), 'La cuenta B nace con la opción apagada.');

        $this->actingAs($b['dueno'], 'web');

        $de_b = $this->previsualizar($payload);

        $de_b->assertStatus(403);
        $de_b->assertJson(['estado' => 'opcion_apagada']);

        $this->assertArrayNotHasKey('importes', json_decode($de_b->getContent(), true), 'La cuenta B no recibe importes.');
    }
}
