<?php

namespace Tests\Feature\Proveedores;

use App\Models\ProviderPriceList;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión `soporte-t243-m79` (ticket de soporte #243) — la lista de precios de un proveedor tiene el
 * mismo defecto que la factura de compra: `ProviderPriceListController::update` asignaba
 * `provider_id` desde `get_model_id()`, que prioriza el `model_id` del formulario (el contexto de
 * otro proveedor abierto antes), y sin ningún dato la dejaba sin proveedor. Además, un id que no
 * existe daba un 500 «Server Error» en vez de un mensaje que diga qué pasó.
 *
 * Todas las listas se crean con el mismo porcentaje que se guarda: así no se dispara el recálculo
 * de precios y el test mira solo a qué proveedor pertenece la lista.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promoción de constructor, readonly, enum ni #[...].
 *
 * @group proveedores
 */
class Lista_De_Precios_Conserva_Su_Proveedor_Test extends EmpresaTestCase
{
    /** Mensaje exacto del 404 de una lista que no existe (criterio de aceptación CA10). */
    const MENSAJE_LISTA_INEXISTENTE = 'La lista de precios no existe o fue borrada. Recargá la pantalla del proveedor.';

    /**
     * Ids de las listas creadas por el test en curso.
     *
     * @var array<int,int>
     */
    protected $listas_creadas = [];

    /**
     * Crea una lista de precios del proveedor dado.
     *
     * @param  int  $provider_id
     * @return \App\Models\ProviderPriceList
     */
    protected function crear_lista($provider_id)
    {
        $lista = ProviderPriceList::create([
            'name'        => 'zz Lista conserva su proveedor',
            'percentage'  => 10,
            'provider_id' => $provider_id,
        ]);

        $this->listas_creadas[] = $lista->id;

        return $lista;
    }

    /**
     * Borra las listas creadas por el test.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (count($this->listas_creadas) > 0) {
            ProviderPriceList::whereIn('id', $this->listas_creadas)->delete();
        }

        $this->listas_creadas = [];

        parent::tearDown();
    }

    /**
     * CA10 (a) — Guardar la lista de P1 con el `model_id` de P2 (contexto obsoleto) no se la pasa a P2.
     *
     * @group proveedores
     * @test
     */
    public function model_id_de_otro_proveedor_no_cambia_el_proveedor_de_la_lista()
    {
        $proveedor_1 = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);
        $proveedor_2 = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS);

        $lista = $this->crear_lista($proveedor_1->id);

        $this->putJson('api/provider-price-list/' . $lista->id, [
            'name'        => 'zz Lista conserva su proveedor',
            'percentage'  => 10,
            'provider_id' => $proveedor_1->id,
            'model_id'    => $proveedor_2->id,
        ])->assertStatus(200);

        $this->assertSame(
            $proveedor_1->id,
            (int) ProviderPriceList::find($lista->id)->provider_id,
            'La lista sigue siendo del proveedor P1: el model_id del formulario es contexto, no una orden de mudarla.'
        );
    }

    /**
     * CA10 (b) — Guardar la lista sin `provider_id` ni `model_id` no la deja sin proveedor.
     *
     * @group proveedores
     * @test
     */
    public function cuerpo_sin_proveedor_no_deja_la_lista_huerfana()
    {
        $proveedor_1 = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);

        $lista = $this->crear_lista($proveedor_1->id);

        $this->putJson('api/provider-price-list/' . $lista->id, [
            'name'       => 'zz Lista conserva su proveedor',
            'percentage' => 10,
        ])->assertStatus(200);

        $this->assertSame(
            $proveedor_1->id,
            (int) ProviderPriceList::find($lista->id)->provider_id,
            'La lista sigue en P1 aunque el cuerpo no diga de qué proveedor es.'
        );
    }

    /**
     * CA10 (c) — Una lista que no existe (borrada desde otra pestaña) da un 404 con un mensaje que
     * dice qué hacer, no el 500 «Server Error» de hoy.
     *
     * @group proveedores
     * @test
     */
    public function id_inexistente_404()
    {
        $respuesta = $this->putJson('api/provider-price-list/999999999', [
            'name'        => 'zz Lista que no existe',
            'percentage'  => 10,
            'provider_id' => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id,
        ]);

        $respuesta->assertStatus(404);

        $this->assertSame(self::MENSAJE_LISTA_INEXISTENTE, $respuesta->json('message'));
    }
}
