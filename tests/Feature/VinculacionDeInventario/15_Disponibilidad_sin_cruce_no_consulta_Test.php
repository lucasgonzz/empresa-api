<?php

namespace Tests\Feature\VinculacionDeInventario;

use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61), corrección post suite final: el gancho de disponibilidad de
 * `SetArticleStock` sólo debe propagar cuando el movimiento CAMBIA la disponibilidad del origen (cruza el
 * cero: de "con stock" a "sin stock" o al revés). Un movimiento que no cruza no puede ejecutar ninguna
 * consulta sobre `inventory_linkages` ni sobre las copias (provider_article_id), para que un negocio sin
 * extensiones conserve la cantidad exacta de consultas por compra o venta. Las desincronizaciones previas
 * o las carreras sin cruce las corrigen el reconciliador horario y el comando de reparación.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_sin_cruce_no_consulta_Test extends DisponibilidadDeCopiasTestCase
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
     * Ejecuta un movimiento y devuelve las consultas que tocaron la vinculación o las copias.
     *
     * @param  callable $movimiento Acción que dispara el movimiento de stock.
     * @return array Sentencias SQL que mencionan `inventory_linkages` o `provider_article_id`.
     */
    protected function consultas_de_vinculacion(callable $movimiento)
    {
        // Sentencias capturadas durante el movimiento.
        $capturadas = [];

        DB::listen(function ($consulta) use (&$capturadas) {
            if (stripos($consulta->sql, 'inventory_linkages') !== false || stripos($consulta->sql, 'provider_article_id') !== false) {
                $capturadas[] = $consulta->sql;
            }
        });

        $movimiento();

        return $capturadas;
    }

    /**
     * Un movimiento que deja al origen del mismo lado de "disponible" (con stock y sigue con stock) no
     * consulta nada de la vinculación ni de las copias.
     *
     * @test
     */
    public function test_reponer_sin_cruzar_el_cero_no_consulta_vinculaciones()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        // Primero cruza (0 -> 10) y la copia queda disponible.
        $this->reponer($origen, 10)->assertStatus(201);
        $this->assertNull($this->stock_de($copia->id));

        $consultas = $this->consultas_de_vinculacion(function () use ($origen) {
            $this->reponer($origen, 5)->assertStatus(201);
        });

        $this->assertEquals(15.0, $this->stock_de($origen->id));
        $this->assertSame([], $consultas, 'Reponer 10 -> 15 no cambia la disponibilidad: cero consultas de vinculación.');
        $this->assertNull($this->stock_de($copia->id), 'La copia sigue disponible.');
    }

    /**
     * Sacar stock sin llegar a cero tampoco consulta; y un origen agotado que sigue agotado, tampoco.
     *
     * @test
     */
    public function test_sacar_sin_cruzar_el_cero_no_consulta_vinculaciones()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $this->copia_afectada($origen);

        $this->reponer($origen, 10)->assertStatus(201);

        $consultas = $this->consultas_de_vinculacion(function () use ($origen) {
            $this->sacar($origen, 4)->assertStatus(201);
        });

        $this->assertEquals(6.0, $this->stock_de($origen->id));
        $this->assertSame([], $consultas, 'Sacar 10 -> 6 no cambia la disponibilidad: cero consultas de vinculación.');
    }

    /**
     * Un movimiento que cruza el cero (en ambos sentidos) sí propaga a la copia.
     *
     * @test
     */
    public function test_cruzar_el_cero_si_propaga_a_la_copia()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        $consultas = $this->consultas_de_vinculacion(function () use ($origen) {
            $this->reponer($origen, 10)->assertStatus(201);
        });

        $this->assertNotEmpty($consultas, 'Cruzar de 0 a 10 consulta la vinculación.');
        $this->assertNull($this->stock_de($copia->id), 'La copia pasa a disponible.');

        $consultas = $this->consultas_de_vinculacion(function () use ($origen) {
            $this->sacar($origen, 10)->assertStatus(201);
        });

        $this->assertNotEmpty($consultas, 'Cruzar de 10 a 0 consulta la vinculación.');
        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia vuelve a agotada.');
    }
}
