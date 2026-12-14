<?php

namespace Tests\Feature\ChatIa;

use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213-b, ronda 2 (revisión 1, punto P1): el artículo que queda después de descartar las ofertas
 * también tiene que pasar el filtro de «números de más». Con la oferta de 14X2 y el de «14X2 1/2» y el pedido «14 × 2», descartada la
 * oferta queda sólo el de 1/2 (que tiene un 1/2 que nadie pidió): se pregunta, no se toma. PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class R2_P1_Controles_de_la_ronda_2_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio P1 ronda 2',
            'company_name'     => 'Ferreteria P1 ronda 2',
            'email'            => 'p1-r2-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        Address::create(['street' => 'LOCAL PJE CARMEN FRIAS', 'user_id' => $this->comercio->id]);
    }

    /**
     * @test
     */
    public function la_unica_que_queda_con_medidas_de_mas_no_se_toma_y_se_pregunta()
    {
        foreach (['* OFERTA * TORN, AUTOP, P/M MET, VUL, 14X2 PRECIO IND X BULTO CERRADO', 'TORN, AUTOP, P/M MET, VUL, 14X2 1/2 (BF)'] as $nombre) {

            Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'final_price' => 1000, 'cost' => 500]);
        }

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Ingresá tornillos', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', [
            'articulo' => 'tornillos auto perforante 14 × 2 pulgadas punta mecha',
            'deposito' => 'Pje Carmen Frías',
            'modo'     => 'sumar',
            'cantidad' => 3000,
        ], $conversation, $assistant);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertContains('a cuál de estos artículos', $respuesta['faltan']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta mientras no se sepa cuál.');
    }
}
