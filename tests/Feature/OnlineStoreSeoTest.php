<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\OnlineConfiguration;
use App\Models\User;
use Tests\EmpresaTestCase;

/** Verifica el guardado de SEO en los formularios reales, con datos de prueba. */
class OnlineStoreSeoTest extends EmpresaTestCase
{
    /** La portada guarda un título propio, incluso con caracteres multibyte. */
    public function test_guarda_y_limpia_el_titulo_de_la_portada()
    {
        $config = OnlineConfiguration::create(['user_id' => 500])->fresh();
        $titulo = str_repeat('ó', 70);

        $this->putJson('/api/online-configuration/'.$config->id, array_merge($config->toArray(), [
            'online_store_seo_changes' => ['home_seo_title' => ' <b>'.$titulo.'</b>  '],
            'meta_description' => 'Vinos en Córdoba y Villa Allende.',
        ]))->assertOk()->assertJsonPath('model.home_seo_title', $titulo);
        $this->assertSame('Vinos en Córdoba y Villa Allende.', $config->fresh()->meta_description);

        $payload = $config->fresh()->toArray();
        unset($payload['home_seo_title'], $payload['meta_description']);
        $this->putJson('/api/online-configuration/'.$config->id, $payload)
            ->assertOk()->assertJsonPath('model.home_seo_title', $titulo)
            ->assertJsonPath('model.meta_description', 'Vinos en Córdoba y Villa Allende.');

        $payload['online_store_seo_changes'] = ['home_seo_title' => '  '];
        $this->putJson('/api/online-configuration/'.$config->id, $payload)
            ->assertOk()->assertJsonPath('model.home_seo_title', null);
        $this->assertNull($config->fresh()->home_seo_title);
    }

    /** Alta y edición de SEO para la tienda propia conviven con el SEO de Tienda Nube. */
    public function test_guarda_los_metadatos_de_la_tienda_por_separado()
    {
        $nombre = 'Padrillos Malbec de prueba';
        $titulo = 'Vino Padrillos Malbec 750 ml - Caja x 6';
        $descripcion = str_repeat('ñ', 160);
        $payload = $this->article_payload([
            'name' => $nombre,
            'seo_title' => 'Título Tienda Nube',
            'seo_description' => 'Descripción Tienda Nube',
        ]);
        $respuesta = $this->postJson('/api/article', array_merge($payload, [
            'online_store_seo_changes' => [
                'online_store_seo_title' => ' '.$titulo.' ',
                'online_store_seo_description' => $descripcion.'extra',
            ],
        ]))->assertCreated()
            ->assertJsonPath('model.online_store_seo_title', $titulo)
            ->assertJsonPath('model.online_store_seo_description', $descripcion);

        $id = $respuesta->json('model.id');
        $payload['id'] = $id;
        $this->putJson('/api/article/'.$id, $payload)->assertOk()
            ->assertJsonPath('model.online_store_seo_title', $titulo)
            ->assertJsonPath('model.online_store_seo_description', $descripcion);

        $payload['online_store_seo_changes'] = [
            'online_store_seo_title' => null,
            'online_store_seo_description' => '  ',
        ];
        $this->putJson('/api/article/'.$id, $payload)->assertOk()
            ->assertJsonPath('model.online_store_seo_title', null)
            ->assertJsonPath('model.online_store_seo_description', null);
        $article = Article::findOrFail($id);
        $this->assertSame($nombre, $article->name);
        $this->assertSame('Título Tienda Nube', $article->seo_title);
        $this->assertSame('Descripción Tienda Nube', $article->seo_description);
        $this->assertNull($article->online_store_seo_title);
        $this->assertNull($article->online_store_seo_description);
    }

