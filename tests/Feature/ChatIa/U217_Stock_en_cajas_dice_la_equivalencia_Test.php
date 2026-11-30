<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261130 (P5, CA16): al confirmar una carga de stock de un artículo que se vende
 * por caja, el resultado dice la equivalencia («5 cajas (30 botellas)»), igual que la tarjeta dice
 * «→ 5 cajas (de 6)».
 *
 * 🔴 EL CASO REAL (Truvari, WhatsApp, mensaje 920): el resultado de confirmar fue «Stock de … actualizado:
 * 0 → 5» sin unidad, y el modelo lo contó como «pasó de 0 a 5 unidades» cuando eran 5 cajas de 6.
 *
 * Fixture como el del test 122 (módulo vinoteca, caja de 6, precio por caja, stock 0).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U217_Stock_en_cajas_dice_la_equivalencia_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Article Caja de 6 con precio por caja, stock 0. */
    protected $killka;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba-u217']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        foreach (['agentes_ia', 'vinoteca'] as $slug) {
            $extencion = (ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]));
            $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        }

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        Catalogo::olvidar();

        // Sin `price`: el precio sale del cálculo, que con Vinoteca lo multiplica por la presentación.
        $this->killka = Article::create([
            'name'         => 'zz-c114 KILLKA MALBEC',
            'user_id'      => $this->dueno->id,
            'status'       => 'active',
            'cost'         => 5060,
            'final_price'  => 37200,
            'presentacion' => 6,
            'stock'        => 0,
            'iva_id'       => 2,
        ]);
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Propone la carga de stock, la confirma y devuelve la respuesta de la confirmación.
     *
     * @param  array  $input  Lo que mandaría el modelo a `proponer_stock_en_deposito`.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function proponer_y_confirmar(array $input)
    {
        list($conversation, $assistant) = $this->conversacion('Cargá stock');

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), $resultado['content']);

        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $confirmacion = $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar');

        $confirmacion->assertStatus(200);

        return $confirmacion;
    }

    /**
     * 🔴 CA16: cinco cajas de seis son «5 cajas (30 botellas)» y el stock queda en 5.
     *
     * @test
     */
    public function cinco_cajas_dicen_treinta_botellas()
    {
        $this->assertNotNull(Address::unica_sucursal_de($this->dueno->id), 'El fixture deja una sola sucursal.');

        $confirmacion = $this->proponer_y_confirmar(['articulo' => 'zz-c114 KILLKA MALBEC', 'cantidad' => 5, 'modo' => 'sumar']);

        $this->assertStringContainsString('→ 5 cajas (30 botellas)', (string) $confirmacion->json('model.resultado.texto'));
        $this->assertEqualsWithDelta(5, (float) DB::table('articles')->where('id', $this->killka->id)->value('stock'), 0.01);
    }

    /**
     * 🔴 CA16: una sola caja va en singular.
     *
     * @test
     */
    public function una_caja_en_singular()
    {
        $confirmacion = $this->proponer_y_confirmar(['articulo' => 'zz-c114 KILLKA MALBEC', 'cantidad' => 1, 'modo' => 'sumar']);

        $this->assertStringContainsString('→ 1 caja (6 botellas)', (string) $confirmacion->json('model.resultado.texto'));
    }

    /**
     * 🔴 CA16 (guarda de regresión, hoy ya pasa): un artículo con presentación pero sin precio por caja no
     * dice «cajas».
     *
     * @test
     */
    public function sin_presentacion_no_dice_cajas()
    {
        $tornillo = Article::create([
            'name' => 'zz-c114 TORNILLO', 'user_id' => $this->dueno->id, 'status' => 'active',
            'cost' => 10, 'price' => 20, 'final_price' => 20, 'presentacion' => 6, 'stock' => 0, 'iva_id' => 2,
        ]);

        $confirmacion = $this->proponer_y_confirmar(['articulo_id' => $tornillo->id, 'cantidad' => 24, 'modo' => 'sumar']);

        $texto = (string) $confirmacion->json('model.resultado.texto');

        $this->assertStringContainsString('actualizado', $texto);
        $this->assertStringNotContainsString('caja', $texto);
    }
}
