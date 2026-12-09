<?php

namespace Tests\Feature\Whatsapp;

use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PromocionVinoteca;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, unidad 66 (J9) — dos promos con el MISMO nombre se distinguen por lo que traen.
 *
 * 🔴 EL CASO REAL (Truvari): dos «Promo Mix Malbec» a $69.000, una con 6 Malbec A y otra con 3 Malbec A y 3 Malbec B. El cliente
 * pidió «1 mix malbec» y el modelo recibió dos líneas idénticas (`- Promo: Promo Mix Malbec | Precio: $69.000,00 | Stock: …`) con
 * la regla «preguntale cuál quiere, nombrándolos»: no tenía con qué distinguirlas y le preguntó al cliente «¿cuál quiere?» sin poder
 * decirle en qué se diferenciaban.
 *
 * Contrato (CA16 del PLAN): cuando entre las promos que van al modelo hay dos o más con el mismo nombre, cada línea suma «Trae: 2×
 * <art>, 1× <art>» (`unidades_por_promo` de cada artículo) y el bloque agrega la regla «Hay promos con el mismo nombre…»; con nombres
 * distintos el bloque queda idéntico al de hoy.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 */
class Test66_Promos_con_el_mismo_nombre_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var array<int, array> Cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads_ia = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => null,
            'services.openai.api_key'          => 'clave-openai-de-prueba',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba',
            'services.deepseek.model_agil'     => 'deepseek-flash-test',
            'services.deepseek.model_profundo' => 'deepseek-pro-test',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Vinoteca 66',
            'company_name' => 'Vinoteca 66',
            'email'        => 'promos-66-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'vinoteca')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'vinoteca', 'name' => 'vinoteca']);

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');

        $this->otorgar_agentes_ia($this->comercio);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-66',
            'phone_number_id'          => '549110' . random_int(1000000, 9999999),
            'webhook_secret'           => 'secreto-66',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'chat_simulation_enabled'  => true,
        ]);
    }

    /**
     * Un artículo activo del negocio (sin embedding: sólo existe para ser componente de una promo).
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function articulo($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 20000,
            'stock'       => 50,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /**
     * Una promo de vinoteca con sus componentes: pares [artículo, unidades por promo].
     *
     * @param  string  $nombre
     * @param  float  $precio
     * @param  int  $stock
     * @param  array  $componentes
     * @param  string|null  $descripcion
     * @return PromocionVinoteca
     */
    protected function promo($nombre, $precio, $stock, array $componentes, $descripcion = null)
    {
        $promo = PromocionVinoteca::create([
            'name'        => $nombre,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
            'final_price' => $precio,
            'stock'       => $stock,
            'online'      => 0,
            'description' => $descripcion,
            'user_id'     => $this->comercio->id,
        ]);

        foreach ($componentes as $par) {
            $promo->articles()->attach($par[0]->id, ['amount' => $par[1] * $stock, 'unidades_por_promo' => $par[1]]);
        }

        return $promo;
    }

    /**
     * Simula el mensaje del cliente con el simulador del agente y devuelve el último turno `user` que recibió el modelo.
     *
     * @param  string  $mensaje
     * @return string
     */
    protected function turno_simulado($mensaje)
    {
        $this->payloads_ia = [];

        Http::fake([
            'api.openai.com/*'   => Http::response(['model' => 'text-embedding-3-small', 'data' => [['embedding' => [1.0, 0.0, 0.0]]], 'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads_ia[] = $request->data();

                return Http::response(['model' => 'deepseek-flash-test', 'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']], 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]], 200);
            },
            '*'                  => Http::response([], 200),
        ]);

        (new WhatsappBotAiService())->simular_respuesta($this->comercio->id, $mensaje);

        $this->assertNotEmpty($this->payloads_ia, 'Tendría que haber salido un request al modelo.');

        $turnos = $this->payloads_ia[count($this->payloads_ia) - 1]['messages'];

        return (string) $turnos[count($turnos) - 1]['content'];
    }

    /**
     * 🔴 CA16: dos «Promo Mix Malbec» a $69.000 (stock 2: 6× Malbec A; stock 6: 3× Malbec A + 3× Malbec B) y el cliente pide «1 mix
     * malbec» → el bloque de promos trae «Trae: 6× Malbec A» y «Trae: 3× Malbec A, 3× Malbec B» (cada una en su línea) y la regla
     * «Hay promos con el mismo nombre…». Hoy las dos líneas son idénticas y no hay regla.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca16_dos_promos_con_el_mismo_nombre_dicen_que_trae_cada_una()
    {
        $malbec_a = $this->articulo('Malbec A');
        $malbec_b = $this->articulo('Malbec B');

        $this->promo('Promo Mix Malbec', 69000, 2, [[$malbec_a, 6]]);
        $this->promo('Promo Mix Malbec', 69000, 6, [[$malbec_a, 3], [$malbec_b, 3]]);

        $turno = $this->turno_simulado('1 mix malbec');

        $lineas = array_values(array_filter(explode("\n", $turno), function ($linea) {
            return strpos($linea, '- Promo:') === 0;
        }));

        $this->assertCount(2, $lineas, 'Las dos promos llegan al modelo. Turno: ' . $turno);

        $unidas = implode("\n", $lineas);

        $this->assertNotFalse(strpos($unidas, 'Trae: 6× Malbec A'), 'La primera dice qué trae. Líneas: ' . $unidas);
        $this->assertNotFalse(strpos($unidas, 'Trae: 3× Malbec A, 3× Malbec B'), 'La segunda dice qué trae. Líneas: ' . $unidas);

        // Cada «Trae:» está en la línea de SU promo (no mezclados).
        $con_stock_2 = array_values(array_filter($lineas, function ($linea) {
            return strpos($linea, 'Stock: 2') !== false;
        }));
        $con_stock_6 = array_values(array_filter($lineas, function ($linea) {
            return strpos($linea, 'Stock: 6') !== false;
        }));

        $this->assertCount(1, $con_stock_2);
        $this->assertCount(1, $con_stock_6);
        $this->assertNotFalse(strpos($con_stock_2[0], 'Trae: 6× Malbec A'));
        $this->assertNotFalse(strpos($con_stock_6[0], 'Trae: 3× Malbec A, 3× Malbec B'));

        $this->assertNotFalse(strpos($turno, 'Hay promos con el mismo nombre'), 'Y la regla de los homónimos.');
        $this->assertNotFalse(strpos($turno, 'ofrecé la que tiene más stock sin preguntar'), 'Con lo que hay que hacer si traen lo mismo.');
    }

    /**
     * 🔴 CA16 (contraste): con nombres distintos el bloque es el de hoy: sin «Trae:» y sin la regla de homónimos. Se exige primero el
     * caso con homónimos para que el contraste no se cumpla por no estar implementado nada.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca16_con_nombres_distintos_el_bloque_queda_como_hoy()
    {
        $malbec_a = $this->articulo('Malbec A');
        $malbec_b = $this->articulo('Malbec B');

        // Primero los homónimos: tiene que aparecer la regla (hoy falla acá).
        $this->promo('Promo Mix Malbec', 69000, 2, [[$malbec_a, 6]]);
        $homonima = $this->promo('Promo Mix Malbec', 69000, 6, [[$malbec_a, 3], [$malbec_b, 3]]);

        $con_homonimos = $this->turno_simulado('1 mix malbec');

        $this->assertNotFalse(strpos($con_homonimos, 'Hay promos con el mismo nombre'), 'Con homónimos va la regla.');

        // Después se renombra una: nombres distintos, bloque de siempre.
        $homonima->name = 'Promo Mix Malbec Reserva';
        $homonima->save();

        $turno = $this->turno_simulado('1 mix malbec');

        $this->assertFalse(strpos($turno, 'Trae:'), 'Con nombres distintos no hay «Trae:».');
        $this->assertFalse(strpos($turno, 'Hay promos con el mismo nombre'), 'Ni la regla de homónimos.');
        $this->assertNotFalse(strpos($turno, '- Promo: Promo Mix Malbec | Precio: $69.000,00 | Stock: 2'), 'La línea es la de siempre.');
        $this->assertNotFalse(strpos($turno, '- Promo: Promo Mix Malbec Reserva | Precio: $69.000,00 | Stock: 6'), 'La línea es la de siempre.');
    }
}