    /** Una actualización SEO desconoce artículos ajenos y exige el ID coherente con la ruta. */
    public function test_los_campos_seo_solo_se_guardan_en_la_ficha_del_comercio()
    {
        $otro_comercio = User::create([
            'name' => 'Otro comercio SEO',
            'email' => 'otro-comercio-seo@example.test',
            'password' => 'sintetica',
        ]);
        $ajeno = Article::create(['name' => 'Ajeno', 'user_id' => $otro_comercio->id, 'status' => 'active']);
        $propio = Article::create(['name' => 'Propio', 'user_id' => 500, 'status' => 'active']);
        $payload = $this->article_payload([
            'id' => $ajeno->id,
            'online_store_seo_changes' => ['online_store_seo_title' => 'Intruso'],
        ]);

        $this->putJson('/api/article/'.$ajeno->id, $payload)->assertNotFound();
        $this->putJson('/api/article/'.$propio->id, $payload)->assertNotFound();
        $this->assertSame('Ajeno', $ajeno->fresh()->name);
        $this->assertNull($ajeno->fresh()->online_store_seo_title);
    }

    /** La aplicación distingue una API que puede escribir SEO de una que sólo leyó columnas ya migradas. */
    public function test_la_api_declara_soporte_solo_cuando_conoce_las_columnas()
    {
        $config = OnlineConfiguration::create(['user_id' => 500])->fresh();
        $articulo = Article::create(['name' => 'Artículo SEO', 'user_id' => 500, 'status' => 'active'])->fresh();

        $this->assertTrue($config->toArray()['online_store_seo_editable'] ?? false);
        $this->assertTrue($articulo->toArray()['online_store_seo_editable'] ?? false);

        $config_sin_columna = OnlineConfiguration::find($config->id, ['id']);
        $articulo_sin_columnas = Article::find($articulo->id, ['id']);
        $this->assertFalse($config_sin_columna->toArray()['online_store_seo_editable'] ?? true);
        $this->assertFalse($articulo_sin_columnas->toArray()['online_store_seo_editable'] ?? true);
    }

    /** Reenviar una ficha obsoleta nunca equivale a editar los campos SEO. */
    public function test_datos_seo_reenviados_por_un_formulario_anterior_no_pisan_los_guardados()
    {
        $config = OnlineConfiguration::create(['user_id' => 500, 'home_seo_title' => 'Título vigente'])->fresh();
        $payload_config = $config->toArray();
        $payload_config['home_seo_title'] = null;
        $this->putJson('/api/online-configuration/'.$config->id, $payload_config)
            ->assertOk()->assertJsonPath('model.home_seo_title', 'Título vigente');

        $articulo = Article::create([
            'name' => 'Artículo SEO vigente',
            'user_id' => 500,
            'status' => 'active',
            'online_store_seo_description' => 'Descripción vigente',
        ]);
        $respuesta = $this->putJson('/api/article/'.$articulo->id, $this->article_payload([
            'id' => $articulo->id,
            'online_store_seo_title' => 'Título obsoleto',
            'online_store_seo_description' => null,
            'online_store_seo_changes' => ['online_store_seo_title' => 'Título vigente'],
        ]))->assertOk()
            ->assertJsonPath('model.online_store_seo_title', 'Título vigente')
            ->assertJsonPath('model.online_store_seo_description', 'Descripción vigente');
        $this->assertArrayNotHasKey('online_store_seo_changes', $respuesta->json('model'));
    }

    /**
     * Datos mínimos del formulario genérico de artículo.
     *
     * @param array $cambios Valores particulares de cada caso.
     * @return array
     */
    private function article_payload(array $cambios)
    {
        return array_merge([
            'name' => 'Artículo SEO',
            'cost' => 100,
            'iva_id' => 2,
            'aplicar_iva' => 1,
            'apply_provider_percentage_gain' => 0,
            'cost_in_dollars' => 0,
            'provider_cost_in_dollars' => 0,
            'online' => 0,
            'in_offer' => 0,
            'precio_pausado' => 0,
            'default_in_vender' => 0,
            'personalizar_price_en_vender' => 0,
            'omitir_en_lista_pdf' => 0,
            'mercado_libre' => 0,
            'disponible_tienda_nube' => 0,
            'requires_shipping' => 0,
            'free_shipping' => 0,
            'es_insumo' => 0,
            'featured' => 0,
            'price_types' => [],
            'price_type_monedas' => [],
            'tags' => [],
            'addresses' => [],
            'childrens' => [],
        ], $cambios);
    }
}
