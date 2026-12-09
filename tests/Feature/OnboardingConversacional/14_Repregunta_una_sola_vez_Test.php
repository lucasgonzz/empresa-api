<?php

namespace Tests\Feature\OnboardingConversacional;

/**
 * Misión asistente-diario-20261206, unidad U7 (G11, baja) — el cuestionario repregunta UNA sola vez.
 *
 * 🔴 EL CASO REAL (San Blas, conv. 83, msj 357-366): «Sí sí así es» confirmaba la corrección de SEM→CEM y el asistente insistió por
 * tercera vez con la meta del año (msj 358, 360, 362, 364). La regla vigente es «Si la respuesta no encaja con la pregunta, sumala
 * donde encaja o repreguntá.» y no tiene tope: el modelo repreguntaba una y otra vez la misma cosa.
 *
 * Contrato: «sumala donde encaja y repreguntá UNA sola vez; si tampoco la contesta (o el sí es a otra cosa), pasá a la siguiente y
 * retomala otro día». El bloque sigue entrando en 2.500 caracteres con las 32 claves que faltan, y conserva «repreguntá» (lo fija
 * `13_…`) y la regla de plata (`repetí en UNA frase lo que entendiste`).
 *
 * 🔴 Datos ficticios. PHP 7.4: sin match, sin nullsafe, sin str_contains.
 */
class Repregunta_una_sola_vez_Test extends OnboardingTestCase
{
    /**
     * CA20: el bloque del cuestionario dice «repreguntá UNA sola vez» y «pasá a la siguiente», y con todas las claves faltantes sigue
     * entrando en 2.500 caracteres.
     *
     * @group onboarding-conversacional
     * @test
     */
    public function test_repregunta_una_sola_vez_y_entra_en_el_techo()
    {
        $this->el_dueno_escribe('Hola, ¿andás?');

        $bloque = $this->bloque_de_onboarding();

        $this->assertNotSame('', $bloque, 'Precondición: viaja el bloque de onboarding.');

        $this->assertTrue(strpos($bloque, 'Si la respuesta no encaja con la pregunta') !== false, 'Falta en el bloque: ' . 'Si la respuesta no encaja con la pregunta');
        $this->assertTrue(strpos($bloque, 'repreguntá UNA sola vez') !== false, 'La repregunta tiene tope.' . ' — falta en el bloque: ' . 'repreguntá UNA sola vez');
        $this->assertTrue(strpos($bloque, 'pasá a la siguiente') !== false, 'Si tampoco la contesta, se sigue.' . ' — falta en el bloque: ' . 'pasá a la siguiente');
        $this->assertTrue(strpos($bloque, 'retomala otro día') !== false, 'Falta en el bloque: ' . 'retomala otro día');

        // Lo que ya fijaban los otros tests sigue en pie.
        $this->assertTrue(strpos($bloque, 'repetí en UNA frase lo que entendiste') !== false, 'Falta en el bloque: ' . 'repetí en UNA frase lo que entendiste');

        // El techo con todas las claves faltantes (32).
        $this->assertLessThanOrEqual(2500, mb_strlen($bloque), 'El bloque entra en 2500 (largo ' . mb_strlen($bloque) . ').');
    }
}
