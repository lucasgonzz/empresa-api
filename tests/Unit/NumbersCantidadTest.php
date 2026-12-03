<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\Numbers;
use PHPUnit\Framework\TestCase;

/**
 * Misión `compras-cantidades-decimales` (3/12/2026) — criterio de aceptación CA8.
 *
 * `Numbers::cantidad($valor)` formatea una cantidad para mostrarla en texto (descripción del
 * total de la compra, PDF): sin ceros de más, coma decimal y sin separador de miles. Una compra
 * entera tiene que seguir diciendo "10" (no "10.00") ahora que el pivote es decimal.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 */
class NumbersCantidadTest extends TestCase
{
    /**
     * Casos de formato: [valor de entrada, texto esperado].
     *
     * @return array<string,array{0:mixed,1:string}>
     */
    public function casos_de_formato()
    {
        return [
            'entero'                       => [10, '10'],
            'decimal con ceros (string)'   => ['10.00', '10'],
            'medio'                        => [2.5, '2,5'],
            'cuarto (string)'              => ['1.25', '1,25'],
            'redondea a dos decimales'     => [1.255, '1,26'],
            'mil sin separador de miles'   => [1000, '1000'],
            'null'                         => [null, ''],
            'vacío'                        => ['', ''],
        ];
    }

    /**
     * CA8 — enteros y decimales se formatean como dice el plan.
     *
     * @group compras
     * @dataProvider casos_de_formato
     * @test
     */
    public function formatea_enteros_y_decimales($valor, $esperado)
    {
        $this->assertTrue(
            method_exists(Numbers::class, 'cantidad'),
            'Falta Numbers::cantidad($valor).'
        );

        $this->assertSame($esperado, Numbers::cantidad($valor));
    }
}
