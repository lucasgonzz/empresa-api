<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Article;
use App\Models\Client;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61): CA4 y CA13.
 *
 * Una copia con inventario propio (stock distinto de 0/NULL, movimientos propios, depósito con cantidad,
 * variantes, stock negativo) o ambigua (dos copias vivas del mismo origen en el mismo cliente) NO se toca
 * cuando el origen se repone ni cuando se agota: la propagación sólo cambia la disponibilidad de las
 * copias "sin inventario propio". Cada caso repone +10 y después saca -10 sobre el origen por el endpoint
 * real y compara la copia con su estado inicial.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_copias_con_inventario_propio_Test extends DisponibilidadDeCopiasTestCase
{
    /**
     * Arma Fénix → Galván con sus sucursales.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->escenario();
        $this->armar_sucursales();
    }

    /**
     * Repone +10 y saca -10 sobre el origen (los dos sentidos de la transición) y verifica que las
     * copias dadas quedan igual en los dos pasos, junto con todo lo demás de cada una.
     *
     * @param  \App\Models\Article $origen
     * @param  array               $copias  [id => stock esperado en los dos pasos (null = NULL)]
     * @return void
     */
    protected function verificar_que_no_se_tocan($origen, array $copias)
    {
        $fotos = [];
        foreach ($copias as $id => $stock) {
            $fotos[$id] = $this->foto_de_copia($id);
        }

        $this->reponer($origen, 10)->assertStatus(201);
        $this->verificar_copias($copias, $fotos, 'después de reponer +10');

        $this->sacar($origen, 10)->assertStatus(201);
        $this->verificar_copias($copias, $fotos, 'después de sacar -10');
    }

    /**
     * Compara el stock y la foto de cada copia contra lo esperado.
     *
     * @param  array  $copias  [id => stock esperado]
     * @param  array  $fotos   [id => foto inicial]
     * @param  string $momento Texto para el mensaje.
     * @return void
     */
    protected function verificar_copias(array $copias, array $fotos, $momento)
    {
        foreach ($copias as $id => $stock) {
            $this->assertSame(is_null($stock) ? null : (float) $stock, $this->stock_de($id), 'Copia ' . $id . ' ' . $momento . ': el stock no cambia.');
            $this->assertEquals($fotos[$id], $this->foto_de_copia($id), 'Copia ' . $id . ' ' . $momento . ': el resto no cambia.');
        }
    }

    /**
     * CA4a — copia con stock propio (7) y sin movimientos: sigue en 7 en los dos sentidos.
     *
     * @test
     */
    public function test_copia_con_stock_propio()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, 7);

        $this->verificar_que_no_se_tocan($origen, [$copia->id => 7]);
    }

    /**
     * CA4b — copia en 0 con dos movimientos propios (+2, -2): tiene inventario propio, sigue en 0 y con
     * sus 2 movimientos.
     *
     * @test
     */
    public function test_copia_con_movimientos_propios()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, 0);
        $this->movimiento_propio($copia->id, 2);
        $this->movimiento_propio($copia->id, -2);

        $this->verificar_que_no_se_tocan($origen, [$copia->id => 0]);

        $this->assertEquals(2, $this->movimientos_de($copia->id), 'Sigue con sus 2 movimientos propios.');
    }

    /**
     * CA4c — copia con depósito con cantidad (3) y stock 3: sigue en 3.
     *
     * @test
     */
    public function test_copia_con_deposito_con_cantidad()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, 3);
        DB::table('address_article')->insert([
            'article_id' => $copia->id,
            'address_id' => $this->sucursal_galvan->id,
            'amount'     => 3,
        ]);

        $this->verificar_que_no_se_tocan($origen, [$copia->id => 3]);

        $this->assertEquals(3.0, $this->deposito_de($copia->id, $this->sucursal_galvan->id), 'El depósito conserva su cantidad.');
    }

    /**
     * CA4d — copia con una variante y stock 0: sigue en 0 y la variante queda intacta.
     *
     * @test
     */
    public function test_copia_con_variantes()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, 0);
        $variante = $this->variante_propia($copia->id);

        $this->verificar_que_no_se_tocan($origen, [$copia->id => 0]);

        $this->assertEquals(1, DB::table('article_variants')->where('id', $variante->id)->where('article_id', $copia->id)->count(), 'La variante sigue ahí.');
    }

    /**
     * CA4e — copia en negativo (-1) sin movimientos: el negativo propio no se pisa.
     *
     * @test
     */
    public function test_copia_en_negativo()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, -1);

        $this->verificar_que_no_se_tocan($origen, [$copia->id => -1]);
    }

    /**
     * CA4f — dos copias vivas del mismo origen en el mismo cliente son ambiguas: ninguna se toca.
     *
     * @test
     */
    public function test_copias_duplicadas()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $primera = $this->copia_manual($origen, null, 0);
        $segunda = $this->copia_manual($origen, null, 0);

        $this->verificar_que_no_se_tocan($origen, [$primera->id => 0, $segunda->id => 0]);
    }

    /**
     * CA13 — una sola regla: `check_is_agotado` (el método viejo) con el origen agotado ya no pone en 0 a
     * una copia con stock propio 7 (hoy sí lo hace: es la regla vieja que pisa stock propio).
     *
     * @test
     */
    public function test_check_is_agotado_usa_la_misma_regla()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_manual($origen, null, 7);

        $this->helper()->check_is_agotado(Article::find($origen->id));

        $this->assertEquals(7.0, $this->stock_de($copia->id), 'check_is_agotado no pisa el stock propio de la copia.');
    }

    /**
     * CA13 — con una vinculación a un cliente en la papelera, `check_is_agotado` no lanza excepción
     * (hoy rompe: `$inventory_linkage->client` es null) y sigue sirviendo al cliente vivo.
     *
     * @test
     */
    public function test_check_is_agotado_con_cliente_en_papelera_no_rompe()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $this->fijar_stock_de_origen($origen, 10);

        $cuenta_borrada = $this->crear_dueno();
        $cliente_borrado = Client::create([
            'user_id'               => $this->fenix->id,
            'name'                  => 'zz Cliente en papelera check',
            'comercio_city_user_id' => $cuenta_borrada->id,
        ]);
        $this->crear_vinculacion($cliente_borrado, true);
        $cliente_borrado->delete();

        $this->helper()->check_is_agotado(Article::find($origen->id));

        $this->assertNull($this->stock_de($copia->id), 'La copia del cliente vivo igual pasa a disponible (misma regla única).');
    }
}
