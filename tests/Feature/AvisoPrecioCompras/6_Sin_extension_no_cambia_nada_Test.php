<?php

namespace Tests\Feature\AvisoPrecioCompras;

use Illuminate\Support\Facades\Schema;

/**
 * Aviso de precio en compras - un comercio SIN la extension no ve ni sufre cambios (CA13 y CA14).
 *
 * El endpoint nuevo contesta 403; y guardar una compra se comporta como siempre: un pivot con
 * `update_cost = 0` pero SIN `update_cost_explicit` actualiza el costo igual, la misma compra hace la
 * misma cantidad de consultas con y sin la extension asignada y ninguna SQL del guardado menciona la
 * columna del umbral.
 *
 * Las aserciones de comportamiento hoy ya dan verde (es "como hoy"); lo que las pone en rojo antes de
 * construir son las precondiciones de esquema: sin las columnas nuevas, probar que no se usan no mide nada.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Sin_extension_no_cambia_nada_Test extends AvisoPrecioComprasTestCase
{
    /** Este dueño NO tiene la extension. */
    protected $con_extension = false;

    /**
     * Las dos columnas nuevas tienen que existir, si no la ausencia de SQL nueva no prueba nada.
     *
     * @return void
     */
    protected function assert_esquema_nuevo()
    {
        $this->assertTrue(
            Schema::hasColumn('article_provider_order', 'update_cost_explicit'),
            'Falta la columna article_provider_order.update_cost_explicit (la migracion de la mision no existe todavia).'
        );

        $this->assertTrue(
            Schema::hasColumn('users', 'umbral_aviso_precio_porcentaje'),
            'Falta la columna users.umbral_aviso_precio_porcentaje (la migracion de la mision no existe todavia).'
        );
    }

    /**
     * CA13: sin la extension, el endpoint de la vista previa devuelve 403 (aunque la extension exista en
     * el catalogo).
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_403()
    {
        $this->asegurar_extension_en_catalogo();
        $this->quitar_extension();

        $azucar = $this->azucar();

        $this->pedir_avisos([$this->renglon($azucar, 1500)])->assertStatus(403);
    }

    /**
     * CA14: una compra con "actualizar precios" y un pivot con `update_cost = 0` sin la marca explicita
     * actualiza el costo como hoy; no queda decision grabada.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_guardado_igual_sin_marca_explicita()
    {
        $this->assert_esquema_nuevo();

        $this->asegurar_extension_en_catalogo();
        $this->quitar_extension();

        $azucar = $this->crear_articulo('Azucar sin extension aviso', 1350);

        $compra_id = $this->comprar([
            $this->item($azucar->name, 1500, 10, ['update_provider' => 0, 'update_cost' => 0]),
        ]);

        $this->assertEqualsWithDelta(1500, (float) $azucar->fresh()->cost, 0.01, 'Sin la marca explicita el costo se actualiza como hoy.');

        $pivot = $this->pivot($compra_id, $azucar->id);

        $this->assertSame(0, (int) $pivot->update_cost_explicit, 'No queda ninguna decision explicita.');
    }

    /**
     * CA14: la misma compra hace la MISMA cantidad de consultas con y sin la extension asignada, y
     * ninguna menciona la columna del umbral.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_misma_cantidad_de_consultas()
    {
        $this->assert_esquema_nuevo();

        $this->asegurar_extension_en_catalogo();
        $this->quitar_extension();

        /* Tres juegos de articulos gemelos: calentamiento, sin extension y con extension. */
        $juegos = [];

        foreach (['calentamiento', 'sin', 'con'] as $nombre) {

            $azucar = $this->crear_articulo('Azucar consultas ' . $nombre, 1350);
            $harina = $this->crear_articulo('Harina consultas ' . $nombre, 1000);

            $juegos[$nombre] = [
                $this->item($azucar->name, 1500, 10, ['update_provider' => 0]),
                $this->item($harina->name, 1100, 10, ['update_provider' => 0]),
            ];
        }

        $this->comprar($juegos['calentamiento']);

        $consultas_sin = $this->consultas_de(function () use ($juegos) {
            $this->comprar($juegos['sin']);
        });

        $this->dar_extension();

        $consultas_con = $this->consultas_de(function () use ($juegos) {
            $this->comprar($juegos['con']);
        });

        $this->assertCount(
            count($consultas_sin),
            $consultas_con,
            'Guardar la misma compra con la extension asignada no puede hacer consultas de mas. Sin: '
            . count($consultas_sin) . ', con: ' . count($consultas_con) . '.'
        );

        foreach (array_merge($consultas_sin, $consultas_con) as $sql) {
            $this->assertStringNotContainsString(
                'umbral_aviso_precio_porcentaje',
                $sql,
                'El guardado de una compra no toca la columna del umbral.'
            );
        }
    }
}
