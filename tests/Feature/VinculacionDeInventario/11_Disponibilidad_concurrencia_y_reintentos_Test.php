<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61): CA6 (reintentos e idempotencia) y CA7 (transiciones
 * concurrentes).
 *
 * La propagación decide con el estado del origen que hay en la BASE en el momento de escribir (no con el
 * modelo en memoria), y escribe con sentencias condicionales: un reintento no cambia nada, dos
 * transiciones intercaladas convergen al último valor confirmado y una copia que recibe un movimiento
 * propio entre la selección y la escritura no se pisa.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_concurrencia_y_reintentos_Test extends DisponibilidadDeCopiasTestCase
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
     * CA6a — repetir la propagación tras la reposición no cambia nada: la segunda vez afecta 0 filas y la
     * copia sigue disponible.
     *
     * @test
     */
    public function test_reintento_no_cambia_nada()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        $this->reponer($origen, 10)->assertStatus(201);
        $this->assertNull($this->stock_de($copia->id), 'Con la reposición la copia queda disponible.');
        $foto = $this->foto_de_copia($copia->id);

        $helper = $this->helper_disponibilidad();
        $primera = $helper->propagate_from_origin(Article::find($origen->id));
        $segunda = $helper->propagate_from_origin(Article::find($origen->id));

        $this->assertEquals(0, $primera, 'El reintento ya no tiene nada que cambiar.');
        $this->assertEquals(0, $segunda, 'El segundo reintento tampoco.');
        $this->assertNull($this->stock_de($copia->id), 'La copia sigue disponible.');
        $this->assertEquals($foto, $this->foto_de_copia($copia->id), 'El resto de la copia no cambia.');
    }

    /**
     * CA6b — dos reposiciones seguidas: las dos 201, el origen en 20, la copia disponible y sin
     * movimientos propios.
     *
     * @test
     */
    public function test_dos_reposiciones_seguidas()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        $this->reponer($origen, 10)->assertStatus(201);
        $this->reponer($origen, 10)->assertStatus(201);

        $this->assertEquals(20.0, $this->stock_de($origen->id), 'El origen suma las dos reposiciones.');
        $this->assertNull($this->stock_de($copia->id), 'La copia queda disponible (NULL), no con cantidad.');
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'La copia no recibe movimientos.');
    }

    /**
     * CA7a — la propagación decide con la base y no con la memoria: el modelo en memoria del origen dice
     * 5 (viejo) pero en la base el origen está en 0; una copia disponible tiene que pasar a 0.
     *
     * @test
     */
    public function test_decide_con_el_origen_de_la_base()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => null]);

        $modelo_viejo = Article::find($origen->id);
        $modelo_viejo->stock = 5;

        $this->assertEquals(0.0, $this->stock_de($origen->id), 'Precondición: en la base el origen está en 0.');

        $this->helper_disponibilidad()->propagate_from_origin($modelo_viejo);

        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia se agota según la base, no según el modelo en memoria.');
    }

    /**
     * CA7b — transiciones intercaladas: el primer movimiento deja la copia disponible, el origen pasa a 0
     * por otro escritor que no propaga y se vuelve a ejecutar la propagación del primer movimiento (con su
     * modelo viejo en 10): la copia converge al último valor confirmado (0).
     *
     * @test
     */
    public function test_transiciones_intercaladas_convergen()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        $this->reponer($origen, 10)->assertStatus(201);
        $this->assertNull($this->stock_de($copia->id), 'Con la reposición la copia queda disponible.');

        // El modelo que vio el primer movimiento (stock 10).
        $modelo_del_primer_movimiento = Article::find($origen->id);

        // Un escritor concurrente agota el origen sin pasar por el motor (no propaga).
        $this->fijar_stock_de_origen($origen, 0);

        $this->helper_disponibilidad()->propagate_from_origin($modelo_del_primer_movimiento);

        $this->assertEquals(0.0, $this->stock_de($copia->id), 'Converge al último valor confirmado del origen: agotada.');
    }

    /**
     * CA7c — una copia candidata que recibe un movimiento propio entre la selección y la escritura no se
     * escribe: `apply` la informa como "cambió en el medio".
     *
     * @test
     */
    public function test_copia_que_cambia_en_el_medio_no_se_escribe()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $this->fijar_stock_de_origen($origen, 10);

        $helper = $this->helper_disponibilidad();
        $candidatas = $helper->find_candidates($this->fenix->id, [$this->galvan->id], [$origen->id]);

        $this->assertCount(1, $candidatas, 'Precondición: la copia es candidata a pasar a disponible.');
        $this->assertEquals($copia->id, ((array) $candidatas[0])['copy_id']);

        // Entre la selección y la escritura la copia recibe un movimiento propio.
        $this->movimiento_propio($copia->id, 1);

        $resultado = $helper->apply($candidatas);

        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia con movimiento propio no se escribe.');
        $this->assertEquals(1, $resultado['en_el_medio'], 'Se informa 1 copia que cambió en el medio.');
        $this->assertEquals(0, $resultado['disponible'], 'Ninguna copia pasó a disponible.');
    }
}
