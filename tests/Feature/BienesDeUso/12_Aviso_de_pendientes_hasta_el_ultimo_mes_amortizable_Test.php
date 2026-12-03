<?php

namespace Tests\Feature\BienesDeUso;

/**
 * Bienes de uso (d2), verificacion en pantalla - el aviso "Hay amortizaciones sin registrar hasta mm/aaaa" tiene que
 * decir hasta el ULTIMO MES QUE SE PUEDE AMORTIZAR (el anterior al actual) y no aparecer si ya esta todo registrado
 * hasta ese mes. El valor residual contable a una fecha NO cambia (plan CA5): cuenta el mes de esa fecha completo.
 *
 * Contrato que fijan estos tests: `GET fixed-assets` devuelve `amortize_until` ('AAAA-MM' = el menor entre el mes de
 * la fecha pedida y el ultimo mes amortizable) y, por renglon, `pending_to_register` (bool: falta registrar algo
 * hasta `amortize_until`). `pending` conserva su significado (teorico a la fecha > registrado).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Aviso_de_pendientes_hasta_el_ultimo_mes_amortizable_Test extends BienesDeUsoTestCase
{
    /**
     * Listado a una fecha.
     *
     * @param string $fecha
     * @return array
     */
    protected function listado_al($fecha)
    {
        return $this->getJson('api/fixed-assets?date='.$fecha)->assertStatus(200)->json();
    }

    /**
     * Hoy 03/12/2026, bien de 20.000 por mes con alta 01/01/2026 y cuotas hasta 10/2026: el aviso es hasta 11/2026
     * (no 12/2026, que todavia no se puede amortizar); registrada noviembre, el aviso desaparece aunque el valor
     * residual a hoy siga contando diciembre (240.000 amortizados).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_aviso_llega_hasta_el_ultimo_mes_amortizable_y_se_apaga_al_registrarlo()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2026-12-03');

        $bien = $this->crear_bien(['acquired_at' => '2026-01-01']);

        $this->assertSame(0, $this->amortizar('2026-10'));

        $lista = $this->listado_al('2026-12-03');

        $this->assertSame('2026-11', $lista['amortize_until'], 'Hoy 03/12 se puede amortizar hasta noviembre.');
        $this->assertTrue((bool) $lista['models'][0]['pending_to_register'], 'Falta registrar noviembre.');
        $this->assertEqualsWithDelta(240000, (float) $lista['models'][0]['accumulated'], self::DELTA, 'Plan CA5: a una fecha cuenta el mes de esa fecha (12 meses).');

        $this->assertSame(0, $this->amortizar());

        $lista = $this->listado_al('2026-12-03');

        $this->assertSame('2026-11', $lista['amortize_until']);
        $this->assertFalse((bool) $lista['models'][0]['pending_to_register'], 'Registrado hasta noviembre: no hay aviso.');
        $this->assertTrue((bool) $lista['models'][0]['pending'], 'pending sigue siendo el teorico (incluye diciembre).');
        $this->assertEqualsWithDelta(240000, (float) $lista['models'][0]['accumulated'], self::DELTA);
    }

    /**
     * Una fecha pasada manda sobre el tope: al 30/06/2026 con todo registrado no hay nada que avisar y el mes del
     * aviso es junio; un bien que todavia no existe en el mes tope (alta en diciembre) no genera aviso.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_con_fecha_pasada_o_alta_posterior_al_tope_no_hay_aviso()
    {
        $this->dar_extension_bienes();
        $this->mover_reloj('2026-12-03');

        $this->crear_bien(['acquired_at' => '2026-01-01']);
        $nuevo = $this->crear_bien(['name' => 'Camara nueva', 'acquired_at' => '2026-12-01']);

        $this->assertSame(0, $this->amortizar());

        $pasada = $this->listado_al('2026-06-30');

        $this->assertSame('2026-06', $pasada['amortize_until']);

        foreach ($pasada['models'] as $renglon) {
            $this->assertFalse((bool) $renglon['pending_to_register'], 'Todo registrado al 06/2026.');
        }

        $hoy = $this->listado_al('2026-12-03');

        foreach ($hoy['models'] as $renglon) {

            if ((int) $renglon['id'] === (int) $nuevo['id']) {
                $this->assertFalse((bool) $renglon['pending_to_register'], 'Alta en diciembre: nada que registrar hasta noviembre.');
                $this->assertTrue((bool) $renglon['pending'], 'Pero su cuota de diciembre cuenta en el valor a la fecha.');
            }
        }
    }
}
