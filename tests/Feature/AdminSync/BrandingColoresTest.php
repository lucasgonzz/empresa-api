<?php

namespace Tests\Feature\AdminSync;

use App\Models\OnlineConfiguration;
use App\Models\OnlineTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * GET api/admin-sync/branding — misión pwa-colores-tienda (CA10).
 *
 * admin-api necesita el color de fondo y el slug de la plantilla de la tienda para fijar el
 * `background_color` del manifest de la PWA. Este archivo protege que el endpoint los devuelva
 * dentro de `branding` (string con valor real o null, nunca '') sin alterar las 5 claves de siempre.
 *
 * @group admin-sync
 */
class BrandingColoresTest extends EmpresaTestCase
{
    /** Ruta del contrato con admin-api. */
    const RUTA = 'api/admin-sync/branding';

    /** Clave de admin de la instancia de prueba. */
    const CLAVE_DE_ADMIN = 'clave-de-admin-del-test-de-branding-colores';

    /** @var User Dueño del comercio de la instancia. */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::create([
            'name'         => 'Dueño Colores',
            'company_name' => 'Comercio Colores',
            'email'        => 'dueno-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        config(['app.USER_ID' => $this->dueno->id]);
        config(['services.admin_api.api_key' => self::CLAVE_DE_ADMIN]);
        $this->withHeader('X-Admin-Api-Key', self::CLAVE_DE_ADMIN);
    }

    /**
     * Crea una plantilla online con el slug indicado.
     *
     * @param  string $slug
     * @return OnlineTemplate
     */
    protected function crear_plantilla($slug)
    {
        return OnlineTemplate::create(['name' => ucfirst($slug), 'slug' => $slug]);
    }

    public function test_devuelve_el_fondo_y_el_slug_de_la_plantilla()
    {
        $plantilla = $this->crear_plantilla('comerciocity');
        OnlineConfiguration::create([
            'user_id'            => $this->dueno->id,
            'primary_color'      => '#112233',
            'background_color'   => '#EDEDED',
            'online_template_id' => $plantilla->id,
        ]);

        $branding = $this->getJson(self::RUTA)->assertStatus(200)->json('branding');

        $this->assertSame('#EDEDED', $branding['background_color']);
        $this->assertSame('comerciocity', $branding['online_template_slug']);
        // Las 5 claves de siempre siguen igual.
        $this->assertSame('#112233', $branding['primary_color']);
        $this->assertSame('Comercio Colores', $branding['company_name']);
        $this->assertArrayHasKey('logo_url', $branding);
        $this->assertArrayHasKey('image_url', $branding);
        $this->assertArrayHasKey('meta_description', $branding);
    }

    public function test_color_vacio_y_sin_plantilla_devuelve_null()
    {
        OnlineConfiguration::create([
            'user_id'          => $this->dueno->id,
            'background_color' => '',
            // La columna es NOT NULL con default 1 (plantilla comerciocity del seed): 0 = sin plantilla.
            'online_template_id' => 0,
        ]);

        $branding = $this->getJson(self::RUTA)->assertStatus(200)->json('branding');

        $this->assertArrayHasKey('background_color', $branding);
        $this->assertArrayHasKey('online_template_slug', $branding);
        $this->assertNull($branding['background_color']);
        $this->assertNull($branding['online_template_slug']);
    }

    public function test_sin_online_configuration_devuelve_null_y_mantiene_las_claves()
    {
        $branding = $this->getJson(self::RUTA)->assertStatus(200)->json('branding');

        $this->assertArrayHasKey('background_color', $branding);
        $this->assertArrayHasKey('online_template_slug', $branding);
        $this->assertNull($branding['background_color']);
        $this->assertNull($branding['online_template_slug']);
        $this->assertNull($branding['primary_color']);
        $this->assertSame('Comercio Colores', $branding['company_name']);
    }

    public function test_plantilla_inexistente_devuelve_slug_null()
    {
        OnlineConfiguration::create([
            'user_id'            => $this->dueno->id,
            'background_color'   => '#FFFFFF',
            'online_template_id' => 999999,
        ]);

        $branding = $this->getJson(self::RUTA)->assertStatus(200)->json('branding');

        $this->assertSame('#FFFFFF', $branding['background_color']);
        $this->assertNull($branding['online_template_slug']);
    }
}
