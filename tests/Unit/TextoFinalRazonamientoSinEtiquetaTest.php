<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\asistente_ia\TextoFinalIaHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261130 (P2, CA8 a CA10): el razonamiento del modelo que llega SIN etiquetas.
 *
 * 🔴 EL CASO REAL (Ferre Total, mensaje 869, WhatsApp): el dueño recibió, en el mismo mensaje, la
 * respuesta en castellano, una nota-instrucción para sí mismo («No prometas tiempos. En una línea.»),
 * cinco párrafos de razonamiento en inglés y, pegada al último con un punto sin espacio, la respuesta
 * final. Ninguna oración traía un marcador, así que el filtro por oración no sacaba casi nada.
 *
 * El fixture es sintético (equivalente al 869, sin datos reales). Los negativos protegen a los nombres
 * de productos en inglés, las marcas, los links y lo que escribió un cliente: tienen que volver byte por
 * byte iguales.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados ni union types.
 *
 * @group chat-ia
 */
class TextoFinalRazonamientoSinEtiquetaTest extends TestCase
{
    /** El mensaje 869, sintético. La última oración inglesa va PEGADA a la respuesta final. */
    const SINTETICO_869 = <<<'TXT'
Quedó reportado a soporte: van a ver la diferencia entre los $12.345,60 que te mostré y los $18.518,40 que calculó la venta, y te contestan por el chat de soporte del sistema.

No prometas tiempos. En una línea.

Actually he says "La vendí a 12". The card is still in "propuesta" state (not confirmed). There might be a pending card #45. He hasn't asked me to confirm or cancel it. But he's moved on to reporting the error.

He didn't say to confirm the sale. He said he sold it at 12 and wants the error reported. The card #45 is still pending.

But actually, maybe keep it short. He asked me to report the error. I did.

Hmm, but there's a rule about not repeating pending stuff that's already handled. He might want to cancel it since he sold at 12 manually. But he didn't ask.

Actually, let me just report and add one line offering to cancel the pending card since the amount doesn't match.Quedó reportado a soporte: van a revisar por qué la consulta te mostró $12.345,60 y la tarjeta de venta calculó $18.518,40. Te contestan por el chat de soporte del sistema.

La tarjeta de venta con los $18.518,40 sigue esperando confirmación: si ya la hiciste a $12 por tu cuenta, la cancelo para que no quede pendiente.
TXT;

    /**
     * 🔴 CA8: del 869 queda sólo la respuesta final (la cola pegada y el párrafo que le sigue).
     *
     * @test
     */
    public function el_869_sintetico_queda_en_la_respuesta_final()
    {
        $esperado = 'Quedó reportado a soporte: van a revisar por qué la consulta te mostró $12.345,60 y la tarjeta de venta calculó $18.518,40. Te contestan por el chat de soporte del sistema.'
            . "\n\n"
            . 'La tarjeta de venta con los $18.518,40 sigue esperando confirmación: si ya la hiciste a $12 por tu cuenta, la cancelo para que no quede pendiente.';

        $this->assertSame($esperado, TextoFinalIaHelper::limpiar(self::SINTETICO_869, []));
    }

    /**
     * 🔴 CA9 (primera parte): razonamiento en inglés sin cola pegada. No hay forma de saber cuál de las dos
     * partes en castellano es la final, así que quedan las dos (sin el razonamiento).
     *
     * @test
     */
    public function sin_cola_pegada_quedan_antes_y_despues()
    {
        $texto = "Te dejé la tarjeta de la venta.\n\nThe user wants a sale. He said he will pay in cash. I think the card is fine.\n\n¿La confirmo?";

        $this->assertSame("Te dejé la tarjeta de la venta.\n\n¿La confirmo?", TextoFinalIaHelper::limpiar($texto, []));
    }

    /**
     * 🔴 CA9 (segunda parte): una nota-instrucción en el mismo párrafo que otra nota se saca sola.
     *
     * @test
     */
    public function la_nota_sola_se_saca()
    {
        $this->assertSame(
            'Listo, quedó cargado.',
            TextoFinalIaHelper::limpiar("Listo, quedó cargado.\n\nNo prometas tiempos. En una línea.", [])
        );
    }

    /**
     * Los casos que NO se pueden tocar (CA10): nombres de productos y títulos en inglés, marcas, links,
     * lo que escribió un cliente, instrucciones que son parte de la respuesta y un texto sólo en inglés.
     *
     * @return array<string, array<int, string>>
     */
    public function negativos()
    {
        return [
            'a títulos en inglés dentro de una oración'      => ['Tenés 3 unidades de Let It Be (vinilo) y 2 de The Dark Side of the Moon a $25.000 cada uno.'],
            'b lista con marcas y siglas'                    => ["Encontré:\n- Stella Artois 1L: 24 u.\n- LED Philips 9W: 10 u.\n- Monitor LG 24 for gaming with HDMI and the stand: \$300.000"],
            'c nombre largo en inglés y una oración nuestra' => ['Monitor LG 24 for gaming with HDMI and the stand: $300.000. Es el único con stock.'],
            'd link con mayúsculas y punto'                  => ['El link es https://www.example.com/The-Best-Of-You-Is-Here.Html y ahí lo ves.'],
            'e lo que escribió el cliente, entre comillas'   => ['El cliente escribió: "I will pay tomorrow, thanks for all the help with the order". ¿Le contesto?'],
            'f «no prometas» dentro de una frase real'       => ['No prometas tiempos de entrega al cliente si no tenés el stock confirmado.'],
            'g «en una línea» con dos puntos'                => ['En una línea: el pedido salió hoy.'],
            'h texto sólo en inglés, sin castellano'         => ['Let It Be is the best album. The Beatles released it in 1970.'],
        ];
    }

    /**
     * 🔴 CA10: cada negativo vuelve igual, byte por byte.
     *
     * @dataProvider negativos
     * @test
     *
     * @param  string  $texto
     */
    public function los_negativos_vuelven_igual($texto)
    {
        $this->assertSame($texto, TextoFinalIaHelper::limpiar($texto, []));
    }
}
