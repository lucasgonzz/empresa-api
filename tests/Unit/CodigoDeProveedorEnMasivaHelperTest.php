<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\article\CodigoDeProveedorEnMasivaHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261202 (P2) — el cálculo del código de proveedor nuevo, aislado (sin base).
 *
 * `CodigoDeProveedorEnMasivaHelper::transformar($codigo, $operacion, $prefijo)` es la ÚNICA cuenta: la usan la
 * vista previa de la tarjeta y la cola al aplicar. Si esto está bien, lo que la persona ve es lo que se guarda.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto (nada de lo propio de PHP 8).
 *
 * @group chat-ia
 */
class CodigoDeProveedorEnMasivaHelperTest extends TestCase
{
    /**
     * Casos de cálculo: [código, operación, prefijo, resultado esperado].
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function casos_de_calculo()
    {
        $ceros = 'quitar_ceros_a_la_izquierda';
        $quitar = 'quitar_prefijo';
        $agregar = 'agregar_prefijo';

        return [
            'ceros: un cero adelante'                   => ['0130110', $ceros, '', '130110'],
            'ceros: dos ceros adelante'                 => ['00456', $ceros, '', '456'],
            'ceros: sólo ceros queda vacío'             => ['000', $ceros, '', ''],
            'ceros: con letras no cambia'               => ['R100', $ceros, '', 'R100'],
            'ceros: recorta los espacios'               => [' 0123 ', $ceros, '', '123'],
            'ceros: vacío'                              => ['', $ceros, '', ''],
            'ceros: el cero del medio se respeta'       => ['10020', $ceros, '', '10020'],
            'prefijo: sacar un cero'                    => ['0130110', $quitar, '0', '130110'],
            'prefijo: sólo saca UNA vez'                => ['00456', $quitar, '0', '0456'],
            'prefijo: sin distinguir mayúsculas'        => ['RB-12', $quitar, 'rb-', '12'],
            'prefijo: si no empieza igual, no cambia'   => ['12', $quitar, 'RB-', '12'],
            'agregar: lo suma'                          => ['123', $agregar, 'R-', 'R-123'],
            'agregar: si ya lo tiene, no lo repite'     => ['R-5', $agregar, 'R-', 'R-5'],
            'agregar: vacío queda vacío'                => ['', $agregar, 'R-', ''],
        ];
    }

    /**
     * Ronda 2 (revisión 1, menor a): un espacio entre los ceros y el resto no deja el código con un espacio adelante.
     *
     * @test
     */
    public function recorta_los_espacios_despues_de_transformar()
    {
        $this->assertSame('123', CodigoDeProveedorEnMasivaHelper::transformar('0 123', 'quitar_ceros_a_la_izquierda', ''));
        $this->assertSame('123', CodigoDeProveedorEnMasivaHelper::transformar('RB- 123', 'quitar_prefijo', 'RB-'));
    }

    /**
     * @dataProvider casos_de_calculo
     * @test
     *
     * @param  string  $codigo
     * @param  string  $operacion
     * @param  string  $prefijo
     * @param  string  $esperado
     */
    public function calcula_el_codigo_nuevo($codigo, $operacion, $prefijo, $esperado)
    {
        $this->assertSame($esperado, CodigoDeProveedorEnMasivaHelper::transformar($codigo, $operacion, $prefijo));
    }

    /**
     * Un código null se trata como vacío (el artículo no tiene código de proveedor).
     *
     * @test
     */
    public function un_codigo_null_queda_vacio()
    {
        $this->assertSame('', CodigoDeProveedorEnMasivaHelper::transformar(null, 'quitar_ceros_a_la_izquierda', ''));
    }
}
