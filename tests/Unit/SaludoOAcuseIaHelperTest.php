<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261201 (P4, CA18): el detector de saludos y acuses de recibo.
 *
 * 🔴 EL CASO REAL (San Blas, WhatsApp): el dueño contestaba «Buenas», «Que bueno», «Bueno» a una pregunta del
 * onboarding, y el asistente las tomaba por una respuesta nueva: repreguntaba lo mismo (P4b) o repetía lo
 * guardado entero (P4a). El detector decide si un mensaje es SÓLO una cortesía: un saludo, un acuse, un «gracias»
 * o un emoji, sin ningún contenido.
 *
 * El helper es una función pura (sin base ni estado): recibe el texto que escribió la persona y devuelve true
 * sólo si TODO el texto es una secuencia de cortesías (≤ 40 caracteres, sin tildes ni puntuación, ni emojis). En
 * cuanto hay un pedido, una pregunta o un dato («Buenas, ¿cuánto vendí hoy?», «Dale, cargale 4»), es false.
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class SaludoOAcuseIaHelperTest extends TestCase
{
    /** El nombre completo de la clase que todavía no existe (se arma como texto para fallar con un mensaje claro). */
    const CLASE = 'App\\Http\\Controllers\\Helpers\\asistente_ia\\SaludoOAcuseIaHelper';

    /**
     * Los mensajes que son sólo una cortesía.
     *
     * @return array<string, array{0: string}>
     */
    public function saludos_y_acuses_data()
    {
        $textos = ['Buenas', 'Que bueno', 'Bueno', 'Dale', 'ok', 'Hola!', 'Buen día', '👍', 'Si'];

        $casos = [];

        foreach ($textos as $texto) {
            $casos['«' . $texto . '»'] = [$texto];
        }

        return $casos;
    }

    /**
     * Los mensajes que traen contenido: un pedido, una pregunta o un dato aparte de la cortesía.
     *
     * @return array<string, array{0: string}>
     */
    public function pedidos_que_no_son_solo_saludo_data()
    {
        $textos = [
            'Buenas, ¿cuánto vendí hoy?',
            'Dale, cargale 4',
            'En algun momento te dejo el audio sii',
            'Bueno, trabajo con Ferrum',
            'Dale, contame',
            'Si, con Ferrum',
            'Hola, perdón la demora',
        ];

        $casos = [];

        foreach ($textos as $texto) {
            $casos['«' . $texto . '»'] = [$texto];
        }

        return $casos;
    }

    /**
     * 🔴 CA18: saludos, acuses, «gracias» y emojis solos son una cortesía. Hoy el helper no existe.
     *
     * @dataProvider saludos_y_acuses_data
     * @test
     *
     * @param  string  $texto
     */
    public function saludos_y_acuses($texto)
    {
        $this->assertTrue(class_exists(self::CLASE), 'Falta la clase ' . self::CLASE . '.');

        $clase = self::CLASE;

        $this->assertTrue($clase::es_saludo_o_acuse($texto), '«' . $texto . '» es sólo una cortesía.');
    }

    /**
     * 🔴 CA18: apenas hay un pedido, una pregunta o un dato, no es una cortesía. (Son guardas de regresión del
     * detector, pero hoy fallan porque el helper no existe.)
     *
     * @dataProvider pedidos_que_no_son_solo_saludo_data
     * @test
     *
     * @param  string  $texto
     */
    public function pedidos_que_no_son_solo_saludo($texto)
    {
        $this->assertTrue(class_exists(self::CLASE), 'Falta la clase ' . self::CLASE . '.');

        $clase = self::CLASE;

        $this->assertFalse($clase::es_saludo_o_acuse($texto), '«' . $texto . '» trae contenido: no es sólo una cortesía.');
    }
}
