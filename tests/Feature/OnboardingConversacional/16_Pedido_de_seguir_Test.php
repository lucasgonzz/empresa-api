<?php

namespace Tests\Feature\OnboardingConversacional;

/**
 * Misión asistente-diario-20261226, AD1 (baja) — «Dime» es pedir la pregunta.
 *
 * EL CASO (Servian, conv. 62, msj 169-173): el asistente preguntó por los proveedores el 24/12; el 25/12 el dueño contestó «Dime»
 * (le pedía la pregunta) y el asistente respondió «No me dijiste todavía con qué proveedores trabajás…», con tono de reproche.
 *
 * Contrato: el bloque en curso dice que «dime/decime/dale/a ver» pide la pregunta: hacerla directo, sin «no me dijiste» ni
 * «todavía». El bloque sigue entrando en 2.500 caracteres con las 32 claves que faltan.
 *
 * 🔴 Datos ficticios. PHP 7.4: sin match, sin nullsafe, sin str_contains.
 */
class Pedido_de_seguir_Test extends OnboardingTestCase
{
    /**
     * CA1 y CA2: el bloque del turno atendido trae la regla en una línea corta y sigue entrando en el techo.
     *
     * @group onboarding-conversacional
     * @test
     */
    public function test_un_pedido_de_seguir_se_contesta_con_la_pregunta_directa()
    {
        $this->el_dueno_escribe('Dime');

        $bloque = $this->bloque_de_onboarding();

        $this->assertNotSame('', $bloque, 'Precondición: viaja el bloque de onboarding.');

        // La línea de la regla: la única que nombra «no me dijiste».
        $reglas = preg_grep('/no me dijiste/u', explode("\n", $bloque));

        $this->assertCount(1, $reglas, 'Falta en el bloque la regla del pedido de seguir («dime», «dale»).');

        $regla = mb_strtolower(reset($reglas));

        foreach (['dime', 'decime', 'dale', 'a ver', 'pide la pregunta', 'directo', 'todavía'] as $frase) {

            $this->assertTrue(mb_strpos($regla, $frase) !== false, 'La regla no dice «' . $frase . '»: ' . $regla);
        }

        $this->assertLessThanOrEqual(100, mb_strlen($regla), 'La regla es una línea corta.');
        $this->assertLessThanOrEqual(2500, mb_strlen($bloque), 'El bloque entra en 2500 (largo ' . mb_strlen($bloque) . ').');
    }
}
