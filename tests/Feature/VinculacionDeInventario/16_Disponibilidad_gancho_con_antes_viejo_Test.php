<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Http\Controllers\Stock\SetArticleStock\SetArticleStock;
use App\Models\Article;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61), hallazgo de la revisión de merge: el gancho de disponibilidad de
 * `SetArticleStock` decidía propagar comparando el stock "anterior" del modelo cargado SIN candado con el
 * stock posterior leído de la base. Con dos movimientos simultáneos el segundo comparaba contra un "antes"
 * viejo y no propagaba (caso O=5, C=NULL: A vende 5 y propaga; B ingresa 3 con el modelo viejo O=5, ve
 * 5 -> 3 sin cruce y deja O=3 con la copia en 0 hasta el reconciliador). La decisión tiene que tomarse sólo
 * con valores de la base: el movimiento "pudo cruzar" el cero si el intervalo [P - A, P + A] (P = stock
 * posterior leído de la base, A = |amount|) tiene valores de los dos lados de "disponible" (> 0 vs <= 0).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_gancho_con_antes_viejo_Test extends DisponibilidadDeCopiasTestCase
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
     * Corre el gancho real (`SetArticleStock::set_article_stock`) con un movimiento de ingreso o egreso
     * sobre el depósito principal de Fénix y un modelo en memoria que el llamador deja con el "antes" viejo.
     *
     * @param  \App\Models\Article $modelo_en_memoria Modelo cargado antes de que otro movimiento corriera.
     * @param  float               $monto             Con signo: positivo ingresa, negativo egresa.
     * @return void
     */
    protected function correr_gancho($modelo_en_memoria, $monto)
    {
        // Movimiento tal como lo arma el endpoint: egreso desde el depósito o ingreso hacia él.
        $movimiento = StockMovement::create([
            'article_id'     => $modelo_en_memoria->id,
            'amount'         => $monto,
            'from_address_id' => $monto < 0 ? $this->sucursal_fenix->id : null,
            'to_address_id'  => $monto > 0 ? $this->sucursal_fenix->id : null,
            'user_id'        => $this->fenix->id,
            'concepto'       => $monto > 0 ? 'Ingreso manual' : 'Venta',
        ]);

        SetArticleStock::set_article_stock($movimiento, $modelo_en_memoria, false, $this->fenix->id);
    }

    /**
     * Deja el origen y su depósito en una cantidad, directo en la base (sin pasar por el motor).
     *
     * @param  \App\Models\Article $origen
     * @param  float               $cantidad
     * @return void
     */
    protected function fijar_origen_y_deposito($origen, $cantidad)
    {
        DB::table('articles')->where('id', $origen->id)->update(['stock' => $cantidad]);
        DB::table('address_article')
            ->where('article_id', $origen->id)
            ->where('address_id', $this->sucursal_fenix->id)
            ->update(['amount' => $cantidad]);
    }

    /**
     * El caso del revisor: el modelo en memoria dice O=5, pero la base ya está en 0 con la copia en 0
     * (como si el movimiento A ya hubiera corrido). Entra el ingreso de 3: el origen pasa de 0 a 3 y la
     * copia tiene que volver a "disponible" (NULL) aunque el "antes" del modelo (5) no cruce.
     *
     * @test
     */
    public function test_ingreso_con_antes_viejo_propaga_la_disponibilidad()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        // Estado del modelo cargado sin candado: O=5.
        $this->fijar_origen_y_deposito($origen, 5);
        $modelo_viejo = Article::find($origen->id);

        // Estado real de la base cuando B llega: A ya vendió 5 y propagó (O=0, C=0).
        $this->fijar_origen_y_deposito($origen, 0);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => 0]);

        $this->correr_gancho($modelo_viejo, 3);

        $this->assertEquals(3.0, $this->stock_de($origen->id));
        $this->assertNull($this->stock_de($copia->id), 'La copia vuelve a disponible aunque el modelo en memoria tenga un antes viejo.');
    }

    /**
     * Simétrico hacia agotado: el modelo en memoria dice O=0 (agotado) pero la base ya está en 3 con la
     * copia disponible (otro ingreso ya corrió). Sale una venta de 3: el origen pasa a 0 y la copia tiene
     * que quedar agotada aunque el "antes" del modelo (0) no cruce.
     *
     * @test
     */
    public function test_egreso_con_antes_viejo_propaga_el_agotado()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        // Modelo cargado con el origen agotado.
        $modelo_viejo = Article::find($origen->id);

        // Base real: otro movimiento ya repuso 3 y propagó (copia disponible).
        $this->fijar_origen_y_deposito($origen, 3);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => null]);

        $this->correr_gancho($modelo_viejo, -3);

        $this->assertEquals(0.0, $this->stock_de($origen->id));
        // assertSame: assertEquals(0.0, null) pasaría y no distingue "agotada" de "disponible".
        $this->assertSame(0.0, $this->stock_de($copia->id), 'La copia queda agotada aunque el modelo en memoria tenga un antes viejo.');
    }

    /**
     * Un origen hondo en negativo (-20) que vende 1 no puede cambiar la disponibilidad: cero consultas
     * sobre la vinculación ni las copias.
     *
     * @test
     */
    public function test_negativo_hondo_no_consulta_vinculaciones()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $this->copia_afectada($origen);
        $this->fijar_origen_y_deposito($origen, -20);
        $modelo = Article::find($origen->id);

        $consultas = $this->consultas_de_vinculacion(function () use ($modelo) {
            $this->correr_gancho($modelo, -1);
        });

        $this->assertEquals(-21.0, $this->stock_de($origen->id));
        $this->assertSame([], $consultas, 'De -20 a -21 no cruza el cero: cero consultas de vinculación.');
    }

    /**
     * Un origen lejos del cero (50) que compra 1 tampoco consulta nada.
     *
     * @test
     */
    public function test_positivo_lejos_no_consulta_vinculaciones()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $this->copia_afectada($origen);
        $this->fijar_origen_y_deposito($origen, 50);
        $modelo = Article::find($origen->id);

        $consultas = $this->consultas_de_vinculacion(function () use ($modelo) {
            $this->correr_gancho($modelo, 1);
        });

        $this->assertEquals(51.0, $this->stock_de($origen->id));
        $this->assertSame([], $consultas, 'De 50 a 51 no cruza el cero: cero consultas de vinculación.');
    }

    /**
     * Captura las consultas que tocan `inventory_linkages` o `provider_article_id`.
     *
     * @param  callable $movimiento
     * @return array
     */
    protected function consultas_de_vinculacion(callable $movimiento)
    {
        $capturadas = [];

        DB::listen(function ($consulta) use (&$capturadas) {
            if (stripos($consulta->sql, 'inventory_linkages') !== false || stripos($consulta->sql, 'provider_article_id') !== false) {
                $capturadas[] = $consulta->sql;
            }
        });

        $movimiento();

        return $capturadas;
    }
}
