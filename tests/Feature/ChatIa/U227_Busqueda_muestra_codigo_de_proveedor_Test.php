<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\Article;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261202 (P2, búsqueda por número) — la fila de `consultar_stock_de_articulos` muestra el
 * código de proveedor.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 101, mensaje 906). Buscando «130110» el asistente encontraba el artículo
 * (el código de proveedor «0130110» entra en la búsqueda), pero la fila traía `codigo` = `bar_code ?? provider_code`:
 * con código de barras propio («15342») el de proveedor no se veía y el modelo concluyó que «el código de proveedor
 * no aparece en la búsqueda». Ahora la fila trae también `codigo_de_proveedor`, AL FINAL y sólo si lo tiene.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U227_Busqueda_muestra_codigo_de_proveedor_Test extends EmpresaTestCase
{
    /**
     * 🔴 CA14: la búsqueda «130110» encuentra el artículo con `bar_code` «15342» y `provider_code` «0130110», y su fila
     * trae `codigo_de_proveedor` = «0130110»; un artículo sin código de proveedor no trae la clave.
     *
     * @test
     */
    public function la_fila_trae_el_codigo_de_proveedor()
    {
        $dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $con_codigo = Article::create([
            'name'          => 'ESPARRAGO 250 MM P227',
            'user_id'       => $dueno->id,
            'status'        => 'active',
            'bar_code'      => '15342',
            'provider_code' => '0130110',
            'final_price'   => 200,
            'stock'         => 3,
        ]);

        $sin_codigo = Article::create([
            'name'        => 'ESPARRAGO 360 MM P227',
            'user_id'     => $dueno->id,
            'status'      => 'active',
            'bar_code'    => '15343',
            'final_price' => 200,
            'stock'       => 3,
        ]);

        $filas = ConsultasSistemaIaHelper::stock_de_articulos($dueno->id, '130110');

        $fila = null;

        foreach ($filas as $candidata) {
            if ($candidata['id'] === (int) $con_codigo->id) {
                $fila = $candidata;
            }
        }

        $this->assertNotNull($fila, 'La búsqueda por el código de proveedor sin el cero encuentra el artículo.');
        $this->assertSame('15342', $fila['codigo'], 'El código de la fila sigue siendo el de barras.');
        $this->assertSame('0130110', $fila['codigo_de_proveedor']);

        $fila_sin_codigo = ConsultasSistemaIaHelper::stock_de_articulos($dueno->id, 'ESPARRAGO 360 MM P227');

        $this->assertCount(1, $fila_sin_codigo);
        $this->assertSame((int) $sin_codigo->id, $fila_sin_codigo[0]['id']);
        $this->assertArrayNotHasKey('codigo_de_proveedor', $fila_sin_codigo[0], 'Sin código de proveedor, la fila queda como era.');
    }
}
