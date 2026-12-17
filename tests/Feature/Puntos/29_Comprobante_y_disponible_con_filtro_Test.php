<?php

namespace Tests\Feature\Puntos;

use App\Http\Controllers\Pdf\Puntos\PuntosComprobanteHelper;
use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Archivo 29 — CA8: lo que el cliente LEE (comprobante) y lo que Vender pregunta (disponible).
 *
 * El comprobante de una venta de cuenta corriente sin lote imprime hoy "Los puntos de esta compra se
 * acreditan cuando quede paga". Con el filtro prendido eso pasa a ser FALSO: la parte a cuenta
 * corriente nunca suma, así que una venta con regla no puede prometerlo. La mixta, en cambio,
 * imprime lo que sumó al emitirse.
 *
 * Como en el archivo 13, se mide `PuntosComprobanteHelper::renglones_puntos()` y no el PDF armado
 * (los comprobantes terminan con `exit` y matarían el proceso de PHPUnit): ahí vive toda la
 * decisión de qué se imprime.
 *
 * Y `GET api/puntos/disponible/{client}` suma la clave `filtra_por_medio_de_pago` para que Vender
 * sepa si ofrecer "Cobrar una parte ahora".
 */
class Comprobante_y_disponible_con_filtro_Test extends PuntosPorMedioDePagoTestCase
{
    /** La frase de hoy para una venta de cuenta corriente sin puntos todavía. */
    const PROMESA_AL_PAGAR = 'se acreditan cuando quede paga';

    /**
     * Los renglones de puntos del comprobante de una venta, unidos en un solo texto.
     *
     * @param  \App\Models\Sale  $sale
     * @return string
     */
    protected function texto_del_comprobante($sale)
    {
        return implode(' | ', PuntosComprobanteHelper::renglones_puntos($sale->fresh(), $this->comercio()));
    }

    /**
     * Una venta toda a cuenta corriente CON regla no promete puntos "cuando quede paga". La venta
     * anterior al filtro (sin regla) conserva el texto de hoy.
     *
     * @group puntos
     * @test
     */
    public function test_cuenta_corriente_con_regla_no_promete_puntos_al_pagar()
    {
        $this->dar_extencion();

        // Primero un programa con el filtro apagado y una venta de cuenta corriente sin regla.
        $sistema = $this->crear_programa_por_el_abm(0, self::MEDIOS_DE_MASQUITO);

        $cliente = $this->cliente_de_cuenta_corriente();

        $sin_regla = $this->vender_a_cuenta_corriente();

        // Un minuto después se prende el filtro: desde ahí las ventas nacen con regla.
        $this->avanzar_reloj(60);

        $this->editar_programa_por_el_abm($sistema, 1, self::MEDIOS_DE_MASQUITO)->assertStatus(200);

        $con_regla = $this->vender_a_cuenta_corriente();

        $texto_con_regla = $this->texto_del_comprobante($con_regla);

        $this->assertStringNotContainsString(
            self::PROMESA_AL_PAGAR,
            $texto_con_regla,
            'Con regla, la cuenta corriente nunca suma: el comprobante no puede prometer puntos al pagar.'
        );
        $this->assertStringNotContainsString('Sumaste', $texto_con_regla, 'La venta toda a cuenta corriente no sumó nada.');
        $this->assertStringContainsString('Puntos acumulados', $texto_con_regla, 'El saldo acumulado se imprime siempre.');

        // La venta anterior al filtro, sin regla, conserva el texto de hoy.
        $this->assertStringContainsString(
            self::PROMESA_AL_PAGAR,
            $this->texto_del_comprobante($sin_regla),
            'Sin regla el comprobante dice lo de siempre: los puntos se acreditan cuando quede paga.'
        );
    }

    /**
     * La venta mixta imprime los puntos que sumó al emitirse: "Sumaste 1 puntos con esta compra".
     *
     * @group puntos
     * @test
     */
    public function test_la_mixta_imprime_los_puntos_ganados()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $venta = $this->vender_mixta();

        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA, 'El escenario no arrancó con el punto de la mixta.');

        $texto = $this->texto_del_comprobante($venta);

        $this->assertStringContainsString('Sumaste 1 puntos con esta compra', $texto);
        $this->assertStringNotContainsString(self::PROMESA_AL_PAGAR, $texto);
        $this->assertStringContainsString('Puntos acumulados', $texto);
    }

    /**
     * `GET api/puntos/disponible/{client}` informa si el programa filtra por medio de pago: true
     * con el filtro prendido, false con el filtro apagado y false sin programa activo.
     *
     * @group puntos
     * @test
     */
    public function test_disponible_informa_si_filtra_por_medio_de_pago()
    {
        $this->dar_extencion();

        $sistema = $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        // Filtro prendido.
        $this->assertSame(true, $this->filtra_segun_disponible($cliente), 'Con el filtro prendido disponible tiene que decir filtra_por_medio_de_pago: true.');

        // Filtro apagado.
        $this->editar_programa_por_el_abm($sistema, 0)->assertStatus(200);

        $this->assertSame(false, $this->filtra_segun_disponible($cliente), 'Con el filtro apagado tiene que decir false.');

        // Sin programa activo (la rama corta del endpoint): también false, pero la clave está.
        $this->editar_programa_por_el_abm($sistema, 1, null, ['activo' => 0])->assertStatus(200);

        $this->assertSame(false, $this->filtra_segun_disponible($cliente), 'Sin programa activo tiene que decir false.');
    }

    /**
     * Lee `filtra_por_medio_de_pago` de `GET api/puntos/disponible/{client}` exigiendo que la clave exista.
     *
     * @param  \App\Models\Client  $cliente
     * @return mixed
     */
    protected function filtra_segun_disponible($cliente)
    {
        $respuesta = $this->getJson('api/puntos/disponible/'.$cliente->id);

        $respuesta->assertStatus(200);

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertArrayHasKey(
            'filtra_por_medio_de_pago',
            $cuerpo,
            'GET api/puntos/disponible no devolvió filtra_por_medio_de_pago.'
        );

        return $cuerpo['filtra_por_medio_de_pago'];
    }
}
