<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\PriceType;
use App\Models\SyncFromMeliArticle;
use App\Notifications\GlobalNotification;
use App\Services\MercadoLibre\ProductoDownloaderService;
use Illuminate\Support\Facades\Notification;

class ImportacionParcialTest extends MercadoLibreTestCase
{
    /** Indica una acción al comercio cuando una publicación de la lista ya no puede consultarse. */
    public function test_el_resumen_y_el_aviso_de_importacion_parcial_explican_como_seguir(): void
    {
        Notification::fake();
        $this->conector_ml();
        $this->fake_ml([
            'GET users/'.self::SELLER_ID.'/items/search' => [200, ['results' => ['MLA404'], 'paging' => ['total' => 1]]],
            'GET items/MLA404' => [404, ['message' => 'Technical provider detail']],
        ]);
        PriceType::create(['name' => 'Mercado Libre', 'user_id' => $this->owner->id, 'se_usa_en_ml' => true]);
        $sync = SyncFromMeliArticle::create(['user_id' => $this->owner->id, 'status' => SyncFromMeliArticle::STATUS_PENDIENTE]);

        (new ProductoDownloaderService($this->owner->id))->importar_productos('create_only', $sync->id);

        $resultado = $sync->fresh();
        $this->assertSame(SyncFromMeliArticle::STATUS_EXITOSA, $resultado->status);
        $this->assertSame(1, $resultado->articles_error_count);
        $this->assertStringContainsString('Volvé a importar', $resultado->summary_message);
        $this->assertStringNotContainsString('Technical provider detail', $resultado->summary_message);
        Notification::assertSentTo($this->owner, GlobalNotification::class, function ($aviso) {
            $detalle = $aviso->info_to_show[0]['parrafos'][0];

            return strpos($detalle, 'Volvé a importar') !== false && strpos($detalle, 'Technical provider detail') === false;
        });
    }
}
