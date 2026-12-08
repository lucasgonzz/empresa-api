<?php

namespace Tests\Feature\OnboardingConversacional;

/**
 * Misión asistente-diario-20261207, unidad U8 (H9, media) — el cuestionario ofrece dejar andando lo que el sistema ya hace.
 *
 * 🔴 EL CASO REAL (San Blas, conv. 88): durante el cuestionario del negocio el dueño pidió «que me avises todos los días qué
 * tengo que pedir y a qué proveedor». El asistente lo anotó como dato del negocio, pero el sistema ya lo resuelve: una tarea
 * diaria (`programar_tarea_del_asistente`) que consulta los faltantes por proveedor, o los avisos de stock en cero
 * (`proponer_avisos_por_whatsapp`). Ofrecérselo ya, además de anotarlo, es lo que le da valor al pedido.
 *
 * Contrato (CA21): una línea nueva en la rama atendida del bloque del cuestionario («ofrecé dejarlo andando ya» con
 * `programar_tarea_del_asistente`); con las 32 claves faltantes el bloque sigue midiendo 2.500 como máximo y NO pierde esa
 * frase por el corte final; en el turno desatendido (donde no se puede guardar ni programar nada) no va.
 *
 * 🔴 Datos ficticios. PHP 7.4: sin match, sin nullsafe, sin str_contains.
 */
class Ofrece_dejar_andando_lo_que_existe_Test extends OnboardingTestCase
{
    /**
     * CA21: el bloque atendido trae la línea y entra en 2.500 con las 32 claves faltantes; el desatendido no la trae.
     *
     * @group onboarding-conversacional
     * @test
     */
    public function test_ofrece_dejarlo_andando_y_entra_en_el_techo()
    {
        $this->el_dueno_escribe('Hola, ¿andás?');

        $bloque = $this->bloque_de_onboarding();

        $this->assertNotSame('', $bloque, 'Precondición: viaja el bloque de onboarding.');

        // Precondición: están las 32 claves faltantes (el caso más largo).
        $this->assertStringContainsString('Claves que faltan (usalas en temas):', $bloque);

        $this->assertTrue(strpos($bloque, 'ofrecé dejarlo andando ya') !== false, 'Falta en el bloque: ofrecé dejarlo andando ya');
        $this->assertTrue(strpos($bloque, 'programar_tarea_del_asistente') !== false, 'Falta en el bloque: programar_tarea_del_asistente');
        $this->assertTrue(strpos($bloque, 'proponer_avisos_por_whatsapp') !== false, 'Falta en el bloque: proponer_avisos_por_whatsapp');

        // El techo con todas las claves faltantes, sin que el corte final se lleve la línea ni el cierre del bloque.
        $this->assertLessThanOrEqual(2500, mb_strlen($bloque), 'El bloque entra en 2500 (largo ' . mb_strlen($bloque) . ').');
        $this->assertStringEndsWith('</onboarding_del_negocio>', $bloque);

        // Lo que fijan los otros tests sigue en pie: ninguna regla se acortó para hacer lugar.
        $this->assertTrue(strpos($bloque, 'repreguntá UNA sola vez') !== false, 'Falta en el bloque: repreguntá UNA sola vez');
        $this->assertTrue(strpos($bloque, 'repetí en UNA frase lo que entendiste') !== false, 'Falta en el bloque: repetí en UNA frase lo que entendiste');
        $this->assertTrue(strpos($bloque, 'no la canceles') !== false, 'Falta en el bloque: no la canceles');

        // En el turno desatendido (la tarea despertó sola: no se puede guardar ni programar) la línea no va.
        $this->despierta_y_corre_el_turno();

        $desatendido = $this->bloque_de_onboarding();

        $this->assertNotSame('', $desatendido, 'Precondición: el turno desatendido también lleva el bloque.');
        $this->assertStringContainsString('En este turno no podés guardar ni marcar nada', $desatendido);
        $this->assertStringNotContainsString('ofrecé dejarlo andando ya', $desatendido);
    }
}
