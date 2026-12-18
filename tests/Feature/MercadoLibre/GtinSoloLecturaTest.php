<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\ArticleMeliAttribute;
use App\Models\MeliAttribute;
use App\Services\MercadoLibre\MercadoLibreArticuloService;
use App\Services\MercadoLibre\ProductService;
use Illuminate\Support\Facades\Notification;

class GtinSoloLecturaTest extends MercadoLibreTestCase
{
    /**
     * Prueba que el alta respeta la metadata del GTIN y sigue enviando el paquete completo.
     *
     * @dataProvider configuraciones_de_gtin
     */
    public function test_el_alta_respeta_el_gtin_de_solo_lectura(bool $obligatorio, bool $manual, ?string $valor_esperado): void
    {
        Notification::fake();
        $this->conector_ml();
        $this->fake_ml([
            'GET categories/MLA5232' => [200, $this->categoria_ml_hoja('MLA5232', 60)],
            'GET users/'.self::SELLER_ID.'/available_listing_types' => [200, ['available' => [['id' => 'gold_special']]]],
            'POST items/validate' => [204, null],
            'POST items' => [201, ['id' => 'MLA111', 'status' => 'active']],
        ]);

        $categoria = $this->categoria_local();
        $gtin = $this->atributo($categoria, 'GTIN');
        $gtin->meli_attributes_tags()->update(['value' => $obligatorio ? '1' : '0']);
        $gtin->meli_attributes_tags()->create(['key' => 'read_only', 'value' => '1']);
        foreach (MercadoLibreArticuloService::ATRIBUTOS_DE_PAQUETE as $id) {
            MeliAttribute::create(['meli_id' => $id, 'name' => $id, 'value_type' => 'number_unit', 'meli_category_id' => $categoria->id]);
        }

        $articulo = $this->articulo_ml($categoria, ['peso' => 0.5, 'alto' => 5, 'ancho' => 5, 'profundidad' => 15]);
        if ($manual) {
            ArticleMeliAttribute::create(['article_id' => $articulo->id, 'meli_attribute_id' => $gtin->id, 'value_name' => '7793960031445']);
        }
        $intento = $this->sync_pendiente($articulo);
        (new ProductService($this->owner->id))->sync_article($intento);

        $this->assertSame('exitosa', $intento->fresh()->status, (string) $intento->fresh()->error_message);
        $this->assertSame('7790001234567', $articulo->fresh()->bar_code);
        $validacion = $this->pedidos_ml('POST', 'items/validate')[0]->data();
        $alta = $this->pedidos_ml('POST', 'items')[0]->data();
        $this->assertSame($validacion, $alta);
        $atributos = array_column($alta['attributes'], 'value_name', 'id');
        $this->assertSame($valor_esperado, $atributos['GTIN'] ?? null);
        $this->assertSame('500 g', $atributos['SELLER_PACKAGE_WEIGHT']);
        $this->assertSame('5 cm', $atributos['SELLER_PACKAGE_HEIGHT']);
        $this->assertSame('5 cm', $atributos['SELLER_PACKAGE_WIDTH']);
        $this->assertSame('15 cm', $atributos['SELLER_PACKAGE_LENGTH']);
    }

    /** Casos opcionales y una categoría que sí exige el identificador. */
    public static function configuraciones_de_gtin(): array
    {
        return [
            'opcional automático' => [false, false, null],
            'opcional cargado en la ficha' => [false, true, null],
            'requerido de forma condicional' => [true, true, '7793960031445'],
        ];
    }
}
