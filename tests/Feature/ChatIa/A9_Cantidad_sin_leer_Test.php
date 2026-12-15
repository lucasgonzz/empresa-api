<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\RenglonesResueltosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261215, revisión 2 de U4 — una cantidad ilegible, vacía o 0 de un renglón leído de una lista se guarda como null y en la nota del
 * historial sale «sin cantidad»: NUNCA 1 (un 1 callado terminaba en un presupuesto con una unidad que nadie pidió).
 *
 * @group chat-ia
 */
class A9_Cantidad_sin_leer_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
    }

    protected function mensaje()
    {
        $c = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'user', 'contenido' => 'lista', 'estado' => 'listo']);

        return [$c, AiMessage::create(['ai_conversation_id' => $c->id, 'rol' => 'assistant', 'estado' => 'listo', 'contenido' => 'x'])];
    }

    public function cantidades_sin_leer()
    {
        return ['null' => [null], 'vacía' => [''], 'cero' => [0], 'ilegible' => ['??']];
    }

    /**
     * 🔴 Un renglón leído sin resolver con la cantidad sin leer se guarda con null y el historial dice «sin cantidad».
     *
     * @dataProvider cantidades_sin_leer
     */
    public function test_el_renglon_sin_resolver_guarda_null_y_dice_sin_cantidad($cantidad)
    {
        list($c, $m) = $this->mensaje();

        RenglonesResueltosIaHelper::guardar($this->dueno->id, $c, $m, [], [
            ['n' => 1, 'pedido' => 'codo pvc 40', 'cantidad' => $cantidad, 'estado' => 'dudoso'],
            ['n' => 2, 'pedido' => 'cupla 1/2', 'cantidad' => 4, 'estado' => 'no_encontrado'],
        ]);

        $guardado = $m->fresh()->renglones_resueltos;

        $this->assertNull($guardado[0]['cantidad']);
        $this->assertEquals(4, $guardado[1]['cantidad'], 'Una cantidad leída no cambia.');

        $nota = RenglonesResueltosIaHelper::para_historial($m->fresh());

        $this->assertStringContainsString('sin cantidad', $nota);
        $this->assertStringNotContainsString('"cantidad":1', $nota);
        $this->assertStringNotContainsString('"cantidad":null', $nota);
    }

    /** 🔴 Lo mismo en un renglón resuelto sin cantidad. */
    public function test_el_renglon_resuelto_sin_cantidad_tampoco_es_un_uno()
    {
        list($c, $m) = $this->mensaje();

        $a = Article::create(['name' => 'CODO A9C', 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => 100]);

        RenglonesResueltosIaHelper::guardar($this->dueno->id, $c, $m, [['renglon' => 'codo', 'articulo_id' => $a->id, 'articulo' => 'CODO A9C', 'cantidad' => null]]);

        $this->assertNull($m->fresh()->renglones_resueltos[0]['cantidad']);
        $this->assertStringContainsString('sin cantidad', RenglonesResueltosIaHelper::para_historial($m->fresh()));
    }
}
