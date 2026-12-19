<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión agente-borrado-masivo, ronda 1 del Revisor: la guarda de la segunda baja de artículo
 * (PropuestaGenericaIaHelper::proponer_baja) no puede trabar al usuario:
 *  - una baja anterior VENCIDA (más de AiMessageAction::HORAS_VENCIMIENTO horas) no cuenta;
 *  - una baja nueva con `reemplaza_a` apuntando a la pendiente sí arma su tarjeta y reemplaza la vieja;
 *  - el error NO ordena sumar el artículo de la tarjeta anterior: ofrece la masiva para varios y
 *    `reemplaza_a` para cambiar de idea.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class BM2_Guarda_de_segunda_baja_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var Article[] */
    protected $articulos = [];

    /** @var AiConversation */
    protected $conversation;

    /** @var AiMessage */
    protected $assistant;

    /**
     * Comercio con tres artículos y una conversación con su mensaje del asistente.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->comercio = User::create([
            'name'     => 'Deco BM2',
            'email'    => 'bm2-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        foreach (['Vela uno', 'Vela dos', 'Vela tres'] as $nombre) {
            $this->articulos[] = Article::create([
                'name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'cost' => 100, 'percentage_gain' => 30,
            ]);
        }

        $this->conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        $this->assistant = AiMessage::create([
            'ai_conversation_id'   => $this->conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Listo.',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
        ]);
    }

    /**
     * Corre proponer_baja de un artículo y devuelve lo que ve el modelo.
     *
     * @param  Article  $articulo
     * @param  int|null  $reemplaza_a
     * @return array
     */
    protected function baja(Article $articulo, $reemplaza_a = null)
    {
        $this->actingAs($this->comercio);

        $input = ['entidad' => 'article', 'registro' => $articulo->id];

        if (!is_null($reemplaza_a)) {
            $input['reemplaza_a'] = $reemplaza_a;
        }

        $resultado = HerramientasDeCarga::ejecutar('proponer_baja', $input, $this->conversation, $this->assistant);

        return json_decode($resultado['content'], true);
    }

    /**
     * Una baja pendiente de más de 24 h es una tarjeta vencida: no traba la baja nueva.
     *
     * @test
     */
    public function una_baja_anterior_vencida_no_traba_la_nueva()
    {
        $primera = $this->baja($this->articulos[0]);
        $this->assertTrue($primera['ok'], json_encode($primera));

        AiMessageAction::where('id', $primera['tarjeta_id'])->update([
            'created_at' => Carbon::now()->subHours(AiMessageAction::HORAS_VENCIMIENTO + 1),
        ]);

        $segunda = $this->baja($this->articulos[1]);

        $this->assertTrue($segunda['ok'], 'La anterior está vencida: no cuenta. ' . json_encode($segunda));
        $this->assertNotEmpty($segunda['tarjeta_id']);
    }

    /**
     * «No, dejá, borrá B»: con reemplaza_a de la pendiente se arma la tarjeta de B y la vieja queda reemplazada.
     *
     * @test
     */
    public function una_baja_con_reemplaza_a_de_la_pendiente_arma_su_tarjeta_y_reemplaza_la_vieja()
    {
        $primera = $this->baja($this->articulos[0]);
        $this->assertTrue($primera['ok'], json_encode($primera));

        $segunda = $this->baja($this->articulos[1], $primera['tarjeta_id']);

        $this->assertTrue($segunda['ok'], json_encode($segunda));
        $this->assertSame('reemplazada', AiMessageAction::findOrFail($primera['tarjeta_id'])->estado);
        $this->assertSame('propuesta', AiMessageAction::findOrFail($segunda['tarjeta_id'])->estado);
    }

    /**
     * El error nombra la masiva y la tarjeta pendiente, ofrece reemplaza_a y NO manda a incluir el artículo anterior.
     *
     * @test
     */
    public function el_error_no_ordena_sumar_el_articulo_de_la_tarjeta_anterior()
    {
        $primera = $this->baja($this->articulos[0]);
        $segunda = $this->baja($this->articulos[1]);

        $this->assertFalse($segunda['ok']);

        $error = $segunda['error'];

        $this->assertStringContainsString('proponer_borrado_masivo_de_articulos', $error);
        $this->assertStringContainsString('#' . $primera['tarjeta_id'], $error);
        $this->assertStringContainsString('Vela uno', $error, 'Dice qué artículo hay pendiente.');
        $this->assertStringContainsString('reemplaza_a ' . $primera['tarjeta_id'], $error);
        $this->assertStringNotContainsString('incluí el de la tarjeta', $error);
        $this->assertStringNotContainsString('incluí el', $error);
    }
}
