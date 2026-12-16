<?php

namespace Tests\Feature\MercadoLibre;

use App\Models\PriceType;
use App\Models\SyncFromMeliArticle;
use App\Services\MercadoLibre\MercadoLibreOperacionException;
use App\Services\MercadoLibre\OrderDownloaderService;
use App\Services\MercadoLibre\ProductoDownloaderService;
use Illuminate\Support\Facades\Notification;

class ResultadosDeBusquedaTest extends MercadoLibreTestCase
{
    /**
     * HTTP 200 con cuerpo inválido no confirma la importación. Una página vacía sí.
     *
     * @dataProvider respuestas_de_busqueda
     */
    public function test_importacion_distingue_una_pagina_vacia_de_un_cuerpo_invalido($cuerpo, bool $valido)
    {
        Notification::fake();
        $this->conector_ml();
        $this->fake_ml(['GET users/'.self::SELLER_ID.'/items/search' => [200, $cuerpo]]);
        PriceType::create(['name' => 'Lista para Mercado Libre', 'user_id' => $this->owner->id, 'se_usa_en_ml' => true]);
        $sync = SyncFromMeliArticle::create(['user_id' => $this->owner->id, 'status' => SyncFromMeliArticle::STATUS_PENDIENTE]);

        try {
            (new ProductoDownloaderService($this->owner->id))->importar_productos('create_only', $sync->id);
            $this->assertTrue($valido, 'Un cuerpo inválido no debe considerarse una importación exitosa.');
        } catch (MercadoLibreOperacionException $error) {
            $this->assertFalse($valido);
            $this->assertStringContainsString('Volvé a intentar', $error->mensaje_visible());
            $this->assertStringNotContainsString('detalle privado del proveedor', $error->mensaje_visible());
        }

        $this->assertSame($valido ? SyncFromMeliArticle::STATUS_EXITOSA : SyncFromMeliArticle::STATUS_ERROR, $sync->fresh()->status);
    }

    /**
     * Una respuesta inválida de la consulta periódica debe dejar intacto el punto de reintento.
     *
     * @dataProvider respuestas_de_busqueda
     */
    public function test_poll_solo_avanza_si_mercado_libre_confirmo_los_resultados($cuerpo, bool $valido)
    {
        $ultimo = now()->subHour()->toIso8601String();
        $conector = $this->conector_ml([], ['ultimo_poll_pedidos' => $ultimo]);
        $this->fake_ml(['GET orders/search' => [200, $cuerpo]]);

        try {
            (new OrderDownloaderService($this->owner->id))->sincronizar_pedidos_recientes();
            $this->assertTrue($valido, 'El poll no puede confiar en un cuerpo de respuesta inválido.');
        } catch (MercadoLibreOperacionException $error) {
            $this->assertFalse($valido);
            $this->assertStringNotContainsString('detalle privado del proveedor', $error->mensaje_visible());
        }

        $guardado = $conector->fresh()->extra_config['meli']['ultimo_poll_pedidos'];
        if ($valido) {
            $this->assertNotSame($ultimo, $guardado);
        } else {
            $this->assertSame($ultimo, $guardado);
        }
    }

    /** Distingue resultados vacíos, campo ausente y valores rechazados por el contrato. */
    public static function respuestas_de_busqueda(): array
    {
        return [
            'lista vacía válida' => [['results' => [], 'paging' => ['total' => 0]], true],
            'atributo ausente' => [['message' => 'detalle privado del proveedor'], false],
            'atributo de tipo incorrecto' => [['results' => 'detalle privado del proveedor'], false],
        ];
    }
}
