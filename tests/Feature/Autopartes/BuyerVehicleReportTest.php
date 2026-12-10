<?php

namespace Tests\Feature\Autopartes;

use App\Models\BuyerVehicle;
use Illuminate\Support\Facades\DB;

/**
 * CA11 — vehículos de los compradores: el modelo BuyerVehicle y el reporte GET buyer-vehicles/report, que
 * agrupa por marca, modelo y año, cuenta compradores distintos, cruza con los repuestos cargados y vincula
 * solo los vehículos escritos a mano cuando el catálogo los incorpora.
 *
 * Antes de implementar fallan por clase y tabla inexistentes (BuyerVehicle, buyer_vehicles) y ruta inexistente.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class BuyerVehicleReportTest extends AutopartesTestCase
{
    /**
     * Habilita la extensión: el reporte vive en el grupo protegido por ella.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
    }

    /**
     * El modelo existe, castea enteros y booleanos y tiene scopeWithAll (checklist de modelo nuevo).
     *
     * @return void
     */
    public function test_el_modelo_buyer_vehicle_existe_con_sus_casts(): void
    {
        $this->assertTrue(class_exists(BuyerVehicle::class));
        $this->assertTrue(method_exists(BuyerVehicle::class, 'scopeWithAll'));

        $buyer_id = $this->make_buyer('Comprador de modelo');
        $vehicle = BuyerVehicle::create([
            'user_id' => $this->owner_id(), 'buyer_id' => $buyer_id,
            'brand_text' => 'Ford', 'model_text' => 'Ka', 'year' => 2015, 'plate' => 'AB123CD', 'alias' => 'El del trabajo',
        ])->fresh();

        $this->assertSame(2015, $vehicle->year);
        $this->assertSame($buyer_id, $vehicle->buyer_id);
        $this->assertNull($vehicle->vehicle_model_id);
        $this->assertNull($vehicle->vehicle_version_id);
        $this->assertFalse($vehicle->is_default);
        $this->assertSame('AB123CD', $vehicle->plate);
    }

    /**
     * CA11 — b1 y b2 con Volkswagen Gol 2010 (b1 lo tiene dos veces; el de b2 escrito a mano en minúsculas y sin
     * ids), b3 con «Toyota / Etios / 2018» sin ids, b4 de otro comercio; un artículo con Gol 2008–2012. El reporte
     * agrupa y vincula lo vinculable; después de cargar una compatibilidad Toyota Etios por la ficha, el
     * reporte vincula a b3.
     *
     * @return void
     */
    public function test_reporte_agrupa_compradores_y_vincula_pendientes(): void
    {
        $volkswagen = $this->make_brand('Volkswagen');
        $gol = $this->make_model($volkswagen, 'Gol');
        $article = $this->make_article('Amortiguador Gol');
        $this->add_fitment($article->id, $gol, 2008, 2012);

        $b1 = $this->make_buyer('Comprador uno');
        $b2 = $this->make_buyer('Comprador dos');
        $b3 = $this->make_buyer('Comprador tres');
        $other_owner = $this->make_other_owner();
        $b4 = $this->make_buyer('Comprador de otro comercio', $other_owner->id);

        $catalog_gol = ['vehicle_brand_id' => $volkswagen, 'vehicle_model_id' => $gol, 'brand_text' => 'Volkswagen', 'model_text' => 'Gol', 'year' => 2010];
        $this->add_buyer_vehicle($b1, $catalog_gol);
        $this->add_buyer_vehicle($b1, $catalog_gol);
        $b2_vehicle = $this->add_buyer_vehicle($b2, ['brand_text' => ' volkswagen ', 'model_text' => 'GOL', 'year' => 2010]);
        $b3_vehicle = $this->add_buyer_vehicle($b3, ['brand_text' => 'Toyota', 'model_text' => 'Etios', 'year' => 2018]);
        $this->add_buyer_vehicle($b4, ['brand_text' => 'Volkswagen', 'model_text' => 'Gol', 'year' => 2010], $other_owner->id);

        $first = $this->getJson('/api/buyer-vehicles/report')->assertOk();

        $this->assertSame(3, $first->json('total_buyers'));
        $this->assertSame([
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'year' => 2010, 'buyers_count' => 2, 'in_catalog' => true, 'articles_count' => 1],
            ['brand' => 'Toyota', 'model' => 'Etios', 'year' => 2018, 'buyers_count' => 1, 'in_catalog' => false, 'articles_count' => 0],
        ], $this->report_rows($first->json('rows')));

        // El reporte vincula lo que ya está en el catálogo (el vehículo de b2) y no toca lo que escribió la tienda.
        $linked = DB::table('buyer_vehicles')->where('id', $b2_vehicle)->first();
        $this->assertSame([$volkswagen, $gol], [(int) $linked->vehicle_brand_id, (int) $linked->vehicle_model_id]);
        $this->assertSame([' volkswagen ', 'GOL', 2010], [$linked->brand_text, $linked->model_text, (int) $linked->year]);
        $pending = DB::table('buyer_vehicles')->where('id', $b3_vehicle)->first();
        $this->assertNull($pending->vehicle_brand_id);
        $this->assertNull($pending->vehicle_model_id);

        // El negocio carga una compatibilidad Toyota Etios por la ficha: el catálogo la incorpora.
        $this->postJson('/api/article', $this->article_payload([
            'name' => 'Pastillas Etios',
            'vehicle_compatibilities' => [$this->compat_row('Toyota', 'Etios', null, 2015, 2020)],
        ]))->assertCreated();

        $second = $this->getJson('/api/buyer-vehicles/report')->assertOk();

        $this->assertSame(3, $second->json('total_buyers'));
        $this->assertSame([
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'year' => 2010, 'buyers_count' => 2, 'in_catalog' => true, 'articles_count' => 1],
            ['brand' => 'Toyota', 'model' => 'Etios', 'year' => 2018, 'buyers_count' => 1, 'in_catalog' => true, 'articles_count' => 1],
        ], $this->report_rows($second->json('rows')));

        $toyota_id = (int) DB::table('vehicle_brands')->where('user_id', $this->owner_id())->where('normalized_name', 'toyota')->value('id');
        $etios_id = (int) DB::table('vehicle_models')->where('user_id', $this->owner_id())->where('normalized_name', 'etios')->value('id');
        $this->assertGreaterThan(0, $toyota_id);
        $vinculado = DB::table('buyer_vehicles')->where('id', $b3_vehicle)->first();
        $this->assertSame([$toyota_id, $etios_id], [(int) $vinculado->vehicle_brand_id, (int) $vinculado->vehicle_model_id]);
        $this->assertNull($vinculado->vehicle_version_id);
        $this->assertSame(['Toyota', 'Etios'], [$vinculado->brand_text, $vinculado->model_text]);

        // El vehículo del otro comercio nunca se vincula con el catálogo de este.
        $foreign = DB::table('buyer_vehicles')->where('buyer_id', $b4)->first();
        $this->assertNull($foreign->vehicle_model_id);
    }

    /**
     * Un comercio sin vehículos de compradores recibe un reporte vacío.
     *
     * @return void
     */
    public function test_reporte_vacio(): void
    {
        $response = $this->getJson('/api/buyer-vehicles/report')->assertOk();

        $this->assertSame([], $response->json('rows'));
        $this->assertSame(0, $response->json('total_buyers'));
    }

    /**
     * Deja las filas del reporte con las claves del contrato en orden fijo (los tipos sí se comparan).
     *
     * @param array $rows
     * @return array
     */
    private function report_rows(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'brand' => $row['brand'], 'model' => $row['model'], 'year' => $row['year'],
                'buyers_count' => $row['buyers_count'], 'in_catalog' => $row['in_catalog'], 'articles_count' => $row['articles_count'],
            ];
        }

        return $result;
    }
}
